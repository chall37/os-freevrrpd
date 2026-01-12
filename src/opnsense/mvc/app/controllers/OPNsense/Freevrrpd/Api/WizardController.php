<?php

namespace OPNsense\Freevrrpd\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;

class WizardController extends ApiControllerBase
{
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
     * Find the ngeth interface that has a specific VIP address
     * @param string $vip IP address to find
     * @return string|null interface name or null if not found
     */
    private function findNgethForVip($vip)
    {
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
        return null;
    }

    /**
     * Disable DHCP on physical interface so ngeth (VIP) handles it
     * @param string $interface OPNsense interface name (e.g., 'lan')
     * @return array ['success' => bool, 'message' => string, 'action' => string]
     */
    private function disableDhcpOnInterface($interface)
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

        // Check 2: Is DHCP configured on this interface?
        $hasDhcp = false;
        foreach ($dnsmasq->dhcp_ranges->iterateItems() as $range) {
            if ((string)$range->interface === $interface) {
                $hasDhcp = true;
                break;
            }
        }
        if (!$hasDhcp) {
            return [
                'success' => true,
                'message' => "No DHCP range on {$interface} - not modified",
                'action' => 'skipped'
            ];
        }

        // Check 3: Already in no_interface list?
        $currentNoIf = (string)$dnsmasq->dhcp->no_interface;
        $noIfList = !empty($currentNoIf) ? explode(',', $currentNoIf) : [];
        if (in_array($interface, $noIfList)) {
            return [
                'success' => true,
                'message' => "{$interface} already excluded from DHCP",
                'action' => 'skipped'
            ];
        }

        // Add interface to no_interface list
        $noIfList[] = $interface;
        $dnsmasq->dhcp->no_interface = implode(',', $noIfList);
        $dnsmasq->serializeToConfig();

