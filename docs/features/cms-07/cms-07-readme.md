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
      "expected_release": "cms-2026.12.20.1",
      "detail_pages": [
        {
          "path": "index.php?seite=angebot",
          "expected_title": "Angebot · Beispiel",
          "content_marker": "Unser Angebot"
        }
      ]
    }
  ]
}
```

Site-ID, HTTPS-Basisadresse mit abschließendem `/`, kanonischer Host und mindestens ein Detailseitenpfad sind Pflicht. `expected_title` oder `content_marker` muss nicht leer sein. Sind beide angegeben, genügt einer der beiden Treffer. Der Titel wird exakt verglichen, der Marker im Body-Text ohne Skripte und Styles gesucht. Detailseiten sind relative oder absolute Pfade auf der konfigurierten Site, keine Muster oder externen URLs; alle werden geprüft. Ihr Body-Text muss sich von der Startseite unterscheiden. Keine Zugangsdaten, geheimen Parameter oder privaten Inhalte in die Konfiguration eintragen.

Die öffentliche Startseite benötigt genau einen absoluten HTTPS-Canonical-Link auf den konfigurierten Host. Beim Hybrid-CMS wird dieser über `CMS_PUBLIC_BASE_URL` aktiviert; siehe [strukturierte Daten](../../api/structured-data.md). Die Prüfung benötigt PHP 8.3+, DOM und cURL sowie ausgehendes HTTPS mit gültiger Zertifikatsprüfung. Private und lokale IP-Adressen und andere Ports als 443 werden abgewiesen.

## Optional: konkrete Release-Fassung nachweisen

Ohne `expected_release` sind die bisherigen Pfadlisten weiterhin gültig, z. B. `"detail_pages": ["index.php?seite=angebot"]`. Das Ergebnis bestätigt dann Erreichbarkeit und konfigurierte Identität, aber **keine konkrete Release-Fassung**.

Für den Release-Nachweis verlangt jede Detailseite ein Objekt mit Pfad und **exaktem HTML-Titel**. Ein zusätzlicher Inhaltsmarker muss ebenfalls passen; er wird im Text ohne Skripte und Styles gesucht. Auf der tatsächlich ausgelieferten Startseite und jeder Detailseite muss genau ein direkter `<meta name="cms-release" content="cms-2026.12.20.1">`-Eintrag im HTML-`<head>` stehen. Der Wert muss dem erwarteten Release exakt entsprechen. Abweichende, fehlende oder doppelte Einträge schlagen fehl, auch bei HTTP 200.

Beim Hybrid-CMS die öffentliche Kennung des deployten Builds als `CMS_PUBLIC_RELEASE_ID` in der Web-PHP-Umgebung setzen, etwa die Commit-Kennung oder eine unveränderliche Build-ID. Sie besteht aus 1–80 Zeichen: mit Buchstabe/Ziffer beginnen; danach ASCII-Buchstaben, Ziffern, Punkt, Unterstrich oder Bindestrich. **Kein Geheimnis** verwenden. Der Marker erscheint nur auf Startseite und veröffentlichten Inhaltsdetailseiten, nicht auf Entwürfen, Fehlerseiten, in der Redaktion oder in der neutralen Pages-Demo. Die Kennung darf nie als Ersatz für das tatsächliche Deployment ausgetauscht werden. Ein erfolgreicher Check gilt nur für die geprüften öffentlichen URLs zum angegebenen Zeitpunkt; er bescheinigt weder eine komplette Installation noch andere Sites.

## Prüfen

```sh
php bin/verify-site.php beispiel
php bin/verify-site.php --all
php bin/verify-site.php --after-deploy beispiel
```

Exitcode **0** bedeutet: alle Prüfungen aller ausgewählten Sites erfolgreich. **1** bedeutet: mindestens ein Fehler, keine konfigurierte Site oder ungültiger Aufruf. In der angemeldeten Redaktion öffnet **CMS-07 · Veröffentlichten Stand prüfen** die Site-Liste; **Jetzt prüfen** startet die jeweilige Prüfung. CLI und Redaktion zeigen den Prüfzeitpunkt in UTC, den Befund und die erwartete bzw. beobachtete öffentliche Release-ID. Das Ergebnis gilt nur für die aktuelle Anfrage und wird nicht gespeichert.

Für die manuell ausgelöste Prüfung nach einem Deployment und deren Grenzen siehe [CMS-07 im Betrieb](cms-07-betrieb-readme.md).

HTTP 200 allein genügt nicht: Eine Hosting-Standardseite ohne passenden Titel/Marker oder Canonical-Host wird als Fehler und mögliche Hosting-Standardseite angezeigt. Ebenso scheitern fehlende Detailseiten, falsche Zielhosts oder TLS-/Redirect-Fehler. Bis zu fünf Redirects zwischen Basis- und kanonischem Host werden geprüft; andere Hosts und unsicheres HTTP werden nicht aufgerufen. Die Prüfung sendet keine Cookies oder Zugangsdaten und gibt keine Seiteninhalte aus.

Eine grüne GitHub-Action oder ein funktionierendes Nachbarprojekt prüft nicht die betroffene Site und ersetzt daher nie deren konkreten Nachweis. Die Prüfung veröffentlicht nichts und ändert keinen CMS-Status.
