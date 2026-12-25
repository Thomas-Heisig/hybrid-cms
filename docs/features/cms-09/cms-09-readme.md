# CMS-09 · Medienbibliothek und Downloads

**Status: umgesetzt** für Bilder und Downloads von Dokumenten, Audio und Video in der PHP-Installation.
Die statische Demo exportiert keine Medien.

## Bedienung

Öffne in der geschützten Redaktion **Medienbibliothek**. Lade JPEG, PNG, GIF, WebP, PDF, MP3, WAV, OGG, MP4, WebM, DOCX, XLSX, PPTX,
TXT oder CSV hoch. Bilder benötigen Alt-Text, Urheber und
Nutzungsrecht. Neue Dateien bleiben zunächst Entwürfe. In der Liste lassen
sich Medientyp und Status filtern, Metadaten bearbeiten sowie Dateien
veröffentlichen, zurückziehen oder löschen. Bildvorschauen in der Redaktion
erfordern eine Anmeldung.

YouTube-Videos können über **YouTube-Video einbetten** als Medieneintrag
gespeichert werden. Die Einbettung wird in den geschützten Details über
`youtube-nocookie.com` angezeigt; das Video wird nicht heruntergeladen und
der Eintrag bleibt zunächst ein Entwurf. Bei Bedarf kann dort später eine
MP4- oder WebM-Originaldatei ergänzt werden. Eine veröffentlichte Referenz
ohne Originaldatei führt zum YouTube-Video.

Ein Bild kann in strukturiertem Inhalt als `media:ID` im Bildfeld und in
klassischem Inhalt mit `![Alt-Text](media:ID)` referenziert werden. Nicht-Bilddateien
können mit `[Download](media:ID)` verlinkt werden. Audio-Dateien zeigen einen nativen Player mit `preload="none"`, sichtbarer Beschriftung und separatem Download-Link. Nur veröffentlichte Medien
werden öffentlich ausgegeben. Ein zurückgezogenes oder gelöschtes Medium
liefert auch über eine gespeicherte Referenz keine Datei aus.
Die Medienliste zeigt die Referenz `media:ID`; für Bibliotheksbilder stammt
der ausgegebene Alt-Text aus den Medienmetadaten. Für ausdrücklich dekorative
Bilder erzeugt `!{decorative}(media:ID)` ein leeres Alt-Attribut; die
Urheberschaft bleibt sichtbar.

## Dateigrenzen und Varianten

- Standard-Upload und Bilder: höchstens 8 MiB je Datei. Nur in den ausdrücklich
  gewählten Archivprofilen `archive` / `large-archive` unter 64-Bit-PHP dürfen
  andere unterstützte Dateien bis 100 MiB groß sein. Für diese Dateien PHP
  `upload_max_filesize=100M`, `post_max_size` größer (z. B. `110M`) und ein
  endliches `memory_limit` von mindestens `512M` mit genügend freiem Speicher
  für Web, CLI und Jobs konfigurieren. Ein zu kleiner Speicher wird bei großen
  Dateien abgelehnt; kein unbegrenzter PHP-Speicher als Abkürzung.
- Gesamtbestand für Originale und Varianten: standardmäßig höchstens 16 MiB.
  Unter 64-Bit-PHP aktiviert `CMS_MEDIA_LIBRARY_PROFILE=archive` bis zu 1 GiB
  (1024 MiB), `large-archive` bis zu 2.000.000.000 Byte. Unter 32-Bit-PHP
  bleiben beide Archivprofile bei 128 MiB. Leere oder andere Werte wählen
  das Standardprofil. Auf 32-Bit-PHP bleiben auch die bisherigen Einzeldateilimits.
  Bildgrößen- und Office-Paketprüfungen ändern sich durch das Archivprofil nicht.
- ZIP-Vollsicherung: höchstens 256 MiB im Standardprofil (und auf 32-Bit-PHP),
  1.200.000.000 Byte mit `archive` bzw. 2.100.000.000 Byte mit
  `large-archive` (64-Bit-PHP). Medien werden dateiweise verarbeitet; das
  bisherige ZIP-Einzeldateilimit von 32 MiB wächst ausschließlich unter diesen
  64-Bit-Archivprofilen auf 100 MiB. Der separate Grenzwert für den Bestand gilt
  zusätzlich. Für große Dokumente ist dieselbe endliche Speicherkonfiguration
  auch bei ZIP-Export und Wiederherstellung erforderlich. Den
  [fortsetzbaren ZIP-Upload](../cms-06/wiederherstellung-grosse-archive.md)
  und die Wiederherstellung vor dem ersten Einsatz mit einer getrennten
  Kopie prüfen. Ausreichend privaten Speicher für Sicherung und Zwischendateien vorsehen.
