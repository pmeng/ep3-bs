<?php
namespace Square\Service;

use DateTime;
use Square\Entity\Square;
use Booking\Manager\BookingManager;
use Booking\Manager\ReservationManager;

class Changeover
{
    public static function conflicts(int $start, int $end, int $otherStart, int $otherEnd, int $seconds): bool
    {
        // Actual overlaps are left to the existing room capacity logic.
        return ($otherEnd <= $start && $start - $otherEnd < $seconds)
            || ($otherStart >= $end && $otherStart - $end < $seconds);
    }

    public static function hasConflict(ReservationManager $reservations, BookingManager $bookings, Square $square, $uid, DateTime $start, DateTime $end): bool
    {
        $seconds = 60 * (int) $square->getMeta('billing.changeover', 0);
        if ($seconds <= 0) return false;
        $rows = $reservations->getInRange((clone $start)->modify("-$seconds seconds"), (clone $end)->modify("+$seconds seconds"));
        $bookings->getByReservations($rows);
        foreach ($rows as $row) {
            $booking = $row->needExtra('booking');
            if ($booking->get('sid') != $square->get('sid') || $booking->get('uid') == $uid ||
                $booking->get('status') === 'cancelled' || $booking->get('visibility') !== 'public') continue;
            $otherStart = new DateTime($row->need('date').' '.$row->need('time_start'));
            $time = $row->need('time_end');
            $otherEnd = new DateTime($row->need('date').' '.($time === '00:00:00' ? '24:00:00' : $time));
            if (self::conflicts($start->getTimestamp(), $end->getTimestamp(), $otherStart->getTimestamp(), $otherEnd->getTimestamp(), $seconds)) return true;
        }
        return false;
    }
}
