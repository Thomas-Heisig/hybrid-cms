# Optionale statische Leseveröffentlichung (Split CMS)

Hybrid CMS behält seine PHP-Redaktion mit Datenbank, Medienrechten, E-Mail,
MCP, Recherche, Themenwerkstatt, Benutzerverwaltung und Freigaben. Der
statische Export ist ein zusätzlicher, **nicht automatisch aktivierter**
Veröffentlichungsweg. Er ersetzt weder die PHP-Installation noch ihren
Datenbestand. PHP und Python sind lediglich auf dem Bau-/Redaktionsrechner
notwendig; das exportierte Verzeichnis braucht nur einen statischen HTTPS-Host.

## Erstellen

Aus einer eingerichteten, materialisierten Split-Instanz mit PHP 8.3+,
PDO SQLite, GD und Python 3 (Standardbibliothek):

```sh
python3 tools/export-static.py --output /pfad/neues-release \
  --public-base-url https://lesen.example.org/ \
  --cms-base-url https://redaktion.example.org/
```

Das optionale `--cms-base-url` verweist auf eine **separate, aktive**
CMS-Basis. Bei dieser Betriebsform sind dynamische GET-Filter, die erweiterte
Suche, Kontakt, Themenwerkstatt, Rechner und öffentliche Galeriefunktionen
über die laufende PHP-Website erreichbar. Die statische Ausgabe selbst
enthält keine Serverprogramme, Administration, Mail- oder MCP-Endpunkte.
Ohne `--cms-base-url` entsteht ein eigenständiges, statisches Leseangebot:
Jeder veröffentlichte, gelistete Inhalt besitzt eine HTML-Datei; die lokale
Suche durchsucht Titel und Einleitungen und zeigt ohne JavaScript sämtliche
Inhalte als Linkliste. Serverfunktionen werden ausdrücklich als nicht im
Export verfügbar gekennzeichnet. Die aktive CMS-Instanz bleibt unverändert.

## Veröffentlichungsgrenze

- Nur aktuelle **gelistete** Veröffentlichungen (keine Entwürfe, älteren
  Fassungen, zukünftigen, zurückgezogenen, abgelaufenen oder unlisted
  Einträge) und zugehörige freigegebene Medien werden aufgenommen.
- Die bestehende öffentliche Split-Renderingstrecke wird verwendet, keine
  zweite Implementierung des Inhaltsmodells. Standardübersichten und
  Sprachfassungen bleiben eigene HTML-Dateien. Weitere serverseitige
  Filter/Paginierung nutzen bei Bedarf die konfigurierte CMS-Basis.
- Bilder werden über die normale öffentliche Medienschnittstelle verarbeitet;
  Textspuren, PDF, MP3 und MP4 werden nur über bereits freigegebene öffentliche
  Ausgaben übernommen. Unbekannte oder nicht zugeordnete Ressourcen brechen
  den Export ab. Die Auslieferung von MP4/MP3 und PDF bedarf geeigneter
  MIME-/Download- und Range-Unterstützung am Zielhost. Freigegebene, lokal
  eingebundene Theme-Bilder und die geprüfte Kartenbasis sind darstellbar.
- Dateien aus `private`, Datenbanken, Entwürfe, Rohkonfiguration, Authentifizierung,
  Mail, interne Recherche, Tokens, private Uploads und Programm-PHP werden
  niemals als Exportartefakte kopiert. Öffentliche JavaScript-Dateien sind
  ausdrücklich aufgelistet; auch die Suchfunktion nutzt nur statische Inhalte.
- `release.json` registriert SHA-256 und Größe sämtlicher Ausgabedateien,
  abgesehen vom Manifest selbst. Sitemap/Canonical verwenden das explizite
  statische Ziel, nicht den Host der Redaktion. Eine statische Ausgabe mit
  identischer Quelle und identischer Basis ist reproduzierbar.

## Abnahme vor dem Einsatz

1. Während des Builds redaktionelle Schreibzugriffe, Rechteänderungen und
   Programmupdates pausieren. Die Hauptdatenbanken werden in den Renderern
   `query_only` geöffnet; Seitenstatistik wird deaktiviert. Der Export erkennt
   Änderungen der Hauptdatenbanken und erfassten Konfigurationsdateien und
   verweigert dann die Freigabe. Diese Prüfung ersetzt keine vollständig
   ruhende Instanz bzw. getestete Sicherung.
2. In einem neuen, privaten Geschwisterverzeichnis des Zielpfads erzeugt der
   Export ein vollständiges Paket und aktiviert das Ergebnis erst durch eine
   Umbenennung. Ein vorhandener Ausgabeordner wird nicht überschrieben.
3. Zweite identische Ausgabe erzeugen und Hashes prüfen; auf einem lokalen
   statischen Server Startseite, alle Kategorien, Medien, Navigation,
   Barrierefreiheitsfunktionen, Link zur Redaktion und Pflichtseiten testen.
   Insbesondere bei neuen projektspezifischen Templates können bislang
   nicht unterstützte Assets oder HTML-Elemente einen sicheren Abbruch
   verursachen. Die dynamische Website bleibt dabei erreichbar.
4. Erst **nach** Abnahme das vollständige Release kontrolliert zum statischen
   Host übertragen. Vorherigen Stand für Rücknahme aufbewahren. Bei einem
   Unterpfad `robots.txt` am Hostroot zusätzlich verwalten. Am Zielhost
   `Content-Type`, `X-Content-Type-Options: nosniff`, eine geeignete CSP und
   `Referrer-Policy` setzen; PHP-Header werden im Dateihosting nicht ausgeführt.
5. Änderungen am CMS wirken erst mit einem neuen statischen Build. Insbesondere
   Rechtewiderrufe und Zurückziehen von Veröffentlichungen benötigen eine
   sofortige neue statische Veröffentlichung bzw. Entfernung des alten
   Releases einschließlich gegebenenfalls CDN-Caches. Den Export deshalb
   nicht ohne getesteten Aktualisierungsprozess als Ersatz betreiben.

Ein transparenter serverseitiger HTML-Cache/inkrementelle Neugenerierung ist
bewusst **nicht** Teil dieses optionalen statischen Releasewerkzeugs: ein
späterer Cache muss Veröffentlichungs-, Rechte-, Theme- und Ablaufereignisse
atomar berücksichtigen sowie Sprache und Vorschau korrekt trennen. Bis dahin
läuft die normale dynamische Auslieferung unverändert weiter.
