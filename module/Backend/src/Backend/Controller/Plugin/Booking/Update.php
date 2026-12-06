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

class Update extends AbstractPlugin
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

    public function __invoke($rid, $newUser, $newTimeStart, $newTimeEnd, $newDate, $newSquare,
        $newStatusBilling, $newQuantity, $newNotes = null, $mode = null, $newType = null, $newCustomName = null, $equipment = [])
    {
        $controller = $this->getController();
        $controller->authorize('admin.booking');

        if (! $this->connection->inTransaction()) {
            $this->connection->beginTransaction();
            $transaction = true;
        } else {
            $transaction = false;
        }

        try {

            $reservation = $this->reservationManager->get($rid);
            $booking = $this->bookingManager->get($reservation->get('bid'));

            $oldSid=$booking->need('sid');
            $oldDate=$reservation->need('date');
            $oldStart=$reservation->need('time_start');
            $oldEnd=$reservation->need('time_end');
            /* Update booking */

            if ($mode == null || $mode == 'booking') {

                /* Determine or create user */

                if (preg_match('/\(([0-9]+)\)/', $newUser, $matches)) {
                    $user = $this->userManager->get($matches[1]);
                } else {
                    $users = $this->userManager->getBy(['email' => $newUser]);

                    if ($users) {
                        $user = current($users);
                    } else {
                        $users = $this->userManager->getBy(['alias' => $newUser]);

                        if ($users) {
                            $user = current($users);
                        } else {
                            $user = null;
                        }
                    }
                }

                if (! ($user instanceof User)) {
                    $user = $this->userManager->create($newUser);
                }

                if ($user->getMeta('merged-into')) throw new \RuntimeException('Dieses Benutzerkonto wurde zusammengeführt. Bitte das Zielkonto auswählen.');

                /* Determine square */

                if ($newSquare instanceof Square) {
                    $square = $this->squareManager->get($newSquare->get('sid'));
                } else {
                    $square = $this->squareManager->get($newSquare);
                }

                /* Save booking */

                $booking->set('uid', $user->need('uid'));
                $booking->set('sid', $square->need('sid'));
                $booking->set('status_billing', $newStatusBilling);
                $booking->set('quantity', $newQuantity);
                $booking->setMeta('notes', $newNotes);
                $booking->setMeta('type', $newType);
                $booking->setMeta('custom-name', $newCustomName);

                $this->bookingManager->save($booking);
            }

            /* Update reservation */

            if ($mode == null || $mode == 'reservation') {

                /* Determine date */

                $newDate = new \DateTime($newDate);

                /* Save reservation */

                $reservation->set('time_start', $newTimeStart);
                $reservation->set('time_end', $newTimeEnd);
                $reservation->set('date', $newDate->format('Y-m-d'));

                $this->reservationManager->save($reservation);
            }

            if ($oldSid!=$booking->need('sid') || $oldDate!=$reservation->need('date') || substr($oldStart,0,5)!==substr($reservation->need('time_start'),0,5) || substr($oldEnd,0,5)!==substr($reservation->need('time_end'),0,5)) {
                $targets=$oldSid!=$booking->need('sid')?$this->reservationManager->getBy(['bid'=>$booking->need('bid')]):[$reservation];
                $manager=$controller->getServiceLocator()->get('Event\Manager\EventManager');
                foreach ($targets as $current) {
                    [$a,$b]=\Booking\Service\BillingService::interval(['date'=>$current->need('date'),'time_start'=>$current->need('time_start'),'time_end'=>$current->need('time_end')]);
                    \Event\Manager\BlockingRules::assertAvailable($manager,(int)$booking->need('sid'),$a,$b);
                }
            }
            if ($controller->authorize()->get('status') !== 'admin') {
                $square = $this->squareManager->get($booking->need('sid'));
                foreach ($this->reservationManager->getBy(['bid'=>$booking->need('bid')]) as $current) {
                    [$start,$end] = \Booking\Service\BillingService::interval(['date'=>$current->need('date'),'time_start'=>$current->need('time_start'),'time_end'=>$current->need('time_end')]);
                    if (\Square\Service\Changeover::hasConflict($this->reservationManager,$this->bookingManager,$square,$booking->need('uid'),$start,$end)) throw new \RuntimeException('Wechselpuffer erforderlich.');
                }
            }
            if ($equipment && (!is_array($equipment) || array_filter($equipment, static fn($value)=>$value!=='' && $value!=='0' && $value!==0))) {
                $square = $this->squareManager->get($booking->need('sid'));
                $targets = $mode === 'booking' ? $this->reservationManager->getBy(['bid'=>$booking->need('bid')]) : [$reservation];
                (new \Booking\Service\EquipmentService($controller->getServiceLocator()))->add($booking,$square,$targets,$equipment);
            }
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
