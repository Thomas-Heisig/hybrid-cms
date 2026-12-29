# Optionale Hintergrundaufträge (Split-CMS)

Das CMS bietet eine lokale, pro Installation getrennte Auftragswarteschlange für
fest implementierte Wartungsprüfungen. Der normale Webbetrieb benötigt sie
nicht. Sie ist standardmäßig **nicht eingerichtet / deaktiviert**, und weder
öffentliche Anfragen noch ein lesender Status legen ihre Datenbank an.

## Benutzung und Betrieb

**Website prüfen → Hintergrundaufträge** öffnet die Admin-Verwaltung. Nur die
Rolle `admin` kann die Warteschlange ausdrücklich aktivieren, pausieren, Prüfungen
einplanen, einen wartenden Auftrag abbrechen oder einen fehlgeschlagenen Auftrag
gezielt erneut einplanen. Alle Änderungen sind POST- und CSRF-geschützt; die
Auftragskennung und erwartete Versuchsnummer verhindern veraltete Änderungen.
Ein Admin kann einen einzelnen bereits abgeschlossenen Auftrag samt
Versuchsverlauf nach ausdrücklicher Bestätigung bereinigen. Die Verwaltung
enthält keine Möglichkeit, Befehle, URLs, Skripte oder eigene Job-Parameter
anzugeben. Redaktion und Gäste besitzen keinen Zugriff.

Ein Auftrag wird nicht durch einen Webrequest ausgeführt. Der Betreiber startet
im Verzeichnis seiner eingerichteten PHP-Installation auf der Konsole:

```sh
php core/bin/background-worker.php --status
php core/bin/background-worker.php
php core/bin/background-worker.php --limit=3 --seconds=45
```

Standard: ein Auftrag, 45 Sekunden kooperatives Budget. Zulässig sind höchstens
fünf Aufträge und 10–60 Sekunden je Aufruf. Der Worker beendet sich; es gibt
keinen automatisch gestarteten Daemon oder Cron-Eintrag, keine systemweiten
Änderungen und keine Mindestanforderung an Cron oder PHP-`proc_open` für den
normalen CMS-Betrieb. Falls auf dem Hosting keine CLI/Scheduler-Funktion
verfügbar ist, können auf einer autorisierten lokalen Installation Prüfungen
ausgeführt werden; ihre Ergebnisse gelten dann nur für diesen Standort. Ein
optionaler Betreiber-Scheduler kann das CLI in passenden Zeitabständen starten.
Falls der Betreiber einen harten Wall-Clock-Abbruch für langsame Datenträger
oder blockierte I/O verlangt, muss der Scheduler zusätzlich sein eigenes
Prozess-Timeout setzen. Der Worker prüft sein Zeitbudget zwischen Abfragen und
Dateileseabschnitten, ein SQLite-`quick_check`/OS-Aufruf ist nicht unterbrechbar.

`--status` liest Status, Zähler und letzten Worker-Aufruf; keine Daten werden
initialisiert. Exit 0: laufende Prüfung erfolgreich beendet, leer oder pausiert;
Exit 1: ein oder mehrere Prüfaufträge fehlgeschlagen; Exit 2: ungültige
CLI-Option, Queue-/Instanzfehler. Ein Lauf kann unterschiedliche Prüfresultate
enthalten. Der JSON-Bericht nennt nur Auftragskennung, Typ, Versuch und einen
festen Ergebniscode. Lease-Geheimnisse oder Datenbankinhalte werden nie gemeldet.

## Begrenzte lokale Wartungsprüfungen

| Auftrag | Was genau geprüft wird |
|---|---|
| `runtime-capabilities` | PHP-CLI-Version ≥8.3 und die Kern-Erweiterungen `pdo_sqlite`, `mbstring`, `dom`, `fileinfo`, `gd`. Keine Aussage über die davon möglicherweise abweichende Web-PHP-Konfiguration. |
| `program-integrity` | Vorhandenes lokales `release-manifest.json` und `split-program-manifest.json` mit passendem Core-Pin; ausschließlich im Manifest beschriebene reguläre Programmpfade, Dateigrößen und SHA-256. Max. 4.000 Dateien, 16 MiB je Datei, 256 MiB Gesamtumfang. Keine fremden PHP-Dateien, Projektinhalte oder privaten Datenpfade. Fehlendes Manifest bleibt ein eigener Fehlerzustand; lokale Manifestdateien sind keine unabhängige kryptografische Signatur oder Git-Paritätsabnahme. Zusätzliche Dateien außerhalb des Manifests werden nicht geprüft. |
| `database-health` | `cms.sqlite` (Schema 1), `content.sqlite` (Schema 5) lesend öffnen und SQLite `quick_check(1)` ausführen. Datenbanken inkl. eventuell vorhandenem WAL bis 64 MiB je Datenbank; größere Datenbanken werden zur getrennten Prüfung gemeldet. Keine Reparatur, Migration, Inhalts- oder Kontenänderung. |

