# Versionsgebundene Inhaltsdarstellung

Unter **Redaktion → Inhalte → Bearbeiten → Seitendarstellung** bestimmt die Redaktion
die Darstellungsform einer einzelnen Inhaltsversion. Die Rolle des Inhalts und das
globale Theme ändern sich dadurch nicht. Zuerst Textänderungen speichern, dann die
Seitendarstellung als Entwurf speichern. Vorschau, Veröffentlichung, Vergleich und
Wiederherstellung nutzen den bestehenden Versionsverlauf.

- Standard und Leseseite: bestehender Artikelrenderer.
- Übersicht: Inhaltsverzeichnis aus den vorhandenen Überschriften.
- Bibliografie: nummerierte Einträge in der vorhandenen Textreihenfolge,
  optional mit Suche, Buchstabenregister und erkennbaren Abkürzungserläuterungen.
  Unstrukturierte Texte bleiben vollständig lesbar; die Suche wird nur bei
  verfügbarem JavaScript eingeblendet.

Die Einleitung ist optional und ersetzt nur die öffentliche Kurzbeschreibung
im Kopf der Detailseite. Die Layoutoptionen werden mit dem Inhaltsdatensatz
versioniert (Metadatenfeld `native_page_layout`), nicht in einer zweiten
Konfigurationsdatei. Unbekannte ältere Felder und Layouttypen bleiben erhalten;
nicht unterstützte Darstellungsformen fallen öffentlich auf die Standardanzeige
zurück. Die Bearbeitung ist geschützt, optimistisch versioniert und verändert
keine bestehenden Texte, Beziehungen oder Medienzuordnungen. Die Freigabe und
Rechteprüfung der Medien bleibt unverändert.

Regressionen: `php tests/content-layout.php` und
`node --test tests/content-layout.cjs`. Geprüft werden unter anderem
Entwurf/Publikation, Wiederherstellung, ungültige Daten, alte Metadaten,
Bilderrechte, HTML-Escaping und die barrierearme Bibliografiesuche.