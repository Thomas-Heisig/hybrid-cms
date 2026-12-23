# Öffentliche Inhalts-API v1

Die HTML-Website und die optionale API lesen denselben Inhaltsbestand. Pro Installation kann der Speicher JSON, SQLite oder MySQL/MariaDB sein. Eine Änderung in der Redaktion gilt für beide Ausspielwege; es gibt keinen separaten Import, Export oder Synchronisationsdienst.

## Freigabe und Grenzen

- In der PHP-Prozessumgebung `CMS_PUBLIC_API_ENABLED=1` setzen, um den Lesezugriff ausdrücklich zu erlauben. Andere Werte oder eine fehlende Variable liefern 404. Erst nach geprüfter Installation öffentlich freigeben. Der Schalter ist keine URL-Option.
- Nur veröffentlichte Seiten, Beiträge und Projekte. Keine privaten Daten, Zugangsdaten, Versionsnummern, Volltexte oder Anmeldesitzungen. Titel und Kurztexte sind reiner Text; verlinkte HTML-Seiten enthalten die Artikel.
- Keine Schreibaktionen und keine Freigabe fremder Browser-Ursprünge (CORS). Server-Clients oder derselbe Web-Ursprung können JSON abrufen. HTTPS ist Aufgabe des Webservers. Die API selbst setzt keine Cookies.
- Der Server sendet `Cache-Control: no-store`. Ein zurückgezogener Eintrag ist beim nächsten Aufruf nicht mehr sichtbar. Externe Systeme können bereits bezogene Inhalte in eigener Verantwortung kopieren.
- Links werden absichtlich relativ zum öffentlichen Dokumentenstamm ausgegeben. Kein Vertrauen in den HTTP-Host-Header und keine Abhängigkeit von einer speziellen Domain.

## Endpunkt

`GET /content-api-v1.php` liefert höchstens 20 Einträge. `limit` akzeptiert 1 bis 50. Ein optionaler `type`-Filter beschränkt auf `page`, `post` oder `project`. Über `after` wird die nächste Seite abgerufen:

```text
GET /content-api-v1.php?type=project&limit=10
GET /content-api-v1.php?type=project&limit=10&after=123
GET /content-api-v1.php?id=123
```

Der Server sortiert aufsteigend nach ID. Für die nächste Anfrage den unveränderten Typfilter und `next_after` übernehmen. `next_after: null` bedeutet Ende. IDs und Cursor sind Dezimalzeichenfolgen. Ein Detailaufruf akzeptiert ausschließlich `id`.

```json
{
  "version": 1,
  "items": [
    {
      "id": "123",
      "type": "project",
      "slug": "materialstudie",
      "title": "Materialstudie",
      "summary": "Ein kurzer Einblick in das Projekt.",
      "path": "index.php?seite=materialstudie"
    }
  ],
  "next_after": null
}
```

Der Einzelabruf liefert `{"version":1,"item":{...}}`. HEAD liefert nur Antwortheader. Fehler haben die Form `{"version":1,"error":"not_found"}`: 400 für ungültige Filter, 404 bei abgeschalteter API oder fehlenden bzw. nicht öffentlichen Einträgen, 405 für andere Methoden und 503 bei gestörtem Speicher.

## Tests

`python3 tests/content-api.py json sqlite` prüft die HTTP-Schnittstelle mit synthetischen Inhalten. Für `mysql` ausschließlich ein eigenes, leer bereitgestelltes Testschema und die im Haupt-README beschriebenen SQL-Umgebungsvariablen verwenden. Die Tests schreiben Testdaten in das gewählte Schema und löschen keine bestehenden Tabellen. GitHub CI führt alle drei Varianten mit einer temporären MariaDB aus.

### Redaktionelle Erstveröffentlichung

Klassische Inhalte können optional das zusätzliche Feld `editorial_publication_date` (`YYYY-MM-DD`) enthalten. Es bezeichnet ein im veröffentlichten CMS-Datensatz tatsächlich hinterlegtes Erstveröffentlichungsdatum, **nicht** den technischen Freigabezeitpunkt. Fehlt das Datum oder wurde es entfernt, bleibt das Feld in der API aus. Entwurfsdaten erscheinen weder im Einzelabruf noch in der Liste. Die übrigen Felder und die API-Version bleiben unverändert.
