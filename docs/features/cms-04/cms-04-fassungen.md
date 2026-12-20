# CMS-04 · Fassungen vergleichen und wiederherstellen

## Zweck

CMS-04 trennt drei Zustände:

- **Arbeitsentwurf:** die gerade bearbeitbare Redaktionseingabe.
- **Gespeicherte Fassung:** ein unveränderlicher Schnappschuss mit Nummer, Datum, Autor:in und Änderungskurztext.
- **Öffentliche Fassung:** die ausdrücklich referenzierte veröffentlichte Fassung.

Die öffentliche Ausgabe zeigt nicht automatisch die neueste gespeicherte oder bearbeitete Fassung.

## Speicher

Jedes erfolgreiche Speichern legt eine neue Fassung an. Der Speicherschnappschuss enthält Titel, Adresse, Kurztext, Text, Inhaltstyp, Status und Textformat. Fassungen werden nicht überschrieben. Die Beziehungen strukturierter CMS-03-Inhalte werden noch nicht versioniert.

Das SQL-Speicherschema enthält `cms_content_versions` und `cms_working_drafts`. JSON-Speicher enthält dieselben Daten in `cms_versions` und `cms_working_drafts`.

Bestehende Installationen mit JSON, SQLite oder MySQL/MariaDB werden einmalig vorbereitet. Vorher den Datenbestand und die Speicher-Konfiguration sichern, laufende Schreibzugriffe unterbrechen und erst nach erfolgreicher Migration wieder freigeben:

```sh
php bin/migrate-cms04.php
```

Für neu eingerichtete Installationen und die statische Pages-Demo entfällt die Migration. Die Versionshistorie betrifft klassische Seiten, Beiträge und Projekte; CMS-03-Inhalte und ihre Beziehungen haben weiterhin ihren eigenen Editor.

## Vergleich

Zwei Fassungen werden feldweise verglichen. Für Text werden Hinzufügungen und Entfernungen zeilenweise dargestellt. Unterstützte Felder sind Titel, Adresse, Kurztext, Text, Inhaltstyp, Status und Textformat.

## Wiederherstellung

„Als Entwurf wiederherstellen“ übernimmt den ausgewählten Schnappschuss in einen neuen Arbeitsentwurf. Es gibt keinen automatischen Veröffentlichungsschritt. Die `published_version_id` beziehungsweise öffentliche Referenz bleibt beim Wiederherstellen und Entwurfspeichern unverändert. „Veröffentlichung zurücknehmen und als Entwurf speichern“ entfernt die öffentliche Fassung ausdrücklich.

Wenn der aktuelle Arbeitsentwurf seit seiner Basisfassung verändert wurde, meldet die Wiederherstellung `conflict: true`, die Basisfassungs-ID und die aktuelle Fassungs-ID. In diesem Fall wird nichts stillschweigend überschrieben. Die Redaktion kann den aktuellen Entwurf separat öffnen oder die Wiederherstellung nach bewusster Entscheidung erneut durchführen.

## Abnahme im klassischen Editor

- [x] Speichern erzeugt eine datierte, autorisierte, append-only Fassung.
- [x] Zwei Fassungen können feldweise verglichen werden.
- [x] Wiederherstellung erstellt nur einen Entwurf.
- [x] Wiederherstellung verändert weder Status noch öffentliche Schnappschussreferenz.
- [x] Zwischenzeitliche Arbeitsentwurfsänderungen lösen einen Konflikt aus.
- [ ] Entsprechende Fassungen für CMS-03 und seine Beziehungen mit dem vollständigen Veröffentlichungsablauf in den öffentlichen Ausgaben prüfen.
