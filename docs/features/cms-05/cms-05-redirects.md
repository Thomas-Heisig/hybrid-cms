# CMS-05 · Alte Adressen behalten

## Zweck und Abnahme

CMS-05 verwaltet alte URLs für veröffentlichte Inhalte. Eine Änderung des Slugs kann automatisch einen Redirect erzeugen. Manuelle und aus WordPress importierte Pfade werden in derselben Storage-Schicht wie die Inhalte geführt.

- [x] Alte Pfade werden eindeutig gespeichert.
- [x] Öffentliche Ziele werden mit HTTP 301 weitergeleitet.
- [x] Private, entwurfsmäßige oder zurückgezogene Ziele werden nicht weitergeleitet.
- [x] Redirects auf sich selbst und Redirect-Ketten werden nicht ausgeführt.
- [x] Slug-Änderungen erzeugen einen `slug_change`-Redirect.
- [x] CSV-Importe markieren Datensätze als `wordpress` und melden Duplikate.

## Datenmodell

Jeder Redirect enthält ID, alten Pfad, neuen Pfad, Erstellungsdatum und Quelle (`manual`, `wordpress`, `slug_change`). Alte Pfade sind innerhalb des Speichers eindeutig.

Pfadangaben werden als Pfad mit führendem Slash gespeichert. Mehrfachschrägstriche werden entfernt; Projektpfade werden kleingeschrieben.

JSON verwendet `cms_redirects` und `next_redirect_id`. SQL verwendet `cms_redirects`.

Bestehende SQL-Installationen werden einmalig vorbereitet:

```sh
php bin/migrate-cms05.php
```

## Auflösung

Das öffentliche Routing prüft einen Redirect vor `publicPage($slug)`. Der Zielpfad wird auf einen veröffentlichten Inhalt aufgelöst. Nur dann entsteht ein 301.

Selbstreferenzen, Zyklen und Ketten werden abgebrochen. Ungültige oder private Ziele ergeben 404, niemals Seiteninhalt oder Entwurfsmetadaten.
