# Seitenaufbau und Schema: Kern und Website-Adapter

Der Kern hält Speicher, Sichtbarkeit, Suche, Vorschau, Medienformate und
Seitenrahmen gemeinsam. Eine Installation darf Navigation, Design und
projektbezogene Links über den lokal geprüften Adapter `app/site-theme.php`
ergänzen. Der Adapter ist Programmcode des Projekts, keine bearbeitbare
Inhaltsdatei. Ohne Adapter ist die neutrale Darstellung aktiv.

- **Klassische Inhalte:** Seiten, Beiträge und Projekte behalten Adressen und
  redaktionelle Fassungen. Die Vorschau verändert keinen Status.
- **Strukturierte Inhalte:** Themen, Quellen, Kapitel und Beziehungen bleiben
  unabhängig vom Layout.
- **Suche:** Ergebnisse werden nach Inhaltstyp gegliedert. Eine Installation
  kann zusätzliche Einstiege anbieten; klassische Ziele bleiben vom
  Veröffentlichungsstatus abhängig.
- **Sitemap:** Öffentliche Indexrouten und veröffentlichte Detailseiten.
  Projektadapter können geprüfte relative öffentliche Routen ergänzen.
- **Speicherung:** JSON, SQLite und MariaDB behalten das vorhandene Schema.
  Dieser Abgleich erfordert keine Datenmigration.

Für eine rechtliche Übersicht kann die Installation veröffentlichte klassische
Seiten in `config/legal-pages.json` in gewünschter Reihenfolge referenzieren,
zum Beispiel `["impressum", "datenschutz"]`. Ohne mindestens ein freigegebenes
Ziel werden Übersicht und Fußzeilenlink nicht angeboten. Projekttexte,
Bildarchive, Kennungen und Zugänge gehören nicht in den gemeinsamen Kern.
