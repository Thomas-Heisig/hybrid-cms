# CMS-Roadmap und To-do

Stand: 20. Dezember 2026. Abgeleitet aus dem [Website-Vergleich](website-vergleich.md) und dem tatsächlichen Git-Stand. `[x]` bezeichnet den konkret genannten, vorhandenen Umfang, nicht die Vollständigkeit des gesamten Themenbereichs. Der bestehende Funktionskatalog steht weiter unten.

## Nächste Umsetzungsschritte

### P0 · Redaktion und betriebssicherer Kern

- [ ] **Freigabecheck und Vorschau:** Überschriftenfolge, Linktexte sowie informative und dekorative Bilder prüfen; Alt-Text gezielt anfordern, dekorative Bilder korrekt mit leerem Alt-Text ausgeben. Erklärende Hinweise statt pauschal behaupteter Konformität; Tastatur, Fokus und Mobilansicht manuell testen.
- [ ] **Strukturierte Inhalte und wiederverwendbare Blöcke:** Themen, Quellen, Downloads, Galerie, Kontakt, Öffnungszeiten/Schließtage und Hervorhebungen als Felder. Inhalt nur einmal erfassen; HTML, REST, JSON-LD und gegebenenfalls statischer Export lesen dieselbe freigegebene Sicht.
- [ ] **Redaktionssicherheit:** gespeicherte Fassungen, Vergleich, Wiederherstellen als Entwurf, geprüfte Slug-Weiterleitungen sowie Vorschau ohne Veröffentlichung.
- [ ] **Daten und Wiederherstellung:** versionierter Export/Import für JSON, SQLite und MariaDB/MySQL mit Vorabprüfung, Sicherung, Abgleich und getestetem Rückweg. Keine stillen Fallbacks oder Kopien zwischen Installationen.

### P1 · Auffindbarkeit, Module und Zusammenarbeit

- [ ] **Suche & Bibliothek:** Volltext, Themenfilter, Glossar, verlässliche Kapitel- und Quellenverweise; Entwürfe bleiben aus Index, Sitemap und API.
- [ ] **Medien & Dateien:** Metadaten und Bildvarianten, Rechte und Alt-Texte, Galeriefilter mit korrektem Ergebniszähler, kontrollierte PDF-Downloads, getrennte private und öffentliche Dateien.
- [ ] **Zeit und Personen:** terminierte Hinweise mit Gültigkeit und Archiv, getrennte Rollen, Freigaben, nachvollziehbare Änderungsereignisse und Auskunft über derzeit öffentliche Inhalte.
- [ ] **Datenblöcke:** Kennzahlen, Rechner und Tabellen mit Quellen, Stichtag, Einheiten, Eingabeprüfung und nachvollziehbaren Annahmen. Händisch gepflegte Texte und Ergebnisse klar unterscheiden.
- [ ] **Sites getrennt halten:** wiederverwendbare Layouts und Module; pro Website eigene Daten, Medien, Secrets, Rollen, Preview und Veröffentlichung. Mandanten nur mit geprüften Grenzen.

### P2 · Integrationen nach Bedarf

- [ ] Erweiterungsmodule für Recherche, Lernspiele, Portale oder Geschäftsabläufe über klare Schnittstellen. Private Kundendokumente, Personal, Rechnungen und Gesundheitsdaten gehören nicht in die öffentliche Inhalts-API.
- [ ] KI-Vorschläge zunächst als Entwurf, mit Quellen, menschlicher Freigabe und Audit. Kein autonomes Publizieren.
- [ ] Optional: GraphQL, Push-Webhooks, Personalisierung, Edge-Auslieferung oder zentrale Mandantenverwaltung erst nach Bedarf und nach Freigabe des Kernbetriebs.

## Vollständiger Funktionskatalog

## 1. Content-Modellierung & Redaktion

- [ ] Strukturierte Inhalte ausbauen: Statt nur der festen Inhaltstypen `page`, `post` und `project` konfigurierbare Content-Types, Custom Fields, Relationen und Taxonomien unterstützen.
- [ ] Wiederverwendbare Content-Blöcke, Fragmente, Komponenten und Templates ergänzen.
- [ ] Visuellen Editor mit Page-Builder und Inline-Editing bereitstellen.
- [ ] Redaktionelle Entwurfsfunktionen ergänzen: Vorschau, Versionshistorie, Diff, Rollback und Papierkorb. Entwürfe und manuelles Veröffentlichen sind bereits vorhanden; die Versionsnummer dient derzeit nur der Konflikterkennung.
- [ ] Geplantes Veröffentlichen und automatisches Ablaufen von Inhalten ermöglichen.
- [ ] Content-Lifecycle um Prüfen, Freigeben und Archivieren erweitern. Erstellen, Entwurf und manuelles Publizieren sind bereits vorhanden.
- [ ] URL-/Slug-Management ausbauen: Slugs sind nach dem Anlegen noch schreibgeschützt. Optionale Canonical-URLs sind vorhanden; Redirect-Verzeichnis, Alt-URL-Import, 301/410 und Vermeidung von Umleitungsketten fehlen.
- [ ] SEO-Felder und Metadaten in den Redaktionsworkflow integrieren.

