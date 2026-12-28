# Regelmaessige Core-Pruefung fuer mehrere getrennte Split-CMS-Sites

## Betreiberseitiger Monitor (opt-in)

Der vorhandene Core-Updater ist kein Inhalts-Synchronisierer und setzt keine
Website ausser Betrieb. Der neue `tools/split-core-monitor.py` stellt eine
kleine, rein lesende, planbare Statusschnittstelle bereit. Er holt den einzig
zugelassenen oeffentlichen Hybrid-CMS-Upstream `refs/heads/main` einmal pro
Lauf und prueft jede Installation getrennt (einschliesslich installierter
Dateihashes, Schema, Adapter, Design-Vertraeglichkeit). Ein Fehler auf einer
Site verhindert nicht die Pruefung der anderen. SQLite kann bei einer laufenden WAL-Datenbank die normalen Lock-/SHM-Mechanismen verwenden; es werden keine Inhaltsdatensaetze geschrieben. Keine FTP-/Git-Kennwoerter,
kein Site-Login, keine privaten Dateien in GitHub, keine Ausfuehrung des
heruntergeladenen Codes. Der Monitor startet weder Staging noch Aktivierung.

Voraussetzungen: Python >=3.10, Git, ausreichender privater Temp-Speicher,
HTTPS-Zugriff auf GitHub und lesender Zugriff auf die laufenden Installationen.
Die Werkzeuge stammen aus einem separat bereitgestellten, geprueften,
auf eine konkrete Commit-ID festgelegten Hybrid-CMS-Checkout; nicht aus
einem automatisch nachgezogenen Skript und nicht aus einer Site-Upload-Datei.
Keine Admin-Webrequests fuer Subprozesse oder Wartungsfreigaben verwenden.

Ausserhalb **aller** Installationen und Webroots ein privates Betreiber-
Verzeichnis (Unix 0700, Konfiguration 0600; unter Windows passende restriktive
ACLs) anlegen; nicht in Git einchecken. Dateiname z.B. `sites.json`:

```json
{
  "schema": 1,
  "sites": {
    "10-prozent": "/srv/sites/10-prozent",
    "gandrikesarde": "/srv/sites/gandrikesarde",
    "thomas-heisig": "/srv/sites/thomas-heisig"
  }
}
```

Das sind Platzhalter, keine bestaetigten Serverpfade. Noch nicht migrierte
Sites erst nach erfolgreicher Split-Erstinstallation aufnehmen. Jeder
Installationsroot muss absolut, getrennt und nicht ueberlappend sein; keine
symbolischen Links/Junctions, keine frei konfigurierbare Upstream-Quelle.

Linux/Unix (beispielsweise ein Host-Cronjob alle 6 Stunden, versetzt zu
Backups/Deploys, explizit eingerichtet):

```cron
17 */6 * * * /usr/bin/python3 /opt/hybrid-operator/VERIFIZIERTER_COMMIT/tools/split-core-monitor.py /home/operator/private-updates/sites.json >/dev/null
```

Windows-Aufgabenplanung: Programm `python.exe` aus einer vertrauenswuerdigen
Installation; Argumente `C:\HybridOperator\VERIFIZIERTER_COMMIT\tools\split-core-monitor.py C:\PrivateUpdates\sites.json` (tatsaechliche Pfade
in Anfuehrungszeichen setzen). Eigener lesender Betreiber-Account, keine
Parallelausfuehrung. Unabhaengig vom Scheduler gibt es einen Monitor-Lock.
Auf Shared Hosting ohne Shell, Python, Git oder Cron ist kein eigener
Host-Monitor moeglich: eine getrennte, gepruefte lokale Kopie kann verglichen
werden, beweist aber **nicht** den tatsaechlichen Online-Stand. Ohne ausdruecklich
eingerichteten Zugriff bleiben Online-Pruefung und Aktivierung manuell.
Eine GitHub-gehostete CI hat keinen Zugriff auf die Live-Roots: bestehende
Workflow-Tests pruefen neutrale synthetische Installationen, nicht Produktions-
zustand. Ein privater selbst gehosteter Betreiber-Job ist optional, aber nie
an Pull-Request-Workflows oder untrusted Workflow-Eingaben koppeln; auf keinen
Fall private Site-Dateien hochladen oder Live-Verzeichnisse als Artifacts
veroeffentlichen.

