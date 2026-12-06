<?php

namespace Square\Controller;

use Booking\Entity\Booking\Bill;
use DateTime;
use RuntimeException;
use Zend\Json\Json;
use Zend\Mvc\Controller\AbstractActionController;

class BookingController extends AbstractActionController
{

    public function customizationAction()
    {
        $dateStartParam = $this->params()->fromQuery('ds');
        $dateEndParam = $this->params()->fromQuery('de');
        $timeStartParam = $this->params()->fromQuery('ts');
        $timeEndParam = $this->params()->fromQuery('te');
        $squareParam = $this->params()->fromQuery('s');

        $serviceManager = @$this->getServiceLocator();
        $squareValidator = $serviceManager->get('Square\Service\SquareValidator');

        $byproducts = $squareValidator->isBookable($dateStartParam, $dateEndParam, $timeStartParam, $timeEndParam, $squareParam);

        $user = $byproducts['user'];

        if (! $user) {
            $query = $this->getRequest()->getUri()->getQueryAsArray();
            $query['ajax'] = 'false';

            $this->redirectBack()->setOrigin('square/booking/customization', [], ['query' => $query]);

            return $this->redirect()->toRoute('user/login');
        }

        if (! $byproducts['bookable'] || $byproducts['square']->need('status') === 'readonly') {
            throw new RuntimeException(sprintf($this->t('This %s is already occupied'), $this->option('subject.square.type')));
        }

        $byproducts['equipmentMode']=\Booking\Service\EquipmentPolicy::mode($user);
        $byproducts['fixedEquipment']=$byproducts['equipmentMode']==='fixed' ? \Booking\Service\EquipmentPolicy::resolve($serviceManager,$user,$byproducts['square'],$byproducts['dateStart']) : [];
        return $this->ajaxViewModel($byproducts);
    }

