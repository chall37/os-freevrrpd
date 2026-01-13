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
     * @param string $interface Interface name (already validated)
     * @param string $newIp New IP address
     * @param int $vrid VRID number
     * @return array ['valid' => bool, 'errors' => array, 'warnings' => array]
     */
    private function runPreflight($interface, $newIp, $vrid)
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

        // New IP not in use (optional ARP check)
        if ($ifconfig) {
            $device = (string)$ifconfig->{'if'};
            $ipCheck = $this->checkIpInUse($newIp, $device);
            if ($ipCheck['inUse']) {
                $errors[] = "IP {$newIp} is already in use (MAC: {$ipCheck['mac']})";
            }
        }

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

        // Session drop warning
        if ($ifconfig) {
            $currentIp = (string)$ifconfig->ipaddr;
            $serverAddr = $_SERVER['SERVER_ADDR'] ?? '';

            // Always warn that IP is changing
            $warnings[] = [
                'type' => 'ip_change',
                'message' => "This wizard changes the interface IP from {$currentIp} to {$newIp}. " .
                            "If your session drops, reconnect via {$newIp}.",
                'reconnectIp' => $newIp
            ];

            // Add specific "WILL drop" warning if connected via this IP
            if ($serverAddr === $currentIp) {
                $warnings[] = [
                    'type' => 'session_will_drop',
                    'message' => "You are connected to {$currentIp}. Your session WILL drop.",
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

    /**
     * Commit all config changes with early identifier persistence.
     * THREE PHASES:
     * 1. Allocate identifiers and persist (before any mutations)
     * 2. Apply all mutations
     * 3. Save config
     *
     * @param array &$state State array (modified in place)
     * @return array Step data including vridUuid, interfaceAssignmentKey, dhcp info
     */
    private function commitConfigChanges(&$state)
    {
        $config = Config::getInstance()->object();
        $interface = $state['interface'];
        $params = $state['params'];
        $wizardToken = $state['wizardToken'];

        // Step data and forward progress tracking
        $stepData = &$state['steps']['config_committed']['data'];
        $progress = &$stepData['forwardProgress'];
        $progress = [];

        // =====================================================================
        // PHASE 1: ALLOCATE IDENTIFIERS AND PERSIST (no config mutations yet)
        // =====================================================================

        // 1a. Capture DHCP prior state BEFORE any modifications
        $dhcpModified = $this->willModifyDhcp($interface);
        $dnsmasq = null;  // Will be set if DHCP needs modification
        if ($dhcpModified) {
            $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();
            $stepData['dhcp'] = [
                'modified' => true,
                'action' => 'added_to_no_interface',
                'priorNoInterface' => (string)$dnsmasq->dhcp->no_interface
            ];
            $progress['dhcpPriorCaptured'] = true;
            $this->saveWizardState($state);
        }

        // 1b. Allocate VRID node and capture UUID (don't serialize yet)
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        $vridNode = $model->vrids->vrid->add();
        $vridUuid = $vridNode->getAttributes()['uuid'];
        $stepData['vridUuid'] = $vridUuid;
        $progress['vridAllocated'] = true;
        $this->saveWizardState($state);

        // 1c. Determine interface assignment key (don't create it yet)
        $ifkey = $this->allocateVrrpInterfaceKey();
        $stepData['interfaceAssignmentKey'] = $ifkey;
        $progress['interfaceKeyAllocated'] = true;
        $this->saveWizardState($state);

        // =====================================================================
        // PHASE 2: APPLY ALL MUTATIONS (identifiers already persisted)
        // =====================================================================

        // 2a. Configure and serialize VRID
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

        // 2b. Create interface assignment and firewall rules
        require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';
        $fwResult = freevrrpd_create_firewall_rules_with_token($params['vrid'], $wizardToken, $ifkey);
        $progress['firewallRulesCreated'] = true;
        $this->saveWizardState($state);

        // 2c. Modify interface IP
        $config->interfaces->$interface->ipaddr = $params['newIp'];
        $config->interfaces->$interface->subnet = $params['newSubnet'];
        $progress['interfaceIpModified'] = true;
        $this->saveWizardState($state);

        // 2d. Modify DHCP if needed
        if ($dhcpModified && $dnsmasq !== null) {
            $newNoInterface = $this->addInterfaceToNoInterface($interface, $dnsmasq);
            $stepData['dhcp']['newNoInterface'] = $newNoInterface;
            $progress['dhcpModified'] = true;
            $this->saveWizardState($state);
        }

        // =====================================================================
        // PHASE 3: SAVE CONFIG (all identifiers persisted, all mutations applied)
        // =====================================================================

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
        $stepOrder = ['wait_for_ngeth', 'freevrrpd_restarted', 'config_committed'];

        // Steps whose rollback is delegated to config_committed
        $delegatedSteps = ['interface_reconfigured', 'filter_reloaded', 'dhcp_restarted'];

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

                // After config_committed rollback succeeds, record rollback for delegated steps
                if ($stepName === 'config_committed') {
                    foreach ($delegatedSteps as $delegatedStep) {
                        $delegatedStepState = $state['steps'][$delegatedStep]['state'] ?? 'pending';
                        if (in_array($delegatedStepState, ['completed', 'failed', 'in_progress'], true)) {
                            $state['steps'][$delegatedStep]['data']['rollback'] = [
                                'attempted' => true,
                                'outcome' => 'delegated',
                                'delegatedTo' => 'config_committed',
                                'at' => gmdate('c')
                            ];
                            $this->saveWizardState($state);
                            $result['rolledBack'][] = $delegatedStep;
                        }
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

                // Policy: continue unless config_committed fails
                if ($stepName === 'config_committed') {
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
            case 'config_committed':
                $this->rollbackConfigCommitted($state, $data);
                break;

            case 'freevrrpd_restarted':
                $cmdResult = $this->runConfigdCommand($backend, "freevrrpd stop", "Freevrrpd stop (rollback)");
                if (!$cmdResult['okToContinue']) {
                    throw new \RuntimeException($cmdResult['error'] ?? 'freevrrpd stop failed');
                }
                $cmdResult = $this->runConfigdCommand($backend, "freevrrpd cleanup", "Freevrrpd cleanup (rollback)");
                if (!$cmdResult['okToContinue']) {
                    throw new \RuntimeException($cmdResult['error'] ?? 'freevrrpd cleanup failed');
                }
                break;

            case 'wait_for_ngeth':
                // Observation step - handled by freevrrpd stop
                $state['steps'][$stepName]['data']['rollbackHandledBy'] = 'freevrrpd_restarted';
                break;
        }
    }

    /**
     * Rollback config_committed step.
     * Restores config AND re-applies runtime commands.
     *
     * @param array &$state State array
     * @param array $data Step data
     */
    private function rollbackConfigCommitted(&$state, $data)
    {
        $config = Config::getInstance()->object();
        $interface = $state['interface'];

        $rollbackProgress = &$state['steps']['config_committed']['data']['rollbackProgress'];
        $rollbackProgress = $rollbackProgress ?? [];

        // Delete VRID if created (try UUID first, then token fallback)
        $vridUuid = $data['vridUuid'] ?? null;
        if (!$vridUuid && !empty($state['wizardToken'])) {
            $vridUuid = $this->findVridByToken($state['wizardToken']);
        }
        if ($vridUuid) {
            $model = new \OPNsense\Freevrrpd\Freevrrpd();
            if (isset($model->vrids->vrid->{$vridUuid})) {
                $model->vrids->vrid->del($vridUuid);
                $model->serializeToConfig();
            }
            $rollbackProgress['vridDeleted'] = true;
            $rollbackProgress['vridDeletedByToken'] = empty($data['vridUuid']);
        }

        // Restore interface IP
        if (isset($config->interfaces->$interface)) {
            $config->interfaces->$interface->ipaddr = $state['before']['interfaceIp'];
            $config->interfaces->$interface->subnet = $state['before']['interfaceSubnet'];
            $rollbackProgress['interfaceIpRestored'] = true;
        }

        // Delete firewall rules by wizardToken
        if (!empty($state['wizardToken'])) {
            require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';
            freevrrpd_delete_firewall_rules_by_token($state['wizardToken']);
            $rollbackProgress['firewallRulesDeleted'] = true;
        }

        // Delete interface assignment
        if (!empty($data['interfaceAssignmentKey'])) {
            $key = $data['interfaceAssignmentKey'];
            if (isset($config->interfaces->$key)) {
                unset($config->interfaces->$key);
            }
            $rollbackProgress['interfaceAssignmentDeleted'] = true;
        }

        // Restore DHCP config
        if (!empty($data['dhcp']['modified'])) {
            $this->rollbackDhcpChanges($data['dhcp']);
            $rollbackProgress['dhcpRestored'] = true;
        }

        // Save config
        Config::getInstance()->save();
        $rollbackProgress['configSaved'] = true;
        $this->saveWizardState($state);

        // Re-apply runtime commands
        $backend = new Backend();

        $cmdResult = $this->reconfigureInterface($backend, $interface);
        if (!$cmdResult['okToContinue']) {
            $this->saveWizardState($state);
            throw new \RuntimeException("Interface reconfigure failed during rollback: " . ($cmdResult['error'] ?? 'unknown'));
        }
        $rollbackProgress['interfaceReconfigured'] = true;
        $this->saveWizardState($state);

        $cmdResult = $this->runConfigdCommand($backend, "filter reload", "Filter reload (rollback)");
        if (!$cmdResult['okToContinue']) {
            $this->saveWizardState($state);
            throw new \RuntimeException("Filter reload failed during rollback: " . ($cmdResult['error'] ?? 'unknown'));
        }
        $rollbackProgress['filterReloaded'] = true;
        $this->saveWizardState($state);

        if (!empty($data['dhcp']['modified'])) {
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
                case 'config_committed':
                    // VRID
                    if (!empty($forwardProgress['vridConfigured']) &&
                        empty($rollbackProgress['vridDeleted']) &&
                        !empty($data['vridUuid'])) {
                        $steps[] = "Delete VRID with UUID: {$data['vridUuid']} via Services > FreeVRRPd > VRIDs";
                    }

                    // Firewall rules
                    if (!empty($forwardProgress['firewallRulesCreated']) &&
                        empty($rollbackProgress['firewallRulesDeleted']) &&
                        !empty($state['wizardToken'])) {
                        $steps[] = "Delete firewall rules containing [{$state['wizardToken']}] via Firewall > Rules";
                    }

                    // Interface assignment
                    if (!empty($forwardProgress['firewallRulesCreated']) &&
                        empty($rollbackProgress['interfaceAssignmentDeleted']) &&
                        !empty($data['interfaceAssignmentKey'])) {
                        $steps[] = "Delete interface assignment '{$data['interfaceAssignmentKey']}' via Interfaces > Assignments";
                    }

                    // Interface IP
                    if (!empty($forwardProgress['interfaceIpModified']) &&
                        empty($rollbackProgress['interfaceIpRestored'])) {
                        $steps[] = "Restore interface IP to {$state['before']['interfaceIp']}/{$state['before']['interfaceSubnet']} via Interfaces > " . strtoupper($interface);
                    }

                    // DHCP
                    if (!empty($forwardProgress['dhcpModified']) &&
                        empty($rollbackProgress['dhcpRestored']) &&
                        !empty($data['dhcp']['priorNoInterface'])) {
                        $steps[] = "Restore DHCP no_interface to: '{$data['dhcp']['priorNoInterface']}' via Services > Dnsmasq DHCP";
                    }

                    // Runtime commands (if config was saved)
                    if (!empty($rollbackProgress['configSaved'])) {
                        if (empty($rollbackProgress['interfaceReconfigured'])) {
                            $steps[] = "Run: configctl interface reconfigure {$interface}";
                        }
                        if (empty($rollbackProgress['filterReloaded'])) {
                            $steps[] = "Run: configctl filter reload";
                        }
                        if (!empty($data['dhcp']['modified'])) {
                            if (empty($rollbackProgress['dnsmasqTemplateReloaded'])) {
                                $steps[] = "Run: configctl template reload OPNsense/Dnsmasq";
                            }
                            if (empty($rollbackProgress['dnsmasqRestarted'])) {
                                $steps[] = "Run: configctl dnsmasq restart";
                            }
                        }
                    }
                    break;

                case 'freevrrpd_restarted':
                case 'wait_for_ngeth':
                    $steps[] = "Run: configctl freevrrpd stop && configctl freevrrpd cleanup";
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
        $newIp = $this->request->getPost('newIp', 'string', '');
        $newSubnet = $this->request->getPost('newSubnet', 'string', '24');
        $vrid = $this->request->getPost('vrid', 'int', 1);
        $priority = $this->request->getPost('priority', 'int', 100);
        $password = $this->request->getPost('password', 'string', '');

        syslog(LOG_DEBUG, "freevrrpd wizard: convertToVip called - interface={$interface} newIp={$newIp} vrid={$vrid}");

        // Input validation
        if (empty($interface) || empty($newIp)) {
            syslog(LOG_DEBUG, "freevrrpd wizard: validation failed - interface or newIp empty");
            return ['status' => 'error', 'message' => 'Interface and new IP are required'];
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
            return $this->executeConvertToVip($interface, $newIp, $newSubnet, $vrid, $priority, $password);
        } finally {
            $this->releaseWizardLock($lockResult);
            syslog(LOG_DEBUG, "freevrrpd wizard: lock released for {$interface}");
        }
    }

    /**
     * Execute the convertToVip operation with state tracking.
     *
     * @param string $interface Interface name
     * @param string $newIp New IP address
     * @param string $newSubnet New subnet mask
     * @param int $vrid VRID number
     * @param int $priority Priority value
     * @param string $password VRRP password
     * @return array Result
     */
    private function executeConvertToVip($interface, $newIp, $newSubnet, $vrid, $priority, $password)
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
        $preflight = $this->runPreflight($interface, $newIp, $vrid);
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

        // Initialize state
        $state = [
            'version' => 1,
            'interface' => $interface,
            'state' => 'in_progress',
            'startedAt' => gmdate('c'),
            'updatedAt' => gmdate('c'),
            'error' => null,
            'wizardToken' => $wizardToken,
            'params' => [
                'newIp' => $newIp,
                'newSubnet' => $newSubnet,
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
                'config_committed' => ['state' => 'pending', 'data' => []],
                'interface_reconfigured' => ['state' => 'pending', 'data' => []],
                'freevrrpd_restarted' => ['state' => 'pending', 'data' => []],
                'wait_for_ngeth' => ['state' => 'pending', 'data' => ['expectedVip' => $currentIp]],
                'filter_reloaded' => ['state' => 'pending', 'data' => []],
                'dhcp_restarted' => ['state' => 'pending', 'data' => []]
            ]
        ];
        $this->saveWizardState($state);

        try {
            // Step: config_committed (all config changes, single save)
            $this->updateStepState($state, 'config_committed', 'in_progress');
            $configData = $this->commitConfigChanges($state);
            $this->updateStepState($state, 'config_committed', 'completed', $configData);

            // Step: interface_reconfigured
            $backend = new Backend();
            $this->updateStepState($state, 'interface_reconfigured', 'in_progress');
            $cmdResult = $this->reconfigureInterface($backend, $interface);
            if (!$cmdResult['okToContinue']) {
                throw new \RuntimeException($cmdResult['error'] ?? 'interface reconfigure failed');
            }
            $this->updateStepState($state, 'interface_reconfigured', 'completed');

            // Step: freevrrpd_restarted
            $this->updateStepState($state, 'freevrrpd_restarted', 'in_progress');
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
            $this->updateStepState($state, 'freevrrpd_restarted', 'completed');

            // Step: wait_for_ngeth
            $this->updateStepState($state, 'wait_for_ngeth', 'in_progress');
            $ngethDevice = $this->findNgethForVip($currentIp, $state, 10, 2);
            if (!$ngethDevice) {
                throw new \Exception("ngeth interface with VIP {$currentIp} not created after 20 seconds");
            }
            $this->updateStepState($state, 'wait_for_ngeth', 'completed', ['observedDevice' => $ngethDevice]);

            // Step: filter_reloaded
            $this->updateStepState($state, 'filter_reloaded', 'in_progress');
            $cmdResult = $this->runConfigdCommand($backend, "filter reload", "Filter reload");
            if (!$cmdResult['okToContinue']) {
                throw new \RuntimeException($cmdResult['error'] ?? 'filter reload failed');
            }
            $this->updateStepState($state, 'filter_reloaded', 'completed');

            // Step: dhcp_restarted (if DHCP was modified)
            if (!empty($configData['dhcp']['modified'])) {
                $this->updateStepState($state, 'dhcp_restarted', 'in_progress');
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
                $this->updateStepState($state, 'dhcp_restarted', 'completed');
            } else {
                $this->updateStepState($state, 'dhcp_restarted', 'skipped');
            }

            // Post-completion health verification
            $healthCheck = $this->verifyRuntimeHealth($ngethDevice, $currentIp, $configData, $backend);

            if (!$healthCheck['healthy']) {
                $state['state'] = 'completed_needs_repair';
                $state['healthCheck'] = $healthCheck;
                $this->saveWizardState($state);

                return [
                    'status' => 'warning',
                    'message' => 'Configuration applied but runtime health check failed. ' .
                                'The system may need manual verification or service restart.',
                    'vridUuid' => $configData['vridUuid'],
                    'ngethDevice' => $ngethDevice,
                    'newInterfaceIp' => $newIp . '/' . $newSubnet,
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
                'message' => 'Successfully converted interface IP to VRRP VIP',
                'vridUuid' => $configData['vridUuid'],
                'ngethDevice' => $ngethDevice,
                'newInterfaceIp' => $newIp . '/' . $newSubnet,
                'vipAddress' => $currentIp . '/' . $currentSubnet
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
