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
  ]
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
  macht mehrdeutige lokale Uhrzeiten bei der Zeitumstellung eindeutig.
- Schließtage und Hinweise sind optional; die leere Woche bedeutet täglich
  geschlossen. Unbekannte Felder und widersprüchliche Zeitspannen werden
  abgewiesen. Nur für die Öffentlichkeit bestimmte Texte eingeben.

## Einbindung und Ausspielung

`app/opening-hours.php` stellt im Namespace `HybridCms\OpeningHours` bereit:

- `normalize($settings)`: prüfen und in ein serialisierbares, stabiles Format bringen.
- `state($settings, $now)`: Zustand, Ortsdatum, Wochentag, aktuelle Zeitspannen,
  expliziten Schließtag und tatsächlich sichtbare Hinweise ermitteln.
- `render($settings, $now = null)`: zugänglichen PHP-HTML-Block rendern.
  Mit einem expliziten `DateTimeImmutable` können Tests und Build denselben
  Zeitpunkt verwenden.

Vor dem Speichern validieren. Eine neue Seite oder öffentliche Route ist
in diesem Modul nicht enthalten: die Einbindung soll abgerufene validierte
Konfiguration und gewöhnliche PHP-Ansichten verwenden, keine frei wählbare
PHP-Datei. HTML mit „Jetzt geöffnet“ oder befristeten Hinweisen nicht
seitenübergreifend cachen oder als dauerhaften Ist-Stand exportieren.
Ein statischer Export muss stattdessen berechneten Zeitpunkt und zeitliche
Gültigkeitsgrenze kenntlich machen oder dynamische Aussagen weglassen.
