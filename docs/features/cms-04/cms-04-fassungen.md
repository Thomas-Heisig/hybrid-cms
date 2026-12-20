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

Für neu eingerichtete Installationen und die statische Pages-Demo entfällt die Migration. Für vorhandene strukturierte Datensätze (Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen) und deren Beziehungen gibt es einen getrennten Migrationslauf, nachdem die bisherigen Speichermigrationen durchgeführt wurden:

```sh
php bin/migrate-cms04-structured.php
```

Bis die getrennte Migration abgeschlossen ist, bleibt der vorhandene öffentliche Bestand verfügbar; die strukturierte Redaktion erlaubt noch keine Änderungen.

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