## 2. Architektur & Ausspielung

- [x] Hybriden Einstieg umsetzen: serverseitiges HTML, optionale öffentliche REST-Lese-API und statische Lese-Demo aus derselben Anwendung. Die Demo nutzt separate, fiktive Daten.
- [x] [REST-Lese-API v1](content-api.md): freigegebene Metadaten, Seitenfilter und begrenzte Abfragen; standardmäßig deaktiviert.
- [ ] Optional: API-Vertrag dokumentieren (z. B. OpenAPI) und stabile Client-Integration ergänzen; GraphQL erst bei einem konkreten Bedarf. Schreib-API erst nach Rollen, Audit und Freigabe.
- [ ] Webhooks, SDKs und eine CLI für redaktionelle und Integrationsaufgaben ergänzen. Vorhanden sind nur Installations- und Passwort-CLI-Befehle.
- [ ] Inhalte für weitere Kanäle wie Apps, Kiosk, E-Commerce, Newsletter und Social Media ausspielbar machen.
- [ ] Statischen Export der geprüften GitHub-Pages-Demo zu einem allgemeinen, explizit freigegebenen Export entwickeln. ISR, Edge-Auslieferung und CDN sind optionale Ausbaustufen.
- [ ] Caching sowie gezielte Cache-Invalidierung einführen.
- [ ] Vorschau für Headless-Frontends ermöglichen.
- [ ] Zentrale Content-Quelle und/oder Content Federation unterstützen.

## 3. Workflow & Zusammenarbeit

- [ ] Benutzerkonten mit Rollen- und Rechteverwaltung (RBAC) ergänzen. Derzeit gibt es eine einzelne gemeinsame Admin-Anmeldung.
- [ ] Teams, Zuständigkeiten und getrennte Mandantenbereiche einführen.
- [ ] Freigabeprozesse, Vier-Augen-Prinzip und redaktionelle Aufgaben unterstützen.
- [ ] Kommentare, Mentions und Benachrichtigungen ergänzen.
- [ ] Redaktionskalender bereitstellen.
- [ ] Audit-Log und Aktivitätshistorie für redaktionelle Änderungen einführen.
- [ ] Echtzeit-Kollaboration ermöglichen (optional).

## 4. Medien & DAM

- [ ] Media Library für Bilder, Videos und Dokumente bereitstellen.
- [ ] Medien-Metadaten, Tags, Alt-Texte und Focal Points verwalten.
- [ ] Bildoptimierung, responsive Bilder, WebP/AVIF und Lazy Loading unterstützen.
- [ ] DAM-Integration ermöglichen.
- [ ] Medienrechte, Versionen und Nutzungshistorie verwalten.

## 5. Mehrsprachigkeit & Lokalisierung

- [ ] Locales und Märkte verwalten.
- [ ] Mehrsprachige URL-Strukturen und hreflang unterstützen.
- [ ] Übersetzungsworkflows bereitstellen.
- [ ] Translation Memory und optionale Maschinenübersetzung integrieren.
- [ ] Marktspezifische Inhalte, Preise, Währungen und Taxonomien ermöglichen.

## 6. SEO, Barrierefreiheit & Performance

- [x] [Schema.org-JSON-LD und Canonical-URLs](structured-data.md) aus veröffentlichten CMS-Inhalten; ohne konfigurierte HTTPS-Basisadresse aus.
- [ ] Schema.org je Inhaltstyp erweitern; strukturierte Felder nachvollziehbar pflegen und mit dem HTML abgleichen.
- [ ] Sitemap, robots.txt und Open Graph ergänzen; kanonische URLs sind auch unter Content-Modellierung & Redaktion erfasst.
- [ ] WCAG-Unterstützung, Alt-Text-Pflichtfelder und Accessibility-Checker bereitstellen.
- [ ] Core Web Vitals und Performance-Monitoring integrieren.
- [ ] Broken-Link-Checker ergänzen.
- [ ] SEO-Assistent in den Redaktionsprozess integrieren.

