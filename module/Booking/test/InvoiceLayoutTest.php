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
    'snapshot'=>json_encode(['issuer'=>$issuer,'recipient'=>['name'=>'Test Empfänger','address'=>"Testweg 1\n1010 Wien"]]),
];
$items = [
    ['description'=>'10:00–11:30 Nutzungsgebühr', 'service_date'=>'2026-09-18', 'net_cents'=>1262, 'tax_cents'=>0,'vat_rate'=>0,'total_cents'=>1262],
    ['description'=>'Stornogebühr 50% (60 Min.) Raum', 'service_date'=>'2026-09-28', 'net_cents'=>841, 'tax_cents'=>0,'vat_rate'=>0,'total_cents'=>841],
];
$pdf = InvoicePdf::render($invoice,$items);
foreach (['Honorarnote Nr. TH-26001','18.09.2026','1,5','8,41','12,62','21,03','Musterstadt, 05.12.2026','Honorarsumme:','Testbank','Dr. Test','Test Einleitung'] as $expected) {
    ensure(str_contains($pdf,$expected), 'Missing PDF field: '.$expected);
}
ensure(str_contains($pdf,'/Count 1 '), 'Short invoice must fit on one page');
$draft = $invoice;
$draft['preview'] = true;
$preview = InvoicePdf::render($draft,$items);
ensure(str_contains($preview,'VORSCHAU - KEINE RECHNUNG'), 'Missing draft mark');
ensure(!str_contains($preview,'TH-26001'), 'Draft must not show a number');
$large = array_merge(...array_fill(0,40,$items));
$invoice['net_cents'] = $invoice['total_cents'] = 2103*40;
$long = InvoicePdf::render($invoice,$large);
ensure(preg_match('/\/Count ([2-9]|[1-9][0-9]+) /',$long)===1,'Long invoice must paginate');
ensure(substr_count($long,'(Honorarsumme:)')===1,'Totals must occur exactly once');
ensure(substr_count($long,'(Netto gesamt)')>1,'Column headers must repeat');
echo "Invoice layout tests passed\n";
