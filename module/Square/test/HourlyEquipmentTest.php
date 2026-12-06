<?php

// Run from the repository root: php module/Square/test/HourlyEquipmentTest.php
require __DIR__ . '/../../Base/src/Base/Entity/AbstractEntity.php';
require __DIR__ . '/../../Base/src/Base/Entity/AbstractLocaleEntity.php';
require __DIR__ . '/../src/Square/Entity/Square.php';
require __DIR__ . '/../src/Square/Entity/SquareProduct.php';

use Square\Entity\Square;
use Square\Entity\SquareProduct;

$square = new Square(['time_start' => '08:00:00', 'time_end' => '22:00:00']);
$product = new SquareProduct(['name' => 'Equipment', 'price' => 500, 'rate' => 20, 'gross' => 1, 'per_hour' => 1]);
$product->setExtra('amount', 1);

function verify($expected, $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
$tz = new DateTimeZone('Europe/Vienna');
$start = new DateTime('2026-12-04 10:00:00', $tz);
$end = new DateTime('2026-12-04 11:30:00', $tz);
$bill = $product->getBillData($start, $end, $square);
verify(750, $bill['price']);
verify(417, $product->getNetHourlyCents());
verify(5400, $bill['time']);
verify(null, $bill['quantity']);
$product->set('gross', 0);
verify(900, $product->getBillData($start, $end, $square)['price']);
verify(500, $product->getNetHourlyCents());
$product->set('gross', 1);
$bill = $product->getBillData(new DateTime('2026-12-04 21:00', $tz), new DateTime('2026-12-05 09:00', $tz), $square);
verify(7200, $bill['time']);
verify(1000, $bill['price']);
$product->set('per_hour', 0);
$product->setExtra('amount', 2);
$bill = $product->getBillData($start, $end, $square);
verify(1000, $bill['price']);
verify(null, $bill['time']);
verify(2, $bill['quantity']);
verify(null, $product->getNetHourlyCents());
echo "Hourly equipment pricing tests passed\n";

require __DIR__ . '/../src/Square/Entity/EquipmentPriceSchedule.php';
use Square\Entity\EquipmentPriceSchedule;
$schedule = EquipmentPriceSchedule::parse("05.12.2026; 8,41\n2027-01-01; 9.50");
verify(['2026-12-05'=>841,'2027-01-01'=>950], $schedule);
verify($schedule, EquipmentPriceSchedule::parse(EquipmentPriceSchedule::format($schedule)));
foreach (["31.02.2027; 8", "01.01.2027; 8.123", "01.01.2027; -8", "01.01.2027; 8\n2027-01-01; 9"] as $invalid) {
    try { EquipmentPriceSchedule::parse($invalid); } catch (InvalidArgumentException $e) { continue; }
    throw new RuntimeException('Invalid schedule accepted');
}
$product->set('per_hour', 1);
$product->set('rate', 0);
$product->setExtra('amount', 1);
$product->setExtra('price-schedule', $schedule);
verify(500, $product->priceOn($start));
verify(841, $product->priceOn(new DateTime('2026-12-05')));
verify(950, $product->priceOn(new DateTime('2027-02-01')));
$a = new DateTime('2026-12-04 21:30', $tz);
$b = new DateTime('2026-12-05 08:30', $tz);
verify(671, $product->getBillData($a,$b,$square)['price']);
$positions = $product->getBillPositions($a,$b,$square);
verify(2, count($positions));
verify(250, $positions[0][0]['price']);
verify(421, $positions[1][0]['price']);
verify(841, $positions[1][1]);
verify('2026-12-05 08:00:00', $positions[1][0]['service_start']);
$product->set('per_hour', 0);
verify(500, $product->getBillData($a,$b,$square)['price']);
echo "Equipment price schedule tests passed\n";
