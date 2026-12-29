# Roadmap: echte Funktionsmodule und Plugin-System

## Ausgangslage und Grundsatz

Der Split-Core hat bereits ein geprüftes Erweiterungsregister mit vier deklarativen Fähigkeiten (Hinweis, Footer-Notiz, API-Info und Admin-Link), Prüfsummen, Aktivierungsstatus pro Website und Audit. Versionierte Katalogfassungen können gemeinsam vorliegen; die installierte Auswahl bleibt am geprüften Manifest-Hash festgehalten. Der Split-Core prüft deklarative Versionsabhängigkeiten und Zyklen vor Zustandsänderungen, ermöglicht explizite Rückkehr zu kompatiblen geprüften Fassungen und zeigt Voraussetzungen im Plugin-Backend. [Bedienung und Grenzen](../features/extensions/erweiterungen.md#split-core-versionierte-module-und-abhängigkeiten). Drittanbieter können als lokal geprüfte, ausdrücklich freigegebene [portable Adapterpakete](../features/extensions/erweiterungen.md#drittanbieter-portable-plugin-pakete-im-split-cms) hinzugefügt werden; Originalarchive werden weder entpackt noch zur Codeausführung übernommen. Das ist eine tragfähige Sicherheitsbasis, aber weiterhin kein ausführbarer Modul-Lifecycle. Die älteren und die Split-CMS-Pfade dürfen nicht zwei unabhängig weiterentwickelte Plugin-Systeme bilden.

**Core bleibt obligatorisch:** Router, Benutzer/Authentifizierung/Rollen und Mandantenisolation, Content-Versionen und Publikationskontrolle, Medienbasis einschließlich Rechteprüfung, Datenbankadapter, Formular-/API-Sicherheit, Updates/Sicherung/Rollback, gemeinsame Suche/SEO, Audit und einheitliches Admin-Shell. Themes definieren Layout, Typografie, Navigation, Darstellung und Tokens; Inhalte, Quellen, Stammdaten und Beziehungen kommen aus dem CMS. Keine firmenspezifischen Daten im öffentlichen Core.

## Plugin-Paketvertrag (Phase 1)

- Eigenständige ID, SemVer, Core-API-Kompatibilität, Lizenz/Autor, explizite Abhängigkeiten, Konflikte, Berechtigungen und sitebezogene Einstellungen.
- Geprüfter Katalog mit festgelegten Repository-Quellen, Release/Branch und unveränderlicher Paket-Prüfsumme; Installation zunächst aus vertrauenswürdigen gebündelten PHP-Modulen. Kein dynamisches Include aus Datenbank, kein eval, keine unkontrollierten Downloads.
- Registrierte, typisierte Erweiterungspunkte: öffentliche Blocktypen (plugin:block mit validiertem JSON), Admin-Menü und Tabs, Ereignisse (Publish, Formulareingang), sichere öffentliche GET-API/registrierte Admin-Aktionen, versionierte Datenmigrationen, Lifecycle.
- Routen, Assets, CSS-Tokens, Konfiguration und Modul-Datenraum werden eindeutig deklariert, mit unabhängigen Berechtigungen und CSRF. API und MCP sind scoped. Geheimnisse ausschließlich separat und lokal geschützt.
- Installation/Update zunächst Dryrun: Kompatibilität, Hash, Rechte, Sicherung, Migrationsplan, konfliktfreie atomare Aktivierung. Deaktivierung entfernt Navigation/Routen/Blöcke, erhält Inhalte und Daten (Fallback); Deinstallation löscht Daten nicht still. Wiederherstellung und erneute Aktivierung getestet.
- Für externe Programme später getrennte Prozess-Sandbox mit explizitem IPC/Capabilities; PHP im selben Prozess ist kein verlässliches Sicherheits-Sandboxing. Marketplace erst nach überprüfbarem Paket- und Berechtigungsmodell.

## Priorität und Abhängigkeiten

| Phase | Modul | Funktion und Grenze |
|---|---|---|
| P0 | Modul-Registry v2 | Lebenszyklus, kompatible Manifeste, Routen/Block-/API-Registry, scoped Service-Verträge, Migrationen, Isolation, Update- und Rollback-Tests |
| P1 | Beratungs- und FAQ-Assistent | Regelbasierte konfigurierbare Wissensdatenbank, anonyme Suche; keine unnötige Speicherung freier Anfragen |
| P1 | Formulare & Redaktionseinsendungen | Bestehende Formulare und private Uploads kapseln; moderierte Vorschläge, sichere CRM-Bridge über minimale idempotente Events statt Zugriff auf private DB |
| P1 | Atlas & Zeitreise | Ortsdaten, Kartenlayer, Geocodes, Ereignisdatum, Filter, verknüpfte Chronik; bestehende Module kapseln, nicht duplizieren |
| P1 | Forschungsarchiv | Quellen, Literatur-/Personenverzeichnis und Evidenz-Verknüpfungen, Rechte- und Publikationsgate |
| P1 | Fachbibliothek | Kapitelbaum, Lernpfade, Glossar, Zitate, Quiz, Formelblock, öffentliche vs. private Hierarchien |
| P1 | Rechner & Szenarien | Typisierte numerische Funktionen, Parameter/Einheiten, versionierte Modelle, reproduzierbare Ergebnisse |
| P1 | Datenregister & Indikatoren | Quellenbasierte Datensätze, Stichtag, Definition, Einheit, Version, Prognose/Schätzung deutlich gekennzeichnet; Diagramme und Indikatoren |
| P2 | Medienreportage & Portfolio | Freigegebene Projekte, Referenzen, Audio/Video, Transkripte, Galerie; Medienrechte im Core |
| P2 | Themenwerkstatt & Routen | Aufgaben, Touren, private Einreichungen/GPS mit Zustimmung; externe Kartenlink-Adapter |
| P2 | Wissenschaftliche Editionen | Zitate, Quellen, Versionen, PDF/CSV aus geprüftem Snapshot, stabile Editions-Links |
| P2 | Produkt-/Materialfinder | Nur ausdrücklich öffentliche Produktinformationen, Filter und Beratung; keine internen Einkaufsdaten/Bestände |
| P3 | Termin-Anfragen und private App-Brücken | Freiwillige, datensparsame Anfragen; getrennte Anwendungsgrenzen/Identity; kein automatischer Zugriff auf Geschäftsdaten |
| P3 | Rechts-/Lizenzworkflow | vorhandene Freigaben, Korrespondenz und Quellenbezüge kapseln, weiterhin keine automatische Rechtefreigabe |

## Abnahmekriterien pro Modul

- Core/Theme/Blockdaten bleiben austauschbar; Plugin aktiv und inaktiv, Update, Rollback, Datenmigration und Mandantentrennung werden getestet.
- Sämtliche Seitentypen funktionieren lokal und im Web; kein proprietärer Projektname in neutralen Programmdateien. UI: responsive, Tastatur, Kontrast, lesbare Fehlermeldungen, eindeutige Admin-Navigation.
- Keine Datenverluste beim Umschalten. Fallback für veröffentlichte Blöcke nach Deaktivierung.
- Direkte URLs, externe Weiterleitungen, Rechteprüfungen, API- und MCP-Scopes, fehlgeschlagene Migrationen sowie bösartige Eingaben abdecken.
- Keine Zugangsdaten, Mail-Korrespondenz oder private Geschäftsdaten im Git- oder Programmpaket.

## Migrationsreihenfolge

Erst gemeinsame Modul-Registry, dann vorhandene funktionsfähige Module anhand der Abhängigkeiten kapseln und separat testen. Bestehende Sites erst nach trockenem Content-/Medien-/Slug-/Rechteabgleich auf den gemeinsamen Core umstellen. Private Anwendungsbereiche bleiben eigene Anwendungen. Kein Big-Bang-Import, keine konkurrierenden Systeme und kein stiller Speicher-Fallback.
