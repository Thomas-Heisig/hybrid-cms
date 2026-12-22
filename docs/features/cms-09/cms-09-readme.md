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
- Gesamtbestand: standardmäßig höchstens 16 MiB für Originale und Varianten.
  Betreiber können in der PHP-Prozessumgebung ausdrücklich `CMS_MEDIA_LIBRARY_PROFILE=archive`
  setzen. Nur der genaue Wert `archive` aktiviert 128 MiB. Leere oder andere Werte
  belassen 16 MiB. Das 8-MiB-Limit pro Datei und die Bildgrößenprüfung bleiben bestehen.
- Browser-Sicherungen bleiben bei höchstens 16 MiB Mediendaten und 32 MiB
  eingelesenem JSON. Größere Sicherungen nur lokal per CLI mit Archivprofil
  und endlichem PHP-`memory_limit` von mindestens 1024 MiB exportieren und
  in eine bestätigte leere Zielinstanz einlesen. CLI-Beispiele:
  `php -d memory_limit=1024M bin/export-backup.php backup.json` und
  `php -d memory_limit=1024M bin/import-backup.php backup.json --confirm-empty-target`.
  Das Archivprofil in Webserver, CLI und geplanten Jobs konsistent setzen.
  Ein großes Archiv-Backup ist nicht für die Wiederherstellung per Browser gedacht.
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

## Medien aus bestehenden Websites einordnen

- **Redaktionelle Ordnung:** Thema, Quelle, ursprüngliche URL und ggf. offene
  Rechte in einer Importliste dokumentieren. Eine solche Liste und Rohimporte
  bleiben außerhalb von `public/` und gehören nicht in veröffentlichte Pakete.
  Alt-Text, geprüfte Urheberschaft und Nutzungsrecht als Medienmetadaten
  pflegen; fehlende Angaben nicht erfinden.
- **Speicherordnung:** Das CMS legt jede Originaldatei mit ihren Varianten in
  einem eigenen Verzeichnis `var/media/<interner Speicherschlüssel>/` ab.
  Ursprünglicher Dateiname und redaktionelles Thema sind keine Speicherpfade.
  Dateien nicht manuell verschieben oder umbenennen. Inhalte verweisen auf
  `media:ID`, nicht auf das private Verzeichnis. Auch nach Veröffentlichung
  gibt es keinen direkten Dateilink dorthin.
- **Altbestand:** Dateien unter `public/assets/images/` bleiben direkt
  abrufbare Dateien und haben keinen CMS-09-Entwurfsstatus. Der Wechsel zur
  Bibliothek ist ein bewusster Import: Medien erfassen, neue IDs zuordnen und
  Referenzen umstellen. Die alte Adresse endet erst, wenn die alte Datei
  entfernt oder gezielt umgeleitet wurde. Vor einem Massenimport die Größe
  von Originalen **und Varianten** prüfen. Passt der Bestand nicht in das
  16-MiB-Limit, Originale privat separat sichern und zunächst nur geeignete
  Webfassungen in Erprobung übernehmen; nichts stillschweigend weglassen.
- **Sicherung:** CMS-06 sichert die in CMS-09 geführten Dateien. Separate
  öffentliche Dateien und die private Quellen-/Rechteliste sind zusätzlich
  zu sichern.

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


Für einen programmgesteuerten, vertrauenswürdigen Import kann `storeBytes()`
die gleichen Prüfungen und privaten Speicherpfade wie der Upload nutzen.
Neue Medien bleiben Entwürfe. Der Archiv-Prüfmarker für Rechte ist keine
Freigabe und muss vor einer Veröffentlichung durch geprüfte Angaben ersetzt
werden. Der optionale interne Speicherschlüssel ist kein öffentlicher Pfad
oder alleiniger Berechtigungsnachweis.


### Titel, Kategorien und Sammelbearbeitung

Redaktionelle Titel, Beschreibungen und Kategorien sind optional. Ältere
Medien ohne diese Felder bleiben lesbar und gelten in der Suche als nicht
zugeordnet. Die Redaktion kann nach Typ, Veröffentlichungsstatus, Kategorie,
Rechteangaben und Text filtern; der Suchtext erfasst auch Titel, Beschreibung
und Alternativtext. Die Kategorien ändern weder IDs, Pfade noch Sichtbarkeit.

`Metadaten speichern` lässt einen Entwurf privat. `Speichern und
veröffentlichen` prüft die eingegebenen Angaben und speichert sie gemeinsam
mit dem Statuswechsel. Ein echter Eintrag für Urheber und Nutzungsrecht
ersetzt den Archiv-Prüfmarker; ein Häkchen tut das nicht. Die Anwendung
prüft die Vollständigkeit der Angaben, nicht die tatsächliche Rechtslage.

Bis zu 200 ausgewählte Medien lassen sich gemeinsam mit einem Urheber,
Nutzungsrecht oder einer Kategorie versehen. Leere Felder bleiben unverändert,
und es wird kein Medium veröffentlicht oder zurückgezogen. Bei bereits
veröffentlichten Medien können aktualisierte Urheber- und Rechteangaben
sichtbar werden. Fehler, fehlende
Medien oder eine veraltete Ansicht brechen die gesamte Änderung ab. Alle
optionalen Angaben bleiben im Fassungsverlauf und in CMS-06-Backups erhalten.

## Übersicht, Sortierung und Darstellung

Die Medienübersicht zählt veröffentlichte Medien, Entwürfe und Einträge mit zu prüfenden Rechten. Filter, Suche, Sortierung und die Auswahl zwischen Raster und Liste werden gemeinsam angewandt und funktionieren ohne JavaScript. Diese Ansichten ändern weder Metadaten noch Sichtbarkeit eines Bildes. Die Anzeige ersetzt keine Freigabe und importiert kein Projektbildarchiv.


## Bestehende öffentliche Bildordner

Ohne Website-Adapter bleibt `public/assets/images/` der einzige Ordner für
direkte lokale Rasterbilder; verwaltete Medien behalten ihre separate
Veröffentlichungsprüfung. Ein fest installierter Adapter
`app/site/image-roots.php` kann eine Liste von höchstens acht zusätzlichen
Ordnernamen unmittelbar unter `public/assets/` liefern, etwa
`<?php return ['altbestand'];`. Nur Namen, keine Pfade, Unterordner, URLs
oder Muster. Die Freigabe prüft weiterhin, ob die Bilddatei vorhanden ist und
zum angegebenen Rasterformat passt. Import, Redaktionsoberfläche und
Datenpakete können diesen Adapter nicht konfigurieren.

Für informative Bilder kann der installierte Website-Adapter
`hybridCmsSiteImageDetailsUrl(array $block): ?string` aufrufen lassen. Er liefert
nur eine relative Detailadresse mit Query-String oder `null`. Der gemeinsame
Renderer erzeugt Link und Bild; dekorative und unveröffentlichte verwaltete
Bilder werden nicht verlinkt.
