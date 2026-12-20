# CMS-03 · Typen, Themen und Beziehungen

## Ziel und Abnahme

Redaktionelle Inhalte werden einmal als strukturierte Datensätze gepflegt und über IDs miteinander verknüpft. Verknüpfungen kopieren weder Titel noch Fließtext. Zurückziehen ist ein Statuswechsel und löscht weder den Datensatz noch seine Beziehungen.

- [x] Leistungen, Referenzen, Projekte, Kapitel und Quellen besitzen feste, typisierte Datensatzarten; Themen sind eigene Datensätze.
- [x] Datensätze haben ID, Typ, Status (`draft`, `published`, `withdrawn`), Erstellungs-/Änderungszeit, Slug, Titel, Kurzbeschreibung, Text und Fassungsnummer.
- [x] Beziehungen speichern nur Quell-ID, Relationstyp und Ziel-ID. Eine Referenz ist dadurch in mehreren Themen auffindbar, ohne sie zu kopieren.
- [x] Ein zurückgezogener Datensatz fehlt sofort in öffentlichen Listen, Themenseiten, Detailseiten, der optionalen strukturierten API und Schema.org.
- [x] Ein zurückgezogenes Beziehungsziel bleibt samt Status im Editor nachvollziehbar.
- [x] Beim nächsten Build der statischen Demo fehlt ein zurückgezogener Datensatz.
- [x] Dynamischer Abruf und statischer Demo-Build sind getrennte Vorgänge.

## Datenmodell und Beziehungen

Die PHP-Enums und das unveränderliche `StructuredItem`-Modell liegen in `app/content-model.php`. Die Speicherimplementierungen persistieren Datensätze und normalisierte Beziehungen in JSON oder in den separaten SQL-Tabellen `cms_structured_content` und `cms_structured_relations`. Bestehende `page`-, `post`- und `project`-Inhalte sowie deren API-Vertrag werden nicht umgeschrieben.

| Relation | Zulässiges Ziel |
| --- | --- |
| `belongsTo` | Thema |
| `references` | Referenz |
| `partOf` | Projekt oder Kapitel |
| `cites` | Quelle |
| `relatedTo` | beliebiger strukturierter Typ; öffentliche Auflösung erfolgt in beide Richtungen |

Der Editor ersetzt die Beziehungen eines Datensatzes nur beim Speichern des Formulars. Ungültige Ziele, Selbstbeziehungen, unbekannte Relationstypen und doppelte Kanten werden abgewiesen. Beziehungen zu zurückgezogenen Datensätzen sind zulässig, damit die Redaktion den bisherigen Zusammenhang sieht.

## Dynamische Ausgabe

- `public/index.php` listet veröffentlichte strukturierte Datensätze und verweist auf Themen.
- `public/structured.php` stellt veröffentlichte Einzeldatensätze und eine filterbare Übersicht bereit.
- `public/topics.php` zeigt Themen und löst deren veröffentlichte Inhalte über IDs auf.
- `public/structured-content-v1.php` stellt dieselben Inhalte optional als JSON bereit. Die Route ist standardmäßig deaktiviert und wird nur mit `CMS_STRUCTURED_API_ENABLED=1` freigeschaltet. Datensatz-IDs und Beziehungen zu nicht öffentlichen Zielen werden nicht ausgegeben.
- Schema.org und Canonical-URLs werden nur für öffentlich sichtbare Datensätze erzeugt.
- Im bestehenden Projekt ist noch keine Suche implementiert. Wird eine Suche ergänzt, muss sie dieselbe zentrale Sichtbarkeitsregel verwenden.

`draft` und `withdrawn` passieren die öffentliche Sichtbarkeitsprüfung nicht. Status, Titel und Text solcher Datensätze werden nicht in öffentliche Antworten projiziert. Der Editor darf sie dagegen lesen, damit Beziehungen nachvollziehbar bleiben.

## Statischer Export

Der vorhandene `demo/build.py` erzeugt eine reproduzierbare **öffentliche Demo aus synthetischen Beispieldaten**. Er ist kein allgemeiner Export beliebiger Produktionsinstallationen. Jeder erneute Build rendert die aktuellen öffentlichen Routen neu; `withdrawn`- und Entwurfsdaten gelangen nicht in die Demo-Dateien. Die Tests belegen, dass dieselbe Referenz auf beiden Themenseiten verlinkt ist und die zurückgezogene Quelle fehlt.

## SQL-Migration und Prüfung

Neue SQLite- und MariaDB-Installationen enthalten das CMS-03-Schema direkt. Bestehende SQL-Installationen behalten beim Update ihre bisherigen Inhalte; vor der Nutzung der neuen Redaktionsfunktionen einmal aus dem Projektverzeichnis ausführen:

```sh
php bin/migrate-cms03.php
```

Die Migration legt ausschließlich die neuen Tabellen an und aktualisiert die Schemaversion. Sie löscht oder migriert keine bisherigen Inhalte. JSON-Speicher können denselben Befehl für eine idempotente Initialisierung ausführen.

Die JSON-/SQLite-Integrationstests prüfen geteilte Themenbeziehungen, unmittelbaren Ausschluss zurückgezogener Datensätze aus HTML/API/Schema.org, die redaktionelle Anzeige einer erhaltenen Beziehung sowie die Migration eines bestehenden SQLite-Schemas. Der statische Demo-Build prüft den Ausschluss beim erneuten Export.
