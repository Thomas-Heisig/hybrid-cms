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
