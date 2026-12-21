# CMS-07 · Betriebsanleitung

## Zielsite einrichten

In `config/sites.json` außerhalb von `public/` für jede Site einen eigenen Eintrag anlegen. Diese versionierte Datei darf keine Zugangsdaten, geheimen Parameter oder privaten Inhalte enthalten:

```json
{
  "version": 1,
  "sites": [
    {
      "id": "beispiel",
      "base_url": "https://www.example.org/",
      "canonical_host": "www.example.org",
      "expected_title": "Willkommen · Beispiel",
      "detail_pages": ["index.php?seite=angebot"]
    }
  ]
}
```

Statt `expected_title` kann `content_marker` verwendet werden. Alle Einträge werden beim Laden validiert. Eine unvollständige Site blockiert die Prüfung, bis ihre Konfiguration korrigiert ist; Fehlermeldungen nennen die betroffene Site.

Für den Nachweis einer konkreten Release-Fassung `expected_release` und pro Detailseite den exakten erwarteten Titel konfigurieren. Die Website muss die passende öffentliche Release-ID auf Start- und Detailseiten ausliefern. Details und weitere Voraussetzungen stehen in der [CMS-07-Anleitung](cms-07-readme.md).

## Paket-Version verbindlich nachweisen

```sh
php bin/verify-site.php --require-release beispiel "$RELEASE_ID"
```

Die erwartete ID aus dem vor der Installation geprüften Paket übernehmen;
bei einer Rücknahme aus dem geprüften Vorgängerpaket. Niemals die ID von der
laufenden Seite ablesen und als Sollwert einsetzen. Der Prüfer übernimmt diese
ID nur für den aktuellen Aufruf, schreibt keine Konfiguration und installiert
nichts. Fehlt der exakte Detailseitentitel, schlägt die Konfigurationsprüfung
vor dem Netzabruf fehl. HTTP 200 mit altem Stand, ein alter Detailseiten-Cache
oder fehlende bzw. abweichende Release-Marker führen zu Exitcode 1.
Die normale Erreichbarkeitsprüfung bleibt separat.

## Nach Deployment prüfen

```sh
php bin/verify-site.php beispiel
php bin/verify-site.php --all
php bin/verify-site.php --after-deploy beispiel
```

In der angemeldeten Redaktion alternativ bei der Zielsite **Jetzt prüfen** oder **Nach Deployment prüfen** wählen. Der letztere Aufruf kennzeichnet den manuell gewählten Anlass und zeigt den UTC-Prüfzeitpunkt; er startet oder erkennt kein Deployment. Ergebnisse werden nicht gespeichert.

Exitcode **0** bedeutet, dass alle Pflichtprüfungen der ausgewählten Site beziehungsweise aller mit `--all` geprüften Sites erfolgreich waren. **1** bedeutet mindestens einen Prüf- oder Konfigurationsfehler oder einen ungültigen Aufruf. Ohne Release-ID bestätigt auch Exitcode 0 keine konkrete Release-Fassung.

HTTP 200 allein genügt nicht: Eine Hosting-Standardseite ohne erwarteten Inhalt oder passenden kanonischen Host ist ein Fehler. Eine grüne CI, ein Nachbarprojekt oder die neutrale Demo ist niemals ein Ersatz für die Prüfung der tatsächlich betroffenen Site.
