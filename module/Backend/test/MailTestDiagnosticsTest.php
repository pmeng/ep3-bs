<?php

require __DIR__ . '/../src/Backend/Service/MailTestDiagnostics.php';

use Backend\Service\MailTestDiagnostics;

foreach ([
    ['535 Authentication credentials invalid: secret', 'SMTP-Anmeldung'],
    ['Unable to enable TLS crypto: secret', 'TLS-Verbindung'],
    ['Connection timed out: secret', 'Mailserver nicht erreichbar'],
    ['550 Recipient rejected: secret', 'Nachricht abgelehnt'],
    ['Unknown error: secret', 'local.php'],
] as [$message, $expected]) {
    $diagnostic = MailTestDiagnostics::message(new RuntimeException($message));
    if (strpos($diagnostic, $expected) === false || strpos($diagnostic, 'secret') !== false) {
        throw new RuntimeException('Unexpected or unsafe diagnostic');
    }
}
echo "Mail test diagnostics passed\n";
