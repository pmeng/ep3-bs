<?php
require __DIR__.'/../src/Booking/Service/MonthlyBillingRunner.php';

use Booking\Service\MonthlyBillingRunner as Runner;

function verify($expected,$actual): void {
    if ($expected!==$actual) throw new RuntimeException(var_export([$expected,$actual],true));
}
verify(0,Runner::validateDay('0'));
verify(31,Runner::validateDay('31'));
verify('billing.manual-closed.2026-11',Runner::manualClosedOption('2026-11'));
foreach (['-1','32','1.5',[],null] as $invalid) {
    try { Runner::validateDay($invalid); throw new LogicException('Invalid day accepted'); }
    catch (RuntimeException $error) {}
}
$now=new DateTimeImmutable('2026-12-05 09:00:00',new DateTimeZone('Europe/Vienna'));
verify(null,Runner::duePeriod(0,$now));
verify(null,Runner::duePeriod(6,$now));
verify('2026-11',Runner::duePeriod(5,$now));
verify('2026-11',Runner::duePeriod(1,$now));
verify('2026-12',Runner::duePeriod(1,new DateTimeImmutable('2027-01-01')));
verify(null,Runner::duePeriod(31,new DateTimeImmutable('2027-02-27')));
verify('2027-01',Runner::duePeriod(31,new DateTimeImmutable('2027-02-28')));
verify('2028-01',Runner::duePeriod(31,new DateTimeImmutable('2028-02-29')));
verify(true,Runner::shouldRun('2026-11',[],10000));
verify(false,Runner::shouldRun('2026-11',['period'=>'2026-11','completed'=>true],10000));
verify(true,Runner::shouldRun('2026-12',['period'=>'2026-11','completed'=>true],10000));
verify(false,Runner::shouldRun('2026-11',['period'=>'2026-11','attempted_at'=>6401],10000));
verify(true,Runner::shouldRun('2026-11',['period'=>'2026-11','attempted_at'=>6400],10000));
echo "Monthly billing runner tests passed\n";
