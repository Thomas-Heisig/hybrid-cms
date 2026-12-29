# Theme Builder

Der **Theme Builder** ist eine zusätzliche auswählbare Core-Basisvorlage und
ein eigenes Werkzeug in **Themes → Theme Builder · eigene Themes erstellen**.
Alle bisherigen Basisvorlagen bleiben erhalten. Für neue Designs kann jede
vorhandene Basis verwendet werden; die Builder-Basis ist besonders geeignet,
wenn die Startseite ohne Entwicklung von Programmcode neu zusammengesetzt
werden soll.

## Eine eigene Theme-Version entwerfen

1. Im Builder eine Basisvorlage auswählen.
2. Unter Gestaltung die gewünschten Overrides markieren: Farben, Schrift,
   Abstände, Raster, Navigation, Header und Footer, Medien, Lesbarkeit und
   weitere spezifische Einstellungen der gewählten Basis. Unmarkierte Felder
   erben die aktuelle Basis; Änderungen der Eingaben in diesem Formular
   wirken nicht auf die laufende Website.
3. Bei der Builder-Basis stehen fünf frei belegbare Startseitenregionen zur
   Verfügung. Die Reihenfolge ist die sichtbare HTML-Reihenfolge; doppelte
   Regionen werden nur einmal ausgegeben. Bühne, Themen/Website-Bausteine,
   Projekte, neue Beiträge, Sammlungen, eine Textregion und eine Aktionsregion
   lassen sich kombinieren. Die Bühne kann geteilt oder zentriert, die
   Inhaltskarten als Raster oder Liste, Beiträge in Lesebreite oder voller
   Inhaltsbreite, Kopf und Fuß zeilenweise oder gestapelt dargestellt werden.
   Die vorhandenen Karten, Texte und veröffentlichten Medien werden aus dem
   CMS verwendet; Navigation, Suche, Rechteprüfung, Plugins, Kontakt und
   sonstige Systemfunktionen bleiben vom Builder unberührt.
4. Optionale Seitenlayout-Defaults für die bekannten Inhaltstypen bestimmen.
   Explizit im Inhalt gespeicherte Layouts behalten Vorrang; ein Theme
   schreibt keine Inhalte um.
5. Mit Kennung, Name und Version speichern. Der Entwurf ist eine **inaktive,
   unveränderliche Version** in der Kindvorlagen-Liste. Öffne die echte
   signierte Desktop-/Mobil-Vorschau, ohne bisherige Website-Overrides.
6. In der Builder- oder Themes-Übersicht die Version auswählen. Bereits
   vorhandene Website-Overrides bleiben normalerweise erhalten; auf Wunsch
   können diese ausdrücklich für die Basis entfernt werden. Ist die Basis
   noch nicht aktiv, führt der Workflow zur gewöhnlichen Theme-Auswahl und
   ggf. zur erforderlichen separaten Freigabe.
7. Weitere Fassungen werden unter einer neuen Versionsnummer angelegt und
   können von einer schon gespeicherten Version ausgehen. Vorherige Versionen
   bleiben auswählbar. Keine Version überschreibt eine andere.

## Eigene Themes austauschen

Im Builder kann jede Version als **portables Theme-JSON** heruntergeladen und
in einer anderen Installation importiert werden, wenn diese dieselbe
Basisvorlage mit kompatiblen Optionen besitzt. Die Datei enthält ausschließlich
Name, Kennung, Version, Basis, validierte Design-Choice-/Farb-/CSS-Werte und
Inhaltstyp-Layout-Defaults. Website-Texte, Logos, Medienreferenzen, private
Daten und aktive Inhalte werden nicht exportiert. Diese Angaben müssen auf der
Zielwebsite separat gewählt werden. Ein Import legt eine neue inaktive
Version an und überschreibt keine frühere Version gleicher Kennung.

## Schutz und Grenzen

Die Grundlage sind die bestehenden
[versionierten Kindvorlagen](theme-child-templates.md). Es gibt kein
Hochladen oder Ausführen beliebiger PHP- oder Template-Dateien. Der Builder
kann nur die vom Core unterstützten Funktionen kombinieren, nicht neue
Programmfunktionen erzeugen. Eigene CSS-Regeln sind weiterhin auf validierte
Gestaltungsregeln begrenzt. Alle Erstellungs-/Auswahlaktionen erfordern
Admin-Rechte, CSRF- und Änderungsstandsprüfung; Versionen und ihre Auswahl
bleiben getrennt im Website-Datenbestand. Signierte Profilvorschauen
sind zeitlich begrenzt, nur für angemeldete Administratoren sichtbar und
werden nicht als öffentliche Website zwischengespeichert oder indexiert.
Nicht ausgewählte Website-Bilder können nur über eine autorisierte,
signierte Vorschau ausgeliefert werden, wenn die Version sie ausdrücklich
referenziert. Ihre öffentliche Auslieferung folgt ansonsten der bestehenden
Theme-Bildfreigabe. Bei beschädigter optionaler Kindvorlagen-Datei bleibt die
Basisdarstellung erhalten.

Systemseiten wie Suche, Kontakt, Karten und Zeitreise verwenden weiterhin
die vorhandenen dynamischen Renderer; der Builder ist keine beliebige
HTML-/PHP-Programmieroberfläche.
