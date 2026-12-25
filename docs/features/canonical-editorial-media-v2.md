# Q-06 · Kanonische Medien-Migrationsgrenze (isoliert)

Der Medienbestand gehört zur selben zukünftigen autoritativen Datenbank
wie die Inhalte. Medien besitzen weiterhin den stabilen Medien-ID-Namensraum
(`media:<id>`) und keinen zweiten bearbeitbaren Inhaltsdatensatz.
Dieses Inkrement ist eine **lesende, immutable Migrationsgrenze in einem
neuen isolierten Ziel**, keine produktive Medienverwaltung, kein zweiter
live gepflegter Speicher und kein Dual-Write.

## Datenmodell und unveränderte Herkunft

- `media_records`: native Medien-ID, stabiler Storage-Key und Zeiger auf
  genau eine aktuelle native Medienfassung. Keine Kopie des editierbaren
  aktuellen Metadatenobjektes.
- `media_versions`: exakt die ursprünglichen native Fassungsobjekte
  einschließlich Rechte, Alt-Texte, Lizenz, Herkunft, Zeitstempel,
  Entwurf/Publikationskennzeichen, gelöschter/zurückgezogener Fassungen,
  Original- und Varianten-/Quelldateimetadaten. Native CMS-09-Validierung
  überprüft die Übereinstimmung der aktuellen Fassung mit ihrem Datensatz.
- `media_files`: deklarierte aktive Dateireferenzen aus dem geprüften
  nativen Manifest, Speicherschlüssel/ID-Zuordnung, Größe und SHA-256.
  Keine Binärdaten, keine zweite Dateiablage, keine Kopie eines
  Originalmediums. Jede aktive Datei muss genau einmal im Manifest vorhanden
  sein; zusätzliche, gelöschte oder fehlende Referenzen werden abgewiesen.
  Original-Dateigröße muss dem aktuellen nativen Metadatum entsprechen.
  Die vollständigen früheren Varianten-/Dateipfade bleiben auch dann in
  ihren unveränderten Fassungsmomentaufnahmen erhalten, wenn deren Datei
  nicht mehr im aktiven Manifest existiert. Für solche alten Pfade wird
  keine Dateiverfügbarkeit und kein alter Hash erfunden.
- Native Revisions-/ID-Zähler und Manifestkopf werden exakt erhalten.
  `nativeMedia` und `nativeManifest` rekonstruieren die ursprünglichen
  Metadaten und deklarierte Manifeststruktur verlustfrei.

JSON speichert diese optionalen Listen im selben kanonischen Dokument;
SQLite speichert sie als eigene normalisierte Tabellen mit eindeutigen
Schlüsseln, Fremdschlüsseln und Index-/Payload-Prüfung in derselben
kanonischen Datenbank. Die vorherige, isolierte SQLite-Schemaform ohne
Medien bleibt lesbar; es wird keine bestehende Datei umgestellt.
Ein Medienbestand wird ausschließlich durch reines `attach` auf einem
neuen Migrationszustand und anschließendes `Store::restore` in ein neues
Ziel angelegt. Alle vorhandenen Medienabschnitte sind in gewöhnlichen
Inhaltstransaktionen unveränderlich; auch ein direkter interner
Änderungsversuch muss ohne Teilschreibvorgang fehlen.

## Rechte und Verfügbarkeit

Der interne `Reader` verlangt die native
`Media::publiclyAvailable`-Prüfung (Löschkennzeichen, native Sichtbarkeit,
ungeklärte Archivurheberrechte) **und** den vorhandenen gemeinsamen
`EditorialWorkflowSchema::visiblePublishedSnapshot`-Prüfvertrag.
Der geprüfte neutrale Ausgangsstand benutzt nativ noch den
Publikationsstatus allein. Kanonisch werden restriktive, mehrdeutige,
ungültige, geplante und abgelaufene Workflow-Metadaten zusätzlich
fail-closed behandelt, ohne alte Fassung oder Herkunftspin zu verändern.
Das kann den nativen Sichtbarkeitskreis einschränken, niemals erweitern.
Die gemeinsame durchgängige Workflow-Writer-/Reader-Integration ist vor
Produktivumschaltung zusätzlich zu prüfen. Nicht öffentliche, zurückgezogene, gelöschte oder
vom gemeinsamen Prüfvertrag zeitlich gesperrte Datensätze bleiben im internen Herkunftsnachweis und
werden nicht öffentlich projiziert. Der öffentliche Metadatenblick
enthält nur ausdrücklich zugelassene Felder und Kandidatennamen
zugelassener Original-/Bildvarianten; keine Storage-Keys, privaten Pfade,
Quelldateien, EXIF-Rohdaten, Hashes oder privaten Standortmetadaten.

