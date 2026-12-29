# Unabhängige Projekte aus privaten Main-Repositories

Der optionale Projektkatalog ist **keine Programmausführungs- oder Deployment-Schnittstelle**. Er ergänzt das bestehende Website-Portfolio um ausdrücklich freigegebene Anwendungen. Ohne private Betreiber-Freigabedatei bleibt die öffentliche Projektliste inaktiv (öffentliche Route 404); der Einstieg Website → Projektkatalog ist für Administratoren sichtbar und erklärt die Erstkonfiguration. CMS-Redakteure können weder Git-Repositories hinzufügen noch Code laden. Nur Admins ändern Titel, Beschreibung, Kategorie und öffentliche Listung. Anwendungen behalten ihre eigene Datenhaltung, Authentifizierung und Sitzung. Für Projekte mit `separate-auth` erscheint niemals eine öffentliche Karte; die Administration kann sie öffnen, aber der eigentliche Zugriff wird von der Anwendung unabhängig autorisiert.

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

Für Git-Projekte (`source_type: "git"`, bestehende Einträge ohne Feld bleiben gültig): Der Eigentümer und jedes Repo müssen explizit in dieser privaten Betreiberauswahl stehen. Branch ausschließlich `main`; Commit ein unveränderlicher vollständiger SHA. Neutrale Programme kennen keine echten Repo-Namen. `launch_url` muss genau dem Projektpfad unter der explizit konfigurierten kanonischen HTTPS-Adresse entsprechen; alternativ dieselbe absolute URL. Keine anderen Hosts, Ports, Queries, Zugangsdaten, Fragmente, Pfadwechsel oder dynamische Redirects. `status` ist `pending`, `blocked` oder `verified`. Nur nach tatsächlich abgeschlossenem Betreiber-Deployment mit erfolgreichem Smoke-Test `deployed_commit` gleich `approved_commit`, `verified_at` als UTC (YYYY-MM-DDTHH:MM:SSZ) und `status: verified` setzen. Das ist der letzte Betreiber-Nachweis, **kein Live-Status**. Bei Update, Widerruf oder Fehler zuerst auf `pending`/`blocked` setzen; public card verschwindet sofort. Die Web-Adminseite ändert diese Freigabedatei niemals.

## Weitere freigegebene Quellen

Eigenständige Programme ohne Git können per geprüftem Betreiberpaket aus einer lokalen Verzeichnisquelle oder einem ZIP bereitgestellt werden. Diese Einträge verwenden `source_type: "local-package"`, `package_kind: "directory"` oder `"zip"`, eine unveränderliche `package_id` (Kleinbuchstaben/Ziffern/Bindestriche), `approved_sha256` und zunächst `deployed_sha256: null`. Für `directory` ist SHA-256 der kanonisch sortierten Pfad-/Dateihash-Manifestbytes zu verwenden, für `zip` die Byte-Hashsumme des geprüften Originalarchivs. Der gleiche freigegebene Digest muss nach Prüfung in `deployed_sha256` stehen. Keine `repository`-, `branch`- oder Commit-Felder; derselbe vertrauensgleiche Pfad `/projekte/<id>/` bleibt Pflicht. Keine beliebigen Browser-Uploads oder ZIP-Extraktion im CMS; der Betreiber prüft und materialisiert das Paket mit Pfad-/Größen-/Dateityp- und Symlink-Grenzen, ohne enthaltene Daten/Secrets zu veröffentlichen. Das ermöglicht eigene vollständig unabhängige Apps.

Externe Projekte verwenden `source_type: "external"`, `approved_host: "external.example"`, `launch_url: "https://external.example/tools/"` sowie die gemeinsamen Felder `id`, `access`, `status`, `verified_at`; keine Repo-, Paket- oder Commit-Felder. Der Betreiber bestätigt die tatsächliche HTTPS-Zieladresse auf dem exakten freigegebenen Host und die Zugangs-/Datenschutzbedingungen, bevor der Status auf `verified` gesetzt wird. Keine Query, Fragmente, Ports, Zugangsdaten, IP-Adressen oder Pfadtraversal. Der CMS-Katalog ruft den Host nicht auf, führt dort keine Installation aus und wird nie ein Proxy. Externe Links öffnen direkt mit `noopener noreferrer`. Externe Anwendungen sind nicht Teil einer lokalen Dateisicherung.

`owner` wird nur bei Git-Einträgen verlangt. Alle Quellen beginnen ohne redaktionelle Listung; `separate-auth` bleibt stets privat/unlisted. Bei einer Migration eines bestehenden persönlichen Projektcenters zunächst Titel/Beschreibungen, vorhandene Startadressen und bisherige Sichtbarkeit inventarisieren; jedem bestätigten Projekt genau eine neue slug-ID und Quellart zuweisen, private Zugänge nicht in den Katalog übertragen. Unklarer Zugang oder fehlender Nachweis bleibt `separate-auth`/`pending`; bereits öffentlich gelistete Projekte erst nach Bestätigung von `public` und `verified` bewusst wieder listen. Frühere veröffentlichte Pfade beim Host kontrolliert per Weiterleitung zum neuen Wrapper erhalten; niemals einen alten Projekt-Webroot löschen, ohne den geprüften neuen Start und seine Daten separat gesichert zu haben. Keine automatische Übernahme von Projekten, Benutzerkonten, Daten, Zugangsdaten oder Bereitstellungen aus einer anderen Site.

