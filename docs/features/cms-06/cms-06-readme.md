# CMS-06 · Sicherung verwenden

## Backup erstellen

In der Redaktion unter **CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel** den gewünschten Umfang auswählen und **Backup-Datei herunterladen** verwenden. CLI:

```sh
php bin/export-backup.php sicherung.json
```

Exportiert werden Inhalte, Entwürfe, Fassungen, Beziehungen und Redirects entsprechend den gewählten Optionen. Vollständige Backups enthalten außerdem [Erweiterungszustand](../extensions/erweiterungen.md), [CMS-17-Definitionen](../cms-17/cms-17-readme.md) und bei CMS-09 alle nicht gelöschten Medien einschließlich Originalen und Varianten. Entwurfsmedien bleiben in vollständigen Backups enthalten, werden aber bei Exporten ohne Entwürfe ausgeschlossen. Anmeldung, Passwort-Hash, Datenbankzugang, Erweiterungskatalog und Serverumgebungswerte werden nicht exportiert und müssen separat gesichert werden. Die Wiederherstellung vorher mit einem getrennten Ziel prüfen.

## Backup wiederherstellen

Ein JSON-Import erfolgt nur in eine neue oder ausdrücklich leere Installation:

```sh
php bin/import-backup.php sicherung.json --confirm-empty-target
```

Die Prüfung läuft vor dem Schreiben. Ungültige Status, fehlende Beziehungen, unbekannte Schema-Versionen oder Zugangsdaten im Backup führen zum Abbruch.

### Vollbackup als ZIP (mit Medien)

Unter **Sicherung** ein **Vollbackup als ZIP herunterladen**. Die ZIP-Erweiterung von PHP muss aktiviert sein. Das Archiv enthält den vollständigen CMS-Datenstand samt Originalmedien und Varianten, aber keine Programmdateien, Redaktionsanmeldungen oder Datenbankzugänge. Vollbackups enthalten auch private Entwürfe. Archive deshalb nur geschützt speichern und übertragen.

Unter **Vollbackup aus ZIP wiederherstellen** zunächst das ZIP hochladen und prüfen. Das CMS prüft den vollständigen Umfang, die Datenstruktur, die Medienpfade und die Dateiprüfsummen vor dem Schreiben. Die PHP-Upload- und POST-Grenzen können kleiner sein als das CMS-Archivlimit von 256 MiB.

- **Im leeren Speicher wiederherstellen:** Für Migration und Test bevorzugen. Der Import verweigert bereits befüllte Ziele.
- **Vorhandene Daten ersetzen:** Nur nach Sicherung des bisherigen Ziels und bei unterbrochenen sonstigen Schreibzugriffen. Die Bestätigung `ERSETZEN` überschreibt die vorhandenen CMS-Inhalte, Medien, Rechner- und Erweiterungsdaten dauerhaft. Konto und Passwort des Ziels bleiben unverändert.

## Speicher wechseln

Unter **Sicherung → Speicherwechsel vorbereiten** einen anderen Zielspeicher auswählen, Sicherung, leeres Ziel und geplanten Offline-Betrieb bestätigen und **Offline-Befehl anzeigen** wählen. Das Formular zeigt nur den Befehl an; es ändert weder Daten noch Konfiguration.

Der CLI-Wechsel exportiert und prüft zunächst den aktiven Inhaltsbestand einschließlich eingerichteter Erweiterungs- und Rechnerdaten. Der Wechsel verlangt drei ausdrückliche Bestätigungen:

```sh
php bin/switch-storage.php sqlite --confirm-switch --confirm-empty-target --confirm-quiescent-source
php bin/switch-storage.php json --confirm-switch --confirm-empty-target --confirm-quiescent-source
php bin/switch-storage.php mysql --confirm-switch --confirm-empty-target --confirm-quiescent-source
```

