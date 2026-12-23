# CMS-18: Geschützter Kontakt-Eingang

Das optionale Kontaktformular ist standardmäßig **deaktiviert**. Es ist ausschließlich für einfache redaktionelle Anfragen vorgesehen, nicht für Kundenakten, Rechnungen, Patienten, Spiele oder sonstige Unternehmensprozesse. Keine Anhänge, kein E-Mail-Versand und keine externe Schnittstelle.

## Redaktion

1. Im Haupt-Admin-Konto anmelden und in der linken Gruppe **Redaktion** den **Kontakt-Eingang** (`admin-contact.php`) öffnen.
2. Vor dem Einschalten die Rechtstexte, den Datenschutz-Hinweis und Löschabläufe der jeweiligen Website prüfen und ergänzen. Das CMS stellt keine Rechtskonformität der konkreten Website fest.
3. Formular aktivieren und speichern. Die neutrale öffentliche Navigation und der Footer zeigen den Kontakt-Link; individuelle Site-Adapter verwalten ihre eigenen Links.
4. Eine fiktive Nachricht über `contact.php` absenden und privat im Eingang prüfen.
5. Nachricht nach Erledigung nach dem selbst festgelegten Verfahren löschen. Deaktivieren schließt lediglich das Formular; vorhandene Nachrichten bleiben erhalten.

Die Redaktionsseite verlangt eine gültige Sitzung des Haupt-Admin-Kontos. Einstellung und bestätigte Löschung erfordern POST und CSRF. Alle Nachrichten werden als Text, nicht als HTML dargestellt. Abmelden erfolgt über die zentrale Redaktion. Redaktionsseiten sind nicht indexierbar und nicht cachebar. Das öffentliche Formular benötigt eine eigene technische Sitzung; andere öffentliche Seiten erzeugen dadurch kein Session-Cookie.

## Speicher- und Datengrenze

Unabhängig von JSON-, SQLite- oder MariaDB-Inhaltsspeicher liegen Einstellungen, Eingang, Ratenbudget und Sperrdatei privat unter dem jeweiligen Instanzordner `var/`:
- `contact-settings.json`: Aktivierungsstatus.
- `contact-inbox.json`: Name, E-Mail, Nachricht, Empfangszeit und zufällige Kennung.
- `contact-rate.json`: Zeitpunkte erfolgreicher bzw. reservierter Einreichungen für die siteweite Begrenzung.
- `contact-inbox.lock`: gemeinsame Schreibsperre.

Es werden keine IP-Adressen oder Browsermerkmale in Kontaktdateien gespeichert. Serverzugriffsprotokolle sind separat zu konfigurieren. Der Webserver muss ausschließlich `public/` ausliefern; `var/` ist außerhalb des Document Roots. Dateien werden mit atomarem Ersatz und restriktiver Dateierstellung geschrieben. Der Kontaktbestand ist ausdrücklich **nicht** Teil von Inhalts-API, Suche, Schema.org, CMS-06-Inhaltsbackup, Website-Export oder Git-Synchronisation. Betreiber müssen separate, zugriffsgeschützte Sicherungen und Löschfristen für diesen Bestand festlegen; niemals Kontaktdateien in Git, öffentliche ZIP-Pakete oder Content-Updates aufnehmen. Kein automatischer Löschzyklus oder verschlüsselter Nachrichten-Transport außer HTTPS im CMS.

Grenzen: 80 Zeichen Name, 254 Byte E-Mail, 3000 Zeichen und höchstens 10.000 Byte Nachricht. Maximal 500 Nachrichten, 5 Einreichungen pro Sitzung und 60 standortweite Einreichungen je gleitender Stunde. Keine neuen personenbezogenen Daten zur Begrenzung. Ein Bot-Feld wird ignoriert, Rückmeldungen offenbaren keine privaten Datensätze. Das Ratenbudget ist eine grundlegende Missbrauchsbarriere, kein vollständiger Spam-Schutz; bei starkem Missbrauch muss der Betreiber zusätzliche Serverlimits einsetzen.

## Verträglichkeit mit bestehenden Site-Adaptern

Ein vertrauenswürdiger, serverseitig installierter Adapter `app/site-theme.php` darf die Funktion `hybridCmsSiteContactFileNames(): array` mit den Schlüsseln `settings`, `inbox`, `lock` bereitstellen. Beispiel mit neutralen Testnamen: `legacy-contact-settings.json`, `legacy-contact-inbox.json`, `legacy-contact.lock`. Nur Namen für Kontaktdateien im privaten Ordner sind erlaubt, keine Pfade, URLs oder Anfragewerte. Historische deutschsprachige Dateinamensmuster sind ebenfalls zugelassen. Bestehende Datensätze des Schemas 1 bleiben kompatibel; ein im alten Inbox-Dokument gespeicherter Aktivierungsstatus gilt, bis eine getrennte Einstellung gespeichert wird. Der neue Rate-Dateipfad ist separat, sodass die Nachrichtendatei selbst nicht durch neue Felder inkompatibel wird. Vor einem Site-Update die vorhandenen Namen und Daten separat sichern und einlesen; niemals eine leere Standarddatei über eine vorhandene Inbox kopieren.

## Abnahme

`python3 tests/cms-18-contact-inbox.py --backend json` (alternativ `sqlite` oder `mariadb` mit explizit isolierter Testdatenbank) prüft den realen HTTP-Ablauf in einer frischen synthetischen Testinstallation: deaktivierter Zustand, anonyme Sperre, gültige und ungültige CSRF, Validierung, Honeypot, Speicherung und Rate-Limit, XSS-Ausgabe, öffentliche Suche/API/Backup ohne Nachrichtendaten, bestätigte Löschung, Deaktivierung und Kompatibilität zum bestehenden privaten Dateinamen.

Kundenportale, Spiel- und Geschäftslogik bleiben separate Module und gehören nicht in diesen Eingang.