## Trusted Main → isolierter Programmsnapshot → Deployment

* Ein unabhängiger Betreiber-CLI/CI-Job mit ausschließlich lesendem Git-Zugang zu genau den freigegebenen privaten Repositories verwendet deren authentischen `refs/heads/main`. Die ausgewählte Main-Commit-ID ist vor Build/Staging festzulegen und gegen die explizite Freigabe zu prüfen. Niemals aus einem Benutzerparameter klonen, PR-Branches bauen oder das Ergebnis als öffentlichen GitHub-Artifact ablegen. Repo bleibt privat; kein Zugriffstoken in CMD-Argumenten, URL, Log, CMS, Git oder Kopie.
* Eine geprüfte, projektspezifische Dateiliste legt die ausführbaren Programmdateien und Assets für einen Build im separaten, unprivilegierten Arbeitsverzeichnis fest. Aus dem geprüften Commit nur reguläre Dateien (Git-Blobs), keine Symlinks/Junctions, Submodule, Pfadtraversal, `.git`, `.env`, Datenbanken, Benutzerdaten, Zugangsdaten, Session-/Upload-Dateien oder sonstige private Projektinhalte kopieren. Der Build ist ein bewusst freigegebener Betreiber-Schritt, keine Ausführung heruntergeladenen Codes durch das CMS. Build-/Deployment-Lauf protokolliert nur nicht geheime Identifikatoren, Dateihashes, Commit und Ergebnis; vor Aktivierung Hashes prüfen, Vorgängersnapshot aufbewahren. Nicht verifizierte oder abweichende Pakete nicht aktivieren. Dieser Vertrag führt keine beliebigen Repositories oder Build-Skripte aus.
* Die freigegebenen Programme werden außerhalb des CMS-Webroots in `projects/<id>/releases/<commit>/` abgelegt (nicht im CMS-Git). Betreiber hält eine separate private `current`-Zuordnung/Deploymentkonfiguration und veröffentlichte **minimale** öffentliche Einstiegshülle `/projekte/<id>/` mit einem expliziten Host-Routing zur freigegebenen Anwendung. Kein öffentlich erreichbares Quell-Repo/Checkout, keine pauschalen FTP-Ordnerkopien von Daten/Secrets, kein automatisches PHP-include fremder Pfade. Nur freigegebene Web-Assets / Front Controller sind öffentlich; app-private Speicher separat und nicht per HTTP erreichbar. Separate PHP-Pools/OS-Benutzer und DB-Konten sind für starke Serverisolierung erforderlich.
* Same-Origin-Hosting (verschiedene Pfade derselben Domain) ist **keine starke Browser-Sicherheitsgrenze**: Scripts teilen die Origin. Nur geprüfte vertrauensgleiche Anwendungen unter demselben Host bereitstellen; eigener Session-Cookie-Name und engster Path, kein CMS-SSO, CMS-Sitzung nicht auswerten, bei möglichem Proxy fremde Cookies entfernen. Bei nicht vertrauensgleichen Apps eine getrennte Origin/Website und eigene Zugriffskontrolle betreiben; sie dürfen nicht als Same-Origin-Projekte ausgeführt werden. Eine unauffindbare URL ist kein Zugriffsschutz.
* App-Authentifizierung und Freigabe sind unabhängig von der Kataloglistung; öffentliche Listung schaltet keine App-Anmeldung ab. Der private Katalogzustand `private/state/project-catalog.json` enthält nur redaktionelle Angaben; der Admin speichert diese mit Revisionsprüfung und Audit. Bei Sicherungen auch die private Betreiber-Freigabedatei und Katalogmetadaten getrennt schützen. Bei Wiederherstellung ein altes Betreiber-Verzeichnis nicht ungeprüft aktivieren; tatsächlichen Bereitstellungsstand erneut verifizieren.

## Bedienung und Abnahme

Als Admin im Menü Website → Projektkatalog öffnen. Bei einem öffentlichen, verifizierten Projekt Titel/Beschreibung/Kategorie speichern und „Öffentlich im Projektkatalog anzeigen“ ausdrücklich wählen. In Website-Bausteine kann der Katalog als Navigationsziel gewählt werden; ohne öffentliche Projekte wird der Link ausgeblendet. Direkte öffentliche Route `projects.php` zeigt nur die Projektion aus Titel, Beschreibung, Kategorie und sicherer Startadresse, keine Repo-Namen/Commits/Status. Abnahme durch `python3 tests/project-catalog.py` mit isolierten synthetischen Konten, echtem HTTP, ohne Git-Zugriff: deaktiviert, Rechte/CSRF, Revisionskonflikt, exakter Host/Branch/Commit, private App nicht öffentlich, Sperre und Rücknahme, kein Betreiberzustand durch Web-Admin verändert. Das beweist keinen echten bereitgestellten App-Stand; dieser verbleibt beim separaten Betreiber-Deployment.
