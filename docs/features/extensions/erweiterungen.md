# Erweiterungen verwenden

## Was eine Erweiterung ist

Eine Erweiterung ist **geprüfte Konfiguration, kein fremder Code**. Sie besteht aus einem Manifest (JSON) und einem Katalogeintrag. Jede Fähigkeit ist im CMS-Kern implementiert und füllt genau einen festen Platz; das Manifest darf nur Werte für diesen Platz liefern.

Dadurch gibt es keine Codeausführung aus Erweiterungen. Beliebiger Fremdcode, Sandboxing und ein echter Marktplatz bleiben ein eigener, **noch nicht umgesetzter** Schritt.

## Fähigkeiten

| Fähigkeit | Platz | Einstellungen |
| --- | --- | --- |
| `public.notice` | Öffentlicher Inhalt, oberhalb des Artikels | `text` (1–500 Zeichen) |
| `public.footer-note` | Zusatz im öffentlichen Fußbereich | `text` (1–200 Zeichen) |
| `admin.nav-link` | Zusätzlicher Link in der Redaktionsseitenleiste | `label` (1–40 Zeichen), `url` (absolute HTTPS-Adresse ohne Zugangsdaten) |

Einstellungen liegen **pro Fähigkeit** verschachtelt, damit gleichnamige Schlüssel sich nicht überschreiben.

## Manifest

```json
{
  "schema": 1,
  "id": "beispiel-hinweis",
  "name": "Beispielhinweis",
  "version": "1.0.0",
  "description": "Kurzbeschreibung",
  "author": "Beispiel",
  "license": "MIT",
  "requires_php": "8.3",
  "capabilities": ["public.notice"],
  "settings": {
    "public.notice": { "text": "Gepflegter Hinweis." }
  }
}
```

Pflichtfelder: `schema` (muss `1` sein), `id`, `name`, `version` (`1.0.0`), `capabilities`, `settings`. Unbekannte Felder, unbekannte Fähigkeiten, unbekannte Einstellungen, Steuerzeichen, zu lange Werte und unsichere URLs werden abgelehnt.

## Katalog

Der Katalog liegt in `config/plugins/catalog.json` und verweist auf Manifestdateien **innerhalb** von `config/plugins/`. Jeder Eintrag braucht die SHA-256-Prüfsumme der Manifestdatei:

```json
{
  "schema": 1,
  "plugins": [
    {
      "id": "beispiel-hinweis",
      "version": "1.0.0",
      "name": "Beispielhinweis",
      "manifest": "manifests/beispiel-hinweis.json",
      "sha256": "<SHA-256 der Manifestdatei>"
    }
  ]
}
```

Prüfsumme berechnen:

```sh
php -r "echo hash_file('sha256', 'config/plugins/manifests/beispiel-hinweis.json'), PHP_EOL;"
```

Stimmt die Prüfsumme nicht, wird der Eintrag nicht geladen. Pfade verlassen den Katalogordner nicht.

## Bedienung

In einer eigenen PHP-Installation die **Redaktion → Erweiterungen** öffnen. Diese Verwaltung ist nicht Bestandteil der GitHub-Pages-Demo:

- **Installieren** übernimmt das geprüfte Manifest in den gewählten privaten Inhaltsspeicher und aktiviert es.
- **Neu einlesen** übernimmt die aktuell im Katalog hinterlegte Fassung und aktiviert sie wieder. Um eine bereits installierte Fassung nicht mehr auszugeben, zuerst deaktivieren oder entfernen; nur den Katalogeintrag zu löschen genügt dafür nicht.
- **Aktivieren/Deaktivieren** schaltet die Ausgabe um, ohne die Erweiterung zu löschen.
- **Entfernen** löscht den Eintrag; die öffentliche Ausgabe ändert sich sofort.

Es gibt kein automatisches Nachladen aus dem Netz und keinen Bezug aus einer fremden Quelle. Nur Einträge aus dem eigenen, geprüften Katalog sind installierbar.

## Sicherung und Fehlersuche

- Installierte Fassungen und Aktivierungszustand liegen bei neuen Installationen im gewählten Inhaltsspeicher. Ein vollständiges CMS-06-Backup enthält sie; der Katalog und seine Manifestdateien bleiben Dateien und müssen separat gesichert werden.
- Bei bestehenden Installationen zuerst vollständig sichern und Schreibzugriffe stoppen. `php bin/migrate-plugins.php` übernimmt den bisherigen Zustand aus `var/plugins.json` in den aktiven Speicher; die Datei bleibt unverändert erhalten. Solange die Migration aussteht, wird der alte Zustand weiter genutzt. Beschädigte oder widersprüchliche Zustände werden nicht überschrieben. Vor einem Speicherwechsel ist die Migration erforderlich.
- Bei einer Fehlermeldung unter **Erweiterungen → Status** zuerst Kennung, Version und Prüfsumme abgleichen. Die Prüfsumme gilt für die exakten Dateibytes einschließlich der Zeilenenden. Bei beschädigtem Zustand die passende Sicherung erst in einer getrennten Installation prüfen.
- Die mitgelieferten Manifeste verwenden LF-Zeilenenden. `.gitattributes` legt LF für neue Checkouts fest, korrigiert aber keine bereits vorhandenen Dateien. Wurden sie nachträglich nach CRLF umgewandelt, die unveränderten Originaldateien mit LF aus einer vertrauenswürdigen Kopie wiederherstellen und die Prüfsumme erneut prüfen; den Katalogwert nicht ungeprüft anpassen.
- Der mitgelieferte Redaktionslink ist ein Platzhalter. Für eigene Links wird das lokale Manifest bearbeitet und anschließend neu eingelesen. WordPress- und Elementor-Plugins können nicht importiert werden.

