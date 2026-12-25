# Gestaltungsvorlagen für den PHP-Starter

Der CMS-Kern behält denselben Inhalt, dieselben Adressen, Filter, Berechtigungen
und dieselbe Navigation. Die Gestaltung wählt eine Installation separat.
Keine Vorlage braucht JavaScript, externe Fonts oder ein externes Stylesheet.

| Kennung | Bezeichnung | Umsetzung |
|---|---|---|
| `standard` | Standard · Ruhige Redaktion | Unveränderter Standard ohne zusätzliche CSS-Datei |
| `klartext` | Klartext · Analysen und Zahlen | Blau auf hellem Papier, Arial/Helvetica und Georgia, breiter geteilter Einstieg, deutliche Tabellenflächen und Ziffern mit gleicher Breite |
| `werkbuch` | Werkbuch · Portfolio und Wissen | Blaugraue Flächen und dunkles Petrol, Systemschrift und Georgia, asymmetrischer Einstieg auf breiten Bildschirmen, Karten in drei, zwei bzw. einer Spalte |
| `pixelgarten` | Pixelgarten · Spielerisch und pastell | Warme Pastellflächen, stärkere Farbkanten und runde Karten; kräftige, gut lesbare Schriftfarben |
| `analogspur` | Analogspur · Ruhig und körnig | Warme Papierflächen, statische Streifenkante am Einstieg und Monospace-Details; keine Effekte auf Text oder Bilder |
| `rahmenmagazin` | Rahmenmagazin · Redaktionell und gerahmt | Markante Rahmen und ausgezeichnete Einstiegskarte, die am Desktop zwei Spalten belegt; Leserichtung und Fokus folgen dem Dokument |

## In der Redaktion auswählen und vergleichen

Unter **Gestaltung** zeigt die Redaktion zuerst den aktiven Stand.
Bei jeder verfügbaren Vorlage führt **Vorschau öffnen** zur geschützten
Musteransicht in derselben Gestaltung wie die öffentliche Seite. Nur die
Vorschau ändert sich. Nach der Rückkehr stellt **Öffentlich aktivieren**
gezielt auf die gewählte Vorlage um; Unterlagen, Entwürfe und Freigaben
bleiben unverändert. **Aktuelle Website öffnen** zeigt den sichtbaren Stand.
Die Vorschau benötigt JavaScript nicht und sendet nichts an externe Dienste.

Eine gültige PHP-Servervorgabe bleibt im Browser unveränderlich; die
Vorschau anderer Vorlagen bleibt möglich. Die Redaktion überschreibt
keine unlesbare oder unbekannt formatierte Installationseinstellung und
verwirft eine veraltete Auswahl, falls ein zweiter Browser bereits gespeichert hat.

## Lokal und auf einem PHP-Host verwenden

Außerhalb des Dokumentenstamms `public/` in `var/design-preset.json` ablegen:

~~~json
{"schema":1,"preset":"klartext"}
~~~

Die Datei gehört zur jeweiligen Installation, nicht zum Code-Commit oder zu
einem Inhaltsimport. Alternativ auf Serverebene `CMS_DESIGN_PRESET=werkbuch`
setzen. Eine gültige Umgebungsvariable hat Vorrang; `standard` deaktiviert
eine gespeicherte Auswahl. Ungültige Einstellungen werden ignoriert. Fehlt das lokale Stylesheet, bleibt
auch die zugehörige Designklasse aus. Die private Datei bleibt unter
512 Byte und akzeptiert nur die zwei angegebenen Schlüssel. Die Auswahl ist
weder eine URL-Option noch ein Eingabefeld für CSS, HTML oder Dateipfade.

Aufbau: `public.css`, gewählte Vorlage, optionales `site.css` und danach die
bereits zugelassenen lokalen Styles des bestehenden Site-Adapters. Dessen
Body-Klasse, Links und PHP-Funktionen bleiben erhalten. Bestehende
projektspezifische Designs, etwa 2027‑NG, werden nicht ersetzt. Beim
bestehenden Design zunächst ohne neue Auswahl prüfen; die kombinierte
Verwendung ist optional. Modelleinstellungen für Navigation oder Inhalt
werden durch diese Auswahl nicht umgestellt. Die Vorlagen lassen die
Fußleiste bei schmalen oder kurzen Fenstern normal mitlaufen, damit sie
auch bei Zoom keine Links abdeckt. Auf breiten, hohen Ansichten gilt die
bisherige Einstellung. Die statische Beispieldemo
bleibt ab Werk im Standard; nicht mit einer PHP-Redaktion verwechseln.

## Nächste Ausbauschritte

Die visuelle Vorlage ist nicht mit der Funktionsstruktur gleichzusetzen.
Sollen Verhalten und Darstellung eines Analyseportals oder einer
Wissensbibliothek nachgebaut werden, bleiben folgende Bausteine separat:

1. **Navigationsprofile:** ein gemeinsames Datenmodell für Navigation und
   sichtbaren Status. Desktop und Mobil dieselben erreichbaren Ziele,
   einklappbares Menü mit Tastaturbedienung und ohne JavaScript nutzbare
   Links. Kopf- und Fußleiste auf kleinen und gezoomten Ansichten prüfen.
2. **Klartext-Funktionsprofil:** Übersichtsseite mit klaren Kennzahlen und
   sichtbaren Quellen-/Methodenhinweisen, auf Desktop ein kleiner
   Kapitelindex neben dem Lesefenster, auf Mobil darüber. Rechner auf
   eigener Route mit Eingaben, Ergebnissen und stabilen Links; Archiv
   mit Suche und Filtern. Keine Berechnungsregeln in einem Theme.
