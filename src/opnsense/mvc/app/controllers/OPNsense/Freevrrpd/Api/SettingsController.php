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
     * @param string $uuid item uuid
     * @return array delete result
     */
    public function delVridAction($uuid)
    {
        return $this->delBase('vrids.vrid', $uuid);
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