    public function confirmationAction()
    {
        $dateStartParam = $this->params()->fromQuery('ds');
        $dateEndParam = $this->params()->fromQuery('de');
        $timeStartParam = $this->params()->fromQuery('ts');
        $timeEndParam = $this->params()->fromQuery('te');
        $squareParam = $this->params()->fromQuery('s');
        $quantityParam = $this->params()->fromQuery('q', 1);
        $productsParam = $this->params()->fromQuery('p', 0);
        $playerNamesParam = $this->params()->fromQuery('pn', 0);

        $serviceManager = @$this->getServiceLocator();
        $squareValidator = $serviceManager->get('Square\Service\SquareValidator');
        $bookingTypeService = $serviceManager->get('Booking\Service\BookingTypeService');

        $byproducts = $squareValidator->isBookable($dateStartParam, $dateEndParam, $timeStartParam, $timeEndParam, $squareParam);

        $byproducts['bookingTypeTitles'] = $bookingTypeService->getTypeTitles();

        $user = $byproducts['user'];

        $query = $this->getRequest()->getUri()->getQueryAsArray();
        $query['ajax'] = 'false';

        if (! $user) {
            $this->redirectBack()->setOrigin('square/booking/confirmation', [], ['query' => $query]);

            return $this->redirect()->toRoute('user/login');
        } else {
            $byproducts['url'] = $this->url()->fromRoute('square/booking/confirmation', [], ['query' => $query]);
        }

        if (! $byproducts['bookable'] || $byproducts['square']->need('status') === 'readonly') {
            throw new RuntimeException(sprintf($this->t('This %s is already occupied'), $this->option('subject.square.type')));
        }

        /* Check passed quantity */

        if (! (is_scalar($quantityParam) && ctype_digit((string)$quantityParam) && (int)$quantityParam > 0)) {
            throw new RuntimeException(sprintf($this->t('Invalid %s-amount choosen'), $this->option('subject.square.unit')));
        }

        $square = $byproducts['square'];

        if ($square->need('capacity') - $byproducts['quantity'] < $quantityParam) {
            throw new RuntimeException(sprintf($this->t('Too many %s for this %s choosen'), $this->option('subject.square.unit.plural'), $this->option('subject.square.type')));
        }

        $reviewQuantity = false;
        $postedQuantity = $this->params()->fromPost('bf-quantity');
        if ($postedQuantity !== null) {
            if (!is_scalar($postedQuantity) || !ctype_digit((string)$postedQuantity) || (int)$postedQuantity < 1
                || (int)$postedQuantity > $square->need('capacity') - $byproducts['quantity']) {
                throw new RuntimeException('Ungültige Buchungsmenge.');
            }
            $reviewQuantity = (int)$postedQuantity !== (int)$quantityParam;
            $quantityParam = (int)$postedQuantity;
            $query['q'] = $quantityParam;
            $byproducts['url'] = $this->url()->fromRoute('square/booking/confirmation', [], ['query' => $query]);
        }
        $byproducts['quantityChoosen'] = $quantityParam;

        $equipmentMode=\Booking\Service\EquipmentPolicy::mode($user);
        $selection=[];
        if ($equipmentMode==='choice' && !($productsParam==='0' || $productsParam===0)) {
            if (!is_string($productsParam)) throw new RuntimeException('Malformed product parameter passed');
            foreach (explode(',',$productsParam) as $tuple) {
                $parts=explode(':',$tuple);
                if (count($parts)!==2 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) throw new RuntimeException('Malformed product parameter passed');
                $selection[$parts[0]]=$parts[1];
            }
        }
        $products=\Booking\Service\EquipmentPolicy::resolve($serviceManager,$user,$square,$byproducts['dateStart'],$selection);
        // Reprice an edited selection before accepting a binding booking.
        $reviewEquipment = $reviewQuantity || $this->params()->fromPost('bf-equipment-preview') !== null;
        if ($equipmentMode === 'choice' && $this->params()->fromPost('bf-equipment-present') === '1') {
            $submitted = $this->params()->fromPost('bf-equipment', []);
            $amounts = static function (array $items): array {
                $result = [];
                foreach ($items as $id => $item) $result[$id] = (int) $item->needExtra('amount');
                ksort($result);
                return $result;
            };
            $previous = $amounts($products);
            $products = \Booking\Service\EquipmentPolicy::resolve($serviceManager, $user, $square, $byproducts['dateStart'], $submitted);
            $current = $amounts($products);
            $reviewEquipment = $reviewEquipment || $previous !== $current;
            if ($reviewEquipment) {
                $pairs = [];
                foreach ($current as $id => $amount) $pairs[] = $id . ':' . $amount;
                $query['p'] = $pairs ? implode(',', $pairs) : '0';
                $byproducts['url'] = $this->url()->fromRoute('square/booking/confirmation', [], ['query' => $query]);
                $byproducts['equipmentReviewed'] = true;
            }
        }
        $byproducts['products']=$products;
        $byproducts['equipmentMode']=$equipmentMode;
        $byproducts['equipmentAvailable']=array_filter($serviceManager->get('Square\Manager\SquareProductManager')->getBySquare($square),fn($product)=>$product->isAvailableOn($byproducts['dateStart']));

        /* Check passed player names */

        if ($playerNamesParam) {
            $playerNames = Json::decode($playerNamesParam, Json::TYPE_ARRAY);

            foreach ($playerNames as $playerName) {
                if (strlen(trim($playerName['value'])) < 5 || ! str_contains(trim($playerName['value']), ' ')) {
                    throw new RuntimeException('Die <b>vollständigen Vor- und Nachnamen</b> der anderen Spieler sind erforderlich');
                }
            }
        } else {
            $playerNames = null;
        }

        // The first modal includes participant fields; keep the legacy query format
        // for links from the former customization step.
        if ($this->getRequest()->isPost() && $this->params()->fromPost('bf-participants-present') === '1') {
            $playerNames = [];
            $mode = $square->getMeta('capacity-ask-names');
            if ($mode) {
                $required = str_starts_with($mode, 'required');
                for ($i = 2; $i <= (int)$quantityParam; $i++) {
                    $fields = ['name'];
                    if (str_contains($mode, '-email')) $fields[] = 'email';
                    if (str_contains($mode, '-phone')) $fields[] = 'phone';
                    foreach ($fields as $suffix) {
                        $field = 'sb-player-' . $suffix . '-' . $i;
                        $value = $this->params()->fromPost($field, '');
                        if (!is_string($value)) throw new RuntimeException('Ungültige Teilnehmerangaben.');
                        $value = trim($value);
                        if (!$reviewEquipment && (($required && !$value) || ($suffix === 'name' && $value && (strlen($value) < 5 || !str_contains($value, ' '))))) {
                            $byproducts['message'] = 'Bitte geben Sie die erforderlichen Teilnehmerangaben einschließlich vollständiger Vor- und Nachnamen ein.';
                        }
                        if ($value !== '') $playerNames[] = ['name' => $field, 'value' => $value];
                    }
                }
            }
        }
        $byproducts['playerNames'] = $playerNames ?: [];
        /* Check booking form submission */

        $acceptRulesDocument = $this->params()->fromPost('bf-accept-rules-document');
        $acceptRulesText = $this->params()->fromPost('bf-accept-rules-text');
        $confirmationHash = $this->params()->fromPost('bf-confirm');
        $confirmationHashOriginal = sha1('Quick and dirty' . floor(time() / 1800));
        $byproducts['formValues'] = [];
        foreach (['bf-accept-rules-document', 'bf-accept-rules-text', 'bf-custom-name', 'bf-type', 'bf-user-notes'] as $field) {
            $value = $this->params()->fromPost($field);
            if (is_string($value)) $byproducts['formValues'][$field] = $value;
        }

        if ($confirmationHash && !$reviewEquipment) {
            if ($square->getMeta('rules.document.file') && $acceptRulesDocument != 'on') {
                $byproducts['message'] = sprintf($this->t('%sNote:%s Please read and accept the "%s".'),
                    '<b>', '</b>', $square->getMeta('rules.document.name', 'Rules-document'));
            }

            if ($square->getMeta('rules.text') && $acceptRulesText != 'on') {
                $byproducts['message'] = sprintf($this->t('%sNote:%s Please read and accept our rules and notes.'),
                    '<b>', '</b>');
            }

            if ($confirmationHash != $confirmationHashOriginal) {
                $byproducts['message'] = sprintf($this->t('%We are sorry:%s This did not work somehow. Please try again.'),
                    '<b>', '</b>');
            }

            if (! isset($byproducts['message'])) {

                $bills = array();

                foreach ($products as $product) {
                    foreach ($product->getBillPositions($byproducts['dateStart'], $byproducts['dateEnd'], $square) as [$data, $rate]) {
                        $bill = new Bill($data);
                        $bill->setExtra('equipment-product-id', $product->need('spid'));
                        $bill->setExtra('net-hourly-cents', $rate);
                        $bills[] = $bill;
                    }
                }

                if ($square->get('allow_notes')) {
                    $userNotes = "Anmerkungen des Benutzers:\n" . $this->params()->fromPost('bf-user-notes');
                } else {
                    $userNotes = '';
                }

                $type = $this->params()->fromPost('bf-type');

                if (! ($type && $bookingTypeService->checkType($type))) {
                    $type = null;
                }

                if ($square->getMeta('allow-custom-name', 'false') == 'true') {
                    $customName = trim($this->params()->fromPost('bf-custom-name'));
                } else {
                    $customName = null;
                }

                $bookingService = $serviceManager->get('Booking\Service\BookingService');
                $bookingService->createSingle($user, $square, $quantityParam, $byproducts['dateStart'], $byproducts['dateEnd'], $bills, array(
                    'player-names' => serialize($playerNames),
                    'notes' => $userNotes,
                    'type' => $type,
                    'custom-name' => $customName,
                ));

                $this->flashMessenger()->addSuccessMessage(sprintf($this->t('%sCongratulations:%s Your %s has been booked!'),
                    '<b>', '</b>', $this->option('subject.square.type')));

                return $this->redirectBack()->toOrigin();
            }
        }

        return $this->ajaxViewModel($byproducts, null, 'square/booking/confirmation');
    }

