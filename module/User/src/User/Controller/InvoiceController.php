<?php
namespace User\Controller;

use Booking\Service\BillingService;
use Booking\Service\InvoicePdf;
use Zend\Mvc\Controller\AbstractActionController;

class InvoiceController extends AbstractActionController
{
    public function indexAction()
    {
        $user=$this->authorize();
        $billing=new BillingService($this->getServiceLocator());
        $id=$this->params()->fromQuery('pdf');
        if ($id) {
            $invoice=$billing->invoice((int)$id);
            if ((int)$invoice['uid'] !== (int)$user->need('uid')) {
                $response=$this->getResponse();
                $response->setStatusCode(403);
                return $response;
            }
            $response=$this->getResponse();
            $response->getHeaders()->addHeaderLine('Content-Type','application/pdf')->addHeaderLine('Content-Disposition','attachment; filename="'.BillingService::number($invoice).'.pdf"')->addHeaderLine('Cache-Control','private, no-store');
            $response->setContent(InvoicePdf::render($billing->invoiceForRendering($invoice),$billing->items($invoice['iid'])));
            return $response;
        }
        return ['invoices'=>$billing->invoices($user->need('uid'))];
    }
}
