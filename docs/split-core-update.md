# Sicheres Update des neutralen Split-CMS-Kerns

`tools/split-core-update.py` ist der programmbezogene CLI-Updatepfad für
bereits eingerichtete Split-Instanzen. Er ersetzt weder die erste Migration
von 10-prozent.org noch den Inhaltsabgleich. Python >= 3.10, Git und PHP >= 8.3
für die Syntaxprüfung müssen am Betreiberrechner vorhanden sein.

Die einzige feste Upstream-Quelle ist das öffentliche Repository
`https://github.com/Thomas-Heisig/hybrid-cms`, Branch `refs/heads/main`.
Es werden keine Git-Zugangsdaten benötigt. Jede Prüfung lädt Main in ein
neues temporäres Bare-Repository, prüft die Commit-Abstammung und Git-Objekte,
vergleicht alle tatsächlich vorhandenen neutralen Programmdateien mit dem
installierten Core-Commit und prüft das SQLite-Schema und dessen Integrität.
Standortbezogene Adapter müssen im bestehenden `core-adapters.json` ausdrücklich
klassifiziert sein; neue Core-Pfade dürfen sie nicht überlagern. Jede
Schemaänderung erfordert einen getrennten Migrationsweg. Änderungen an bestehenden
Theme-Standards, wegfallende Optionen/Auswahlen oder öffentliche PHP-Einstiege
werden ebenfalls blockiert und benötigen eine getrennte Gestaltungsprüfung.

## Regelmäßige automatische Prüfung und expliziter Updateablauf

Optional ist ein [automatischer Betreiberablauf mit separat gepinntem Release, vollständigem verifiziertem Backup, hostseitiger Wartung und Rücknahme](split-core-autoupdate.md) verfügbar. Die manuellen Befehle bleiben erhalten.


Auf dem Betreiberrechner aus einem vertrauenswürdigen Hybrid-CMS-Checkout:

```sh
python tools/split-core-update.py check /PFAD/ZUR/SPLIT-INSTANZ
python tools/split-core-update.py stage /PFAD/ZUR/SPLIT-INSTANZ --bundle /PRIVAT/NEUES-UPDATE-VERZEICHNIS
```

`check` ist rein lesend und kann regelmäßig über einen ausdrücklich eingerichteten
Scheduler ausgeführt werden. Er meldet `current`, `update-available` oder
`blocked`. `stage` erzeugt ausschließlich außerhalb der Instanz ein neues privates
Programm-Bundle mit exakten Vorfassungen, neuen Dateien, Dateihashes, Pin und
Planfingerprint. Alle geänderten PHP-Dateien werden syntaktisch geprüft, aber
nicht ausgeführt. Änderungen am installierten Programm, zusätzliche unbekannte
Dateien, Site-Adapterkonflikte, falsche Herkunft, inkompatible Schemata und
manipulierte Bundles stoppen die Übernahme. Das Bundle muss in einem
zugriffsbeschränkten privaten Verzeichnis liegen; es enthält keine Inhalte,
Medienbibliotheken, Datenbanken, Zugänge oder Standortkonfiguration.


### Standorteigene aktive Anwendungen und historische Einstiege

Eine bestehende Anwendung, ein Rechner oder eine historische Weiterleitungsdatei
ist kein stillgelegter Adapter und gehört nicht in eine Core-Distribution. Der
Betreiber kann solche **bereits bestehenden, separat geprüften** Dateien im
standortgebundenen `private/config/site-owned-program.json` attestieren.
Dies ist eine private Update-Schutzliste, kein Programm-Installationsformat,
keine Freigabe zur Ausführung und keine Option zum Überschreiben des Core. Das
natürliche Beispiel verwendet nur den SHA-256 der vorhandenen Datei:

```json
{"schema":1,"site_id":"beispiel","files":[
  {"path":"public/rechner.php","kind":"application-entry","sha256":"<64 Kleinbuchstaben-Hexzeichen>"},
  {"path":"public/2025/01/01/beitrag/index.php","kind":"legacy-entry","sha256":"<64 Kleinbuchstaben-Hexzeichen>"}
]}
```

