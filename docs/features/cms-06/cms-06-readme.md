# CMS-06 · Sicherung verwenden

## Backup erstellen

In der Redaktion unter **CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel** den gewünschten Umfang auswählen und **Backup-Datei herunterladen** verwenden. CLI:

```sh
php bin/export-backup.php sicherung.json
```

Exportiert werden Inhalte, Entwürfe, Fassungen, Beziehungen und Redirects entsprechend den gewählten Optionen. Nicht exportiert werden Anmeldung, Passwort-Hash und Datenbankzugang.

## Backup wiederherstellen

Eine Wiederherstellung erfolgt nur in eine neue oder ausdrücklich leere Installation:

```sh
php bin/import-backup.php sicherung.json --confirm-empty-target
```

Die Prüfung läuft vor dem Schreiben. Ungültige Status, fehlende Beziehungen, unbekannte Schema-Versionen oder Zugangsdaten im Backup führen zum Abbruch.

## Speicher wechseln

Der aktive Speicher wird zuerst exportiert und geprüft. Der Wechsel verlangt beide ausdrücklichen Bestätigungen:

```sh
php bin/switch-storage.php sqlite --confirm-switch --confirm-empty-target
php bin/switch-storage.php json --confirm-switch --confirm-empty-target
php bin/switch-storage.php mysql --confirm-switch --confirm-empty-target
```

Das Ziel muss leer sein. Bei einem Fehler bleibt die Quelle unangetastet und die aktive Konfiguration wird nicht still auf die Quelle zurückgesetzt.
