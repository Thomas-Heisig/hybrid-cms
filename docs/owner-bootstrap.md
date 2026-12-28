# Einmalige Eigentümer-Einrichtung auf einem neuen Split-CMS

**Standard: deaktiviert.** Ohne eine ausdrücklich extern bereitgestellte, kurzlebige private Freigabe antwortet `/owner-bootstrap.php` mit 404. Es gibt keine öffentliche Registrierung, kein allgemeines Reset-Portal und keinen Import von Anmeldedaten anderer Websites. Die reguläre CLI-Ersteinrichtung bleibt verfügbar. Die neue Webfunktion ist für Betreiber vorgesehen, die ihr Kennwort selbst am Telefon eingeben müssen und auf dem Shared Hosting keine sichere CLI-Oberfläche haben.

## Voraussetzungen und Einrichtung

- Frische, bereits initialisierte Installation mit eigenen `cms.sqlite`, `content.sqlite` und eigener Site-ID. Keine Benutzer (auch keine deaktivierten), keine Rollen-Zuordnungen und keine bisherige Audit-Historie außer etwaigen Bootstrap-Versuchen. Ein bestehender Betrieb wird niemals für diese Funktion geöffnet.
- HTTPS muss der Webserver selbst mit `HTTPS=on`/`1` bestätigen; Client-Weiterleitungsheader zählen nicht. Kein HTTP-Fallback, auch nicht im Entwicklungsserver. Nur `public/` ist DocumentRoot; `private/config` darf weder öffentlich erreichbar noch über die Redaktion beschreibbar sein. Hostseitig keine POST-Body-Protokollierung für diesen Endpunkt (Webserver/WAF/Debug-Tools prüfen).
- Der Betreiber erzeugt **außerhalb** der Website mit einem vertrauenswürdigen Passwortmanager oder kryptografischem Zufallsgenerator einen Einmalcode aus 32 zufälligen Bytes, hexkodiert als 64 Kleinbuchstaben/Ziffern. Kein Arbeitspasswort, kein erratbarer Code. Raw-Code nur dem Eigentümer über einen sicheren privaten Weg bereitstellen; nicht in Chat, E-Mail, URL, Terminal-Historie, Logs oder Git speichern. SHA-256 vom exakten 64-stelligen Text bilden (kein Zeilenumbruch). Nur der Hash kommt in die Freigabedatei.
- Auf einem kontrollierten Rechner/Host mit CLI und der neuen Instanz: setzen Sie `CMS_INSTANCE_ROOT` und `CMS_OWNER_BOOTSTRAP_SHA256` (nur Hash) für den Prozess und rufen `php core/bin/provision-owner-bootstrap.php` auf. Die Routine akzeptiert keinen Raw-Code, legt nur den Hash ab, verwendet eine neue zufällige Freigabe-ID und 30 Minuten Gültigkeit. Sie überschreibt niemals eine bestehende Datei. Keine realen Tokens werden durch Installation oder Repository erzeugt.
- Auf dem Shared Host ohne CLI kann ein berechtigter Betreiber alternativ die unten definierte Datei **privat** per sicherer Dateiübertragung hinterlegen. Die Site-ID muss exakt der Installation entsprechen. Unix-Datei 0600; das Konfigurationsverzeichnis darf nicht gruppen-/weltbeschreibbar sein. Unter Windows entsprechende restriktive ACLs. Keine Symlinks/Junctions. Das Ablaufdatum ist maximal 30 Minuten nach Ausgabe und wird gegen die tatsächliche Serverzeit geprüft.

Format von `private/config/owner-bootstrap.json` (nur illustratives Schema, keine gültige Freigabe):

```json
{
  "schema": 1,
  "site_id": "INSTALLATIONS-SITE-ID",
  "provision_id": "32-kleine-hexzeichen-zufaellig",
  "token_sha256": "64-kleine-hexzeichen-hash",
  "issued_at": 0,
  "expires_at": 0
}
```

`issued_at`/`expires_at` sind Unix-Zeitstempel in UTC-Sekunden. Keine Platzhalter als produktive Werte verwenden. Diese dateibasierte Provisionierung ist nur für die Betreiberverwaltung; die Webseite erzeugt keine Freigaben. Der berechtigte Eigentümer öffnet anschließend direkt `https://EIGENE-DOMAIN/owner-bootstrap.php` (ohne Query-Parameter) und gibt Einmalcode, Login, Anzeigename und sein eigenes Kennwort zweimal ein. Kennwort mindestens 16 Zeichen, höchstens 72 UTF-8-Bytes. Es gibt keine automatische Anmeldung: nach Erfolg wird die anonyme Einrichtungssitzung beendet und zur regulären Anmeldung weitergeleitet.

## Sicherheitsgrenzen und Widerruf

- Sitzung nur mit Secure/HttpOnly/SameSite-Strict-Cookie, CSRF-Prüfung und eigener einmaliger, maximal zehn Minuten gültiger und an die Freigabe gebundener Nonce (POST verbraucht sie). Fehlermeldungen zeigen weder Eingaben noch Token-Hash. Der Server loggt keine Token-/Kennwortwerte; Audit enthält ausschließlich technische Freigabe-ID/Ergebnis, keine IP oder Geheimnisse.
- Höchstens 12 gültig geformte Versuche **insgesamt pro Freigabe**; auch wechselnde Clients umgehen die Grenze nicht. Missbrauch kann die Freigabe sperren; der Betreiber kann bei weiterhin frischer Installation eine alte Freigabe entfernen und einen neuen unabhängigen Code bereitstellen. Keine Rate-Limit-Ausnahme.
- SQLite `BEGIN IMMEDIATE` serialisiert Einrichtung und bestehende CLI-Ersteinrichtung. Frische Datenlage und Freigabe werden innerhalb der Transaktion erneut geprüft. Admin-Konto, Rolle und dauerhafter Verbrauchsnachweis entstehen gemeinsam; bei Rollen-/Schreibfehler wird alles zurückgenommen. Jede Wiederverwendung ist danach blockiert (auch mit noch vorhandener Datei). Keine Schemaänderung; die Audit-Tabelle dient als Verbrauchs-/Versuchsledger, nicht als zweiter Passwortspeicher.
- **Betreiber entfernt die private Freigabedatei sofort nach Erfolg oder Abbruch/Ablauf.** Das ist auch der Widerruf. Sie darf nicht in Git, Backup, Restore oder andere Website-Installationen gelangen. Vollständige Split-Backups/Restores und ZIP-Importe werden verweigert, solange eine solche Freigabedatei im betreffenden Bestand vorhanden ist. Nicht die gesamte private Konfiguration löschen. Bei verlorenem Kennwort die regulären Betreiber-Kontoverfahren verwenden, niemals den Einmalcode erneut freischalten.

Die Verfügbarkeit der Erstregistrierung ist keine Garantie für eine Hosting-/TLS-Konfiguration. Vor Freigabe die tatsächliche HTTPS-Seite sowie die Nicht-Erreichbarkeit von `/private/config/owner-bootstrap.json` aus dem Internet testen. Ablauf und Widerruf nachprüfen. Der Benutzer übermittelt sein Kennwort nur über das geschützte Formular, nicht an den Betreiber-Assistenten.

Automatisierte Abnahme: `python tests/owner-bootstrap.py` in einer materialisierten Split-Testinstallation. Der Test simuliert ausschließlich im lokalen Test-Router das serverseitige HTTPS-Flag, erzeugt synthetische Geheimnisse und separate Datenbanken; keine echten Konten oder Server werden angesprochen.
