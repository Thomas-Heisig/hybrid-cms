# CMS-16 · Statisches Lese-Release einer Installation

## Was der erste Produktions-Export leistet

Die neutrale PHP-Installation bleibt die einzige Quelle. Anders als die synthetische GitHub-Pages-Demo verwendet dieser Export den tatsächlich öffentlich freigegebenen Stand der Installation. Die bestehende Demo bleibt unverändert und darf nicht als Veröffentlichungsweg für reale Inhalte benutzt werden.

Auf dem Rechner mit der **eigenen, vollständig eingerichteten PHP-Installation**:

```sh
python3 bin/export-static.py --output /pfad/ausgabe-release --public-base-url https://example.org/archiv/
```

Unter Windows kann stattdessen `python` verwendet werden; als Ausgabeziel etwa `D:\Website-Export\Release-01`. PHP muss über die Kommandozeile erreichbar sein, bei Bilddateien zusätzlich PHP-GD. Die CLI verwendet dieselbe konfigurierte Datenbank wie die Website. Bei MariaDB müssen die vorhandenen, gesicherten Verbindungsparameter in der CLI-Umgebung eingerichtet sein; sie gehören **nicht** in den Befehl, in die Ausgabe oder in Git. Der Export registriert keinen HTTP-Endpunkt und öffnet keinen lokalen Webserver.

Das Ausgabeziel muss neu sein, der übergeordnete Ordner existieren und die gesamte Ausgabe außerhalb der CMS-Installation liegen. Bei einem Fehler in der Generierung wird kein fertiges Ziel angelegt. Bis zum Abschluss arbeitet der Export in einem temporären, nicht öffentlich freigegebenen Ordner. Bestehende Ausgaben bleiben erhalten.

## Ausgabenumfang

- Startseite, freigegebene klassische Seiten und Beiträge, strukturierte Inhalte, Themen, Katalog mit Typ- und Themenfiltern, ungefilterte Chronologie einschließlich Seitennavigation sowie Rechtliches, wenn eingerichtet.
- Navigation, Überschriften, Kapitelstruktur, Themenverknüpfungen, öffentliche Fassungen und die in der Installation gewählte Gestaltung bleiben über die öffentliche PHP-Ausgabe erhalten.
- Verweise auf exportierte Seiten und Dateien werden auf relative Adressen umgeschrieben. Statische Dateien haben eindeutige Namen. Sitemap, robots.txt, Canonical und Open Graph verwenden ausschließlich die ausdrücklich angegebene kanonische HTTPS-Adresse, auch bei einem Unterpfad. Bei einem Unterpfad muss die robots.txt am eigentlichen Host-Root separat verwaltet werden; die erzeugte Datei verweist auf die statische Sitemap. Vorhandenes öffentliches Schema.org-JSON wird auf statische Dokumentidentitäten umgestellt.
- Stylesheets werden nur aus den tatsächlich referenzierten erlaubten Dateien übernommen; CSS-Importe und weitere eingebettete Ressourcen werden nicht zugelassen. Öffentlich referenzierte JPG/PNG/GIF/WebP-Bilder werden aus der freigegebenen Medienbibliothek oder geprüften lokalen Bildpfaden übernommen; öffentliche Bildbytes werden ohne private Metadaten neu kodiert. Referenzierte freigegebene PDF-Dateien erhalten einen statischen Download-Link. Nicht verknüpfte Medien, private Medien und Sicherungen gehören nicht ins Paket.
- Interaktive Suche, Kontaktformulare, Rechner, zeitabhängige Öffnungsanzeigen, befristete Meldungen, freie Chronologie-Suche, Administration, Vorschau, API und reine PHP-Funktionen funktionieren in einem reinen Dateihosting nicht. Nicht exportierbare interne Links erhalten keine Zieladresse; Formulare werden durch einen Hinweis ersetzt. Öffnungszeiten erscheinen als regulärer, datierter Wochenplan mit Ortszeitzone und ausdrücklich ausgewiesenen Mittagspausen. Auch gerade aktive Hinweise und Schließtage werden nicht eingefroren; der Export verweist auf die zuständige Stelle. Andere dynamische Funktionen oder zusätzliche nicht unterstützte Ressourcen erfordern eine gesonderte Umsetzung.
- Ein standortspezifischer Theme-Adapter kann zusätzliche Layout-Markierungen verwenden. Noch nicht unterstützte Elemente oder Ressourcen führen bewusst zum Abbruch. Individuelle HTML-, SVG-, Font-, Skript- und Plugin-Komponenten werden nicht ungeprüft kopiert; das Exportpaket enthält keine ausführbare Programmdatei. Beim statischen Hosting fehlen die PHP-Download-Header für PDFs; gegebenenfalls geeignete MIME- und Sicherheitsheader beim Host konfigurieren.