## Statusschnittstelle, kein automatisches Browser-Update

Der Monitor ersetzt atomar `status.json` im privaten Betreiberverzeichnis
und gibt dasselbe JSON auf stdout aus. Beispiel:

```json
{
  "format": "hybrid-cms-split-monitor-v1",
  "checked_at": "2026-12-28T15:00:00+00:00",
  "finished_at": "2026-12-28T15:00:30+00:00",
  "source": "https://github.com/Thomas-Heisig/hybrid-cms",
  "ref": "refs/heads/main",
  "target_commit": "2222222222222222222222222222222222222222",
  "sites": {
    "10-prozent": {"status":"update-available","installed_commit":"1111111111111111111111111111111111111111","changed_files":5},
    "gandrikesarde":{"status":"blocked","code":"site-check-failed"}
  }
}
```

`0`: Pruefung abgeschlossen (current oder update-available); `2`: mindestens
ein blockierter Standort oder fataler Monitorfehler. Ein fehlender/alter
Status (z.B. aelter als sieben Stunden bei Sechs-Stunden-Plan) bedeutet
"unbekannt", nie "aktuell". Bei einem blockierten Standort ist der detaillierte
bestehende CLI-Befehl `split-core-update.py check SITE` lokal auszufuehren.
Die Statusdatei vermeidet bewusst private Pfade, Dateilisten und Fehlerdetails.
Ein Gateway fuer eine spaetere Adminanzeige darf nur den zu dieser Instanz
konfigurierten Status plus Zeitstempel lesen (authentifiziert, keine externen
Dateipfadparameter, private Quelle, Status strikt validieren, stale/fehlend als
unbekannt). Die vorhandene Split-Admin-Inhaltsupdate-Funktion ist kein
Core-Aktivierungsdienst. Dieser PR implementiert weder ein Web-Gateway noch
Ein-Klick-Aktivierung: kein PHP-Webrequest darf Shellzugriff oder erfolgreich
abgeschaltete Worker unterstellen. Unabhaengiges erneutes Staging bleibt
Pflicht, weil der Main-Pin und lokale Dateien sich seit einer Pruefung
veraendert haben koennen.

## Erst 10-Prozent.org, danach individuell weitere Sites

1. Erstmalige Migration separat; Quelle, Kern-Pin, Projekt-/Daten-Pin,
   Schema, Site-Adapter und Theme-Konfiguration dokumentieren. Private
   Sicherung (einschliesslich DB, Medien, Konfiguration) und Testkopie
   erstellen; keine fremden Site-Inhalte uebernehmen. Legacy- oder Nicht-Split-
   Installationen nicht in dieses Updateverfahren zwingen.
2. Status `update-available` allein ist keine Installationsfreigabe. Mit dem
   geprueften CLI `stage` fuer genau eine Site ein neues privates Bundle
   erzeugen. Target-Commit und Fingerprint dokumentieren; wenn seit dem
   Canary-Test Main weitergelaufen ist, kein stilles Update auf den neuen
   Stand: Bundle/Tests neu erstellen. Die Zielversion muss ein Nachfolger des
   installierten Pins sein. Keine Schemaaenderung oder neue inkompatible
   Theme-/Adapterstruktur ueber diese Automatik.
3. Dieselbe Ziel-Commit-ID zuerst in einer separaten, datenschutzgerechten
   Testkopie der Site abnehmen, ohne Produktionsmail/externen Publish/Worker.
   Ziel-Commit, Bundle-Fingerprint (produktionsgebunden, nicht kopierbar),
   Sicherungs-ID und Ergebnisse in einem privaten Betreiberprotokoll festhalten.
   Site-spezifische Daten-, Theme- und Konfigurationsdateien muessen nach
   Aktivierung im unveraenderten Hash-/DB-Vergleich bleiben; nur neutrale
   Core-Dateien und dessen Release-Pin duerfen sich aendern.
