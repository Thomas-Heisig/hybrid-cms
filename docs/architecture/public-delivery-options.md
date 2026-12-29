# Betriebsarten, Hosting-Scanner und reale Release-Prüfung

Die bisherige dynamische PHP-Ausgabe ist der Standard. Die zusätzlichen Modi
sind **optionale, standortspezifische Einstellungen**, keine Datenmigration und
kein Zwang zur Nutzung eines statischen Hosts. Die Redaktion, Benutzer,
MCP, E-Mail, Formulare, Projektkatalog, Rechner und alle bestehenden Themes
bleiben stets erhalten.

## Bedienung

Unter **Website → Betrieb und Leistung** zunächst den Hosting-Scanner öffnen.
Er ermittelt die verfügbare PHP-Version, Datenbank-Erreichbarkeit, installierte
Erweiterungen, Bildformate, private beschreibbare Verzeichnisse, freien Speicher,
Dateisperren und die vorhandenen Programmteile. Mit dem ausdrücklichen
Prüfknopf wird eine zufällige private temporäre Datei geschrieben, gesperrt,
umbenannt und per SHA-256 gelesen; sie wird anschließend entfernt. Der Scanner
führt weder Netzwerkzugriffe noch Shell-Kommandos aus und zeigt keine
Passwörter oder physische Serverpfade. Die Browser-Laufzeit kann insbesondere
nicht beweisen, dass Python oder PHP-CLI beim Hoster benutzbar sind. Für den
Bau-Rechner stehen der CLI-Scanner `php core/bin/check-host-capabilities.php`
und der ausdrücklich aufzurufende statische Build zur Verfügung.

Regler:

- **0 – Dynamisch:** unveränderter PHP-Betrieb, Live-Cache aus.
- **1 – Hybrid:** Live-HTML-Cache zusätzlich ausdrücklich anschalten, wenn
  die Hosting-Prüfung erfolgreich ist. Die Cache-Regeln entscheiden pro
  Anfrage, welche öffentlich freigegebenen Seiten überhaupt geeignet sind.
- **2 – Statisches Leserelease bevorzugt:** separat erzeugtes, unabhängiges
  HTML-Paket; kein Abschalten des installierten PHP-Betriebs und kein
  automatischer Upload. Interaktive Funktionen bleiben über die aktive
  CMS-Instanz erreichbar (siehe [statisches Leserelease](split-static-release.md)).

Schieberegler und Cache-Checkbox werden gemeinsam gespeichert. Eine aktivierte
Cache-Checkbox außerhalb von Betriebsart 1 wird abgewiesen, nicht stillschweigend
umgedeutet. Die TTL ist höchstens 30–900 Sekunden, kürzere Gültigkeitsgrenzen und
Invalidierung bei Datenänderungen gehen vor. Ein beschädigter oder fehlender
Konfigurationsbestand darf niemals Cache/Rechte aktivieren; Standard ist 0
ohne Cache. Gespeichert wird die Site-ID und die Einstellung in
`content-data/site-config/public-delivery.json` über das bestehende atomare
Config-Update, mit Admin-/CSRF-Schutz, Änderungsstand und Audit. Andere Sites
sind unabhängig.

## Vor-Rendering

Das CLI-Warm-up ist optional: `php core/bin/warm-public-html-cache.php --all --limit=100` (siehe
Dokumentation des Cachemoduls für erforderliche Parameter). Es arbeitet nur
auf geprüften öffentlichen Leseseiten. Kein beliebiges Ausführen von Shell-
Kommandos aus der Redaktion. Für eine statische Veröffentlichung das vorhandene
`tools/export-static.py` mit neuem Zielordner und geprüfter Basisadresse verwenden.
Wiederholte Veröffentlichungen über einen kontrollierten Betreiber-Job planen;
HTML-Fassungen sind abgeleitete Ausgaben, keine zweite Datenquelle. Rechteentzug,
Ablauf oder Rücknahme müssen auch bei statisch bereitgestelltem HTML den
öffentlichen Release-Stand und etwaige CDN-Kopien aktualisieren.

## Realer Programm- und Hashcheck

Der zusätzliche Prüfknopf liest `release-manifest.json` und
`split-program-manifest.json` aus der laufenden Installation. Er prüft Format,
Schema, feste Core-Quellidentität, übereinstimmenden Commit, erforderliche
Dateien, sichere relative Programmdateipfade, Dateigrößen und SHA-256 der
manifestierten Dateien. Private Dateien und Datenbanken werden nicht gehasht
oder ausgegeben. Ein optionaler erwarteter Commit und der **unabhängig**
bestätigte Manifest-Hash werden gegen den tatsächlichen Stand geprüft. Es gibt
kein automatisches Reparieren, Aktualisieren oder Offenlegen des Reports.
Ohne externen Vertrauensanker ist die Prüfung nur ein Integritätsvergleich,
keine Signatur oder Echtheitsbestätigung. Sie erfasst die im Manifest
aufgelisteten Dateien, nicht beliebigen projektspezifischen Zusatzcode. Für
vollständige Abnahme zusätzlich die bestehende [reproduzierbare Release-Prüfung](../split-core-update.md)
und den tatsächlichen HTTPS-Smoketest nutzen.

## Optimierungsziel und Abnahme

- Kalt- und Warm-TTFB sowie Zeit bis zur vollständigen Ansicht inkl. Admin
  messen; Cache-Treffer/Bypasses aggregiert und ohne Besucherprofil auswerten.
- SQLite-Query-Pläne für große öffentliche und private Übersichten abgleichen.
- Responsive Bildgrößen und erzeugte Varianten auf realen Mobilgeräten prüfen.
- Cache als abgeleitete Daten behandeln: nicht in Git, getrennte private
  Lösch-/Quota-Regeln, keine Rechte- oder Entwurfslecks nach einem Widerruf.
- Vor einer Hostumstellung tatsächlichen Export, Pflichtseiten, Navigation,
  interaktive Ziele, Berechtigung und Rücknahme testen. Bestehende Sites müssen
  keinen Modus oder Theme wechseln, bloß weil der Core aktualisiert wird.

## Bedienungsniveau

Im angemeldeten Benutzermenü ist Standard, Einsteiger oder Experte auswählbar.
Die Oberflächenpräferenz wird im jeweiligen Browser getrennt je Site/Benutzer
gespeichert; sie ändert niemals Rollen, Passwörter oder Zugriffsbefugnisse.
Einsteiger erhalten Schritt-Hinweise und technische Zusatzdetails sind zunächst
geklappt, aber jederzeit erreichbar; Experten können sie direkt öffnen.
Ohne JavaScript funktionieren die normalen Formulare wie bisher. Die
Host-Erkennung und die ausdrücklich aktivierten Funktionen bleiben davon
unabhängige Zustände. Die bevorzugte Einstellung ist keine Aussage über
Kenntnisse oder eine automatisch zugestandene Berechtigung.