Das Ziel muss leer sein. Bei einem Fehler bleibt die Quelle unangetastet und die aktive Konfiguration wird nicht still auf die Quelle zurückgesetzt.

Bei älteren Installationen vor dem Wechsel den Erweiterungszustand mit `php bin/migrate-plugins.php` übernehmen. Der bisherige Zustand bleibt dabei als Datei erhalten. Die Redaktion bietet unter Sicherung eine Führung zur Zielwahl und zeigt nach Bestätigung den Offline-Befehl; sie führt den Wechsel nicht selbst aus.

Der Speicherwechsel ist eine **Offline-Wartung**: Vorher Webzugriffe und Hintergrundprozesse dieser Installation stoppen; erst nach Erfolg wieder starten. Die Bestätigung ersetzt keine Wartungssperre. Der CLI-Wechsel prüft die vollständigen Nutzdaten im Ziel und liest die Quelle vor der Aktivierung erneut ein. Die bestehende Redaktionsanmeldung wird bei einem Wechsel derselben Installation direkt übertragen; sie steht nie im Export. Ein eigenständiger Import übernimmt keine Anmeldung und lässt die Anmeldung der Zielinstallation unverändert. Im Fehlerfall bleibt die Quelle aktiv; ein bereits angelegtes Prüfziel wird aus Sicherheitsgründen nicht automatisch gelöscht.

Ein Export ohne private Inhalte enthält nur aktuell öffentliche Texte, strukturierte Inhalte und deren Beziehungen sowie passende Redirects. Für die Funktionsfähigkeit nötige öffentliche Fassungen bleiben enthalten. Bei vollständigen Exporten ohne Fassungsverlauf bleiben zusätzlich die Bezugsfassungen vorhandener Arbeitsentwürfe erhalten.
Erweiterungs- und Rechnerzustand werden nur bei einem vollständig ausgewählten Backup exportiert, nicht bei Teilsicherungen.

## Redaktionelles Erstveröffentlichungsdatum sichern

Das optionale Datumsfeld gehört ausschließlich zum nativen Revisionssnapshot (einschließlich Arbeitsentwurf und veröffentlichter Fassung). Es erfordert keine neue SQL-Spalte und bleibt beim Wechsel JSON/SQLite/MariaDB sowie im Export, Vollbackup und Import erhalten. Veröffentlichungsbezogene Exporte nehmen nur das veröffentlichte Datum mit; ältere Backups ohne dieses Feld bleiben gültig. Ein ungültiges oder typfremdes Kalenderdatum im Backup wird abgelehnt.

## Redaktionsdaten-Rettungsinventar (nur für den Datenabgleich)

Wenn JSON-/ZIP-Sicherungsexporte wegen fehlender Medien, Speicherproblemen oder einer nicht bestandenen Sicherungsprüfung abbrechen, findet sich in der geschützten Haupt-Admin-Ansicht im Bereich Sicherung ein zusätzlicher Download „Redaktionsdaten-Rettungsinventar (ohne Medienbytes)“. Er verwendet ausschließlich den nativen Speichersnapshot; Medien-Dateien werden nicht gelesen. Das Inventar enthält die originalen Redaktionsdaten, Fassungen und Verknüpfungen einschließlich privater Arbeitsstände, Redirects, Medienmetadaten und, falls vorhanden, die kanonische redaktionelle Projektion. Es exportiert keine separaten Authentifizierungs-, Kontakt-/Werkstatt-Eingänge, Erweiterungs- oder Rechnerzustände und keine Medienbytes. Redaktionelle Texte und Entwürfe können vertrauliche Angaben enthalten: privat und geschützt aufbewahren.

