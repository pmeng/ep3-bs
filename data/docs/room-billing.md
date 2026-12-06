# Raumabrechnung

## Einrichtung

1. Bestehende Installation vor Änderungen sichern. Die fünf SQL-Migrationen
   in UPDATE.md einmalig in der ep3-Datenbank ausführen. Neuinstallationen
   enthalten die Tabellen und Spalten bereits.
2. Unter **Administration → Konfiguration → Räume/Plätze** je Raum
   den Wechselpuffer (z. B. 30 Minuten) setzen.
3. Stornofristen (z. B. 48 und 24 Stunden) und Prozentsätze
   (z. B. 50 und 100) hinterlegen. Bei vorhandenen Räumen sind Gebühren und
   Wechselpuffer zunächst deaktiviert (0), um keine bestehenden Verträge zu ändern.
   Die Einstellung für Online-Storno muss einen positiven Wert haben; bei
   aktivierten Gebühren ist Online-Storno bis zum Terminbeginn möglich.
4. Raumtarife unter Preise konfigurieren. Unter Produkte kann die
   Abrechnungseinheit „pro Stunde“ ausgewählt werden (Checkbox, gesamte
   gebuchte Dauer, inklusive MwSt. gemäß Produktkonfiguration). Bei festem
   Stückpreis mit Mengenoption 1 erscheint ebenfalls eine Checkbox.
5. In **Administration → Abrechnung** die Rechnungssteller-Adresse,
   UID/Steuerhinweis, Zahlungsinformationen, Rechnungslogo und Nummernkreis eintragen. Benutzer benötigen
   eine hinterlegte Rechnungsadresse. Steuerkonfiguration vor produktiver
   Rechnungsstellung fachlich prüfen.

## Zusatzausstattung und Benutzer-Vorgaben

Unter **Administration → Benutzer → Benutzer bearbeiten** kann zwischen
„Benutzer kann wählen“, „Feste Ausstattung“ und „Keine Ausstattung“ gewählt
werden. Feste Produkte werden bei neuen Buchungen automatisch berücksichtigt,
sofern sie für den jeweiligen Raum und das Datum angeboten werden. Bei „Keine
Ausstattung“ werden auch übermittelte Ausstattungsauswahlen nicht verrechnet.
Diese Vorgabe gilt auch bei administrativen Neubuchungen im Namen des Nutzers.

Im administrativen Buchungsformular erscheint der Abschnitt „Zusatzausstattung“.
Bei bestehenden Buchungen können dort zusätzliche Positionen ergänzt werden;
bereits vorhandene Positionen bleiben erhalten und werden nicht doppelt
angelegt. Zur Änderung oder Entfernung alter Positionen dient weiterhin
„Abrechnung bearbeiten“. Bereits fakturierte Monate dürfen nicht nachträglich
über die Ausstattung verändert werden.

### Zeitabhängige Preise der Zusatzausstattung

Im Bearbeitungsformular der Zusatzausstattung bleibt der bisherige Preis der
Grundpreis. Unter „Preisänderungen“ können mehrere Tarife mit einem
Gültigkeitsdatum eingegeben werden, je Zeile zum Beispiel:

```
01.01.2027; 10,50
01.01.2028; 11,00
```

Der neue Tarif gilt einschließlich des angegebenen Buchungsdatums bis zur
nächsten Änderung. Bei stundenweiser Buchung über mehrere Tage wird jeder
Tag mit dem jeweils gültigen Tarif berechnet. Abrechnungseinheit und
Umsatzsteuereinstellung gelten weiterhin für alle Tarife. Benutzer-Vorgaben
bleiben erhalten, da die Ausstattung ihre bisherige ID behält.
Bereits gespeicherte Buchungspreise und ausgestellte Rechnungen werden
durch eine Preisänderung nicht nachträglich verändert. Die Tarife werden
in der bestehenden Optionstabelle gespeichert; keine zusätzliche Migration nötig.

Die öffentliche Buchungsbestätigung enthält bei wählbarer Ausstattung einen
Link zur Auswahl bzw. Änderung. Die Stornobestätigung zeigt die eingestellten
Fristen, den zutreffenden Prozentsatz und den maximalen vorläufigen Betrag
vor Wiedervermietung an.

