# Programm-Updates

Das Programm kann den fest konfigurierten offiziellen Stand prüfen. Auf einem
POSIX-Quell-Checkout kann die Redaktion außerdem **eine ausdrücklich
freigegebene Programmkorrektur prüfen, bestätigt installieren oder zurücknehmen**.
Ein allgemeines Mehrdatei-Update, das automatische Einspielen von Inhalten und
die Plugin-Installation sind getrennte Aufgaben. Der Ein-Datei-Pfad wird nicht
für ein Mehrdatei-Release angeboten.

## Einmalige Einrichtung

Die lokale Konfiguration liegt in `var/update.json` außerhalb des Webroots.
Quelle, Referenz sowie die exakte, vom Betreiber freigegebene Zielkennung
werden nur dort gewählt. Ohne `approved_commit` bleibt die Update-Prüfung lesend.
Beispiel mit einem **nicht installierbaren Platzhalter**:

```json
{
  "repository_url": "https://github.com/Thomas-Heisig/hybrid-cms.git",
  "ref_type": "release",
  "ref_name": "gepruefte-programmkorrektur",
  "approved_commit": "0000000000000000000000000000000000000000",
  "auto_check": false
}
```

Unterstützt werden `release`, `tag` und `branch`; bei einem
Branch muss bei jeder Änderung die neue exakte Kennung festgelegt werden.
Unter eingetragenem Tag wird kein anderes Tag akzeptiert. Git und PHP
Prozessfunktionen sind erforderlich; Zugangsdaten gehören nicht in diese
Datei. `auto_check: true` ist weiterhin nicht verfügbar. Auf Windows,
einer entpackten Kopie ohne Git oder einem Host ohne lokale
Schreibberechtigung bleibt es bei der lesenden Prüfung beziehungsweise dem
separaten manuellen Deployment.

## Installer und Rückweg

1. Redaktion → Updates → **Programmkorrektur prüfen**. Der Plan zeigt den
   Basis- und Zielcommit, einzige Datei, Speicherart und beide SHA-256-Prüfsummen.
   Kein Dateiaustausch und keine Rücknahmesicherung bei dieser Prüfung.
2. Nach Sicherung **Geprüfte Programmkorrektur installieren** bestätigen.
   Der Klick prüft die konfigurierte Referenz erneut, vergleicht den Planfingerabdruck
   mit dem aktuellen Kandidaten (einschließlich Installationsbindung) und installiert nur bei
   erfolgreicher Kompatibilitäts- und Integritätsprüfung. Geänderte Programm-
   oder Konfigurationsdateien im Checkout blockieren die Installation. Das
   tatsächliche Ergebnis und die Rücknahme-ID bleiben nachvollziehbar.
3. **Programmkorrektur zurücknehmen** stellt bei Bedarf die gesicherten Bytes
   wieder her. Eine danach manuell veränderte Datei wird nicht überschrieben.
   Dieselbe Kennung kann auch bei defekter Redaktion per CLI genutzt werden.

Alternativ im einzeln verwalteten Checkout:

```sh
php bin/update.php --check
php bin/update.php --plan
php bin/update.php --apply <fingerprint-aus-dem-plan>
php bin/update.php --status
php bin/update.php --rollback <ruecknahme-id>
```

Die gemeinsame `bin/update.php` ist nur der CLI-Einstieg. Die feste lokale Freigabe `app/update-cli.php` wählt ausschließlich die bestehenden Core-Befehle; Änderungen an Quelle, Paketgrenzen oder Wiederherstellungsverfahren sind damit nicht verbunden.

Der Plan protokolliert ausschließlich Metadaten der Prüfung, erzeugt die private
Sperrdatei bei Bedarf und entfernt die temporären Git-Objekte. Datenbank,
Inhalte, Einstellungen und Rechte werden nicht verändert. Ein geänderter Commit,
eine andere Installation oder eine abweichende Dateiversion/Dateiattribute
machen den Plan ungültig. Für bestehende CLI-Skripte bleibt `--apply` ohne
Planparameter eine ausdrücklich ausgelöste Installation des lokal gepinnten
Kompatibilitätsreleases; für neue Abläufe wird `--plan` und anschließende
Bestätigung empfohlen. In der Redaktion ist der Plan zwingend.

Die letzte Einzelkorrektur bleibt mit beiden Prüfsummen im privaten
Rücknahmejournal. Eine aktive Korrektur wird vor einer neuen zurückgenommen
oder durch ein reguläres vollständiges, separat geprüftes Deployment
abgelöst. Die Git-Historie selbst bleibt unangetastet; das Backend zeigt Basis-
und aktiven Korrekturstand getrennt. Das private Protokoll enthält keine
Inhalte oder Zugangsdaten. Bei CLI-Updates muss ein separat laufender
PHP-Webserver seinen PHP-Codecache regulär validieren bzw. durch den
Betreiber neu laden; die CLI kann einen anderen PHP-Prozess nicht erreichen.
Die Browseraktion invalidiert den Codecache ihres PHP-SAPI, sofern aktiv.