        return [
            'success' => true,
            'message' => "DHCP disabled on {$interface} - ngeth will serve DHCP with VIP as gateway",
            'action' => 'configured'
        ];
    }

    /**
     * Re-enable DHCP on physical interface (remove from no_interface list)
     * @param string $interface OPNsense interface name
     * @return array ['success' => bool, 'message' => string, 'action' => string]
     */
    private function enableDhcpOnInterface($interface)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // Get current no_interface list
        $currentNoIf = (string)$dnsmasq->dhcp->no_interface;
        if (empty($currentNoIf)) {
            return [
                'success' => true,
                'message' => "{$interface} not in DHCP exclusion list",
                'action' => 'skipped'
            ];
        }

        $noIfList = explode(',', $currentNoIf);
        $key = array_search($interface, $noIfList);
        if ($key === false) {
            return [
                'success' => true,
                'message' => "{$interface} not in DHCP exclusion list",
                'action' => 'skipped'
            ];
        }

        // Remove interface from list
        unset($noIfList[$key]);
        $dnsmasq->dhcp->no_interface = implode(',', $noIfList);
        $dnsmasq->serializeToConfig();

        return [
            'success' => true,
            'message' => "DHCP re-enabled on {$interface}",
            'action' => 'removed'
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

        if (empty($interface) || empty($newIp)) {
            return ['status' => 'error', 'message' => 'Interface and new IP are required'];
        }

        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$interface;

        if (!$ifconfig) {
            return ['status' => 'error', 'message' => 'Interface not found'];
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

        return [
            'status' => 'ok',
            'preview' => [
                'interface' => $interface,
                'currentIp' => $currentIp . '/' . $currentSubnet,
                'newInterfaceIp' => $newIp . '/' . $newSubnet,
                'vipAddress' => $currentIp . '/' . $currentSubnet,
                'changes' => [
                    "Interface $interface IP will change from $currentIp to $newIp",
                    "VRRP VIP will be created with address $currentIp/$currentSubnet"
                ],
                'warnings' => $warnings,
                'hasConflict' => $newIpCheck['inUse']
            ]
        ];
    }

    /**
     * Convert interface IP to VRRP VIP atomically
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

        // Validation
        if (empty($interface) || empty($newIp)) {
            return ['status' => 'error', 'message' => 'Interface and new IP are required'];
        }

        if ($vrid < 1 || $vrid > 255) {
            return ['status' => 'error', 'message' => 'VRID must be between 1 and 255'];
        }

        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$interface;

        if (!$ifconfig) {
            return ['status' => 'error', 'message' => 'Interface not found'];
        }

        $currentIp = (string)$ifconfig->ipaddr;
        $currentSubnet = (string)$ifconfig->subnet;
        $device = (string)$ifconfig->if;

        if (empty($currentIp) || $currentIp === 'dhcp') {
            return ['status' => 'error', 'message' => 'Interface has no static IP configured'];
        }

        // Store original values for rollback
        $originalIp = $currentIp;
        $originalSubnet = $currentSubnet;
        $vridUuid = null;

        try {
            // Step 1: Create VRRP group with current IP as VIP
            $model = new \OPNsense\Freevrrpd\Freevrrpd();
            $vridNode = $model->vrids->vrid->add();
            $vridUuid = $vridNode->getAttributes()['uuid'];

            $vridNode->enabled = '1';
            $vridNode->description = "Migrated from $interface";
            $vridNode->serverid = (string)$vrid;
            $vridNode->interface = $interface;
            $vridNode->priority = (string)$priority;
            $vridNode->addresses = $currentIp . '/' . $currentSubnet;
            $vridNode->password = $password;
            $vridNode->usevmac = '0';
            $vridNode->sendgratuitousarp = '1';
            $vridNode->monitoredcircuits = '0';

            // Enable service if not already
            $model->general->enabled = '1';

            $validation = $model->performValidation();
            if ($validation->count() > 0) {
                $errors = [];
                foreach ($validation as $error) {
                    $errors[] = $error->getMessage();
                }
                return ['status' => 'error', 'message' => 'Validation failed: ' . implode(', ', $errors)];
            }

            $model->serializeToConfig();

            // Step 2: Change interface IP
            $ifconfig->ipaddr = $newIp;
            $ifconfig->subnet = $newSubnet;

            // Step 3: Save config
            Config::getInstance()->save();

            // Step 4: Apply interface changes
            $backend = new Backend();
            $backend->configdRun("interface reconfigure $interface");

            // Step 5: Reload VRRP template and restart service
            $backend->configdRun("template reload OPNsense/Freevrrpd");
            $backend->configdRun("freevrrpd restart");

            // Step 6: Wait for ngeth interface to be created, then add firewall rules
            sleep(2); // Give freevrrpd time to create the interface
            $ngethInterface = $this->findNgethForVip($currentIp);
            if ($ngethInterface) {
                // Include the plugin helper functions
                require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';
                freevrrpd_create_firewall_rules($ngethInterface, (string)$vrid);
                // Reload firewall to apply new rules
                $backend->configdRun("filter reload");
            }

            // Step 7: Configure DHCP to use VIP as gateway
            $dhcpResult = $this->disableDhcpOnInterface($interface);
            if ($dhcpResult['action'] === 'configured') {
                Config::getInstance()->save();
                $backend->configdRun("template reload OPNsense/Dnsmasq");
                $backend->configdRun("dnsmasq restart");
            }

            return [
                'status' => 'ok',
                'message' => 'Successfully converted interface IP to VRRP VIP',
                'vridUuid' => $vridUuid,
                'ngethInterface' => $ngethInterface,
                'newInterfaceIp' => $newIp . '/' . $newSubnet,
                'vipAddress' => $originalIp . '/' . $originalSubnet,
                'dhcp' => $dhcpResult
            ];

        } catch (\Exception $e) {
            // Rollback: restore interface IP
            $config = Config::getInstance()->object();
            $ifconfig = $config->interfaces->$interface;
            $ifconfig->ipaddr = $originalIp;
            $ifconfig->subnet = $originalSubnet;

            // Remove VRID if created
            if ($vridUuid) {
                $model = new \OPNsense\Freevrrpd\Freevrrpd();
                $model->vrids->vrid->del($vridUuid);
                $model->serializeToConfig();
            }

            Config::getInstance()->save();

            // Try to restore interface
            $backend = new Backend();
            $backend->configdRun("interface reconfigure $interface");

            return [
                'status' => 'error',
                'message' => 'Failed to convert: ' . $e->getMessage() . '. Changes rolled back.'
            ];
        }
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
        $config = Config::getInstance()->object();
        $ifconfig = $config->interfaces->$targetInterface;

        if (!$ifconfig) {
            return ['status' => 'error', 'message' => 'Target interface not found'];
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
     * Remove VIP and assign to interface atomically
     * @return array result
     */
    public function convertFromVipAction()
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
        $ngethInterface = $this->findNgethForVip($vipIp);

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
            $backend->configdRun("template reload OPNsense/Freevrrpd");
            $backend->configdRun("freevrrpd restart");
            $backend->configdRun("filter reload");

            // Step 6: Reconfigure interface
            $backend->configdRun("interface reconfigure $targetInterface");

            // Step 7: Re-enable DHCP on physical interface
            $dhcpResult = $this->enableDhcpOnInterface($targetInterface);
            if ($dhcpResult['action'] === 'removed') {
                Config::getInstance()->save();
                $backend->configdRun("template reload OPNsense/Dnsmasq");
                $backend->configdRun("dnsmasq restart");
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
            $backend->configdRun("template reload OPNsense/Freevrrpd");
            $backend->configdRun("freevrrpd restart");
            $backend->configdRun("interface reconfigure $targetInterface");

            return [
                'status' => 'error',
                'message' => 'Failed to convert: ' . $e->getMessage() . '. Changes rolled back.'
            ];
        }
    }
}
