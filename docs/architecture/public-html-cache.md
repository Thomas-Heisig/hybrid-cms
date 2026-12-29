# Optionaler serverseitiger HTML-Lesecache

Der PHP-Betrieb bleibt vollständig erhalten. Die statische Leseveröffentlichung
und der serverseitige Cache sind unterschiedliche zusätzliche Werkzeuge:
Der Cache kann auf einem PHP-Host bereits gerenderte öffentliche Artikel schnell
wieder ausliefern, während die [statische Ausgabe](split-static-release.md) für
separates Dateihosting bestimmt ist. Keine automatische Umschaltung und kein
Cache für redaktionelle oder dynamische Endpunkte.

## Betrieb und Einstellungen

Die Installation startet **ohne HTML-Cache**. Unter den öffentlichen
Auslieferungseinstellungen sind die Betriebsart `hybrid` und die ausdrückliche
Cache-Freigabe erforderlich. Die site-gebundene Datei wird durch die
Administration verwaltet:

```json
{
  "schema_version": 1,
  "site_id": "beispiel",
  "mode": "hybrid",
  "html_cache": { "enabled": true, "ttl_seconds": 300 }
}
```

Fehlende, ungültige oder nicht lesbare Einstellungen, andere Betriebsarten und
ein deaktivierter Cache fallen ohne Funktionsverlust auf den bisherigen
PHP-Renderer zurück. Gültige Lebensdauer: 30–900 Sekunden. Die Antwort behält
`Cache-Control: no-store`; ein Treffer hat zusätzlich `X-Hybrid-HTML-Cache: HIT`,
eine neu gespeicherte Fassung `X-Hybrid-HTML-Cache: STORED`.

## Begrenztes Vorab-Rendern

Das CLI-Werkzeug legt nur zeitlich begrenzte Cache-Derivate an und ändert weder
Betriebsart noch Berechtigungen. Es kann für die Prüfung auch bei deaktiviertem
Cache aufgerufen werden. Aus der eingerichteten Split-Instanz:

```sh
php core/bin/warm-public-html-cache.php --slug=der-beitrag
php core/bin/warm-public-html-cache.php --all --limit=100
# Bei einer Installation unterhalb des Host-Roots:
php core/bin/warm-public-html-cache.php --slug=der-beitrag --script=/atlas/index.php
```

`--all` wählt ausschließlich aktuell gelistete, mögliche Leseseiten (Standard
100, höchstens 4096); die eigentliche Freigabe und sämtliche Ausschlussregeln
werden bei jedem Kindprozess erneut geprüft. `--language=de` kann bei einer
gezielten Adresse angegeben werden. Der CLI-Lauf verwendet keine Sitzung,
speichert keine Entwürfe und verändert keine Besucherstatistik. Das Ergebnis
meldet nur ausgewählt/gespeichert/übersprungen/fehlgeschlagen. Große Bestände
in begrenzten, ruhigen Wartungsfenstern vorbereiten, da fertig gerenderte
Fassungen trotzdem ihrer kurzen Lebensdauer unterliegen; keine automatische
Vollregeneration oder Veröffentlichung.

## Freigabe, Invalidierung und Rückfall

- Nur eindeutige, aktuell veröffentlichte und gelistete Artikeladressen als
  anonyme kanonische GET-Anfragen (`index.php?seite=…`, optional `sprache=…`).
  Keine Cookies, Anmeldung, Vorschau, Admin, Weiterleitungen, HEAD/Range,
  bedingte Anfragen, Kontakt, Suche, Rechner, Mail, MCP, Medien-/Dateiantworten,
  personalisierte oder schreibende Formulare und Funktionsblöcke. Der einzige
  Formular-Ausnahmefall ist das öffentliche, zustandsfreie GET-Suchfeld in
  der Navigation. Installationen mit operatorgebundenen Kompatibilitätsvorlagen
  bleiben vollständig dynamisch, bis deren Abhängigkeiten geprüft sind.
