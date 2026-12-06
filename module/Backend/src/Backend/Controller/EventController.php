<?php
namespace Backend\Controller;
use Event\Manager\BlockingRules;
use Zend\Mvc\Controller\AbstractActionController;
use Zend\Session\Container;

class EventController extends AbstractActionController
{
    public function indexAction()
    {
        $this->authorize('admin.event');
        $sm=$this->getServiceLocator();
        $options=$sm->get('Base\Manager\OptionManager');
        $rules=BlockingRules::decode($options->get(BlockingRules::OPTION,'{}'));
        $squares=$sm->get('Square\Manager\SquareManager')->getAll();
        $manager=$sm->get('Event\Manager\EventManager');
        $session=new Container('blocking_actions');
        if (!$session->token) $session->token=bin2hex(random_bytes(32));
        $error=null;
        if ($this->getRequest()->isPost()) {
            $token=$this->params()->fromPost('token');
            if (!is_string($token)||!hash_equals($session->token,$token)) throw new \RuntimeException('Ungültige Sitzung.');
            // Serialize edits so simultaneous administrators cannot overwrite exceptions.
            $db=$sm->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection()->getResource();
            $lock='ep3-blocks-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,40);
            $stmt=$db->prepare('SELECT GET_LOCK(?,5)'); $stmt->execute([$lock]);
            if ((int)$stmt->fetchColumn()!==1) throw new \RuntimeException('Bitte erneut versuchen.');
            try {
                $stmt=$db->prepare("SELECT value FROM bs_options WHERE `key`=? AND locale IS NULL ORDER BY oid DESC LIMIT 1");
                $stmt->execute([BlockingRules::OPTION]); $rules=BlockingRules::decode($stmt->fetchColumn());
                $id=(int)$this->params()->fromPost('id',0);
                $action=$this->params()->fromPost('operation');
                if ($action==='legacy-delete') {
                    $manager->delete($manager->get($id));
                } elseif ($action==='delete') {
                    unset($rules[$id]);
                } elseif ($action==='exception') {
                    if (!isset($rules[$id])) throw new \RuntimeException('Sperre nicht gefunden.');
                    $date=BlockingRules::date($this->params()->fromPost('exception'));
                    $rules[$id]['exceptions']=array_values(array_unique(array_merge($rules[$id]['exceptions'],[$date])));
                } elseif ($action==='save') {
                    $rule=BlockingRules::normalize($this->params()->fromPost(),$squares);
                    if ($id && !isset($rules[$id])) throw new \RuntimeException('Sperre nicht gefunden.');
                    if (!$id) $id=$rules?max(array_keys($rules))+1:1;
                    $rules[$id]=$rule;
                } else throw new \RuntimeException('Ungültige Aktion.');
                $options->set(BlockingRules::OPTION,json_encode($rules,JSON_THROW_ON_ERROR));
                return $this->redirect()->toRoute('backend/event');
            } catch (\RuntimeException $e) { $error=$e->getMessage(); }
            finally { $stmt=$db->prepare('SELECT RELEASE_LOCK(?)'); $stmt->execute([$lock]); }
        }
        $defaults=['sid'=>$this->params()->fromQuery('s','0'),'from'=>$this->params()->fromQuery('ds',date('Y-m-d')),
            'start'=>$this->params()->fromQuery('ts','08:00'),'end'=>$this->params()->fromQuery('te','12:00')];
        foreach ($defaults as $key=>$value) if (!is_scalar($value)) unset($defaults[$key]);
        return ['rules'=>$rules,'squares'=>$squares,'legacy'=>$manager->getAll(),'token'=>$session->token,'error'=>$error,'defaults'=>$defaults];
    }
    public function editAction(){ return $this->redirect()->toRoute('backend/event'); }
    public function editChoiceAction(){ return $this->redirect()->toRoute('backend/event'); }
    public function deleteAction(){ return $this->redirect()->toRoute('backend/event'); }
    public function statsAction(){ return $this->redirect()->toRoute('backend/event'); }
}
