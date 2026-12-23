# Öffnungszeiten und befristete Hinweise

Der serverseitige Baustein eignet sich für Praxis, Betrieb und öffentliche
Anlaufstellen. Er benötigt keine Anhänge, Adressen, Nutzer- oder Patientendaten.
Eingegebene Gründe und Hinweise werden ausschließlich als Klartext ausgegeben.
Die Funktion fragt weder einen Kalenderdienst ab noch versendet sie etwas.

## Konfiguration

```json
{
  "timezone": "Europe/Berlin",
  "week": {
    "mon": [["08:00", "12:00"], ["14:00", "17:00"]],
    "tue": [["08:00", "12:00"]],
    "fri": [["08:00", "12:30"]]
  },
  "closures": [
    {"date": "2027-01-01", "reason": "Geschlossen am Feiertag."}
  ],
  "notices": [
    {
      "from": "2026-12-22T09:00:00+01:00",
      "until": "2026-12-24T12:00:00+01:00",
      "text": "Dies ist ein synthetischer Beispielhinweis."
    }
  ],
  "checked_at": "2026-12-21",
  "directions": "Musterstraße 1\nHaltestelle Beispielplatz",
  "representation": "In dringenden Fällen vertritt die Musterstelle."
}
```

- Erlaubte Wochentage: `mon`, `tue`, `wed`, `thu`, `fri`, `sat`, `sun`.
  Fehlende Tage sind geschlossen. Getrennte Zeitspannen zeigen etwa die
  Mittagspause. Die Endminute zählt nicht mehr zur Öffnungszeit. Über Nacht
  laufende Zeitspannen über zwei Wochentage aufteilen; nur am Ende eines Tags
  ist `24:00` zulässig.
- Explizite Schließtage verwenden das Ortsdatum der konfigurierten Zeitzone
  und überstimmen alle normalen Zeitspannen des Tags. Feiertage werden nicht
  automatisch angenommen.
- Hinweise sind ab Beginn und nur bis **vor** Ende sichtbar. Verwende einen
  ISO/RFC-3339-Zeitpunkt mit UTC-Versatz (inkl. Sekunden) oder `Z`. Der Versatz
  macht mehrdeutige lokale Uhrzeiten bei der Zeitumstellung eindeutig. Bei
  Eingabe im Editor müssen Ortszeit und Versatz zur gewählten Zeitzone passen;
  der Versatz kann sich zwischen Beginn und Ende ändern.
- Schließtage und Hinweise sind optional; die leere Woche bedeutet täglich
  geschlossen. Unbekannte Felder und widersprüchliche Zeitspannen werden
  abgewiesen. Nur für die Öffentlichkeit bestimmte Texte eingeben.
- `checked_at` ist das Datum der letzten redaktionellen Prüfung. `directions`
  und `representation` sind optionale Klartextfelder mit Zeilenumbrüchen.
  Ohne Prüfdatum älterer Blöcke wird „nicht angegeben“ sichtbar angezeigt.

## Einbindung und Ausspielung

`app/opening-hours.php` stellt im Namespace `HybridCms\OpeningHours` bereit:

- `normalize($settings)`: prüfen und in ein serialisierbares, stabiles Format bringen.
- `state($settings, $now)`: Zustand, Ortsdatum, Wochentag, aktuelle Zeitspannen,
  expliziten Schließtag und tatsächlich sichtbare Hinweise ermitteln.
- `render($settings, $now = null)`: zugänglichen PHP-HTML-Block rendern.
  Mit einem expliziten `DateTimeImmutable` können Tests und Build denselben
  Zeitpunkt verwenden.
- `renderArchive($settings)`: stabile Wochenzeiten, Prüfdatum, Anfahrt und
  Vertretung für einen Offline-Leseexport mit eigener Überschrift und sichtbarer
  Ortszeitzone ausgeben. Der Export zeigt weder
  einen eingefrorenen Öffnungsstatus noch befristete Hinweise oder Ausnahmen;
  getrennte Tagesintervalle bleiben sichtbar und kennzeichnen die Zeit dazwischen
  als geschlossen.

Vor dem Speichern validieren. Eine neue Seite oder öffentliche Route ist
in diesem Modul nicht enthalten: die Einbindung soll abgerufene validierte
Konfiguration und gewöhnliche PHP-Ansichten verwenden, keine frei wählbare
PHP-Datei. HTML mit „Jetzt geöffnet“ oder befristeten Hinweisen nicht
seitenübergreifend cachen oder als dauerhaften Ist-Stand exportieren.
Ein statischer Export lässt dynamische Aussagen und Ausnahmen weg und verweist
auf die zuständige Stelle für den aktuellen Stand. Die CMS-16-Produktionsprüfung
baut denselben freigegebenen Wochenplan mit JSON, SQLite und MariaDB zweimal
bytegleich. Sie prüft die sieben Wochentage, Mittagspause, sichtbares Prüfdatum,
Ortszeitzone sowie das Fehlen auch zum Build-Zeitpunkt aktiver Hinweise und
Schließtage. Die PHP-Zeitfensterprüfungen decken den dynamischen Zustand ab.

Im Seiteneditor werden Wochenplan, Schließtage, befristete Hinweise,
Prüfdatum, Anfahrt und Vertretung als einzelne Felder gepflegt. Hinweise
verwenden ausdrücklich die IANA-Zeitzone und UTC-Versätze; Eingaben in eine
nicht existierende Ortszeit (etwa während der Zeitumstellung) werden abgewiesen.
Die Felder fragen keine Gesundheitsdaten ab.