    public function cancellationAction()
    {
        $bid = $this->params()->fromQuery('bid');

        if (! (is_numeric($bid) && $bid > 0)) {
            throw new RuntimeException('This booking does not exist');
        }

        $serviceManager = @$this->getServiceLocator();
        $bookingManager = $serviceManager->get('Booking\Manager\BookingManager');
        $squareValidator = $serviceManager->get('Square\Service\SquareValidator');

        $booking = $bookingManager->get($bid);

        $cancellable = $squareValidator->isCancellable($booking);

        if (! $cancellable) {
            throw new RuntimeException('This booking cannot be cancelled anymore online.');
        }

        $origin = $this->redirectBack()->getOriginAsUrl();

        /* Check cancellation confirmation */

        $confirmed = $this->params()->fromQuery('confirmed');

        if ($confirmed == 'true' && $this->getRequest()->isPost()) {
            \Booking\Service\CancellationConfirmation::validate($this->params()->fromPost('cancel-token'));

            $bookingService = $serviceManager->get('Booking\Service\BookingService');
            $connection = $serviceManager->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection();
            $connection->beginTransaction();
            try {
                (new \Booking\Service\BillingService($serviceManager))->recordCancellation((int) $bid);
                $bookingService->cancelSingle($booking);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollback();
                throw $e;
            }

            $this->flashMessenger()->addSuccessMessage(sprintf($this->t('Your booking has been %scancelled%s.'),
                '<b>', '</b>'));

            return $this->redirectBack()->toOrigin();
        }

        return $this->ajaxViewModel(array(
            'bid' => $bid,
            'cancellationQuote' => (new \Booking\Service\BillingService($serviceManager))->cancellationQuote((int)$bid),
            'cancelToken' => \Booking\Service\CancellationConfirmation::token(),
            'origin' => $origin,
        ));
    }

