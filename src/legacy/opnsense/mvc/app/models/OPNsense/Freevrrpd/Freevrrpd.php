<?php

namespace OPNsense\Freevrrpd;

use OPNsense\Base\BaseModel;

class Freevrrpd extends BaseModel
{
    /**
     * Check if any CARP VIPs are configured on the system
     * @return bool true if CARP VIPs exist
     */
    public function hasCarpVips()
    {
        $config = \OPNsense\Core\Config::getInstance()->object();
        if (isset($config->virtualip->vip)) {
            foreach ($config->virtualip->vip as $vip) {
                if ((string)$vip->mode === 'carp') {
                    return true;
                }
            }
        }
        return false;
    }
}
