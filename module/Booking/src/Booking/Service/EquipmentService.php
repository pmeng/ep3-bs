<?php

namespace Booking\Service;

use Booking\Entity\Booking;
use Booking\Entity\Booking\Bill;
use Square\Entity\Square;
use RuntimeException;
use Zend\ServiceManager\ServiceLocatorInterface;

/** Add optional equipment to an administrative reservation without repricing existing positions. */
class EquipmentService
{
    private $sm;
    public const META_KEY = 'billing.equipment-products';

    public function __construct(ServiceLocatorInterface $sm)
    {
        $this->sm = $sm;
    }

    public static function billMap(Booking $booking): array
    {
        $map = json_decode($booking->getMeta(self::META_KEY, '{}'), true);
        return is_array($map) ? $map : [];
    }

    public function add(Booking $booking, Square $square, array $reservations, $selection): int
    {
        if ($selection===null) $selection=[];
        $user=$this->sm->get('User\Manager\UserManager')->get($booking->need('uid'));
        if (EquipmentPolicy::mode($user)==='none' || (EquipmentPolicy::mode($user)==='choice' && $selection===[])) return 0;
        if ($booking->get('status') === 'cancelled') throw new RuntimeException('Eine stornierte Buchung kann nicht um Ausstattung ergänzt werden.');

        $manager = $this->sm->get('Booking\Manager\Booking\BillManager');
        $bookingManager = $this->sm->get('Booking\Manager\BookingManager');
        $bills = $manager->getBy(['bid' => $booking->need('bid')]);
        $map = self::billMap($booking);
        $hourlyRates=json_decode($booking->getMeta(BillingService::HOURLY_META_KEY,'{}'),true)?:[];
        $db = $this->sm->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection()->getResource();
        $invoiceCheck = $db->prepare('SELECT iid FROM bs_invoices WHERE uid=? AND period=?');
        $added=0;

        foreach ($reservations as $reservation) {
            [$start,$end] = BillingService::interval([
                'date'=>$reservation->need('date'),'time_start'=>$reservation->need('time_start'),'time_end'=>$reservation->need('time_end'),
            ]);
            $from=$start->format('Y-m-d H:i:s'); $to=$end->format('Y-m-d H:i:s');
            $selected=EquipmentPolicy::resolve($this->sm,$user,$square,$start,$selection);
            foreach ($selected as $id=>$product) {
                $already=false;
                foreach ($bills as $bill) {
                    $mapped=$map[$bill->need('bbid')] ?? null;
                    // Older online product lines have no link or product ID. Do not silently duplicate them.
                    if ((int)$mapped === (int)$id ||
                        ($mapped===null && !$bill->get('service_start') && $bill->get('description')===$product->get('name'))) {
                        if (!$bill->get('service_start') || ($bill->get('service_start')===$from && $bill->get('service_end')===$to)) {
                            $already=true; break;
                        }
                    }
                }
                if ($already) continue;
                if (!$product->isAvailableOn($start)) throw new RuntimeException('Die gewählte Zusatzausstattung ist am Buchungsdatum nicht verfügbar.');
                $invoiceCheck->execute([$booking->need('uid'),$start->format('Y-m-01')]);
                if ($invoiceCheck->fetchColumn()) throw new RuntimeException('Für diesen Monat wurde bereits eine Rechnung ausgestellt. Bitte die Abrechnung separat korrigieren.');
                $data=$product->getBillData($start,$end,$square);
                $data += ['bid'=>$booking->need('bid'),'service_start'=>$from,'service_end'=>$to];
                $bill=$manager->save(new Bill($data));
                $map[$bill->need('bbid')]=(int)$id;
                $hourlyRates[$bill->need('bbid')]=$product->getNetHourlyCents($start);
                $bills[$bill->need('bbid')]=$bill;
                $added++;
            }
        }
        if ($added) {
            $booking->setMeta(self::META_KEY,json_encode($map,JSON_THROW_ON_ERROR));
            $booking->setMeta(BillingService::HOURLY_META_KEY,json_encode($hourlyRates,JSON_THROW_ON_ERROR));
            $bookingManager->save($booking);
        }
        return $added;
    }
}
