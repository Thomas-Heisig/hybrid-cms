# Native Medienmetadaten und Originalquellen im Split-Core

## Vom Upload zur Freigabe

1. Im geschützten Medienkatalog eine Datei hochladen. Ein einzelner Upload
   öffnet direkt die Metadatenbearbeitung. Mehrfachuploads bleiben im Katalog;
   anschließend das gewünschte Medium über **Metadaten bearbeiten** öffnen.
2. Titel, Alternativtext, tatsächlichen Urheber, nachgewiesene Lizenz,
   genaue Originalquellen-URL und eine redaktionelle Bildbeschreibung
   eintragen. Bei einer eigenen Aufnahme ohne externe Originalseite bleibt
   die URL leer. Bei Fremdmaterial niemals eine allgemeine Suchadresse,
   erfundene Herkunft oder nicht verifizierte Lizenz verwenden.
3. **Medienmetadaten speichern**. Der Entwurf bleibt ungeprüft. Die gespeicherten
   Werte sind im privaten Medien-Dialog mit Bildvorschau und Quellenangabe
   prüfbar, auch bevor irgendeine Rechteprüfung erfolgt ist.
4. Rechte tatsächlich prüfen und nur bei nachgewiesener Berechtigung separat
   als freigegeben speichern. Eine öffentliche Mediendetailseite setzt außerdem
   eine veröffentlichte Verwendung voraus. Dann zeigt sie Urheber und Lizenz,
   den exakt gespeicherten Originalquellen-Link (falls vorhanden) und die
   redaktionelle Bildbeschreibung. Ungeprüfte oder eingeschränkte Medien
   bleiben unabhängig von einer Textverwendung gesperrt.

Bereits freigegebene Bilder bleiben unverändert freigegeben und öffentlich
erreichbar. Für eine Änderung der Originalquelle oder Beschreibung eines
bereits freigegebenen Mediums muss ein Administrator ausdrücklich und
gesondert einen ungeprüften Stand herstellen und die Rechte anschließend
neu bewerten. Eine Metadatenspeicherung widerruft oder erteilt keine
Rechte automatisch. Die bisherige Vier-Felder-Bearbeitung bleibt erhalten.

## Daten- und Rechteintegrität

Die Medien-ID, Originaldatei, Prüfsummen, historische Upload-Vorgaben und
Inhalts-/Publikationsfassungen werden durch die Metadatenbearbeitung nicht
ersetzt. Die Quelle verwendet das bestehende Datenbankfeld
`media_assets.source_url`. Die neue redaktionelle Beschreibung erhält
einen eigenen Schlüssel `editorial_description` im bestehenden
Medien-Metadatenobjekt; sonstige Herkunfts- und Bearbeitungsfelder werden
erhalten. Der vorhandene site-gebundene Prüfdatensatz hält die vier bisherigen
Metadaten unverändert in `editorial_metadata` sowie optional Quelle und
Beschreibung in `editorial_provenance`. Ältere Prüfdatensätze bleiben lesbar;
kein neues Datenbankschema ist erforderlich.

Nur Administratoren der jeweiligen Site können speichern; CSRF-,
Revisions- und Herkunftsprüfungen verhindern fremde oder veraltete Änderungen.
Die Quellen-URL muss HTTP(S), eine tatsächliche absolute Adresse und frei von
Zugangsdaten sein; der Core ruft sie nicht ab. Beschreibung und Quellenwerte
werden auf der Website als Text bzw. sicherer Link ausgegeben. Der Core prüft
die Eingabeform, nicht den fachlichen Wahrheitsgehalt und nicht die
tatsächliche Lizenzvergabe.

## Wiederherstellung

Original-Upload-Dateien und der unabhängige Prüfdatensatz bilden die
Wiederherstellungsgrundlage. `core/bin/recover-upload-media.php` stellt
bei fehlenden Datenbankeinträgen auch die redaktionelle Quelle und
Beschreibung wieder her, sofern der vorhandene unabhängige Nachweis zur
Medien-ID und zum unveränderten Original passt. Wie bisher bleibt ein
wiederhergestelltes Medium ungeprüft, bis seine Rechte getrennt geprüft sind.
Bei Abweichung zwischen gespeicherten Quellenangaben und unabhängigem
Prüfstand wird die öffentliche Ausgabe gesperrt; vorhandene Dateien und
Nachweise werden nicht automatisch durch leere Angaben ersetzt. Kein
Rechtsstatus oder fremder Datenbestand wird stillschweigend korrigiert.

Die Offline-Wiederherstellung ist nur in einer abgesicherten, konsistenten
Wartungsumgebung nach Sicherung der tatsächlichen Instanz anzuwenden.

### Historical image addresses

Existing links of the exact form `media.php?id=<32 lowercase hexadecimal characters>`
may resolve a single current native `original` file of that media asset. They use
the same checksum, file-type, metadata-stripping, rights review and public delivery
handler as explicit `id=...&file=...` addresses. The historic form additionally
requires a current publicly **listed** publication linked to the active, approved
asset, and a matching site-local file store. Drafts, unlisted-only usage, ambiguous
or missing originals, corrupt files, and unverified or withdrawn rights return
404 (not a placeholder or unrestricted archive file). Only GET/HEAD and the exact
single lower-case ID are valid; no additional parameters. Explicit file addresses
are unchanged. Migration never grants rights or overrides native review.
