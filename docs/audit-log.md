# Auditprotokoll: Kategorien und Filter

Das Auditprotokoll ist ausschließlich für Administratoren sichtbar und wird über **Verwaltung / Auditprotokoll** erreicht. Es zeigt standardmäßig 25 statt 50 Ereignisse pro Seite. Die Optionen 10, 25, 50 und 100 ändern nur die serverseitige Seitengröße. Die Auswahl der Kategorie, kombinierte Filter und die Navigation ändern oder löschen keine gespeicherten Ereignisse.

## Orientierung

- Redaktion & Inhalte: Erstellung, Bearbeitung, Veröffentlichung, Archivierung, redaktionelle Freigaben, Verknüpfungen und Quellenbearbeitung.
- Medien & Rechte: Medien-Uploads, Metadaten, Archivierung, Rechteprüfung und Rechteanfragen.
- Gestaltung & Website: Themen, Design, Navigation, Layout und Website-Einstellungen.
- E-Mail & Kontakt: Versandversuche, Kontakte und Themenwerkstatt.
- Benutzer & Sicherheit: Anmeldung, Benutzerkonten, Zugriff, API und MCP.
- Betrieb & Updates: Programmeinstellungen, Plugins, Rechner, Synchronisierung, Sicherung und Updates.
- Sonstige / historisch: Ereignisse mit bislang unbekanntem Aktions-Namensraum. Keine alten Ereignisse verschwinden wegen der neuen Kategorien.

Die Kategorien werden aus dem ursprünglichen Aktionspräfix abgeleitet und nicht in die Auditdaten geschrieben. Die Zähler beziehen sich auf die aktuelle Suche, Personen-, Aktions- und Datumsfilter, wobei die Kategorien selbst als zusätzliche Wahl verfügbar bleiben. Die Ereignisübersicht zeigt eine verständliche Bezeichnung, die ursprüngliche Aktion, Zeitstempel in UTC, Person/System und Objekt. Öffne eine Zeile für die wichtigsten Details; die separate Ereignisdetailseite enthält auch die unveränderliche Ereignis-ID und kann zur gefilterten Liste zurückkehren.

## Filtern und Schutz

Suche über Aktion, Person, Objekt-ID/-Art und gespeicherte Details; `%`, `_` und `!` werden als normale Zeichen behandelt. Kategorie, exakte Aktion, Person/System, Datum von/bis (UTC), neueste/älteste zuerst und Seitengröße lassen sich kombinieren. Die Filteroptionen sind auf die aktuelle Suche und den Zeitraum begrenzt. Alle Filter bleiben beim Seitenwechsel und in der Detailansicht erhalten. Unbekannte oder nicht zur Instanz gehörende Ereigniskennungen sind nicht erreichbar.

Die Seite lädt nur die aktuelle begrenzte Ereignisliste. Detailtext wird auf derselben Seite bis zur definierten Vorschaugrenze angezeigt; umfangreiche Details werden über die separate Detailseite geprüft, ebenfalls mit einer Größenbegrenzung. Der vollständige Originaldatensatz bleibt dabei unverändert gespeichert. Ungültige historische JSON-Details werden gekennzeichnet, ohne sie als HTML zu interpretieren. Offensichtliche Zugangsdatenfelder (Passwörter, Token, Secrets etc.) werden nur für die Anzeige verborgen. Protokolldaten sind weiterhin vertraulich, kein Export oder öffentlicher Zugriff wurde eingerichtet.

## Tests

`php tests/audit-log.php` prüft Kategorien, unbekannte historische Aktionen, kombinierte Filter, stabile serverseitige Seiteneinteilung, literal behandelte Suchzeichen, Detailansicht, Instanz- und Admin-Grenzen, maskierte HTML-Ausgabe und unveränderte Auditdaten in einer künstlichen Datenbank. `php tests/backend-page-tabs.php` prüft die tatsächliche Backend-Seite und die ausdrücklich gewählte 50er-Seitengröße, ohne die neue 25er-Standardeinstellung zu ändern.
