# Unabhängige Projekte aus privaten Main-Repositories

Der optionale Projektkatalog ist **keine Programmausführungs- oder Deployment-Schnittstelle**. Er ergänzt das bestehende Website-Portfolio um ausdrücklich freigegebene Anwendungen. Ohne private Betreiber-Freigabedatei bleibt der Katalog inaktiv (keine Admin-Navigation, öffentliche Route 404). CMS-Redakteure können weder Git-Repositories hinzufügen noch Code laden. Nur Admins ändern Titel, Beschreibung, Kategorie und öffentliche Listung. Anwendungen behalten ihre eigene Datenhaltung, Authentifizierung und Sitzung. Für Projekte mit `separate-auth` erscheint niemals eine öffentliche Karte; die Administration kann sie öffnen, aber der eigentliche Zugriff wird von der Anwendung unabhängig autorisiert.

## Betreibervertrag (keine Zugangsdaten darin)

In der **jeweils privaten Installation**, außerhalb des Webroots, `private/config/project-deployments.json` als reguläre Datei mit 0600 erstellen. Keine Datei in Git, kein Export in Programme oder öffentliche Daten. Beispiel (fiktiv, keine bestätigte Bereitstellung):

```json
{
  "schema_version": 1,
  "site_id": "beispiel",
  "owner": "TrustedOwner",
  "projects": [
    {
      "id": "beispiel-app",
      "repository": "TrustedOwner/private-example-app",
      "branch": "main",
      "approved_commit": "1111111111111111111111111111111111111111",
      "deployed_commit": null,
      "launch_url": "/projekte/beispiel-app/",
      "access": "separate-auth",
      "status": "pending",
      "verified_at": null
    }
  ]
}
```

Der Eigentümer und jedes Repo müssen explizit in dieser privaten Betreiberauswahl stehen. Branch ausschließlich `main`; Commit ein unveränderlicher vollständiger SHA. Neutrale Programme kennen keine echten Repo-Namen. `launch_url` muss genau dem Projektpfad unter der explizit konfigurierten kanonischen HTTPS-Adresse entsprechen; alternativ dieselbe absolute URL. Keine anderen Hosts, Ports, Queries, Zugangsdaten, Fragmente, Pfadwechsel oder dynamische Redirects. `status` ist `pending`, `blocked` oder `verified`. Nur nach tatsächlich abgeschlossenem Betreiber-Deployment mit erfolgreichem Smoke-Test `deployed_commit` gleich `approved_commit`, `verified_at` als UTC (YYYY-MM-DDTHH:MM:SSZ) und `status: verified` setzen. Das ist der letzte Betreiber-Nachweis, **kein Live-Status**. Bei Update, Widerruf oder Fehler zuerst auf `pending`/`blocked` setzen; public card verschwindet sofort. Die Web-Adminseite ändert diese Freigabedatei niemals.

## Trusted Main → isolierter Programmsnapshot → Deployment

