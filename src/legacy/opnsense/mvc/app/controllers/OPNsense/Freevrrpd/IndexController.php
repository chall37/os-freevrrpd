<?php

namespace OPNsense\Freevrrpd;

class IndexController extends \OPNsense\Base\IndexController
{
    public function indexAction()
    {
        $this->view->generalForm = $this->getForm('general');
        $this->view->vridForm = $this->getForm('dialogVrid');
        $this->view->pick('OPNsense/Freevrrpd/index');
    }
}
