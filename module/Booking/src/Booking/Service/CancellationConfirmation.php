<?php
namespace Booking\Service;

use Zend\Session\Container;

/** Protect cancellation requests because they may create a financial obligation. */
class CancellationConfirmation
{
    public static function token(): string
    {
        $session = new Container('booking_cancellation');
        if (!$session->token) $session->token = bin2hex(random_bytes(32));
        return $session->token;
    }

    public static function validate($submitted): void
    {
        if (!is_string($submitted) || !hash_equals(self::token(), $submitted)) {
            throw new \RuntimeException('Ungültige Stornobestätigung. Bitte erneut bestätigen.');
        }
    }
}
