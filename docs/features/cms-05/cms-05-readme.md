# CMS-05 · Alte Adressen verwenden

## Redirect anlegen

In der Redaktion unter **CMS-05 · Alte Adressen behalten** einen alten und neuen Pfad eintragen und speichern. Der alte Pfad muss mit `/` beginnen. Die Quelle ist standardmäßig `manual`.

Die Liste zeigt für jedes Ziel, ob es aktuell öffentlich sichtbar ist. Weitergeleitet wird nur, solange das Ziel öffentlich ist.

## Slug ändern

Eine Adresse im Arbeitsentwurf ändert die öffentliche Fassung nicht. Erst beim Veröffentlichen unter der neuen Adresse wird die bisherige öffentliche Adresse auf das neue Ziel umgeleitet. Bereits gespeicherte Aliasregeln werden dabei nicht überschrieben; die Regel ist in der CMS-05-Liste sichtbar.

## WordPress-CSV importieren

CSV mit der Kopfzeile `old_path,new_path` verwenden oder direkt als Datei hochladen:

```csv
old_path,new_path
/alte-seite,/neue-seite
/wortpresse/alter-beitrag,/neuer-beitrag
```

CLI-Import:

```sh
php bin/import-redirects.php redirects.csv
```

Duplikate werden gemeldet und nicht still überschrieben.

## Sicherheit

Redirect-Auflösung verwendet dieselbe veröffentlichte Sichtbarkeit wie normales HTML. Ein Ziel, das Entwurf oder zurückgezogen ist, erzeugt keinen 301. Schleifen und Ketten werden vor dem Weiterleiten abgebrochen.
