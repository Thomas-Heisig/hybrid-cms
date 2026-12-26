# Wartungszugang über MCP

Der neue, neutrale Endpunkt `public/mcp.php` nutzt **dieselbe split-CMS-Redaktion** wie der Browser. Es gibt keine zweite Inhaltsdatenbank und keinen SQL-, FTP-, Shell- oder beliebigen Dateizugriff. Das alte Standort- oder WordPress-Zugangsformat wird weder gelesen noch automatisch übernommen.

## Funktionen

- `content:read`: Inhalte und Fassungen suchen/lesen, Beziehungen und Quellen lesen, Inhaltstypen, Text-/Strukturvorschau ohne Speichern.
- `content:draft`: neue Entwürfe, versionierte Änderungen und Wiederherstellung älterer Fassungen als Entwurf. Die aktuelle Versionsnummer ist bei Änderungen zwingend. Medien/Felder bleiben beim Textupdate unverändert; die bestehenden nativen Regeln bleiben aktiv.
- `content:review`: die aktuelle Entwurfsfassung zur Prüfung anfragen, **nicht** selbst freigeben.
- `content:publish`: ausdrücklich einzeln veröffentlichen, nur mit bestätigtem Aufruf und der erwarteten Version; native Freigabe-, Pflichtfeld- und Textprüfungen bleiben wirksam. Diese Berechtigung erst erteilen, wenn sie wirklich benötigt wird.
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

   Die einmalige Ausgabe nicht aufzeichnen, nicht als CLI-Argument an andere Programme übergeben, nicht in Repository, Chat oder E-Mail kopieren. Der Grant enthält nur den SHA-256-Prüfwert eines kryptographisch zufälligen Schlüssels, Ablaufzeit, Konto- und Instanzbindung. Beim Ersetzen gilt der bisherige Schlüssel nicht mehr. Die Datei wird mit 0600 atomar geschrieben. Ohne geprüften Grant bleibt der Endpunkt gesperrt. Kennwortwechsel, Kontodeaktivierung oder Admin-Erhebung invalidieren die Delegation ebenfalls.
4. Über HTTPS mit einem MCP-Client verbinden, der einen geheim gehaltenen Bearer-Header unterstützt. Endpunkt im produktiven DocumentRoot `https://<domain>/mcp.php`. Keine Cookies oder Browser-Origin, kein CORS. PHPs lokaler Entwicklungsserver darf nur auf Loopback laufen. Unterstützt wird der stateless Streamable-HTTP-JSON-Transport (Protokollversionen 2025-03-26, 2025-06-18 und 2025-11-25), kein SSE; maximal 512 KiB pro Anfrage. Ein Host kann Rate-Limits ergänzen. TLS muss vom Server selbst als aktiv gekennzeichnet sein.

   Codex-Konfiguration (lokale Umgebungsvariable mit Schlüssel, **nicht** in Git):

   ```toml
   [mcp_servers.hybrid_cms]
   url = "https://<domain>/mcp.php"
   bearer_token_env_var = "HYBRID_CMS_MCP_TOKEN"
   ```

   Eine native ChatGPT-/Dot-App benötigt zusätzlich eine dort zugelassene Connector-Registrierung und Authentifizierung; dieser Endpunkt registriert keine App, emuliert kein OAuth und behauptet keine bereits aktive Dot-Verbindung. Eine Connector-Installation und der echte HTTPS-Abnahmetest sind separat mit dem Eigentümer durchzuführen.
5. Als Erster Test `initialize`, danach `tools/list` und `maintenance_status`: nur gewählte Werkzeuge dürfen erscheinen, anonyme Requests 401. Änderungen erst in einer getrennten Testinstanz testen.

## Widerruf, Audit und Sicherung

Adminseite: „Zugang widerrufen“; alternativ `php core/bin/manage-mcp-token.php revoke` in der konfigurierten Umgebung. Kein Neustart erforderlich. Neu eingehende Requests werden sofort abgelehnt; bereits laufende dürfen enden. Bei Wiederherstellung wird ein neuer Zugang ausgestellt, keine alte Zugangskonfiguration kopiert. Ein Programmupdate darf den hostlokalen Grant nie exportieren oder überschreiben.

Der zusätzliche MCP-Audit schreibt nur Werkzeugname und Ereignis-ID, nicht Argumente, Inhalte oder Schlüssel. Native CMS-Audits und Zugriffsprüfungen bleiben erhalten. Bei einem Fehler nach einem möglichen Schreibvorgang zuerst den Datenstand und die Version lesen; keine blinden Wiederholungen.

## Abnahme

`python3 tests/mcp-transport.py` startet eine frische temporäre SQLite-Instanz mit synthetischen Konten, echtem PHP-HTTP, separatem Grantverzeichnis und echten CMS-Funktionen. Prüft Authentifizierung, Protokoll, Origin, Größenlimit, Umfang, Rotation, Revocation, Vorschau, Versionen, Konflikte, unabhängige Freigabe, Publikation und Audit. Niemals mit einer bestehenden Datenbank starten.

Protokollreferenz: https://modelcontextprotocol.io/specification/2025-06-18/basic/transports
