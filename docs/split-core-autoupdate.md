# Optionales automatisches Core-Update (P0)

Das Betreiberwerkzeug `tools/split-core-autoupdate.py` verbindet die vorhandene sichere Split-Core-Updateprüfung, das vollständige private Backup und den Wiederanlauf. Es läuft als ausdrücklicher Auftrag außerhalb der Website, nicht im öffentlichen PHP-Prozess. **Standard bleibt Prüfen.** Jede Installation, ihr Content, ihre Medien, ihr aktives Theme, ihre privaten Konfigurationen, Benutzer, E-Mail, MCP und Datenbanken bleiben voneinander getrennt.

## Voraussetzungen und Einrichtung

Python 3.10+, Git, PHP 8.3+ am Betreiberrechner, ausreichend Platz für das vollständige Backup und Programm-Rollback, eine private verschlüsselte Ablage außerhalb **aller** Document Roots sowie ein tatsächlich funktionierender hostseitiger Wartungsadapter. Die Ablage und Adapterrechte müssen vom Betreiber bestätigt werden; das Werkzeug kann den Verschlüsselungszustand und alle fremden Hostprozesse nicht selbst beweisen. Keine Zugangsdaten in der JSON-Konfiguration oder in Git. Unter POSIX Verzeichnis 0700, Konfiguration/Adapter 0600; unter Windows die ausschließlich berechtigte Betreiber-ACL selbst prüfen.

Der folgende Beispiel-Auftrag ist bewusst **nur lesend**. Ein separates privates Verzeichnis je Instanz verwenden (auch wenn zwei Websites auf demselben Host liegen).

```json
{
  "schema": 1,
  "site": "test-instanz",
  "root": "/srv/hybrid-test",
  "mode": "check",
  "approved": null,
  "hook": null,
  "encrypted_private_storage": false
}
```

```sh
python tools/split-core-autoupdate.py /privat/test-instanz/site.json
```

Der Befehl eignet sich unverändert für Cron oder geplante Windows-Aufgaben. Er holt nur den fest vorgegebenen öffentlichen Main (TLS, Git-Objektprüfung, Abstammung), vergleicht den installierten Pin und prüft Bestand, Schema und Adapter. Er schreibt keinen Website-Inhalt und ändert keinen Core. Der private `status.json` enthält nur Standortkennung, Zeitpunkt, Status und Commit-IDs. Kein automatischer Wechsel auf einen neuen Main-Commit.

### Freigegebene Release-Version vorbereiten

In einem unabhängig vertrauenswürdig geprüften, öffentlichen Hybrid-CMS-Checkout zuerst die gewünschte Release-Commit-ID und das reproduzierbare Programmanifest ermitteln:

```sh
python tools/verify-split-release.py --ref <GEPRUEFTER-COMMIT>
python tools/build-split-distribution.py /privat/neues-neutrales-release --ref <GEPRUEFTER-COMMIT>
```

Aus **diesem unabhängigen Build** den SHA-256 der Datei `split-program-manifest.json` ermitteln (Linux `sha256sum`, Windows PowerShell `Get-FileHash -Algorithm SHA256`). Nicht den Hash einer vom Updater heruntergeladenen unbekannten Datei als eigene Vertrauensgrundlage verwenden. Das geprüfte Ziel muss im festen öffentlichen Main enthalten sein; der installierte Stand muss ein Vorfahr sein. Diese erste Stufe ist automatisiert **für einen ausdrücklich zugelassenen Release**, kein blindes Nachziehen beliebiger Main-Stände. Ein automatisches signiertes Release-Verzeichnis für eine dauerhaft vertrauensgeprüfte Release-Linie ist eine spätere Erweiterung.

