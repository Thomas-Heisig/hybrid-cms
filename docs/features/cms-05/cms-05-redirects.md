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

Bestehende SQL-Installationen zuerst sichern und nacheinander migrieren:

```sh
php bin/migrate-cms03.php
php bin/migrate-cms04.php
php bin/migrate-cms05.php
```

## Auflösung

Startseite und veröffentlichte kanonische Artikeladressen haben Vorrang. Anschließend sucht das öffentliche Routing nach dem alten Pfad. Der Zielpfad wird auf einen veröffentlichten Inhalt aufgelöst. Nur dann entsteht ein 301.

Selbstreferenzen, Zyklen und Ketten werden abgebrochen. Ungültige oder private Ziele ergeben 404, niemals Seiteninhalt oder Entwurfsmetadaten.

Alte Pfade mit mehreren Segmenten und exakte Alt-Querys wie `/?p=145` müssen
vom Webserver an den CMS-Einstieg geroutet werden. Die mitgelieferte Apache-Regel
leitet nur Anfragen an fehlende Dateien/Ordner an `index.php` weiter (mod_rewrite
und passende AllowOverride-Einstellungen nötig). Andere Server benötigen ein
gleichwertiges Routing. 301-Ziele werden als absolute Pfade innerhalb der
Installation gebaut; für Installationen in Unterverzeichnissen den öffentlichen
Basispfad korrekt setzen. Die statische GitHub-Pages-Demo exportiert keine
HTTP-Weiterleitungsregeln.
