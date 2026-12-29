# Medienkapazität und nächster Skalierungsschritt

Die kombinierte Sicherheitsgrenze bleibt **5.000 Medien-IDs pro Instanz**.
Sie ist kein Zielwert für die Anzahl öffentlich nutzbarer Bilder. Rechte,
Quellen, aktuelle Veröffentlichung und Dateiintegrität sind weiterhin für
jede einzelne Abbildung gesondert nachzuweisen. Ungeprüfte oder eingeschränkte
Bilder bleiben geschützt.

Die Aufnahmekontrolle validiert den bestehenden alten Medienkatalog sowie
jeden nativen Upload-Datensatz, hält aber nur eindeutige IDs für die Zählung
im Speicher. Eine vorhandene Datenbank-ID derselben Website zählt auch ohne
passenden Verzeichnis-Datensatz; fremde Instanzen werden ignoriert. Alte
und native IDs werden nicht doppelt gezählt, widersprüchliche doppelte
Dateisystem-Identitäten bleiben ein Fehler. Die neue Datei (auch Bildkopie
oder Betreiber-Medienpaket) wird erst nach der Kapazitätskontrolle unter
derselben SQLite-Schreibreservierung angelegt. Zwei konkurrierende Autoren
können den letzten Platz nicht gleichzeitig belegen. Eine abgewiesene
Kapazitätsanfrage schreibt weder Upload-Dateien noch einen Upload-Audit.
Fehler nach begonnenem Speichern folgen weiterhin dem geschützten
Pending-/Recovery-Verfahren.

## Nachweis mit synthetischen Daten

Ein isolierter Test mit 6.252 korrekten Upload-Verzeichnissen, kleinen
eindeutigen PNG-Dateien und nativen Datenbankzeilen (30 separat geprüfte
Musterbilder, 6.222 ungeprüft) ergab in der Entwicklungsumgebung (PHP 8.4,
SQLite, temporäres Dateisystem):

| Prüfung | Beobachtung |
| --- | --- |
| Nativer SQL-Medienpicker | 6.252 Treffer, 126 Seiten; letzte Seite 2; 41 ms, 4 MiB PHP-Peak |
| Bestehender vollständiger Katalog | Verweigerung an 5.000, 262 ms / 14 MiB |
| Alle 6.252 validierten Muster-Uploads materialisieren (isolierte Messung) | 302 ms / 18 MiB |
| Dieselbe Validierung stromweise ohne Behalten der Datensätze | 177 ms / 4 MiB |
| Öffentliche Galerie | 24 + 6 freigegebene Bilder auf zwei Seiten, ungeprüfte Treffer 0 |

Nur in einer wegwerfbaren Testkopie wurde die alte Grenze auf 7.000
verschoben: Der vollständige Admin-Katalog aller minimalistischen Datensätze
benötigte etwa 252–274 ms / 26 MiB. Bei zulässigen 16 KiB Metadaten pro
ungeprüftem Upload (unter dem bestehenden 64-KiB-Limit) erschöpften alle
drei Admin-Listen-/Suchanfragen das tatsächliche PHP-Limit von 128 MiB.
Das wäre trotz kleiner Bilder ein Ausfall. Beim tatsächlichen neuen
stromweisen Aufnahmezähler wurden anschließend 4.999 zulässige
16-KiB-Metadatensätze inklusive Datenbankabgleich bei demselben 128-MiB-Limit
in 296 ms und mit 4 MiB PHP-Peak geprüft. Diese Messungen sind **kein
Nachweis für ausreichend schnellen oder sicheren Betrieb auf einem Webhost**.

Der automatisierte Grenztest `php tests/media-capacity.php` probt
5.000 eindeutige Identitäten mit echten Dateien und SQLite-Zeilen,
gleichzeitig konkurrierende PHP-Prozesse am letzten Platz, DB-only- und
fremde Identitäten, beschädigte und doppelte Katalogdaten, gescheiterte
DB-Insertion/Recovery-Spuren, Betreiber-Paketgrenzen sowie unveränderte
private Quellen-, Beschreibungs- und Rechteprüfstände.