Unter **Administration → Abrechnung** steht je noch nicht fakturierter
Abrechnung eine PDF-Rechnungsvorschau bereit. Eine Vorschau vergibt keine
Rechnungsnummer, speichert keine Rechnung und verschickt keine E-Mail.

## Benutzerzugang

Unter **Administration → Konfiguration → Verhalten → Selbstregistrierung**
kann die öffentliche Kontoerstellung deaktiviert werden. Bestehende Benutzer
können sich weiterhin anmelden; neue Konten werden über die Verwaltung angelegt.

## Buchungs- und Stornoregeln

- Der Puffer gilt in beide Richtungen, nur im gleichen Raum und zwischen
  unterschiedlichen Benutzer-IDs. Administratoren können auch für andere
  Benutzer ohne Puffer buchen. Für normale Benutzer existiert keine Ausnahme.
  Die bestehende Kapazitätsprüfung gilt weiterhin.
- Ab exakt der kostenfreien Frist beträgt die Gebühr 0 %. Ab exakt der
  reduzierten Frist bis darunter beträgt sie den reduzierten Satz, bei
  kürzerer Frist den kurzfristigen Satz.
- Zum Stornozeitpunkt werden Betrag, Zeitraum und anwendbarer Prozentsatz
  gespeichert. Auch Teilstornos von Serien reservieren eine eigene
  Stornoposition. Bei Storno einer Serie bleiben bereits abgeschlossene
  Nutzungen abrechenbar.
- Nach Ende des ursprünglichen Termins werden tatsächlich neu gebuchte
  Zeitanteile anderer Benutzer desselben Raums berücksichtigt. Überschneidende
  Ersatzintervalle werden nur einmal gezählt. Die Gebühr gilt anteilig für die
  nicht wiedervermietete Zeit, inklusive ursprünglich gebuchter Ausstattung.
  Reparatur älterer Stornos ohne nachvollziehbaren Stornozeitpunkt erfolgt
  manuell; keine rückwirkende automatische Belastung.
- Die Umsatzsteuer der Stornoposition folgt der ursprünglichen Preisposition;
  die steuerliche Behandlung von Stornogebühren muss für den Betrieb geprüft werden.

## Monatsabschluss

- Monat auswählen, Positionen pro Nutzer prüfen und CSV exportieren. Nur
  Buchungen mit Abrechnungsstatus 'pending' werden neu aufgenommen. Bereits
  manuell bezahlte oder abgeschriebene Buchungen werden nicht doppelt verrechnet.
- Abgeschlossene Monate können je Nutzer einzeln oder gesammelt fakturiert
  werden. Rechnungsnummern sind eindeutig; Empfänger, Aussteller, Währung,
  Beträge, Positionen und Logo werden bei Ausstellung eingefroren.
- Der Nummernkreis besteht aus Präfix, zwei oder vier Jahresstellen und
  mindestens drei laufenden Nummernstellen. Beispiel: `TH-27001`, `TH-27002`.
  Gezählt wird pro Präfix und Ausstellungsjahr; im neuen Jahr beginnt die
  Nummerierung wieder bei 001. Übersteigt die Anzahl die konfigurierte Breite,
  wächst die laufende Nummer ohne Überschreibung. Bestehende Rechnungen
  behalten ihre bisherigen Nummern (auch nach einer Konfigurationsänderung).
- PNG- oder JPEG-Logo (max. 1 MB, 1600 Pixel je Seite und 1,5 Megapixel,
  nicht verschachteltes PNG mit bis zu 8 Bit je Kanal) hochladen. Das PDF
  bettet das bei Ausstellung gespeicherte Logo ein; spätere Änderungen
  betreffen ausschließlich neue Rechnungen.
- PDF herunterladen oder versenden. Bei aktiviertem automatischem Versand
  wird jede ausgestellte Rechnung direkt über die konfigurierte ep3-Mail-
  Zustellung als PDF versendet. Optional eine feste CC- oder BCC-Adresse
  hinterlegen (BCC ist die datenschutzfreundliche Einstellung). Ohne gültige
  Empfängeradresse bleibt die Rechnung ausgestellt, aber unversendet und kann
  erneut versendet werden. Bereits erfolgreich versendete Rechnungen werden
  bei Wiederholung des Monatslaufs nicht noch einmal versendet.
