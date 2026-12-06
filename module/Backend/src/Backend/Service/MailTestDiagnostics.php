<?php

namespace Backend\Service;

final class MailTestDiagnostics
{
    public static function message(\Throwable $error): string
    {
        // Classify errors without displaying potentially sensitive transport responses.
        for ($e = $error; $e; $e = $e->getPrevious()) {
            $message = strtolower($e->getMessage());
            if (preg_match('/\b(535|534|530)\b|authenticat|credentials/', $message)) {
                return 'E-Mail-Versand fehlgeschlagen: SMTP-Anmeldung abgelehnt. Benutzername, Passwort und Authentifizierung prüfen.';
            }
            if (preg_match('/tls|ssl|certificate|crypto/', $message)) {
                return 'E-Mail-Versand fehlgeschlagen: Verschlüsselung oder TLS-Verbindung prüfen (SMTP-Typ, Port, Zertifikat).';
            }
            if (preg_match('/connect|timeout|timed out|network|socket|host/', $message)) {
                return 'E-Mail-Versand fehlgeschlagen: Mailserver nicht erreichbar. Serveradresse, Port und Netzwerkverbindung prüfen.';
            }
            if (preg_match('/\b(550|551|552|553|554)\b|rejected/', $message)) {
                return 'E-Mail-Versand fehlgeschlagen: Mailserver hat die Nachricht abgelehnt. Absender, Empfänger und Serverrichtlinien prüfen.';
            }
        }
        return 'E-Mail-Versand fehlgeschlagen. Bitte die Mail-Einstellungen in local.php und das Serverprotokoll prüfen.';
    }
}
