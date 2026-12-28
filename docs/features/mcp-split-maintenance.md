# Wartungszugang über MCP

Der neue, neutrale Endpunkt `public/mcp.php` nutzt **dieselbe split-CMS-Redaktion** wie der Browser. Es gibt keine zweite Inhaltsdatenbank und keinen SQL-, FTP-, Shell- oder beliebigen Dateizugriff. Das alte Standort- oder WordPress-Zugangsformat wird weder gelesen noch automatisch übernommen.

## Funktionen

- `content:read`: Inhalte und Fassungen suchen/lesen, Beziehungen und Quellen lesen, Inhaltstypen, Text-/Strukturvorschau ohne Speichern.
- `content:draft`: neue Entwürfe, versionierte Änderungen und Wiederherstellung älterer Fassungen als Entwurf. Die aktuelle Versionsnummer ist bei Änderungen zwingend. Medien/Felder bleiben beim Textupdate unverändert; die bestehenden nativen Regeln bleiben aktiv.
- `content:review`: die aktuelle Entwurfsfassung zur Prüfung anfragen, **nicht** selbst freigeben.
- `content:publish`: ausdrücklich einzeln veröffentlichen, nur mit bestätigtem Aufruf und der erwarteten Version; native Freigabe-, Pflichtfeld- und Textprüfungen bleiben wirksam. Diese Berechtigung erst erteilen, wenn sie wirklich benötigt wird.
- `media:read` (optional, explizit freigeben): aktive Medien suchen und Metadaten sowie Rechtestatus lesen. Keine Dateiinhalte, privaten Pfade, beliebigen Metadaten, Uploads oder Rechtefreigaben.
- `maintenance:read`: Betriebsstatus, getrennte Datenzahlen und interner Linkaudit. Keine Sicherungsdaten, Zugangsdaten, personenbezogene Kontakt-Eingänge oder Serverkonfiguration.

Programm- und Migrationsupdates bleiben beim kontrollierten, geprüften Git-Deployment; der MCP-Zugang ermöglicht keine Remote-Codeausführung, Selbstaktualisierung, Rohimport oder pauschale Veröffentlichung. Weitere Werkzeuge müssen in die feste Registrierungs- und Berechtigungsliste aufgenommen und isoliert getestet werden.

## Einrichten

1. Im normalen CMS ein separates Redaktionskonto (**editor**, niemals admin) anlegen; ein eigenes zufälliges Kennwort verwenden, nicht das bestehende Admin-Kennwort.
2. Auf dem Host ein eigenes, nicht über HTTP erreichbares Verzeichnis **außerhalb** von Instanz, Git und Instanzsicherungen mit Berechtigung 0700 und Eigentümer des PHP-Prozesses anlegen. Windows: entsprechend restriktive ACL. Der Serverprozess muss die absolute Datei über die Umgebungsvariable `CMS_MCP_GRANT_FILE` finden, beispielsweise `/geschuetztes-verzeichnis/.env.cms-mcp-grant`. Dieselbe Einstellung gilt für CLI und PHP-Webprozess. Keine Verzeichnisse anderer Websites verwenden. Keine Zugangsdaten über Query-Parameter oder Forwarding-Header.
3. Die Seite `admin-mcp.php` als Admin öffnen. Separates Konto, Gültigkeit (1–90 Tage) und exakt benötigte Berechtigungen wählen; den neuen Schlüssel nur einmal im geschützten Client hinterlegen. Alternativ ausschließlich in einem privaten lokalen Terminal:

   ```sh
   # Beispielpfad an die private Installation anpassen:
   export CMS_MCP_GRANT_FILE=/geschuetztes-verzeichnis/.env.cms-mcp-grant
   php core/bin/manage-mcp-token.php issue <EDITOR-ID> 30 content:read,content:draft,content:review,maintenance:read
   ```

   Die optionale Medien-Leseberechtigung `media:read` separat auswählen bzw. hinzufügen. Bestehende Grants erweitern ihre Rechte nicht automatisch.

   Die einmalige Ausgabe nicht aufzeichnen, nicht als CLI-Argument an andere Programme übergeben, nicht in Repository, Chat oder E-Mail kopieren. Der Grant enthält nur den SHA-256-Prüfwert eines kryptographisch zufälligen Schlüssels, Ablaufzeit, Konto- und Instanzbindung. Beim Ersetzen gilt der bisherige Schlüssel nicht mehr. Die Datei wird mit 0600 atomar geschrieben. Ohne geprüften Grant bleibt der Endpunkt gesperrt. Kennwortwechsel, Kontodeaktivierung oder Admin-Erhebung invalidieren die Delegation ebenfalls.
