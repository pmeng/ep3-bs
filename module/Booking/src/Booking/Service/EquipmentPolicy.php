<?php
namespace Booking\Service;

use DateTime;
use RuntimeException;
use Square\Entity\Square;
use User\Entity\User;
use Zend\ServiceManager\ServiceLocatorInterface;

class EquipmentPolicy
{
    const MODE = 'billing.equipment-mode';
    const FIXED = 'billing.equipment-fixed';

    public static function mode(?User $user): string
    {
        $mode=$user ? $user->getMeta(self::MODE,'choice') : 'choice';
        return in_array($mode,['choice','fixed','none'],true)?$mode:'none';
    }

    public static function fixed(User $user): array
    {
        $values=json_decode($user->getMeta(self::FIXED,'{}'),true);
        return is_array($values)?$values:[];
    }

    public static function validate(array $catalog, $selection): array
    {
        if (!is_array($selection) || count($selection)>100) throw new RuntimeException('Ungültige Zusatzausstattung.');
        $result=[];
        foreach ($selection as $id=>$quantity) {
            if ($quantity==='0' || $quantity===0 || $quantity==='') continue;
            if (!ctype_digit((string)$id) || !is_scalar($quantity) || !ctype_digit((string)$quantity) || (int)$quantity<1) throw new RuntimeException('Ungültige Ausstattungsmenge.');
            $product=$catalog[$id]??null;
            if (!$product) throw new RuntimeException('Diese Zusatzausstattung ist nicht verfügbar.');
            $options=$product->isHourly()?['1']:array_map('trim',explode(',',$product->need('options')));
            if (!in_array((string)$quantity,$options,true)) throw new RuntimeException('Ungültige Ausstattungsmenge.');
            $result[$id]=(int)$quantity;
        }
        return $result;
    }

    public static function resolve(ServiceLocatorInterface $sm, User $user, Square $square, DateTime $date, $selection=[]): array
    {
        $mode=self::mode($user);
        if ($mode==='none') return [];
        $manager=$sm->get('Square\Manager\SquareProductManager');
        if ($mode==='fixed') {
            // A fixed assignment is independent of the interface language.
            $products=[];
            foreach (self::fixed($user) as $id=>$quantity) {
                $product=$manager->get($id,false);
                if (!$product) continue;
                if ($product->get('sid') && $product->get('sid')!=$square->need('sid')) continue;
                if (!$product->isAvailableOn($date)) continue;
                $products[$id]=$product;
            }
            $selection=array_intersect_key(self::fixed($user),$products);
        } else {
            $products=$manager->getBySquare($square);
        }
        $resolved=[];
        foreach (self::validate($products,$selection) as $id=>$quantity) {
            $product=$products[$id];
            if (!$product->isAvailableOn($date)) throw new RuntimeException('Die gewählte Zusatzausstattung ist am Buchungsdatum nicht verfügbar.');
            $product->setExtra('amount',$quantity);
            $resolved[$id]=$product;
        }
        return $resolved;
    }
}
