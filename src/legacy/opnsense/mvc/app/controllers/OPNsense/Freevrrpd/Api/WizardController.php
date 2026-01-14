<?php

namespace OPNsense\Freevrrpd\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

class WizardController extends ApiControllerBase
{
    // =========================================================================
    // LOCK MANAGEMENT
    // =========================================================================

    /**
     * Acquire exclusive lock for wizard operations on an interface.
     * Uses flock which is automatically released when process exits.
     *
     * @param string $interface Interface name (already validated)
     * @return array ['fp' => resource, 'path' => string] on success,
     *               ['error' => string, ...] on failure
     */
    private function acquireWizardLock($interface)
    {
        $lockPath = "/var/db/freevrrpd/wizard_lock_{$interface}";
        $this->ensureStateDirectory();

        $fp = @fopen($lockPath, 'c+');  // c+ for read/write, create if not exists
        if ($fp === false) {
            syslog(LOG_ERR, "freevrrpd wizard: cannot open lock file {$lockPath}");
            return ['error' => 'lock_open_failed', 'path' => $lockPath];
        }

        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            // Lock held by another process. Read lock file metadata for diagnostics.
            // IMPORTANT: rewind before reading - c+ opens at end
            rewind($fp);
            $content = @stream_get_contents($fp);
            $lockInfo = $content ? @json_decode($content, true) : null;
            fclose($fp);
            // NOTE: lockInfo is for operator diagnostics only - never use it to make decisions
            return [
                'error' => 'lock_held',
                'holder' => $lockInfo  // May contain pid, startedAt for operator diagnostics
            ];
        }

        // We got the lock. Write metadata so operators can see who holds it.
        ftruncate($fp, 0);
        rewind($fp);
        $lockMeta = [
            'pid' => getmypid(),
            'interface' => $interface,
            'startedAt' => gmdate('c')
        ];
        fwrite($fp, json_encode($lockMeta, JSON_UNESCAPED_SLASHES));
        fflush($fp);