4. Über HTTPS mit einem MCP-Client verbinden, der einen geheim gehaltenen Bearer-Header unterstützt. Endpunkt im produktiven DocumentRoot `https://<domain>/mcp.php`. Keine Cookies oder Browser-Origin, kein CORS. PHPs lokaler Entwicklungsserver darf nur auf Loopback laufen. Unterstützt wird der stateless Streamable-HTTP-JSON-Transport (Protokollversionen 2025-03-26, 2025-06-18 und 2025-11-25), kein SSE; maximal 512 KiB pro Anfrage. Ein Host kann Rate-Limits ergänzen. TLS muss vom Server selbst als aktiv gekennzeichnet sein.

   Codex-Konfiguration (lokale Umgebungsvariable mit Schlüssel, **nicht** in Git):

   ```toml
   [mcp_servers.hybrid_cms]
   url = "https://<domain>/mcp.php"
   bearer_token_env_var = "HYBRID_CMS_MCP_TOKEN"
   ```

   Eine native ChatGPT-/Dot-App verwendet die zusätzliche OAuth-Option (siehe unten). Eine dort zugelassene Connector-Registrierung, Hosting-Konfiguration und echte HTTPS-Abnahme bleiben separat; dieser Endpunkt registriert keine App und behauptet keine bereits aktive Dot-Verbindung.
5. Als Erster Test `initialize`, danach `tools/list` und `maintenance_status`: nur gewählte Werkzeuge dürfen erscheinen, anonyme Requests 401. Änderungen erst in einer getrennten Testinstanz testen.

## Widerruf, Audit und Sicherung

Adminseite: „Zugang widerrufen“; alternativ `php core/bin/manage-mcp-token.php revoke` in der konfigurierten Umgebung. Kein Neustart erforderlich. Neu eingehende Requests werden sofort abgelehnt; bereits laufende dürfen enden. Bei Wiederherstellung wird ein neuer Zugang ausgestellt, keine alte Zugangskonfiguration kopiert. Ein Programmupdate darf den hostlokalen Grant nie exportieren oder überschreiben.

Der zusätzliche MCP-Audit schreibt nur Werkzeugname und Ereignis-ID, nicht Argumente, Inhalte oder Schlüssel. Native CMS-Audits und Zugriffsprüfungen bleiben erhalten. Bei einem Fehler nach einem möglichen Schreibvorgang zuerst den Datenstand und die Version lesen; keine blinden Wiederholungen.

## Abnahme

`python3 tests/mcp-transport.py` startet eine frische temporäre SQLite-Instanz mit synthetischen Konten, echtem PHP-HTTP, separatem Grantverzeichnis und echten CMS-Funktionen. Prüft Authentifizierung, Protokoll, Origin, Größenlimit, Umfang, Rotation, Revocation, Vorschau, Versionen, Konflikte, unabhängige Freigabe, Publikation und Audit. Niemals mit einer bestehenden Datenbank starten.

Protokollreferenz: https://modelcontextprotocol.io/specification/2025-06-18/basic/transports

## OAuth-Verbindung wie bei Mein Bereich

Für einen ChatGPT-kompatiblen Connector, der keine benutzerdefinierten statischen API-Schlüssel akzeptiert, steht ein zusätzliches OAuth-Verfahren zur Verfügung. Die Autorisierung bleibt getrennt vom CMS-Inhalt und vom manuellen Schlüssel. Sie wird **nicht automatisch aktiviert**. Hostlokale Einstellungen (als tatsächliche PHP-Umgebungsvariablen im Hosting setzen, nicht in Git, öffentliche PHP-Dateien oder Content-Snapshots):

