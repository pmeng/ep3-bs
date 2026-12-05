<?php
require __DIR__.'/../src/Booking/Service/BillingService.php';
require __DIR__.'/../src/Booking/Service/InvoiceLogo.php';
require __DIR__.'/../src/Booking/Service/InvoicePdf.php';

use Booking\Service\InvoicePdf;

function ensure(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$issuer = [
    'name'=>'Test Ordination', 'address'=>"Test Ordination\nMusterweg 47\n4210 Musterstadt",
    'vat_id'=>'TEST', 'email'=>'test@example.com', 'website'=>'example.com', 'phone'=>'12345',
    'place'=>'Musterstadt', 'signature'=>'Dr. Test', 'intro'=>'Test Einleitung',
    'payment'=>'Bitte überweisen.', 'bank_details'=>"Testbank\nIBAN: TEST", 'tax_note'=>'Steuerhinweis',
];
$invoice = [
    'invoice_number'=>'TH-26001', 'issued_at'=>'2026-12-05', 'period'=>'2026-09-01',
    'currency'=>'EUR', 'net_cents'=>2103, 'tax_cents'=>0, 'total_cents'=>2103,
    'snapshot'=>json_encode(['issuer'=>$issuer,'recipient'=>['name'=>'Test Empfänger','gender'=>'female','lastname'=>'Musterfrau','address'=>"Testweg 1\n1010 Wien"]]),
];
$items = [
    ['description'=>'10:00–11:30 Nutzungsgebühr', 'service_date'=>'2026-09-18', 'net_cents'=>1262, 'net_hourly_cents'=>841, 'tax_cents'=>0,'vat_rate'=>0,'total_cents'=>1262],
    ['description'=>'Stornogebühr 50% (60 Min.) Raum', 'service_date'=>'2026-09-28', 'net_cents'=>841, 'net_hourly_cents'=>841, 'tax_cents'=>0,'vat_rate'=>0,'total_cents'=>841],
];
$pdf = InvoicePdf::render($invoice,$items);
foreach (['Honorarnote Nr. TH-26001','18.09.2026','1,5','8,41','12,62','21,03','Musterstadt, 05.12.2026','UID: TEST','Sehr geehrte Frau Musterfrau,','Honorarsumme:','Testbank','Dr. Test','Test Einleitung'] as $expected) {
    ensure(str_contains($pdf,$expected), 'Missing PDF field: '.$expected);
}
ensure(str_contains($pdf,'(Netto/h)'), 'Hourly net column needs the new heading');
ensure(!str_contains($pdf,iconv('UTF-8','Windows-1252','Ø netto/h')), 'Average symbol must not appear');
$cancelled = ['description'=>'Stornogebühr 100% (30 Min.) Raum','service_date'=>'2026-09-28','net_cents'=>421,'net_hourly_cents'=>841,'tax_cents'=>0,'vat_rate'=>0,'total_cents'=>421];
$cancelledPdf=InvoicePdf::render($invoice,[$cancelled]);
ensure(str_contains($cancelledPdf,'0,5') && str_contains($cancelledPdf,'8,41') && !str_contains($cancelledPdf,'8,42'), 'Cancellation must show configured tariff, not rounded fee divided by duration');
$reduced=$cancelled;
$reduced['description']='Stornogebühr 50% (30 Min.) Raum';
$reduced['net_cents']=$reduced['total_cents']=210;
$reducedPdf=InvoicePdf::render($invoice,[$reduced]);
ensure(str_contains($reducedPdf,'8,41') && !str_contains($reducedPdf,'4,20'), 'Reduced cancellation must retain configured tariff; fee percentage is in description');
unset($cancelled['net_hourly_cents']);
ensure(!str_contains(InvoicePdf::render($invoice,[$cancelled]),'8,42'), 'Unknown tariff must not be invented');
ensure(!str_contains($pdf,'Guten Tag'), 'Old greeting must not appear');
ensure(strpos($pdf,'UID: TEST')>strpos($pdf,'Musterstadt, 05.12.2026'), 'UID must follow the date');
ensure(str_contains($pdf,'/Count 1 '), 'Short invoice must fit on one page');
foreach (['(MAIL)','(WEB)','(TEL)','(PRAXIS)','(UID)','test@example.com','example.com','12345'] as $removed) {
    ensure(!str_contains($pdf,$removed), 'Unexpected automatic contact footer: '.$removed);
}
ensure(str_contains($pdf,'Musterweg 47'), 'Sender address must remain');
ensure(str_contains($pdf,'(BANKVERBINDUNG)'), 'Configured bank footer must remain');
$draft = $invoice;
$draft['preview'] = true;
$preview = InvoicePdf::render($draft,$items);
ensure(str_contains($preview,'VORSCHAU - KEINE RECHNUNG'), 'Missing draft mark');
ensure(!str_contains($preview,'TH-26001'), 'Draft must not show a number');
$issuer['bank_details']='';
$draft['snapshot']=json_encode(['issuer'=>$issuer,'recipient'=>['name'=>'Test Empfänger','address'=>"Testweg 1\n1010 Wien"]]);
$noFooter=InvoicePdf::render($draft,array_merge(...array_fill(0,4,$items)));
ensure(!str_contains($noFooter,'(BANKVERBINDUNG)'), 'No footer without configured bank details');
ensure(!str_contains($noFooter,'(MAIL)'), 'No automatic footer in preview');
ensure(str_contains($noFooter,'Sehr geehrte Damen und Herren,'), 'Neutral greeting for legacy snapshots');
ensure(str_contains($noFooter,'/Count 1 '), 'Removing the footer should leave room for more positions');
$large = array_merge(...array_fill(0,40,$items));
$invoice['net_cents'] = $invoice['total_cents'] = 2103*40;
$long = InvoicePdf::render($invoice,$large);
ensure(preg_match('/\/Count ([2-9]|[1-9][0-9]+) /',$long)===1,'Long invoice must paginate');
ensure(substr_count($long,'(Honorarsumme:)')===1,'Totals must occur exactly once');
ensure(substr_count($long,'(Netto gesamt)')>1,'Column headers must repeat');
echo "Invoice layout tests passed\n";