## Abnahme vor dem Bereitstellen

1. Redaktionelle Änderungen während des Builds pausieren. Die einzelnen öffentlichen PHP-Ansichten lesen denselben ruhenden Datenstand. Es wird keine globale Datenbanktransaktion über alle Backend-Treiber behauptet.
2. Build in zwei neue Ordner ausführen und die enthaltenen Dateien vergleichen (`diff -qr VERZEICHNIS1 VERZEICHNIS2` oder Dateihashes). Der Build darf keine Datenbank, Konfiguration, Entwürfe, Passwörter oder PHP-Redaktion enthalten. Lese-Sperrdateien und ein optionaler abgeleiteter Bilder-Cache können beim Lesen des CMS entstehen; öffentliche Daten werden nicht geändert.
3. Ausgabe lokal im Browser prüfen, auch unter dem erwarteten Unterpfad. Die eigene URL, mindestens eine Detailseite, Themen, Quellen, verknüpfte Bilder und Pflichtseiten kontrollieren. Fehlende dynamische Funktionen sind bewusst zu beurteilen.
4. Nur den Inhalt des geprüften Ausgabeordners separat veröffentlichen. Das bisherige Release für Rücknahme aufbewahren. Beim Host nicht auf vorhandene Verzeichnisse auflösen, insbesondere nicht das Datenverzeichnis des laufenden CMS überschreiben. Statische Veröffentlichungen sind Schnappschüsse: Zurückziehen oder Bearbeiten eines Inhalts wirkt erst nach erneuter Generierung und Austausch des Releases.
5. Die öffentliche Zielsite nach Veröffentlichung separat auf korrekte Domain und erwartete Inhalte prüfen (CMS-07). Der Export allein veröffentlicht nichts und ist keine Freigabe der Rechte oder Inhalte.

## Status und Tests

`tests/cms-16-static-export.py` reproduziert neutrale Installationen mit JSON, SQLite und isoliertem MariaDB-Testcontainer, jeweils mit fiktiven veröffentlichten und privaten Fassungen und prüft zwei identische Builds, relative Links, Bild-Referenzen, Canonical/Open Graph/Sitemap, Ausschluss privater Dateien und Verhalten bei unsicherer Ausgabe. Der separate CI-Workflow baut ausschließlich Testdaten und deployt nichts; MariaDB wird mit zufällig erzeugten Zugangsdaten in einem temporären Container am Loopback-Port eingerichtet und danach entfernt. Die Prüfung hasht den gesamten Test-Datenbestand vor und nach beiden Builds und schließt die Ausgabe des Datenbankpassworts aus. Eine Abnahme an der jeweiligen realen Zielinstallation (einschließlich konkreter SQL-Serverkonfiguration), weitere Medientypen, standortspezifische Adapter sowie Release-Rollback (Q-04) bleiben getrennte Aufgaben. Der allgemeine Produktions-Export ist damit als nutzbarer erster Teil vorhanden, aber nicht mit jeder dynamischen Sitefunktion gleichzusetzen.
