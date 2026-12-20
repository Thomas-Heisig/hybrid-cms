# CMS-06 · Sicherung verwenden

## Backup erstellen

In der Redaktion unter **CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel** den gewünschten Umfang auswählen und **Backup-Datei herunterladen** verwenden. CLI:

```sh
php bin/export-backup.php sicherung.json
```

Exportiert werden Inhalte, Entwürfe, Fassungen, Beziehungen und Redirects entsprechend den gewählten Optionen. Nicht exportiert werden Anmeldung, Passwort-Hash und Datenbankzugang. Das portable Backup ist keine vollständige Installationssicherung: [Erweiterungszustand](../extensions/erweiterungen.md), [CMS-17-Definitionen](../cms-17/cms-17-readme.md), lokale Konfiguration und separat abgelegte Bilddateien zusätzlich sichern. Vorher mit einem getrennten Ziel prüfen, was sich wiederherstellen lässt.

## Backup wiederherstellen

Eine Wiederherstellung erfolgt nur in eine neue oder ausdrücklich leere Installation:

```sh
php bin/import-backup.php sicherung.json --confirm-empty-target
```

Die Prüfung läuft vor dem Schreiben. Ungültige Status, fehlende Beziehungen, unbekannte Schema-Versionen oder Zugangsdaten im Backup führen zum Abbruch.

## Speicher wechseln

Unter **Sicherung → Speicherwechsel vorbereiten** einen anderen Zielspeicher auswählen, Sicherung, leeres Ziel und geplanten Offline-Betrieb bestätigen und **Offline-Befehl anzeigen** wählen. Das Formular zeigt nur den Befehl an; es ändert weder Daten noch Konfiguration.

Der CLI-Wechsel exportiert und prüft zunächst den aktiven CMS-06-Inhaltsbestand. CMS-17-Definitionen werden dabei **nicht übertragen**: vor dem Wechsel separat sichern und nach der Migration im Zielspeicher wieder anlegen und prüfen, bevor die Site freigegeben wird. Der Wechsel verlangt drei ausdrückliche Bestätigungen:

```sh
php bin/switch-storage.php sqlite --confirm-switch --confirm-empty-target --confirm-quiescent-source
php bin/switch-storage.php json --confirm-switch --confirm-empty-target --confirm-quiescent-source
php bin/switch-storage.php mysql --confirm-switch --confirm-empty-target --confirm-quiescent-source
```

Das Ziel muss leer sein. Bei einem Fehler bleibt die Quelle unangetastet und die aktive Konfiguration wird nicht still auf die Quelle zurückgesetzt.

Der Speicherwechsel ist eine **Offline-Wartung**: Vorher Webzugriffe und Hintergrundprozesse dieser Installation stoppen; erst nach Erfolg wieder starten. Die Bestätigung ersetzt keine Wartungssperre. Der CLI-Wechsel prüft die vollständigen Nutzdaten im Ziel und liest die Quelle vor der Aktivierung erneut ein. Die bestehende Redaktionsanmeldung wird bei einem Wechsel derselben Installation direkt übertragen; sie steht nie im Export. Ein eigenständiger Import übernimmt keine Anmeldung und lässt die Anmeldung der Zielinstallation unverändert. Im Fehlerfall bleibt die Quelle aktiv; ein bereits angelegtes Prüfziel wird aus Sicherheitsgründen nicht automatisch gelöscht.

Ein Export ohne private Inhalte enthält nur aktuell öffentliche Texte, strukturierte Inhalte und deren Beziehungen sowie passende Redirects. Für die Funktionsfähigkeit nötige öffentliche Fassungen bleiben enthalten. Bei vollständigen Exporten ohne Fassungsverlauf bleiben zusätzlich die Bezugsfassungen vorhandener Arbeitsentwürfe erhalten.
