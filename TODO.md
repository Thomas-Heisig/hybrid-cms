# To-do: Modernes CMS

Die Liste enthält offene Punkte aus der Funktionsübersicht. Vorhandene Teilfunktionen sind vermerkt; sie gelten nicht automatisch als vollständige Umsetzung. Optionale Funktionen sind als solche gekennzeichnet.

## 1. Content-Modellierung & Redaktion

- [ ] Strukturierte Inhalte ausbauen: Statt nur der festen Inhaltstypen `page`, `post` und `project` konfigurierbare Content-Types, Custom Fields, Relationen und Taxonomien unterstützen.
- [ ] Wiederverwendbare Content-Blöcke, Fragmente, Komponenten und Templates ergänzen.
- [ ] Visuellen Editor mit Page-Builder und Inline-Editing bereitstellen.
- [ ] Redaktionelle Entwurfsfunktionen ergänzen: Vorschau, Versionshistorie, Diff, Rollback und Papierkorb. Entwürfe und manuelles Veröffentlichen sind bereits vorhanden; die Versionsnummer dient derzeit nur der Konflikterkennung.
- [ ] Geplantes Veröffentlichen und automatisches Ablaufen von Inhalten ermöglichen.
- [ ] Content-Lifecycle um Prüfen, Freigeben und Archivieren erweitern. Erstellen, Entwurf und manuelles Publizieren sind bereits vorhanden.
- [ ] URL-/Slug-Management ausbauen: Slugs sind derzeit nach dem Anlegen schreibgeschützt. Redirects und kanonische URLs ergänzen.
- [ ] SEO-Felder und Metadaten in den Redaktionsworkflow integrieren.

## 2. Architektur & Ausspielung

- [ ] Zielarchitektur festlegen und dokumentieren. Der aktuelle Stand rendert klassische HTML-Seiten serverseitig; Headless- und Hybrid-Ausspielung sind noch nicht umgesetzt.
- [ ] API-first-Schnittstelle mit REST und/oder GraphQL bereitstellen. Die geplante REST-Lese-API fehlt noch.
- [ ] Webhooks, SDKs und eine CLI für redaktionelle und Integrationsaufgaben ergänzen. Vorhanden sind nur Installations- und Passwort-CLI-Befehle.
- [ ] Inhalte für weitere Kanäle wie Apps, Kiosk, E-Commerce, Newsletter und Social Media ausspielbar machen.
- [ ] SSG, ISR, Edge-Auslieferung und CDN-Unterstützung ergänzen. Serverseitiges Rendering ist bereits vorhanden.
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

- [ ] Schema.org und strukturierte Daten ausgeben. Die geplante Schema.org-Ausgabe fehlt noch.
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
- [ ] CI/CD und Git-Integration über die vorhandene PHP-Syntaxprüfung hinaus ausbauen.
- [ ] Staging- und Produktionsumgebungen definieren und betreiben.
- [ ] Container/Kubernetes, horizontale Skalierung und Multi-Region-Betrieb unterstützen.
- [ ] Monitoring, Logging, APM und Uptime/SLA etablieren.
- [ ] Dokumentation, Support und Community-Angebote ausbauen.