Die Worker-Funktionen greifen ausschließlich lokal auf die Instanz zu, verwenden
keine externen URLs und führen keine beliebigen Programme aus. Sie lesen nur
zugelassene reguläre Datei-/Datenbankpfade und speichern begrenzte numerische
Statuswerte und feste Ergebniskennungen. Eine Prüfung ist kein vollständiger
Sicherheitsaudit und ersetzt keine geprüfte Datensicherung, Release-Vorprüfung
oder Web-Funktionsabnahme. Ein künftiger optionaler Cache-Warmup-Auftrag muss
separat gegen die konkret installierte, zugelassene Cache-CLI geprüft werden;
kein ungeprüfter Befehlsstarter wurde integriert.

## Lease, Fehler, Wiederaufnahme

Die SQLite-Warteschlange beansprucht einen Auftrag transaktional (`BEGIN
IMMEDIATE`) und enthält eine zusätzliche eindeutige Sperrbedingung: pro Website
höchstens eine laufende Prüfung, pro Prüftyp höchstens ein wartender oder
laufender Auftrag. Jeder Versuch erhält einen zufälligen, internen Fencing-Token
und eine Lease von 180 Sekunden. Ein Ergebnis wird nur bei unverändertem
Versuch, passendem Token und noch gültiger Lease übernommen. Ein abgelaufener
Worker darf einen neu gestarteten Versuch nicht überschreiben. Ein unterbrochener
Auftrag erscheint im Dashboard unmittelbar als unterbrochen; der nächste
Worker-Claim oder ausdrücklich gestartete Retry schließt den abgelaufenen
Versuch als fehlgeschlagen ab. Es gibt keine automatische Endlosschleife oder
automatischen Retry. Je Auftrag sind höchstens insgesamt drei Versuche möglich.
Pausieren lässt wartende Aufträge unverändert stehen und blockiert neue Claims;
ein bereits laufender lesender Versuch kann innerhalb seiner Lease zu Ende
arbeiten. Abbrechen ist nur für noch nicht gestartete Aufträge möglich.

## Speicherung und Wartungsgrenzen

`private/state/background-jobs.sqlite` ist die einzige zusätzliche
Auftragsdatenbank. Sie trägt Schema 1 und eine feste Website-ID. Eine irrtümlich
kopierte Queue einer anderen Website oder unbekannte Schemafassung wird
abgewiesen; keine automatische Übernahme. Die Datei entsteht unter privater
Dateimaske (POSIX 0600; unter Windows Betreiber-ACL prüfen). Keine Symlinks,
Hardlinks oder umgeleiteten Programmpfade. Die SQLite-Auftragsakte speichert
Auftragstypen, technische Statuswerte, Versuchsnummern und UTC-Zeitpunkte,
Auftraggeber-ID und feste Prüfergebnisse, keine Passwortdaten, Inhaltstexte,
Besucherinformationen, externen URLs oder Konsolenausgaben. Maximal 500
Aufträge mit je drei Versuchen, 50 pro Verwaltungsseite. Die Queue ist Bestandteil
der privaten Instanzsicherung; sie gehört weder in Git noch in ein neutrales
Programm- oder statisches Web-Paket. Bei Sicherung/Wiederherstellung oder
Core-/Schema-Updates zusätzlich alle Worker/Scheduler wie die übrigen
Instanzzugriffe stoppen. Ein alter erneut sichtbarer Lease-Zustand bleibt
ablauffähig und kann anschließend vom Admin bewusst behandelt werden. Aktionen
der Administration erscheinen zusätzlich im privaten CMS-Auditprotokoll.

## Verifikation

In einer aus einem Git-Commit gebauten neutralen Testdistribution:

```sh
python3 tests/split-background-jobs.py
```

Der isolierte Test verwendet synthetische CMS-Konten, private Datenbanken,
Programmanifest und HTTP-Sitzungen. Er prüft Aktivierung, Rollen/CSRF,
Ergebnisprotokoll, echte PHP- und SQLite-Prüfungen, programmintegrität,
Pfadvalidierung, Pause/Abbruch, Versuchshistorie, Fehler/retry-Limit, Lease-Ablauf,
Fencing sowie unveränderte Datenbanken und Website-Konfiguration während der
Worker-Prüfung.
