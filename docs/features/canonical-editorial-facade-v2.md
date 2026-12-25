# Q-06 · Gemeinsame redaktionelle Fassade (experimentell)

Diese Schicht ist **noch nicht im produktiven CMS aktiviert**. Kein neuer
Datenbestand neben dem zukünftigen kanonischen Store, kein Dual-Write. Die
bisherigen URLs und alten numerischen IDs sind Herkunftsaliasse, keine
Speicherwahl. Alle Rollen benutzen dieselben Datensätze, Fassungen und
Beziehungen.

## Schnittstelle

- `editorList(facet, query)`: eine gemeinsame redaktionelle Liste; Filter nach
  Rolle/Fachfunktion, Titel und Adresse statt getrennten Tabellen.
- `editor(globalId)`: Arbeitsfassung, zuletzt veröffentlichte Fassung,
  eindeutige Schreibversion, Historie und aktuell bearbeitete Beziehungen.
- `legacyEditor(namespace, nativeId)`: aufgelöster globaler Datensatz; die
  Namensräume classic und structured sind ausschließlich alte Verweise.
- `save(globalId|null, editVersion, fields, relationships|null, actor)`:
  einheitlicher Entwurf; leere Beziehungsliste entfernt Zuordnungen,
  null behält sie; Kategorien, Themen, Orte, Navigation, Übersichtsseiten
  und Quellen sind Rollen desselben Inhalts. Veröffentlichen und
  Zurückziehen bleiben eigenständige Befehle mit Versionsschutz.
- `saveLegacy`: enger Übergangsadapter für tatsächlich bekannte gemeinsame
  Formularfelder (Titel, Text, Zusammenfassung, Typ, Format, Layout,
  Bild, Ziel, Attribute). Unbekannte Felder und Status werden abgewiesen.
  Der Adapter erwartet bereits globale Beziehungs-IDs und den kanonischen
  Änderungstoken. Kein blinder numerischer Alt-ID-Cast.
- `publicRoute`: exakte historische Routen und Redirects sowie die künftige
  kanonische Adresse `/index.php?inhalt=<slug>`. Die neue URL ist erst nach
  der späteren Router-Anbindung erreichbar. Kollisionen alter Namensräume
  bleiben getrennt. Nur veröffentlichte Fassungen sind lesbar.
- `publicList(facet, relatedTo, relation)`: Auswertung eines gemeinsamen
  veröffentlichten Snapshots; Vorwärts-/Rückwärts-Beziehungen für
  Themen-/Kategorien-/Ortsübersichten und Navigation. Arbeitsfassungen,
  Arbeitsbeziehungen und zurückgezogene Ziele sind nicht sichtbar.

Die Fassade ist ein interner Baustein. Es gibt keinen neuen öffentlichen
Endpoint, keine Benutzerkennung, die Authentifizierung ersetzt, und keine
Annahme, dass ein übergebener actor eine Berechtigung besitzt.

## Noch nicht umgestellt

Der heutige StarterStorage, klassische und strukturierte Admin-Controller,
Formulare einschließlich spezieller Metadaten, Medienrechte und Uploads,
manuelle Freigabechecks, Vorschau, Revisionswiederherstellung, HTTP-Router,
Suche, Schema, Chronologie-/Kartendarstellung, Navigation-/Sammlungs-
generatoren, Sitemap, Backup-/Import-/Export, APIs/MCP, Teamrollen und
Mandantengrenzen sind **nicht** auf die neue Fassade geroutet. Alte
projektbezogene Kategorien, Orte und Navigations-/Gestaltungs-Sidecars sind
noch nicht als vollständiger typisierter Bestand migriert. Der allgemeine
Editor muss sie künftig über dieselbe Oberfläche und denselben Store
bearbeitbar machen. Die dortigen Sichtbarkeits-/Rollenprüfungen, Medienrechte,
historischen URLs, Suchergebnis- und öffentliche Darstellungsparität,
native Vollsicherung, Rückabwicklung und Hosting müssen vor einer
produktiven Umstellung als vollständige Aufrufermatrix nachgewiesen sein.

## Prüfabnahme dieses Inkrements

Isolierte JSON-/SQLite-Tests: dieselben globalen Datensätze über beide
Altnamensräume lesen und schreiben; Rollenwechsel und Beziehungsänderungen
erst nach Publikation sichtbar; keine fremden Alt-Identitäten überschreiben;
Versionskonflikt verweigern; unbekannte alte Formularfelder verweigern;
Navigation-/Sammlungs-/Kategorien-/Ortsabfragen aus veröffentlichten
Beziehungen; private Ziele verbergen; vollständige Migrationsevidenz und
Backup-Restore erhalten. Die vollständige private Datenprüfung erfolgt
nur im privaten Projekt. Kein Produktivbestand oder öffentlicher Testdatensatz
wird verändert.
