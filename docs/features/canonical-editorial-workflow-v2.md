# Q-06 · Kanonischer Workflow: isolierte Editions- und Publikationsgrenze

Dieser Schritt bindet den reinen `EditorialWorkflowSchema`-Vertrag an **ausschließlich** den bereits vorhandenen isolierten CanonicalEditorialStore und dessen echte Loopback-Prüfrouten. Native JSON-/SQLite-Produktivspeicher, Produktionsadapter und Zugänge bleiben unverändert. Der Store erlaubt weiterhin keinen Cutover und keine parallelen Writer.

## Ein einziges Feldmodell

Die sechs vorhandenen Workflowfelder verbleiben in den verlustfrei übernommenen `payload.extensions` derselben Version. Es gibt keinen weiteren Workflow-Speicher, keine zusätzliche Projektion als Schreibquelle und keinen Alias über allgemeine `attributes`. Die gemeinsame Fassade reicht optionale Workflow-Patches mit demselben erwarteten Revisionsstand an `saveDraft` weiter. Der optionale Patch akzeptiert nur die sechs bekannten Felder. Andere Metadaten bleiben unangetastet.

Bei der Erstübernahme werden alle nativen Snapshots einschließlich fehlerhafter oder nicht vollständig auflösbarer Workflowfelder und die unveränderte Migrationsherkunft erhalten. Unterscheiden sich bei identischen kanonischen Basisfeldern nur die Workflowangaben der letzten Fassung und Arbeitskopie, wird eine private Baseline-Version angelegt; ihr bisheriger Publikationszeiger bleibt unverändert. Es werden keine Legacy-Daten umgedeutet, nach UTC verschoben oder automatisch gelöscht.

Der Projektionsfilter prüft nur einen tatsächlich veröffentlichten, gepinnten Snapshot. Der reine Validator sperrt ungültige oder mehrdeutige Daten (auch falsche Datentypen von Papierkorb/Lifecycle) und Zeitgrenzen. Typdefinitionen wurden noch nicht in den Canonical Store überführt; Legacy-Datensätze mit nicht auflösbarem benutzerdefiniertem Typ oder eigenen benutzerdefinierten Werten bleiben redaktionell lesbar, aber öffentlich quarantänisiert. Das reservierte Legacy-Menüfeld alleine benötigt keine Typdefinition. Dieser Schritt enthält keine zweite Typdefinitionsquelle und keine öffentliche Ausgabe roher Erweiterungsfelder.

## Redaktion und Migration

Ein gewöhnlicher Entwurf ohne Workflow-Patch darf ungeklärte alte Metadaten unverändert behalten. Ein ausdrücklich eingegebener Workflow-Patch muss als Ganzes gültig sein und darf keine noch nicht auflösbaren Typdefinitionen voraussetzen. Bei Veröffentlichung prüft der Store zuerst die gespeicherten Werte, danach führt er die bestehende ausdrückliche Status-/Zeigeränderung durch. Ein ungültiger oder nicht aufgelöster Workflow darf keinen neuen öffentlichen Zeiger erzeugen; Rückzug bleibt möglich. Veröffentlichungszeitpunkt und Ablauf grenzen nur die Sichtbarkeit eines bereits publizierten Snapshots ein; sie veröffentlichen keine Arbeitsfassung. Historische Quellenangaben behalten ihre bisherige Bedeutung.

Im isolierten Owner-Editor stehen ausschließlich die beiden Zeitgrenzen zur Bearbeitung. Ein Checkbox-Marker macht einen Patch ausdrücklich; ohne Auswahl bleiben die ursprünglichen Werte erhalten. Unbekannte Typdefinitionen werden nicht über diese UI verändert. Lifecycle-Daten bleiben in der Version; die expliziten Aktionen Veröffentlichen und Zurückziehen bleiben unverändert, ebenso Authentifizierung, Bindung an die Installation und CSRF. Der öffentliche kanonische Snapshot filtert alle Relationen auf die gleichzeitig sichtbaren Quell- und Zielobjekte anhand desselben Zeitpunkts; die Taxonomie-Auflösung verwendet denselben Snapshot und dieselbe Zeitgrenze.

## Reproduzierbare Abnahme

```sh
work="$(mktemp -d)"
php tests/canonical-editorial-store.php "$work"
php tests/canonical-editorial-workflow.php "$work"
python3 tests/canonical-editorial-http.py
```

Der synthetische Workflowtest prüft JSON und SQLite, ursprüngliche unveränderte Quellsnapshots, Arbeitsversion gegenüber publiziertem Zeiger, getrennte Workflow-Baseline, ungültige/mehrdeutige Zeit und unbekannte Definition, Ablehnung ohne Zustandsänderung, Grenzzeitpunkte, Relationen, Rückzug und exakte backendübergreifende Wiederherstellung. Der tatsächliche HTTP-Test verwendet nur frische lokale Owner-Prüfinstanzen; er prüft ungültige Eingaben, Publikation/Entwurf/Rückzug, sichere Relationen, native Schreibsperren, Authentifizierung/CSRF und dass die native Datenbank weiterhin keine Inhalte enthält.

**Nicht aktiviert / weiterhin offen:** Transaktionale Migration der Typdefinitionen, 410-Pfade, wiederverwendbaren Bausteine im selben kanonischen Store, Behandlung historischer lokaler Zeitangaben nach bestätigter Zeitzone, vollständige Formularvalidierung pro Version und Rechte/Berechtigungen für weitere Rollen. Wiederherstellung historischer Fassungen als neuer Entwurf und produktive API/Suche/Schema/Sitemap/Medien-/Menü-Pfade bleiben vor einer Umstellung separat abzunehmen. Echte Bestandsdaten dürfen erst nach dem überprüften, atomaren Migrationsvertrag und einer frischen vollständigen Restore-Probe aktiviert werden.