Das Verfahren ist nur auf einem lokalen Dateisystem mit POSIX-atomarem
Dateiaustausch vorgesehen, nicht auf Netzwerk-Dateisystemen oder einer
Multi-Host-Installation. Gültige bestehende Dateirechte sowie Eigentümer
und Gruppe werden geprüft; die Anwendung verlangt insbesondere keine
pauschal beschreibbaren Programm- oder Konfigurationsordner. Änderungen
durch andere Deployment-Prozesse oder Shell-Bearbeitungen nicht parallel
ausführen. Eine freigegebene Dateikorrektur ersetzt keine normale Staging-
und Veröffentlichungsprüfung.

## Kompatiblen Zielstand erzeugen

Es gibt keinen automatisch freigegebenen Release-Stand allein durch diesen
Installer. Der geprüfte Zielcommit muss in der offiziellen Quelle liegen,
sich vom exakt unterstützten Basiscommit nur in **einer vorhandenen
freigegebenen PHP-Programmdatei** und der Datei `core-update.json` unterscheiden
und die folgende Freigabe mitliefern:

```json
{
  "format": "hybrid-cms-core-file-v1",
  "base": "0123456789abcdef0123456789abcdef01234567",
  "path": "app/format.php",
  "backends": ["json", "sqlite", "mysql"],
  "data_migration": false,
  "config_change": false
}
```

Die Freigabe pro Speicherart ist nur nach Staging/CI für genau diese
Kombination zu setzen. Keine Pfade aus Benutzereingaben, unbekannte
Manifestformate, zusätzlichen Diff-Pfade, Änderungen an Rechten,
Schemata, lokalen Einstellungen, Sicherungstools oder Anmeldeprogrammen.
Kern-Updater, PHP-Einstiegsseiten, Website-Adapter und Redaktions- oder
Speicherverwaltung werden über diesen Einzeldatei-Pfad nicht ersetzt.
Daten, Medien, Zugangsdaten und Konfiguration sind weder Nutzlast noch
Teil der Sicherung dieses Programmupdates.

Absichtliche Abweichungen abgeleiteter Websites werden nicht durch diesen
neutralen Installer ersetzt. Ein abgeleitetes CMS-Projekt kann weiterhin
seinen festgelegten Basiscommit über
`UpdateChecker::checkPinnedUpstream($baseline)` mit dem festen öffentlichen
`main` vergleichen. Projektpakete und der Release-Wechsel einer Installation bleiben separat
und benötigen einen eigenen, geprüften Auslieferungs- und Rücknahmeweg.

## Q-04 · Erprobung und reale Freigabe

Die isolierte Erprobung in `tests/update.test.php` und `tests/update-http.py`
nutzt einen synthetischen Git-Ursprung, einen separaten Checkout und die echte
Redaktionsroute mit Anmeldung/CSRF. Sie prüft die exakten SHA-256-Werte,
Abbruch bei verändertem oder installationsfremdem Plan, Wiederherstellung der
Ausgangsbytes, private Sicherungsrechte und unveränderte Konfiguration sowie
Daten/Zugangsdaten. Eine absichtlich fehlerhafte synthetische Korrektur lässt eine öffentliche
Inhaltsmarke verschwinden, obwohl HTTP 200 und kanonische Metadaten stimmen.
Die Rücknahme muss die erwartete Inhaltsmarke und kanonische URL erneut
bestätigen. Dies ist ein reproduzierbarer **Ein-Datei**-Rollback-Probelauf, kein
abgeschlossenes Release einer tatsächlich gehosteten Website.

Vor einer echten Bereitstellung: vollständige Site-Sicherung erzeugen und
wiederherstellbar prüfen, im isolierten Ziel vorab testen, Plan dokumentieren,
Deployment vornehmen, CMS-07-Prüfung mit erwarteter Domain und Inhalt ausführen.
Bei einem Fehler keine weiteren Änderungen: passenden vorherigen Stand über
den vorgesehenen Weg zurücknehmen und dieselbe CMS-07-Prüfung wiederholen.
Für Mehrdatei-Auslieferungen, Schemawechsel und nicht unterstützte Hosts ist
weiter ein separater vollständiger Release/Rollback-Prozess erforderlich.

## Lokale Sicherheitsgrenze für Programmkorrekturen

Einzel- und Mehrdatei-Korrekturen müssen als nicht erhöhter, dedizierter POSIX-Installationsbenutzer laufen; Root, erhöhte Rechte, nicht prüfbare POSIX-Benutzerrechte, fremdbesessene Dateien und fremd beschreibbare Programm-/Datenverzeichnisse werden nicht zugelassen. Gleichberechtigte Prozesse desselben Benutzerkontos bleiben vertrauenswürdig. Sperr- und Rücknahmedateien müssen dem Betreiber gehören und Modus 0600 haben; die alten PHP-Bytes werden vor Wiederherstellung syntaktisch geprüft. Ein aktives Mehrdatei-Journal sperrt Einzelkorrekturen; Status und Rücknahme erfolgen über das [Mehrdatei-Paket-CLI](programmpaket-readme.md).