    public function reservationCancellationAction()
    {
        $rid = $this->params()->fromQuery('rid');

        if (! (is_numeric($rid) && $rid > 0)) {
            throw new RuntimeException('This reservation does not exist');
        }

        $serviceManager = @$this->getServiceLocator();
        $bookingManager = $serviceManager->get('Booking\Manager\BookingManager');
        $reservationManager = $serviceManager->get('Booking\Manager\ReservationManager');
        $squareValidator = $serviceManager->get('Square\Service\SquareValidator');

        $reservation = $reservationManager->get($rid);
        $booking = $bookingManager->get($reservation->need('bid'));

        if (! $squareValidator->isReservationCancellable($booking)) {
            throw new RuntimeException('This reservation cannot be cancelled.');
        }

        $date = $reservation->need('date');
        $reservationStart = new DateTime($date . ' ' . $reservation->need('time_start'));
        $timeEnd = $reservation->need('time_end');
        $reservationEnd = new DateTime($date . ' ' . ($timeEnd == '00:00:00' || $timeEnd == '00:00' ? '24:00:00' : $timeEnd));

        $selectedStart = null;
        $selectedEnd = null;
        $startParam = $this->params()->fromQuery('start');
        $endParam = $this->params()->fromQuery('end');

        if ($startParam !== null || $endParam !== null) {
            foreach ([$startParam, $endParam] as $param) {
                if (! is_string($param)) {
                    throw new RuntimeException('The passed time range is invalid');
                }

                $parsed = DateTime::createFromFormat('!Y-m-d H:i:s', $param);

                if (! $parsed || $parsed->format('Y-m-d H:i:s') !== $param) {
                    throw new RuntimeException('The passed time range is invalid');
                }
            }

            $selectedStart = max($reservationStart, new DateTime($startParam));
            $selectedEnd = min($reservationEnd, new DateTime($endParam));

            if ($selectedStart >= $selectedEnd) {
                throw new RuntimeException('The passed time range is invalid');
            }
        }

        $partial = $selectedStart && ($selectedStart > $reservationStart || $selectedEnd < $reservationEnd);
        $origin = $this->redirectBack()->getOriginAsUrl();

        if ($this->params()->fromQuery('confirmed') == 'true' && $this->getRequest()->isPost()) {
            \Booking\Service\CancellationConfirmation::validate($this->params()->fromPost('cancel-token'));
            if ($this->params()->fromQuery('scope') == 'selected') {
                if (! $selectedStart) {
                    throw new RuntimeException('The passed time range is invalid');
                }

                $sliceStart = $selectedStart;
                $sliceEnd = $selectedEnd;
            } else {
                $sliceStart = $reservationStart;
                $sliceEnd = $reservationEnd;
            }
            $connection = $serviceManager->get('Zend\Db\Adapter\Adapter')->getDriver()->getConnection();
            $connection->beginTransaction();
            try {
                (new \Booking\Service\BillingService($serviceManager))->recordCancellation((int) $booking->need('bid'), (int) $rid, $sliceStart, $sliceEnd);
                $reservationManager->cancelInRange($reservation, $sliceStart, $sliceEnd);
                $connection->commit();
            } catch (\Throwable $e) {
                $connection->rollback();
                throw $e;
            }

            $this->flashMessenger()->addSuccessMessage(sprintf($this->t('Your reservation has been %scancelled%s.'),
                '<b>', '</b>'));

            return $this->redirectBack()->toOrigin();
        }

        return $this->ajaxViewModel(array(
            'rid' => $rid,
            'cancellationQuote' => (new \Booking\Service\BillingService($serviceManager))->cancellationQuote((int)$booking->need('bid'),(int)$rid),
            'partialQuote' => $partial ? (new \Booking\Service\BillingService($serviceManager))->cancellationQuote((int)$booking->need('bid'),(int)$rid,$selectedStart,$selectedEnd) : null,
            'cancelToken' => \Booking\Service\CancellationConfirmation::token(),
            'origin' => $origin,
            'reservationStart' => substr($reservation->need('time_start'), 0, 5),
            'reservationEnd' => $reservationEnd->format('Y-m-d') == $date ? $reservationEnd->format('H:i') : '24:00',
            'selectedStart' => $selectedStart,
            'selectedEnd' => $selectedEnd,
            'partial' => $partial,
        ));
    }

}