* Ein unabhängiger Betreiber-CLI/CI-Job mit ausschließlich lesendem Git-Zugang zu genau den freigegebenen privaten Repositories verwendet deren authentischen `refs/heads/main`. Die ausgewählte Main-Commit-ID ist vor Build/Staging festzulegen und gegen die explizite Freigabe zu prüfen. Niemals aus einem Benutzerparameter klonen, PR-Branches bauen oder das Ergebnis als öffentlichen GitHub-Artifact ablegen. Repo bleibt privat; kein Zugriffstoken in CMD-Argumenten, URL, Log, CMS, Git oder Kopie.
* Eine geprüfte, projektspezifische Dateiliste legt die ausführbaren Programmdateien und Assets für einen Build im separaten, unprivilegierten Arbeitsverzeichnis fest. Aus dem geprüften Commit nur reguläre Dateien (Git-Blobs), keine Symlinks/Junctions, Submodule, Pfadtraversal, `.git`, `.env`, Datenbanken, Benutzerdaten, Zugangsdaten, Session-/Upload-Dateien oder sonstige private Projektinhalte kopieren. Der Build ist ein bewusst freigegebener Betreiber-Schritt, keine Ausführung heruntergeladenen Codes durch das CMS. Build-/Deployment-Lauf protokolliert nur nicht geheime Identifikatoren, Dateihashes, Commit und Ergebnis; vor Aktivierung Hashes prüfen, Vorgängersnapshot aufbewahren. Nicht verifizierte oder abweichende Pakete nicht aktivieren. Dieser Vertrag führt keine beliebigen Repositories oder Build-Skripte aus.
* Die freigegebenen Programme werden außerhalb des CMS-Webroots in `projects/<id>/releases/<commit>/` abgelegt (nicht im CMS-Git). Betreiber hält eine separate private `current`-Zuordnung/Deploymentkonfiguration und veröffentlichte **minimale** öffentliche Einstiegshülle `/projekte/<id>/` mit einem expliziten Host-Routing zur freigegebenen Anwendung. Kein öffentlich erreichbares Quell-Repo/Checkout, keine pauschalen FTP-Ordnerkopien von Daten/Secrets, kein automatisches PHP-include fremder Pfade. Nur freigegebene Web-Assets / Front Controller sind öffentlich; app-private Speicher separat und nicht per HTTP erreichbar. Separate PHP-Pools/OS-Benutzer und DB-Konten sind für starke Serverisolierung erforderlich.
* Same-Origin-Hosting (verschiedene Pfade derselben Domain) ist **keine starke Browser-Sicherheitsgrenze**: Scripts teilen die Origin. Nur geprüfte vertrauensgleiche Anwendungen unter demselben Host bereitstellen; eigener Session-Cookie-Name und engster Path, kein CMS-SSO, CMS-Sitzung nicht auswerten, bei möglichem Proxy fremde Cookies entfernen. Bei nicht vertrauensgleichen Apps eine getrennte Origin/Website und eigene Zugriffskontrolle betreiben; sie dürfen nicht als Same-Origin-Projekte ausgeführt werden. Eine unauffindbare URL ist kein Zugriffsschutz.
* App-Authentifizierung und Freigabe sind unabhängig von der Kataloglistung; öffentliche Listung schaltet keine App-Anmeldung ab. Der private Katalogzustand `private/state/project-catalog.json` enthält nur redaktionelle Angaben; der Admin speichert diese mit Revisionsprüfung und Audit. Bei Sicherungen auch die private Betreiber-Freigabedatei und Katalogmetadaten getrennt schützen. Bei Wiederherstellung ein altes Betreiber-Verzeichnis nicht ungeprüft aktivieren; tatsächlichen Bereitstellungsstand erneut verifizieren.

## Bedienung und Abnahme

Als Admin im Menü Website → Projektkatalog öffnen. Bei einem öffentlichen, verifizierten Projekt Titel/Beschreibung/Kategorie speichern und „Öffentlich im Projektkatalog anzeigen“ ausdrücklich wählen. In Website-Bausteine kann der Katalog als Navigationsziel gewählt werden; ohne öffentliche Projekte wird der Link ausgeblendet. Direkte öffentliche Route `projects.php` zeigt nur die Projektion aus Titel, Beschreibung, Kategorie und sicherer Startadresse, keine Repo-Namen/Commits/Status. Abnahme durch `python3 tests/project-catalog.py` mit isolierten synthetischen Konten, echtem HTTP, ohne Git-Zugriff: deaktiviert, Rechte/CSRF, Revisionskonflikt, exakter Host/Branch/Commit, private App nicht öffentlich, Sperre und Rücknahme, kein Betreiberzustand durch Web-Admin verändert. Das beweist keinen echten bereitgestellten App-Stand; dieser verbleibt beim separaten Betreiber-Deployment.