In derselben privaten Konfiguration `mode` auf `stage` setzen, `approved` durch ein Objekt mit `commit` (volle Git-SHA-1-Commit-ID) und `manifest_sha256` (exakter unabhängiger SHA-256) ersetzen. `hook` bleibt `null`. Der geplante Befehl erzeugt ein privates, versionsgebundenes Bundle einschließlich geänderter alter/neuer Programmbytes, Planfingerprint, PHP-Syntaxprüfung und vollständigem Programmvergleich. Vorhandene Staging-Dateien werden bei Wiederverwendung erneut gegen einen aus dem verifizierten Git-Bestand berechneten Plan geprüft. Eine manipulierte Datei mit neu berechnetem lokalem Fingerprint reicht nicht für eine Freigabe. Staging verändert die Website nicht.

### Automatische Übernahme nach geprüfter Host-Einrichtung

Erst einen **eigenen, vom Betreiber installierten und überprüften** Python-Wartungsadapter für den konkreten Host erstellen. Der Adapter liegt im privaten Betreiberverzeichnis neben der Konfiguration, nie im Webroot oder in einer redaktionell beschreibbaren Datei; SHA-256 wird unabhängig geprüft und konfiguriert. In `mode: "apply"` muss der Betreiber `encrypted_private_storage: true` ausdrücklich setzen und `hook` mit `file: "host-maintenance.py"` sowie `sha256: "<64 Hexzeichen>"` festlegen. Diese Werte sind keine funktionsfähigen Standardplatzhalter. Ohne passenden Adapter und tatsächliche Host-Freigabe gibt es **keinen** automatischen Produktivwechsel.

Adapteraufruf: `python -I host-maintenance.py ACTION SITE ABSOLUTE_ROOT EXPECTED_COMMIT`. Der Updater verwendet keine frei zusammengesetzten Shell-Befehle, keine Web-Input-Programme, keine externe Plugins- oder Core-Datei als Hook. Nur der bereits geprüfte lokale Adapter darf die notwendigen Hostaktionen ausführen.

| Aktion | Verpflichtende Wirkung und Prüfkriterium |
|---|---|
| `protected-storage` | Tatsächliche private, verschlüsselte, ausreichend große Ablage für das vollständige Backup bestätigen. |
| `stop` | Site für öffentliche/administrative Requests schließen, Worker/Schreiber stoppen und laufende Requests abwarten. Idempotent. Nur die konfigurierte Site betreffen. |
| `stopped` | Unabhängig prüfen, dass keine PHP- oder Hintergrundprozesse mehr auf die Installation schreiben/zugreifen. HTTP 503 allein beweist das nicht. |
| `start` | Neue oder alte Anwendung ausschließlich hinter geschlossener öffentlicher Sperre zur kontrollierten Prüfung starten. Kein öffentlicher Zugriff, keine normalen Worker. |
| `healthy` | Tatsächliche private Laufzeitprüfung: erwarteter Commit, PHP-Anwendung, korrekter Site-Name/-Schlüssel, erwartete Start- und Detailmarker, Datenbank-/Medienzugriff und zentrale Adminfunktion. Ein reines HTTP 200 ist unzureichend. |
| `open` | Erst nach erfolgreichem Gesundheitscheck die Site und zugehörige Worker wieder freigeben. |

Erfolg jeweils nur bei Exit 0 **und** exakter JSON-Quittung `{"ok":true,"site":"test-instanz","action":"stopped","commit":"<erwarteter-commit>"}`. Der Updater prüft jedes Mal den Adapterhash; fehlgeschlagene oder abgelaufene Aufrufe sperren die Weiterführung. Ein Adapter, der lediglich Erfolg meldet ohne die jeweilige Wirkung unabhängig zu prüfen, ist **nicht zulässig**. Die automatisierte Testumgebung simuliert den Host-Wartungsdienst; die tatsächliche Abnahme des konkreten Hostadapters bleibt notwendig. Auf Shared Hosting ohne nachweisbare Stopp-/Start-/Wartungskontrolle bei check/stage bleiben; kontrollierter Offline-FTP-Wechsel durch Betreiber oder separater Hostdienst.

## Transaktion und Rücknahme

