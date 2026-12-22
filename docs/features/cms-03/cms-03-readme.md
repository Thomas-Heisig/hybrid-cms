# CMS-03 verwenden

## Einmalige Vorbereitung

Neue Installationen enthalten das CMS-03-Schema bereits. Bei einem bestehenden SQL-Speicher zuerst aus dem Projektverzeichnis migrieren:

```sh
php bin/migrate-cms03.php
```

Der Befehl ist für JSON ebenfalls sicher wiederholbar. Bestehende Legacy-Seiten, Beiträge und Projekte bleiben getrennt erhalten.

## Datensätze pflegen

1. Als Redaktion anmelden und im Editor **CMS-03 · Typen, Themen und Beziehungen** öffnen.
2. Themen zuerst als Typ `topic` anlegen und veröffentlichen.
3. Leistungen, Referenzen, Projekte, Kapitel und Quellen als eigene Datensätze anlegen.
4. Im Abschnitt **Beziehungen** vorhandene Datensätze anhand ihres Titels und Status auswählen. Gespeichert werden ausschließlich IDs, nicht kopierter Inhalt.
5. Den Status auf `published` setzen, um den Datensatz öffentlich auszugeben. `withdrawn` zieht ihn aus öffentlichen Antworten zurück, erhält aber Datensatz und Beziehungen im Editor.

`belongsTo` verknüpft Inhalte mit Themen, `references` mit Referenzen, `partOf` mit Projekten oder Kapiteln, `cites` mit Quellen und `relatedTo` mit beliebigen strukturierten Datensätzen. Der Editor zeigt auch Beziehungen zu zurückgezogenen Zielen samt Hinweis an.

## Klassische Beiträge auf Seiten anzeigen

Unter **Seiten & Beiträge → Beitrag auf Seiten anzeigen** lassen sich einem Beitrag mehrere vorhandene Seiten per ID zuordnen. Das ist unabhängig von der Themenzuordnung. Unter **Projektvorgabe verwenden** ist die Standardzuordnung des jeweiligen Projekts aktiv (im neutralen CMS ohne Vorgabe). **Seiten manuell auswählen** ohne Eintrag entfernt alle Zuordnungen. Eine gespeicherte Arbeitsfassung ändert die öffentliche Zuordnung noch nicht.

Veröffentlichte Seiten listen ihre zugeordneten veröffentlichten Beiträge; Beiträge verlinken nur auf veröffentlichte Seiten. Zieht die Redaktion einen Beitrag oder eine Seite zurück, verschwindet deren Verlinkung, bis der Inhalt erneut veröffentlicht wird. Zuordnungen bleiben in Fassungen und portablen Sicherungen erhalten. Eine ältere Fassung wiederherzustellen ändert zunächst nur den Entwurf.

## Öffentliche Ausgaben

- `/topics.php` und `/topics.php?slug=mein-thema` zeigen veröffentlichte Themen und Inhalte.
- `/structured.php` und `/structured.php?slug=mein-datensatz` zeigen veröffentlichte strukturierte Datensätze.
- `/structured-content-v1.php` ist standardmäßig deaktiviert. Für die JSON-Ausgabe muss die Serverumgebung `CMS_STRUCTURED_API_ENABLED=1` setzen.
- Schema.org und Canonical-URLs werden nur für veröffentlichte Datensätze ausgegeben.
- Die [Suche](../querschnitt/q-01-suche-readme.md) findet veröffentlichte Inhalte über Text und öffentliche Themen.

Der dynamische Abruf prüft den Status bei jeder Anfrage; nach dem Zurückziehen ist der Datensatz beim nächsten Abruf verborgen. Der Editor bleibt lesend zugriffsberechtigt, um Beziehungen zu erklären.

## Statische Demo neu bauen

Die statische Demo besteht aus synthetischen Beispielen und ist kein Produktions-Export beliebiger CMS-Installationen. Ein erneuter Build rendert die veröffentlichten Demo-Routen neu und lässt Entwürfe sowie zurückgezogene Datensätze weg:

```sh
python demo/build.py --output _site
```

Das Ziel muss noch nicht existieren. Details zu Modell, API-Vertrag, Migration und Abnahme stehen in der [CMS-03-Spezifikation](cms-03-typen-themen-beziehungen.md).