Dies ist **nur eine Metadaten-/Manifestprüfung**. Der Hash ist die
deklarierte unveränderte Herkunft aus einem vorher geprüften Manifest,
nicht der Nachweis, dass dieser Reader eine Datei gelesen oder ausgeliefert
hat. Kein Media-HTTP-Endpoint, keine Datei-/Audio-/Videowiedergabe,
kein Upload und keine Nutzerfreigabe. Die vorhandene native
Bildsanitisierung/Speicher-/Streaming-/Dateirechteprüfung bleibt unverändert.
Eine externe Videoreferenz hat keine native Dateivariante; ihre Metadaten
werden unverändert erhalten, nicht geladen oder eingebettet.

## Abnahme

Synthetische JSON-/SQLite-Prüfung: stabile native IDs und Dateireferenzen,
exakte historische Fassungen, ungeklärte Rechte trotz altem
Publikationskennzeichen, Entwürfe, zurückgezogene/gelöschte Medien,
geplante/abgelaufene Veröffentlichungen, Originale, Bildvarianten,
private Originalquellen, externe Videometadaten und reine Audio-Metadaten
(keine Bytes oder Wiedergabe). Manipulierte Zeiger, falsche Besitzer/
Hashformate, fehlende/zusätzliche Manifestdateien, falsche Größen und
SQLite-Indexabweichungen werden abgewiesen. Normale kanonische
Inhaltsschreibvorgänge erhalten den Medienbestand genauso wie
der treiberübergreifende Metadaten-Backup/Restore; der interne
Medienänderungsversuch wird zurückgerollt. Alte medienlose Stores fallen
nicht auf einen anderen Datenspeicher zurück.

## Vor echtem Cutover

Der Medienwriter muss in der kanonischen Transaktion eine neue
unveränderliche Revision erstellen, Rechte-/Freigabe-/ACL-/CSRF-
und Versionsprüfung übernehmen, den aktuellen öffentlichen Medienentscheid
definiert ändern und Dateiänderungen über eine privat gestagte,
hashgeprüfte atomare Datei-/DB-Journal-/Rollback-Strategie koordinieren.
Erst danach alle Upload-, Varianten-, Quellen-, Freigabe-, Rückzug-,
Lösch-, Editor-, API-/MCP-, öffentliche Renderer-, Sanitizer-, Backup-/
Restore- und Dateidownload-Aufrufer umstellen, einschließlich gesicherter
Datei-Binärprüfung und großer Archive. Historische nicht mehr gespeicherte
Bytes dürfen nicht als wiederherstellbar behauptet werden. Es gibt keine
produktive Zweitautorität oder produktive Aktivierung durch dieses
Inkrement. `cutover_allowed=false`.

### Integrierte Workflow-Abnahme

Auf dem gemeinsam geprüften Stand der redaktionellen Workflow-Fassade werden Entwürfe mit Zeitfenster, getrennte öffentliche Fassung, Konflikte bei veralteten Versionsmarken, ungültige Zeitangaben, geplante und unmittelbar sichtbare Veröffentlichungen sowie Zurückziehen im selben medienbewussten Speicher getestet. Medienhistorie, Dateimanifest und Rechteprojektion bleiben dabei unverändert; die gesamte Sicherung wird über JSON und SQLite erneut geöffnet und wechselweise wiederhergestellt. Das ist weiterhin keine Freigabe zur produktiven Migration.