1. Unabhängige Commit- und Manifestprüfung, vollständige Programmintegrität, Schema-/Theme-/Adapterkompatibilität und PHP-Lint im privaten Staging.
2. Journal mit Standort, Ausgangs-/Zielcommit, exaktem Plan und Hook-Pin vor jeglicher Hostaktion.
3. Private Verschlüsselung, kontrollierter Stopp, erneute Integritätsprüfung. **Vollständiges** Backup über die bestehende CLI, byteweiser SHA-256-/Größenvergleich mit der gestoppten Instanz; eine unvollständige Kopie blockiert die Aktivierung.
4. Nochmals Stopp, Staging und alte Programmdateien prüfen. Neutrale Dateien einzeln atomar ersetzen, Manifest zuletzt, danach jede Programmdatei gegen SHA-256 prüfen.
5. Restriktiver Start, echter Gesundheitscheck, erst danach Freigabe. Fehler ab Stopp: erneut kontrolliert stoppen; ausschließlich frühere Programmbytes aus dem Bundle zurückspielen und verifizieren; alten Core prüfen und erst dann freigeben. Inhaltsänderungen oder Datenbankstände werden niemals automatisch aus dem Backup zurückgesetzt.
6. Bei unklarer Rücknahme bleibt `rollback-required`; Stopp wird versucht und nur als bestätigt gemeldet, wenn die Hostquittung vorliegt. Keine vorgetäuschte Wiederherstellung.
7. Bei Prozessabbruch erkennt der nächste Aufruf das persistente Journal und versucht zuerst sichere Rücknahme ohne Netzwerkzugriff. Konfiguration/zugelassener Commit/Adapterhash bleiben dafür identisch. Keine Wiederholung eines zurückgerollten Releases und keine neue Aktivierung bei offenem älteren Journal. Alte Bundles/Sicherungen bleiben bis zur bewusst festgelegten privaten Aufbewahrungsregel bestehen.

Kein Update von Inhaltspaketen, schemaändernden Migrationen, unbekannten Site-Adaptern oder lokal modifizierten Core-Dateien über diesen Weg. Der Betreiber muss solche Fälle getrennt prüfen.

## Nachweis

```sh
python tests/split-core-autoupdate.py
python tests/split-core-update.py
python tests/split-core-monitor.py
```

Synthetische Git- und Site-Fixtures nutzen echte PHP-Sicherungs-/Vergleichswerkzeuge, Git-Blobprüfung, Dateisicherung und Wiederherstellung. Es werden ein erfolgreicher Wechsel, ein fehlerhafter neuer Gesundheitscheck, unvollständiger/abgelehnter Backup-Schritt, manipuliertes Staging, falscher Hash, manipuliertes Hostskript, unbekannte lokale Änderungen, unterbrochene Aktivierung und unveränderte private Daten getestet. Der CI-Test läuft zusätzlich unter Windows/Linux; **keine konkrete produktive Instanz wird dadurch automatisch für Updates freigegeben.**


Ein vollständiger zusätzlicher Rehearsal mit tatsächlich gebautem neutralem Core, echten SQLite-Datenbanken und HTTP-Server auf einem kurzlebigen Loopback-Port kann mit zwei lokal verfügbaren, unveränderlichen Commit-IDs reproduziert werden:

```sh
python tests/split-core-rehearsal.py --from d8d212b4c08d245a47cf2ad273f53f220cb49477 --to b34299b6729c3d4e4893a62823b112f28539a421
```

Dieser Rehearsal bestand am 29.12.2026 unter Linux/PHP 8.4: voller Core-Wechsel mit HTTP-Health, Startseite und Login; absichtlich nach der echten HTTP-Prüfung ausgelöster Fehler; Rücknahme und erneuter erfolgreicher HTTP-Test der alten Fassung. Vollständiges Backup und synthetische private Testdaten überprüft. Die Host-Gate-Steuerung ist in diesem Rehearsal isoliert, kein Nachweis einer tatsächlichen Shared-Hosting-Wartungsfunktion.
