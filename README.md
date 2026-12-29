# Hybrid CMS

[![PHP syntax](https://github.com/Thomas-Heisig/hybrid-cms/actions/workflows/php-lint.yml/badge.svg)](https://github.com/Thomas-Heisig/hybrid-cms/actions/workflows/php-lint.yml)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License: MIT](https://img.shields.io/github/license/Thomas-Heisig/hybrid-cms)](LICENSE)

Ein schlankes PHP-CMS für eigenständige Websites. Redaktion und öffentliche HTML-Ansicht arbeiten pro Installation mit einem gemeinsamen Datenbestand. Das Repository enthält weder Inhalte noch Daten einer bestehenden Website.

**[Öffentliche Demo mit fiktiven Inhalten öffnen](https://thomas-heisig.github.io/hybrid-cms/)** · [Lokaler Start](#lokaler-start) · [Speicherwahl](#speicherwahl-bei-einer-neuen-installation)

## Betriebsarten und eigenständige Projekte

Die [Architektur für dynamische und statische Veröffentlichung](docs/architecture/hybrid-operating-modes.md) hält Redaktion, öffentliches Lese-Release und individuell gehostete Projekte getrennt. Bestehende PHP-Funktionen bleiben erhalten.

- [Statische Lese-Releases aus dem Split-Core](docs/architecture/split-static-release.md): freigegebene Inhalte und Medien ohne PHP-Hosting ausliefern; dynamische Funktionen bleiben über die PHP-Instanz erreichbar.
- [Eigene statische Projekte hosten](docs/features/static-project-hosting.md): geprüfte Ordner-/ZIP-Releases für eine separate HTTPS-Origin.
- [Individuelle Projekte und Rechner](docs/features/individual-projects-calculators.md): private Projektentwürfe, Standardrechner und individuelle Formeln.
- [Kindvorlagen und Theme-Vererbung](docs/theme-child-templates.md): versionierte eigene Vorlagen auf Basis vorhandener Themes.
- [Modulversionen und Abhängigkeiten](docs/features/extensions/erweiterungen.md): kontrollierte, separat aktualisierbare deklarative Erweiterungen.
- [Sichere Core-Releases](docs/split-core-update.md): reproduzierbare Builds, geprüfte Programmpakete und Rückkehr zum vorherigen Stand.

## Optionale Betriebs- und Redaktionsfunktionen

Der Core stellt grundlegende CMS-Funktionen ohne verpflichtende kostenpflichtige Add-ons bereit. Bestehende Websites behalten ihren Modus; Zusatzfunktionen werden ausdrücklich je Installation ausgewählt.

- [Hosting-Scanner und Betriebsmodus](docs/architecture/public-delivery-options.md), einschließlich realer Release-Hashprüfung und optionalem Einsteiger-/Expertenmodus.
- [Live-HTML-Cache und Vor-Rendering](docs/architecture/public-html-cache.md) für geeignete öffentliche Leseartikel; standardmäßig aus.
- [Nichtdestruktive Bildbearbeitung](docs/features/non-destructive-image-editor.md), [Kindartikel](docs/features/child-articles.md) und [Theme Builder](docs/theme-builder.md).
- [Lokalisierung](docs/architecture/localization.md) und [Drittanbieter-Adapter](docs/features/extensions/erweiterungen.md), keine ungeprüfte fremde Programmausführung.
- [Hintergrundprüfungen und Warteschlange](docs/architecture/background-jobs.md) für unabhängige lokale Wartung; standardmäßig aus.
- [Optionale Git-Redaktion](docs/features/git-editorial-option.md) mit explizitem Text-Export und feldgenauer Entwurfsübernahme.

## Neue Split-Distribution (Integrationsstand)

Vor der Einrichtung der nativen Split-Distribution bitte die [tatsächliche PHP-/SQLite-Laufzeit prüfen](docs/split-host-requirements.md).

[Neue Website im Browser einrichten](docs/web-setup.md): vorbereitete, leere Instanz mit einmaliger privater Eigentümer-Freigabe. Bestehende Installationen werden nicht verändert.

[Native Medienmetadaten und Originalquellen](docs/native-media-provenance.md): Upload, private redaktionelle Angaben vor Freigabe, geprüfter Quellenlink und sichere Wiederherstellung.

Der gemeinsame neutrale Split-Core liegt in `core/`; die zugehörigen HTTP-Einstiege und ausgelieferten Programmassets liegen unter `split-distribution/public/`. Die [Split-Distribution und Migrationsgrenze](docs/architecture/split-distribution.md) beschreibt den isolierten Testbetrieb und den exakten Abgleich mit einem Projekt. Die bestehende Demo und die alte Distribution bleiben bis zur nachgewiesenen Migration kompatibel. Kein produktiver Cutover und keine Übernahme echter Website-Daten.

## Was heute funktioniert

- Seiten, Beiträge und Projekte als Entwurf speichern, veröffentlichen und zurückziehen. [Geschützte Vorschau](docs/features/cms-01/cms-01-readme.md) für gespeicherte Entwürfe und ungespeicherte Eingaben.
- [Freigabecheck](docs/features/cms-02/cms-02-readme.md) prüft den tatsächlichen Inhalt dieses Editors vor Veröffentlichung. Fehler blockieren Veröffentlichung, Entwürfe bleiben speicherbar.
- [CMS-03](docs/features/cms-03/cms-03-readme.md) ergänzt einen separaten Klartexteditor für strukturierte Typen, Themen und Beziehungen.
- [Lokale Redaktionskonten und Audit (CMS-15, Teilstufe)](docs/features/cms-15/cms-15-local-roles.md): optionaler begrenzter Redaktionsarbeitsplatz mit getrennten Konten, privaten Vorschlagsentwürfen, geprüften Auditbelegen und lesender Prüfung; keine Veröffentlichungsrechte und kein Parallelbetrieb mit Site-Accounts.
- [KI- und Redaktionsvorschläge (CMS-19)](docs/features/cms-19/cms-19-readme.md) mit privater Prüfung, Herkunft, Quellen und ausdrücklicher Übernahme ausschließlich in neue Arbeitsfassungen; keine automatische Veröffentlichung oder externe Modellanfrage.
- [Haupt- und Nebenthemen](docs/features/cms-03/klassische-themen.md) auch für klassische Seiten, Beiträge und Projekte; wirksam erst mit der Veröffentlichung.
- Passwortgeschützte Redaktion mit Seitenleiste: Übersicht, Seiten & Beiträge, Strukturierte Inhalte, Medienbibliothek, Weiterleitungen, Sicherung, Erweiterungen und Website prüfen; bei aktivem CMS-17 zusätzlich Rechner und Tabellen. Entwürfe sind für Besucher nicht erreichbar; alte Formulare überschreiben keine neueren Änderungen.
- JSON, SQLite oder eine eigene MySQL-/MariaDB-Datenbank für Neuinstallationen. SQLite ist die Voreinstellung.
- [Öffentlicher Katalog](docs/features/cms-08/typfilter.md) mit Kartenbildern, alternativen Kartenzielen und kombinierbaren Typ- und Themenfiltern in PHP. Die statische Demo hat nur den Typfilter.
- Eigenes Layout für die öffentliche Website mit Navigation und Themenkarten. Die GitHub-Pages-Demo verwendet diese öffentliche Ansicht, ohne Redaktion oder PHP auf Pages.
- [Volltext- und Facettensuche](docs/features/querschnitt/q-01-suche-readme.md) für veröffentlichte Inhalte und Themen in der PHP-Installation.
- [Bibliothek und Lernkapitel (CMS-10)](docs/features/cms-10/cms-10-readme.md) mit Inhaltsverzeichnis und versionierten Lernbausteinen.
- Optionale [Rechner und Tabellen (CMS-17)](docs/features/cms-17/cms-17-readme.md) mit getrennten Eingaben, Einheiten, Formeln und Hinweisen, sicherer Mathematik-Auswertung und eigenem Redaktionsbereich. Projektspezifische Steuerformeln bleiben außerhalb des Kerns.
- [CMS-07](docs/features/cms-07/cms-07-readme.md) prüft konfigurierte veröffentlichte Sites über HTTPS; CI und Nachbarprojekte ersetzen diesen Nachweis nicht.
- Optionale [öffentliche Lese-API](docs/api/content-api.md) und [Schema.org-JSON-LD mit kanonischen URLs](docs/api/structured-data.md). Beide greifen nur auf veröffentlichte Inhalte zu und sind standardmäßig aus.
- [CMS-09-Medienbibliothek](docs/features/cms-09/cms-09-readme.md) für private Uploads von Bildern, Dokumenten, Audio und Video, responsive Bildvarianten und kontrollierte Downloads. Entwürfe bleiben auch über direkte Datei-Adressen geschützt.
- [Erweiterungen](docs/features/extensions/erweiterungen.md) sind geprüfte Konfiguration, kein fremder Code: Ein Manifest darf nur feste Fähigkeiten füllen, ein Katalog prüft die Prüfsumme. Aktivieren und Entfernen wirken sofort auf die öffentliche Ausgabe.

## Lokaler Start

Voraussetzung: PHP 8.3+ mit `mbstring`, `dom`, `fileinfo` und `gd` sowie die Erweiterung für den gewählten Speicher.

Nach einem frischen Git-Klon das lokale Datenverzeichnis anlegen. Unter Windows die Zugriffsrechte zusätzlich im Dateisystem auf das Betriebskonto beschränken.

```sh
php -r "is_dir('var') || mkdir('var', 0700);"
php bin/setup.php "Name der Website" sqlite
php bin/set-password.php
php -S 127.0.0.1:8000 -t public
```

[Öffentliche Vorschau](http://127.0.0.1:8000/)  
[Redaktion](http://127.0.0.1:8000/admin.php)

Zuerst einen Entwurf erstellen. Erst die Wahl „Veröffentlicht“ und Speichern macht ihn auf der Startseite und unter seiner Adresse sichtbar. Kein Standardkonto; Passwort nur an einer privaten Konsole festlegen. PHP-Entwicklungsserver nicht öffentlich verwenden.

Die Redaktion verweigert Anmeldungen ohne HTTPS. Das Sitzungs-Cookie setzt `Secure`, `HttpOnly` und `SameSite=Strict`. Für die lokale Entwicklung ist HTTP nur beim eingebauten PHP-Server zulässig, wenn Server und Gegenstelle auf Loopback liegen. Betreibe diesen Entwicklungsserver nicht hinter einem öffentlichen Proxy. Bei TLS-Terminierung muss ein vertrauenswürdig konfigurierter Webserver bzw. FastCGI-Proxy PHPs Serverparameter `HTTPS=on` (oder `1`) setzen. Das CMS wertet weder `Forwarded` noch `X-Forwarded-Proto` aus. `session.auto_start` muss deaktiviert bleiben.

**Abmelden** beendet die aktuelle Redaktionssitzung auf dem Server und entfernt ihr Cookie im Browser. Falls andere Browser oder Geräte ebenfalls ausgeschlossen werden sollen, an einer geschützten Konsole `php bin/set-password.php` ausführen. Die Passwortänderung entwertet alle bisherigen Redaktionssitzungen; das Passwort und die Datenbank gehören nicht ins Git-Repository. Der Starter hat einen Installationszugang, keine getrennten Benutzerkonten. Eine rein statische Veröffentlichung kann weder diesen Zugang noch Benutzer verwalten; die Redaktion braucht eine eigene PHP-Installation auf HTTPS.

Nur `public/` darf der Dokumentenstamm sein. `app/`, `bin/` und `var/` bleiben außerhalb. Datenbank, Medien, Anmeldedaten und Sicherungen nicht in Git einchecken. Vor Veröffentlichung pro Site u. a. TLS, Redaktion/Backups und Rechtstexte prüfen. Dieser Starter liefert noch keine fertige Multisite-, Rollen- oder Audit-Verwaltung.

## Gemeinsamer CMS-Kern und getrennte Website-Daten

Lokal und online soll derselbe freigegebene PHP-Programmstand laufen. Pro
Installation bleiben Website-Konfiguration, echte Inhalte, Medien,
Datenbank und Zugangsdaten separat. In den öffentlichen Core gehören
nur wiederverwendbare Funktionen und fiktive Beispiele. Die statische
Demo ist kein Ersatz für die PHP-Redaktion oder deren Abnahme.

[Mehrdatei-Programmkorrektur im Wartungsfenster](docs/features/update/programmpaket-readme.md): exakter Plan, v1 bis fünf oder v2 bis zwölf feste freigegebene PHP-Module und Rücknahme; kein allgemeiner Live-Installer.

Ein Programmupdate ersetzt keine Inhalte. Inhalte werden bewusst und
getrennt importiert; eine Wiederherstellung ist ein eigener Vorgang.
Vor einem Release dieselbe PHP-Anwendung auf einem neutralen Testbestand
und zusätzlich mit einer Kopie der betroffenen Installation prüfen, ohne
deren laufenden Datenbestand oder Zugangsdaten zu veröffentlichen.

Die Prüfung im Git-Checkout meldet Site-Namen in versionierten Core-Pfaden
und Textdateien, ohne Dateiinhalte auszugeben oder Dateien zu verändern.
Im abgeleiteten Repository begrenzt `--lock` sie auf das `blobs`-Register
der gemeinsamen Dateien. Ohne Lock werden `app/`, `bin/`, `config/`,
`docs/features/` und `public/` geprüft. Es zählt der Commit, nicht die
unversionierte Arbeitskopie.

```sh
python tools/check-core-boundary.py --forbid beispielprojekt
python tools/check-core-boundary.py --forbid beispielprojekt --lock config/hybrid-core.lock.json
```

Exit-Status: `0` ohne Treffer, `1` bei Projektbezügen, `2` bei einem
Prüffehler. Die Prüfung ergänzt den Paket- und Funktionsabgleich; sie ist
kein Nachweis für das Verhalten auf dem Host.

## Eigene Gestaltung der öffentlichen Website

[Gestaltungsvorlagen](docs/features/design/gestaltungsvorlagen.md) bieten zwei optionale visuelle Einstiege, **Klartext** und **Werkbuch**, sowie den unveränderten Standard. Die Auswahl bleibt in der lokalen PHP-Installation; die Handbuchseite dokumentiert die getrennten Funktionsprofile und deren Ausbaustufen.

Optional kann eine PHP-Installation ihre eigenen Regeln als echte Datei
`public/assets/site.css` ablegen. Das CMS bindet sie nach
`public/assets/public.css` ein, ohne den gemeinsamen Programmcode zu ändern.
Es gibt keinen konfigurierbaren Dateipfad; symbolische Links werden nicht
eingebunden.

Für mehrere feste Projekt-Themes kann eine vertrauenswürdige, mit dem
Programmcode ausgelieferte Datei `app/site-theme.php` optional die Funktion
`hybridCmsSiteTheme(): array` definieren. Sie kann eine zusätzliche
`theme-…`-Body-Klasse und bis zu acht CSS-Dateinamen liefern:

```php
<?php
function hybridCmsSiteTheme(): array
{
    return ['class' => 'theme-mein-projekt', 'styles' => ['theme-mein-projekt.css']];
}
```

Stile werden in dieser Reihenfolge geladen: `public.css`, optional
`site.css`, dann die in der Reihenfolge des Adapters zugelassenen Dateien.
Adapter-Stile müssen als echte, nicht verlinkte Dateien direkt in
`public/assets/` liegen. Ungültige, doppelte und nicht vorhandene Dateien
werden ausgelassen. Die Basis-Klassen `theme-stone starter` bleiben erhalten.
Der PHP-Adapter ist ein Teil des vertrauenswürdigen Projektcodes, kein Upload
und keine redaktionelle PHP-Erweiterung. Die neutrale GitHub-Pages-Demo
liefert keinen Adapter aus.

### Navigation, Inhaltsverzeichnis und Footer

Die öffentliche Navigation verlinkt direkt auf die Bibliothek (veröffentlichte
Kapitel). Klassische Beiträge mit mindestens zwei strukturierten Überschriften
erhalten automatisch ein Inhaltsverzeichnis mit Sprungmarken. Das gilt auch
für die geschützte Vorschau. Klartext und Beiträge mit nur einer Überschrift
bleiben unverändert.

Der Projektadapter kann außerdem `hybridCmsSiteFooterMode(): string`
definieren. Erlaubt sind `sticky` (Standard), `static` (normaler Seitenfluss)
und `fixed` (dauerhaft am Fensterrand, sobald das Fenster groß genug ist).
Ein gültiger Serverwert in `CMS_STICKY_FOOTER` hat Vorrang; ein ungültiger
Wert führt zum Projektstandard oder zu `sticky` zurück. Bei schmalen oder
kurzen Fenstern bleibt ein auf `fixed` gestellter Footer im normalen
Seitenfluss, damit er keine Inhalte verdeckt. Die bisherigen Sticky-Attribute
bleiben im Sticky-Modus verfügbar.

### Optionales Website-Symbol

Der fest installierte Projektadapter `app/site-theme.php` kann zusätzlich
`hybridCmsSiteFavicon(StarterStorage $store): ?int` definieren. Er liefert die ID
eines veröffentlichten Rasterbilds oder `null`. Das CMS verwendet nur dessen
erzeugte Miniatur; Entwürfe, zurückgezogene Bilder, PDFs und nicht verfügbare
Dateien werden nicht als Symbol ausgegeben. Ein optionales projektseitiges
`public/favicon.svg` dient bei aktivem Adapter als feste Rückfalloption.
Das SVG ist ein vertrauenswürdiger Teil der Installation, kein Medien-Upload;
symbolische Links und vom Adapter übergebene URLs sind nicht zugelassen.
Ohne diese Funktion bleibt die Standardausgabe unverändert.

### Fiktive Inhalte in einer leeren Testinstallation

Nur für eine separate, leere Hybrid-CMS-Testinstallation kann der Betreiber
in der PHP-Prozessumgebung `CMS_ENABLE_DEMO_DATA=1` setzen. In **Redaktion →
Übersicht → Optionale Demo-Daten** legt eine ausdrückliche Bestätigung drei
klar als **DEMO** gekennzeichnete, fiktive Inhalte an und veröffentlicht sie:
eine Seite, einen Beitrag und ein Projekt. Die Anwendung lädt ohne diese
beiden Freigaben nichts. Eine belegte Installation wird nicht überschrieben,
auch nicht bei paralleler Bearbeitung oder erneutem Absenden. Website-Name,
Anmeldung und Speicherwahl bleiben unverändert. Ohne Umgebungsvariable ist die
Funktion nicht verfügbar. Die statische GitHub-Pages-Demo ist davon unabhängig.

## Öffentliche Lese-Demo

Den zuletzt bestätigten Stand, die dazugehörigen Workflow-Läufe und die Abgrenzung zum PHP-Betrieb findest du unter [Deployment und Live-Stand](docs/deployment.md).

Die [GitHub-Pages-Demo](https://thomas-heisig.github.io/hybrid-cms/) zeigt die tatsächliche öffentliche PHP-Ansicht als statischen Export mit fiktiven Beispielinhalten. Sie ist **keine laufende PHP-Installation**: Anmeldung, Redaktion und Schreibfunktionen stehen nur in einer eigenen Installation zur Verfügung. Pages enthält nur HTML, CSS und den MIT-Lizenzhinweis, keine Datenbank, Zugangsdaten, Entwürfe oder PHP-Dateien.

Lokal reproduzieren (Python 3 und PHP wie oben; Demo-Export und PHP-Redaktion nicht gleichzeitig auf Port 8000 starten):

```sh
python3 demo/build.py --output _site
python3 -m http.server 8000 --bind 127.0.0.1 --directory _site
```

Der Export erzeugt in einem temporären Verzeichnis einen eigenen JSON-Testbestand und nutzt die öffentliche PHP-Ausgabe. Anschließend prüft er, dass ein privater Entwurf nicht erreichbar ist, nur erlaubte Dateien exportiert werden und relative Links auch unter einem GitHub-Pages-Unterpfad funktionieren. Das Ausgabeziel muss neu sein; der Build überschreibt keine vorhandenen Dateien.

Einmalig im Repository **Settings → Pages → Source → GitHub Actions** wählen. Der Workflow `Static CMS demo` baut und prüft auf Pull Requests; veröffentlichen darf nur `main` nach erfolgreichem Build. Es werden keine Zugangsdaten für Alfahosting oder andere Websites benötigt.

## Statischer Export einer eigenen Website

`python3 bin/export-static.py --output /pfad/neues-release --public-base-url https://example.org/archiv/` erstellt ausdrücklich einen neuen, nur lesbaren Export des öffentlich freigegebenen Installationsbestands. Das Ziel muss außerhalb der Installation liegen. Im Unterschied zur GitHub-Pages-Demo sind dies reale Inhalte; das Ergebnis wird nicht automatisch veröffentlicht. Die [Anleitung zu CMS-16](docs/features/cms-16/cms-16-statischer-export.md) beschreibt den derzeitigen Funktionsumfang, Grenzen interaktiver Komponenten und die separate Betriebsprüfung.

## Speicherwahl bei einer neuen Installation

| Befehl für die erste Einrichtung | Speicher |
| --- | --- |
| `php bin/setup.php "Beispiel"` oder `php bin/setup.php "Beispiel" sqlite` | `var/site.sqlite` im Dateisystem. Voreinstellung; PHP PDO SQLite nötig. |
| `php bin/setup.php "Beispiel" json` | `var/content.json` im Dateisystem. Unter Linux mit lokaler Platte empfohlen; PHP-Sperren und atomarer Dateiaustausch sind erforderlich. |
| `php bin/setup.php "Beispiel" mysql` | Eigene, **leere** MySQL- oder MariaDB-Datenbank. PHP PDO MySQL nötig. |

Für `mysql` vor der Einrichtung die PHP-Umgebung auf dem Server mit `CMS_DB_HOST`, `CMS_DB_PORT`, `CMS_DB_NAME`, `CMS_DB_USER` und `CMS_DB_PASSWORD` versorgen; derselbe Datenbankzugang muss der CLI und dem Web-PHP zur Verfügung stehen. Bei einem entfernten Datenbankserver zusätzlich `CMS_DB_CA` auf die vertrauenswürdige CA-Datei außerhalb von `public/` setzen; TLS und Serveridentität werden geprüft. Unverschlüsselt sind nur `127.0.0.1` oder `localhost` vorgesehen. Die Einrichtung braucht das Anlegen von Tabellen und einer Ansicht im eigenen leeren Schema; der laufende Betrieb benötigt keine administrativen Globalrechte. Zugangsdaten nicht in die Kommandozeile, in Git, in die öffentliche Website oder in Support-Nachrichten schreiben. Dienste getrennt konfigurieren.

Die Einrichtung speichert die Wahl und eine Installationskennung in `var/storage.json`, **ohne Datenbankpasswort**. Inhalte, Admin-Passworthash, Sperrzähler und Versionsnummern gehören zum gewählten Speicher. Bei fehlender Konfiguration, gestörter Datenbank oder beschädigtem JSON wechselt die Website nicht auf ein Ersatzsystem. Kopiere `var/storage.json` mit der passenden Daten-Sicherung. JSON nutzt eine getrennte Sperrdatei und ersetzt die Datendatei erst nach vollständigem Schreiben; die JSON-Datei ist auf 16 MiB begrenzt. Für größere Datenbestände oder parallel arbeitende PHP-Server eine dedizierte Server-Datenbank vorziehen.

Dies sind Optionen für **Neuinstallationen**. Eine bestehende Site wird damit nicht umgestellt. Nicht den Treiber in `var/storage.json` editieren, keine alten Daten in den neuen Speicher kopieren und bei fehlgeschlagenem SQL-Setup keine Tabellen löschen. Für einen späteren Wechsel unter **Sicherung → Speicherwechsel vorbereiten** den Offline-Befehl anzeigen lassen. Der Assistent wechselt nichts selbst. [Sicherungsumfang, Wiederherstellung und Wechsel](docs/features/cms-06/cms-06-readme.md) vorab prüfen; Rechner und Tabellen sind separat zu sichern und zu übertragen.

## Bestehende Installationen aktualisieren

### Bestehende Installationen auf CMS-04 und CMS-05 aktualisieren

Vor dem Wechsel die aktive JSON-Datei bzw. SQL-Datenbank sowie `var/storage.json` sichern und Schreibzugriffe unterbrechen. Mit der neuen Programmversion im Installationsverzeichnis zuerst `php bin/migrate-cms04.php`, danach `php bin/migrate-cms05.php` und für strukturierte Fassungen `php bin/migrate-cms04-structured.php` ausführen. Erst nach Erfolg die PHP-Installation wieder freigeben. Die Migration übernimmt vorhandene Veröffentlichungen und Entwürfe; sie ändert keine bestehenden URLs. Neue Installationen sind bereits vorbereitet. Für die statische GitHub-Pages-Demo ist keine Migration notwendig.

Klassische und strukturierte Inhalte haben jeweils eine getrennte öffentliche Fassung und Arbeitsfassung. Der eigene Editor für strukturierte Inhalte bewahrt dabei auch die Beziehungen der veröffentlichten Fassung. Zum Entfernen einer laufenden Veröffentlichung gibt es eine eigene Aktion; ein Entwurf ersetzt sie nicht.

### Optionale Rechner und Tabellen aktivieren

Nach der Datensicherung auf der eingerichteten PHP-Instanz `php bin/migrate-cms17.php` ausführen und erst danach `CMS_CALCULATOR_ENABLED=1` setzen. Der [CMS-17-Leitfaden](docs/features/cms-17/cms-17-readme.md) erklärt Vorschau, Veröffentlichung und separate Sicherung. Ein automatisches Update aus Git ist noch nicht verfügbar; siehe [manuellen Betrieb](docs/deployment.md#eine-eigene-php-installation-aktualisieren).

### Medienbibliothek aktivieren

Bei einer bestehenden Installation vor dem ersten Öffnen der Medienbibliothek eine Sicherung erstellen und `php bin/migrate-cms09.php` ausführen. Uploads liegen in `var/media`, außerhalb von `public/`; das Datenverzeichnis muss privat bleiben. Details und Grenzen stehen im [CMS-09-Leitfaden](docs/features/cms-09/cms-09-readme.md).

## Lese-API und strukturierte Daten

Diese Optionen gelten für eine eigene PHP-Installation, nicht für die statische Demo:

| Einstellung in der PHP-Serverumgebung | Wirkung |
| --- | --- |
| `CMS_PUBLIC_API_ENABLED=1` | `GET` und `HEAD` auf `content-api-v1.php`. Liefert Titel, Kurztext und relative Seitenlinks öffentlicher Inhalte; filter- und seitenweise abrufbar. Keine Volltexte, Entwürfe, Schreibzugriffe oder Cookies. [API-Details](docs/api/content-api.md) |
| `CMS_PUBLIC_BASE_URL=https://www.example.org/wissen/` | Optionaler kanonischer Link und Schema.org-JSON-LD für Startseite und veröffentlichte Detailseiten. Die Adresse kommt aus der Konfiguration, nicht aus Browser-Headern. [Schema.org-Details](docs/api/structured-data.md) |
| `CMS_STICKY_HEADER=0` | Schaltet den standardmäßig haftenden Header aus. `false`, `no` und `off` sind gleichwertig. |
| `CMS_STICKY_FOOTER=static` | Footer bleibt im Seitenfluss (`0`, `false`, `no` und `off` sind gleichwertig). Auch `sticky` und `fixed` sind gültig; ohne Einstellung gilt der Projektstandard. |

#Die Redaktionsansicht bietet eine [SEO- und Suchvorschau](docs/features/seo/seo-redaktion.md) mit getrenntem Arbeits- und Veröffentlichungsstand.

## Sitemap, robots.txt und Open Graph

Mit konfigurierter kanonischer HTTPS-Basis liefert der dynamische PHP-Betrieb
`/sitemap.xml`, `/robots.txt` und Open-Graph-Metadaten an öffentlichen
Detailseiten und auf der Startseite. Die Open-Graph-URL ist dieselbe wie der
Canonical-Link. Sitemap und Metadaten verwenden ausschließlich veröffentlichte
Fassungen; Entwürfe und zurückgezogene Inhalte werden nicht angekündigt.
`robots.txt` ersetzt weder Anmeldung noch Zugriffsschutz.

Die Site muss `CMS_PUBLIC_BASE_URL` explizit setzen oder dieselbe feste
HTTPS-Basis aus einem vertrauenswürdigen `app/site-theme.php` mit
`hybridCmsSitePublicBaseUrl(): string` liefern. Der Serverwert hat Vorrang;
wenn er ungültig ist, wird keine Ersatzadresse aus einem Request-Header
abgeleitet. Ohne gültige Basis liefert die Sitemap 404 und robots.txt bittet
Crawler, die Installation nicht zu durchsuchen. Apache verwendet die mitgelieferten
Rewrite-Regeln. Andere Server müssen die beiden öffentlichen Pfade intern auf
`search-metadata.php?document=sitemap` bzw. `search-metadata.php?document=robots`
abbilden. Suchmaschinen lesen die robots.txt am Origin-Wurzelpfad; bei
Unterverzeichnis-Installationen diesen zusätzlich zentral konfigurieren.
Der statische Lese-Demo-Export kann seine eigene Sitemap, robots.txt und
passende Canonical- und Open-Graph-Tags erzeugen. Dazu die endgültige
HTTPS-Zieladresse mit abschließendem Schrägstrich angeben, zum Beispiel:

```sh
python3 demo/build.py --output _site --public-base-url https://example.org/cms-demo/
```

Ohne diese Option bleibt der lokale Demo-Build ohne öffentliche Metadaten.
Die Demo verwendet nur Beispieldaten, keine Live-Inhalte. Bei einem
Projektpfad wie `/cms-demo/` liegt die erzeugte robots.txt als Vorlage im
Artefakt; für Crawler ist die zentral verwaltete Datei an `/robots.txt`
maßgeblich. Dort kann die Projekt-Sitemap eingetragen werden.

Diese Ausgaben verwenden dieselbe Veröffentlichungssicht wie die HTML-Website. Änderungen in der Redaktion brauchen keinen zusätzlichen Abgleich. Zurückgezogene Inhalte werden bei neuen Anfragen nicht mehr ausgeliefert; bereits anderweitig kopierte Inhalte lassen sich nicht zurückrufen.

## Dokumentation

- [Dokumentationsübersicht](docs/README.md) und [Hilfe für Redaktion und Betrieb](docs/help/README.md)
- [Redaktioneller Leitfaden](docs/help/redaktion.md), [Fehlerdiagnose und Support](docs/help/fehlerdiagnose.md) und [Beitragsleitfaden](docs/help/beitragen.md)
- [Deployment und Live-Stand](docs/deployment.md)
- [Optionaler Kontakt-Eingang](docs/features/cms-18-contact-inbox.md): geschütztes Formular mit separatem privaten Nachrichtenspeicher, ohne Aufnahme in Inhalte oder deren Backups.
- [Roadmap und To-do](docs/roadmap/TODO.md): priorisierte Aufgaben und vollständiger Funktionskatalog
- [Website-Vergleich](docs/roadmap/website-vergleich.md): Stärken der Referenzseiten und konkrete Anforderungen an das CMS

## Tests und Grenzen

- GitHub Actions prüft PHP-Syntax sowie das Verhalten mit JSON, SQLite und MariaDB 11.4: Anmeldung, Entwürfe, konkurrierende Bearbeitung, Veröffentlichung und Rücknahme. CMS-09 prüft Medien-Upload, private Vorschau, öffentliche Auslieferung sowie Backup-Wiederherstellung. Separate HTTP-Tests prüfen die Leseschnittstelle und strukturierte Daten. Oracle MySQL und einzelne Hosting-Tarife wurden nicht separat getestet. Der [Pages-Workflow](.github/workflows/pages-demo.yml) rendert die Demo zweimal und vergleicht die Ausgaben. Er prüft veröffentlichte Links sowie den Ausschluss von Entwürfen und internen Dateien.
- Suche und Rechner sind dynamisch und stehen nicht in der statischen Demo bereit. CMS-07 prüft unabhängig davon weiterhin ausdrücklich konfigurierte Detailseiten.
- Für den Betrieb einen PHP-fähigen Webserver mit HTTPS, private Datenverzeichnisse und eigene Backups nutzen. GitHub Pages ist nur für den statischen Export vorgesehen. Eine Aktualisierung der Pages-Demo ändert keine installierte Website.
- Ein Konto pro Installation. Rollen, getrennte redaktionelle Freigaben, Mandantenverwaltung und Audit-Protokoll sind noch nicht Bestandteil dieses Standes. Audio und Video gibt CMS-09 nur als Download aus, nicht als Streaming-Dienst.
- Erweiterungen führen keinen fremden Code aus. Ein Marktplatz, signierte Fremdpakete und Sandboxing sind noch nicht vorhanden.
- Die automatische Prüfung ist kein Nachweis vollständiger Barrierefreiheit. Rollen und Vier-Augen-Freigaben sowie eine öffentliche Schreib-API sind noch nicht vorhanden.

## Credits

Maintained by [Thomas Heisig](https://github.com/Thomas-Heisig). See [LICENSE](LICENSE) for license terms.

# Drei eigenständige redaktionelle Core-Themes

Die Vorlage wird in **Gestaltung → Themes** ausgewählt, zunächst als signierte Vorschau, dann aktiviert (ggf. mit Vier-Augen-Freigabe). **Heimatatlas** bleibt unverändert als vollwertiges Core-Theme verfügbar.

| Theme | Gestaltung | Geeignet für |
|---|---|---|
| Heimatatlas | Historisches Papier, Zeichnungen, Orts- und Zeitreise-Ansichten | Regionalgeschichte, Kultur, Wissensarchive |
| Zahlenforum | Kühles Papier, Blau, klare Display-Typografie, geometrische Bühne, nummerierte redaktionelle Karten | Analysen, Fachthemen, Berichte, Zahlen und Modelle |
| Werkporträt | Creme, Waldgrün, helle Akzente, große Serifentitel, optionale Bildbühne und Themenkarten | Persönlichkeit, Portfolio, Leistungen und Wissen |

Zahlenforum und Werkporträt nutzen eine eigene HTML-Vorlage für Startseite, Themenkarten, aktuelle Beiträge und Überschrift/Brotkrumen der Detailansicht. Alle anderen Inhaltsrollen, Medien, Navigation, Suchfunktion, Rechtsseiten, API und Verwaltungsfunktionen bleiben dieselben öffentlichen und geschützten CMS-Projektionen. Es gibt keine zweite Datenhaltung und keine hart codierten Projektnamen, Texte, Zahlen, Bilder oder Themen.

## Einstellen

- **Logo, Favicon, Farben, Textschrift, Inhaltsbreite, Kopf-/Fußbereich, Menü, Bildform, Boxen, Abstände und Bewegung** sind über das gemeinsame Expert-System konfigurierbar. Mobile Menüs sind native aufklappbare Menüs; reduzierte Bewegung wird respektiert.
- In **Startseite** können Titel, Einleitung, Dachzeile, Linktext und Bild festgelegt werden; ohne Titel wird der Website-Name, ohne Einleitung die optionale Website-Beschreibung verwendet. Ohne freigegebenes Bild erscheint eine geometrische Illustration. Eine Zahl oder ein kurzer Text und eine Bildunterschrift sind optional einstellbar; so bleibt auch ein typografisches Signet ohne projektspezifische Core-Daten möglich.
- Themen und Sammlungen stammen aus den CMS-Einstellungen für Website-Elemente. Sind diese nicht aktiviert, werden bis zu zwölf tatsächlich veröffentlichte Themen, Projekte, Sammlungen oder Leistungen angeboten. Die drei neuesten veröffentlichten Beiträge/Projekte werden aus ihrer tatsächlichen Bearbeitungszeit ausgewählt. Die Bereiche können getrennt ausgeschaltet werden.
- Ein ausgewähltes CMS-Medium erscheint nur, wenn es in der öffentlichen Medienprojektion freigegeben ist, einschließlich Nachweis. Eigene Website-Assets werden als dekorative Bühne verwendet; die Installation muss deren Nutzungsrecht besitzen. Keine externen Schrift- oder Bildanfragen.

Die Themes sind reine Programmdateien unter `core/themes/` und sind in allen Installationen gleich. Das jeweilige echte Website-Branding und die aus den Originalseiten zu übernehmenden Inhalte verbleiben in deren eigenen CMS-Einstellungen und Content-Daten. Eine Auswahl verändert keine Inhalte, Medien oder Rechte. Vorhandene Themes und Layouts behalten ihr bisheriges Verhalten.
