# Gemeinsame Gestaltung – Bestandsabnahme und Ausbau

Stand Split-CMS Ende Dezember 2026. **Core, Theme, Site-Konfiguration und Inhalte bleiben getrennt.** Gemeinsame Designwerte werden einmal validiert und in der jeweiligen Site gespeichert; Theme-Wechsel verändern keine Inhalte, Medien, IDs oder Publikationsstatus.

## Vorhanden

- Website-Identität in site.json, Logo/Favicon aus freigegebenen Medien, zentrale Navigation, Footer und Startseitenbereiche in der Website-Verwaltung.
- Acht Laufzeit-Themes (sieben auswählbar, Nordlicht als Bestandsalias). Echte öffentliche Vorlagen und signierte Vorschau, alle öffentlichen Route-Typen ohne PHP-Headerwarnungen geprüft.
- Gemeinsame Design-Schemawerte für Text/Überschriftfont, Akzent und Hintergrund, Breite, Header/Layout, Sticky-Navigation, Footer, Box-/Bildform, Abstände und Lesedarstellung. Theme-Overrides bleiben getrennt.
- Seitentypen und versionierte Inhalte; vier vorhandene Inhaltslayouts (Standard, Artikel, Übersicht, Bibliografie). Start, Standardseite, Beitrag, Projekt, Themen, Suche und 404 werden tatsächlich gerendert. Das bedeutet noch nicht frei kombinierbare Vorlagen.
- Klartext- und strukturierter Editor mit blockbezogener Bearbeitung. Publikationsfassungen, Entwurf, Artikelhistorie, Wiederherstellung als neuer Entwurf und Medien-/Rollenfreigaben funktionieren; kein beliebiger PHP-Code im redaktionellen Inhalt.

## Ausbau und Abnahme

- [x] Zusatzregler für sekundäre Farbe, Text- und Überschriftgrößen, Zeilenhöhe, Links/Buttons, Seitenrand, Raster/gaps, mobile Navigation/Spalten/Abstände, Medienformat/fit, mobile Fotos, Galerie und Bildunterschrift. Validierte Auswahlwerte, keinerlei freie Skripte oder CSS-Eingabe. 136 neue + 128 bestehende Browserprüfungen in acht Themes.
- [ ] Globales Markenprofil: editierbarer Website-Titel/Claim, öffentliche Kontaktdaten, sichere Social-Links, optionales freigegebenes Beitrags-/Projekt-Standardbild. Keine internen Kontaktwerte und kein Tracking.
- [ ] Typisierte Blockbibliothek: CTA, Teaser, Listen nach Rolle/Taxonomie, Galerie, verknüpfte Inhalte; mit visueller Blockansicht, Klartext, Tastaturbedienung und gleicher öffentlicher Projektion. Einfache relevante Felder; keine 20 Designparameter pro Block.
- [ ] Vorlagenregister für Start/Standard/Beitrag/Projekt/Themen/Suche/404/Landingpage. Geprüfte Blöcke und Slots, Layoutwahl je Seitentyp, Vorschau auf allen Bildschirmgrößen sowie gleiche Daten-/Rechteprojektion bei Veröffentlichung.
- [ ] Versionierte globale Site-/Theme-Konfiguration und Wiederherstellung; Änderungen in Entwurf und geprüfter Vorschau bearbeiten, freigegebenen Stand separat veröffentlichen. Keine Änderungen ohne ausdrückliches Anwenden. Restore prüft Schema, referenzierte Medien und Versionskompatibilität.
- [ ] Responsiver Visueller Website-Editor: reale WYSIWYG-Komposition aus registrierten Slots/Blöcken, keine zweite Datenbasis, Sortierung per Maus und Tastatur, Vorschau Desktop/Tablet/Mobil, Undo/Redo, Entwurfsstatus.
- [ ] Update-sichere Child-Themes als versionierte, deklarative Overrides (Tokens/Layouts/Slots/Assets), explizite Elternversion, Konflikt- und Rollback-Prüfung. Erweiterungen und Themes als getrennte, geprüfte Pakete.
- [ ] Optionales CSS für Administratoren: eingeschränkter deklarativer Parser/Property- und Selektor-Allowlist, sitegebundene Datei, keine fremden URLs, @import, unkontrolliertes HTML oder Skript. Separate Vorschau/Freigabe/Versionierung. Alternative zuerst: typisierte zusätzliche Expert-Einstellungen.
- [ ] Template-/Code-Entwicklung ausschließlich in geprüftem Quell-Checkout oder isolierter Sandbox mit sicherem Releaseprozess; kein frei ausführbarer PHP-Editor im produktiven CMS. Rollen, Sicherung, Testinstanz und automatische Regressionen.
- [ ] Einheitliche SEO-/Social-Sharing-Darstellung, semantische HTML-Struktur und automatisierte Barrierefreiheits-/Kontrast-/Performanceprüfungen. Formulare, Datenschutz, Mehrsprachigkeit, Weiterleitungen, Newsletter, Shop/Buchungen/Analyse als Core bzw. Module, nicht in jedem Theme erneut.

Bei jedem Feature: Prüfung auf Desktop/Tablet/Smartphone, Startseite und Unterseiten, Bilder/Media-Rechte, Suchergebnis/404, Tastatur und Screenreader, Speichern/Neu-Laden mit und ohne JavaScript, Wechsel/Rücknahme, keine Datenverluste oder unberechtigten Publikationen.
