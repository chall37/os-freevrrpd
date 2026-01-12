<?php

namespace OPNsense\Freevrrpd\Api;

use OPNsense\Base\ApiMutableModelControllerBase;

class SettingsController extends ApiMutableModelControllerBase
{
    protected static $internalModelClass = '\OPNsense\Freevrrpd\Freevrrpd';
    protected static $internalModelName = 'freevrrpd';

    /**
     * Search VRID entries
     * @return array search results
     */
    public function searchVridAction()
    {
        return $this->searchBase(
            'vrids.vrid',
            ['enabled', 'serverid', 'interface', 'priority', 'addresses', 'description']
        );
    }

    /**
     * Get single VRID entry
     * @param string $uuid item uuid
     * @return array VRID data
     */
    public function getVridAction($uuid = null)
    {
        return $this->getBase('vrid', 'vrids.vrid', $uuid);
    }

    /**
     * Add VRID entry
     * @return array save result
     */
    public function addVridAction()
    {
        return $this->addBase('vrid', 'vrids.vrid');
    }

    /**
     * Update VRID entry
     * @param string $uuid item uuid
     * @return array save result
     */
    public function setVridAction($uuid)
    {
        return $this->setBase('vrid', 'vrids.vrid', $uuid);
    }

    /**
     * Delete VRID entry
     * Cleanup: removes interface assignment and firewall rules
     * @param string $uuid item uuid
     * @return array delete result
     */
    public function delVridAction($uuid)
    {
        $model = $this->getModel();
        $vridNode = $model->vrids->vrid->{$uuid};

        if ($vridNode === null) {
            return ['status' => 'error', 'message' => 'VRID not found'];
        }

        // Get VRID details before deletion for cleanup
        $vipAddress = (string)$vridNode->addresses;
        $interface = (string)$vridNode->interface;

        // Extract IP from CIDR notation (e.g., "192.168.10.25/24" -> "192.168.10.25")
        $vipIp = explode('/', $vipAddress)[0];

        // Find ngeth interface for this VIP
        $ngethInterface = $this->findNgethForVip($vipIp);

        // Clean up interface assignment and firewall rules
        if ($ngethInterface) {
            require_once '/usr/local/etc/inc/plugins.inc.d/freevrrpd.inc';
            freevrrpd_delete_firewall_rules($ngethInterface);
        }

        // Restore DHCP on interface if it was disabled by wizard
        if (!empty($interface)) {
            $this->enableDhcpOnInterfaceIfNeeded($interface);
        }

        // Now delete the VRID
        $result = $this->delBase('vrids.vrid', $uuid);

        // Ensure config is saved if deletion succeeded
        if ($result['result'] === 'deleted') {
            \OPNsense\Core\Config::getInstance()->save();
        }

        return $result;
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
     * Restore DHCP on interface if it was disabled by wizard
     * Checks if interface is in dnsmasq no_interface list and removes it
     * @param string $interface OPNsense interface name
     * @return void
     */
    private function enableDhcpOnInterfaceIfNeeded($interface)
    {
        $dnsmasq = new \OPNsense\Dnsmasq\Dnsmasq();

        // Get current no_interface list
        $currentNoIf = (string)$dnsmasq->dhcp->no_interface;
        if (empty($currentNoIf)) {
            return; // Not in list, nothing to do
        }

        $noIfList = explode(',', $currentNoIf);
        $key = array_search($interface, $noIfList);
        if ($key === false) {
            return; // Not in list, nothing to do
        }

        // Remove interface from list
        unset($noIfList[$key]);
        $dnsmasq->dhcp->no_interface = implode(',', $noIfList);
        $dnsmasq->serializeToConfig();
        \OPNsense\Core\Config::getInstance()->save();

        // Restart dnsmasq to apply changes
        $backend = new \OPNsense\Core\Backend();
        $backend->configdRun("template reload OPNsense/Dnsmasq");
        $backend->configdRun("dnsmasq restart");
    }

    /**
     * Toggle VRID enabled status
     * @param string $uuid item uuid
     * @param string $enabled desired state
     * @return array toggle result
     */
    public function toggleVridAction($uuid, $enabled = null)
    {
        return $this->toggleBase('vrids.vrid', $uuid, $enabled);
    }

    /**
     * Check for CARP conflicts
     * @return array CARP status
     */
    public function checkCarpAction()
    {
        $model = $this->getModel();
        return ['hasCarp' => $model->hasCarpVips()];
    }
}
