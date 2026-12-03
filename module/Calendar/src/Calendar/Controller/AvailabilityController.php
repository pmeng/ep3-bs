<?php

namespace Calendar\Controller;

use DateTime;
use DateTimeZone;
use InvalidArgumentException;
use Zend\Mvc\Controller\AbstractActionController;

/**
 * Public, privacy-preserving iCalendar feed for visible ep3 rooms.
 *
 * The feed mirrors the public calendar: only public bookings and enabled
 * events are exported, and no booking names, notes, or booking IDs are sent.
 */
class AvailabilityController extends AbstractActionController
{
    private const MAX_DAYS = 90;
    private const TZID = 'Europe/Vienna';

    public function indexAction()
    {
        $timezone = new DateTimeZone(self::TZID);

        try {
            $fromParam = $this->params()->fromQuery('from');
            $from = $this->parseDate($fromParam ?: (new DateTime('today', $timezone))->format('Y-m-d'), $timezone);

            $toParam = $this->params()->fromQuery('to');
            if ($toParam) {
                $to = $this->parseDate($toParam, $timezone);
                if ($to < $from) {
                    throw new InvalidArgumentException('The end date must not be before the start date.');
                }
                $endExclusive = (clone $to)->modify('+1 day');
            } else {
                $days = (int) $this->option('service.calendar.days', 1);
                $days = max(1, min(self::MAX_DAYS, $days));
                $endExclusive = (clone $from)->modify('+' . $days . ' days');
            }

            $requestedDays = (int) $from->diff($endExclusive)->format('%a');
            if ($requestedDays < 1 || $requestedDays > self::MAX_DAYS) {
                throw new InvalidArgumentException('The requested date range must be between 1 and 90 days.');
            }

            $serviceManager = $this->getServiceLocator();
            $squareManager = $serviceManager->get('Square\\Manager\\SquareManager');
            $squares = $this->selectSquares($squareManager->getAllVisible(), $this->params()->fromQuery('squares'));

            $reservationManager = $serviceManager->get('Booking\\Manager\\ReservationManager');
            $bookingManager = $serviceManager->get('Booking\\Manager\\BookingManager');
            $reservations = $reservationManager->getInRange(clone $from, clone $endExclusive);
            $bookingManager->getByReservations($reservations);

            $eventManager = $serviceManager->get('Event\\Manager\\EventManager');
            $events = $eventManager->getInRange(clone $from, clone $endExclusive);

            $ical = $this->buildCalendar($reservations, $events, $squares, $timezone);
        } catch (InvalidArgumentException $exception) {
            $response = $this->getResponse();
            $response->setStatusCode(400);
            $response->getHeaders()->addHeaderLine('Content-Type', 'text/plain; charset=utf-8');
            $response->setContent($exception->getMessage());
            return $response;
        }

        $response = $this->getResponse();
        $response->getHeaders()->addHeaderLine('Content-Type', 'text/calendar; charset=utf-8');
        $response->getHeaders()->addHeaderLine('Content-Disposition', 'inline; filename="raumverfuegbarkeit.ics"');
        $response->getHeaders()->addHeaderLine('Cache-Control', 'public, max-age=60');
        $response->setContent($ical);

        return $response;
    }

    private function parseDate($value, DateTimeZone $timezone)
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new InvalidArgumentException('Dates must use YYYY-MM-DD format.');
        }

        $date = DateTime::createFromFormat('!Y-m-d', $value, $timezone);
        $errors = DateTime::getLastErrors();

        if (! $date || ($errors && ($errors['warning_count'] || $errors['error_count'])) || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('A supplied date is invalid.');
        }

        return $date;
    }

    private function selectSquares(array $visibleSquares, $requested)
    {
        if (! $requested) {
            return $visibleSquares;
        }

        if (! is_string($requested)) {
            throw new InvalidArgumentException('The requested room filter is invalid.');
        }

        $selected = array();
        foreach (explode(',', $requested) as $sid) {
            if (! ctype_digit($sid) || ! isset($visibleSquares[$sid])) {
                throw new InvalidArgumentException('The requested room filter is invalid.');
            }
            $selected[$sid] = $visibleSquares[$sid];
        }

        if (! $selected) {
            throw new InvalidArgumentException('At least one visible room must be selected.');
        }

        return $selected;
    }

    private function buildCalendar(array $reservations, array $events, array $squares, DateTimeZone $timezone)
    {
        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//DrMeng//ep3 Room Availability//DE',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:Raumbelegung',
        );

        $stamp = gmdate('Ymd\\THis\\Z');

        foreach ($reservations as $reservation) {
            $booking = $reservation->needExtra('booking');

            // Match ep3's public calendar visibility rules.
            if ($booking->need('status') === 'cancelled' || $booking->need('visibility') !== 'public') {
                continue;
            }

            $sid = (string) $booking->need('sid');
            if (! isset($squares[$sid])) {
                continue;
            }

            $start = $this->reservationDateTime($reservation->need('date'), $reservation->need('time_start'), $timezone);
            $end = $this->reservationDateTime($reservation->need('date'), $reservation->need('time_end'), $timezone);
            $uid = hash('sha256', 'reservation|' . $reservation->need('rid') . '|' . $sid) . '@therapeuten.drmeng.at';

            $lines = array_merge($lines, $this->eventLines($uid, 'Gebucht', $squares[$sid]->need('name'), $start, $end, $stamp));
        }

        foreach ($events as $event) {
            if ($event->need('status') !== 'enabled') {
                continue;
            }

            $eventSid = $event->get('sid');
            $targetSquares = $eventSid ? array_intersect_key($squares, array((string) $eventSid => true)) : $squares;
            if (! $targetSquares) {
                continue;
            }

            $start = new DateTime($event->need('datetime_start'), $timezone);
            $end = new DateTime($event->need('datetime_end'), $timezone);

            foreach ($targetSquares as $sid => $square) {
                $uid = hash('sha256', 'event|' . $event->need('eid') . '|' . $sid) . '@therapeuten.drmeng.at';
                $lines = array_merge($lines, $this->eventLines($uid, 'Gebucht', $square->need('name'), $start, $end, $stamp));
            }
        }

        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", $lines) . "\r\n";
    }

    private function reservationDateTime($date, $time, DateTimeZone $timezone)
    {
        if (substr($time, 0, 5) === '24:00') {
            $dateTime = new DateTime($date . ' 00:00:00', $timezone);
            return $dateTime->modify('+1 day');
        }

        return new DateTime($date . ' ' . $time, $timezone);
    }

    private function eventLines($uid, $summary, $location, DateTime $start, DateTime $end, $stamp)
    {
        $utc = new DateTimeZone('UTC');
        $startUtc = clone $start;
        $endUtc = clone $end;
        $startUtc->setTimezone($utc);
        $endUtc->setTimezone($utc);

        return array(
            'BEGIN:VEVENT',
            'UID:' . $uid,
            'DTSTAMP:' . $stamp,
            'DTSTART:' . $startUtc->format('Ymd\\THis\\Z'),
            'DTEND:' . $endUtc->format('Ymd\\THis\\Z'),
            'SUMMARY:' . $this->escapeIcalText($summary),
            'LOCATION:' . $this->escapeIcalText($location),
            'TRANSP:OPAQUE',
            'STATUS:CONFIRMED',
            'END:VEVENT',
        );
    }

    private function escapeIcalText($value)
    {
        return str_replace(array('\\', ";", ',', "\r\n", "\n", "\r"), array('\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'), (string) $value);
    }
}