        return ['fp' => $fp, 'path' => $lockPath];
    }

    /**
     * Release wizard lock.
     *
     * @param array $lockResult Result from acquireWizardLock
     */
    private function releaseWizardLock($lockResult)
    {
        if (is_array($lockResult) && isset($lockResult['fp'])) {
            flock($lockResult['fp'], LOCK_UN);
            fclose($lockResult['fp']);
        }
    }

    // =========================================================================
    // STATE FILE MANAGEMENT
    // =========================================================================

    /**
     * Get path to state file for an interface.
     *
     * @param string $interface Interface name
     * @return string Path to state file
     */
    private function getStateFilePath($interface)
    {
        return "/var/db/freevrrpd/wizard_state_{$interface}.json";
    }

    /**
     * Ensure the state directory exists with proper permissions.
     *
     * @throws \RuntimeException if directory cannot be created
     */
    private function ensureStateDirectory(): void
    {
        $dir = '/var/db/freevrrpd';
        if (is_dir($dir)) {
            return;
        }
        // Use @ to suppress warnings; check both mkdir failure AND race condition
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Failed to create state dir: {$dir}");
        }
    }

    /**
     * Load wizard state from file.
     *
     * @param string $interface Interface name
     * @return array|null State array or null if not found/invalid
     */
    private function loadWizardState($interface)
    {
        $path = $this->getStateFilePath($interface);
        if (!file_exists($path)) {
            return null;
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            syslog(LOG_WARNING, "freevrrpd wizard: cannot read state file {$path}");
            return null;
        }

        $state = json_decode($content, true);

        // json_decode returns null on parse failure
        if (!is_array($state)) {
            syslog(LOG_WARNING, "freevrrpd wizard: corrupt state file {$path}: " . json_last_error_msg());
            return null;
        }

        // Validate version and interface match
        if (!isset($state['version']) || $state['version'] !== 1) {
            syslog(LOG_WARNING, "freevrrpd wizard: incompatible state file version in {$path}");
            return null;
        }
        if (($state['interface'] ?? '') !== $interface) {
            syslog(LOG_WARNING, "freevrrpd wizard: state file interface mismatch in {$path}");
            return null;
        }

        return $state;
    }

    /**
     * Write all bytes to file handle, handling partial writes.
     *
     * @param resource $fp File handle
     * @param string $content Content to write
     * @throws \RuntimeException on write failure
     */
    private function writeAll($fp, string $content): void
    {
        $len = strlen($content);
        $off = 0;
        while ($off < $len) {
            $n = fwrite($fp, substr($content, $off));
            if ($n === false || $n === 0) {
                throw new \RuntimeException("Failed to write state file content (partial write at offset {$off})");
            }
            $off += $n;
        }
    }

    /**
     * Save wizard state to file atomically.
     *
     * @param array $state State array (must include 'interface' key)
     * @throws \RuntimeException on write failure
     */
    private function saveWizardState($state)
    {
        $path = $this->getStateFilePath($state['interface']);
        $state['updatedAt'] = gmdate('c');

        $tmpPath = $path . '.tmp';
        $content = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        if ($content === false) {
            throw new \RuntimeException("Failed to encode wizard state as JSON: " . json_last_error_msg());
        }

        $fp = @fopen($tmpPath, 'w');
        if ($fp === false) {
            throw new \RuntimeException("Failed to open state file for writing: {$tmpPath}");
        }

        try {
            $this->writeAll($fp, $content);

            if (!fflush($fp)) {
                throw new \RuntimeException("Failed to flush state file: {$tmpPath}");
            }

            // fsync for durability - best effort only
            if (function_exists('fsync')) {
                @fsync($fp);
            }
        } catch (\Exception $e) {
            fclose($fp);
            @unlink($tmpPath);
            throw $e;
        }
        fclose($fp);

        // Atomic rename: file is either old content or new content, never partial
        if (!@rename($tmpPath, $path)) {
            @unlink($tmpPath);
            throw new \RuntimeException("Failed to rename state file: {$tmpPath} -> {$path}");
        }

        @chmod($path, 0640);  // Best effort
    }

    /**
     * Clear wizard state file.
     *
     * @param string $interface Interface name
     */
    private function clearWizardState($interface)
    {
        $path = $this->getStateFilePath($interface);
        if (file_exists($path)) {
            @unlink($path);
        }
    }

    /**
     * Update a specific step's state and optionally add data.
     *
     * @param array &$state State array (modified in place)
     * @param string $stepName Step name
     * @param string $newStepState New state value
     * @param array $data Optional data to merge into step
     */
    private function updateStepState(&$state, $stepName, $newStepState, $data = [])
    {
        $state['steps'][$stepName]['state'] = $newStepState;
        if (!empty($data)) {
            $state['steps'][$stepName]['data'] = array_merge(
                $state['steps'][$stepName]['data'] ?? [],
                $data
            );
        }
        $this->saveWizardState($state);
    }

    /**
     * Check if state is stale (updatedAt older than threshold).
     *
     * @param array $state State array
     * @param int $thresholdSeconds Threshold in seconds (default 5 minutes)
     * @return bool True if state is stale
     */
    private function isStateStale($state, $thresholdSeconds = 300)
    {
        if (empty($state['updatedAt'])) {
            return true;
        }
        $updated = strtotime($state['updatedAt']);
        return (time() - $updated) > $thresholdSeconds;
    }

    // =========================================================================
    // CONFIGD COMMAND WRAPPERS
    // =========================================================================

    /**
     * Run a configd command with error handling.
     * IMPORTANT: configdRun output is NOT a reliable success indicator.
     * Always verify the expected effect occurred after calling this.
     *
     * @param Backend $backend Backend instance
     * @param string $command Command to run
     * @param string $description Human-readable description
     * @return array ['okToContinue' => bool, 'output' => string|null, 'error' => string|null, ...]
     */
    private function runConfigdCommand(Backend $backend, string $command, string $description): array
    {
        $result = $backend->configdRun($command);

        $resp = [
            'command' => $command,
            'description' => $description,
            'rawOutput' => $result,
            'output' => $result === null ? null : trim((string)$result),
            'okToContinue' => $result !== null,
            'error' => null,
        ];

        if ($result === null) {
            $resp['error'] = "{$description}: configd timeout or no response";
        }

        return $resp;
    }

    /**
     * Reconfigure an interface via configd.
     *
     * @param Backend $backend Backend instance
     * @param string $interface Interface name
     * @return array Result from runConfigdCommand
     */
    private function reconfigureInterface(Backend $backend, $interface)
    {
        return $this->runConfigdCommand(
            $backend,
            "interface reconfigure {$interface}",
            "Interface reconfigure ({$interface})"
        );
    }

    // =========================================================================
    // HEALTH VERIFICATION
    // =========================================================================

    /**
     * Verify a service is running via configd status.
     *
     * @param string $service Service name (e.g., 'freevrrpd', 'dnsmasq')
     * @return array ['running' => bool, 'output' => string|null]
     */
    private function verifyServiceRunning($service)
    {
        $backend = new Backend();
        $result = $backend->configdRun("{$service} status");
        return [
            'running' => $result !== null && strpos($result, 'is running') !== false,
            'output' => $result
        ];
    }

    /**
     * Verify an interface has a specific IP address.
     *
     * @param string $device Device name (e.g., 'vtnet0')
     * @param string $expectedIp Expected IP address
     * @return array ['hasIp' => bool, 'output' => string|null, 'error' => string|null]
     */
    private function verifyInterfaceHasIp($device, $expectedIp)
    {
        // Validate device name before shell use
        if (!preg_match('/^[a-z0-9_]+$/', $device)) {
            return ['hasIp' => false, 'error' => 'Invalid device name'];
        }
        $output = shell_exec("/sbin/ifconfig " . escapeshellarg($device) . " 2>&1");
        return [
            'hasIp' => $output !== null && strpos($output, "inet {$expectedIp} ") !== false,
            'output' => $output
        ];
    }

    /**
     * Verify runtime health after wizard completion.
     * This is the PRIMARY success criterion - commands completing is not enough.
     *
     * @param string $ngethDevice ngeth device name
     * @param string $expectedVip Expected VIP address
     * @param array $configData Config data from commitConfigChanges
     * @param Backend $backend Backend instance
     * @return array ['healthy' => bool, 'issues' => array, 'checkedAt' => string]
     */
    private function verifyRuntimeHealth($ngethDevice, $expectedVip, $configData, Backend $backend)
    {
        $issues = [];

        // Validate ngethDevice format before shell use
        if (!preg_match('/^ngeth[0-9]+$/', $ngethDevice)) {
            $issues[] = "Invalid ngeth device name format";
            return ['healthy' => false, 'issues' => $issues, 'checkedAt' => gmdate('c')];
        }

        // 1. Verify ngeth interface exists with expected VIP
        $ifconfigOutput = shell_exec("/sbin/ifconfig " . escapeshellarg($ngethDevice) . " 2>&1");
        if ($ifconfigOutput === null || strpos($ifconfigOutput, 'does not exist') !== false) {
            $issues[] = "Interface {$ngethDevice} no longer exists";
        } elseif (strpos($ifconfigOutput, "inet {$expectedVip} ") === false) {
            $issues[] = "Interface {$ngethDevice} does not have expected VIP {$expectedVip}";
        }

        // 2. Verify freevrrpd is running
        $statusResult = $backend->configdRun("freevrrpd status");
        if ($statusResult === null || strpos($statusResult, 'is running') === false) {
            $issues[] = "freevrrpd is not running";
        }

        // 3. If DHCP was modified, verify dnsmasq is running
        if (!empty($configData['dhcp']['modified'])) {
            $dnsmasqStatus = $backend->configdRun("dnsmasq status");
            if ($dnsmasqStatus === null || strpos($dnsmasqStatus, 'is running') === false) {
                $issues[] = "dnsmasq is not running";
            }
        }

        return [
            'healthy' => empty($issues),
            'issues' => $issues,
            'checkedAt' => gmdate('c')
        ];
    }

    // =========================================================================
    // PREFLIGHT VALIDATION
    // =========================================================================

    /**
     * Check if DHCP will need modification for this interface.
     *
     * @param string $interface Interface name
     * @return bool True if DHCP will be modified
     */
    private function willModifyDhcp($interface)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // If dnsmasq not enabled, no modification needed
        if ((string)$dnsmasq->general->enabled !== '1') {
            return false;
        }

        // Check if any DHCP ranges affect this interface
        foreach ($dnsmasq->dhcp_ranges->iterateItems() as $range) {
            $rangeInterface = (string)$range->interface;
            // Empty interface means "any" - will need modification
            if ($rangeInterface === '' || $rangeInterface === $interface) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run preflight validation before creating state file.
     * Validates without side effects.
     *
     * NOTE: newIp parameter removed - wizard now removes the IP entirely instead of changing it.
     *
     * @param string $interface Interface name (already validated)
     * @param int $vrid VRID number
     * @return array ['valid' => bool, 'errors' => array, 'warnings' => array]
     */
    private function runPreflight($interface, $vrid)
    {
        $errors = [];
        $warnings = [];

        // Interface exists and is eligible
        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$interface ?? null;
        if (!$ifconfig) {
            $errors[] = "Interface '{$interface}' not found";
        } elseif (empty((string)$ifconfig->ipaddr) || (string)$ifconfig->ipaddr === 'dhcp') {
            $errors[] = "Interface has no static IP configured";
        }

        // freevrrpd installed
        if (!$this->isFreevrrpdInstalled()) {
            $errors[] = "freevrrpd is not installed";
        }

        // VRID not already in use on this interface
        if ($this->isVridInUse($vrid, $interface)) {
            $errors[] = "VRID {$vrid} is already in use on interface {$interface}";
        }

        // DHCP configuration compatible
        $dhcpCheck = $this->checkDhcpConfiguration($interface);
        if (!$dhcpCheck['valid']) {
            $errors[] = $dhcpCheck['error'];
        }

        // If DHCP will be modified, verify dnsmasq is the active DHCP server
        $dhcpNeedsModification = $this->willModifyDhcp($interface);
        if ($dhcpNeedsModification) {
            $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();
            if ((string)$dnsmasq->general->enabled !== '1') {
                $errors[] = "Dnsmasq DHCP is not enabled. This wizard only supports dnsmasq for DHCP modifications.";
            }
            // Check that ISC DHCP is not enabled for this interface
            $dhcpd = Config::getInstance()->object()->dhcpd ?? null;
            if ($dhcpd && isset($dhcpd->$interface) && (string)$dhcpd->$interface->enable === '1') {
                $errors[] = "ISC DHCP is enabled for interface {$interface}. Disable it or use dnsmasq exclusively.";
            }
        }

        // NOTE: newIp check removed - wizard now removes the IP entirely instead of changing it

        // Verify configd is responsive and freevrrpd plugin is registered
        $backend = new Backend();

        $freevrrpdStatus = $backend->configdRun('freevrrpd status');
        if ($freevrrpdStatus === null) {
            $errors[] = "Cannot reach configd or freevrrpd actions not registered";
        }

        // Check dnsmasq status if we'll modify DHCP
        if ($dhcpNeedsModification) {
            $dnsmasqStatus = $backend->configdRun('dnsmasq status');
            if ($dnsmasqStatus === null) {
                $errors[] = "Cannot check dnsmasq status - configd action not available";
            }
        }

        // Session drop warning - IP will be REMOVED, not changed
        if ($ifconfig) {
            $currentIp = (string)$ifconfig->ipaddr;
            $serverAddr = $_SERVER['SERVER_ADDR'] ?? '';

            // Warn that IP will be removed from physical interface
            $warnings[] = [
                'type' => 'ip_removed',
                'message' => "This wizard REMOVES the IP {$currentIp} from the physical interface. " .
                            "The VIP will be on an ngeth interface. " .
                            "Ensure you have alternate access (management interface, console) or reconnect via VIP after completion.",
                'currentIp' => $currentIp
            ];

            // Add specific "WILL drop" warning if connected via this IP
            if ($serverAddr === $currentIp) {
                $warnings[] = [
                    'type' => 'session_will_drop',
                    'message' => "You are connected to {$currentIp}. Your session WILL drop during this wizard.",
                    'currentServerAddr' => $serverAddr
                ];
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'warnings' => $warnings
        ];
    }

    // =========================================================================
    // ALLOCATION AND IDENTIFICATION HELPERS
    // =========================================================================

    /**
     * Determine the next available vrrpN interface key without creating it.
     *
     * @return string Interface key (e.g., 'vrrp1')
     */
    private function allocateVrrpInterfaceKey()
    {
        $config = Config::getInstance()->object();
        $n = 1;
        while (isset($config->interfaces->{"vrrp{$n}"})) {
            $n++;
        }
        return "vrrp{$n}";
    }

    /**
     * Find VRID UUID by wizardToken embedded in description.
     * Fallback identification when UUID wasn't persisted before crash.
     *
     * @param string $wizardToken The unique wizard token
     * @return string|null UUID if found, null otherwise
     */
    private function findVridByToken($wizardToken)
    {
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        foreach ($model->vrids->vrid->iterateItems() as $uuid => $vrid) {
            $descr = (string)$vrid->description;
            if (strpos($descr, "[{$wizardToken}]") !== false) {
                return $uuid;
            }
        }
        return null;
    }

    /**
     * Add interface to dnsmasq no_interface list.
     *
     * @param string $interface The interface to add
     * @param \OPNsense\Dnsmasq\Dnsmasq $dnsmasq The model instance to mutate
     * @return string The new no_interface value after modification
     */
    private function addInterfaceToNoInterface($interface, $dnsmasq)
    {
        $current = (string)$dnsmasq->dhcp->no_interface;
        $interfaces = $current ? explode(',', $current) : [];

        if (!in_array($interface, $interfaces, true)) {
            $interfaces[] = $interface;
        }

        $newValue = implode(',', $interfaces);
        $dnsmasq->dhcp->no_interface = $newValue;
        $dnsmasq->serializeToConfig();

        return $newValue;
    }

    // =========================================================================
    // CONFIG CHANGES (THREE-PHASE COMMIT)
    // =========================================================================

    // =========================================================================
    // NEW STEP HELPERS (replacing old monolithic commitConfigChanges)
    // =========================================================================

    /**
     * Step: vrid_created - Create VRID only (no interface assignment or firewall rules).
     * Saves config after creating VRID.
     *
     * @param array &$state State array (modified in place)
     * @return array ['vridUuid' => string]
     */
    private function createVridOnly(&$state)
    {
        $interface = $state['interface'];
        $params = $state['params'];
        $wizardToken = $state['wizardToken'];

        // Step data and forward progress tracking
        $stepData = &$state['steps']['vrid_created']['data'];
        $progress = &$stepData['forwardProgress'];
        $progress = [];

        // Allocate VRID node and capture UUID
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        $vridNode = $model->vrids->vrid->add();
        $vridUuid = $vridNode->getAttributes()['uuid'];
        $stepData['vridUuid'] = $vridUuid;
        $progress['vridAllocated'] = true;
        $this->saveWizardState($state);

        // Configure VRID
        $vridNode->enabled = '1';
        $vridNode->serverid = (string)$params['vrid'];
        $vridNode->interface = $interface;
        $vridNode->priority = (string)$params['priority'];
        $vridNode->addresses = $state['before']['interfaceIp'] . '/' . $state['before']['interfaceSubnet'];
        $vridNode->password = $params['password'];
        $vridNode->usevmac = '0';
        $vridNode->sendgratuitousarp = '1';
        $vridNode->monitoredcircuits = '0';
        // Embed wizardToken for fallback identification if UUID wasn't persisted before crash
        $vridNode->description = "[{$wizardToken}]";

        // Enable service if not already
        $model->general->enabled = '1';
        $model->serializeToConfig();
        $progress['vridConfigured'] = true;
        $this->saveWizardState($state);

        // Save config
        Config::getInstance()->save();
        $progress['configSaved'] = true;
        $this->saveWizardState($state);

        return $stepData;
    }

    /**
     * Step: ip_removed - Remove IP from physical interface entirely.
     * This is the key fix for Bug 2: we remove the IP instead of changing it,
     * so there's no routing conflict with the VIP.
     *
     * @param array &$state State array (modified in place)
     */
    private function removeInterfaceIp(&$state)
    {
        $config = Config::getInstance()->object();
        $interface = $state['interface'];

        // Step data and forward progress tracking
        $stepData = &$state['steps']['ip_removed']['data'];
        $progress = &$stepData['forwardProgress'];
        $progress = [];

        // Remove IP from interface (not change it!)
        // This avoids the routing/MAC conflict where both physical and virtual
        // interfaces have IPs in the same subnet
        unset($config->interfaces->$interface->ipaddr);
        unset($config->interfaces->$interface->subnet);
        $progress['interfaceIpRemoved'] = true;
        $this->saveWizardState($state);

        // Save config
        Config::getInstance()->save();
        $progress['configSaved'] = true;
        $this->saveWizardState($state);
    }

    /**
     * Step: ngeth_discovered - Discover the actual ngeth device name via ngctl.
     * This is the key fix for Bug 1: we query the actual interface name instead
     * of assuming ngeth{VRID}.
     *
     * Uses the new freevrrpd_get_ngeth_for_vrid() helper from freevrrpd.inc.
     * Falls back to polling if ngctl query fails.
     *
     * @param int $vrid VRID number
     * @param array &$state State array (modified in place for heartbeat)
     * @return string|null ngeth device name or null if not found
     */
    private function discoverNgethDevice($vrid, &$state)
    {
        require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';

        $maxAttempts = 10;
        $sleepSeconds = 2;
        $expectedVip = $state['before']['interfaceIp'];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // Heartbeat: update state file each iteration
            $state['steps']['ngeth_discovered']['data']['currentAttempt'] = $attempt;
            $state['steps']['ngeth_discovered']['data']['maxAttempts'] = $maxAttempts;
            $this->saveWizardState($state);

            // Method 1: Query ngctl for the interface name
            // The netgraph node is named "freevrrpd_vrid{N}" deterministically
            $ngethDevice = freevrrpd_get_ngeth_for_vrid($vrid);
            if ($ngethDevice !== null) {
                syslog(LOG_DEBUG, "freevrrpd wizard: discovered ngeth via ngctl: {$ngethDevice}");
                return $ngethDevice;
            }

            // Method 2: Fall back to polling for ngeth with VIP
            $ngethDevice = $this->findNgethWithVip($expectedVip);
            if ($ngethDevice !== null) {
                syslog(LOG_DEBUG, "freevrrpd wizard: discovered ngeth via VIP scan: {$ngethDevice}");
                return $ngethDevice;
            }

            if ($attempt < $maxAttempts) {
                sleep($sleepSeconds);
            }
        }

        syslog(LOG_WARNING, "freevrrpd wizard: failed to discover ngeth for VRID {$vrid} after {$maxAttempts} attempts");
        return null;
    }

    /**
     * Find ngeth interface with a specific VIP address.
     * Helper for discoverNgethDevice fallback.
     *
     * @param string $vip VIP address to look for
     * @return string|null ngeth device name or null if not found
     */
    private function findNgethWithVip($vip)
    {
        // List all interfaces
        $output = [];
        exec('/sbin/ifconfig -l', $output);
        if (empty($output[0])) {
            return null;
        }

        foreach (explode(' ', $output[0]) as $ifname) {
            if (preg_match('/^ngeth\d+$/', $ifname)) {
                // Check if this interface has the VIP
                $ifconfigOutput = [];
                exec("/sbin/ifconfig " . escapeshellarg($ifname) . " 2>/dev/null", $ifconfigOutput);
                $ifconfigStr = implode("\n", $ifconfigOutput);
                if (strpos($ifconfigStr, "inet {$vip} ") !== false) {
                    return $ifname;
                }
            }
        }

        return null;
    }

    /**
     * Step: interface_assigned - Create interface assignment with correct ngeth name.
     * This happens AFTER freevrrpd creates the ngeth, so we use the discovered device name.
     *
     * @param array &$state State array (modified in place)
     * @param string $ngethDevice The discovered ngeth device name (e.g., 'ngeth0')
     * @return string The interface key (e.g., 'vrrp1')
     */
    private function createInterfaceAssignment(&$state, $ngethDevice)
    {
        $config = Config::getInstance()->object();
        $params = $state['params'];

        // Step data and forward progress tracking
        $stepData = &$state['steps']['interface_assigned']['data'];
        $progress = &$stepData['forwardProgress'];
        $progress = [];

        // Allocate interface key
        $ifkey = $this->allocateVrrpInterfaceKey();
        $stepData['interfaceAssignmentKey'] = $ifkey;
        $progress['interfaceKeyAllocated'] = true;
        $this->saveWizardState($state);

        // Create interface assignment with the CORRECT ngeth device name
        // (This is the fix for Bug 1 - we use the discovered name, not hardcoded)
        $configObj = Config::getInstance()->object();
        $configObj->interfaces->addChild($ifkey);
        $configObj->interfaces->$ifkey->addChild('if', $ngethDevice);  // Use discovered device!
        $configObj->interfaces->$ifkey->addChild('descr', strtoupper($ifkey));
        $configObj->interfaces->$ifkey->addChild('enable', '1');
        $configObj->interfaces->$ifkey->addChild('ipaddr', '');  // IP managed by freevrrpd
        $progress['interfaceAssignmentCreated'] = true;
        $this->saveWizardState($state);

        // Save config
        Config::getInstance()->save();
        $progress['configSaved'] = true;
        $this->saveWizardState($state);

        return $ifkey;
    }

    /**
     * Step: firewall_configured - Create firewall rules for the ngeth interface.
     *
     * @param array &$state State array (modified in place)
     * @param string $ngethDevice The discovered ngeth device name
     * @param string $ifkey The interface assignment key
     */
    private function createFirewallRulesForNgeth(&$state, $ngethDevice, $ifkey)
    {
        $params = $state['params'];
        $wizardToken = $state['wizardToken'];

        // Step data and forward progress tracking
        $stepData = &$state['steps']['firewall_configured']['data'];
        $progress = &$stepData['forwardProgress'];
        $progress = [];

        require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';

        // Create firewall rules with the CORRECT ngeth device name
        // Note: The interface assignment was already created in createInterfaceAssignment
        // so we pass the ngethDevice to freevrrpd_create_firewall_rules_with_token
        $fwResult = freevrrpd_create_firewall_rules_with_token($params['vrid'], $wizardToken, $ifkey, $ngethDevice);
        $progress['firewallRulesCreated'] = true;
        $this->saveWizardState($state);

        // Save config
        Config::getInstance()->save();
        $progress['configSaved'] = true;
        $this->saveWizardState($state);
    }

    /**
     * Step: dhcp_configured - Disable DHCP on physical interface.
     * After VIP is active on ngeth, we disable DHCP on the physical interface
     * so that only the ngeth serves DHCP (with VIP as gateway).
     *
     * @param array &$state State array (modified in place)
     * @return array ['modified' => bool, 'priorNoInterface' => string, 'newNoInterface' => string]
     */
    private function configureDhcpForVrrp(&$state)
    {
        $interface = $state['interface'];

        // Step data and forward progress tracking
        $stepData = &$state['steps']['dhcp_configured']['data'];
        $progress = &$stepData['forwardProgress'];
        $progress = [];

        // Capture prior state
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();
        $priorNoInterface = (string)$dnsmasq->dhcp->no_interface;
        $stepData['priorNoInterface'] = $priorNoInterface;
        $progress['dhcpPriorCaptured'] = true;
        $this->saveWizardState($state);

        // Add interface to no_interface list
        $newNoInterface = $this->addInterfaceToNoInterface($interface, $dnsmasq);
        $stepData['newNoInterface'] = $newNoInterface;
        $progress['dhcpModified'] = true;
        $this->saveWizardState($state);

        // Save config
        Config::getInstance()->save();
        $progress['configSaved'] = true;
        $this->saveWizardState($state);

        return $stepData;
    }

    // =========================================================================
    // ROLLBACK IMPLEMENTATION
    // =========================================================================

    /**
     * Rollback from failed wizard state.
     *
     * @param array &$state State array (modified in place)
     * @return array ['success' => bool|'partial', 'rolledBack' => array, 'failed' => array, 'manualSteps' => array]
     */
    private function rollbackFromState(&$state)
    {
        $result = [
            'success' => true,
            'rolledBack' => [],
            'failed' => [],
            'manualSteps' => []
        ];

        $state['state'] = 'rolling_back';
        $this->saveWizardState($state);

        // Steps with explicit rollback actions, in reverse execution order
        // New step structure:
        // - dhcp_configured: rollback DHCP changes
        // - firewall_configured: delete firewall rules
        // - interface_assigned: delete interface assignment
        // - ngeth_discovered: observation only (handled by freevrrpd_started)
        // - freevrrpd_started: stop freevrrpd, cleanup ngeth
        // - ip_removed: restore original IP
        // - vrid_created: delete VRID
        $stepOrder = [
            'dhcp_configured',
            'firewall_configured',
            'interface_assigned',
            'ngeth_discovered',
            'freevrrpd_started',
            'ip_removed',
            'vrid_created'
        ];

        // Steps whose rollback is delegated to another step
        // - interface_reconfigured: delegated to ip_removed (reconfigure will re-apply IP)
        // - filter_reloaded: delegated to firewall_configured (rules deleted, filter reloaded)
        $delegatedSteps = ['interface_reconfigured', 'filter_reloaded'];

        $backend = new Backend();

        foreach ($stepOrder as $stepName) {
            $stepState = $state['steps'][$stepName]['state'] ?? 'pending';
            if ($stepState === 'pending' || $stepState === 'skipped') {
                continue;
            }

            // Record rollback attempt - do NOT overwrite step's state field (forensic history)
            $state['steps'][$stepName]['data']['rollback'] = [
                'attempted' => true,
                'outcome' => 'in_progress',
                'startedAt' => gmdate('c')
            ];
            $this->saveWizardState($state);

            try {
                $this->rollbackStep($state, $stepName, $backend);

                // Record success
                $state['steps'][$stepName]['data']['rollback']['outcome'] = 'success';
                $state['steps'][$stepName]['data']['rollback']['at'] = gmdate('c');
                $this->saveWizardState($state);
                $result['rolledBack'][] = $stepName;

                // Record rollback for delegated steps based on which step completed rollback
                // - ip_removed rollback triggers interface_reconfigured delegation
                // - firewall_configured rollback triggers filter_reloaded delegation
                $delegationMap = [
                    'ip_removed' => 'interface_reconfigured',
                    'firewall_configured' => 'filter_reloaded'
                ];
                if (isset($delegationMap[$stepName])) {
                    $delegatedStep = $delegationMap[$stepName];
                    $delegatedStepState = $state['steps'][$delegatedStep]['state'] ?? 'pending';
                    if (in_array($delegatedStepState, ['completed', 'failed', 'in_progress'], true)) {
                        $state['steps'][$delegatedStep]['data']['rollback'] = [
                            'attempted' => true,
                            'outcome' => 'delegated',
                            'delegatedTo' => $stepName,
                            'at' => gmdate('c')
                        ];
                        $this->saveWizardState($state);
                        $result['rolledBack'][] = $delegatedStep;
                    }
                }
            } catch (\Exception $e) {
                // Record failure
                $state['steps'][$stepName]['data']['rollback']['outcome'] = 'failed';
                $state['steps'][$stepName]['data']['rollback']['error'] = $e->getMessage();
                $state['steps'][$stepName]['data']['rollback']['at'] = gmdate('c');
                $this->saveWizardState($state);

                $result['failed'][] = [
                    'step' => $stepName,
                    'error' => $e->getMessage(),
                    'data' => $state['steps'][$stepName]['data'] ?? []
                ];

                // Policy: vrid_created and ip_removed are critical - if they fail, we can't continue
                // Other steps are non-critical - we continue to attempt remaining rollbacks
                if (in_array($stepName, ['vrid_created', 'ip_removed'], true)) {
                    $result['success'] = false;
                    $result['criticalFailure'] = true;
                    break;
                } else {
                    $result['partialFailure'] = true;
                }
            }
        }

        // Determine final outcome
        if (!empty($result['criticalFailure'])) {
            $result['success'] = false;
            $result['manualSteps'] = $this->getManualStepsFromState($state);
            $state['rollbackError'] = [
                'failedStep' => $result['failed'][0]['step'] ?? null,
                'error' => $result['failed'][0]['error'] ?? null,
                'rolledBackSteps' => $result['rolledBack'],
                'manualSteps' => $result['manualSteps']
            ];
            $this->saveWizardState($state);
        } elseif (!empty($result['partialFailure'])) {
            $result['success'] = 'partial';
            $result['manualSteps'] = $this->getManualStepsFromState($state);
            $state['rollbackError'] = [
                'type' => 'partial',
                'message' => 'Config restored but runtime cleanup failed',
                'failedSteps' => array_column($result['failed'], 'step'),
                'rolledBackSteps' => $result['rolledBack'],
                'manualSteps' => $result['manualSteps']
            ];
            $this->saveWizardState($state);
        }

        return $result;
    }

    /**
     * Rollback a specific step.
     *
     * @param array &$state State array
     * @param string $stepName Step to rollback
     * @param Backend $backend Backend instance
     */
    private function rollbackStep(&$state, $stepName, Backend $backend)
    {
        $step = $state['steps'][$stepName];
        $data = $step['data'] ?? [];

        switch ($stepName) {
            case 'vrid_created':
                // Delete VRID by UUID or token
                $this->rollbackVridCreated($state, $data);
                break;

            case 'ip_removed':
                // Restore original IP and reconfigure interface
                $this->rollbackIpRemoved($state, $backend);
                break;

            case 'freevrrpd_started':
                // Stop freevrrpd and cleanup ngeth
                $cmdResult = $this->runConfigdCommand($backend, "freevrrpd stop", "Freevrrpd stop (rollback)");
                if (!$cmdResult['okToContinue']) {
                    throw new \RuntimeException($cmdResult['error'] ?? 'freevrrpd stop failed');
                }
                $cmdResult = $this->runConfigdCommand($backend, "freevrrpd cleanup", "Freevrrpd cleanup (rollback)");
                if (!$cmdResult['okToContinue']) {
                    throw new \RuntimeException($cmdResult['error'] ?? 'freevrrpd cleanup failed');
                }
                break;

            case 'ngeth_discovered':
                // Observation step - handled by freevrrpd_started
                $state['steps'][$stepName]['data']['rollbackHandledBy'] = 'freevrrpd_started';
                break;

            case 'interface_assigned':
                // Delete interface assignment
                $this->rollbackInterfaceAssigned($state, $data);
                break;

            case 'firewall_configured':
                // Delete firewall rules and reload filter
                $this->rollbackFirewallConfigured($state, $backend);
                break;

            case 'dhcp_configured':
                // Restore DHCP config and restart dnsmasq
                $this->rollbackDhcpConfigured($state, $data, $backend);
                break;
        }
    }

    /**
     * Rollback vrid_created step - delete the VRID.
     *
     * @param array &$state State array
     * @param array $data Step data
     */
    private function rollbackVridCreated(&$state, $data)
    {
        $rollbackProgress = &$state['steps']['vrid_created']['data']['rollbackProgress'];
        $rollbackProgress = $rollbackProgress ?? [];

        // Delete VRID by UUID (try UUID first, then token fallback)
        $vridUuid = $data['vridUuid'] ?? null;
        if (!$vridUuid && !empty($state['wizardToken'])) {
            $vridUuid = $this->findVridByToken($state['wizardToken']);
        }
        if ($vridUuid) {
            $model = new \OPNsense\Freevrrpd\Freevrrpd();
            if (isset($model->vrids->vrid->{$vridUuid})) {
                $model->vrids->vrid->del($vridUuid);
                $model->serializeToConfig();
                Config::getInstance()->save();
            }
            $rollbackProgress['vridDeleted'] = true;
            $rollbackProgress['vridDeletedByToken'] = empty($data['vridUuid']);
        }
        $this->saveWizardState($state);
    }

    /**
     * Rollback ip_removed step - restore original IP and reconfigure interface.
     *
     * @param array &$state State array
     * @param Backend $backend Backend instance
     */
    private function rollbackIpRemoved(&$state, Backend $backend)
    {
        $config = Config::getInstance()->object();
        $interface = $state['interface'];

        $rollbackProgress = &$state['steps']['ip_removed']['data']['rollbackProgress'];
        $rollbackProgress = $rollbackProgress ?? [];

        // Restore original IP
        if (isset($config->interfaces->$interface)) {
            $config->interfaces->$interface->ipaddr = $state['before']['interfaceIp'];
            $config->interfaces->$interface->subnet = $state['before']['interfaceSubnet'];
            $rollbackProgress['interfaceIpRestored'] = true;
        }

        // Save config
        Config::getInstance()->save();
        $rollbackProgress['configSaved'] = true;
        $this->saveWizardState($state);

        // Re-apply runtime: reconfigure interface
        $cmdResult = $this->reconfigureInterface($backend, $interface);
        if (!$cmdResult['okToContinue']) {
            $this->saveWizardState($state);
            throw new \RuntimeException("Interface reconfigure failed during rollback: " . ($cmdResult['error'] ?? 'unknown'));
        }
        $rollbackProgress['interfaceReconfigured'] = true;
        $this->saveWizardState($state);
    }

    /**
     * Rollback interface_assigned step - delete interface assignment.
     *
     * @param array &$state State array
     * @param array $data Step data
     */
    private function rollbackInterfaceAssigned(&$state, $data)
    {
        $config = Config::getInstance()->object();

        $rollbackProgress = &$state['steps']['interface_assigned']['data']['rollbackProgress'];
        $rollbackProgress = $rollbackProgress ?? [];

        // Delete interface assignment
        if (!empty($data['interfaceAssignmentKey'])) {
            $key = $data['interfaceAssignmentKey'];
            if (isset($config->interfaces->$key)) {
                unset($config->interfaces->$key);
                $rollbackProgress['interfaceAssignmentDeleted'] = true;
            }
        }

        // Save config
        Config::getInstance()->save();
        $rollbackProgress['configSaved'] = true;
        $this->saveWizardState($state);
    }

    /**
     * Rollback firewall_configured step - delete firewall rules and reload filter.
     *
     * @param array &$state State array
     * @param Backend $backend Backend instance
     */
    private function rollbackFirewallConfigured(&$state, Backend $backend)
    {
        $rollbackProgress = &$state['steps']['firewall_configured']['data']['rollbackProgress'];
        $rollbackProgress = $rollbackProgress ?? [];

        // Delete firewall rules by wizardToken
        if (!empty($state['wizardToken'])) {
            require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';
            freevrrpd_delete_firewall_rules_by_token($state['wizardToken']);
            $rollbackProgress['firewallRulesDeleted'] = true;
        }

        // Save config
        Config::getInstance()->save();
        $rollbackProgress['configSaved'] = true;
        $this->saveWizardState($state);

        // Reload filter
        $cmdResult = $this->runConfigdCommand($backend, "filter reload", "Filter reload (rollback)");
        if (!$cmdResult['okToContinue']) {
            $this->saveWizardState($state);
            throw new \RuntimeException("Filter reload failed during rollback: " . ($cmdResult['error'] ?? 'unknown'));
        }
        $rollbackProgress['filterReloaded'] = true;
        $this->saveWizardState($state);
    }

    /**
     * Rollback dhcp_configured step - restore DHCP config and restart dnsmasq.
     *
     * @param array &$state State array
     * @param array $data Step data
     * @param Backend $backend Backend instance
     */
    private function rollbackDhcpConfigured(&$state, $data, Backend $backend)
    {
        $rollbackProgress = &$state['steps']['dhcp_configured']['data']['rollbackProgress'];
        $rollbackProgress = $rollbackProgress ?? [];

        // Restore DHCP config
        if (!empty($data['priorNoInterface']) || isset($data['priorNoInterface'])) {
            $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();
            $dnsmasq->dhcp->no_interface = $data['priorNoInterface'];
            $dnsmasq->serializeToConfig();
            $rollbackProgress['dhcpRestored'] = true;
        }

        // Save config
        Config::getInstance()->save();
        $rollbackProgress['configSaved'] = true;
        $this->saveWizardState($state);

        // Restart dnsmasq
        $cmdResult = $this->runConfigdCommand($backend, "template reload OPNsense/Dnsmasq", "Dnsmasq template reload (rollback)");
        if (!$cmdResult['okToContinue']) {
            $this->saveWizardState($state);
            throw new \RuntimeException("Dnsmasq template reload failed during rollback: " . ($cmdResult['error'] ?? 'unknown'));
        }
        $rollbackProgress['dnsmasqTemplateReloaded'] = true;
        $this->saveWizardState($state);

        $cmdResult = $this->runConfigdCommand($backend, "dnsmasq restart", "Dnsmasq restart (rollback)");
        if (!$cmdResult['okToContinue']) {
            $this->saveWizardState($state);
            throw new \RuntimeException("Dnsmasq restart failed during rollback: " . ($cmdResult['error'] ?? 'unknown'));
        }
        $rollbackProgress['dnsmasqRestarted'] = true;
        $this->saveWizardState($state);
    }

    /**
     * Rollback DHCP changes by restoring prior value.
     *
     * @param array $dhcpData DHCP data from step
     */
    private function rollbackDhcpChanges($dhcpData)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        if ($dhcpData['action'] === 'added_to_no_interface') {
            $dnsmasq->dhcp->no_interface = $dhcpData['priorNoInterface'];
        } elseif ($dhcpData['action'] === 'migrated_ranges') {
            foreach ($dhcpData['migratedRanges'] as $rangeUuid => $originalInterface) {
                if (isset($dnsmasq->dhcp_ranges->{$rangeUuid})) {
                    $dnsmasq->dhcp_ranges->{$rangeUuid}->interface = $originalInterface;
                }
            }
        }

        $dnsmasq->serializeToConfig();
    }

    // =========================================================================
    // MANUAL STEPS GENERATION
    // =========================================================================

    /**
     * Generate manual cleanup steps based on rollback progress.
     * Only includes steps that were NOT completed during rollback.
     *
     * @param array $state State array
     * @return array List of manual step descriptions
     */
    private function getManualStepsFromState($state)
    {
        $steps = [];
        $interface = $state['interface'];

        foreach ($state['steps'] as $stepName => $step) {
            $rollback = $step['data']['rollback'] ?? null;
            if (!$rollback || $rollback['outcome'] !== 'failed') {
                continue;
            }

            $data = $step['data'] ?? [];
            $rollbackProgress = $data['rollbackProgress'] ?? [];
            $forwardProgress = $data['forwardProgress'] ?? [];

            switch ($stepName) {
                case 'vrid_created':
                    // VRID needs deletion if it was configured and not deleted
                    if (!empty($forwardProgress['vridConfigured']) &&
                        empty($rollbackProgress['vridDeleted']) &&
                        !empty($data['vridUuid'])) {
                        $steps[] = "Delete VRID with UUID: {$data['vridUuid']} via Services > FreeVRRPd > VRIDs";
                    }
                    break;

                case 'ip_removed':
                    // Interface IP needs restoration if it was removed and not restored
                    if (!empty($forwardProgress['interfaceIpRemoved']) &&
                        empty($rollbackProgress['interfaceIpRestored'])) {
                        $steps[] = "Restore interface IP to {$state['before']['interfaceIp']}/{$state['before']['interfaceSubnet']} via Interfaces > " . strtoupper($interface);
                    }
                    // Runtime commands
                    if (!empty($rollbackProgress['configSaved']) &&
                        empty($rollbackProgress['interfaceReconfigured'])) {
                        $steps[] = "Run: configctl interface reconfigure {$interface}";
                    }
                    break;

                case 'freevrrpd_started':
                case 'ngeth_discovered':
                    $steps[] = "Run: configctl freevrrpd stop && configctl freevrrpd cleanup";
                    break;

                case 'interface_assigned':
                    // Interface assignment needs deletion if created and not deleted
                    if (!empty($forwardProgress['interfaceAssignmentCreated']) &&
                        empty($rollbackProgress['interfaceAssignmentDeleted']) &&
                        !empty($data['interfaceAssignmentKey'])) {
                        $steps[] = "Delete interface assignment '{$data['interfaceAssignmentKey']}' via Interfaces > Assignments";
                    }
                    break;

                case 'firewall_configured':
                    // Firewall rules need deletion if created and not deleted
                    if (!empty($forwardProgress['firewallRulesCreated']) &&
                        empty($rollbackProgress['firewallRulesDeleted']) &&
                        !empty($state['wizardToken'])) {
                        $steps[] = "Delete firewall rules containing [{$state['wizardToken']}] via Firewall > Rules";
                    }
                    // Runtime commands
                    if (!empty($rollbackProgress['configSaved']) &&
                        empty($rollbackProgress['filterReloaded'])) {
                        $steps[] = "Run: configctl filter reload";
                    }
                    break;

                case 'dhcp_configured':
                    // DHCP config needs restoration if modified and not restored
                    if (!empty($forwardProgress['dhcpModified']) &&
                        empty($rollbackProgress['dhcpRestored']) &&
                        isset($data['priorNoInterface'])) {
                        $steps[] = "Restore DHCP no_interface to: '{$data['priorNoInterface']}' via Services > Dnsmasq DHCP";
                    }
                    // Runtime commands
                    if (!empty($rollbackProgress['configSaved'])) {
                        if (empty($rollbackProgress['dnsmasqTemplateReloaded'])) {
                            $steps[] = "Run: configctl template reload OPNsense/Dnsmasq";
                        }
                        if (empty($rollbackProgress['dnsmasqRestarted'])) {
                            $steps[] = "Run: configctl dnsmasq restart";
                        }
                    }
                    break;
            }
        }

        return array_unique($steps);
    }

    // =========================================================================
    // EXISTING STATE HANDLING
    // =========================================================================

    /**
     * Handle existing wizard state from a prior run.
     *
     * @param array $existingState The loaded state from prior run
     * @param bool $forceCleanup If true, rollback and clear the prior state
     * @param bool $resume If true, attempt to resume from last completed step
     * @return array|null Returns array to stop and return response, null to continue with new run
     */
    private function handleExistingState(array $existingState, bool $forceCleanup, bool $resume): ?array
    {
        $interface = $existingState['interface'];

        switch ($existingState['state']) {
            case 'completed':
            case 'rolled_back':
                $this->clearWizardState($interface);
                return null;

            case 'rollback_partial':
                return [
                    'status' => 'warning',
                    'message' => 'Previous wizard run failed. Config was restored, but runtime cleanup failed.',
                    'previousState' => $existingState,
                    'manualSteps' => $existingState['rollbackError']['manualSteps'] ?? [],
                    'options' => ['forceCleanup'],
                    'hint' => 'Config is correct. Fix runtime with: configctl freevrrpd stop && configctl freevrrpd cleanup'
                ];

            case 'rollback_failed':
                return [
                    'status' => 'error',
                    'message' => 'Previous wizard run failed and could not be rolled back. Manual cleanup required.',
                    'previousState' => $existingState,
                    'manualSteps' => $this->getManualStepsFromState($existingState)
                ];

            case 'in_progress':
            case 'failed':
            case 'rolling_back':
                if (!$forceCleanup && !$resume) {
                    return [
                        'status' => 'warning',
                        'message' => 'Previous wizard run crashed or was interrupted. ' .
                                    'State: ' . $existingState['state'] . ', ' .
                                    'last update: ' . ($existingState['updatedAt'] ?? 'unknown'),
                        'requiresAction' => true,
                        'previousState' => $existingState,
                        'options' => ['forceCleanup', 'resume']
                    ];
                }

                if ($forceCleanup) {
                    $rollbackResult = $this->rollbackFromState($existingState);
                    if ($rollbackResult['success'] !== true) {
                        return [
                            'status' => 'error',
                            'message' => 'Cleanup of previous run failed.',
                            'manualSteps' => $rollbackResult['manualSteps']
                        ];
                    }
                    $this->clearWizardState($interface);
                    return null;
                }

                if ($resume) {
                    return [
                        'status' => 'error',
                        'message' => 'Resume not yet implemented. Use forceCleanup=1 to rollback and retry.'
                    ];
                }
                break;

            case 'completed_needs_repair':
                return [
                    'status' => 'warning',
                    'message' => 'Previous run completed config but runtime is unhealthy',
                    'previousState' => $existingState,
                    'options' => ['repair', 'forceCleanup']
                ];
        }

        return ['status' => 'error', 'message' => 'Unknown state: ' . $existingState['state']];
    }

    // =========================================================================
    // EXISTING HELPERS (preserved from original)
    // =========================================================================

    /**
     * Check if freevrrpd binary is installed
     * @return bool true if installed
     */
    private function isFreevrrpdInstalled()
    {
        return file_exists('/usr/local/sbin/freevrrpd');
    }

    /**
     * Check if VRID is already in use on an interface
     * @param int $vrid VRID to check
     * @param string $interface Interface name
     * @param string $excludeUuid Optional UUID to exclude (for updates)
     * @return bool true if VRID is already in use
     */
    private function isVridInUse($vrid, $interface, $excludeUuid = null)
    {
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        foreach ($model->vrids->vrid->iterateItems() as $uuid => $existingVrid) {
            if ($excludeUuid !== null && $uuid === $excludeUuid) {
                continue;
            }
            if ((int)$existingVrid->serverid === $vrid && (string)$existingVrid->interface === $interface) {
                return true;
            }
        }
        return false;
    }

    /**
     * Check if an IP address is in use on the network (not by us)
     * Uses arping to detect if another device responds
     * @param string $ip IP address to check
     * @param string $interface Interface to check from (device name)
     * @return array ['inUse' => bool, 'mac' => string|null]
     */
    private function checkIpInUse($ip, $interface)
    {
        // Use arping with a short timeout to check if IP responds
        // -c 1 = send 1 packet, -w 1 = 1 second timeout
        $cmd = "/usr/sbin/arping -c 1 -w 1 -I " . escapeshellarg($interface) . " " . escapeshellarg($ip) . " 2>&1";
        $output = [];
        $retval = 0;
        exec($cmd, $output, $retval);

        // arping returns 0 if reply received, 1 if no reply
        if ($retval === 0) {
            // Extract MAC address from output
            $mac = null;
            foreach ($output as $line) {
                if (preg_match('/\[([0-9a-fA-F:]+)\]/', $line, $matches)) {
                    $mac = $matches[1];
                    break;
                }
            }
            return ['inUse' => true, 'mac' => $mac];
        }

        return ['inUse' => false, 'mac' => null];
    }

    /**
     * Find the ngeth interface that has a specific VIP address.
     * If state is provided, updates heartbeat on each iteration.
     *
     * @param string $vip IP address to find
     * @param array|null &$state State array for heartbeat updates (optional)
     * @param int $maxAttempts Maximum number of attempts (default 10)
     * @param int $sleepSeconds Seconds to wait between attempts (default 2)
     * @return string|null interface name or null if not found
     */
    private function findNgethForVip($vip, &$state = null, $maxAttempts = 10, $sleepSeconds = 2)
    {
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            // Heartbeat: update state file each iteration to refresh updatedAt
            if ($state !== null && isset($state['steps']['wait_for_ngeth'])) {
                $state['steps']['wait_for_ngeth']['data']['currentAttempt'] = $attempt;
                $state['steps']['wait_for_ngeth']['data']['maxAttempts'] = $maxAttempts;
                $this->saveWizardState($state);
            }

            $output = [];
            exec('/sbin/ifconfig -l', $output);
            if (!empty($output[0])) {
                foreach (explode(' ', $output[0]) as $ifname) {
                    if (preg_match('/^ngeth\d+$/', $ifname)) {
                        $ifconfig_output = [];
                        exec("/sbin/ifconfig {$ifname} 2>/dev/null", $ifconfig_output);
                        $ifconfig_str = implode("\n", $ifconfig_output);
                        if (strpos($ifconfig_str, $vip) !== false) {
                            return $ifname;
                        }
                    }
                }
            }
            // Don't sleep after the last attempt
            if ($attempt < $maxAttempts) {
                sleep($sleepSeconds);
            }
        }
        return null;
    }

    /**
     * Check for conflicting DHCP configuration before wizard proceeds
     * @param string $interface OPNsense interface name (e.g., 'lan')
     * @return array ['valid' => bool, 'error' => string|null, 'hasAny' => bool, 'hasExplicit' => bool]
     */
    private function checkDhcpConfiguration($interface)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // If dnsmasq not enabled, no conflict possible
        if ((string)$dnsmasq->enable !== '1') {
            return ['valid' => true, 'error' => null, 'hasAny' => false, 'hasExplicit' => false];
        }

        $hasAnyRange = false;
        $hasExplicitRange = false;

        foreach ($dnsmasq->dhcp_ranges->iterateItems() as $range) {
            $rangeInterface = (string)$range->interface;
            if ($rangeInterface === '') {
                $hasAnyRange = true;
            } elseif ($rangeInterface === $interface) {
                $hasExplicitRange = true;
            }
        }

        if ($hasAnyRange && $hasExplicitRange) {
            return [
                'valid' => false,
                'error' => "Conflicting DHCP configuration detected: You have both 'Any' interface " .
                          "ranges and ranges explicitly bound to this interface. Please consolidate " .
                          "your DHCP ranges to use one approach before using the wizard.",
                'hasAny' => true,
                'hasExplicit' => true
            ];
        }

        return [
            'valid' => true,
            'error' => null,
            'hasAny' => $hasAnyRange,
            'hasExplicit' => $hasExplicitRange
        ];
    }

    /**
     * Disable DHCP on physical interface so ngeth (VIP) handles it
     * Handles two scenarios:
     * - "Any" ranges: Add physical interface to no_interface list
     * - Explicit ranges: Change range's interface to VRRP interface
     * @param string $interface OPNsense interface name (e.g., 'lan')
     * @param string $vrrpInterface VRRP interface key (e.g., 'opt_vrrp1') for explicit range migration
     * @return array ['success' => bool, 'message' => string, 'action' => string]
     */
    private function disableDhcpOnInterface($interface, $vrrpInterface = null)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // Check 1: Is dnsmasq enabled?
        if ((string)$dnsmasq->enable !== '1') {
            return [
                'success' => true,
                'message' => 'Dnsmasq not enabled - DHCP not modified',
                'action' => 'skipped'
            ];
        }

        // Categorize ranges
        $hasAnyRange = false;
        $explicitRanges = [];

        foreach ($dnsmasq->dhcp_ranges->iterateItems() as $uuid => $range) {
            $rangeInterface = (string)$range->interface;
            if ($rangeInterface === '') {
                $hasAnyRange = true;
            } elseif ($rangeInterface === $interface) {
                $explicitRanges[$uuid] = $range;
            }
        }

        // No DHCP ranges affect this interface
        if (!$hasAnyRange && empty($explicitRanges)) {
            return [
                'success' => true,
                'message' => "No DHCP range on {$interface} - not modified",
                'action' => 'skipped'
            ];
        }

        $actions = [];

        // Scenario A: "Any" ranges - add physical interface to no_interface
        if ($hasAnyRange) {
            $currentNoIf = (string)$dnsmasq->dhcp->no_interface;
            $noIfList = !empty($currentNoIf) ? explode(',', $currentNoIf) : [];

            if (!in_array($interface, $noIfList)) {
                $noIfList[] = $interface;
                $dnsmasq->dhcp->no_interface = implode(',', $noIfList);
                $actions[] = "Added {$interface} to DHCP exclusion list";
            } else {
                $actions[] = "{$interface} already in DHCP exclusion list";
            }
        }

        // Scenario B: Explicit ranges - change interface to VRRP interface
        if (!empty($explicitRanges)) {
            if (empty($vrrpInterface)) {
                return [
                    'success' => false,
                    'message' => "DHCP ranges are explicitly bound to {$interface} but no VRRP interface key provided",
                    'action' => 'error'
                ];
            }

            foreach ($explicitRanges as $uuid => $range) {
                $range->interface = $vrrpInterface;
                $actions[] = "Changed DHCP range to use VRRP interface ({$vrrpInterface})";
            }
        }

        $dnsmasq->serializeToConfig();

        return [
            'success' => true,
            'message' => implode('; ', $actions),
            'action' => 'configured'
        ];
    }

    /**
     * Re-enable DHCP on physical interface
     * Handles reversal of both scenarios:
     * - Scenario A: Remove interface from no_interface list
     * - Scenario B: Change explicit ranges back from VRRP interface to original interface
     * @param string $interface OPNsense interface name to restore DHCP to
     * @param string $vrrpInterface VRRP interface key to migrate ranges FROM (for Scenario B reversal)
     * @return array ['success' => bool, 'message' => string, 'action' => string]
     */
    private function enableDhcpOnInterface($interface, $vrrpInterface = null)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // If dnsmasq not enabled, nothing to do
        if ((string)$dnsmasq->enable !== '1') {
            return [
                'success' => true,
                'message' => 'Dnsmasq not enabled - no changes needed',
                'action' => 'skipped'
            ];
        }

        $actions = [];
        $madeChanges = false;

        // Scenario A reversal: Remove interface from no_interface list
        $currentNoIf = (string)$dnsmasq->dhcp->no_interface;
        if (!empty($currentNoIf)) {
            $noIfList = explode(',', $currentNoIf);
            $key = array_search($interface, $noIfList);
            if ($key !== false) {
                unset($noIfList[$key]);
                $dnsmasq->dhcp->no_interface = implode(',', $noIfList);
                $actions[] = "Removed {$interface} from DHCP exclusion list";
                $madeChanges = true;
            }
        }

        // Scenario B reversal: Change explicit ranges from VRRP interface back to original
        if (!empty($vrrpInterface)) {
            foreach ($dnsmasq->dhcp_ranges->iterateItems() as $uuid => $range) {
                if ((string)$range->interface === $vrrpInterface) {
                    $range->interface = $interface;
                    $actions[] = "Restored DHCP range from VRRP interface to {$interface}";
                    $madeChanges = true;
                }
            }
        }

        if (!$madeChanges) {
            return [
                'success' => true,
                'message' => "No DHCP changes needed for {$interface}",
                'action' => 'skipped'
            ];
        }

        $dnsmasq->serializeToConfig();

        return [
            'success' => true,
            'message' => implode('; ', $actions),
            'action' => 'restored'
        ];
    }

    /**
     * API endpoint to check if an IP is in use
     * @return array check result
     */
    public function checkIpConflictAction()
    {
        $ip = $this->request->getPost('ip', 'string', '');
        $interface = $this->request->getPost('interface', 'string', '');

        if (empty($ip)) {
            return ['status' => 'error', 'message' => 'IP address is required'];
        }

        // Get device name for interface
        $config = Config::getInstance()->object();
        $device = 'vtnet0'; // fallback

        if (!empty($interface) && isset($config->interfaces->$interface)) {
            $device = (string)$config->interfaces->$interface->{'if'};
        }

        $result = $this->checkIpInUse($ip, $device);

        return [
            'status' => 'ok',
            'ip' => $ip,
            'inUse' => $result['inUse'],
            'mac' => $result['mac'],
            'warning' => $result['inUse'] ? "IP $ip is already in use on the network (MAC: {$result['mac']})" : null
        ];
    }

    /**
     * Get list of configured VRIDs for teardown wizard
     * @return array vrids data
     */
    public function getVridsAction()
    {
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        $vrids = [];

        foreach ($model->vrids->vrid->iterateItems() as $uuid => $vrid) {
            $vrids[] = [
                'uuid' => $uuid,
                'serverid' => (string)$vrid->serverid,
                'interface' => (string)$vrid->interface,
                'addresses' => (string)$vrid->addresses,
                'description' => (string)$vrid->description,
                'enabled' => (string)$vrid->enabled
            ];
        }

        return ['vrids' => $vrids];
    }

    /**
     * Get list of interfaces with their current IPs
     * @return array interfaces data
     */
    public function getInterfacesAction()
    {
        $config = Config::getInstance()->object();
        $interfaces = [];

        if (isset($config->interfaces)) {
            foreach ($config->interfaces->children() as $ifname => $ifconfig) {
                if ($ifname === 'lo0') {
                    continue;
                }
                $ipaddr = (string)$ifconfig->ipaddr;
                $subnet = (string)$ifconfig->subnet;

                // Skip DHCP or empty interfaces
                if (empty($ipaddr) || $ipaddr === 'dhcp') {
                    continue;
                }

                $interfaces[] = [
                    'id' => $ifname,
                    'name' => !empty((string)$ifconfig->descr) ? (string)$ifconfig->descr : strtoupper($ifname),
                    'ipaddr' => $ipaddr,
                    'subnet' => $subnet,
                    'device' => (string)$ifconfig->if
                ];
            }
        }

        return ['interfaces' => $interfaces];
    }

    /**
     * Preview what will change in a convertToVip operation
     * @return array preview data
     */
    public function previewConvertToVipAction()
    {
        $interface = $this->request->getPost('interface', 'string', '');
        $newIp = $this->request->getPost('newIp', 'string', '');
        $newSubnet = $this->request->getPost('newSubnet', 'string', '24');
        $vrid = $this->request->getPost('vrid', 'int', 1);

        if (empty($interface) || empty($newIp)) {
            return ['status' => 'error', 'message' => 'Interface and new IP are required'];
        }

        if ($vrid < 1 || $vrid > 255) {
            return ['status' => 'error', 'message' => 'VRID must be between 1 and 255'];
        }

        // Check if freevrrpd is installed
        if (!$this->isFreevrrpdInstalled()) {
            return ['status' => 'error', 'message' => 'freevrrpd is not installed. Please install the freevrrpd package first.'];
        }

        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$interface;

        if (!$ifconfig) {
            return ['status' => 'error', 'message' => 'Interface not found'];
        }

        // Check if VRID is already in use on this interface
        if ($this->isVridInUse($vrid, $interface)) {
            return ['status' => 'error', 'message' => "VRID {$vrid} is already in use on interface {$interface}. Please choose a different VRID."];
        }

        // Early check for conflicting DHCP configuration
        $dhcpCheck = $this->checkDhcpConfiguration($interface);
        if (!$dhcpCheck['valid']) {
            return ['status' => 'error', 'message' => $dhcpCheck['error']];
        }

        $currentIp = (string)$ifconfig->ipaddr;
        $currentSubnet = (string)$ifconfig->subnet;
        $device = (string)$ifconfig->{'if'};

        // Check if new IP is already in use
        $newIpCheck = $this->checkIpInUse($newIp, $device);
        $warnings = [];

        if ($newIpCheck['inUse']) {
            $warnings[] = "WARNING: IP $newIp is already in use on the network (MAC: {$newIpCheck['mac']})";
        }

        // Build list of changes including DHCP handling
        $changes = [
            "Interface $interface IP will change from $currentIp to $newIp",
            "VRRP VIP will be created with address $currentIp/$currentSubnet"
        ];

        if ($dhcpCheck['hasAny']) {
            $changes[] = "DHCP: Physical interface will be excluded from serving DHCP (ngeth will serve with VIP as gateway)";
        } elseif ($dhcpCheck['hasExplicit']) {
            $changes[] = "DHCP: Ranges bound to this interface will be migrated to VRRP interface";
        }

        return [
            'status' => 'ok',
            'preview' => [
                'interface' => $interface,
                'currentIp' => $currentIp . '/' . $currentSubnet,
                'newInterfaceIp' => $newIp . '/' . $newSubnet,
                'vipAddress' => $currentIp . '/' . $currentSubnet,
                'changes' => $changes,
                'warnings' => $warnings,
                'hasConflict' => $newIpCheck['inUse'],
                'dhcpHandling' => $dhcpCheck['hasAny'] ? 'exclude_physical' : ($dhcpCheck['hasExplicit'] ? 'migrate_ranges' : 'none')
            ]
        ];
    }

    /**
     * Convert interface IP to VRRP VIP with state machine and failure handling.
     * @return array result
     */
    public function convertToVipAction()
    {
        $interface = $this->request->getPost('interface', 'string', '');
        // NOTE: newIp/newSubnet removed - wizard now removes the IP entirely instead of changing it
        // TODO: Future enhancement could offer to create a management interface
        $vrid = $this->request->getPost('vrid', 'int', 1);
        $priority = $this->request->getPost('priority', 'int', 100);
        $password = $this->request->getPost('password', 'string', '');

        syslog(LOG_DEBUG, "freevrrpd wizard: convertToVip called - interface={$interface} vrid={$vrid}");

        // Input validation
        if (empty($interface)) {
            syslog(LOG_DEBUG, "freevrrpd wizard: validation failed - interface empty");
            return ['status' => 'error', 'message' => 'Interface is required'];
        }

        if ($vrid < 1 || $vrid > 255) {
            syslog(LOG_DEBUG, "freevrrpd wizard: validation failed - invalid VRID {$vrid}");
            return ['status' => 'error', 'message' => 'VRID must be between 1 and 255'];
        }

        // Strict format validation before using in paths/commands
        if (!preg_match('/^[a-z0-9_]+$/', $interface)) {
            syslog(LOG_DEBUG, "freevrrpd wizard: validation failed - invalid interface format '{$interface}'");
            return ['status' => 'error', 'message' => 'Invalid interface name format'];
        }

        // Verify interface exists in config
        $config = Config::getInstance()->object();
        if (!isset($config->interfaces->$interface)) {
            syslog(LOG_DEBUG, "freevrrpd wizard: validation failed - interface '{$interface}' not found");
            return ['status' => 'error', 'message' => "Interface '{$interface}' does not exist"];
        }

        // Acquire lock
        $lockResult = $this->acquireWizardLock($interface);

        if (isset($lockResult['error'])) {
            if ($lockResult['error'] === 'lock_open_failed') {
                syslog(LOG_ERR, "freevrrpd wizard: lock file open failed for {$interface}");
                return [
                    'status' => 'error',
                    'message' => 'Cannot acquire wizard lock: failed to open lock file. Check filesystem permissions.',
                    'lockPath' => $lockResult['path'] ?? null
                ];
            }

            if ($lockResult['error'] === 'lock_held') {
                syslog(LOG_DEBUG, "freevrrpd wizard: lock held by another process for {$interface}");
                return [
                    'status' => 'error',
                    'message' => 'Wizard is already running for this interface. Wait for it to complete.',
                    'lockHeld' => true
                ];
            }

            syslog(LOG_ERR, "freevrrpd wizard: lock error for {$interface}: " . ($lockResult['error'] ?? 'unknown'));
            return [
                'status' => 'error',
                'message' => 'Cannot acquire wizard lock: ' . ($lockResult['error'] ?? 'unknown error')
            ];
        }

        syslog(LOG_DEBUG, "freevrrpd wizard: lock acquired for {$interface}");

        try {
            return $this->executeConvertToVip($interface, $vrid, $priority, $password);
        } finally {
            $this->releaseWizardLock($lockResult);
            syslog(LOG_DEBUG, "freevrrpd wizard: lock released for {$interface}");
        }
    }

    /**
     * Execute the convertToVip operation with state tracking.
     *
     * The wizard removes the IP from the physical interface entirely (not changes it)
     * and creates an ngeth interface with the VIP. User must have alternate access
     * (management interface, console, or reconnect via VIP after completion).
     *
     * @param string $interface Interface name
     * @param int $vrid VRID number
     * @param int $priority Priority value
     * @param string $password VRRP password
     * @return array Result
     */
    private function executeConvertToVip($interface, $vrid, $priority, $password)
    {
        // Parse request flags
        $forceCleanup = (bool)$this->request->getPost('forceCleanup', 'int', 0);
        $resume = (bool)$this->request->getPost('resume', 'int', 0);

        // Check for existing state
        $existingState = $this->loadWizardState($interface);
        if ($existingState !== null) {
            $stateResult = $this->handleExistingState($existingState, $forceCleanup, $resume);
            if ($stateResult !== null) {
                return $stateResult;
            }
        }

        // Run preflight (no state file yet)
        $preflight = $this->runPreflight($interface, $vrid);
        if (!$preflight['valid']) {
            syslog(LOG_DEBUG, "freevrrpd wizard: preflight failed for {$interface}: " . implode(', ', $preflight['errors']));
            return [
                'status' => 'error',
                'message' => 'Preflight validation failed',
                'errors' => $preflight['errors']
            ];
        }

        // Get current values for "before" data
        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$interface;
        $currentIp = (string)$ifconfig->ipaddr;
        $currentSubnet = (string)$ifconfig->subnet;

        // Generate unique wizard token
        $wizardToken = sprintf('FreeVRRPd-%s-%s-%s',
            $interface,
            gmdate('Ymd-His'),
            substr(bin2hex(random_bytes(4)), 0, 8)
        );

        // Initialize state with restructured steps:
        // 1. vrid_created - Create VRID only (no interface assignment or firewall rules yet)
        // 2. ip_removed - Remove IP from physical interface entirely
        // 3. interface_reconfigured - Apply the IP removal
        // 4. freevrrpd_started - Start freevrrpd
        // 5. ngeth_discovered - Query ngctl for actual interface name
        // 6. interface_assigned - Create interface assignment with correct ngeth name
        // 7. firewall_configured - Create firewall rules
        // 8. filter_reloaded - Apply firewall rules
        // 9. dhcp_configured - Handle DHCP
        $state = [
            'version' => 1,
            'interface' => $interface,
            'state' => 'in_progress',
            'startedAt' => gmdate('c'),
            'updatedAt' => gmdate('c'),
            'error' => null,
            'wizardToken' => $wizardToken,
            'params' => [
                // NOTE: newIp/newSubnet removed - IP is removed entirely, not changed
                'vrid' => $vrid,
                'priority' => $priority,
                'password' => $password
            ],
            'before' => [
                'interfaceIp' => $currentIp,
                'interfaceSubnet' => $currentSubnet
            ],
            'steps' => [
                'preflight' => ['state' => 'completed', 'data' => []],
                'vrid_created' => ['state' => 'pending', 'data' => []],
                'ip_removed' => ['state' => 'pending', 'data' => []],
                'interface_reconfigured' => ['state' => 'pending', 'data' => []],
                'freevrrpd_started' => ['state' => 'pending', 'data' => []],
                'ngeth_discovered' => ['state' => 'pending', 'data' => ['expectedVip' => $currentIp]],
                'interface_assigned' => ['state' => 'pending', 'data' => []],
                'firewall_configured' => ['state' => 'pending', 'data' => []],
                'filter_reloaded' => ['state' => 'pending', 'data' => []],
                'dhcp_configured' => ['state' => 'pending', 'data' => []]
            ]
        ];
        $this->saveWizardState($state);

        try {
            $backend = new Backend();

            // Step 1: vrid_created - Create VRID only (no interface assignment or firewall rules)
            $this->updateStepState($state, 'vrid_created', 'in_progress');
            $vridData = $this->createVridOnly($state);
            $this->updateStepState($state, 'vrid_created', 'completed', $vridData);

            // Step 2: ip_removed - Remove IP from physical interface entirely
            $this->updateStepState($state, 'ip_removed', 'in_progress');
            $this->removeInterfaceIp($state);
            $this->updateStepState($state, 'ip_removed', 'completed');

            // Step 3: interface_reconfigured - Apply the IP removal
            $this->updateStepState($state, 'interface_reconfigured', 'in_progress');

            // CRITICAL: interface_configure only flushes IPs when ipaddr is NOT empty.
            // Since we set ipaddr to empty/none, we must call interface_reset with the
            // OLD config first (where ipaddr WAS set) to flush the existing IP.
            // This mirrors what the UI does in interfaces.php.
            //
            // Legacy interfaces.inc functions need the $config global as array (not MVC object).
            // config.inc sets global $config = parse_config() which returns the array.
            require_once '/usr/local/etc/inc/config.inc';
            require_once '/usr/local/etc/inc/util.inc';
            require_once '/usr/local/etc/inc/interfaces.inc';

            $configObj = Config::getInstance()->object();
            $realif = (string)$configObj->interfaces->$interface->{'if'};
            $oldConfig = [
                'ifcfg' => [
                    'ipaddr' => $state['before']['interfaceIp'],
                    'subnet' => $state['before']['interfaceSubnet'],
                    'realif' => $realif,
                    'realifv6' => $realif,
                ],
                'ppps' => []
            ];

            // Call interface_reset with old config and suspend=false to flush the IP
            syslog(LOG_NOTICE, "freevrrpd wizard: calling interface_reset for $interface ($realif)");
            try {
                interface_reset($interface, $oldConfig, false);
                syslog(LOG_NOTICE, "freevrrpd wizard: interface_reset completed for $interface");
            } catch (\Throwable $e) {
                syslog(LOG_ERR, "freevrrpd wizard: interface_reset failed: " . $e->getMessage());
                throw $e;
            }

            // Now apply the new config via configd
            $cmdResult = $this->reconfigureInterface($backend, $interface);
            if (!$cmdResult['okToContinue']) {
                throw new \RuntimeException($cmdResult['error'] ?? 'interface reconfigure failed');
            }
            $this->updateStepState($state, 'interface_reconfigured', 'completed');

            // Step 4: freevrrpd_started - Start freevrrpd
            $this->updateStepState($state, 'freevrrpd_started', 'in_progress');
            $cmdResult = $this->runConfigdCommand($backend, "template reload OPNsense/Freevrrpd", "Template reload");
            if (!$cmdResult['okToContinue']) {
                throw new \RuntimeException($cmdResult['error'] ?? 'template reload failed');
            }
            $cmdResult = $this->runConfigdCommand($backend, "freevrrpd restart", "Freevrrpd restart");
            if (!$cmdResult['okToContinue']) {
                throw new \RuntimeException($cmdResult['error'] ?? 'freevrrpd restart failed');
            }
            // Verify effect
            $statusCheck = $this->verifyServiceRunning('freevrrpd');
            if (!$statusCheck['running']) {
                throw new \RuntimeException("freevrrpd restart completed but service not running");
            }
            $this->updateStepState($state, 'freevrrpd_started', 'completed');

            // Step 5: ngeth_discovered - Query ngctl for actual ngeth name
            // This is critical: we can't know the ngeth name until freevrrpd creates it
            $this->updateStepState($state, 'ngeth_discovered', 'in_progress');
            $ngethDevice = $this->discoverNgethDevice($vrid, $state);
            if (!$ngethDevice) {
                throw new \Exception("ngeth interface for VRID {$vrid} not found after 20 seconds");
            }
            $this->updateStepState($state, 'ngeth_discovered', 'completed', ['discoveredNgeth' => $ngethDevice]);

            // Step 6: interface_assigned - Create interface assignment with correct ngeth name
            $this->updateStepState($state, 'interface_assigned', 'in_progress');
            $ifkey = $this->createInterfaceAssignment($state, $ngethDevice);
            $this->updateStepState($state, 'interface_assigned', 'completed', ['interfaceAssignmentKey' => $ifkey]);

            // Step 7: firewall_configured - Create firewall rules
            $this->updateStepState($state, 'firewall_configured', 'in_progress');
            $this->createFirewallRulesForNgeth($state, $ngethDevice, $ifkey);
            $this->updateStepState($state, 'firewall_configured', 'completed');

            // Step 8: filter_reloaded - Apply firewall rules
            $this->updateStepState($state, 'filter_reloaded', 'in_progress');
            $cmdResult = $this->runConfigdCommand($backend, "filter reload", "Filter reload");
            if (!$cmdResult['okToContinue']) {
                throw new \RuntimeException($cmdResult['error'] ?? 'filter reload failed');
            }
            $this->updateStepState($state, 'filter_reloaded', 'completed');

            // Step 9: dhcp_configured - Handle DHCP (disable on physical interface)
            $dhcpNeedsModification = $this->willModifyDhcp($interface);
            if ($dhcpNeedsModification) {
                $this->updateStepState($state, 'dhcp_configured', 'in_progress');
                $dhcpData = $this->configureDhcpForVrrp($state);
                $cmdResult = $this->runConfigdCommand($backend, "template reload OPNsense/Dnsmasq", "Dnsmasq template reload");
                if (!$cmdResult['okToContinue']) {
                    throw new \RuntimeException($cmdResult['error'] ?? 'dnsmasq template reload failed');
                }
                $cmdResult = $this->runConfigdCommand($backend, "dnsmasq restart", "Dnsmasq restart");
                if (!$cmdResult['okToContinue']) {
                    throw new \RuntimeException($cmdResult['error'] ?? 'dnsmasq restart failed');
                }
                $statusCheck = $this->verifyServiceRunning('dnsmasq');
                if (!$statusCheck['running']) {
                    throw new \RuntimeException("dnsmasq restart completed but service not running");
                }
                $this->updateStepState($state, 'dhcp_configured', 'completed', $dhcpData);
            } else {
                $this->updateStepState($state, 'dhcp_configured', 'skipped');
            }

            // Post-completion health verification
            // Collect step data for health check
            $configData = [
                'vridUuid' => $vridData['vridUuid'] ?? null,
                'dhcp' => ['modified' => $dhcpNeedsModification]
            ];
            $healthCheck = $this->verifyRuntimeHealth($ngethDevice, $currentIp, $configData, $backend);

            if (!$healthCheck['healthy']) {
                $state['state'] = 'completed_needs_repair';
                $state['healthCheck'] = $healthCheck;
                $this->saveWizardState($state);

                return [
                    'status' => 'warning',
                    'message' => 'Configuration applied but runtime health check failed. ' .
                                'The system may need manual verification or service restart.',
                    'vridUuid' => $vridData['vridUuid'],
                    'ngethDevice' => $ngethDevice,
                    'vipAddress' => $currentIp . '/' . $currentSubnet,
                    'healthIssues' => $healthCheck['issues'],
                    'repairHint' => 'Try: configctl freevrrpd restart && configctl filter reload'
                ];
            }

            // Full success - clear state file
            $state['state'] = 'completed';
            $this->saveWizardState($state);
            $this->clearWizardState($interface);

            syslog(LOG_INFO, "freevrrpd wizard: convertToVip completed successfully for {$interface}");
            return [
                'status' => 'ok',
                'message' => 'Successfully converted interface IP to VRRP VIP. Physical interface IP removed.',
                'vridUuid' => $vridData['vridUuid'],
                'ngethDevice' => $ngethDevice,
                'vipAddress' => $currentIp . '/' . $currentSubnet,
                'note' => 'Physical interface no longer has an IP in this subnet. Reconnect via VIP or management interface.'
            ];

        } catch (\Exception $e) {
            // Mark current step as failed
            $failedStep = null;
            foreach ($state['steps'] as $stepName => &$step) {
                if ($step['state'] === 'in_progress') {
                    $step['state'] = 'failed';
                    $failedStep = $stepName;
                    break;
                }
            }
            unset($step);

            syslog(LOG_WARNING, "freevrrpd wizard: convertToVip failed for {$interface} at step {$failedStep}: " . $e->getMessage());

            $state['state'] = 'failed';
            $state['error'] = $e->getMessage();
            $this->saveWizardState($state);

            // Attempt rollback
            syslog(LOG_WARNING, "freevrrpd wizard: attempting rollback for {$interface}");
            $rollbackResult = $this->rollbackFromState($state);

            if ($rollbackResult['success'] === true) {
                $state['state'] = 'rolled_back';
                $this->saveWizardState($state);
                $this->clearWizardState($interface);
                syslog(LOG_WARNING, "freevrrpd wizard: rollback completed for {$interface}");
                return [
                    'status' => 'error',
                    'message' => 'Failed: ' . $e->getMessage() . '. Changes rolled back.',
                    'rolledBack' => true,
                    'stepsRolledBack' => $rollbackResult['rolledBack']
                ];
            } elseif ($rollbackResult['success'] === 'partial') {
                $state['state'] = 'rollback_partial';
                $this->saveWizardState($state);
                syslog(LOG_ERR, "freevrrpd wizard: rollback partial for {$interface} - config restored but runtime cleanup failed");
                return [
                    'status' => 'warning',
                    'message' => 'Failed: ' . $e->getMessage() . '. Config restored, but runtime cleanup failed.',
                    'configRestored' => true,
                    'runtimeCleanupFailed' => $rollbackResult['failed'],
                    'manualSteps' => $rollbackResult['manualSteps'],
                    'hint' => 'Config is correct. Try: configctl freevrrpd stop && configctl freevrrpd cleanup'
                ];
            } else {
                $state['state'] = 'rollback_failed';
                $this->saveWizardState($state);
                syslog(LOG_ERR, "freevrrpd wizard: rollback FAILED for {$interface} - manual intervention required");
                return [
                    'status' => 'error',
                    'message' => 'Failed and rollback incomplete. Manual intervention required.',
                    'failureReason' => $e->getMessage(),
                    'rollbackFailed' => $rollbackResult['failed'],
                    'manualSteps' => $rollbackResult['manualSteps']
                ];
            }
        }
    }

    /**
     * Check DHCP configuration for teardown - ensures we won't create a conflicting state
     * @param string $targetInterface Physical interface DHCP will be restored to
     * @param string $vrrpInterface VRRP interface that ranges might be bound to
     * @return array ['valid' => bool, 'error' => string|null]
     */
    private function checkDhcpConfigurationForTeardown($targetInterface, $vrrpInterface)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // If dnsmasq not enabled, no conflict possible
        if ((string)$dnsmasq->enable !== '1') {
            return ['valid' => true, 'error' => null];
        }

        $hasAnyRange = false;
        $hasExplicitPhysical = false;
        $hasExplicitVrrp = false;

        foreach ($dnsmasq->dhcp_ranges->iterateItems() as $range) {
            $rangeInterface = (string)$range->interface;
            if ($rangeInterface === '') {
                $hasAnyRange = true;
            } elseif ($rangeInterface === $targetInterface) {
                $hasExplicitPhysical = true;
            } elseif (!empty($vrrpInterface) && $rangeInterface === $vrrpInterface) {
                $hasExplicitVrrp = true;
            }
        }

        // After teardown, VRRP-bound ranges become physical-bound
        // Check if that would create a conflict with "Any" ranges
        if ($hasAnyRange && ($hasExplicitPhysical || $hasExplicitVrrp)) {
            return [
                'valid' => false,
                'error' => "Conflicting DHCP configuration detected: After teardown, you would have both 'Any' " .
                          "interface ranges and ranges explicitly bound to {$targetInterface}. Please consolidate " .
                          "your DHCP ranges before using the teardown wizard."
            ];
        }

        return ['valid' => true, 'error' => null];
    }

    /**
     * Preview what will change in a convertFromVip operation
     * @return array preview data
     */
    public function previewConvertFromVipAction()
    {
        $vridUuid = $this->request->getPost('vridUuid', 'string', '');
        $targetInterface = $this->request->getPost('targetInterface', 'string', '');

        if (empty($vridUuid) || empty($targetInterface)) {
            return ['status' => 'error', 'message' => 'VRID and target interface are required'];
        }

        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        $vridNode = $model->vrids->vrid->{$vridUuid};

        if ($vridNode === null) {
            return ['status' => 'error', 'message' => 'VRID not found'];
        }

        $vipAddress = (string)$vridNode->addresses;
        $parts = explode('/', $vipAddress);
        $vipIp = $parts[0];

        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$targetInterface;

        if (!$ifconfig) {
            return ['status' => 'error', 'message' => 'Target interface not found'];
        }

        // Find VRRP interface key for conflict check
        $ngethInterface = $this->findNgethForVip($vipIp);
        $vrrpInterfaceKey = null;
        if ($ngethInterface) {
            foreach ($config->interfaces->children() as $ifkey => $ifcfg) {
                if ((string)$ifcfg->{'if'} === $ngethInterface) {
                    $vrrpInterfaceKey = $ifkey;
                    break;
                }
            }
        }

        // Early check for DHCP conflicts that teardown would create
        $dhcpCheck = $this->checkDhcpConfigurationForTeardown($targetInterface, $vrrpInterfaceKey);
        if (!$dhcpCheck['valid']) {
            return ['status' => 'error', 'message' => $dhcpCheck['error']];
        }

        $currentIfIp = (string)$ifconfig->ipaddr;

        return [
            'status' => 'ok',
            'preview' => [
                'vridUuid' => $vridUuid,
                'vipAddress' => $vipAddress,
                'targetInterface' => $targetInterface,
                'currentInterfaceIp' => $currentIfIp,
                'changes' => [
                    "VRRP VIP $vipAddress will be removed",
                    "Interface $targetInterface IP will change from $currentIfIp to $vipAddress"
                ]
            ]
        ];
    }

    /**
     * Remove VIP and assign to interface with locking.
     * @return array result
     */
    public function convertFromVipAction()
    {
        $vridUuid = $this->request->getPost('vridUuid', 'string', '');
        $targetInterface = $this->request->getPost('targetInterface', 'string', '');

        if (empty($vridUuid) || empty($targetInterface)) {
            return ['status' => 'error', 'message' => 'VRID and target interface are required'];
        }

        // Strict format validation before using in paths/commands
        if (!preg_match('/^[a-z0-9_]+$/', $targetInterface)) {
            return ['status' => 'error', 'message' => 'Invalid interface name format'];
        }

        // Verify interface exists in config
        $config = Config::getInstance()->object();
        if (!isset($config->interfaces->$targetInterface)) {
            return ['status' => 'error', 'message' => "Interface '{$targetInterface}' does not exist"];
        }

        // Acquire lock
        $lockResult = $this->acquireWizardLock($targetInterface);

        if (isset($lockResult['error'])) {
            if ($lockResult['error'] === 'lock_open_failed') {
                return [
                    'status' => 'error',
                    'message' => 'Cannot acquire wizard lock: failed to open lock file. Check filesystem permissions.',
                    'lockPath' => $lockResult['path'] ?? null
                ];
            }

            if ($lockResult['error'] === 'lock_held') {
                return [
                    'status' => 'error',
                    'message' => 'Wizard is already running for this interface. Wait for it to complete.',
                    'lockHeld' => true
                ];
            }

            return [
                'status' => 'error',
                'message' => 'Cannot acquire wizard lock: ' . ($lockResult['error'] ?? 'unknown error')
            ];
        }

        try {
            return $this->executeConvertFromVip($vridUuid, $targetInterface);
        } finally {
            $this->releaseWizardLock($lockResult);
        }
    }

    /**
     * Execute the convertFromVip operation.
     *
     * @param string $vridUuid VRID UUID
     * @param string $targetInterface Target interface name
     * @return array Result
     */
    private function executeConvertFromVip($vridUuid, $targetInterface)
    {
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        $vridNode = $model->vrids->vrid->{$vridUuid};

        if ($vridNode === null) {
            return ['status' => 'error', 'message' => 'VRID not found'];
        }

        // Parse VIP address
        $vipAddress = (string)$vridNode->addresses;
        $parts = explode('/', $vipAddress);
        $vipIp = $parts[0];
        $vipSubnet = isset($parts[1]) ? $parts[1] : '24';

        // Store VRID data for rollback
        $vridData = [
            'enabled' => (string)$vridNode->enabled,
            'description' => (string)$vridNode->description,
            'serverid' => (string)$vridNode->serverid,
            'interface' => (string)$vridNode->interface,
            'priority' => (string)$vridNode->priority,
            'addresses' => (string)$vridNode->addresses,
            'password' => (string)$vridNode->password,
            'usevmac' => (string)$vridNode->usevmac,
            'sendgratuitousarp' => (string)$vridNode->sendgratuitousarp,
            'monitoredcircuits' => (string)$vridNode->monitoredcircuits
        ];

        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$targetInterface;

        if (!$ifconfig) {
            return ['status' => 'error', 'message' => 'Target interface not found'];
        }

        $originalIfIp = (string)$ifconfig->ipaddr;
        $originalIfSubnet = (string)$ifconfig->subnet;

        // Find ngeth interface for this VIP before we delete anything
        // Use null for state since we're not tracking state in convertFromVip
        $ngethInterface = $this->findNgethForVip($vipIp, null);

        // Find the VRRP interface assignment key BEFORE deleting (needed for DHCP restoration)
        $vrrpInterfaceKey = null;
        if ($ngethInterface) {
            foreach ($config->interfaces->children() as $ifkey => $ifcfg) {
                if ((string)$ifcfg->{'if'} === $ngethInterface) {
                    $vrrpInterfaceKey = $ifkey;
                    break;
                }
            }
        }

        // Early check for DHCP conflicts that teardown would create
        $dhcpCheck = $this->checkDhcpConfigurationForTeardown($targetInterface, $vrrpInterfaceKey);
        if (!$dhcpCheck['valid']) {
            return ['status' => 'error', 'message' => $dhcpCheck['error']];
        }

        try {
            // Step 1: Delete firewall rules for this ngeth interface
            if ($ngethInterface) {
                require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';
                freevrrpd_delete_firewall_rules($ngethInterface);
            }

            // Step 2: Delete VRID
            $model->vrids->vrid->del($vridUuid);
            $model->serializeToConfig();

            // Step 3: Change interface IP to VIP address
            $ifconfig->ipaddr = $vipIp;
            $ifconfig->subnet = $vipSubnet;

            // Step 4: Save config
            Config::getInstance()->save();

            // Step 5: Reload VRRP (to remove VIP) and firewall
            $backend = new Backend();
            $cmdResult = $this->runConfigdCommand($backend, "template reload OPNsense/Freevrrpd", "Template reload");
            $cmdResult = $this->runConfigdCommand($backend, "freevrrpd restart", "Freevrrpd restart");
            $cmdResult = $this->runConfigdCommand($backend, "filter reload", "Filter reload");

            // Step 6: Reconfigure interface
            $cmdResult = $this->reconfigureInterface($backend, $targetInterface);

            // Step 7: Re-enable DHCP on physical interface
            // Pass VRRP interface key for Scenario B reversal (migrate ranges back)
            $dhcpResult = $this->enableDhcpOnInterface($targetInterface, $vrrpInterfaceKey);
            if ($dhcpResult['action'] === 'restored') {
                Config::getInstance()->save();
                $this->runConfigdCommand($backend, "template reload OPNsense/Dnsmasq", "Dnsmasq template reload");
                $this->runConfigdCommand($backend, "dnsmasq restart", "Dnsmasq restart");
            }

            return [
                'status' => 'ok',
                'message' => 'Successfully removed VIP and assigned to interface',
                'newInterfaceIp' => $vipIp . '/' . $vipSubnet,
                'dhcp' => $dhcpResult
            ];

        } catch (\Exception $e) {
            // Rollback: restore VRID
            $model = new \OPNsense\Freevrrpd\Freevrrpd();
            $vridNode = $model->vrids->vrid->add();
            foreach ($vridData as $key => $value) {
                $vridNode->$key = $value;
            }
            $model->serializeToConfig();

            // Restore interface IP
            $config = Config::getInstance()->object();
            $ifconfig = $config->interfaces->$targetInterface;
            $ifconfig->ipaddr = $originalIfIp;
            $ifconfig->subnet = $originalIfSubnet;

            Config::getInstance()->save();

            // Restore services
            $backend = new Backend();
            $this->runConfigdCommand($backend, "template reload OPNsense/Freevrrpd", "Template reload (rollback)");
            $this->runConfigdCommand($backend, "freevrrpd restart", "Freevrrpd restart (rollback)");
            $this->reconfigureInterface($backend, $targetInterface);

            return [
                'status' => 'error',
                'message' => 'Failed to convert: ' . $e->getMessage() . '. Changes rolled back.'
            ];
        }
    }
}