- Teilzahlungen erfassen; offener Betrag und Rechnungsarchiv werden auch im
  Benutzerkonto angezeigt.
- Altbuchungen mit gespeicherten Preispositionen verwenden die gespeicherten
  Beträge. Ungebundene Altpositionen werden nach Dauer verteilt; neue
  Raumpreispositionen speichern ihren Leistungszeitraum. Bei Altbuchungen
  ohne Positionen sind aktuelle Tarife ein Vorschlagswert; fehlende Preise
  werden gemeldet und blockieren die Ausstellung. Nach Änderungen alter
  Buchungen ggf. vorhandene Preispositionen prüfen und korrigieren.
- Abgeschlossene Rechnungen werden nicht automatisch umgeschrieben. Korrekturen
  nach Rechnungsstellung sind ein separater buchhalterischer Vorgang. Keine
  automatische Bank-/Online-Zahlungsintegration.

## Automatischer Monatslauf ohne Cronjob

Unter **Administration → Abrechnung → Rechnungssteller, Logo, Nummernkreis,
Rechnungslauf und Versand** kann ein Monatstag von 1 bis 31 eingestellt werden.
0 deaktiviert den automatischen Rechnungslauf (Standardeinstellung).

Beim ersten normalen Webseitenaufruf ab diesem Tag werden die Rechnungen
für den Vormonat verbindlich erstellt. In einem kürzeren Monat gilt der letzte
Monatstag. Die separate Einstellung für den automatischen E-Mail-Versand gilt
auch für diesen Lauf. Bei PHP-FPM kann die Rechnungserstellung nach Ausgabe
der Webseite erfolgen; auf anderen PHP-Umgebungen kann der erste Aufruf
etwas länger dauern.

Ein Datenbank-Lock verhindert parallele automatische Läufe. Nach einem
erfolgreichen Lauf wird der Monat nicht erneut bearbeitet. Bei einem Fehler
oder Abbruch wird frühestens nach einer Stunde beim nächsten Webseitenaufruf
erneut versucht; bereits ausgestellte Rechnungen werden nicht doppelt erstellt.
Der Webseiten-Auslöser verarbeitet ausschließlich den unmittelbaren Vormonat.
Ein erfolgreich manuell abgeschlossener Monatslauf wird vollständig übersprungen;
einzeln manuell ausgestellte Rechnungen werden ebenfalls nicht automatisch
versendet. Nur noch offene Rechnungen werden erstellt, und fehlgeschlagene
Versandversuche automatisch erstellter Rechnungen können erneut versucht werden.
Der letzte Lauf und Fehler sind in den Abrechnungseinstellungen sichtbar.
Ohne Webseitenaufruf findet kein Lauf statt. Wenn ein ganzer Monat verpasst
wird, kann der betreffende Abrechnungsmonat weiterhin manuell erstellt werden.
Keine zusätzliche Datenbankmigration erforderlich.

### Optionaler CLI-Job

Der CLI-Job verwendet den letzten abgeschlossenen Monat, sofern kein Monat
angegeben wird. Ohne `--issue` erstellt er nur eine Vorschau. Mit `--issue`
erstellt er offene Rechnungen und versendet sie bei eingeschaltetem
automatischem Versand einschließlich der konfigurierten CC/BCC-Kopie.
Bestehende Rechnungen werden nicht doppelt erstellt, unversendete Rechnungen
werden beim nächsten Lauf erneut versucht. Fehler werden gemeldet und führen
zu einem Exit-Code 1.

```sh
php bin/billing-monthly.php --month=2026-11
php bin/billing-monthly.php --month=2026-11 --issue
```

Alternativ zum Webseiten-Auslöser kann für einen automatischen Monatsabschluss auf dem Server der Job beispielsweise
jeden Morgen ausführen; durch die Wiederholung werden fehlgeschlagene Läufe
erneut versucht, ohne Rechnungen zu duplizieren. Die Cron-Zeitzone muss zur
Anwendungszeitzone passen. Pfade an die Installation anpassen:

```cron
0 6 * * * cd /pfad/zu/ep3-bs && /usr/bin/php bin/billing-monthly.php --issue >> data/log/billing-monthly.log 2>&1
```

Vor Aktivierung der produktiven Mail-Zustellung Empfänger, Buchhaltungskopie,
Rechnungssteller, Nummernkreis und Steuereinstellungen prüfen. Bei einem
Abbruch während der Übergabe an den Mailserver kann dessen tatsächlicher
Versandstatus unbekannt sein; in diesem Sonderfall den Mailserver prüfen.

## Tests

```sh
php module/Booking/test/BillingRulesTest.php
php module/Booking/test/MonthlyBillingRunnerTest.php
php module/Square/test/HourlyEquipmentTest.php
php module/Square/test/EquipmentPolicyTest.php
```

Die Integration ist auf PHP 8.4 / MariaDB 11.8 mit HTTP-Anfragen,
temporären Buchungen und lokaler Mail-Dateizustellung geprüft.

## Testinstallation als Kopie einer Produktivinstallation

Eine Testinstallation benötigt eine eigene Datenbank, eigene Konfiguration
und eigene Dateiverzeichnisse. Die fünf Erweiterungsmigrationen ausschließlich
auf der Datenbankkopie ausführen; bereits angewendete Migrationen überspringen.

In der **Datenbankkopie** die Basis-URL des Buchungssystems prüfen und anpassen:

```sql
SELECT `key`, value, locale FROM bs_options
WHERE `key` IN ('service.website', 'client.website', 'client.website.contact',
                'client.website.imprint', 'client.website.privacy');

UPDATE bs_options
SET value = 'https://test.example.com/'
WHERE `key` = 'service.website';
```

`service.website` wird unter anderem in E-Mails verwendet. Die
`client.website*`-Links nur ändern, soweit sie tatsächlich auf die
Testinstallation statt auf die öffentlichen Betreiberseiten zeigen sollen.
Keine globale Ersetzung aller URLs in der Datenbank durchführen.

In der kopierten `config/autoload/local.php` die Zugangsdaten ausschließlich
für die Testdatenbank hinterlegen. Den Mailtransport auf `'type' => 'file'`
stellen (Standardverzeichnis `data/mails/`), damit insbesondere keine echten
Rechnungen, Buchungsbestätigungen oder Passwort-E-Mails an produktive
Empfänger gesendet werden. In der Testinstallation keinen produktiven
Rechnungs-Cronjob übernehmen, automatischen Versand deaktivieren und einen
eigenen Rechnungskreis, z. B. `TEST-`, verwenden. Cache und Sessions der
Kopie nicht übernehmen; für Test und Produktion getrennte Cookie-/Sessionnamen
und Dateiverzeichnisse verwenden. Der DocumentRoot muss jeweils auf
`public/` zeigen.

Eine Kopie mit personenbezogenen Produktivdaten ist vor öffentlichem Zugriff
zu schützen, etwa durch einen zusätzlichen vorgeschalteten Passwortschutz;
das gilt auch für den öffentlichen iCalendar-Endpunkt. Nach Möglichkeit
anonymisierte Testdaten verwenden.


## E-Mail-Versand testen

Unter **Administration → Konfiguration → E-Mail-Test** die gewünschte
Empfängeradresse eingeben und „Test-E-Mail senden“ anklicken. Die Anwendung
verwendet den konfigurierten Absender und denselben Mail-Transport wie beim
Rechnungsversand (Einstellungen in `config/autoload/local.php`).
Ein erfolgreicher Versand bedeutet, dass der Versanddienst die Nachricht
angenommen hat; anschließend den Posteingang bzw. Spam-Ordner prüfen.
Im Datei-Testmodus (`mail.type = file`) wird die Nachricht nur lokal
gespeichert. Der Test erstellt keine Rechnung, vergibt keine Rechnungsnummer
und verschickt keine CC-/BCC-Kopie. Die Zugangsdaten werden nicht angezeigt.
Eine zusätzliche Datenbankmigration ist nicht erforderlich.