Das JSON trägt die Kennung `hybrid-cms-editorial-recovery-v1` sowie `restore_compatible: false` und `validated_for_restore: false`. Es ist kein CMS-06-Importformat; die reguläre vollständige Sicherung und strenge Importprüfung bleiben unverändert. Die Ausgabedatei dient zur Offline-Inventarisierung und zum Datenvergleich, insbesondere wenn die Sicherungsprüfung selbst scheitert. Falls der Speichersnapshot oder seine verlustfreie JSON-Ausgabe bereits fehlschlägt, kann auch dieses Inventar nicht erzeugt werden. Die Redaktion zeigt bei fehlgeschlagenem Export eine begrenzte Fehlerklasse ohne interne Pfade oder Rohmeldungen. Die tatsächliche Ursache muss anhand des konkreten Datenbestands beziehungsweise der Serverdiagnostik festgestellt werden. Die Funktion verändert keine veröffentlichten Inhalte, Fassungen, Dateien oder Beziehungen.

### Medienrettung in Abschnitten

Unter Betrieb/Sicherung steht dem Haupt-Admin eine separate ZIP-Medienrettung zur Verfügung, wenn ein reguläres Vollbackup scheitert. Nur aktuelle, nicht gelöschte native Medienpfade (Originale, Varianten und private Quelldateien) werden aufgelistet und unverändert aus dem privaten Verzeichnis gestreamt. Der Startindex ist 0; je Abschnitt bis zu 50 Pfade, insgesamt höchstens 128 MiB Dateibytes. Das Manifest enthält Inventarfingerabdruck, Anzahl aller erwarteten Pfade, den nächsten Startindex (`next_offset`, null am Ende) und je bearbeitetem Pfad Status, tatsächliche Größe und SHA-256 der exportierten Dateibytes. Fehlende, nicht lesbare oder unsichere Dateien sowie Datei-/Speicherlimits sind ausdrücklich ausgewiesen. Bei Größenbegrenzung eines Abschnitts beginnt der nächste Abschnitt an der noch nicht bearbeiteten Position. Bei verändertem Medieninventar wird der alte Fingerabdruck abgelehnt; Abschnitte mit unterschiedlichen Fingerabdrücken nicht als vollständigen Bestand behandeln. Der Fingerabdruck bezieht sich auf Metadatenstand und Pfadliste, nicht auf eine durchgängige Dateisystem-Transaktion.

Die Medienrettung ist vertraulich, enthält keine Konten, privaten Eingänge oder Systemkonfiguration und ist **kein Wiederherstellungsformat**. Sie ergänzt das separate Redaktionsdaten-Rettungsinventar, ersetzt aber keine geprüfte Vollsicherung. Nicht auf öffentliche Webseiten oder in ein öffentliches Repository hochladen. Einzelne Datei-Fehler dürfen andere Medien dieser Auswahl nicht unlesbar machen; ein Fehler bei ZIP-Erstellung verhindert den Download. Es erfolgt weder ein Import noch eine Änderung redaktioneller Metadaten oder Dateien. 


### Medien-Schnellprüfung ohne ZIP

Im geschützten Haupt-Admin-Bereich unter Sicherung kann **Medien-Schnellprüfung (JSON)** vor einer aufwendigen Medienrettung genutzt werden. Der feste Inventar-Fingerprint und Abschnitte von höchstens 50 Pfaden begrenzen die Prüfung; mit `next_offset` fortfahren und bei verändertem Medienbestand neu beginnen. Für jeden erwarteten aktuellen privaten Pfad enthält das JSON ausschließlich Pfad, beobachtete Dateigröße und Status (z. B. `probe_ok`, `missing`, `unsafe`, `unreadable`). Dabei werden keine Medienbytes in ein ZIP kopiert oder heruntergeladen; ein kurzer Leseversuch prüft nicht die komplette Datei. Der Bericht ist privat, kein wiederherstellbares Backup, kein Hashnachweis und keine Freigabe zur Synchronisation. Bei Fehlern den konkreten Pfad und die sichere Herkunft der Ersatzdatei prüfen; anschließend erst ein reguläres Vollbackup mit Wiederherstellungstest durchführen.