4. Aktivierung pro Site explizit opt-in. Echte Host-Wartung nachweisen:
   Website und Schreibzugriffe (Cron/Worker/Synchronisierung/Redaktion) stoppen,
   Sicherungsintegritaet und Wiederherstellung verifizieren. Falls Hosting
   keine vollstaendige Wartung nachweisbar zulaesst, lieber nicht automatisch
   aktivieren; getrennte kontrollierte Ausrollmethode verwenden. Der
   CLI-Schalter `--confirm-stopped` ist eine Betreiberbestaetigung, kein
   Wartungsnachweis. Testkopie/Canary freigegeben, dann `activate` nur mit
   passendem Site-Bundle und dessen exactem Fingerprint. Wartung beibehalten
   und die neue Installation im isolierten Wartungstest pruefen, ohne oeffentliche
   Benutzerzugriffe. Bei Fehler `rollback` mit demselben Bundle/Fingerprint
   aufrufen, alten Pin und Site-Funktion erneut nachweisen. Schreibkonflikte
   nie mit Force ueberschreiben; im Zweifel private Gesamtsicherung verwenden.
5. Erst nach Freigabe Dienste wieder starten, oeffentliche Smoke-Tests
   wiederholen, Monitor neu ausfuehren. Zweite/dritte Site nur separat nach
   eigener Sicherung, eigener Pruefung und eigener Freigabe; keine globale
   Aktivierung fuer alle Sites. Den zuletzt funktionierenden Rollback-Bestand
   bis zur individuellen Abnahme aufbewahren.

### Abnahme pro Site (konkrete Funktionspruefungen)

| Site | Pflicht-Smoke-Tests neben den gemeinsamen Tests |
| --- | --- |
| 10-Prozent.org | Startseite / Konzept / Analyse und Steuer-Wiki, bestehende Rechner anhand definierter Eingabebeispiele inkl. Rundung, Schuldenanzeige und Datenquellen, Rechtsseiten/Navigation; Rechenlogik gegen vorab notierte Referenzwerte der bestehenden Site, nicht erfundene neue Werte. |
| Gandrikesarde | Heimatatlas mit gleicher Themen-/Menuestruktur, Zeitreise-Sortierung nach Ereignisdatum, Orte/Karten und Quellen/Bildnachweise, Hasen-Ahlers, Medien und Themenwerkstatt, kein Wechsel auf Beispieldaten. |
| Thomas-Heisig.de | Autor-/Themenprofil und Fachbibliothek, hierarchische Links, geschuetzte Bibliotheksquellen nicht anonym abrufbar, Rechner/Werkzeuge inkl. bisheriger Eingabebeispiele, unveraenderter eigener Stil. |

Vor und nach Core-Update fuer jede Site: HTTP 200 der bestaetigten, ausgewachsenen
Start-/Detail-/Rechtsseiten und Assets, responsive Darstellung bei kleinen
und grossen Viewports, Anmeldung/Abmeldung/Rollen (keine Zugangsdaten im
Protokoll), CMS-Editor im Testbestand, Suche und relevante API-GETs, Medien-
Berechtigungen, getrennter DB-Integritaetscheck und contentDataVersion,
Konfigurations-/Inhalts-/Medienhashes, Fehlerlog sowie Health-Endpunkt sofern
installiert. Routen anhand der jeweiligen Ist-Installation erfassen; keine
unbelegten URL-Slugs als Abnahmekriterium. Kein absendendes Kontaktformular in
Produktion als Smoke-Test; isoliert einen Testeingang pruefen. Kein Ergebnis
als live bestaetigen, bevor die Site-Tests erfolgreich erneut gelaufen sind.

Referenz: [Split-Core-CLI (Staging, Aktivierung, Ruecknahme)](split-core-update.md).
