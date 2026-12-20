# Fehlerdiagnose und Support

Diese Anleitung hilft bei einer eingegrenzten Fehlersuche. Dabei zunächst nur lokal ausführen und keine
Zugangsdaten oder Produktionsdaten anhängen.

![Fehlerdiagnose in vier Schritten](assets/fehlerdiagnose.svg)

## 1. Fehlertyp bestimmen

| Beobachtung | Wahrscheinlicher Bereich |
| --- | --- |
| Anmeldung schlägt fehl oder Sitzung läuft ab | Konfiguration, HTTPS, Passwort oder Sitzungs-Cookie |
| Speicher kann nicht geschrieben oder gelesen werden | PHP-Erweiterung, Dateirechte oder Datenbankverbindung |
| Speichern wird wegen einer Änderung abgelehnt | Konflikterkennung oder veraltete Browsersicht |
| Veröffentlichung wird blockiert | Freigabecheck oder gültiger Redirect-/Seitenstatus |
| Seite fehlt öffentlich | Status, Seitenadresse, Cache oder veröffentlichtes Deployment |
| Vorschau liefert 404 | Sitzung abgelaufen, Entwurf geändert oder Vorschaufassung nicht mehr gültig |
| Website prüfen meldet Abweichung | Konfiguration, HTTPS-Host, erwarteter Inhalt oder externes Deployment |

## 2. Anmeldung und Sitzung

Die Redaktion verlangt für die Anmeldung HTTPS. Für lokale Entwicklung ist HTTP nur am Loopback-Server erlaubt.
Unter einem öffentlichen Reverse Proxy muss der Server PHP `HTTPS=on` bzw. `1` vermitteln.

Bei einer abgelaufenen Sitzung:

1. Die Anmeldung über einen privaten Browser öffnen.
2. Keine Weiterleitungsseite oder Mehrfachanmeldung als Ersatz für eine fehlende Konfiguration nutzen.
3. Bei wiederholtem Scheitern PHP-Konfiguration, Zeit auf Server und Client sowie Session-Speicher prüfen.

Zugangsrechte und Dateiberechtigungen nicht lockern, um den Fehler zu umgehen. Ein neues Passwort kann über
`php bin/set-password.php` gesetzt werden.

## 3. Speicherproblem eingrenzen

Konfiguration und Daten getrennt prüfen:

```sh
php --version
php -m
git status --short
```

- Bei **JSON** braucht `var/` lokale Schreibrechte und eine gültige `var/storage.json`.
- Bei **SQLite** müssen der PDO-Treiber und die Dateirechte auf Datenbank und Verzeichnis passen.
- Bei **MySQL/MariaDB** müssen Host, Datenbank, Benutzer und TLS-Konfiguration aus der PHP-Umgebung verfügbar sein.

Nicht `var/storage.json` per Hand auf einen neuen Treiber ändern. Einen Speicherwechsel nur über den dokumentierten
Export-/Import- und Wiederherstellungsweg durchführen.

## 4. Konflikt beim Speichern

Wird „Die Seite wurde seit dem Öffnen verändert“ oder eine ähnliche Meldung angezeigt:

1. Eingaben zunächst außerhalb des Formulars sichern.
2. Die Seite neu laden.
3. Die gewünschte Fassung bewusst zusammenführen.
4. Erst danach erneut speichern.

Nicht versuchen, den Konflikt durch einen manuellen Versionswechsel oder das Neustarten des Servers zu beheben.

## 5. Fehler bei der Freigabe

Der Freigabecheck prüft das tatsächliche HTML der aktuellen Eingaben. Bei Sperrfehlern:

- Überschriftenhierarchie und fehlende H1 prüfen.
- Linktexte durch Ziel oder Aktion ersetzen.
- Informative Bilder mit nicht leeren Alt-Text versehen.
- Dekorative Bilder ausdrücklich markieren.

Eine Warnung kann redaktionell eingeordnet werden; ein Fehler verhindert die Veröffentlichung. Der automatische
Check ersetzt keine manuelle Tastatur-, Fokus- und Mobilprüfung.

## 6. Öffentliche Seite fehlt

Prüfe getrennt:

1. Ist der Datensatz gespeichert und auf **Veröffentlicht** gesetzt?
2. Wurde die öffentliche Seite unter der neuen Adresse in einem privaten Fenster geöffnet?
3. Ist ein Redirect auf ein anderes Ziel aktiv?
4. Wurde die PHP-Installation oder nur die GitHub-Pages-Demo aktualisiert?
5. Liefert der Hostingserver die erwarteten Inhalte aus `public/`?

Die GitHub-Pages-Demo enthält keine Datenbank oder Redaktion. Eine erfolgreiche Demo- oder HTTP-200-Prüfung beweist
nicht, dass eine eigene PHP-Installation aktualisiert wurde.

## 7. Suche, Karten und Rechner prüfen

| Beobachtung | Nächster Schritt |
| --- | --- |
| Suche findet einen Inhalt nicht | Ohne Themenfilter mit mindestens zwei Zeichen suchen; veröffentlichte Fassung und Link prüfen. Themenbeziehungen gibt es nur bei strukturierten Inhalten. Kein manueller Indexlauf nötig. |
| Karte fehlt oder Bild lädt nicht | Typ- und Themenfilter zurücksetzen; veröffentlichte Fassung, lokalen Bildpfad und öffentliche Datei kontrollieren. |
| Rechner fehlt oder zeigt 404 | PHP-Instanz, `CMS_CALCULATOR_ENABLED`, CMS-17-Migration und Veröffentlichungsstatus prüfen. Keine Migration in GitHub Pages ausführen. |
| Rechner lehnt eine Eingabe ab | Feldgrenzen, Auswahlwerte und Dezimalpunkt prüfen. Bei Formel- oder Einheitenfragen zuerst die gespeicherte Definition und ein bekanntes Beispiel vergleichen. |

## 8. Reproduzierbaren Supportfall melden

Eine hilfreiche Meldung enthält:

- Datum und Uhrzeit des Fehlers
- Betroffene Installation oder Ziel
- PHP-Version und gewählten Speicher
- Exakte Fehlermeldung oder Screenshot
- Erwartetes und tatsächliches Verhalten
- Schritte zum reproduzierbaren Auftreten
- Commit oder freigegebenen Stand
- Ergebnis eines zuvor ausgeführten Tests

Nie melden:

- Datenbankpasswörter
- PHP-Session-Cookies
- Passwort-Hashes
- Private API-Schlüssel
- Produktionsdatenbankdumps
- Persönliche oder nicht für die Öffentlichkeit bestimmte Inhalte

Bei Sicherheitsproblemen nicht öffentlich in Issue oder Pull Request posten. Einen privaten Kanal für Repository-
Administratoren oder eine verantwortliche Fachperson verwenden.
