# Eigene statische Projekte hosten (ohne PHP-Laufzeit)

Hybrid CMS kann eigenständige Anwendungen als Projekte präsentieren. Neben dem
bestehenden Katalog steht ein separater Betreiber-Workflow zur Verfügung, mit dem
**bereits gebaute öffentliche statische Anwendungen** auf dem eigenen Webspace
bereitgestellt und auf frühere Fassungen zurückgesetzt werden können. Der Core
und alle bestehenden PHP-Anwendungen bleiben unverändert. Dieses Werkzeug
installiert keine PHP- oder andere Serverprogramme, führt keine Buildskripte aus,
fordert keine Zugangsdaten an und nimmt keinen Webserver in Betrieb.

## Voraussetzungen und klare Trennung

* Einen dedizierten Deployment-Ordner pro Projekt **außerhalb** des CMS-Webroots
  und einen eigenen HTTPS-Host (z. B. `spiel.example.org` statt `cms.example.org`).
  Die getrennte Origin ist auch bei rein statischem JavaScript notwendig. Kein
  gemeinsames SSO, keine domainweiten CMS-Cookies und keine gemeinsame App-Datenbank.
* Nur das fertige öffentliche Build-Verzeichnis oder ein dafür erzeugtes ZIP als
  Eingabe wählen, niemals den gesamten Quellcode, eine Sicherung oder einen privaten
  Repo-Checkout. Der Betreiber prüft die tatsächlichen Inhalte und Rechte **vor**
  Freigabe; Dateiendungen sind kein verlässlicher Nachweis dafür, dass ein JSON,
  Skript oder HTML keine Zugangsdaten oder privaten Inhalte enthält.
* Git ist optional: bei Git die freigegebene Main-Revision getrennt bauen und
  anschließend nur ihr bereits geprüftes öffentliches Ergebnis verwenden. Andere
  Build-Werkzeuge oder selbst erstellte HTML/CSS/JS-Apps sind gleichberechtigt.

## Paket prüfen, bereitstellen und rückgängig machen

```sh
python3 tools/static-project-hosting.py inspect /pfad/zum/fertigen-build
# Die Dateiliste, Dateihashes, Anzahl und Größe prüfen. Erst dann SHA übernehmen.
mkdir /pfad/zum/isolierten-host
python3 tools/static-project-hosting.py stage /pfad/zum/fertigen-build /pfad/zum/isolierten-host \
  --approved-sha256 <gepruefter-digest> --project-origin https://spiel.example.org \
  --cms-origin https://cms.example.org
python3 tools/static-project-hosting.py verify /pfad/zum/isolierten-host <gepruefter-digest>
python3 tools/static-project-hosting.py activate /pfad/zum/isolierten-host <gepruefter-digest>
```

Die geplante öffentliche Wurzel ist ausschließlich `current` (Linux/POSIX),
die auf `releases/<digest>/public/` zeigt. Der Betreiber konfiguriert die eigene
vHost-DocumentRoot, HTTPS, notwendige Dateirechte und statische MIME-Typen sowie
`nosniff`; kein PHP/CGI/SSI, kein Directory-Listing, kein `/releases`-Zugriff.
Der private Manifestordner und ggf. das Original-ZIP dürfen nicht erreichbar
sein. `activate` ist ein **ausdrücklicher** Betreiber-Schritt und schaltet den
lokalen Pointer durch atomaren Austausch um; `stage` allein ändert ihn nicht.
Für den Rollback `activate` mit dem früheren, erneut validierten Digest ausführen.
Kein vorhandenes Release wird gelöscht oder überschrieben. Unter Windows oder
Webhosting ohne Symlink-/vHost-Zugriff kann der Betreiber die geprüften Dateien
unter `public/` als unabhängigen Webroot bereitstellen und den vorherigen Stand
separat aufbewahren. In diesem Fall erfolgt der Switch beim Hoster und ist nicht
vom CLI-Werkzeug als atomar bestätigt.

Für einen öffentlich erreichbaren Eintrag im CMS wird die verifizierte
HTTPS-Startadresse als freigegebenes externes Projekt im [Projektkatalog](isolated-project-catalog.md)
registriert. Das Projekt ist dabei auf dem eigenen Webspace, aber aus Sicht der
CMS-Browser-Origin getrennt. Bestehende Git-/Paket-Pfade bleiben unverändert;
Serveranwendungen (PHP, Python, Node etc.) benötigen ein separat eingerichtetes
Runtime-Konto, eigene Daten- und Authentifizierungsschicht, und einen geprüften
Betreiber-Deploy. Der öffentliche statische Workflow ist absichtlich nicht für
passwortgeschützte Anwendungen: dort muss der Host die Authentifizierung vor
jedem Zugriff separat durchsetzen.

## Sicherheitsgrenzen und Test

Nur reguläre, begrenzte, dateitypgeprüfte HTML/CSS/JS-/Medien- und öffentliche
Datendateien; keine serverseitigen Programme, Verzeichnisdurchquerung,
Symlinks, versteckten Dateien, verschlüsselten ZIP-Einträge oder kollidierenden
Namen. Der Digest ist bei Verzeichnissen SHA-256 des kanonisch sortierten
JSON-Dateihash-Manifests, bei ZIP die bytegenaue SHA-256 des Originalarchivs. Bei
ZIP-Releases bleibt das Original privat gespeichert und wird bei jeder
Verifikation erneut mit den ausgelieferten Dateien verglichen. Getrennte
Origin, Inhalt, Hostkonfiguration und Live-HTTP-Test sind Betreiberpflicht;
keine Freigabe durch bloßes Vorhandensein im Katalog.

```sh
python3 tests/static-project-hosting.py
```

Die synthetischen Tests prüfen beide Paketarten, Digest- und Inhaltsabweichung,
unsichere Pfade/Dateien, getrennte Origins, unveränderte vorherige Releases und
atomare Rückschaltung auf POSIX. Eine reale Live-Veröffentlichung wird dadurch
nicht behauptet.