```
CMS_MCP_OAUTH_ISSUER=https://www.<eigene-domain>
CMS_MCP_OAUTH_REDIRECT_URI=https://chatgpt.com/connector_platform_oauth_redirect
CMS_MCP_OAUTH_EDITOR=<separater-aktiver-editor-id>
CMS_MCP_OAUTH_DB=/privater-ordner/.env.cms-mcp-oauth.sqlite
CMS_MCP_OAUTH_SCOPES=content:read content:draft content:review maintenance:read
```

- Den kanonischen HTTPS-Host **genau** verwenden, keine Weiterleitungen oder Host-Header als Issuer. Für einen callback-ID-spezifischen Connector die exakte in ChatGPT angezeigte Adresse `https://chatgpt.com/connector/oauth/<callback_id>` einsetzen. Es gibt keine Wildcards. Die Registrierung akzeptiert ausschließlich die konfigurierte ChatGPT-Rücksprungadresse und Public Clients mit PKCE S256 (keine Client-Secrets, kein beliebiger Redirect).
- Separates privates Verzeichnis 0700 und SSL/TLS wie oben. Den externen SQLite-Speicher ausdrücklich in `admin-mcp-oauth.php` oder per `php core/bin/manage-mcp-oauth.php init` anlegen. Er gehört niemals in das Git, Programmpaket, den öffentlichen DocumentRoot oder die Instanzsicherung. Unter Windows restriktive ACL einrichten. `CMS_MCP_OAUTH_TEST_LOOPBACK` ist ausschließlich für den lokalen isolierten Testserver; nicht produktiv setzen.
- OAuth Discovery über `/.well-known/oauth-protected-resource/mcp.php` (Ressource mit genauem Endpunkt) und `/.well-known/oauth-authorization-server` (Issuer). Der Apache-`.htaccess` bindet diese Routen ein und leitet den Authorization-Header für `mcp.php` durch. Der Hoster muss mod_rewrite und die Übergabe an PHP/FastCGI tatsächlich unterstützen. Das ist bei der Live-Abnahme zu prüfen: ohne Anmeldung 401 mit `resource_metadata`, beide Metadata-Dokumente 200 über **den gleichen** HTTPS-Host, danach OAuth-Dialog. Niemals einen Token über eine URL übertragen.
- ChatGPT-Connector mit dem HTTPS-MCP-Endpunkt konfigurieren. DCR erhält eine zufällige Client-ID; beim OAuth-Dialog im CMS anmelden und nur die gewünschten Rechte ausdrücklich ankreuzen. Ein Admin gibt das fest konfigurierte getrennte Editor-Konto frei, niemals seine eigenen Admin-Rechte. Veröffentlichungsrechte fehlen standardmäßig sowohl in der Hostkonfiguration als auch in der Freigabeauswahl. OAuth-Informationen sind nicht in Inhalt/Programm enthalten.
- Codes sind maximal fünf Minuten gültig, einmalig und an Client-ID, PKCE-S256-Challenge, Redirect, Ressource und Issuer gebunden. Die Rückkehr bindet `state` und `iss`. Access Tokens gelten höchstens 15 Minuten, Refresh Tokens werden rotiert, alte Access Tokens sofort ungültig; Wiederverwendung des alten Refresh Tokens widerruft die gesamte Familie. Refresh gilt bis zu 30 Tage, maximal 90 Tage Gesamtfreigabe. Danach erneut freigeben. Alle Tokenprüfwerte liegen ausschließlich im externen Speicher; Die Rückkehr ist an die einmalige aktive Admin-Sitzung gebunden. Dort bleiben nur Freigabedaten; der Code wird erst beim finalen Rücksprung erzeugt, niemals im CMS-Sitzungsspeicher gespeichert.
- Widerruf in `admin-mcp-oauth.php` oder per `php core/bin/manage-mcp-oauth.php revoke-all`; Kennwortwechsel, deaktiviertes Konto oder Änderung der Hostkonfiguration invalidieren die Delegation. Ein Admin kann eine konkrete Freigabe wieder sperren. Falsche oder fremde Redirects, Ressource, Client-ID und Scope-Ausweitungen werden abgelehnt. Kein OAuth-Zugriff auf Kennwörter, Kontenverwaltung, Wiederaufbau, Sicherungen, PHP-Ausführung oder beliebige Programmupdates.

