# Zentraler CMS-E-Mail-Versand und Rechteanfragen

Es gibt bewusst keinen offenen Mailrelay und keinen automatischen Hintergrundversand. Der Admin-Eingang `admin-mail.php` ermöglicht einzelne E-Mail-Vorschauen. Unter Rechteanfragen kann eine ausstehende Anfrage oder bei **bestätigtem** Nutzungsrecht mit Nachweis/Datum/Umfang eine standardisierte Dankesmail gewählt werden. Empfänger ist ausschließlich die gespeicherte einzelne E-Mail-Adresse des Rechteinhabers. Gespeicherte Anfrage- und Dankesmail-Entwürfe mit optionalem Betreff werden unverändert verwendet. Für eine Dankesmail muss der zugeordnete Beitrag veröffentlicht sein; der gespeicherte Entwurf muss dessen aktuelle kanonische öffentliche URL enthalten. Ohne eigenen Dankesentwurf wird eine standardisierte Redaktionserklärung mit Beitragslink erzeugt. Die konkrete Vorschau ist verbindlich vor dem Klick zu prüfen. Nach Änderungen muss erneut geprüft werden. Keine automatische Medienfreigabe.

## Einrichtung durch den Hosting-Betreiber

Der Provider muss PHP `mail()` bzw. den lokalen MTA unterstützen und den festen Absender autorisiert haben. Konfiguration ausschließlich in der **privaten**, nicht über HTTP erreichbaren Datei `private/state/mail-config.json` (Dateirechte nur für Betreiber/PHP, kein Git, keine Geheimnisse):

```json
{
  "schema": 1,
  "transport": "php_mail",
  "enabled": true,
  "verified_delivery": false,
  "from": "redaktion@example.test",
  "test_recipient": "privates-testpostfach@example.test"
}
```

Die Absenderdomain muss der festgelegten öffentlichen HTTPS-Website entsprechen (www-Präfix ausgenommen). `test_recipient` ist ein persönlich kontrolliertes, ausdrücklich festgelegtes Testpostfach. Zunächst ausschließlich `admin-mail.php?kind=test` öffnen, Vorschau/Empfänger bestätigen und tatsächlich senden. Danach den Eingang im Zielpostfach, Spamordner und die Header (SPF/DKIM/DMARC, soweit verfügbar) prüfen. Erst nach bestätigter Zustellung und korrekter Authentifizierung die private Konfiguration auf `verified_delivery: true` ändern. Kein beliebiger Empfänger und keine SMTP-Zugangsdaten aus dem Browser. Der lokale MTA erhält den selben streng validierten Absender als From und Envelope-Sender. Falls der MTA dies nicht zuverlässig unterstützt, bleibt der Versand gesperrt.

## Versandprotokoll und Datenschutz

Vor dem Transport wird ein privater, eindeutiger Versandversuch reserviert. Pro Rechteanfrage gibt es höchstens einen Anfrageversand und einen Dankesversand, selbst bei späteren Änderungen. Pro Testkonfiguration ein Testversuch. `accepted` bedeutet ausschließlich: lokaler Maildienst hat angenommen, keine garantierte Zustellung. `rejected` bedeutet Ablehnung; `indeterminate` bedeutet unklarer Zustand. In allen Fällen kein automatisches Wiederholen. Abweichungen manuell prüfen. Die Versandregistrierung bleibt auch nach Neustart bestehen; verlorener protokollierter Bestand führt zur Sperrung statt stillschweigend neuem Versand. E-Mail-Adressen und Nachrichtentexte werden nicht ins Auditprotokoll geschrieben. Die private `mail-outbox.sqlite` und die private Konfiguration gehören in eine geschützte lokale Sicherung, niemals in Git oder öffentliche Inhaltspakete.

Test: `php tests/split-mail.php` verwendet ausschließlich künstliche Rechteanfragen und einen Fake-Transport; es versendet keine Nachrichten. Für echte Zustellung ist der oben beschriebene kontrollierte Betreiber-Test erforderlich.