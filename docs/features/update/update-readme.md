# Programm-Updates

Das Programm kann den fest konfigurierten offiziellen Stand prüfen. Auf einem
POSIX-Quell-Checkout kann die Redaktion außerdem **eine ausdrücklich
freigegebene Programmkorrektur mit einem Klick installieren oder zurücknehmen**.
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

1. Redaktion → Updates → **Freigegebene Programmkorrektur installieren**.
   Der Klick prüft die konfigurierte Referenz erneut und installiert nur bei
   erfolgreicher Kompatibilitäts- und Integritätsprüfung. Geänderte Programm-
   oder Konfigurationsdateien im Checkout blockieren die Installation. Das
   tatsächliche Ergebnis und die Rücknahme-ID bleiben nachvollziehbar.
2. **Programmkorrektur zurücknehmen** stellt bei Bedarf die gesicherten Bytes
   wieder her. Eine danach manuell veränderte Datei wird nicht überschrieben.
   Dieselbe Kennung kann auch bei defekter Redaktion per CLI genutzt werden.

Alternativ im einzeln verwalteten Checkout:

```sh
php bin/update.php --check
php bin/update.php --apply
php bin/update.php --status
php bin/update.php --rollback <ruecknahme-id>
```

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
`main` vergleichen. Für Gandrikesarde bleiben Projektpaket, angepasste
Dateien und ein passender Release-Wechsel separat, bis der Projektadapter
selbst für atomare Releases eingerichtet und verifiziert ist.