- Jeder Treffer wird gegen die **aktuelle öffentliche Projektion** abgeglichen;
  Hash, Identität und Fassung müssen passen. Die normale Rechteprüfung der
  Medienausgabe bleibt unverändert. Rechte- oder Inhaltsentzug, Veröffentlichung
  einer neuen Fassung, Theme-, Plugin-, Navigations- und Programmänderungen
  ändern den Fingerabdruck; die alte Darstellung darf nicht mehr ausgeliefert
  werden. Der Cache schreibt nur nach einem stabil beobachteten Renderlauf.
- Die Bytes der relevanten Hauptdatenbanken einschließlich SQLite-WAL/Journal,
  der Bildfreigabe- und Upload-Metadaten, öffentlichen Konfiguration und
  Programmressourcen werden gehasht, **nicht publiziert**. Diese konservative
  Prüfung arbeitet auch bei Änderungen innerhalb einer Sekunde und bei
  dateibasierten Importen. Zusätzlich werden Änderungen der SQLite-Verbindungen
  während der Verarbeitung geprüft. Kontakt-, Projekt- und Werkstattstatus
  werden nur über deren öffentliche Verfügbarkeit berücksichtigt; private
  Anfragen, Mailtexte, Recherche, Passwörter und Token werden nicht in den
  Cache-Fingerabdruck oder das Artefakt übernommen.
- Die Lebensdauer endet spätestens am nächsten globalen geplanten
  Veröffentlichungs- oder Ablaufzeitpunkt (auch für verknüpfte Inhalte).
  Unklare Zeitwerte, Zustände, Links, Überschreitungen der Sicherheitsgrenzen,
  nicht unterstützte Ausgaben und Dateifehler bedeuten dynamische Auslieferung.
  Der Cache ist daher kein CDN und reagiert nicht mit einer veralteten Fassung
  auf einen fehlgeschlagenen Rechte-/Abhängigkeitscheck. Sicherheit hat Vorrang
  vor Cache-Treffern. Gemessene Geschwindigkeit hängt weiterhin von
  Datenbestandsgröße, Speichermedium und PHP-Host ab.
- Seitenaufrufe echter Besucher werden bei einem bestätigten Cache-Treffer
  weiter über die reguläre anonyme Inhaltsstatistik gezählt. Die ID stammt
  aus der geprüften öffentlichen Seite, nicht aus der Cache-Datei allein.

## Dateien und Rollout

Die abgeleiteten HTML-Dateien liegen ausschließlich in
`private/state/public-html-cache/` (unter POSIX 0700, Dateien 0600), außerhalb
von `public/`; niemals als Git-Inhalte oder öffentliche Exportdateien behandeln.
Der Arbeitsbereich ist begrenzt; alte erzeugte Einträge werden bei späteren
Schreibvorgängen nach spätestens 901 Sekunden Alter zur Entlastung aussortiert.
Bei einem vollständigen privaten Backup können auch diese kurzlebigen
Cache-Derivate enthalten sein. Eine Rücksicherung aktiviert sie nicht ohne
frische Fingerabdruck-, Publikations- und Lebensdauerprüfung. Sie sind keine
Quelle und können im deaktivierten Betrieb vollständig neu aufgebaut werden.

Vor Programm- oder Datenpaketübertragungen den Cache deaktivieren und
Wartungsfenster/Sicherung nutzen. Direkte Eingriffe und Programmwechsel
sollten nicht gleichzeitig mit dem Rendern stattfinden. Zuerst eine getrennte
Installation testen, dann eine kleine Auswahl vorab rendern und anhand der
HTTP-Header kontrollieren. Für den normalen dynamischen Betrieb genügt die
Deaktivierung; kein Wechsel des PHP-Hosts und keine Änderungen an den
vorhandenen dynamischen Funktionen.