## Voraussetzungen für eine einstellbare höhere Grenze (noch nicht freigegeben)

1. Eine **private, site-gebundene Inventarprojektion** aus dem unveränderten
   Legacy-Katalog und den unabhängigen Upload-Nachweisen erstellen. Die
   Projektion ist ein überprüfbarer Index, keine zweite Rechte- oder
   Inhaltsautorität. Abweichungen/fehlende Nachweise sichtbar quarantänieren,
   nie automatisch veröffentlichen oder löschen. Auch den bisherigen
   8-MiB-/5.000-Legacy-Katalog getrennt betrachten; ein großer Legacy-Import
   benötigt ein geprüftes, versioniertes Segment-/Manifestformat.
2. Admin-Katalog, Suche, Filter (Typ, Rechte, Tags, Ordner, Archiv/Papierkorb)
   und Trefferzählung auf gebundene, site-gefilterte Abfragen und echte
   Seitengrößen umstellen. Nur die 30 angezeigten Datensätze und eine explizite
   Auswahl aus den jeweils aktuellen Nachweisen laden. Für Unicode-Suche
   bestehende Literal-/Groß-Kleinschreibungssemantik testen; ein Suchindex
   darf optional sein, nicht neue Hardware erzwingen.
3. Rechte-/Metadatenschreiben, Bildbearbeitung, Preview, Recovery und Purge
   auf gezielte validierte Nachweise bzw. begrenzte Inventar-Batches
   umstellen. Revisions-, Rechte- und Dateihashgrenzen unverändert erhalten.
   Die öffentliche Galerie verwendet nur die gelistete, aktuelle,
   freigegebene Publikationsprojektion; die jetzige seitenweise Hydrierung
   aller Inhalte darf bei großen Beständen nicht zum Vollscan pro
   Galerie-Seite werden. Auswahl- und Direktabrufpfade separat verifizieren.
4. Vor höheren Grenzwerten **Backup und Restore** mit einem vollständigen
   unabhängigen synthetischen 10.000-Medien-Bestand prüfen (Originale,
   Upload-/Rechtsnachweise, Varianten, Quellen, DB, Konfiguration). Der
   aktuelle ZIP-Pfad hat Sicherheitsbudgets von 50.000 Einträgen, 8 GiB
   Archivgröße und 16 GiB entpackter Größe. Bereits 20.000 native Uploads
   haben mindestens ca. 60.000 Verzeichnis-/Original-/Metadaten-Einträge,
   noch ohne Rechtsnachweise oder Varianten. Keine stillschweigende
   Änderung dieser Budgets; bei Bedarf erst segmentierte, hashgebundene
   Sicherungen und vollständige Restore-Abnahme entwickeln.
5. Erst nach echter Abnahme einen expliziten geschützten Website-Parameter
   für z. B. 10.000 Medien anbieten (Default 5.000; harte geprüfte Obergrenze,
   kein globaler Schalter). Tatsächliche PHP-/SQLite-/RAM-/Speicher- und
   Backup-Fähigkeiten der gewählten Web- und CLI-Umgebung nachweisen.
   Die bestehende serialized Aufnahmeprüfung bleibt maßgeblich; eine
   Option darf nicht automatisch aktiviert werden. Messung bei minimalen
   und großen zulässigen Metadaten, parallelen Uploads, Rechtewiderruf und
   Wiederherstellung; bei fehlender Host-Abnahme weiterhin 5.000.

Hier wird die Grenze bewusst nicht erhöht. Die vorherige Aufnahmeprüfung
ist ressourcenschonender und konkurrierende Grenzüberschreitungen werden
verhindert; bestehende Funktionen und gespeicherte Nachweise bleiben erhalten.
