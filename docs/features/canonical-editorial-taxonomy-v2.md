# Q-06 · Neutrale kanonische Taxonomie-Abfragen und Routing (isoliert)

Eine Taxonomie ist keine zweite editierbare Datenbank. Themen und Kategorien
sind Rollen desselben kanonischen Inhaltsdatensatzes; Zuordnungen sind
veröffentlichte gerichtete `belongsTo`-Beziehungen. Eine
Taxonomie-Übersicht, ein Themen-Datensatz und seine Mitglieder kommen aus
**einem** zuvor erworbenen kanonischen Snapshot
(`Store::projectPublicSnapshot($state)`). Alte Alias- und kanonische
Adressauflösung verwenden denselben Snapshot. Nicht veröffentlichte
Datensätze oder Beziehungen werden nicht an Listen ausgegeben.

## Neutrale Standardfunktion

- `TaxonomyFacade::view()`: veröffentlichte Taxonomien, eingehende
  Mitglieder je globaler Identität (Mehrfachqualifikationen werden zu einer
  Inhaltskarte zusammengefasst) und dynamische virtuelle Abfragen.
- `resolve($route)`: `topics.php` zeigt Themen und Kategorien, bestehende
  exakte Altrouten bzw. `topics.php?slug=...` zeigen den vorhandenen
  Datensatz und seine Mitglieder. Kanonische Detailadressen
  `index.php?inhalt=...` funktionieren für alle Taxonomierollen.
  Gewöhnliche Inhalte bleiben in ihrem vorhandenen Renderer.
- `topics.php?view=unassigned` und `topics.php?view=all` sind
  aus öffentlichen Mitgliedschaften abgeleitete Abfragen, keine Kategorien
  oder Inhalts-Dubletten. Eine ehemals veröffentlichte, später zurückgezogene
  Alias-Adresse darf niemals auf eine andere Identität zurückfallen.

## Wahlweise projektbezogene Policy

Der neutrale Standard funktioniert ohne Projektadapter. Eine Implementierung
von `TaxonomyPolicy` kann vorhandene Rollen für Taxonomien bzw. für
virtuelle Abfragen auswählen, die zwei virtuellen Filter unter anderen
**exakten internen** Themenrouten bereitstellen und öffentliche Kandidaten
weiter einschränken. Rollen dürfen sich nicht überschneiden. Der Adapter
kann keine privaten Datensätze, Entwurfsbeziehungen oder bereits zugeordnete
Mitglieder in eine unzugeordnete Liste einbringen. Eine bestehende
kanonische Alias-/Redirect-Adresse hat Vorrang: kollidierende neue virtuelle
Routen werden abgewiesen. Es gibt keine zweite Inhaltsliste und keine aus
einer Anfrage wählbare Policy.

Die Policy wird vom vertrauenswürdigen Betreiber als PHP-Code übergeben.
Nur im bestehenden **isolierten** HTTP-Prüfmodus wird optional eine reguläre,
nicht verlinkte Datei `app/site-canonical-taxonomy.php` am festgelegten
privaten Programmpfad geladen. Sie muss die Funktion
`hybridCmsCanonicalTaxonomyPolicy()` mit einer gültigen Policy liefern.
Ein fehlerhafter Adapter stoppt die Abfrage; es gibt keinen stillen
Speicher-Fallback. Der Adapter erhält ausschließlich öffentliche
Fassungsmetadaten und gibt nur einen booleschen Filter zurück. Er ist
vertrauenswürdiger Servercode, keine Sandbox für ungeprüfte Plugins.
Im öffentlichen Hybrid-CMS-Repository befindet sich kein Projektadapter
und kein projektspezifischer Datenbestand.

## Test und Rückwärtskompatibilität

Synthetische JSON-/SQLite-Vertrags- und HTTP-Tests prüfen exakte Altadressen,
gemeinsame Kategorien-/Themenübersicht, gerichtete und deduplizierte
Mitgliedschaft, private Arbeitsfassungen, Rollenwechsel, Rückzug,
virtuelle Filter sowie eine absichtlich fehlerhafte Policy.
Eine zusätzliche synthetische Policy wird nur in der temporären
Prüfinstallation eingerichtet. Der bereits bestehende native
Storage-/Cursor-/Visibility- und Produktionsrouter-Stand bleibt unverändert.
Der Test benutzt die tatsächlichen neutralen `admin.php`, `index.php`,
`structured.php` und `topics.php` im abgesicherten Loopback-Prüfserver.

## Abgrenzung vor produktivem Cutover

Dieses Inkrement ersetzt **keine** produktiven nativen Inhaltsleser/-writer
oder projektseitigen Adapter. Eine konkrete Alt-Taxonomie muss mit
geprüften Identitäten, Versionen, Alias-Adressen und Beziehungen in den
kanonischen Bestand migriert werden. Dafür gibt es keine unscharfe
automatische Zusammenlegung und keine neuen Kategorien in einer
produktiven Installation. Die vorhandenen Produktionspfade,
Such-/API-/MCP-/Theme-/Menü-/Chronologie-/Kartenrenderer, Feldschemas,
Medien-/Freigabeprüfung, ACL, native Vollsicherung, Wiederherstellung und
Rollback sind weiterhin auf den gemeinsamen autoritativen Vertrag
umzustellen und vollständig abzunehmen. `cutover_allowed=false`.
