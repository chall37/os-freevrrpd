<?php

namespace OPNsense\Freevrrpd\Api;

use OPNsense\Base\ApiMutableServiceControllerBase;
use OPNsense\Core\Backend;

class ServiceController extends ApiMutableServiceControllerBase
{
    protected static $internalServiceClass = '\OPNsense\Freevrrpd\Freevrrpd';
    protected static $internalServiceTemplate = 'OPNsense/Freevrrpd';
    protected static $internalServiceEnabled = 'general.enabled';
    protected static $internalServiceName = 'freevrrpd';

    /**
     * Start service - with CARP conflict check
     * @return array start result
     */
    public function startAction()
    {
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        if ((string)$model->general->carpcheck === '1' && $model->hasCarpVips()) {
            return [
                'status' => 'error',
                'message' => 'Cannot start FreeVRRPd: CARP VIPs are configured. ' .
                             'Disable CARP check in settings or remove CARP VIPs first.'
            ];
        }
        return parent::startAction();
    }

    /**
     * Reconfigure service - with CARP conflict check
     * @return array reconfigure result
     */
    public function reconfigureAction()
    {
        $model = new \OPNsense\Freevrrpd\Freevrrpd();
        if ((string)$model->general->enabled === '1' &&
            (string)$model->general->carpcheck === '1' &&
            $model->hasCarpVips()) {
            return [
                'status' => 'error',
                'message' => 'Cannot start FreeVRRPd: CARP VIPs are configured. ' .
                             'Disable CARP check in settings or remove CARP VIPs first.'
            ];
        }
        return parent::reconfigureAction();
    }
}
