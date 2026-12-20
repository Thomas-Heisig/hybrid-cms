# CMS-05 · Alte Adressen verwenden

## Redirect anlegen

In der Redaktion unter **CMS-05 · Alte Adressen behalten** einen alten und neuen Pfad eintragen und speichern. Der alte Pfad muss mit `/` beginnen. Die Quelle ist standardmäßig `manual`.

Die Liste zeigt für jedes Ziel, ob es aktuell öffentlich sichtbar ist. Ziele können nur auf veröffentlichte Inhalte zeigen.

## Slug ändern

Beim Ändern der Adresse eines Inhalts wird automatisch ein Redirect vom bisherigen Slug zum neuen Slug angelegt. Ist der alte Slug bereits von einem anderen Inhalt belegt, wird kein Redirect angelegt. Der Editor meldet eine erfolgreiche Anlage.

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