- JSON-Sicherungen behalten ihre separaten Grenzen (16 MiB Binärmedien im
  Browser, auch mit Archivprofil). Die CLI erlaubt mit `archive` und einem
  ausreichend großen, endlichen PHP-`memory_limit` von mindestens 1024 MiB
  weiterhin höchstens 128 MiB Binärmedien. Für einen darüber liegenden
  Bestand ZIP statt JSON wählen. Das gewählte Profil in Webserver,
  CLI und geplanten Jobs konsistent setzen.
- Bildvarianten: `thumbnail` bis 320×320, `medium` bis 1280×1280 und `large`
  bis 1920×1920 Pixel. Bilder werden nicht vergrößert.
- Bilder dürfen höchstens
  10.000 Pixel je Kante und 40 Millionen Pixel insgesamt haben.
- PHP benötigt `fileinfo` zur Typprüfung und `gd` zur Bildverarbeitung mit
  Unterstützung für die gewünschten Bildformate. DOCX, XLSX und PPTX
  benötigen zudem PHP ZIP; ihre Verzeichnisse werden ohne Entpacken geprüft.
  Verschlüsselte Pakete, bekannte Makrobestandteile, doppelte Einträge, mehr
  als 2.048 Einträge und mehr als 64 MiB entpackte Größe werden abgelehnt.
  TXT und CSV müssen UTF-8 sein. Die Typprüfung ersetzt keine Virenprüfung.

Bei einem Wechsel zurück zum Standardprofil bleiben Metadaten von bestehenden
Archivdokumenten lesbar, aber neue größere Uploads sind nicht zulässig und
Sicherungs-/Restore-Grenzen gelten weiterhin; den alten Bestand und das
Profil vor einer Umschaltung prüfen. Dateien und
Varianten liegen unter `var/media`, also außerhalb des öffentlichen
Dokumentenstamms. Die Storage-Abstraktion verwaltet alle Mediendateien.
Die Auslieferung wählt eine Datei nur über Medien-ID und
erlaubten Variantennamen aus. Antworten werden nicht öffentlich
zwischengespeichert. Nicht-Bilddateien erhalten keine Bildvarianten. Audio wird für die Wiedergabe mit `Content-Disposition: inline` ausgeliefert; `download=1` erzwingt eine sichere Dateianlage. Es werden ausschließlich einzelne Byte-Bereiche für Audio unterstützt (206; ungültige oder mehrteilige Bereiche 416), ohne öffentliches Caching. HEAD liefert vollständige Metadaten; If-Range ohne Validator führt zur vollständigen Datei. Videos und übrige Nicht-Bilddateien bleiben Downloads. Die Wiedergabe ist keine Live-Streaming-Funktion.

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
Medienprüfungen zusätzlich mit einer kurzlebigen MariaDB-Instanz aus. Der
JSON-Test prüft auch einen echten 100-MiB-Dokumentupload, die Ablehnung von
100 MiB + 1 Byte und größeren Bildern, Entwurfsisolation und die ZIP-Rundreise
mit vollständigem Dateivergleich.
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

Die Medienübersicht zählt veröffentlichte Medien, Entwürfe und Einträge mit zu prüfenden Rechten. Filter, Suche, Sortierung und die Auswahl zwischen Raster und Liste werden gemeinsam angewandt und funktionieren ohne JavaScript. Diese Ansichten ändern weder Metadaten noch Sichtbarkeit.
  Veröffentlichen und Zurückziehen sind direkt erreichbar; Metadaten,
  Versionsverlauf und Löschen stehen unter dem aufklappbaren Detailbereich. Die Anzeige ersetzt keine Freigabe und importiert kein Projektbildarchiv.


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


## Projektadapter

