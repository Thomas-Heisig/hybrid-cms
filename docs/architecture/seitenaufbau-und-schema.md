# Seitenaufbau aus dem Gandrikesarde-Pilot

Hybrid CMS übernimmt den allgemeinen Navigationsaufbau: Startseite, Themen,
Sammlungen, Bibliothek, Chronologie und Suche. Brotkrumen verbinden Listen und
Detailseiten ohne JavaScript. Die Suche verlinkt zusätzlich die wichtigsten
Einstiege. Die dynamische Sitemap enthält diese öffentlichen Sammelrouten
sowie die freigegebenen Detailseiten. Die statische Demo führt weiterhin
nur tatsächlich exportierte Seiten auf.

## Daten- und Inhaltsschema

- **Klassische Inhalte:** Seiten, Beiträge und Projekte behalten ihre Adressen,
  Inhaltsfassungen und Veröffentlichungszustände.
- **Strukturierte Inhalte:** Themen, Quellen, Kapitel und weitere bestehende
  Datentypen sowie ihre Beziehungen bleiben getrennt von der Darstellung.
- **Darstellung:** Breadcrumbs und Navigationswege ändern keine Inhalte, keine
  Themenzuordnung und keinen Speicherstand. JSON, SQLite und MariaDB behalten
  dasselbe bestehende Schema; kein Import oder Datenumbau ist erforderlich.
- **Projektabhängig:** Historische Ortskategorien, reale Bildrechte,
  WordPress-Zuordnungen, Rechtstexte und vorhandene Zugangsdaten bleiben im
  Projekt. Ein Layout stellt keine rechtliche Prüfung dar.

## Rechtliche Dokumente getrennt halten

Veröffentlichte klassische Seiten lassen sich in der installationsspezifischen
Datei `config/legal-pages.json` in gewünschter Reihenfolge referenzieren,
beispielsweise als `["impressum", "datenschutz"]`. Die Übersicht und der
Fußzeilenlink erscheinen nur, wenn mindestens eine dieser Seiten veröffentlicht
ist. Die Dokumente bleiben an ihren vorhandenen Adressen und nutzen den
normalen Freigabeablauf. Entwürfe, zurückgezogene Seiten und fremde Texte werden
nicht übernommen. Ohne Konfiguration bleibt `rechtliches.php` nicht verfügbar.
Die Datei ist Teil der Projektkonfiguration, nicht der Datenbank.