Das Manifest muss privat sein (Unix-Modus 0600) und exakt zur lokalen `site.json` passen. Jeder eigene PHP-Einstieg
im Webroot muss bereits in der privaten `application-routes.json` als Adapter mit
identischer Route und SHA-256 registriert sein. Projektdateien unter
`public/projekte/<id>/` oder `projects/<id>/app/` müssen zu einer bestehenden
lokalen Projektfreigabe in `project-deployments.json` gehören; externe Projekte
sind keine lokale Freigabe. Zulässig sind außerdem explizite historische
`public/JJJJ/MM/TT/slug/index.php` bzw. `public/slug/index.php`-Einstiege,
öffentliche statische Anwendungsdateien unter `public/assets/` und eng begrenzter
Anwendungscode außerhalb des Webroots (`site-app/`, `projects/<id>/app/`). Keine
Globs, symbolischen oder harten Links, Verzeichniseinträge, privaten Datenpfade,
versteckten Dateien oder Webserver-Konfigurationen. Maximal 2.000 Dateien und
512 KiB Manifest; für einzelne Dateien gelten die bestehenden Größenlimits.

Die Liste nach einer eigenen Programmprüfung und unter Betreiberkontrolle
bereitstellen, nicht automatisch aus unbekannten Dateien erzeugen. Das Werkzeug
bindet Manifest, standorteigene Dateihashes, Dateimodi und verwendete private
Registrierungen an den Planfingerprint, ohne deren Rohdaten zu exportieren. Alte
wie neue neutrale Core-Pfade dürfen mit keinem dieser Pfade kollidieren, auch
nicht bei unterschiedlicher Groß-/Kleinschreibung. Unklassifizierte öffentliche
Zusatzdateien, falsche Standort- oder Registrierungsbindung und auch nachträgliche
Abweichungen blockieren Prüfung, Aktivierung und Rücknahme. Das Bundle enthält
keine Anwendungsdateien; sie werden nie ausgeführt, ersetzt oder entfernt.
Das vollständige, verschlüsselte Instanz-Backup einschließlich der separaten
Anwendungsdaten vor Aktivierung bleibt obligatorisch. Standortänderungen werden
getrennt geprüft und mit neuem Manifest/Plan bestätigt. Bestehende Instanzen ohne
Manifest und ihre bisherigen Adapterregeln bleiben unverändert streng.

### Ausdrücklicher Betreiberpfad für ausschließlich CRLF-Abweichungen

Der Standard bleibt bytegenau und verweigert bereits eine reine CRLF-Abweichung.
Nur beim manuellen `check` oder `stage` kann der Betreiber die Ausnahme
`--allow-crlf-normalization` ausdrücklich einschalten. Sie gilt ausschließlich
für verwaltete UTF-8-Dateien in `core/` und `public/` mit den Endungen PHP,
JSON, SQL, CSS und JS. Jedes abweichende Original muss nach Ersetzen von
CRLF durch LF **exakt** dem unabhängig geprüften Git-Blob des alten Pins
entsprechen; binäre Steuerzeichen, ungültiges UTF-8, einzelne CR,
inhaltliche Abweichungen, fremde Pfade, Standortadapter und neutrale
Werkzeuge werden dadurch nicht akzeptiert. Auch Dateien mit unverändertem
Zielblob werden dann in den Plan aufgenommen, um den exakten Zielstand zu
installieren. Plan und Ergebnis benennen alle betroffenen Pfade; der
Planfingerprint umfasst die Rohdaten-Hashes und den geprüften alten
kanonischen Git-Nachweis. Das private Bundle enthält die tatsächlichen
Rohbytes für eine bytegenaue Rücknahme, nicht nur den normalisierten
Git-Stand. Eine zwischenzeitliche Änderung, selbst zwischen LF und CRLF,
stoppt Staging-Verifikation, Aktivierung oder Rücknahme.

Falls die Instanz exakt die beiden zusätzlich fest definierten Hostkontrollen
enthält, können diese einzeln mit
`--preserve-host-control core/.htaccess` und/oder
`--preserve-host-control core/deployment-access-probe.txt` ausdrücklich
geschützt werden. Ihre Existenz und tatsächlichen Rohdatenhashes werden
gebunden und erneut geprüft. Sie gelangen niemals in das Programmbundle
und werden nicht geändert. Andere Zusatzdateien, ausgelassene vorhandene
Hostkontrollen, doppelte oder fehlende Angaben und Kollisionen stoppen
die Prüfung; keine Globs oder frei wählbare Ausnahmen sind zulässig.

