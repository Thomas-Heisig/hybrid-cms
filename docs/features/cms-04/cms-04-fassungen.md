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

Bestehende SQL-Installationen werden einmalig vorbereitet:

```sh
php bin/migrate-cms04.php
```

## Vergleich

Zwei Fassungen werden feldweise verglichen. Für Text werden Hinzufügungen und Entfernungen zeilenweise dargestellt. Unterstützte Felder sind Titel, Adresse, Kurztext, Text, Inhaltstyp, Status, Textformat und Beziehungen.

## Wiederherstellung

„Als Entwurf wiederherstellen“ übernimmt den ausgewählten Schnappschuss in einen neuen Arbeitsentwurf. Es gibt keinen automatischen Veröffentlichungsschritt. Die `published_version_id` beziehungsweise öffentliche Referenz bleibt unverändert.

Wenn der aktuelle Arbeitsentwurf seit seiner Basisfassung verändert wurde, meldet die Wiederherstellung `conflict: true`, die Basisfassungs-ID und die aktuelle Fassungs-ID. In diesem Fall wird nichts stillschweigend überschrieben. Die Redaktion kann den aktuellen Entwurf separat öffnen oder die Wiederherstellung nach bewusster Entscheidung erneut durchführen.

## Abnahme

- [x] Speichern erzeugt eine datierte, autorisierte, append-only Fassung.
- [x] Zwei Fassungen können feldweise verglichen werden.
- [x] Wiederherstellung erstellt nur einen Entwurf.
- [x] Wiederherstellung verändert weder Status noch öffentliche Schnappschussreferenz.
- [x] Zwischenzeitliche Arbeitsentwurfsänderungen lösen einen Konflikt aus.
