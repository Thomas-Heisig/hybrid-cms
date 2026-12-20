# CMS-09 · Medienbibliothek und Downloads

**Status: umgesetzt** für Bilder und PDF-Dateien in der PHP-Installation.
Die statische Demo exportiert keine Medien.

## Bedienung

Öffne in der geschützten Redaktion **Medienbibliothek**. Lade JPEG-, PNG-,
GIF-, WebP- oder PDF-Dateien hoch. Bilder benötigen Alt-Text, Urheber und
Nutzungsrecht. Neue Dateien bleiben zunächst Entwürfe. In der Liste lassen
sich Medientyp und Status filtern, Metadaten bearbeiten sowie Dateien
veröffentlichen, zurückziehen oder löschen. Bildvorschauen in der Redaktion
erfordern eine Anmeldung.

Ein Bild kann in strukturiertem Inhalt als `media:ID` im Bildfeld und in
klassischem Inhalt mit `![Alt-Text](media:ID)` referenziert werden. PDFs
können mit `[Download](media:ID)` verlinkt werden. Nur veröffentlichte Medien
werden öffentlich ausgegeben. Ein zurückgezogenes oder gelöschtes Medium
liefert auch über eine gespeicherte Referenz keine Datei aus.
Die Medienliste zeigt die Referenz `media:ID`; für Bibliotheksbilder stammt
der ausgegebene Alt-Text aus den Medienmetadaten. Für ausdrücklich dekorative
Bilder erzeugt `!{decorative}(media:ID)` ein leeres Alt-Attribut; die
Urheberschaft bleibt sichtbar.

## Dateigrenzen und Varianten

- Upload: höchstens 8 MiB je Datei.
- Gesamtbestand: höchstens 16 MiB für Originale und erzeugte Varianten.
- Bildvarianten: `thumbnail` bis 320×320, `medium` bis 1280×1280 und `large`
  bis 1920×1920 Pixel. Bilder werden nicht vergrößert.
- Unterstützt werden JPEG, PNG, GIF, WebP und PDF. Bilder dürfen höchstens
  10.000 Pixel je Kante und 40 Millionen Pixel insgesamt haben.
- PHP benötigt `fileinfo` zur Typprüfung und `gd` zur Bildverarbeitung mit
  Unterstützung für die gewünschten Bildformate.

Die Uploadgrenze von 8 MiB ist der aktuelle Standardwert. Dateien und
Varianten liegen unter `var/media`, also außerhalb des öffentlichen
Dokumentenstamms. Die Storage-Abstraktion verwaltet alle Mediendateien.
Die Auslieferung wählt eine Datei nur über Medien-ID und
erlaubten Variantennamen aus. Antworten werden nicht öffentlich
zwischengespeichert; PDFs erhalten `Content-Disposition: attachment`.

## Sicherung und Migration

Backups der Schema-Version 3 enthalten Metadaten, Versionsverlauf und alle
nicht gelöschten Originale und Varianten, einschließlich Entwürfen. Beim
Import werden Dateien wieder unter `var/media` angelegt. Der bestehende
Speicherwechsel verwendet denselben Backup- und Wiederherstellungspfad.
Öffentliche Seiten und statische Exporte erhalten keine Entwurfsdateien.

Vor dem Aktualisieren eine Sicherung erstellen und Schreibzugriffe
unterbrechen. Bei einer bestehenden Installation einmalig aus dem
Installationsverzeichnis ausführen:

```sh
php bin/migrate-cms09.php
```

Neue Installationen sind bereits vorbereitet. Die Migration richtet den
Medienzustand im gewählten JSON-, SQLite- oder MySQL/MariaDB-Speicher ein;
private Medien-Dateien werden weiterhin im lokalen `var`-Verzeichnis
gespeichert.

## Prüfungen

`python3 tests/cms-09-media.py --backend json` und `--backend sqlite` prüfen
Upload, geschützte Vorschau, Veröffentlichung, Rücknahme, PDF-Header sowie
Backup und Wiederherstellung. Der CI-Workflow führt dieselben
Medienprüfungen zusätzlich mit einer kurzlebigen MariaDB-Instanz aus.
CMS-06- und CMS-17-Tests prüfen die daran angrenzenden Speicher- und
Sicherungsfunktionen.