## 7. Sicherheit, Datenschutz & Compliance

- [ ] SSO (SAML/OIDC), MFA und SCIM unterstützen.
- [ ] Passwortpolitik und IP-Allowlist ergänzen. Session-Cookies, Inaktivitätsablauf und Anmeldebegrenzung sind bereits teilweise vorhanden.
- [ ] Verschlüsselung und zentrales Secrets-Management für die erforderlichen Daten und Dienste ausbauen. Datenbankzugangsdaten werden derzeit außerhalb des Webroots konfiguriert.
- [ ] DSGVO-Funktionen für Consent, Löschung, Retention und Anonymisierung ergänzen.
- [ ] Unterstützung und nachvollziehbare Prüfpunkte für NIS2, DORA und den EU AI Act erarbeiten.
- [ ] Vulnerability-Scanning und einen Prozess für Sicherheitsupdates einführen.
- [ ] Datenresidenz-Optionen für EU-Hosting, On-Premises und souveräne Cloud anbieten.
- [ ] Backups, Disaster Recovery, Monitoring und Auditierbarkeit umsetzen; Betrieb und Audit-Log sind auch unter Workflow & Zusammenarbeit und Extensierbarkeit & Betrieb erfasst.

## 8. Integrationen & Automatisierung

- [ ] Integrationen für CRM, PIM, DAM, E-Commerce und Marketing-Automation ergänzen.
- [ ] CDP, Analytics, Tag Manager, Formulare und Payments integrieren.
- [ ] Event-Bus und standardisierte Integrationsereignisse bereitstellen.
- [ ] Workflow-Automatisierung und Business Rules ermöglichen.
- [ ] Import-, Export- und Migrationstools bereitstellen. Ein sicherer, getesteter Datenwechsel ist derzeit noch manuell zu planen.

## 9. KI-Funktionen

- [ ] KI-Assistenz für Texte, Bilder, Übersetzungen, Alt-Texte und Tagging ergänzen.
- [ ] Semantische bzw. vektorisierte Suche bereitstellen.
- [ ] Chatbots und KI-Assistenten integrieren.
- [ ] MCP-/agentische Steuerung mit Governance unterstützen.
- [ ] Human-in-the-loop mit Freigaben, Kontrolle und Nachvollziehbarkeit umsetzen.
- [ ] Rechte- und Compliance-Prüfungen für KI-generierte Inhalte ergänzen.

## 10. Suche, Personalisierung & Analytics

- [ ] Volltext- und Facettensuche bereitstellen.
- [ ] Semantische Suche ergänzen.
- [ ] Segmente, Personalisierung und Empfehlungen unterstützen.
- [ ] A/B-Tests und Experimente ermöglichen.
- [ ] Analytics-Dashboards bereitstellen.
- [ ] Content-Performance und Conversion-Tracking integrieren.

## 11. Multisite & Mandantenfähigkeit

- [ ] Mehrere Websites, Marken und Länder zentral verwalten. Multisite ist derzeit nicht enthalten.
- [ ] Mandanten mit getrennten Rechten und Datenräumen unterstützen.
- [ ] White-Label und Theme-Verwaltung ermöglichen.
- [ ] Ein Design-System mit wiederverwendbaren Komponenten etablieren; wiederverwendbare Content-Bausteine sind auch unter Content-Modellierung & Redaktion erfasst.

## 12. Extensierbarkeit & Betrieb

- [ ] Plugin-/Extension-Ökosystem und Marktplatz ermöglichen.
- [ ] Custom Code und isolierte Plugins mit Sandboxing unterstützen.
- [x] PHP-Lint, HTTP-Verhalten mit JSON/SQLite/MariaDB, API- und JSON-LD-Prüfungen sowie reproduzierbarer Pages-Demo-Build in GitHub Actions.
- [ ] Für echte Installationen einen vom Demo-Deploy getrennten Release-, Sicherungs- und Rollback-Prozess dokumentieren. Live-Verifikation muss erwarteten Inhalt und kanonischen Host prüfen, nicht bloß HTTP 200.
- [ ] Staging- und Produktionsumgebungen definieren und betreiben.
- [ ] Container/Kubernetes, horizontale Skalierung und Multi-Region-Betrieb unterstützen.
- [ ] Monitoring, Logging, APM und Uptime/SLA etablieren.
- [x] [Dokumentationsverzeichnis](README.md) mit [Hilfe](help/README.md), Website-Vergleich und Roadmap anlegen.
- [ ] Redaktionelle Hilfen, bebilderte Bedienwege, Fehlerdiagnose und Support-/Beitragsleitfäden ausbauen.
