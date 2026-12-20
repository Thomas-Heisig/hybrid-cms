# CMS-09 · Medienbibliothek und Downloads

**Status: spezifiziert, noch nicht implementiert.** Die nachfolgenden
Bedienungs- und Implementierungsangaben beschreiben das Ziel, nicht den
aktuellen Funktionsumfang.

## Ziel und Abnahme

Die Redaktion pflegt Bilder und PDFs einschließlich Alt-Text, Urheber,
Nutzungsrecht, Bildvarianten und Downloads gemeinsam. Für Bilder sind
Alt-Text, Urheber und Nutzungsrecht Pflichtfelder. Ein Medium kann einem
strukturierten Inhalt und klassischen Seiten oder Beiträgen zugeordnet werden.

- Ein Bild oder PDF im Entwurf ist auch über eine direkte Datei-Adresse nicht
  abrufbar. Dies gilt ebenso für sämtliche Bildvarianten.
- Nach Veröffentlichung funktionieren Bildvarianten und PDF-Downloads.
- Alt-Text und Urheberschaft bleiben nach der Veröffentlichung erhalten und
  werden bei der öffentlichen Ausgabe berücksichtigt.
- Öffentliche Ausgaben enthalten keine Entwurfsmedien.
- Bestehende Funktionen von CMS-01 bis CMS-08 bleiben erhalten.

## Geplante Bedienung

In der geschützten Redaktion sollen Bilder und PDFs hochgeladen, gefiltert,
bearbeitet, veröffentlicht, zurückgezogen und gelöscht werden können.
Eine Liste zeigt Typ und Status; Bildvarianten sollen dort vorab sichtbar
sein. Die Redaktion ordnet Medien den Inhalten zu. Die öffentliche Ausgabe
zeigt bei Bildern Alt-Text und Urheberschaft sowie geeignete Varianten über
`srcset` und `sizes`; PDF-Links enthalten die zugehörigen Metadaten.

Die Bildvarianten `thumbnail`, `medium` und `large` sollen beim Upload
automatisch erzeugt werden. Ihre tatsächlichen Abmessungen und ihr
Speicherpfad werden gespeichert; Bilder werden dabei nicht vergrößert.
Die konkreten Grenzmaße sind vor der Implementierung festzulegen.

## Technischer Vertrag

### Metadaten

Ein `MediaItem` enthält `id`, `filename`, `originalName`, `mimeType`, `size`,
`altText`, `creator`, `license`, `variants`, `status`, `createdAt` und
`updatedAt`. Der Status ist `draft` oder `published`. Jede Bildvariante
enthält `name`, `width`, `height` und `path`; PDFs haben keine Bildvarianten.
Änderungen an Metadaten und Status sind versioniert nachvollziehbar.

Das bestehende `StructuredItem.image` soll eine Medien-ID oder eine
geschützte Auslieferungsadresse referenzieren. Vorhandene gültige
`assets/images/...`-Werte müssen weiterhin funktionieren. Zuordnungen zu
klassischen und strukturierten Inhalten müssen deren bestehende Trennung
zwischen Arbeitsentwurf und veröffentlichter Fassung respektieren.

Metadaten und Dateien werden über die bestehende Speicherabstraktion
verwaltet. JSON, SQLite und MySQL/MariaDB sowie bestehende Installationen
benötigen einen geeigneten Initialisierungs- und Migrationspfad.
Sicherung, Wiederherstellung und Speicherwechsel müssen Medien einschließlich
Dateien und Zuordnungen konsistent behandeln; öffentliche Exporte dürfen keine
Entwurfsmedien enthalten.

### Dateiauslieferung

Originale und Varianten liegen außerhalb des öffentlich bedienten
Dokumentenstamms. `public/media.php` liefert veröffentlichte Dateien mit
passendem Content-Type aus; PDFs erhalten `Content-Disposition: attachment`.
Varianten werden anhand des Mediums und eines erlaubten Variantennamens
ausgewählt, nicht anhand eines vom Client gelieferten Dateisystempfads.
Es darf keinen direkt öffentlich bedienten Medienordner geben.

### Zugriffskontrolle

Jede Anfrage an `public/media.php` prüft den aktuellen Status des zugehörigen
Mediums mit der bestehenden Sichtbarkeitslogik. Entwürfe und unbekannte
Medien oder Varianten liefern eine nicht verräterische 403- oder 404-Antwort,
ohne Dateiinhalt oder dateispezifische Header. Varianten unterliegen derselben
Prüfung wie Originale. Cache-Header dürfen die Statusprüfung nach einem
Zurückziehen nicht unterlaufen. Administrative Vorschauen benötigen eine
gesondert authentifizierte Zugriffskontrolle und dürfen nicht öffentlich
zwischengespeichert werden.

## Erforderliche Prüfungen

Neben Upload, Bearbeitung, Löschung und Filterung sind mindestens folgende
Fälle mit isolierten Testdaten für die unterstützten Speicher zu prüfen:

1. Entwurfsbild und Entwurfs-PDF sind weder über direkte Datei-Adressen noch
   über den Auslieferungsendpunkt abrufbar; auch Varianten bleiben geschützt.
2. Veröffentlichte Bildvarianten und PDF-Downloads sind mit korrektem
   Content-Type und passender Content-Disposition abrufbar.
3. Alt-Text und Urheberschaft bleiben nach Veröffentlichung erhalten.
4. Rücknahme, fehlende IDs, unbekannte Varianten und manipulierte Pfade geben
   keine privaten Daten preis.
5. Veröffentlichte Inhaltsfassungen und ihre Medienzuordnungen bleiben beim
   Bearbeiten eines Arbeitsentwurfs unverändert.
6. Sicherung, Wiederherstellung und Speicherwechsel erhalten die Medien
   konsistent; öffentliche Exporte schließen Entwürfe aus.
7. Die vorhandenen Regressionstests für CMS-01 bis CMS-08 bestehen weiterhin.
