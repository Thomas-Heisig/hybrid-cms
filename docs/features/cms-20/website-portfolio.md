# Website-Portfolio und getrennte Installationen

Das Website-Portfolio ist der erste betriebliche Schritt zu Punkt 11. Ein Betreiber kann
in **Website-Portfolio** mehrere Zielsites nach Marke, Land und Sprache filtern. Die
Karten führen zur öffentlichen Website und zu deren eigener Redaktion. Die Statusprüfung
der öffentlichen Ausgabe bleibt in [CMS-07](../cms-07/cms-07-betrieb-readme.md).
Das Portfolio liest keine Ziel-Datenbanken, übernimmt keine Sitzungen und schickt
keine Programme oder Inhalte an Ziele. Es ist keine zentrale Mandantenverwaltung.

## Ziel registrieren

In der Betriebsinstanz außerhalb von `public/` das bestehende `config/sites.json`
verwenden. Pro CMS-07-Ziel kann ein optionales `portfolio`-Objekt ergänzt werden.
Neutrales Beispiel:

```json
{
  "version": 1,
  "sites": [
    {
      "id": "beispiel-de",
      "base_url": "https://www.alpha.example.test/",
      "canonical_host": "www.alpha.example.test",
      "expected_title": "Alpha · Startseite",
      "detail_pages": ["index.php?seite=ein-beitrag"],
      "portfolio": {
        "name": "Alpha Werkstatt",
        "brand": "Alpha",
        "market": "DE",
        "locale": "de-DE",
        "theme": "Werkstatt"
      }
    }
  ]
}
```

`name`, `brand`, `market` und `locale` sind nötig; `theme` ist ein optionaler
gewünschter Anzeigename, kein Nachweis des aktiven Themes und keine Designumschaltung.
Ein CMS-07-Ziel ohne Portfolioangaben erscheint weiterhin in der Prüfung, nicht in der
Portfolioansicht. Die Zielredaktion wird als `admin.php` unter der kanonischen HTTPS-
Basis gebildet. Keine Zugangsdaten, Anmeldelinks oder Token in die Konfiguration schreiben.
Hosts der eingetragenen Sites dürfen sich weder als Basis- noch als kanonische Hosts
überschneiden; es werden keine Pfadmandanten auf derselben Domain eingerichtet.

## Getrennten Betrieb aufsetzen

Je Website ein eigener Webroot auf einem eigenen Host; getrennte private `var/`-Ordner,
Mediendateien, PHP-Sitzungsspeicher, Backups und Zugangsdaten. Bei MariaDB pro Installation
eine eigene Datenbank und ein Benutzer mit Rechten nur dort. Bei nicht vertrauensgleichen
Projekten eigene Betriebssystem-Benutzer/PHP-Pools verwenden. Die Betreiberinstanz sollte
nur für Personen zugänglich sein, die die Metadaten aller registrierten Ziele sehen dürfen.
Der Zugriff auf die Betreiberinstanz ist kein Zugriff auf eine Zielredaktion.

## Abnahme und Grenzen

Die CI prüft die Portfolioseite und zwei unabhängige lokale Installationen mit JSON
und SQLite. Sie prüft Anmeldung, getrennte Entwürfe, eigenständige Konfiguration,
Filter und die Ablehnung mehrdeutiger Host-Zuordnungen. Das ersetzt keine Abnahme echter
Hosts, Dateirechte oder Datenbankberechtigungen. Noch offen: gemeinsame Benutzerverwaltung
mit Mandantenrollen, zentrale Veröffentlichungs- und Änderungsoperationen, echtes
White-Label/Theme-Management, gemeinsam versionierte Design- und Content-Komponenten.
Für die Portfoliooberfläche werden die vorhandenen Admin-Bausteine wiederverwendet.
