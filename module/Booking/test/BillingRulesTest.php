<?php
require __DIR__.'/../src/Booking/Service/BillingService.php';
require __DIR__.'/../src/Booking/Service/InvoicePdf.php';
require __DIR__.'/../src/Booking/Service/InvoiceLogo.php';
require __DIR__.'/../../Square/src/Square/Service/Changeover.php';

require __DIR__.'/../../Base/src/Base/Entity/AbstractEntity.php';
require __DIR__.'/../../Base/src/Base/Entity/AbstractLocaleEntity.php';
require __DIR__.'/../../User/src/User/Entity/User.php';
require __DIR__.'/../../Square/src/Square/Entity/Square.php';

use Booking\Service\BillingService;
use Booking\Service\InvoicePdf;
use Booking\Service\InvoiceLogo;
use Square\Service\Changeover;

function check($expected, $actual): void {
    if ($expected !== $actual) throw new RuntimeException(var_export([$expected,$actual],true));
}
$recipient = new \User\Entity\User(['alias'=>'test-alias']);
check('test-alias', BillingService::recipientName($recipient));
$recipient->setMeta('firstname',' Anna ');
$recipient->setMeta('lastname',' Musterfrau ');
check('Anna Musterfrau', BillingService::recipientName($recipient));
$recipient->setMeta('gender','firm');
$recipient->setMeta('name','Praxis Muster GmbH');
check('Praxis Muster GmbH', BillingService::recipientName($recipient));
check('Sehr geehrte Frau Musterfrau,', BillingService::recipientSalutation(['gender'=>'female','name'=>'Anna Musterfrau','lastname'=>'Musterfrau']));
check('Sehr geehrter Herr Muster,', BillingService::recipientSalutation(['gender'=>'male','name'=>'Max Muster','lastname'=>'Muster']));
check('Sehr geehrte Damen und Herren,', BillingService::recipientSalutation(['name'=>'Test']));
check('Sehr geehrte Frau Musterfrau,', BillingService::recipientSalutation(['gender'=>'Frau','name'=>'Anna Musterfrau','lastname'=>'Musterfrau']));
$recipient->setMeta('gender','female');
$legacy=['name'=>'Anna Musterfrau','address'=>'Historische Adresse','email'=>'old@example.com'];
$enriched=BillingService::completeRecipientSalutation($legacy,$recipient);
check('Sehr geehrte Frau Musterfrau,', BillingService::recipientSalutation($enriched));
check($legacy['address'],$enriched['address']);
check($legacy['email'],$enriched['email']);
check('Sehr geehrte Frau Anna Alt,', BillingService::recipientSalutation(BillingService::completeRecipientSalutation(['name'=>'Anna Alt'],$recipient)));
check('Sehr geehrter Herr Historisch,', BillingService::recipientSalutation(BillingService::completeRecipientSalutation(['gender'=>'male','name'=>'Max Historisch','lastname'=>'Historisch'],$recipient)));
check('Sehr geehrte Damen und Herren,', BillingService::recipientSalutation(BillingService::completeRecipientSalutation($legacy,null)));
check("Sehr geehrte Frau Musterfrau,\n\nAnbei finden Sie die Rechnung für den vergangenen Zeitraum.\n\nMit freundlichen Grüßen\nOrdination Dr. Beispiel",
    BillingService::invoiceEmailBody(['recipient'=>['gender'=>'female','name'=>'Anna Musterfrau','lastname'=>'Musterfrau'],'issuer'=>['name'=>'Ordination Dr. Beispiel']]));
$square = new \Square\Entity\Square(['range_cancel'=>36]);
check(36,BillingService::onlineCancellationLeadTime($square));
check(['free'=>48,'reduced'=>24,'reduced_rate'=>0,'late_rate'=>0], BillingService::cancellationRules($square));
$square->setMeta('billing.cancel.free-hours','72');
$square->setMeta('billing.cancel.reduced-hours','36');
$square->setMeta('billing.cancel.reduced-rate','35');
$square->setMeta('billing.cancel.late-rate','80');
check(['free'=>72,'reduced'=>36,'reduced_rate'=>35,'late_rate'=>80], BillingService::cancellationRules($square));
check(0,BillingService::onlineCancellationLeadTime($square));
$square->set('range_cancel',0);
check(null,BillingService::onlineCancellationLeadTime($square));
check(0,BillingService::feePercent(72*3600,72,36,35,80));
check(35,BillingService::feePercent(72*3600-1,72,36,35,80));
check(35,BillingService::feePercent(36*3600,72,36,35,80));
check(80,BillingService::feePercent(36*3600-1,72,36,35,80));
check(0,BillingService::feePercent(48*3600,48,24,50,100));
check(50,BillingService::feePercent(48*3600-1,48,24,50,100));
check(50,BillingService::feePercent(24*3600,48,24,50,100));
check(100,BillingService::feePercent(24*3600-1,48,24,50,100));
check(0,BillingService::feePercent(0,48,24,0,0));
check(7200,BillingService::uncovered(0,7200,[]));
check(3600,BillingService::uncovered(0,7200,[[0,3600]]));
check(0,BillingService::uncovered(0,7200,[[-10,4000],[3600,8000]]));
check(1200,BillingService::uncovered(0,7200,[[0,3600],[2400,6000]]));
check(true,Changeover::conflicts(3600,7200,0,3600,1800));
check(false,Changeover::conflicts(5400,9000,0,3600,1800));
check(true,Changeover::conflicts(0,3600,3900,7200,1800));
check(false,Changeover::conflicts(0,3600,5400,7200,1800));
check('R-2026-000042',BillingService::number(['iid'=>42,'issued_at'=>'2026-12-01']));
$pdf=InvoicePdf::render(['iid'=>42,'period'=>'2026-11-01','issued_at'=>'2026-12-01','currency'=>'EUR','net_cents'=>1000,'tax_cents'=>200,'total_cents'=>1200,'snapshot'=>json_encode(['issuer'=>['name'=>'Test','address'=>'Straße 1','vat_id'=>'','email'=>'','payment'=>''],'recipient'=>['name'=>'Test','address'=>'Straße 2']])],[]);
check('%PDF-1.4',substr($pdf,0,8));
check('TH-27001',BillingService::formatNumber('TH-',2027,1));
check('TH-27002',BillingService::formatNumber('TH-',2027,2));
check('TH-28001',BillingService::formatNumber('TH-',2028,1));
check('TH-20270042',BillingService::formatNumber('TH-',2027,42,4,4));
check('TH-271000',BillingService::formatNumber('TH-',2027,1000));
check('TH-27001',BillingService::number(['invoice_number'=>'TH-27001','iid'=>42,'issued_at'=>'2027-01-01']));
$pngChunk=fn($type,$data)=>pack('N',strlen($data)).$type.$data.hash('crc32b',$type.$data,true);
$png="\x89PNG\r\n\x1a\n".$pngChunk('IHDR',pack('NNCCCCC',2,1,8,6,0,0,0)).$pngChunk('IDAT',gzcompress("\x00\xff\x00\x00\xff\x00\xff\x00\x80")).$pngChunk('IEND','');
$logo=InvoiceLogo::decode($png);
check(2,$logo['width']);
check('image/png',$logo['mime']);
check("\xff\x80",gzuncompress($logo['mask']));
check("\xff\x00\x00\x00\xff\x00",gzuncompress($logo['data']));
try { InvoiceLogo::decode('not an image file'); throw new LogicException('Invalid logo accepted'); } catch (RuntimeException $e) {}
echo "Billing rules tests passed\n";
