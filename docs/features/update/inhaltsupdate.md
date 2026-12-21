# Inhaltsupdates prüfen und vorbereiten

In der angemeldeten Redaktion **Inhaltsupdates** unter `admin-content-update.php` öffnen. **Inhaltsupdate prüfen** lädt genau die freigegebene JSON-Datei von GitHub und zeigt neue, abweichende, identische und konfliktbehaftete Adressen. Auch ohne Netzwerk kann dieselbe Datei über **JSON-Paket manuell prüfen** geladen werden, etwa nachdem sie aus einem eigenen Intranet oder privaten Repository separat heruntergeladen wurde.

**Dies ist eine private Vorschau, noch keine Übernahme.** Das vorhandene Programm, Beiträge, Anmeldungen, Website-Dateien und die Veröffentlichung ändern sich nicht. Bei einer fehlerhaften Datei bleibt der letzte erfolgreiche Prüfbericht erhalten. Der Bericht ist eine Momentaufnahme. Die CLI und der Browserweg für vollständige Website-Sicherungen sind getrennt und nehmen dieses Format nicht an.

## GitHub-Quelle einmal freigeben, je Paketversion festlegen

Auf dem Host außerhalb von `public/` in `var/content-update-source.json` hinterlegen:

```json
{
  "repository": "beispiel/inhalte",
  "commit": "0123456789abcdef0123456789abcdef01234567",
  "path": "daten/inhalte.json",
  "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
}
```

Die Beispielwerte sind Platzhalter. Für jede neue freigegebene Fassung den vollständigen Git-Commit und den SHA-256 **der konkreten Datei im Commit** von einem eigenen, vertrauenswürdigen Rechner eintragen. Branch-Namen, frei eingebbare Netzadressen, Redirects und Tokens sind nicht erlaubt. GitHub muss die Datei öffentlich unter seinem festen Raw-Host bereitstellen; echte private Inhalte dürfen nicht dafür in ein öffentliches Repository kopiert werden. Serverseitig ist PHP-cURL nötig. Kann die Installation die Verbindung nicht selbst sicher öffnen, bleibt das manuelle Einlesen möglich. Es gibt keinen unbeaufsichtigten Download.

## Dateiformat

```json
{
  "format": "hybrid-cms-content-update-v1",
  "entries": [
    {
      "slug": "beispiel",
      "title": "Ein Beispiel",
      "excerpt": "Kurzer Überblick",
      "body": "Nur Text oder CMS-Blocksyntax.",
      "type": "post",
      "body_format": "plain"
    }
  ]
}
```

Die Datei ist maximal 1 MiB groß und enthält maximal 250 klassische Einträge (Typ `page`, `post` oder `project`; Format `plain` oder `structured`). Das Paket enthält keine Passwörter, Installationsdaten, Medien-Dateien, Theme-Konfiguration, Löschanweisungen, Publikationsflags oder ausführbare Erweiterungen. Der Renderer wird bei der Vorschau nicht aufgerufen. Er akzeptiert auch kein Paket-Markup als Roh-HTML. Daten liegen nur in `var/content-update-plan.json`; nach dem nächsten erfolgreichen Lauf wird der vorherige Plan atomar ersetzt. Nur Administrationsanmeldungen können den Prüfbericht lesen.

## Nächster Schritt: Daten tatsächlich übernehmen

Die Übernahme muss eine einzelne Speichertransaktion je Installation sein, nicht mehrere separate Speichervorgänge und keine Backup-Ersetzung. Die spätere Oberfläche muss den bestätigten Paket-Hash und den bei der Prüfung gelesenen Redaktionsstand vor der Übernahme erneut vergleichen. Neue Beiträge werden nur als Entwurf angelegt; bestehende Inhalte nur als überprüfbare Arbeitsfassung und nur ohne Konflikt. Fremd geänderte Entwürfe, strukturierte Inhalte, reservierte Routen und Weiterleitungen werden nicht überschrieben; Konflikte brauchen eine ausdrückliche Zuordnung. Wiederholungen derselben Paketgeneration dürfen keine Dubletten oder Extrafassungen anlegen. Ein Zwischenfehler führt zur vollständigen Rücknahme der ganzen Transaktion. Veröffentlichung bleibt eine getrennte Aktion. Eine abgebrochene Vorschau hat heute keine Folgen für die Website.
