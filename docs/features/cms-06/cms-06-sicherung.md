# CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel

## Zweck

CMS-06 trennt Sicherung, Wiederherstellung und Speicherwechsel:

- **Export:** erstellt einen eigenständigen, versionierten JSON-Snapshot aus der aktiven Storage-Abstraktion.
- **Import:** prüft den Snapshot und stellt ihn ausschließlich in eine neue oder bestätigte leere Instanz wieder her.
- **Speicherwechsel:** exportiert das Quellsystem, prüft den Snapshot und legt danach erst das bestätigte Zielsystem an.

## Sicherungsumfang

Ein Backup kann Inhalte, Entwürfe, CMS-04-Fassungen, CMS-03-Beziehungen, CMS-05-Redirects und den Seitennamen enthalten. Nicht enthalten sind Administrator-Passwörter, Passwort-Hashes, Datenbankzugänge und Serverumgebungswerte.

Das Format besitzt `schema_version`, `exported_at`, Quellspeicher, Umfang, konfigurationfreie Einstellungen, Daten und Zähler.

## Prüfung

Vor einer Wiederherstellung oder Umschaltung prüft `validateBackup()`:

- Schema-Version und Exportdatum
- erforderliche Datenbereiche
- Pflichtfelder und Statuswerte
- referenzielle Integrität strukturierter Beziehungen
- eindeutige Redirect-Pfade
- verbotene Zugangsdaten oder Passwort-Hashes

Probleme werden als `severity`, `message` und `fixHint` gemeldet. Eine Fehlerliste bricht den Vorgang ab; automatische stille Korrektur gibt es nicht.

## Wiederherstellung

Die CLI prüft die Backup-Datei und verlangt `--confirm-empty-target`. Der Zielspeicher muss leer sein. Das Original wird nicht verändert.

Die Redaktion kann denselben Ablauf über den Editor starten: Datei hochladen, Prüfung lesen und erst nach ausdrücklicher Bestätigung wiederherstellen.

## Speicherwechsel

Der CLI-Wechsel exportiert und prüft die Quelle, erstellt danach das bestätigte leere Ziel und stellt den Snapshot wieder her. Bei Fehlern bleibt die Quellkonfiguration erhalten. Es gibt kein stilles Zurückfallen auf den alten Speicher.

## Abnahme

- [x] JSON, SQLite und MySQL/MariaDB verwenden dieselbe Storage-Abstraktion.
- [x] Export und Wiederherstellung erhalten Datensatzanzahl, Beziehungen und Status.
- [x] Lücken werden vor der Wiederherstellung gemeldet.
- [x] Das Quellsystem wird nicht verändert.
- [x] Importfehler und unbekannte Schema-Versionen brechen ab.

Der Speicherwechsel ist eine **Offline-Wartung**: Vorher Webzugriffe und Hintergrundprozesse dieser Installation stoppen; erst nach Erfolg wieder starten. Die Bestätigung ersetzt keine Wartungssperre. Der CLI-Wechsel prüft die vollständigen Nutzdaten im Ziel und liest die Quelle vor der Aktivierung erneut ein. Die bestehende Redaktionsanmeldung wird bei einem Wechsel derselben Installation direkt übertragen; sie steht nie im Export. Ein eigenständiger Import übernimmt keine Anmeldung und lässt die Anmeldung der Zielinstallation unverändert. Im Fehlerfall bleibt die Quelle aktiv; ein bereits angelegtes Prüfziel wird aus Sicherheitsgründen nicht automatisch gelöscht.

Ein Export ohne private Inhalte enthält nur aktuell öffentliche Texte, strukturierte Inhalte und deren Beziehungen sowie passende Redirects. Für die Funktionsfähigkeit nötige öffentliche Fassungen bleiben enthalten. Bei vollständigen Exporten ohne Fassungsverlauf bleiben zusätzlich die Bezugsfassungen vorhandener Arbeitsentwürfe erhalten.