Der optionale `--target-commit` erlaubt bei manuellem `check`/`stage`
eine exakte, vollständige 40-stellige Commit-ID innerhalb des frisch
aufgelösten und verifizierten festen öffentlichen Main-Verlaufs. Auch
dabei muss der installierte Core-Pin Vorfahr des Ziels bleiben. Ohne diese
Angabe gilt unverändert Main. Das erlaubt den Einsatz neuer Betreiberwerkzeuge
für einen separat freigegebenen älteren Programmstand. Beispiel (die
Platzhalter durch den unabhängig freigegebenen Commit und private Pfade ersetzen):

```sh
python tools/split-core-update.py check /PFAD/ZUR/SPLIT-INSTANZ \
  --allow-crlf-normalization --target-commit <EXAKTE-COMMIT-SHA>
python tools/split-core-update.py stage /PFAD/ZUR/SPLIT-INSTANZ \
  --bundle /PRIVAT/NEUES-UPDATE-VERZEICHNIS \
  --allow-crlf-normalization --target-commit <EXAKTE-COMMIT-SHA>
```

Explizit benötigte Hostkontroll-Optionen müssen in beiden Aufrufen identisch
angegeben werden. `verify-stage`, `activate` und `rollback` verwenden
ausschließlich den bereits bestätigten, exakt gebundenen Plan; die
Ausnahmeoptionen sind dort unzulässig. Der automatische Update- und
Monitoringpfad bleibt streng bytegenau und akzeptiert keine dieser
manuellen Optionen. Sicherung, gestoppte Schreibzugriffe,
Staging-Verifikation sowie Health- und Rücknahmeprüfung bleiben obligatorisch.

**Vor einer tatsächlichen Aktivierung:** Die gesamte Installation privat sichern
und das Update in einer getrennten Testkopie prüfen. Alle Webzugriffe, Worker und
anderen Schreibzugriffe vollständig stoppen. Der explizite Schalter bestätigt
diese vom Betreiber durchgeführte Wartung; er stoppt den Webserver nicht selbst.
Den zum geprüften Bundle angezeigten Fingerprint verwenden:

```sh
python tools/split-core-update.py activate /PFAD/ZUR/SPLIT-INSTANZ --bundle /PRIVAT/NEUES-UPDATE-VERZEICHNIS --expected-plan FINGERPRINT --confirm-stopped
```

Die geänderten neutralen Dateien werden einzeln atomar aktiviert. Bei Installationen mit `split-program-manifest.json` folgen zuerst die streng erlaubten neutralen Werkzeuge und Programmdateien, dann das exakt neu erzeugte Programmanifest und zuletzt das Release-Manifest mit dem neuen Core-Commit. Alte Dateien bleiben im
Bundle für die Rücknahme. Bei einem Schreibfehler wird die tatsächliche Dateilage
geprüft und automatisch der frühere Programmstand wiederhergestellt, soweit kein
externer Konflikt vorliegt. Ein unterbrochener Prozess lässt einen privaten
Marker zurück, über den die Rücknahme erneut möglich ist. Ein Installationslock
verhindert konkurrierende Updater; der Dienst muss während der gesamten Aktion
weiterhin gestoppt bleiben. Nach Aktivierung die Site mit funktionalen Tests,
Anmeldung, Design, Beiträgen, Medien und dem öffentlichen Gesundheitsendpunkt
prüfen, bevor der Dienst wieder freigegeben wird.

```sh
python tools/split-core-update.py rollback /PFAD/ZUR/SPLIT-INSTANZ --bundle /PRIVAT/NEUES-UPDATE-VERZEICHNIS --expected-plan FINGERPRINT --confirm-stopped
```

