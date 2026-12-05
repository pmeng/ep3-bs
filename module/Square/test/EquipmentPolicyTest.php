<?php
require __DIR__.'/../../Base/src/Base/Entity/AbstractEntity.php';
require __DIR__.'/../../User/src/User/Entity/User.php';
require __DIR__.'/../src/Square/Entity/SquareProduct.php';
require __DIR__.'/../../Booking/src/Booking/Service/EquipmentPolicy.php';

use Booking\Service\EquipmentPolicy;
use Square\Entity\SquareProduct;
use User\Entity\User;

function same($expected,$actual): void {
    if ($expected!==$actual) throw new RuntimeException(var_export([$expected,$actual],true));
}
$user=new User(['alias'=>'Test','status'=>'enabled']);
same('choice',EquipmentPolicy::mode($user));
$user->setMeta(EquipmentPolicy::MODE,'fixed');
$user->setMeta(EquipmentPolicy::FIXED,'{"5":1}');
same('fixed',EquipmentPolicy::mode($user));
same([5=>1],EquipmentPolicy::fixed($user));
$user->setMeta(EquipmentPolicy::MODE,'none');
same('none',EquipmentPolicy::mode($user));
$hourly=new SquareProduct(['spid'=>5,'per_hour'=>1,'options'=>'1','name'=>'Equipment']);
$fixed=new SquareProduct(['spid'=>6,'per_hour'=>0,'options'=>'1, 2, 3','name'=>'Equipment']);
same([5=>1,6=>2],EquipmentPolicy::validate([5=>$hourly,6=>$fixed],[5=>'1',6=>'2']));
same([],EquipmentPolicy::validate([5=>$hourly],[5=>'0']));
foreach ([[5=>'2'],[9=>'1'],[5=>['1']]] as $invalid) {
    try { EquipmentPolicy::validate([5=>$hourly],$invalid); throw new LogicException('Invalid selection accepted'); }
    catch (RuntimeException $e) {}
}
echo "Equipment policy tests passed\n";
