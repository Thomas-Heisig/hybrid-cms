# CMS-17 · Konfigurierbare Rechner und Tabellen

Optionale Erweiterung mit generischem Datenmodell, sicherer Mathematik-Auswertung und öffentlicher HTML-Ausgabe. Klassische Inhalte, Freigabecheck, Fassungen, Beziehungen und CMS-08-Katalog bleiben unverändert.

## Aktivierung und Speicher

1. Aktiven Speicher und private Installationskonfiguration sichern.
2. `php bin/migrate-cms17.php` ausführen. Der Befehl ist wiederholbar und löscht keine Definitionen.
3. `CMS_CALCULATOR_ENABLED=1` in der PHP-Serverumgebung setzen. Standardmäßig sind Arbeitsbereich und öffentliche Ausgabe deaktiviert.
4. In der Redaktion **Rechner und Tabellen** öffnen. Öffentlich steht `calculator.php` zur Verfügung; einzelne Definitionen unter `calculator.php?id=kennung`.

Die bestehende `StarterStorage`-Abstraktion speichert Definitionen unabhängig vom Backend: JSON unter `cms_calculators`, SQLite/MariaDB in einer eigenen Tabelle `cms_calculators`. Kein Wechsel auf einen Ersatzspeicher bei Fehlern. Speichern und Löschen prüfen eine gemeinsame Revision unter der vorhandenen Schreibsperre/Transaktion; veraltete Formulare erhalten HTTP 409 und überschreiben nichts.

CMS-17 ist ein separater Konfigurationsbestand, **nicht Teil des portablen CMS-06-Backups oder Speicherwechsels**. Definitionen deshalb zusätzlich als Projektkonfiguration außerhalb von `public/` aufbewahren bzw. vor einem Wechsel aus den Editorfeldern sichern und im vorbereiteten Zielspeicher neu anlegen. Eine vollständige JSON-Datei bzw. SQL-Datenbanksicherung enthält auch CMS-17. Das Aktivieren importiert keine fachlichen Formeln.

## Schnellstart in der Redaktion

1. Unter **Rechner und Tabellen** eine Kennung und einen Titel eingeben, den Typ wählen und die Sichtbarkeit zunächst auf **Entwurf** lassen.
2. Für einen Rechner **Eingaben und Einheiten (JSON)**, Formel, Ergebniseinheit und Hinweise eintragen. Im Feld **Beispieldaten für Vorschau (JSON-Objekt)** Zahlen einsetzen und **Vorschau mit Beispieldaten** wählen.
3. Für eine Tabelle stattdessen **Spalten (JSON)** und **Zeilen (JSON)** ausfüllen. Die Beispiele unten zeigen die erwartete Form.
4. **Definition speichern**. Erst wenn der Stand stimmen soll, **Veröffentlicht** wählen und erneut speichern. Danach die Detailseite ohne Anmeldung prüfen.

## Getrennte Rechnerdefinition

`HybridCms\Calculator\CalculatorDefinition` enthält `id`, `title`, `inputs[]`, `formula`, `hints[]` und die Ergebniseinheit `unit`. Der Speicher ergänzt `kind` und `status`. Jede Eingabe hat eine eigene Kennung, Bezeichnung, Einheit, Typ, Pflichtfeldangabe und optionale Grenzen. `min`/`max` können `null` sein.

Dieses ausschließlich geometrische Beispiel ist **Konfiguration**, keine im Kern hinterlegte Formel:

```json
{
  "kind": "calculator",
  "status": "draft",
  "id": "area",
  "title": "Fläche",
  "inputs": [
    {"key": "width", "label": "Breite", "unit": "m", "type": "number", "required": true, "min": 0, "max": 100},
    {"key": "height", "label": "Höhe", "unit": "m", "type": "number", "required": true, "min": 0, "max": 100}
  ],
  "formula": "width * height",
  "unit": "m²",
  "hints": ["Nur ein geometrisches Beispiel."]
}
```

In der Redaktion Eingaben als JSON-Liste eintragen, Formel und Ergebniseinheit in eigenen Textfeldern pflegen und Hinweise zeilenweise bearbeiten. Für die Vorschau ein JSON-Objekt, etwa `{"width": 2.5, "height": 4}`, eintragen: Ergebnis **10 m²**. Die Vorschau speichert und veröffentlicht nichts.

Der Typ `select` benötigt `options`, z. B. `[{"value": 1, "label": "Einfach"}, {"value": 2, "label": "Doppelt"}]`. Auswahlwerte sind endliche Zahlen und werden gegen die erlaubten Optionen und Grenzen geprüft. Kennungen beginnen mit einem Buchstaben und enthalten nur Buchstaben, Ziffern und Unterstriche; sie sind eindeutig und unterscheiden Groß-/Kleinschreibung.

## Formel und Fehlerverhalten

`evaluateCalculator(CalculatorDefinition $def, array $input): array` liefert:

```php
['result' => 10.0, 'unit' => 'm²', 'hints' => ['Nur ein geometrisches Beispiel.']]
```

Erlaubt sind Zahlen (auch Exponentialnotation), definierte Eingabekennungen, `+`, `-`, `*`, `/`, Klammern und unäre Vorzeichen. Punkt-vor-Strich und Linksassoziativität gelten. Nicht erlaubt sind Funktionsaufrufe, PHP-Code, Potenzen, Umgebungsvariablen, Datei- oder Netzwerkzugriffe. Es gibt kein `eval`. Maximale Formelgröße: 2.048 Bytes, 256 Tokens, 32 Verschachtelungsebenen.