Die Rücknahme prüft den Zustand erneut und setzt ausschließlich die neutralen
Programmdateien und den alten Commit-Pin zurück. Abweichungen außerhalb des
Plans werden nie überschrieben. Andere Bundles und weitere Core-Updates bleiben
getrennt. `content-data`, Standort-Designs, `private/config`, Datenbanken,
Upload-Bestand und `contentDataVersion` werden nicht verändert. Nur eine private
Updater-Sperrdatei wird in `private/state` angelegt. Ist das bei einer Erstinstallation erstellte `split-program-manifest.json` vorhanden, wird sein vollständiger Pin mit den öffentlichen Git-Objekten verglichen und bei Update oder Rücknahme synchron zum Release-Manifest geschrieben. Ein durch den früheren Updater zurückgelassener älterer, aber exakt verifizierbarer Pin wird nur repariert, wenn die tatsächlich vorhandenen neutralen Werkzeuge ebenfalls einem der beiden gültigen Pins entsprechen. Unbekannte oder veränderte Dateien blockieren. Ausschließlich die im Distributionsbuilder fest erlaubten neutralen Werkzeuge unter `tools/` werden in diesem Fall verwaltet; projektspezifische Werkzeuge bleiben unberührt. Ältere Instanzen ohne dieses zusätzliche Manifest behalten ihren begrenzten Core/Public-Updatepfad und erhalten keine ungeprüfte Werkzeugübernahme.

Dieser CLI-Pfad aktiviert **kein** Hosting-Deployment und keinen Browser-Worker.
Er bietet die überprüfbare Grundlage für einen späteren Klick-Update-Auftrag mit
hostseitigem Wartungsdienst; ein Webrequest darf die Wartung nicht vortäuschen.
Keine Installationsroutine führt eine Datenmigration oder ein Inhaltsupdate
im Hintergrund aus.

Offline-Abnahmetest:

```sh
python tests/split-core-update.py
```

Der Test erstellt nur synthetische Git-Objekte und eine temporäre Split-Instanz;
vorhandene Projekte bleiben unberührt. Er prüft Fingerprints, lokale
Abweichungen, manipulierte Staging-Dateien, Hinzufügen/Entfernen neutraler Dateien,
Rollback, unterbrochene Aktivierung, automatisches Recovery, Adapterkonflikte,
Schemaänderung, unveränderte Standort-/Datenbankhashes, exakte Programmanifest- und Werkzeugupdates einschließlich Stale-Pin-Reparatur sowie unveränderte projektspezifische Werkzeuge.

Fuer geplante, rein lesende Pruefung mehrerer getrennter Installationen siehe [Multi-Site-Monitor und Ausrollabnahme](split-core-monitor.md).

## Reproduzierbare Release-Abnahme (optional, ohne PHP-Hosting)

Der folgende **reine Programmtest** baut denselben unveränderlichen Commit
zweimal in verschiedenen temporären Verzeichnissen und vergleicht den exakten
Datei- und Verzeichnisumfang, Dateigrößen und SHA-256-Hashes. Er benötigt
Python und Git, aber weder eine laufende PHP-Website noch eine Datenbank:

```sh
python tools/verify-split-release.py --ref HEAD
```

Die JSON-Ausgabe enthält `source_commit`, `distribution_sha256` (Hash des
sortierten Dateikatalogs), `distribution_files` und `status`. Sie ist kein
Nachweis für die Laufzeitfunktion einer produktiven Installation. Die beiden
neutralen Builds enthalten keine Projekt- oder Nutzerdaten. Manifestdateien
werden plattformübergreifend mit UTF-8 und LF geschrieben. Auch ein bereits
gebautes, **noch nicht initialisiertes** neutrales Release kann unabhängig gegen
diese Git-Quelle verglichen werden:

```sh
python tools/verify-split-release.py --ref FESTER_CORE_COMMIT --candidate /NEUE/NEUTRALE/INSTANZ
python tools/verify-split-release.py --ref FESTER_CORE_COMMIT --project /PROJEKT-CHECKOUT --project-ref FESTER_PROJEKT_COMMIT --package-candidate /PRIVAT/PROGRAMM.zip
```

