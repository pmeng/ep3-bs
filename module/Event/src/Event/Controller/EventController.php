<?php
namespace Event\Controller;
use Zend\Mvc\Controller\AbstractActionController;
class EventController extends AbstractActionController {
    public function indexAction() { return $this->redirect()->toRoute('frontend'); }
}