Fehler erzeugen `InvalidArgumentException` mit verständlicher deutscher Meldung; die öffentliche Seite zeigt sie sichtbar mit HTTP 422 und behält gültig darstellbare Eingaben:

- Fehlende Breite: „Bitte die Zahl für ‚Breite‘ angeben.“
- Text statt Zahl oder Dezimalkomma: gültige Zahl mit Dezimalpunkt verlangen.
- Werte außerhalb `min`/`max`: Eingabebezeichnung und zulässigen Bereich nennen; Grenzen sind inklusive.
- Nicht erlaubte Auswahl, unbekannte Eingaben, unendliche Werte, Überlauf und Division durch null: expliziter Fehler, niemals stiller Nullwert.
- Ein leeres optionales Feld wird ausgelassen. Wird es in der Formel benötigt, ist auch dann eine Zahl erforderlich; es gibt keinen impliziten Default.

Einheiten sind explizite Metadaten: Der Kern rechnet Einheiten nicht automatisch um und prüft keine physikalischen Dimensionen. Hinweise ändern die Formel nicht.

## Tabellen

```json
{
  "kind": "table",
  "status": "draft",
  "id": "measurements",
  "title": "Messwerte",
  "columns": [
    {"key": "name", "label": "Name", "unit": "", "type": "text"},
    {"key": "length", "label": "Länge", "unit": "m", "type": "number", "format": 2}
  ],
  "rows": [
    {"name": "Beispiel", "length": 2.5}
  ]
}
```

Spalten und Zeilen werden in getrennten JSON-Feldern gepflegt. `renderTable(array $tableDef): string` erzeugt eine HTML-Tabelle mit Caption, Spaltenüberschriften, Einheiten und maskierten Zellen. `format` bestimmt bei Zahlenspalten optional 0–10 Nachkommastellen, mit deutschem Dezimal-/Tausendertrennzeichen. Jede Zeile muss alle definierten Spalten enthalten; unbekannte Spalten und ungültige Zahlen sind Fehler. Eine leere Zeilenliste zeigt „Für diese Tabelle sind noch keine Daten vorhanden.“ Große Tabellen sind horizontal scrollbar und per Tastatur zugänglich.

## Veröffentlichung und fachliche Abgrenzung

Nur `status: published` wird öffentlich ausgegeben; Listen, Detailseiten und Berechnungs-POSTs verwenden den Filter aus `app/visibility.php`. Entwürfe, zurückgezogene und gelöschte Definitionen liefern öffentlich HTTP 404. Redaktionelle Änderungen benötigen Anmeldung und CSRF-Token.

CMS-17 hat bewusst keine getrennte veröffentlichte Fassung: **Speichern gilt sofort für den gewählten Status**. Als Entwurf speichern entfernt eine bisher veröffentlichte Definition aus der öffentlichen Ausgabe. Das verändert nicht das Fassungsmodell der klassischen oder strukturierten Inhalte.

Der Kern definiert ausschließlich Rechner-/Tabellenstruktur, Validierung und Mathematik. Projektspezifische Steuerformeln, Rechtsregeln, Stichtage und fachliche Annahmen gehören in eine separate, überprüfte Projektkonfiguration oder ein eigenes Erweiterungsmodul. Sie dürfen nicht in `app/calculator.php` eingebaut werden. Benötigt eine Regel mehr als die erlaubte Mathematik, wird die Grammatik nicht durch PHP-Ausführung umgangen. Der bestehende Erweiterungsregister-Mechanismus wird hier nicht um neue Fremdcode-Fähigkeiten erweitert.

## Abnahme und Tests

- Eingaben, Einheiten, Formel und Hinweise getrennt pflegbar; Definitionen anlegen, bearbeiten, löschen.
- Beispieldatensatz ergibt 10 m²; Vorschau verändert keinen gespeicherten Stand.
- Fehlende/ungültige Zahlen, Auswahlwerte, inklusive Grenzen und Division durch null geprüft.
- Formel-Auswertung ausschließlich mit definierten Eingaben und erlaubten Operationen.
- Tabellenüberschriften mit Einheiten, Formatierung, maskierten Texten und Leerzustand geprüft.
- JSON und SQLite: persistente CRUD-Operationen, Revisionen, Authentifizierung, CSRF und Ausschluss privater Definitionen über reale HTTP-Endpunkte getestet. Derselbe Runner ist in CI für die wegwerfbare MariaDB vorgesehen.
- Bestehende CMS-01-bis-CMS-08-Abläufe bleiben durch ihre vorhandenen Regressionstests geschützt.

```sh
php tests/cms-17-calculator.php
python tests/cms-17-calculator.py --backend json
python tests/cms-17-calculator.py --backend sqlite
```

Der Runner erstellt ausschließlich temporäre Installationen. `--php` akzeptiert den absoluten Interpreterpfad. MariaDB benötigt `--backend mysql`, einen ausdrücklich markierten wegwerfbaren Loopback-Testserver und die vorhandenen CI-Zugangsvariablen. Gesamter Konfigurationsbestand: höchstens 100 Definitionen und 60.000 JSON-Bytes; pro Rechner 32 Eingaben/20 Hinweise, pro Tabelle 32 Spalten/500 Zeilen.