Installationen können in der festen, nicht aus Inhalten gespeisten Datei
`app/site-theme.php` zusätzliche Redaktionswerkzeuge als
`hybridCmsSiteRenderMediaTools($store, $query)` bereitstellen. Sie werden nur
im angemeldeten Medienbereich angezeigt. Mit
`hybridCmsSiteRenderMediaCardNotes($store, $item)` können Projekthinweise
direkt auf einer Medienkarte erscheinen.
Hinweise über Verwendungen müssen auf Veröffentlichungen beschränkt und
ihre Reichweite kenntlich gemacht werden. Projektspezifische Schreibaktionen
müssen die normale CSRF- und Rollenprüfung der Redaktion durchlaufen.
Für Installationen mit zusätzlicher redaktioneller Anmeldung kann
`hybridCmsSiteMayPreviewMedia($store)` das Recht auf private Medienvorschau
bestätigen. Der Adapter muss das Redaktionsrecht selbst prüfen, nicht
lediglich das Vorhandensein einer Sitzung. Ohne Adapter bleibt die normale
CMS-Authentifizierung unverändert; die öffentliche Route liefert nur
veröffentlichte Medien aus.

Bei einer bestehenden öffentlichen Bildsammlung darf ein fest installierter
Adapter `hybridCmsSiteManagedLocalImageId($pfad)` einen bereits übernommenen
Bildpfad in die Medienbibliothek auflösen. Sobald ein Pfad übernommen ist,
gilt nur deren Freigabe. Bei einem Entwurf oder zurückgezogenen Eintrag wird
nicht auf die frühere öffentliche Datei ausgewichen. Der Adapter ist keine
Datei-Migration und ersetzt nicht das Entfernen alter öffentlicher Kopien.

Optionale Archivzuordnungen und Bildnachweise bleiben in Sicherungen erhalten.
Sie weisen keine Nutzungsrechte nach: Ungeprüfte Rechte erlauben keine öffentliche Auslieferung, auch wenn ein
älterer importierter Datensatz noch den Status „veröffentlicht“ trägt.
Solche Alteinträge bleiben in der geschützten Redaktion und in Sicherungen
bearbeitbar, können als Entwurf zurückgezogen werden und werden erst nach
der regulären Rechteprüfung öffentlich. Unvollständige Angaben können in
Entwürfen gespeichert werden; Veröffentlichung bleibt bis zur vollständigen
Prüfung gesperrt. Vor einer tatsächlichen Übernahme müssen Urheberschaft
und Nutzungsrechte am Original geprüft sein.


## Private Aufnahmeangaben und öffentliche Bilddateien

Die Medienredaktion kann Aufnahmeort, Koordinaten, Datum und HTTP(S)-Quellen
hinterlegen und erhält frühere Urheber- und Lizenzangaben als Vorschläge.
Diese Felder bleiben in Redaktion, Fassungen und privaten CMS-Sicherungen.
Sie werden nicht in Bildseiten, öffentliches Daten-JSON oder Feeds
übernommen. Die Bildprüfung liest technische Daten auf ausdrückliche Anfrage
aus dem Original aus. GPS und Datum füllen leere Felder erst nach
**Aufnahmedaten übernehmen** und werden erst mit **Metadaten speichern**
gespeichert. Normale Uploads übernehmen kein eingebettetes GPS.

Die technische Vorschau benötigt eine Admin-Anmeldung und liefert keine
Cache-Freigabe. EXIF ist eine optionale PHP-Erweiterung: ohne sie oder bei
JPEGs ohne EXIF bleiben Bildformat und Abmessungen sowie die Auslieferung
verfügbar. Öffentliche CMS-Bilder werden aus Pixeln neu erzeugt, so dass
eingebettete Zusatzdaten nicht mit ausgeliefert werden. Größe und Qualität
können sich dabei ändern, GIFs werden öffentlich als Standbilder gezeigt.
EXIF-Ausrichtung wird korrigiert, wenn die EXIF-Erweiterung verfügbar ist.
Private Originale bleiben unverändert. Ein begrenzter privater Cache hält
kleinere abgeleitete Ansichten bereit, die nicht Teil der Sicherung sind.
Direkt vom Webserver ausgelieferte Altdateien sind hiervon nicht erfasst.

Private Bildquelldateien bleiben zusammen mit ihren Medien in JSON- und ZIP-Sicherungen erhalten. Die öffentlichen Medienrouten geben keine zusätzlichen Quelldateien aus. Bezeichnungen und Bewertungen vorhandener Medien bleiben bei der Wiederherstellung erhalten.
