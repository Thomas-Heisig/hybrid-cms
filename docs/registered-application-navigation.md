# Eigenständige Anwendungen als CMS-Menüziele

Für Hauptnavigation und Fußzeile gibt es den optionalen typisierten Eintrag `app:<kennung>`. Er speichert nur den geprüften Anwendungsschlüssel und die sichtbare Menübeschriftung in den vorhandenen Website-Bausteinen. Er ist **kein URL-, PHP-, Datei- oder Code-Editor**; Startseitenkarten bleiben auf veröffentlichte Inhalte beschränkt. `route:projects`, `route:calculators`, native Inhaltslinks und bestehende Site-Adapter funktionieren unverändert.

## Freigabe durch den Betreiber

Eine private Datei `private/config/application-routes.json` (Unix: `0600`) ist optional. Der Betreiber legt die ausdrücklich öffentlichen, installierten Startpunkte an; Nutzer der Website-Bausteine wählen ausschließlich deren Schlüssel. Beispiel einer neutralen Installation:

```json
{
  "schema_version": 1,
  "site_id": "example-site",
  "applications": [
    {
      "key": "library",
      "label": "Fachbibliothek",
      "labels": {"en": "Library"},
      "kind": "adapter",
      "public": true,
      "route": "/library.php",
      "sha256": "<vollständiger SHA-256 der installierten, geprüften PHP-Startdatei>"
    },
    {
      "key": "public-demo",
      "label": "Öffentliche Demo",
      "kind": "project",
      "public": true,
      "project_id": "public-demo"
    }
  ]
}
```

- Adapter: eine bewusst geprüfte reguläre PHP-Startdatei direkt im lokalen `public/` der Installation. Nur einfache Namen/Rootpfade, keine Querys, Fragmente, Unterordner, URLs, Zugangsdaten, Symlinks oder geschützte/Core-Routen. Der gültige installierte Core-Programmpin muss vorliegen; die Datei darf nicht zum Core-Manifest gehören und ihr tatsächlicher Hash muss exakt dem Betreiber-Pin entsprechen. Nach einer genehmigten Änderung am Adapter muss der Betreiber seinen Pin erneut verifizieren. Das ist keine Prüfung des gesamten Anwendungscodes und keine Sicherheitsgarantie für den eigenständigen Adapter.
- Projekt: Bezug auf den bestehenden Projektfreigabekatalog; nur lokale, verifizierte, ausdrücklich gelistete öffentliche Projekte. Externe Projekte, getrennte Anmeldung, Entwürfe, zurückgezogene oder noch nicht geprüfte Projekte sind hier keine öffentlichen Menüziele. Es werden keine Projektdateien kopiert, keine Routen installiert und keine Zugangskontrollen verändert.
- `public` muss ausdrücklich `true` sein. Schlüssel müssen installationsbezogen, eindeutig und nicht beliebig verschachtelt sein. Optionale `labels` mit kanonischen Sprachcodes übersetzen nur die unverändert übernommene Standardbeschriftung; bewusst abweichende Menütexte bleiben erhalten. Die Anwendung erhält keinerlei automatisch angehängte Sprache, Vorschau-, Zugangsdaten oder Suchparameter. Der aktuelle genaue Einstieg wird als aktiv markiert.

Der native Selektor zeigt verfügbare Anwendungen mit menschenlesbaren Bezeichnungen. Neue unbekannte oder nicht freigegebene Schlüssel werden beim Speichern abgelehnt. Fällt später eine Freigabe aus, bleibt die gespeicherte Menüzuordnung für die Redaktion erhalten, aber der öffentliche Link fehlt; unabhängige gültige Untermenüpunkte bleiben erreichbar. Ein fehlerhafter oder fremder Registry-Bestand blendet Anwendungen sicher aus, ohne normale Menüs zu ersetzen. Der Server rendert die Links, er startet, lädt, inkludiert oder verändert die Anwendung nicht. Das Live-HTML-Cache-Fingerprint enthält die aktuelle sichere öffentliche Zielprojektion; Freigabewiderruf oder Hash-Abweichung führt nicht zu alten öffentlich sichtbaren App-Links.

Die optionale statische Leseausgabe installiert keine dynamischen PHP-Anwendungen und exportiert ihre Dateien nicht; nicht exportierbare dynamische Ziele können dort entfallen. Eigenständige Anwendungen laufen auf ihrer dafür geprüften Website-Installation weiter.

Regression: `php tests/application-navigation.php` prüft tatsächliche HTTP-Ausgabe mit nativen Themes, echte Vorschau, Sprachbeschriftungen, Selector, aktive App, Authentifizierungsgrenze, nicht freigegebene Projektarten, manipulierbare Registry/Dateien, Live-Cache und unveränderte gespeicherte Navigation. Die Anwendungstests nutzen nur synthetische Dateien und Konten.
