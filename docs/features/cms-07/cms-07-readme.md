# CMS-07 · Veröffentlichten Stand prüfen

## Sites konfigurieren

Die versionierte Datei `config/sites.json` liegt außerhalb von `public/`. Sie enthält zunächst keine Sites; vor einer Prüfung muss mindestens eine Site eingetragen werden:

```json
{
  "version": 1,
  "sites": [
    {
      "id": "beispiel",
      "base_url": "https://www.example.org/",
      "canonical_host": "www.example.org",
      "expected_title": "Willkommen · Beispiel",
      "content_marker": "Willkommen bei Beispiel",
      "detail_pages": ["index.php?seite=angebot"]
    }
  ]
}
```

Site-ID, HTTPS-Basisadresse mit abschließendem `/`, kanonischer Host und mindestens ein Detailseitenpfad sind Pflicht. `expected_title` oder `content_marker` muss nicht leer sein. Sind beide angegeben, genügt einer der beiden Treffer. Der Titel wird exakt verglichen, der Marker im Body-Text ohne Skripte und Styles gesucht. Detailseiten sind relative oder absolute Pfade auf der konfigurierten Site, keine Muster oder externen URLs; alle werden geprüft. Ihr Body-Text muss sich von der Startseite unterscheiden. Keine Zugangsdaten, geheimen Parameter oder privaten Inhalte in die Konfiguration eintragen.

Die öffentliche Startseite benötigt genau einen absoluten HTTPS-Canonical-Link auf den konfigurierten Host. Beim Hybrid-CMS wird dieser über `CMS_PUBLIC_BASE_URL` aktiviert; siehe [strukturierte Daten](../../api/structured-data.md). Die Prüfung benötigt PHP 8.3+, DOM und cURL sowie ausgehendes HTTPS mit gültiger Zertifikatsprüfung. Private und lokale IP-Adressen und andere Ports als 443 werden abgewiesen.

## Prüfen

```sh
php bin/verify-site.php beispiel
php bin/verify-site.php --all
```

Exitcode **0** bedeutet: alle Prüfungen aller ausgewählten Sites erfolgreich. **1** bedeutet: mindestens ein Fehler, keine konfigurierte Site oder ungültiger Aufruf. In der angemeldeten Redaktion öffnet **CMS-07 · Veröffentlichten Stand prüfen** die Site-Liste; **Jetzt prüfen** startet die jeweilige Prüfung. Der Status gilt nur für die aktuelle Anfrage und wird nicht gespeichert.

HTTP 200 allein genügt nicht: Eine Hosting-Standardseite ohne passenden Titel/Marker oder Canonical-Host wird als Fehler und mögliche Hosting-Standardseite angezeigt. Ebenso scheitern fehlende Detailseiten, falsche Zielhosts oder TLS-/Redirect-Fehler. Bis zu fünf Redirects zwischen Basis- und kanonischem Host werden geprüft; andere Hosts und unsicheres HTTP werden nicht aufgerufen. Die Prüfung sendet keine Cookies oder Zugangsdaten und gibt keine Seiteninhalte aus.

Eine grüne GitHub-Action oder ein funktionierendes Nachbarprojekt prüft nicht die betroffene Site und ersetzt daher nie deren konkreten Nachweis. Die Prüfung veröffentlicht nichts und ändert keinen CMS-Status.