## Grenzen

- Erweiterungen liefern **keine** Ausführungslogik. Neue Fähigkeiten müssen im Kern ergänzt und erneut geprüft werden.
- Die Prüfsumme schützt gegen versehentliche Änderungen, nicht gegen einen Angreifer mit Schreibzugriff auf `config/` oder `var/`.
- Der Zustand liegt außerhalb des Webroots; `public/` enthält keine Erweiterungsdateien.
- Deaktivieren oder Entfernen wirkt sofort auf alle neuen Anfragen. Bereits kopierte Ausgaben lassen sich nicht zurückrufen.

## Prüfung

```sh
python3 tests/run-plugins.py
```

Der Test läuft nur in einer frisch kopierten Installation und prüft Manifestvalidierung, Katalogintegrität, Installieren/Aktivieren/Entfernen sowie die maskierte Ausgabe im öffentlichen Platz.

## Split-Core: versionierte Module und Abhängigkeiten

In der [Split-Distribution](../../architecture/split-distribution.md) ist
die Plugin-Verwaltung ein eigener Administrationsbereich. Der geprüfte
Core-Katalog liegt unter `core/config/plugins/catalog.json`; die
Installationsauswahl in `content-data/site-config/plugins.json` bleibt
Schema 1. Bereits installierte Manifeste ohne Abhängigkeiten behalten ihren
kanonischen Hash, es ist kein Datenbankwechsel nötig.

Mehrere freigegebene Versionen mit gleicher Plugin-ID dürfen gemeinsam im
Katalog liegen, jeweils mit eigenem Manifestpfad und exakt passender
Dateiprüfsumme. Identische IDs **und** Versionsnummern sind dagegen ungültig.
Der Core liefert ausschließlich die ausdrücklich ausgewählte, per
Manifest-Hash festgehaltene Version aus; ein neuer Katalogeintrag ändert
keine aktive Fassung. Eine zukünftige Katalogversion mit höherer PHP-Mindestversion
bleibt sichtbar, aber nicht aktivierbar; ältere kompatible Fassungen laufen
weiter. Alte Manifeste müssen deshalb während eines Updates
im Katalog bleiben, solange eine Installation diese Fassung nutzt.

Ein Manifest kann optional weitere bereits aktive Module und kompatible
Versionsgrenzen festlegen, beispielsweise:

```json
"dependencies": [
  {
    "id": "beispiel-hinweis",
    "min_version": "1.0.0",
    "max_version_exclusive": "2.0.0"
  }
]
```

Der niedrigste zulässige Versionsstand ist eingeschlossen, die obere
Grenze ausgeschlossen. Beide sind dreiteilige numerische Versionsnummern.
Doppelte, eigene oder ungültige Abhängigkeiten werden abgewiesen. Der
Core prüft vor jeder Aktivierung und jedem Versionswechsel den aktiven
Abhängigkeitsgraphen auf fehlende bzw. inkompatible Module und Zyklen.
Abhängigkeiten werden nicht still heruntergeladen oder aktiviert.

Unter **Plugins** kann ein Administrator:

- die gewünschte Katalogversion installieren (zunächst deaktiviert);
- eine installierte Version ausdrücklich aktivieren oder deaktivieren;
- weitere verfügbare Versionen mit Voraussetzungen einsehen und einen
  kompatiblen Wechsel auslösen, auch zurück zu einer älteren geprüften Fassung;
- eine nicht mehr benötigte installierte Fassung entfernen.

Die Auswahl einer neuen Version verändert nicht eigenmächtig ihre
Aktivierung. Das Deaktivieren oder Entfernen einer von aktiven Modulen
benötigten Fassung sowie ein inkompatibler Wechsel werden vor der
Speicherung mit einer Begründung abgewiesen. Geänderte parallele
Redaktionszustände werden ebenfalls abgelehnt. Auswahl und Aktionen
bleiben pro Website getrennt; die Änderung ist im Audit nachvollziehbar.
Diese Rückkehr benötigt keine Datenmigration: Module sind weiterhin
reine Deklarationen für feste Core-Fähigkeiten und speichern keine eigenen
Programm- oder Nutzerdaten. Bewusst manipulierte oder fehlende aktive
Manifeste bleiben gesperrt; im Backend kann der Zustand geprüft und eine
geprüfte Version erneut ausgewählt werden.

Die Erweiterung erlaubt weiterhin **keinen** Upload oder das Ausführen
beliebiger PHP-Dateien, kein externes Paket und keine beliebigen Callbacks.
Zustandsmigrationen ausführbarer Fachmodule, Signaturen und eine
isolierte externe Modulumgebung bleiben getrennte Aufgaben. Der
versionierte Split-Core wird wie bisher als geprüftes Programmrelease
ausgeliefert; beim Zurückrollen des gesamten Core-Releases müssen die
zugehörigen kompatiblen Plugin-Manifeste erhalten bleiben. Das ältere
CMS verwendet weiterhin seinen bisherigen Katalog.

Prüfung in einer isoliert aufgebauten Split-Distribution:
`php tests/plugin-catalog-portability.php`. Der zusätzliche Modultest
verwendet eine eigene temporäre Testinstanz und überprüft alte
Manifestformate, parallele Versionen, Versionswahl und Rückkehr,
inkompatible und zyklische Abhängigkeiten sowie unveränderte Konfiguration
und Audit bei abgelehnten Aktionen.
