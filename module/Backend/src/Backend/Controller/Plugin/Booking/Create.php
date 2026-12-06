<?php

namespace Backend\Controller\Plugin\Booking;

use Booking\Entity\Booking;
use Booking\Manager\BookingManager;
use Booking\Manager\ReservationManager;
use Square\Entity\Square;
use Square\Manager\SquareManager;
use User\Entity\User;
use User\Manager\UserManager;
use Zend\Db\Adapter\Driver\ConnectionInterface;
use Zend\Mvc\Controller\Plugin\AbstractPlugin;

class Create extends AbstractPlugin
{

    protected $bookingManager;
    protected $reservationManager;
    protected $squareManager;
    protected $userManager;
    protected $connection;

    public function __construct(BookingManager $bookingManager, ReservationManager $reservationManager,
        SquareManager $squareManager, UserManager $userManager, ConnectionInterface $connection)
    {
        $this->bookingManager = $bookingManager;
        $this->reservationManager = $reservationManager;
        $this->squareManager = $squareManager;
        $this->userManager = $userManager;
        $this->connection = $connection;
    }

    public function __invoke($user, $timeStart, $timeEnd, $dateStart, $dateEnd, $repeat, $square, $statusBilling, $quantity, $notes = null, $creator = null, $type = null, $customName = null, $equipment = [])
    {
        $controller = $this->getController();

        if (! $this->connection->inTransaction()) {
            $this->connection->beginTransaction();
            $transaction = true;
        } else {
            $transaction = false;
        }

        try {

            /* Determine or create user */

            if (preg_match('/\(([0-9]+)\)/', $user, $matches)) {
                $user = $this->userManager->get($matches[1]);
            } else {
                $users = $this->userManager->getBy(['email' => $user]);

                if ($users) {
                    $user = current($users);
                } else {
                    $users = $this->userManager->getBy(['alias' => $user]);

                    if ($users) {
                        $user = current($users);
                    }
                }
            }

            if (! ($user instanceof User)) {
                $user = $this->userManager->create($user);
            }

            if ($user->getMeta('merged-into')) throw new \RuntimeException('Dieses Benutzerkonto wurde zusammengeführt. Bitte das Zielkonto auswählen.');

            /* Determine square */

            if ($square instanceof Square) {
                $square = $this->squareManager->get($square->get('sid'));
            } else {
                $square = $this->squareManager->get($square);
            }

            /* Determine status */

            $repeat = intval($repeat);

            if ($repeat == 0) {
                $status = 'single';

                $controller->authorize('admin.booking, calendar.create-single-bookings');
            } else {
                $status = 'subscription';

                $controller->authorize('admin.booking, calendar.create-subscription-bookings');
            }

            /* Determine visibility */

            $visibility = 'public';

            /* Determine date */

            $dateStart = new \DateTime($dateStart);
            $dateEnd = new \DateTime($dateEnd);

            /* Determine booking meta */

            $bookingMeta = array();

            if ($status == 'subscription') {
                $bookingMeta['date_start'] = $dateStart->format('Y-m-d');
                $bookingMeta['date_end'] = $dateEnd->format('Y-m-d');
                $bookingMeta['time_start'] = $timeStart;
                $bookingMeta['time_end'] = $timeEnd;
                $bookingMeta['repeat'] = $repeat;
            }

            $bookingMeta['notes'] = $notes;
            $bookingMeta['creator'] = $creator;

            if ($type) {
                $bookingMeta['type'] = $type;
            }

            if ($customName) {
                $bookingMeta['custom-name'] = $customName;
            }

            /* Create booking */

            $booking = new Booking(array(
                'uid' => $user->need('uid'),
                'sid' => $square->need('sid'),
                'status' => $status,
                'status_billing' => $statusBilling,
                'visibility' => $visibility,
                'quantity' => $quantity,
            ), $bookingMeta);

            $this->bookingManager->save($booking);

            /* Determine reservations */

            if ($status == 'single') {
                $reservation = $this->reservationManager->create($booking, $dateStart, $timeStart, $timeEnd);
                $reservations = [$reservation->need('rid') => $reservation];
            } else {
                $reservations = $this->reservationManager->createByRange($booking, $dateStart, $dateEnd, $timeStart, $timeEnd, $repeat);
            }

            $booking->setExtra('reservations', $reservations);
            $actor = $controller->authorize();
            $sm = $controller->getServiceLocator();
            $priceManager = $sm->get('Square\Manager\SquarePricingManager');
            $billManager = $sm->get('Booking\Manager\Booking\BillManager');
            $hourlyRates=[];
            foreach ($reservations as $reservation) {
                [$start,$end] = \Booking\Service\BillingService::interval(['date'=>$reservation->need('date'),'time_start'=>$reservation->need('time_start'),'time_end'=>$reservation->need('time_end')]);
                \Event\Manager\BlockingRules::assertAvailable($sm->get('Event\Manager\EventManager'),(int)$square->need('sid'),$start,$end);
                if ($actor->get('status') !== 'admin' && \Square\Service\Changeover::hasConflict($this->reservationManager,$this->bookingManager,$square,$user->need('uid'),$start,$end)) {
                    throw new \RuntimeException('Wechselpuffer erforderlich.');
                }
                $price = $priceManager->getFinalPricingInRange(clone $start,clone $end,$square,$quantity);
                if ($price) { $bill=$billManager->save(new \Booking\Entity\Booking\Bill([
                    'bid'=>$booking->need('bid'),'description'=>$square->need('name'),'quantity'=>$quantity,
                    'time'=>$price['seconds'],'price'=>$price['price'],'rate'=>$price['rate'],'gross'=>1,
                    'service_start'=>$start->format('Y-m-d H:i:s'),'service_end'=>$end->format('Y-m-d H:i:s'),
                ])); $hourlyRates[$bill->need('bbid')]=$price['net_hourly_cents']??null; }
            }
            if ($hourlyRates) {
                $booking->setMeta(\Booking\Service\BillingService::HOURLY_META_KEY,json_encode($hourlyRates,JSON_THROW_ON_ERROR));
                $this->bookingManager->save($booking);
            }

            if ($equipment) $controller->authorize('admin.booking');
            (new \Booking\Service\EquipmentService($sm))->add($booking,$square,$reservations,$equipment);
            if ($transaction) {
                $this->connection->commit();
                $transaction = false;
            }

            return $booking;

        } catch (\Exception $e) {
            if ($transaction) {
                $this->connection->rollback();
            }

            throw $e;
        }
    }

}
