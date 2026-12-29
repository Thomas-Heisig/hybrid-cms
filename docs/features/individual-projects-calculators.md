# Individuelle Projekte, Rechner und Standardbausteine

## Projekte anlegen

Im Split-CMS unter **Website → Projektkatalog** gibt es zwei Wege:

- **CMS-Projektseite:** Einen Inhalt vom Typ `Projekt` über den normalen Inhaltseditor anlegen; Text, Medien, Beziehungen, Theme und die bisherigen redaktionellen Freigaben bleiben verfügbar.
- **Eigenständige Anwendung:** Kennung, Titel, Beschreibung und Kategorie als privaten Katalogentwurf anlegen. Die Kennung darf noch nicht existieren. Entwürfe sind ohne Betreiberfreigabe bearbeitbar, haben keinen öffentlichen Launch-Link und existieren unabhängig von Git oder vorhandenem Deployment. Sie werden bei einer späteren Betreiberfreigabe mit derselben Kennung nicht überschrieben; die öffentliche Listung muss weiterhin getrennt ausdrücklich aktiviert werden.

Die Projektentwurfsfunktion schreibt ausschließlich `private/state/project-catalog.json` mit Revisionskontrolle, Admin-Berechtigung, CSRF-Schutz, privater Dateiberechtigung und Audit. Sie erzeugt **keinen** öffentlichen Ordner, führt keinen Code aus, installiert nichts und greift nicht auf Git/Repositories zu. Die bestehende Freigabedatei `private/config/project-deployments.json` bleibt ausschließlich Betreiberzustand. Ein privates, ungeprüftes, zurückgezogenes oder nicht gelistetes Projekt ist nicht öffentlich gelistet. Katalogentwurf bedeutet noch keine bereitgestellte Anwendung.

Der [Betreibervertrag für getrennte Projekte](isolated-project-catalog.md) bleibt maßgeblich: Eigenständige serverseitige Programme haben weiterhin eine eigene Sitzung, Zugriffskontrolle, Datenhaltung und möglichst eigene Origin/Runtime. Projekte und ihre veränderlichen Daten müssen getrennt gesichert werden. Die private Katalogdatei und die Betreiber-Freigabedatei sind separat zu sichern; ein Core-Update ersetzt sie nicht.

## Rechner und Tabellen erstellen

Unter **Rechner und Tabellen** sind drei Wege gleichberechtigt:

1. **Standard-Vorlagen:** Prozentwert/-anteil, Rabatt, Netto/Brutto mit eingegebenem Aufschlag, Rechteck- und Kreisfläche, Quadervolumen, Reisezeit, Kartenmaßstab, Jahresdifferenz, Celsius/Fahrenheit, Quadratmeter/Hektar und eine leere Vergleichstabelle. Eine Vorlage erzeugt eine *ungespeicherte private Kopie* einschließlich Beispieldaten, keine globale Änderung. Bei bereits verwendeter Kennung wird eine freie Kennung vorgeschlagen. Die neutrale Bibliothek enthält keine Projektdaten oder verbindlichen Steuer-/Rechtswerte.
2. **Individueller Assistent:** Eigene Kennung, Titel, Ergebniseinheit, Hinweise und Formel eingeben. Bis zu acht Zahlenfelder mit Bezeichnung, Einheit, optionalen Grenzen und Beispielwerten definieren. Erlaubt sind die bekannten Eingabekennungen, Zahlen, `+ - * /` und Klammern; keine Programmtexte und keine Funktionsaufrufe. Der Assistent erzeugt eine **noch ungespeicherte Definition im vertrauten JSON-Editor**, bei Bedarf dort weiter anpassen, mit „Nur Vorschau“ prüfen und als Entwurf speichern.
3. **Direkter JSON-Editor:** Alle bestehenden Möglichkeiten bleiben vorhanden, einschließlich Auswahlfeldern, bis zu 32 Eingabedefinitionen, bis zu 500 Tabellenzeilen und Bearbeiten/Löschen bestehender Definitionen mit der bisherigen Bestätigung. Programmseitig geprüfte Projekt-Werkzeuge und deren separate Sichtbarkeitsverwaltung bleiben unverändert.

Erst eine ausdrücklich bestätigte Veröffentlichung, plus Aktivierung der öffentlichen Ausgabe, macht eine eigene Definition öffentlich. Standardvorlagen sind keine automatisch veröffentlichten Rechner. Vorschau und Form-Assistent schreiben keine Konfigurationsdateien. Es gilt dieselbe validierte Formelgrammatik und dieselbe Site-lokale Speicherung wie zuvor; fremde Kennungen, fremde Felder und Code werden verworfen. Ein Core-Update ersetzt weder bestehende Definitionen noch aktiviert es automatisch weitere Ausgaben.

## Abnahme

Der Workflow `Individual projects and calculator templates` baut aus dem Commit eine isolierte Split-Distribution. `tests/calculator-presets.php` prüft alle Standardformeln und Beispielresultate, Entwurfsstatus, leere Tabelle, Kennungskollisionen und die gemeinsame Validierung. Die synthetische HTTP-Abnahme `tests/project-catalog.py` prüft Zugang/CSRF/Revisionskonflikte, private Entwurfserstellung ohne Betreiberdatei, spätere Betreiberfreigabe, unveränderte Sperren, Rechner-Vorschau, manuelle Veröffentlichung und echten öffentlichen Rechenlauf. `tests/split-calculator-availability.php` und `tests/audited-calculator-tools.php` bleiben als Rückwärtskompatibilitätstests bestehen. Keine echte Site, kein Git-Zugang und keine private Anwendung werden für diese Prüfungen benötigt.
