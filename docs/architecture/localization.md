# Lokalisierung im Split-CMS

## Sprache der Website, Inhaltssprache und Oberfläche

Das CMS behält seine bestehenden Inhaltsidentitäten, Fassungen, global eindeutigen
Slugs und `translation-public`-Beziehungen bei. Sprachcodes von Inhaltsfassungen
verwenden weiterhin `de`, `en`, `en-GB` etc. Die Basissprache aus `site.json`
bleibt die Vorgabe beim Anlegen neuer Inhalte. Die öffentliche Oberfläche ist
davon getrennt.

Unter **Website-Bausteine → Lokalisierung** können Admins folgende unabhängige
Vorgaben speichern:

- Aktivierte Sprachen für automatische Auswahl und Sprachvorschläge (leer: alle
  tatsächlich veröffentlichten Sprachen; `en` umfasst beispielsweise `en-GB`).
- Vorgabesprache für Übersichten (muss innerhalb dieser Auswahl liegen).
- Inhaltsauswahl: bisheriger Theme-Standard, Browser, feste Vorgabe oder alle.
- Oberfläche: bisherige deutsche Texte, Basissprache der Website, ausgewählte
  Inhaltssprache beziehungsweise Vorgabe, Deutsch oder Englisch.

Die optionale Konfiguration liegt in `content-data/site-config/localization.json`,
nicht im neutralen Programmverzeichnis, nicht im öffentlichen Webroot. Ohne Datei
bleiben die bisherigen Theme-/Website-Vorgaben und die deutsche Oberfläche
unverändert. Beispiel:

```json
{
  "schema_version": 1,
  "site_id": "example",
  "enabled_locales": ["de", "en"],
  "default_locale": "de",
  "content_mode": "browser",
  "ui_mode": "content"
}
```

Die Administration prüft Mandant, Rolle, CSRF, gültige und eindeutige Codes,
Vorgabe und den aktuellen Bearbeitungsstand. Änderungen werden atomar unter
einer Sperre gespeichert und mit Vor-/Nachwerten protokolliert. Das Zurücksetzen
auf die bisherigen Vorgaben ist über die Auswahl `inherit` möglich; hierfür
muss keine Datenbank verändert werden. Die Instanzsicherung umfasst diese
Konfigurationsdatei. Eine beschädigte optionale Konfiguration wird nicht
automatisch überschrieben: Die öffentliche Seite nutzt die bisherigen Vorgaben,
die Administration meldet den Zustand und verweist auf Prüfung/Wiederherstellung.

## Browser-, Link- und Übersetzungsverhalten

`Accept-Language` wird beschränkt geparst, nach Qualität und Reihenfolge
sortiert. Regionale Sprachwünsche können auf denselben Basiscode oder eine
verfügbare regionale Variante zurückfallen; nicht unterstützte Wünsche wechseln
auf die konfigurierte Vorgabe. Existiert keine passende veröffentlichte Sprache,
bleiben die Inhalte erreichbar. Ein ausdrücklicher `sprache`-Parameter hat
Vorrang; `sprache=` bleibt „alle Sprachen“. Ein direkter Inhaltslink wird nicht
nach Browsersprache umgeleitet; eine bewusst abweichende Inhaltssprache am
Detail-Link liefert wie bisher 404. Bestehende direkte Adressen, explizite
Sprachfilter, Suchfunktion, Inhaltsfreigaben und Beziehungen bleiben erhalten.
Die Auswahlregeln sperren keine Inhalte und ersetzen keine Rechtekontrolle.

Die Sprachvorschläge werden anhand einer schlanken Abfrage der aktuell
veröffentlichten, gelisteten Fassungen gebildet. Keine unveröffentlichten,
abgelaufenen oder nicht gelisteten Inhalte werden dadurch offenbart. Die Suche
bleibt sprachübergreifend, auch wenn ihre Bedienoberfläche einer gewählten
Sprache folgt. Nur ausdrücklich veröffentlichte Übersetzungsbeziehungen werden
als direkte Verweise mit `lang`/`hreflang` ausgegeben; die bisherige kanonische
SEO-Adressierung bleibt unverändert. Kein Browserprofil und kein Sprachcookie
werden angelegt. Browserabhängige Übersichten kennzeichnen ihre Antwort mit
`Vary: Accept-Language`.

## Wiederverwendbare Wörterbücher

`core/app/locales/de.php` und `en.php` sind geprüfte, statische PHP-Wörterbücher.
`core/app/split-localization.php` lädt ausschließlich diese festen Dateien;
Sprachcodes können niemals beliebige Dateien laden. Für weitere Sprachen
wird ein überprüftes Wörterbuch erstellt, ausdrücklich in die feste Zuordnung
aufgenommen und getestet. Schlüssel verwenden Namensräume wie `nav.home`,
`reader.title`, `search.query`. `splitLocaleText()` liefert Klartext (in HTML
mit `h()` maskieren), `splitL()` liefert unmittelbar maskierten Text. Parameter
wie `{count}` werden als Text, nicht als HTML oder ausführbare Vorlage ersetzt.
Fehlende Übersetzungen fallen auf das deutsche Wörterbuch zurück.

Die erste Stufe nutzt die Struktur in der gemeinsamen Navigation und
Lesedarstellung, Standard-Inhaltsübersichten, Sprachwahl, öffentlichen
Übersetzungslinks, Suche und SEO-Übersichtstexten. Inhalte, Medienbeschreibungen,
individuelle Navigationsbeschriftungen, komplexe Heimatatlas-Module und die
Redaktionsverwaltung behalten ihre vorhandenen Texte. Es handelt sich nicht um
automatische Inhaltsübersetzung oder eine vollständig englische Fassung jedes
Themes; weitere Module können schrittweise auf dieselben Schlüssel umgestellt
werden. Veröffentlichte Artikel behalten ihre eigene korrekte Sprachauszeichnung.

## Prüfung

In einer aus einem Git-Commit gebauten neutralen Testdistribution:

```sh
python3 tests/split-localization.py
php tests/split-runtime.php
```

Die Tests verwenden ausschließlich synthetische, temporäre Instanzen und prüfen
Sprache/Fallback, Rechte und Konfliktschutz, veröffentlichte Übersetzungen und
SEO, Suchverhalten sowie bytegenau unveränderte Inhaltsdaten und Website-ID.