3. **Werkbuch-Funktionsprofil:** Startseite und Portfolio aus freigegebenen
   Modulen, mit Kapitelauswahl und Lesefenster für die Bibliothek. Auf
   Desktop unabhängiges Scrollen nur in sinnvoll begrenzten Bereichen,
   auf Mobil ein Spaltenfluss. Kapitel als URL; Sitzung darf sich die
   Auswahl merken, direkte Links und Zurück funktionieren ohne JavaScript.
4. **Designregister und Typografie:** 2027‑NG im jeweiligen Projekt
   erhalten; verträgliche Module und Auswahlregeln vor einer Übernahme
   gemeinsam testen. Die drei optionalen Varianten sind unabhängig von
   Seitentypen und ändern keine Navigation. Kein Flackern, kein Blur und
   keine Animation werden von ihnen hinzugefügt. Das Magazinraster ist
   mobil einspaltig; bei schmalen oder niedrigen Fenstern bleiben
   Fußleisten im Dokumentfluss. Gewünschte exakte Schriften nur mit
   geklärter Lizenz lokal bereitstellen; belastbare System-Fallbacks und
   keine erzwungenen Drittanbieterabrufe.
5. **Kontextsuche und optionale generative Hilfe:** Zuerst strukturierte
   Filter, kontextbezogene Empfehlungen aus veröffentlichten Inhalten und
   verlinkte Originale. Generative Antworten oder Varianten nur opt-in,
   getrennt von Standardnavigation und Suche, mit Quellen, klarer
   Kennzeichnung, redaktioneller Freigabe und ohne Zugriff auf private
   Inhalte oder automatische Veröffentlichung.

Abnahme für neue Profile: schmale und breite Fenster, 200 % Zoom,
Tastatur/Fokus, sichtbare Kontraste, reduzierte Bewegung, Druck und
langsame Verbindung. No-JS-Nutzung muss die wesentlichen Inhalte und
Ziele erhalten. Vergleichslinks und Profil-Auswahl auf denselben Inhalt
anwenden; keine statische Demo als Nachweis eines laufenden Hosts.

## Installation mit eigenem Gestaltungseditor

Ein Website-Adapter kann die gemeinsame Vorschau mit seinem eigenen Editor verbinden.
Dann führt der bisherige Einstieg zur einzigen Einstellungsseite; er nimmt keine
separaten Schreibvorgänge mehr an. Der Adapter entscheidet über das aktive Design
und lädt das gemeinsame Stylesheet, ohne eine zweite Auswahl zu speichern.
Die Vorschau bleibt angemeldet, schreibfrei und von der öffentlichen Ansicht getrennt.

## Gemeinsamer Gestaltungskern

Die Redaktion bietet dieselben elf Vorlagen in jeder PHP-Installation:
Standard, Fantasie, Geschäftlich, Expert, Modern, 2027 NG, Klartext, Werkbuch,
Pixelgarten, Analogspur und Rahmenmagazin. Die neutralen CSS-Dateien und das
Expert-Modell sind Teil des Programms. Projektspezifische Startinhalte,
Archivbilder, Texte, Pfade und Zugangsdaten sind es nicht.

Im Bereich **Gestaltung** eine Vorlage wählen und in der geschützten Vorschau
ansehen. Die Expert-Felder sind nach Rubriken zusammengefasst. Änderungen gelten
in der PHP-Oberfläche erst nach der ausdrücklichen Aktivierung für alle Seiten.
„Standardwerte verwenden“ deaktiviert die eigenen Werte der Vorlage, löscht
sie aber nicht. Die sichtbaren Links der Desktop- und Mobilnavigation stammen in
der neutralen PHP-Oberfläche aus derselben Liste.

Die neutrale PHP-Installation speichert Wahl und Expertenwerte gemeinsam in
`var/design-preset.json` (Format 1 ohne, Format 2 mit Expertenwerten). Bestehende
Dateien im ersten Format bleiben lesbar. Ein neueres oder ungültiges Format
wird nicht überschrieben; eine veraltete Bearbeitungsseite kann eine neuere
Änderung nicht unbemerkt ersetzen. Installationen mit einem vorhandenen
Gestaltungsadapter verwenden weiter ihre bisherige private Einstellungsdatei.
Diese Konfiguration separat vom Inhaltsbackup sichern.


### Erweiterte Expert-Einstellungen

Fließtext und Überschriften können getrennte, lokale Systemschriftfamilien erhalten; es werden keine externen Schriftdateien geladen. Bestehende Formulare und gespeicherte Einstellungen ohne `heading_font` behalten den bisherigen Wert bzw. verwenden standardmäßig die Fließtext-Schrift. Größen, Kopfbereich, Menü, mobile Navigation, Inhaltsraster und Fußzeilenaufbau sind typisiert und werden im gemeinsamen Renderer ausgegeben. Ein Burger-Menü blendet die normale Linkleiste nur bei vorhandener alternativer Navigation aus. Der ältere Wert `mobile_menu=hidden` bleibt kompatibel: er blendet das Aufklappmenü aus, lässt aber die normalen Navigationslinks sichtbar. Die Layoutausgabe verwendet neutrale Selektoren; Projektadapter können `data-cms-layout-section` an eigenen optionalen Bereichen ergänzen. Inhalte, Datenbank und individuelle Site-Konfiguration sind kein Bestandteil dieses Core-Abgleichs.

Abnahme: `tests/design-expert-model.php` prüft alte Formulare, ungültige Werte und sichere CSS-Ausgabe; `tests/design-site-presets-browser.py` prüft die gespeicherte Typografie und erreichbare Navigation auf Desktop und Mobilgeräten ohne JavaScript.