Abnahme: `python3 tests/mcp-oauth.py` verwendet eine frische temporäre Instanz mit externem Tokenspeicher, echten Browser-Consent-HTTP-Aufrufen, lokalen Discovery-Routen, PKCE- und State-/Issuer-Tests, verbotenen Redirects und Ressourcen, Scope-Grenzen, einseitiger Codeverwendung, Rotations-/Replay-/Ablauf- und Widerrufstests. Der lokale PHP-Router simuliert nur die Apache-Well-Known-Routen; ein produktiver HTTPS-/Apache- und ChatGPT-Connectortest bleibt zwingend. Keine produktive Verbindung ohne diese Schritte als fertig markieren.

Spezifikation: https://modelcontextprotocol.io/specification/2025-06-18/basic/authorization
OpenAI Authentifizierung: https://developers.openai.com/plugins/build/auth

### Option ohne Hosting-Verwaltungsoberflaeche

Wenn auf dem Host **keine** OAuth-Umgebungsvariablen gesetzt sind, kann ein Admin
unter `admin-mcp-oauth.php` die explizite Konfiguration vorbereiten:
1. Separates aktives Redaktionskonto (kein Admin) in der Benutzerverwaltung anlegen.
2. Exakte eigene kanonische HTTPS-Adresse und die in ChatGPT angezeigte exakte Callback-Adresse eintragen. Die HTTPS-Adresse darf mit einem einzelnen abschließenden Schrägstrich kopiert werden; gespeichert wird die kanonische Adresse ohne Schrägstrich. Keine Pfade oder Abfragen. Der Website-Basiswert wird nur vorgeschlagen, wenn sein Host dem aktuellen Aufruf exakt entspricht. Die ChatGPT-Rücksprungadresse selbst wird nicht umgeschrieben.
3. Maximale Rechte auswaehlen, bestaetigen und privaten Speicher im zweiten Schritt initialisieren.
4. Discovery-Endpunkte sowie 401-Challenge pruefen; erst dann Connector registrieren und im separaten OAuth-Dialog freigeben.

Der private, vom Instanzpfad abgeleitete gleichrangige Ordner muss ausserhalb der Installation
und jedes oeffentlich erreichbaren HTTP-DocumentRoot liegen. Die Anwendung prueft den
DocumentRoot der aktuellen Website; die Hosting-Einrichtung darf den Ordner nicht ueber
andere virtuelle Hosts oder Verzeichnis-Aliase ausliefern. Linux: Ordner 0700 in einem nicht gruppen-/weltbeschreibbaren
Elternverzeichnis, Konfigurationsdatei und Datenbank 0600. Keine Pfadeingabe, kein aus
dem Host-Header abgeleiteter Issuer und keine automatischen Benutzer, Zugangsschluessel oder
OAuth-Grants. Der Ordner gehoert nicht in das Git oder eine Instanzsicherung. Wird der Zugriff
durch Hosting-Berechtigungen oder open_basedir verhindert, bleibt die Konfiguration gesperrt:
die bestehende Umgebungsvariablenmethode verwenden. Windows-Produktion erfordert explizite
Host-Einstellungen mit passenden ACLs; die lokale Windows-Testausnahme ist nur fuer
isolierte PHP-Loopback-Tests. Jede vorhandene Host-OAuth-Umgebungsvariable hat Vorrang,
unvollstaendige Einstellungen fallen nicht still auf die Datei zurueck. Die Browser-Konfiguration
ist nicht nachtraeglich im CMS ueberschreibbar; bei Aenderung zuerst Verbindungen widerrufen
und die externe Konfiguration kontrolliert durch den Host-Administrator neu vorbereiten.