Bei Demo-Builds zusätzlich `--demo` angeben. Der zweite Befehl überprüft auch
Core-Parität und die bytegenaue Reproduzierbarkeit des Programm-ZIP innerhalb
derselben Python-/zlib-Toolchain. Ein vorhandenes ZIP wird nicht entpackt oder
verändert; es wird mit der neu aus Git erzeugten Datei verglichen. Eine andere
Komprimierungsbibliothek kann trotz identischer Nutzdaten andere Archivbytes
liefern. Die vorhandene Release- und Adapterprüfung bleibt maßgeblich;
Reproduzierbarkeit ist keine Signatur, kein Vertrauensanker für fremde Repos und
kein Ersatz für Funktionstests. Der CI-Lauf prüft den neutralen Release-Build
zusätzlich zu den bestehenden PHP-, HTTP- und Regressionstests.

Die Programm-ZIP-Erstellung gibt den vorgesehenen Ausgabepfad erst nach
vollständiger Archivprüfung frei. Unter POSIX geschieht dies durch einen
exklusiven Hardlink auf demselben lokalen Dateisystem, unter Windows durch
Umbenennen ohne Überschreiben. Ein Dateisystem ohne diese Fähigkeit wird
abgewiesen; in diesem Fall ein lokales unterstütztes Ziel verwenden. Staging-
Bundles entstehen ebenfalls zuerst in einem privaten temporären
Nachbarverzeichnis, werden vollständig gegen ihren Plan geprüft und erst danach
als neues Bundle freigegeben. Kein halbfertiges Bundle wird als fertig gemeldet.
Der private Elternordner muss unter exklusiver Kontrolle des Betreibers stehen.

Ein zusätzlicher **rein lesender** Prüfschritt vor der Wartung ist möglich:

```sh
python tools/split-core-update.py verify-stage /PFAD/ZUR/SPLIT-INSTANZ --bundle /PRIVAT/NEUES-UPDATE-VERZEICHNIS --expected-plan FINGERPRINT
```

Er kontrolliert den bestätigten Fingerprint, alle exakten Vor-/Nach-Dateien im
Bundle einschließlich unerwarteter Dateien oder Verknüpfungen, Adapter und
bestehende Programmlage sowie die Datenbankschema-Integrität erneut. Er erlaubt
keinen Ersatz der produktiven Daten, startet bzw. stoppt keine Dienste und
verändert weder Bundle noch Site. Eine Abweichung blockiert die Aktivierung;
`activate` prüft den Zustand ohnehin unter dem Installationslock erneut. Nach
der Aktivierung muss der Betreiber den tatsächlichen Web-/PHP-Betrieb separat
abnehmen. Für eine gemeinsame atomare Umschaltung eines laufenden dynamischen
Webroots wäre ein hostseitiger, getesteter Wartungsdienst nötig; hier bleibt
bewusst der bisherige gestoppte, rücksetzbare Updatepfad erhalten.

### Vorhandene öffentliche Hostrichtlinie separat unverändert halten

Für bereits manuell geschützte Staging-Instanzen kann eine geprüfte
`public/.htaccess` absichtlich vom neutralen Programm abweichen. Nach
separater Betreiberprüfung und Sicherung kann `check`/`stage` die Option
`--preserve-public-host-policy <bestätigter-64-stelliger-SHA-256>` erhalten.
Nur dieser exakt benannte Pfad wird akzeptiert, und nur wenn der neutrale
Git-Blob für `public/.htaccess` vom bisherigen Pin zum ausgewählten Ziel
**bytegleich** ist. Abweichende oder fehlende Rohbytes, ein falscher Hash,
Änderungen in der neutralen Richtlinie oder weitere unbekannte Dateien
blockieren weiterhin. Die normale automatische Prüfung bleibt strikt.

Die Richtlinie bleibt in allen Phasen auf dem Host: Sie wird weder in das
Bundle übernommen noch überschrieben, normalisiert oder gelöscht. Die
kanonische Programmbescheinigung enthält weiterhin den neutralen Git-Blob,
nicht die lokale Richtlinie. `verify-stage`, Aktivierung und Rücknahme
verlangen stets den gespeicherten Rohhash, auch bei unverändertem Ziel.
Hostrichtlinien außerhalb des Core/Webroot-Programmbaums bleiben separat zu
sichern und zu prüfen. Vor Wiederfreigabe sind Sperre, Login, öffentliche
Routen und privater Verzeichnisschutz am tatsächlichen Host zu verifizieren.
Diese ausdrückliche Ausnahme ersetzt weder Sicherheitsprüfung noch Wartung
und ist **keine** automatische Freigabe einer Website.
