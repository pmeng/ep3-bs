<?php
namespace Backend\Controller;

use Booking\Service\BillingService;
use Booking\Service\InvoicePdf;
use Booking\Service\MonthlyBillingRunner;
use Zend\Mvc\Controller\AbstractActionController;
use Zend\Session\Container;

class BillingController extends AbstractActionController
{
    public function indexAction()
    {
        $this->authorize('admin.booking');
        $sm=$this->getServiceLocator();
        $billing=new BillingService($sm);
        $options=$sm->get('Base\Manager\OptionManager');
        $payments=$this->params()->fromQuery('mode')==='payments';
        $period=(string)$this->params()->fromQuery('month',date('Y-m',strtotime('first day of last month')));
        BillingService::month($period);
        $session=new Container('billing_actions');
        if (!$session->token) $session->token=bin2hex(random_bytes(32));
        $error=null; $notice=null;
        $invoiceSettings=$billing->invoiceSettings();
        if ($this->getRequest()->isPost()) {
            $token=$this->params()->fromPost('token');
            if (!is_string($token) || !hash_equals($session->token,$token)) throw new \RuntimeException('Ungültige Sitzung.');
            try {
                $action=$this->params()->fromPost('operation');
                if ($action==='settings') {
                    $this->authorize('admin.config');
                    $autoIssueDay=MonthlyBillingRunner::validateDay($this->params()->fromPost('auto_issue_day',$options->get(MonthlyBillingRunner::DAY_OPTION,'0')));
                    $logo=$this->params()->fromPost('remove_logo')==='1'?'':null;
                    $file=$this->getRequest()->getFiles()->get('logo');
                    if (is_array($file) && ($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) {
                        if (($file['error']??null)!==UPLOAD_ERR_OK || ($file['size']??0)>1048576 || !is_uploaded_file($file['tmp_name'])) throw new \RuntimeException('Logo konnte nicht hochgeladen werden (maximal 1 MB).');
                        $logo=file_get_contents($file['tmp_name']);
                        if ($logo===false) throw new \RuntimeException('Logo konnte nicht gelesen werden.');
                    }
                    $billing->saveInvoiceSettings([
                        'prefix'=>$this->params()->fromPost('invoice_prefix',$invoiceSettings['prefix']),
                        'year_digits'=>$this->params()->fromPost('year_digits',$invoiceSettings['year_digits']),
                        'sequence_digits'=>$this->params()->fromPost('sequence_digits',$invoiceSettings['sequence_digits']),
                        'auto_send'=>$this->params()->fromPost('auto_send',$invoiceSettings['auto_send'])==='1',
                        'copy_email'=>$this->params()->fromPost('copy_email',$invoiceSettings['copy_email']),
                        'copy_mode'=>$this->params()->fromPost('copy_mode',$invoiceSettings['copy_mode']),
                    ],$logo);
                    foreach (['address','vat-id','payment','tax-note','place','signature','intro','bank-details'] as $field) {
                        $value=$this->params()->fromPost($field);
                        if (is_string($value)) $options->set('billing.issuer.'.$field, trim($value));
                    }
                    $options->set(MonthlyBillingRunner::DAY_OPTION,(string)$autoIssueDay);
                } elseif ($action==='issue') {
                    if (!$options->get('billing.issuer.address')) throw new \RuntimeException('Bitte zuerst die Rechnungssteller-Adresse hinterlegen.');
                    $iid=$billing->issue($period,(int)$this->params()->fromPost('uid'));
                    if ($invoiceSettings['auto_send']) $billing->sendInvoice($iid);
                } elseif ($action==='issue-batch') {
                    $result=$billing->issueBatch($period);
                    $notice=sprintf('%d Rechnungen erstellt, %d bereits vorhanden, %d versendet.', $result['created'],$result['existing'],$result['sent']);
                    if ($result['errors']) $error=implode("\n",$result['errors']);
                } elseif ($action==='payment') {
                    $amount=str_replace(',','.',trim((string)$this->params()->fromPost('amount')));
                    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D',$amount)) throw new \RuntimeException('Ungültiger Betrag.');
                    $paidDate=$this->params()->fromPost('paid_date');
                    if (($payments || $paidDate!==null) && (!is_string($paidDate) || $paidDate==='')) throw new \RuntimeException('Bitte ein Überweisungsdatum eingeben.');
                    $billing->payment((int)$this->params()->fromPost('iid'),(int)round((float)$amount*100),(string)$this->params()->fromPost('reference',''),$paidDate);
                } elseif ($action==='send') {
                    if (!$billing->sendInvoice((int)$this->params()->fromPost('iid'))) throw new \RuntimeException('Diese Rechnung wurde bereits versendet.');
                } else throw new \RuntimeException('Unbekannte Aktion.');
                if ($action!=='issue-batch') return $this->redirect()->toRoute('backend/billing',[],['query'=>$payments?['mode'=>'payments']:['month'=>$period]]);
            } catch (\RuntimeException $e) { $error=$e->getMessage(); }
        }
        $invoiceSettings=$billing->invoiceSettings();
        if ($this->params()->fromQuery('logo')==='1' && $invoiceSettings['logo']) {
            $logo=\Booking\Service\InvoiceLogo::decode($invoiceSettings['logo']);
            $response=$this->getResponse();
            $response->getHeaders()->addHeaderLine('Content-Type',$logo['mime'])->addHeaderLine('Cache-Control','private, no-store')->addHeaderLine('X-Content-Type-Options','nosniff');
            $response->setContent($invoiceSettings['logo']);
            return $response;
        }
        $previewUid=$this->params()->fromQuery('preview');
        if ($previewUid) {
            $draft=$billing->invoicePreview($period,(int)$previewUid);
            return $this->fileResponse('application/pdf','rechnungsvorschau-'.$period.'.pdf',InvoicePdf::render($draft['invoice'],$draft['items']),true);
        }
        $download=$this->params()->fromQuery('pdf');
        if ($download) {
            $invoice=$billing->invoice((int)$download);
            return $this->fileResponse('application/pdf',BillingService::number($invoice).'.pdf',InvoicePdf::render($billing->invoiceForRendering($invoice),$billing->items($invoice['iid'])));
        }
        if ($payments) {
            $view=new \Zend\View\Model\ViewModel(['invoices'=>$billing->paymentOverview(), 'token'=>$session->token,'error'=>$error]);
            $view->setTemplate('backend/billing/payments');
            return $view;
        }
        $groups=$billing->preview($period);
        if ($this->params()->fromQuery('csv')==='1') {
            $file=fopen('php://temp','r+');
            fputcsv($file,['Benutzer','Datum','Position','Netto','USt','Brutto'], ';','"','');
            foreach ($groups as $group) foreach ($group['items'] as $item) {
                $safe=fn($s)=>preg_match('/^[=+\-@\t\r]/',(string)$s) ? "'".$s : $s;
                fputcsv($file,[$safe($group['name']),$item['service_date'],$safe($item['description']),BillingService::money($item['net_cents']),BillingService::money($item['tax_cents']),BillingService::money($item['total_cents'])],';','"','');
            }
            rewind($file); $content=stream_get_contents($file); fclose($file);
            return $this->fileResponse('text/csv; charset=utf-8','abrechnung-'.$period.'.csv',"\xEF\xBB\xBF".$content);
        }
        foreach ($groups as &$group) if ($group['invoice']) $group['invoice']=$billing->invoice($group['invoice']['iid']);
        return ['month'=>$period,'groups'=>$groups,'token'=>$session->token,'error'=>$error,'notice'=>$notice,'invoiceSettings'=>$invoiceSettings,'legacyCancellations'=>$billing->legacyCancellations($period),
            'squareManager'=>$sm->get('Square\Manager\SquareManager'),
            'autoIssueDay'=>(int)$options->get(MonthlyBillingRunner::DAY_OPTION,'0'),
            'autoIssueState'=>MonthlyBillingRunner::decodeState($options->get(MonthlyBillingRunner::STATE_OPTION,'')),
            'canIssue'=>(clone BillingService::month($period))->modify('+1 month')<=new \DateTime(),
            'settings'=>['address'=>$options->get('billing.issuer.address',''),'vat-id'=>$options->get('billing.issuer.vat-id',''),'payment'=>$options->get('billing.issuer.payment',''),'tax-note'=>$options->get('billing.issuer.tax-note',''),'place'=>$options->get('billing.issuer.place',''),'signature'=>$options->get('billing.issuer.signature',''),'intro'=>$options->get('billing.issuer.intro',''),'bank-details'=>$options->get('billing.issuer.bank-details','')]];
    }

    private function fileResponse(string $type,string $name,string $contents,bool $inline=false)
    {
        $response=$this->getResponse();
        $response->getHeaders()->addHeaderLine('Content-Type',$type)->addHeaderLine('Content-Disposition',($inline?'inline':'attachment').'; filename="'.$name.'"')->addHeaderLine('Cache-Control','private, no-store');
        $response->setContent($contents);
        return $response;
    }
}
