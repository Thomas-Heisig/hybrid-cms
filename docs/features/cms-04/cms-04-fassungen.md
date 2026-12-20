# CMS-04 · Fassungen vergleichen und wiederherstellen

## Zweck

CMS-04 trennt drei Zustände:

- **Arbeitsentwurf:** die gerade bearbeitbare Redaktionseingabe.
- **Gespeicherte Fassung:** ein unveränderlicher Schnappschuss mit Nummer, Datum, Autor:in und Änderungskurztext.
- **Öffentliche Fassung:** die ausdrücklich referenzierte veröffentlichte Fassung.

Die öffentliche Ausgabe zeigt nicht automatisch die neueste gespeicherte oder bearbeitete Fassung.

## Speicher

Jedes erfolgreiche Speichern legt eine neue Fassung an. Der Speicherschnappschuss enthält Titel, Adresse, Kurztext, Text, Inhaltstyp, Status, Textformat und Beziehungen. Fassungen werden nicht überschrieben.

Das SQL-Speicherschema enthält `cms_content_versions` und `cms_working_drafts`. JSON-Speicher enthält dieselben Daten in `cms_versions` und `cms_working_drafts`.

Bestehende Installationen mit JSON, SQLite oder MySQL/MariaDB werden einmalig vorbereitet. Vorher den Datenbestand und die Speicher-Konfiguration sichern, laufende Schreibzugriffe unterbrechen und erst nach erfolgreicher Migration wieder freigeben:

```sh
php bin/migrate-cms04.php
```

Für neu eingerichtete Installationen und die statische Pages-Demo entfällt die Migration. Für einen **bestehenden strukturierten Datenbestand** folgt nach den bisherigen Migrationen (SQL: bis CMS-05) separat:

```sh
php bin/migrate-cms04-structured.php
```

Der Schritt übernimmt je Datensatz genau den vorhandenen Arbeits- und Veröffentlichungszustand einschließlich der vorhandenen Beziehungen als Ausgangsfassung. Nicht vorhandene Historie wird nicht rekonstruiert. Bis zur Migration bleibt die dynamische öffentliche Ausgabe nach der alten Sichtbarkeitsregel lesbar; strukturierte Schreibvorgänge sind gesperrt. Die eigentliche Datenmigration ist transaktional und wiederholbar; MariaDB/MySQL bereitet das additive Schema getrennt vor.

Strukturierte Fassungen enthalten Daten **und ausgehende Beziehungen**. Veröffentlichen verschiebt die öffentliche Referenz und aktualisiert den öffentlichen Beziehungsindex gemeinsam. Entwürfe und Wiederherstellungen lassen diese Referenz unverändert. „Zurückziehen“ entfernt nur die Veröffentlichung und bewahrt Arbeitsinhalt und Beziehungen. Öffentliche Beziehungen zeigen nur auf veröffentlichte, zum Beziehungstyp passende Ziele. Die Zielinhalte sind weiterhin eigenständig und werden nicht in die Quellfassung kopiert.

Portable Sicherungen in Format 2 enthalten strukturierte Fassungen. In einer Sicherung ohne private Entwürfe verbleiben nur die jeweils öffentlichen Fassungen und Beziehungen zwischen enthaltenen öffentlichen Datensätzen. Alte Sicherungen in Format 1 können in leere Instanzen importiert werden, dabei entsteht je Datensatz eine Ausgangsfassung.

## Vergleich

Zwei Fassungen werden feldweise verglichen. Für Text werden Hinzufügungen und Entfernungen zeilenweise dargestellt. Unterstützte Felder sind Titel, Adresse, Kurztext, Text, Inhaltstyp, Status, Textformat und Beziehungen.

## Wiederherstellung

„Als Entwurf wiederherstellen“ übernimmt den ausgewählten Schnappschuss in einen neuen Arbeitsentwurf. Es gibt keinen automatischen Veröffentlichungsschritt. Die `published_version_id` beziehungsweise öffentliche Referenz bleibt beim Wiederherstellen und Entwurfspeichern unverändert. „Veröffentlichung zurücknehmen und als Entwurf speichern“ entfernt die öffentliche Fassung ausdrücklich.

Wenn der aktuelle Arbeitsentwurf seit seiner Basisfassung verändert wurde, meldet die Wiederherstellung `conflict: true`, die Basisfassungs-ID und die aktuelle Fassungs-ID. In diesem Fall wird nichts stillschweigend überschrieben. Die Redaktion kann den aktuellen Entwurf separat öffnen oder die Wiederherstellung nach bewusster Entscheidung erneut durchführen.

## Abnahme

- [x] Speichern erzeugt eine datierte, autorisierte, append-only Fassung.
- [x] Zwei Fassungen können feldweise verglichen werden.
- [x] Wiederherstellung erstellt nur einen Entwurf.
- [x] Wiederherstellung verändert weder Status noch öffentliche Schnappschussreferenz.
- [x] Zwischenzeitliche Arbeitsentwurfsänderungen lösen einen Konflikt aus.

## Strukturierte Redaktion

- **Als Arbeitsentwurf speichern** ändert Texte, Typ und verknüpfte Datensatz-IDs nur in der Redaktion. Die sichtbare Fassung und ihre Themen/Beziehungen bleiben unverändert.
- **Gespeicherten Arbeitsentwurf veröffentlichen** gibt genau die zuletzt gespeicherte Arbeitsfassung frei. Nicht gespeicherte Formulareingaben werden nicht veröffentlicht.
- **Öffentliche Fassung zurückziehen** entfernt den Datensatz samt öffentlicher Verknüpfung. Redaktioneller Stand und Fassungsverlauf bleiben erhalten.
- **Fassungen vergleichen** zeigt Unterschiede in Text, Kurzbeschreibung, Typ und verknüpften IDs. **Als Arbeitsentwurf wiederherstellen** erzeugt eine weitere Fassung; die öffentliche Referenz bleibt auf dem bisherigen Stand.
- Änderungen in einem zweiten Fenster führen bei einem älteren Formular zu einer Konfliktmeldung. Die Redaktion kann die aktuellen Daten öffnen; überschriebene Änderungen gibt es nicht.
