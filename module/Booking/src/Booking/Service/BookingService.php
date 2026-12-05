<?php

namespace Booking\Service;

use Base\Manager\OptionManager;
use Base\Service\AbstractService;
use Base\View\Helper\DateRange;
use Booking\Entity\Booking;
use Booking\Entity\Booking\Bill;
use Booking\Manager\Booking\BillManager;
use Booking\Manager\BookingManager;
use Booking\Manager\ReservationManager;
use DateTime;
use Exception;
use RuntimeException;
use Square\Entity\Square;
use Square\Manager\SquarePricingManager;
use User\Entity\User;
use Zend\Db\Adapter\Driver\ConnectionInterface;
use Zend\ServiceManager\ServiceLocatorInterface;

class BookingService extends AbstractService
{

    protected $optionManager;
    protected $bookingManager;
    protected $billManager;
    protected $reservationManager;
    protected $squarePricingManager;
    protected $viewHelperManager;
    protected $connection;

    public function __construct(
        OptionManager $optionManager,
        BookingManager $bookingManager,
        BillManager $billManager,
        ReservationManager $reservationManager,
        SquarePricingManager $squarePricingManager,
        ServiceLocatorInterface $viewHelperManager,
        ConnectionInterface $connection)
    {
        $this->optionManager = $optionManager;
        $this->bookingManager = $bookingManager;
        $this->billManager = $billManager;
        $this->reservationManager = $reservationManager;
        $this->squarePricingManager = $squarePricingManager;
        $this->viewHelperManager = $viewHelperManager;
        $this->connection = $connection;
    }

    public function createSingle(User $user, Square $square, $quantity, DateTime $dateTimeStart, DateTime $dateTimeEnd, array $bills = array(), array $meta = array())
    {
        if (! $this->connection->inTransaction()) {
            $this->connection->beginTransaction();
            $transaction = true;
        } else {
            $transaction = false;
        }

        try {

            if ($user->get('status') !== 'admin' && (int) $square->getMeta('billing.changeover', 0) > 0) {
                $lock = $this->connection->getResource()->prepare('SELECT sid FROM bs_squares WHERE sid = ? FOR UPDATE');
                $lock->execute([$square->need('sid')]);
                if (\Square\Service\Changeover::hasConflict($this->reservationManager, $this->bookingManager, $square, $user->need('uid'), $dateTimeStart, $dateTimeEnd)) {
                    throw new RuntimeException('Zwischen Buchungen unterschiedlicher Benutzer ist ein Wechselpuffer erforderlich.');
                }
            }

            $booking = new Booking(array(
                'uid' => $user->need('uid'),
                'sid' => $square->need('sid'),
                'status' => 'single',
                'status_billing' => 'pending',
                'visibility' => 'public',
                'quantity' => $quantity,
            ), $meta);

            $this->bookingManager->save($booking);

            $reservations = $this->reservationManager->createInRange($booking, $dateTimeStart, $dateTimeEnd);

            $booking->setExtra('reservations', $reservations);

            foreach ($reservations as $reservation) {
                [$start, $end] = BillingService::interval([
                    'date' => $reservation->need('date'),
                    'time_start' => $reservation->need('time_start'),
                    'time_end' => $reservation->need('time_end'),
                ]);
                $pricing = $this->squarePricingManager->getFinalPricingInRange(clone $start, clone $end, $square, $quantity);
                if (!$pricing) continue;
                $dateRangeHelper = $this->viewHelperManager->get('DateRange');
                $description = sprintf('%s %s, %s', $this->optionManager->need('subject.square.type'), $this->t($square->need('name')), $dateRangeHelper($start,$end));
                $roomBill = new Bill([
                    'description'=>$description,'quantity'=>$quantity,'time'=>$pricing['seconds'],
                    'price'=>$pricing['price'],'rate'=>$pricing['rate'],'gross'=>1,
                    'service_start'=>$start->format('Y-m-d H:i:s'),'service_end'=>$end->format('Y-m-d H:i:s'),
                ]);
                $roomBill->setExtra('net-hourly-cents',$pricing['net_hourly_cents']??null);
                array_unshift($bills,$roomBill);
            }

            if ($bills) {
                $extraBills = array();
                $equipmentMap = [];
                $hourlyRates = [];

                foreach ($bills as $bill) {
                    if (! ($bill instanceof Bill)) {
                        throw new RuntimeException('Invalid bills array passed');
                    }

                    $bill->set('bid', $booking->need('bid'));

                    $this->billManager->save($bill);

                    $extraBills[$bill->need('bbid')] = $bill;
                    $hourlyRates[$bill->need('bbid')] = $bill->getExtra('net-hourly-cents');
                    if ($bill->getExtra('equipment-product-id')) $equipmentMap[$bill->need('bbid')] = (int)$bill->getExtra('equipment-product-id');
                }

                $booking->setExtra('bills', $extraBills);
                if ($equipmentMap) $booking->setMeta(EquipmentService::META_KEY,json_encode($equipmentMap,JSON_THROW_ON_ERROR));
                $booking->setMeta(BillingService::HOURLY_META_KEY,json_encode($hourlyRates,JSON_THROW_ON_ERROR));
                $this->bookingManager->save($booking);
            }

            if ($transaction) {
                $this->connection->commit();
                $transaction = false;
            }

            $this->getEventManager()->trigger('create.single', $booking);

            return $booking;

        } catch (Exception $e) {
            if ($transaction) {
                $this->connection->rollback();
            }

            throw $e;
        }
    }

    public function cancelSingle(Booking $booking)
    {
        if ($booking->get('status') === 'cancelled') {
            return $booking;
        }
        $booking->setMeta('cancelled', date('Y-m-d H:i:s'));
        $booking->set('status', 'cancelled');

        $this->bookingManager->save($booking);

        $this->getEventManager()->trigger('cancel.single', $booking);

        return $booking;
    }

}
