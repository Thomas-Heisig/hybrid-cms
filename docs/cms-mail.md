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
## Ausgang und Gesprächsverlauf

Der Ausgang bleibt auch nach einer Statusänderung eines Rechtevorgangs lesbar.
Ein bereits protokollierter Versuch ist kein neuer Entwurf; der Admin sieht den
tatsächlichen Annahme-/Ablehnungs-/Unklarstatus, UTC-Zeit und den bei Versand
geprüften Empfänger, Absender, Betreff und Text. Eine Mailannahme ist keine
Zustell- oder Rechtebestätigung. Kein erneuter Versand. Neue Rechte- und allgemeine
Mails speichern einen privaten Snapshot vor Transport sowie die versendete
Message-ID und eine vorhandene In-Reply-To-Referenz. Der Ausgang zeigt alle
Versandversuche seitenweise, 25 pro Seite. Gespräche zeigen bereits lokal
importierte Eingänge nur über eindeutige Nachrichtenreferenzen oder ausdrücklich
zugewiesene Rechtevorgänge; aus gleichlautenden Betreffzeilen, Namen oder
Adressen wird keine Verknüpfung geraten. Keine zusätzlichen IMAP-Abfragen.

Ältere Rechteversuche enthalten möglicherweise keinen Nachrichtensnapshot. Der
Ausgang kennzeichnet dies und zeigt die aktuell hinterlegte Kontaktadresse nur
als solche, nicht als historischen Empfänger. Eine befugte Administration darf
einen Altversand ausschließlich mit dem vollständigen originalen geprüften
Entwurf rekonstruieren: `splitMailBackfillReviewedSnapshot($id,$kind,$reviewedDraft,$actorId)`
prüft die exakte ursprüngliche JSON-Serialisierung gegen den im akzeptierten
Versandversuch gespeicherten Freigabehash und protokolliert die einmalige
Ergänzung. Die Funktion versendet nichts. Historische Message-IDs werden niemals
erfunden. Der private Ausgang ist zu sichern, nicht zu veröffentlichen.

## Mehrere E-Mail-Konten (optional)

In **E-Mail → Einstellungen → Weiteres Postfach hinzufügen** ein leeres Konto
mit eindeutiger Bezeichnung anlegen. Es übernimmt keine Zugänge oder Daten
des Hauptkontos. IMAP, SMTP, Absender, Testempfänger, Signatur und
Zustellbestätigung anschließend für dieses Konto getrennt konfigurieren.
Ab dem zweiten Konto erscheint der Konto-Umschalter in Eingang, Schreiben,
Ausgang und Einstellungen. Der Absender bleibt in der Vorschau sichtbar.
Der Wechsel öffnet eine neue Kontoansicht, nicht einen gemischten Posteingang.

* Das Hauptkonto behält alle bisherigen Dateien, Datenbank-Schemata,
  Passwörter, UID-Stände, Signatur und Versandfreigaben unverändert.
* Zusätzliche Konten liegen unter `private/state/mail-accounts/<ID>/`;
  ihre Kennung ist zufällig und an die Website gebunden. Separate
  verschlüsselte Zugangsdaten liegen im bestehenden externen geschützten
  Geheimnisspeicher, niemals im Git- oder Website-Inhalt.
* Kontowahl ist in Links und Formularen explizit gebunden, nicht als
  gemeinsam veränderlicher Session-Schalter gespeichert. Ein alter Tab
  kann nicht versehentlich das neu ausgewählte Konto verändern. Entwürfe,
  automatische Signatur, lokale Ordner, IMAP-UIDs und Versandnachweise
  werden je Konto unabhängig behandelt.
* Jede externe Mail benötigt weiterhin den bestätigten Zustelltest des
  jeweiligen Kontos und eine explizite Versandvorschau. Rechteanfragen
  verbleiben im Hauptkonto, damit vorhandene einmalige Versandnachweise
  und Dublettensperren erhalten bleiben. Die vorhandene additive
  Mail-Wiederherstellung gilt ebenfalls ausschließlich dem Hauptkonto.
* Es gibt absichtlich keinen kombinierten Posteingang und keine automatische
  Übernahme von Zugangsdaten. Die vollständige private Instanzsicherung
  enthält die getrennten Kontodaten; externe Geheimnisse bleiben separat.
  Bei einer Prüfung der wiederhergestellten Instanz werden auch die
  zusätzlichen Maildatenbanken auf Integrität und Website-Zuordnung geprüft.
* Vor Core-Update oder Rollback eine verifizierte private Instanzsicherung
  erstellen; den externen Geheimnisspeicher nicht verschieben. Ein
  Rollback auf eine ältere Core-Version lässt die zusätzlichen Verzeichnisse
  unangetastet, zeigt jedoch nur das ursprüngliche Hauptkonto. Zusätzliche
  Konten werden auf diesem Core nicht automatisch zusammengeführt oder
  gelöscht; nach erneuter Aktualisierung sind sie wieder zugänglich.
