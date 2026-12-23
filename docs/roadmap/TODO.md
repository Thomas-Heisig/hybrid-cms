# CMS-Roadmap und To-do

Stand: 20. Dezember 2026. Abgeleitet aus dem [Website-Vergleich](website-vergleich.md) und dem tatsächlichen Git-Stand. `[x]` bezeichnet den konkret genannten, vorhandenen Umfang, nicht die Vollständigkeit des gesamten Themenbereichs. Der bestehende Funktionskatalog steht weiter unten.

## Konkrete Funktionen aus dem Website-Vergleich

Diese nummerierten Aufgaben sind die **Umsetzungsreihenfolge**. Der Funktionskatalog darunter bleibt die Übersicht; er ist keine zweite Aufgabenliste. Jede Funktion hat einen prüfbaren Sollzustand. Die Beispiele enthalten keine echten Kunden-, Patienten- oder Spielerdaten.

### P0 · Veröffentlichen und betreiben können

- [x] **CMS-01 · Geschützte Entwurfsvorschau.** Aktuelle oder gespeicherte Eingaben sehen, ohne zu speichern. Anmeldung erforderlich; POST für aktuelle Eingaben mit CSRF-Schutz. Öffentliches HTML, Suche, API, Schema.org und statischer Export zeigen keine Entwürfe. [Anleitung](../features/cms-01/cms-01-readme.md).
- [x] **CMS-02 · Freigabecheck im Editor.** Prüft die tatsächlich zum Speichern übergebenen Inhalte. Fehler blockieren Veröffentlichung, Entwürfe bleiben speicherbar. Strukturierter Text unterstützt Überschriften, Links und geprüfte lokale Bilder; dekorative Bilder haben leeren Alt-Text. Manuelle Prüfung bleibt nötig. [Anleitung](../features/cms-02/cms-02-freigabe-im-editor.md).
- [x] **CMS-03 · Typen, Themen und Beziehungen.** Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen als ID-verknüpfte Datensätze; Zurückziehen blendet sie aus dynamischen HTML-, Such-, API- und Schema.org-Ausgaben aus, ohne Editor-Beziehungen zu löschen. Die statische Demo prüft den Ausschluss beim nächsten Build. Der begrenzte Produktions-Export der neutralen PHP-Projektion ist unter CMS-16 vorhanden; standortspezifische Abnahme bleibt offen. [Spec & Abnahme](../features/cms-03/cms-03-typen-themen-beziehungen.md), [Nutzungsanleitung](../features/cms-03/cms-03-readme.md).
- [x] **CMS-04 · Fassungen vergleichen und wiederherstellen.** Klassische und strukturierte Inhalte haben getrennte Arbeits- und öffentliche Fassungen. Die strukturierte Fassung enthält auch ihre Beziehungen. Speichern und Wiederherstellen ändern die öffentliche Fassung nicht; dafür sind Veröffentlichen und Zurückziehen eigene Aktionen. Veraltete Formulare überschreiben keine neueren Änderungen. HTML, API und Schema.org verwenden die veröffentlichte Fassung. Die statische Demo prüft den Ausschluss fiktiver Entwürfe; der allgemeine Export realer Sites gehört zu CMS-16. [Spec & Abnahme](../features/cms-04/cms-04-fassungen.md), [Nutzungsanleitung](../features/cms-04/cms-04-readme.md).
- [x] **CMS-05 · Alte Adressen behalten.** Slug-Änderungen und übernommene WordPress-Pfade werden über eine verwaltete Redirect-Liste geführt. **Abnahme:** Eine alte Adresse führt mit einem 301 ohne Schleife oder Kette zum veröffentlichten Ziel. Ist das Ziel privat oder zurückgezogen, wird kein Inhalt offengelegt. [Spec & Abnahme](../features/cms-05/cms-05-redirects.md), [Nutzungsanleitung](../features/cms-05/cms-05-readme.md).
- [x] **CMS-06 · Sicherung, Wiederherstellung und Speicherwechsel.** Konfiguration und freigegebenen Sicherungsumfang dokumentieren; JSON, SQLite und MariaDB über einen versionierten, getrennten Import/Export verbinden. **Abnahme:** Ein Testbestand lässt sich mit gleicher Datensatzanzahl, Beziehungen und Status in einer neuen Instanz wiederherstellen. Die Prüfung meldet Lücken vor der Umschaltung. Das Original bleibt unangetastet; es gibt keinen stillen Fallback. [Spec & Abnahme](../features/cms-06/cms-06-sicherung.md), [Nutzungsanleitung](../features/cms-06/cms-06-readme.md).
- [x] **CMS-07 · Veröffentlichten Stand prüfen.** CLI und Redaktion unterscheiden Erreichbarkeit vom tatsächlichen Release: Nur erwartete Inhalte und die genaue Release-Kennung auf Start- und Detailseiten bestätigen die veröffentlichte Fassung. Eine Hosting-Standardseite mit HTTP 200 zählt nicht. [Spec & Abnahme](../features/cms-07/cms-07-veroeffentlichten-stand-pruefen.md), [Nutzungsanleitung](../features/cms-07/cms-07-readme.md).
- [ ] **Betrieb · CMS-07 je Zielsite anwenden.** Der [Betriebsablauf](../features/cms-07/cms-07-betrieb-readme.md) ist implementiert; echte Zielsites müssen einzeln konfiguriert und nach ihrem Deployment geprüft werden. Weder grüne CI noch die neutrale Demo sind dafür ein Ersatz.

### P1 · Bewährte Funktionen als CMS-Bausteine

- [x] **CMS-08 · Katalog, Karten und Filter.** Leistungen, Referenzen, Projekte oder Spiele mit Titel, Kategorie, Bild, Kurztext und Ziel verwalten. **Abnahme:** Ein Filter mit sieben Treffern meldet sieben, nicht den Gesamtbestand. Ein Link öffnet die richtige Detail- oder Startseite; ohne Treffer erscheint ein verständlicher Leerzustand. Die PHP-Site unterstützt Kartenbilder, kombinierte Typ- und Themenfilter sowie alternative Ziele; die statische Demo bietet weiterhin nur den Typfilter. [Anleitung zum Katalog](../features/cms-08/typfilter.md). Vorbild: Heisig Naturstein und Spielesammlung.
- [x] **CMS-09 · Medienbibliothek und Downloads.** [Nutzung und Grenzen](../features/cms-09/cms-09-readme.md). Bilder und PDFs mit Alt-Text, Urheber, Nutzungsrecht, responsive Bildvarianten und kontrollierten Downloads verwalten. Entwurfsmedien bleiben auch über direkte Datei-Adressen privat; Backup und Wiederherstellung schließen Dateien ein. Die statische Demo exportiert keine Medien.
- [x] **CMS-10 · Bibliothek, Suche und Lernkapitel.** Volltext, Themenfilter, Inhaltsverzeichnis und Lernbausteine mit Lernziel, Dauer, Mikroaufgabe, Quelle und Weiterlink. **Abnahme:** Ein veröffentlichtes Kapitel ist über Schlagwort und Thema auffindbar, interne Sprungmarken funktionieren, und ein zurückgezogener Treffer verschwindet. Spielstände verwaltet das CMS nicht. Vorbild: persönliche Bibliothek und Lernplattform. [Anleitung](../features/cms-10/cms-10-readme.md), [Suche Q-01](../features/querschnitt/q-01-suche-readme.md).
- [x] **CMS-11 · Chronologie und Quellen.** Ereignisdatum, Veröffentlichungs- oder Erfassungsdatum, Quelle und Prüfdatum getrennt pflegen; Orte, Ereignisse und Beiträge verlinken. **Abnahme:** Chronologie lässt sich durchsuchen und sortieren; bei einer Sage oder archivierten Abschrift bleibt erkennbar, was Quelle, Überlieferung oder redaktionelle Einordnung ist. Vorbilder: regionales Wissensportal und Themenprojekt. [Anleitung](../features/cms-11/cms-11-readme.md).
- [x] **CMS-12 · Forschungs- und Kennzahlenblöcke.** Quellen, Stichtag, Einheit, Methode, externe Kennungen und Downloads als Felder. **Abnahme:** Ein Kennzahlenblock bezeichnet Ist-Wert und Modellprojektion getrennt; ein Projekt zeigt Quellen und externe Kennungen mit funktionierenden Links. Vorbilder: MHRN und 10-Prozent.org. [Redaktionshilfe](../features/cms-12/cms-12-readme.md) · [Editor- und Veröffentlichungsprüfung](../../tests/structured-editor-workflow.py). Die öffentliche Detailseite und Suche sind abgedeckt; API und Schema.org erhalten dadurch keine neuen Felder.
- [ ] **CMS-13 · Öffnungszeiten, Hinweise und Vertretung.** Wöchentliche Zeiten, geteilte Tagesintervalle, Schließtage, befristete Meldungen und Anfahrt aus pflegbaren Feldern erzeugen. **Abnahme:** Ein Testhinweis erscheint nur in seinem Zeitraum und in der richtigen Zeitzone; Schließtage schlagen die regulären Zeiten. Eine Mittagspause zwischen zwei Öffnungsintervallen bleibt sowohl in HTML als auch im Export geschlossen; der Stand der Prüfung ist sichtbar. Kein Formular für Gesundheitsdaten. **Teilstand im Core:** Wochenplan, Schließtage, befristete Hinweise, Anfahrt, Vertretung und Prüfdatum sind im Editor und in der PHP-Ausgabe vorhanden. Die Ausgabe für ein Lese-Archiv ist als Baustein vorhanden und schließt dynamische Hinweise bewusst aus. Der Produktions-CLI-Export prüft die reguläre Archivfassung mit geteilter Tageszeit, sichtbarer Ortszeitzone, Prüfdatum und unveränderter Ausgabe in JSON, SQLite und MariaDB; dynamische Hinweise und Ausnahmen bleiben in der laufenden PHP-Site. Abnahme an der jeweiligen realen Zielsite bleibt offen. [Bedienung](../features/cms-13/oeffnungszeiten.md) · [Zeit- und Archivtests](../../tests/opening-hours.php).
- [ ] **CMS-14 · Konfigurierbare Seitentypen und Vorlagen.** Muster für Portfolio, Betrieb, Praxis, Archiv und Katalog als austauschbare Layouts und Bausteine bereitstellen. **Abnahme:** Eine neue Site bekommt Beispieldaten oder einen leeren Bestand, aber keine Daten, Medien, Domain, Zugänge oder Historie einer anderen Installation. **Teilstand im Core:** Fünf neutrale [Starterprofile](../features/cms-14/starterprofile.md) lassen sich für eine frische JSON- oder SQLite-Installation wählen; Beispieldaten werden als Entwürfe angelegt. [Registrierte Funktionsblöcke](../features/cms-14/funktionsbloecke.md) erlauben geprüfte Bausteine statt frei ausführbarem Redaktionscode. Das ersetzt keine Abnahme aller Layouts pro Site.
- [ ] **CMS-15 · Rollen, Freigaben und eigenes Änderungsprotokoll.** [Teilstand: neutrale lokale Redaktionskonten und Audit](../features/cms-15/cms-15-local-roles.md) ausdrücklich aktivierbar; Redaktion erzeugt nur neue private CMS-19-Entwürfe, Prüfung liest anhand von ID/Adresse/Fingerabdruck bestätigte Erstfassungen derselben Installation. Owner bleibt getrennt; Site-Adapter haben Vorrang. Widerruf, Login-Limits, Vorgangsbeleg vor nativer Speicherung und sichere manuelle Klärung bei Unterbrechung. **Offen:** normale Inhaltseditoren, echte Freigabe-/Rücknahmerolle mit vollständigem Publikationsaudit, sichere Migration/Einladung und mehrmandantenfähige Abnahme.
- [ ] **CMS-16 · Statischer Export einer freigegebenen Website.** Den Demo-Build zu einem bewusst ausgelösten Export verallgemeinern. **Abnahme:** Unterpfade funktionieren; nur freigegebene Seiten und zugehörige öffentliche Dateien werden exportiert. Keine PHP-Verwaltung, DB, Entwürfe oder Passwörter im Paket. Zwei Builds desselben bekannten Standes ergeben dieselben Ausgabedateien. **Teilstand:** expliziter Produktions-CLI-Export der öffentlichen neutralen PHP-Projektion (inkl. Themen, Sammlungsfilter, Lesefassung der Chronologie, freigegebene Bilder/PDFs und Unterpfade) mit eigener CI für JSON, SQLite und isoliertes MariaDB; dynamische Suche, Formulare, standortspezifische Adapter und Abnahme je realer Zielsite bleiben offen. [Anleitung und Grenzen](../features/cms-16/cms-16-statischer-export.md).

**Aus dem Pilot für ein regionales Wissensportal übernommen:** [öffentliche Einstiege und
Datenaufbau](../architecture/seitenaufbau-und-schema.md). Fachspezifische
Sammlungen und Darstellungen bleiben davon getrennt.

### P2 · Optionale Erweiterungen

- [x] **CMS-17 · Konfigurierbare Rechner und Tabellen.** Eingaben, Einheiten, Formel und Hinweise getrennt definieren. **Abnahme:** Beispieldatensätze liefern erwartete Ergebnisse; fehlende oder ungültige Zahlen führen zu einer verständlichen Meldung. Projektspezifische Steuerformeln gehören nicht in den CMS-Kern. [Nutzung und Abnahme](../features/cms-17/cms-17-readme.md).
- [x] **CMS-17a · Geprüfte Werkzeuglinks im Seiteneditor.** Registrierte Rechner und andere Werkzeuge per Kennung einbinden; Ziellink und Programm bleiben getrennt von redaktionellen Angaben. [Einrichtung und Nutzung](../features/cms-14/funktionsbloecke.md#geprüften-rechner-oder-anderes-werkzeug-verlinken).
- [x] **CMS-18 · Kontakt-Eingang und getrennte Erweiterungen.** Formulare optional in einen geschützten Eingang leiten; Portale, Spiel- und Geschäftslogik über getrennte Module anbinden. **Abnahme:** Eine Nachricht taucht nicht in Suche, API oder Export auf; unnötige personenbezogene Angaben werden nicht abgefragt. Keine Kundenakten, Rechnungen, Gesundheitsdaten oder Spielstände im öffentlichen CMS. [Anleitung und Grenzen](../features/cms-18-contact-inbox.md): geschützter Kontakt-Eingang, getrennte private Daten, bewusst keine Patienten-, Kunden- oder Spielfunktionen im Inbox-Modul.
- [x] **CMS-19 · KI-Vorschläge, aber keine autonome Veröffentlichung.** Geschützter Redaktionsbereich mit privater Prüfansicht, Herkunft und Pflichtquellen, ausdrücklich bestätigter Übernahme nur als neue Arbeitsfassung und nativer Fassungshistorie. Optionaler lokaler Rollen-/Audit-Adapter, kein externer KI-Aufruf. [Anleitung und Abnahme](../features/cms-19/cms-19-readme.md). HTTP-Abnahme für JSON, SQLite und MariaDB. Produktive Site-Anbindung und Modellgenerator bleiben getrennt.
- [ ] **CMS-20 · Schnittstellen und Mandantenbetrieb nach Bedarf.** Webhooks oder GraphQL erst nach einem konkreten Bedarf; zentrale Verwaltung erst nach geprüfter Isolierung. **Abnahme:** Ein Integrationstest weist nach, dass fremde Daten, Medien, Rollen, Zugangsdaten und Vorschauen auch bei fehlerhafter Zuordnung unerreichbar bleiben.

### Querschnitt · Featureübergreifende Aufgaben

Diese Aufgaben ergänzen die CMS-Nummern. Die zugehörigen Einträge im Funktionskatalog beschreiben denselben offenen Umfang, keine zusätzlichen Aufgaben.

- [x] **Q-01 · Volltext- und Facettensuche (P1; CMS-10, CMS-07).** Veröffentlichte Inhalte nach Text und Themen durchsuchen; die unabhängige CMS-07-Prüfung kann später bei der Ermittlung von Detailseiten unterstützt werden. [Spec & Abnahme](../features/querschnitt/q-01-suche.md), [Nutzung](../features/querschnitt/q-01-suche-readme.md).
- [ ] **Q-02 · Sitemap, robots.txt und Open Graph (P1; CMS-07, CMS-16).** Dynamische PHP-Sites und die statische Lese-Demo unterstützen Sitemap, robots.txt und Canonical-/Open-Graph-Tags mit expliziter HTTPS-Zieladresse. Keine Entwürfe oder zurückgezogenen Inhalte werden erfasst. Der allgemeine CMS-16-CLI-Export erzeugt diese öffentlichen Suchmetadaten für die unterstützten statischen Seiten. **Offen:** Abnahme je Zielinstallation. Zugriffsschutz für private Inhalte hängt nicht von robots.txt ab. [Einrichtung](../../README.md#sitemap-robotstxt-und-open-graph).
- [x] **Q-03 · Lokale öffentliche Link- und Redirect-Prüfung (P1; CMS-05, CMS-07).** Die Redaktion prüft die veröffentlichten klassischen und strukturierten Inhalte, bekannte lokale Routen und gespeicherte Redirect-Regeln. Defekte Ziele, eingeschränkte Ziele und Schleifen werden sitebezogen gemeldet; gültige Weiterleitungen werden zur veröffentlichen Zielseite aufgelöst. Externe Erreichbarkeit, zusätzliche nicht registrierte Site-Routen und Dateibytes sind nicht bewertet. [Anleitung und Grenzen](../features/querschnitt/q-03-linkpruefung.md).
- [ ] **Q-04 · Release und Rollback für echte Sites (P0; CMS-06, CMS-16).** Einen vom Demo-Deploy getrennten Prozess für Sicherung, Veröffentlichung, sitebezogene Prüfung und Rücknahme dokumentieren und erproben. **Abnahme:** Ein fehlgeschlagenes Release lässt sich anhand einer Sicherung auf den vorherigen Stand zurücksetzen; anschließend werden erwarteter Inhalt und kanonischer Host der betroffenen Site geprüft. Eine grüne Demo oder CI ersetzt diese Prüfung nicht. Verifizierte Einzel- und Mehrdatei-Korrekturen im isolierten Wartungs-Checkout, einschließlich Prozessabbruch und Rücknahme, sind vorhanden ([Mehrdatei-Programmkorrektur](../features/update/programmpaket-readme.md)); echte Zielsite und vollständiger Release-Rückweg außerhalb der festen Dateiliste bleiben offen.
- [ ] **Q-05 · Update aus fest konfiguriertem Git-Repository (P1; nach CMS-06).** [Geplante Bedienung und Grenzen](../features/update/update-readme.md). Ein geprüfter, installationsgebundener Nur-Prüfen-Plan mit anschließender Bestätigung und Rücknahme einer freigegebenen Einzeldatei ist vorhanden. Ein explizit freigegebener Mehrdatei-Programmplan (v1: 2–5, v2: 2–12 feste bestehende PHP-Module) mit Offline-CLI, gemeinsamer Sperre, dauerhaftem Rollbackjournal und expliziter Wartungsbestätigung ergänzt den Einzeldatei-Plan ([Anleitung](../features/update/programmpaket-readme.md)). Allgemeine Mehrdatei-Updates, weitere Dateipfade und Browser-Installation bleiben offen. Updates nur aus der ausdrücklich konfigurierten öffentlichen Repository-Quelle und einem festgelegten Branch oder Release ermöglichen. **Abnahme:** Ergebnis und Fehler sind nachvollziehbar, vorherige Dateien lassen sich wiederherstellen und lokale Konfiguration, Daten sowie Zugangsdaten bleiben unverändert und werden nicht veröffentlicht.

**Umgesetzt:** CMS-01 und CMS-02 bilden den redaktionellen Freigabe-Workflow. CMS-03 ergänzt darauf aufbauend strukturierte Typen, Themen und ID-Beziehungen.

## Gestaltung: Profile, Seitentypen und Bedienung

**Stand im gemeinsamen Core:** Elf Designvorlagen sind verfügbar. Die [Gestaltungshilfe](../features/design/gestaltungsvorlagen.md) beschreibt den gemeinsamen Editor und die getrennten Schritte Vorschau und Aktivierung. Die folgenden Punkte führen die weitergehenden Abnahmen auf; die Verfügbarkeit einer Vorlage allein bedeutet weder Funktionsgleichheit mit den Referenzseiten noch eine bestätigte Übernahme in eine Zielinstallation.

- [x] **Gestaltung im gemeinsamen Kern:** Elf neutrale Vorlagen, gemeinsame mobile/desktop Navigation und geschützte Expertenwerte je Vorlage. Inhalte und private Konfiguration bleiben in der jeweiligen Installation. Der statische Demoexport bleibt lesend.

Ein Theme steuert das Aussehen. Ein Seitenprofil entscheidet zusätzlich, welche
Bausteine und Verhaltensweisen eine Seite braucht. Inhalte und Installationsdaten
sind davon getrennt. Die erste Abnahme erfolgt mit fiktiven Daten und vergleicht
sichtbare Geometrie, Typografie und Bedienabläufe, nicht nur Farbcodes.

### P0 · Referenzprofile und Redaktion

- [ ] **Klartext · Analysen und Zahlen.** Kühle Papierpalette; Arial/System-Sans für Navigation und Überschriften, Georgia für längere Abschnitte und Akzente. Getrennte Vorlagen für Start, Langtext mit Seiten-Inhaltsverzeichnis, Chronologie, Wiki und Rechner. **Abnahme:** am Desktop klare zweispaltige Lesefläche und konstante Menüpositionen, auf 320/390 px keine Überlagerung mit Fußleiste; Rechner hat eine eigene URL, bedienbare Formularfelder sowie klar benannte Annahmen, Quellen und Ergebnisse.
- [ ] **Werkbuch · Portfolio und Wissen.** Systemschrift und Georgia, ruhiges Hellgrau/Petrol, geteiltes Hero, Themenkarten und Portfolio, Bibliotheksfenster mit Kapitelnavigation. **Abnahme:** echte Kapiteladressen, aktuelles Kapitel markiert, Inhaltsübersicht auf Mobilgeräten einklappbar; Kapitelwechsel verändert weder Seitengliederung noch ungewollt den Scrollstand. Tastatur und einfache Links funktionieren ohne JavaScript. Keine Projekte oder Inhalte werden vom Theme mitgeliefert.
- [ ] **Expert-Werkzeuge im gewählten Theme.** Einstellungen für Farben, Schrift, Größen/Abstände, Fenster/Raster, Navigation/Fußzeile, Medien/Bewegung nach Rubriken gruppieren und zunächst schließen. Auswahl oder Vorschau allein speichert nichts; Theme-Vorgaben und eigene Werte bleiben je Theme getrennt. **Abnahme:** A anpassen, B wählen, zu A zurück; eigene Werte bleiben, bis explizit gespeichert bzw. bewusst zurückgesetzt wird. Prüfung mit Tastatur, Touch und ohne JavaScript.
- [ ] **Dauerhafte Design-Tokens.** Bausteine für Schriftgrößen/Zeilenhöhe, Absatzbreite, Farbe/Kontrast, Abstände, Fokus, Radien, Medien und Layout für Desktop und Mobil. Schriften nur lokal mit dokumentierter Lizenz oder aus dem System; bei Nichtverfügbarkeit stabile Ersatzschrift. Druckdarstellung, 200 % Zoom und Hochkontrast ohne abgeschnittene Inhalte prüfen.

### P1 · 2027‑NG und optionale Varianten

- [ ] **2027‑NG · Modernes Editorial.** Bestehenden Stil erhalten und um wiederverwendbare Lesefenster, asymmetrische Einstiege, Magazinraster und Rahmen ergänzen. Expressive Überschriften/Antiqua als Akzent; Fließtext bleibt ruhig. Keine eingebackenen Schriftbilder statt echter Überschriften. **Abnahme:** visuell gewichtete Desktop-Raster kollabieren auf Mobil in tatsächlicher Lesereihenfolge. Alle Links bleiben erreichbar.
- [ ] **Pixelgarten** (sanfte Retrofarben), **Analogspur** (ruhige analoge Textur) und **Rahmenmagazin** (gerahmtes Editorial-Raster) als klar benannte, optionale Varianten. Keine Blinkeffekte, Unschärfe nur außerhalb von Text und keine bewegten Inhalte als Pflicht. **Abnahme:** ausreichender Kontrast, klarer Tastaturfokus, reduzierte Bewegung, Touch-Ziele und verlässlicher Rückweg zum Standard.
- [ ] **Konsistente Navigation, hilfreiche Bewegung und Geschwindigkeit.** Stabile Kopf-/Fußnavigation mit Mobilmenü, Sprungmarken und konsistenter Hilfe. Lesefenster und Menüs bleiben bei kurzen Viewports/Zoom benutzbar. Nur zweckgebundene Animationen; ausgeschaltete Bewegung und sparsame statische Darstellung als echte Alternativen, keine Layout-Sprünge oder ungefragt geladenen Grafikruntimes. Mit repräsentativen Seiten auf kleinem Gerät und langsamer Verbindung prüfen.

### P2 · Optionale dialogorientierte Funktionen

- [ ] **Anliegen-Suche mit Quellen und Rückweg.** Zuerst lokale Suche in veröffentlichten Inhalten und direkte Links zu echten Zielen. Optionale KI nur nach ausdrücklicher Aktivierung: Herkunft und Grenzen der Antwort, klarer Datenfluss, keine privaten Entwürfe oder personenbezogenen Daten; keine automatisch ausgeführten Änderungen. Normale Navigation und Suche bleiben verfügbar.
- [ ] **Kontextbezogene Module statt unvorhersehbarer Oberfläche.** KI oder Regeln dürfen geprüfte Inhalte/Module vorschlagen, aber keine Menüpunkte verschieben, verschwinden lassen oder redaktionelle Freigabe umgehen. Experimentelle Grafikfunktionen nur optional und mit einer gleichwertigen Darstellung ohne Spezialhardware. Keine Nutzerverfolgung für die Aktivierung.

### Einheitliche Redaktion und Admin-Komponenten · Filament als Referenz (23.12.2026)

Die nachfolgenden Querschnittsaufgaben präzisieren insbesondere CMS-03/04/09/14/15/19/20, Q-01 und den Admin-Ausbau. Sie gehören zum gemeinsamen, neutralen Core. [Filament 5.x](https://filamentphp.com/docs/5.x/getting-started), [Schemas und Formulare](https://filamentphp.com/docs/5.x/forms/overview), [Tabellen](https://filamentphp.com/docs/5.x/tables/overview), [Relationen](https://filamentphp.com/docs/5.x/resources/managing-relationships), [Dialoge](https://filamentphp.com/docs/5.x/actions/modals) und [Mandantenfähigkeit](https://filamentphp.com/docs/5.x/users/tenancy) dienen als UX- und Architekturvorbilder, nicht als neue Laravel-/Livewire-Pflichtabhängigkeit. Vorhandene Funktionen weiterverwenden; keine zweite Datenhaltung oder konkurrierenden Editoren.

- [ ] **Q-06 · Gemeinsame Inhaltsverwaltung (P0; CMS-03/04/06).** Ein Einstieg „Inhalte“, ein kanonisches Inhaltsmodell und ein aktiver Speicher pro Installation. Typen, Themen, Layout und Design getrennt modellieren; klassische und strukturierte Felder, Quellen, Chronik, Medien, Beziehungen und Fassungen verlustfrei übernehmen. **Abnahme:** versionierte, idempotente Migration mit Trockenlauf, Sicherung und Rücknahme; getrennte alte ID-Namensräume inklusive v1-API-Lookup/Pagination, URLs und Weiterleitungen erhalten; unterschiedliche Datensätze mit gleichen alten IDs/Slugs korrekt abbilden. Geerbte Zuordnung bleibt von ausdrücklich leerer Zuordnung unterscheidbar. Entwürfe dürfen öffentliche Fassungen nicht verändern.
- [ ] **Q-07 · Schema-basierte Editor- und Formularbausteine (P1; CMS-02/09/14).** Wiederverwendbare deklarative Felddefinitionen mit serverseitiger Validierung, typabhängigen Gruppen, Tabs und eingeklappten Expertenfeldern. Visueller Blockeditor für Text, Bilder, Galerien, Spalten, Tabellen, Zitate, Quellen, FAQ und geprüfte Funktionsbausteine; Sortierung auch per Tastatur, Vorschau, Undo/Redo und Warnung vor ungespeicherten Änderungen. **Abnahme:** Originale verlustfrei editierbar, unbekannte Blöcke werden nicht still entfernt; derselbe Renderer und dieselben Freigaberegeln für Vorschau, Website und Export, keine Ausführung fremden Codes.
- [ ] **Q-08 · Einheitliche Datenlisten, globale Redaktionssuche und Relationen (P1; Q-01, CMS-03/09).** Wiederverwendbare Listen mit serverseitiger Suche, kombinierbaren Filtern, Sortierung, Gruppierung, Pagination, konfigurierbaren Spalten und sicheren Sammelaktionen. Suchbare, ID-basierte Beziehungsauswahl statt langer Dropdowns; verknüpfte Datensätze direkt im Inhaltseditor pflegen. Globale Redaktionssuche für Inhalte, Medien und Funktionen mit Rollenfilter. **Abnahme:** auch große Bestände vollständig erreichbar, keine Leaks privater Daten, stabile Filter-/Auswahlzustände; keine stillen Mehrfachlöschungen oder Dubletten.
- [ ] **Q-09 · Modal- und Seitenleisten-Dialoge (P1; CMS-01/09/14).** Einheitliches, responsives Dialogsystem für Bilder, Links, Quellen, Schnellbearbeitung, Vorschau, Bestätigung und Beziehungen. Fokusführung, Escape, Tastaturnavigation, verständliche Fehler und Rückkehr in den zuvor bearbeiteten Zustand. **Abnahme:** Dialoge ohne iframe für normale Aktionen; echte Dokumentvorschau höchstens über gezielt freigegebenen authentifizierten Same-Origin-Endpunkt; bestehender Frame-Schutz sonst unverändert. Ohne JavaScript funktionieren wesentliche Formular- und Freigabewege weiter.
- [ ] **Q-10 · Gemeinsame Aktionsschicht für Redaktion, API und MCP (P1; CMS-15/19).** Aktionen mit eindeutiger ID, Eingabe- und Ausgabeschema, Berechtigungsprüfung, Validierung, Konfliktschutz, Audit und optionaler Bestätigung definieren. Dieselbe Fachlogik für Schaltflächen, Dialoge, Sammelaktionen und autorisierte API/MCP-Aufrufe; keine pauschalen Rechte, keine automatische Veröffentlichung oder versteckte zweite Schreibroute. **Abnahme:** gleicher Vorgang und gleiche Fehlermeldung unabhängig vom Einstieg, Rollen-/Objektgrenzen auch bei direkten Aufrufen.
- [ ] **Q-11 · Dashboard, Arbeitsvorrat und Meldungen (P1; CMS-15/19, Q-04/05).** Rollenbezogene, konfigurierbare Widgets für Entwürfe, Freigaben, Medienrechte, defekte Links, Systemstatus, Backup/Update-Fehler und Aufgaben. Zentrale Benachrichtigungsliste mit Prioritäten, gelesen/ungelesen, direktem Einstieg und optionalen Kanälen. **Abnahme:** Kennzahlen aus denselben Fachabfragen, keine Doppelzählung, Meldekanäle und Lesestatus getrennt, kein unautorisierter Versand.
- [ ] **Q-12 · Getrennte Zugangs- und Site-Kontexte, Komponentenbibliothek (P2; CMS-15/20).** Einheitliche zentrale Policy- und Rollenregeln, wiederverwendbare Formular-, Tabellen-, Detail- und Dialogkomponenten, konfigurierbare Navigation und Site-Branding. Mandantengrenzen auch in Suche, Widgets, Relationen, Medien, Export und API/MCP durchsetzen; kein zweites Benutzer- oder Datensystem. **Abnahme:** isolierte Negativtests zwischen Sites/Rollen, gemeinsame Design-Tokens, PC/Mobil/Tastatur sowie JSON/SQLite/MariaDB, dokumentierte Hilfe und Release-Abnahme; echte Inhalte und Zugangsdaten bleiben außerhalb des öffentlichen Core.

### Portable Inhalte und Betriebsführung · Grav als Referenz (23.12.2026)

[Grav](https://github.com/getgrav/grav) zeigt mit einem dateibasierten PHP-CMS, wie Inhalte, Konfiguration, Layout und Programmdateien unabhängig organisiert werden können. Referenzen: [Seiten/Markdown](https://learn.getgrav.org/17/content/content-pages), [Seiten-Collections](https://learn.getgrav.org/17/content/collections), [Blueprints](https://learn.getgrav.org/17/forms/blueprints), [Git-Deployment](https://learn.getgrav.org/17/webservers-hosting/deploying-with-git), [Paketverwaltung](https://learn.getgrav.org/17/cli-console/grav-cli-gpm), [Backups](https://learn.getgrav.org/17/advanced/backups) und [Scheduler](https://learn.getgrav.org/17/advanced/scheduler). Diese Aufgaben ergänzen Q-04/05, Q-06–12 und CMS-06/09/14/16/20; keine zweite Speicherbasis, kein vorgeschriebener Wechsel zu Grav, YAML, Twig oder Symfony.

- [ ] **Q-13 · Portables redaktionelles Austauschformat (P0; CMS-06, Q-06).** Lesbare UTF-8-Dateien (Markdown mit validierten Metadaten oder JSON), stabile Inhalts-/Medien-IDs, Manifest, Version, Status, Beziehungen, Quellen, Chronik und Prüfsummen; optionaler Markdown-Import/-Export für Git-Review. Vollständige Sicherung erhält Arbeits- und öffentliche Fassungen. Kein stiller Wechsel des aktiven JSON-/SQLite-/MariaDB-Speichers, keine Zugangsdaten, Sitzungen oder private Formulare im Git-Austausch. **Abnahme:** Hin-/Rückübertragung ohne Feld-, ID-, Metadaten-, Medien- oder Fassungslücken; externe Markup-Eingaben sicher rendern, unbekannte Felder vorher melden statt löschen. Öffentlicher Export enthält ausschließlich freigegebene Projektion.
- [ ] **Q-14 · Reproduzierbarer, einseitiger Inhalts-Release (P0; Q-04/05/13).** Lokales CMS → privates Projekt-Git → installierte Zielsite: versionierter, deklarativer Datenstand mit festem Quellstand, Mediendateien und erwarteter Zielbasis. Programmpaket, Datenpaket und Umgebungs-Konfiguration getrennt. Bestehende reine Entwurfsimporte nicht als Synchronisation ausgeben. **Abnahme:** zuerst Zielbestand und historische Abweichungen sichern/abgleichen, dann Ergänzung/Änderung/Rücknahme im Trockenlauf, atomare Anwendung, Wiederholung ohne Dubletten, Rücknahme, Ablehnung veralteter Zielbasis oder fehlender Medien; fehlende Datensätze nicht implizit löschen. Keine pauschale Übertragung von Laufzeitverzeichnissen, Passwörtern oder lokalen Geheimnissen.
- [ ] **Q-15 · Konfigurierbare Seitensammlungen und wiederverwendbare Module (P1; CMS-03/08/14, Q-07/08).** Inhaltstypen, Navigationsbaum, Menüreihenfolge und Themen/Taxonomie unabhängig pflegen. Sammlungen durch gespeicherte deklarative Filter (Thema, Typ, Datum, Beziehung, Status, Reihenfolge, Limit) oder explizit geordnete stabile ID-Listen; wiederverwendbare Module u. a. für Startseiten, Artikelübersichten, Chroniken und Galerien. **Abnahme:** ein Datensatz, mehrere Ansichten ohne Textkopien, Verknüpfungen bleiben bei Slugänderung intakt, nur publizierte Inhalte öffentlich (einschl. Mitglieder/Kinder einer Sammlung), keine beliebigen Template-Ausdrücke aus Redaktionsdaten.
- [ ] **Q-16 · Versionierte Blueprints, Site-Profile und Konfigurationsschichten (P1; CMS-14/20, Q-07/12).** Profile für unterschiedliche Website-Arten, deklarative Feld-/Layout-/Theme-/Funktionsdefinitionen, sichere Vorschau, Expert-Felder; Core-Defaults, Site-Einstellungen und lokale/produktive Overrides explizit trennen. Reproduzierbare Starterpakete nur mit neutralen Beispielen und definierter Versionskompatibilität. **Abnahme:** gleiche Funktion auf lokaler und produktiver Installation; Backup/Restore der freigegebenen Einstellungen, lokale Geheimnisse weder überschrieben noch exportiert; dokumentierte Prioritäten, kein versteckter Dateifallback oder doppelter Editor.
- [ ] **Q-17 · Paketverwaltung für Core, Themes, Erweiterungen und Daten (P1; Q-04/05/14).** Einheitlicher Betriebsbereich nach GPM-Vorbild: installierte/verfügbare Version, Quelle, Änderungsnotizen, Kompatibilität, Abhängigkeiten, Prüfung, gezielte Bestätigung, Installation und Rollback; drei getrennte Wege für fest konfigurierte Core-Quelle, gewählte Datenquelle und manuelles vertrauenswürdiges Paket. Signierte oder anderweitig authentisch verifizierte Paketfreigabe, nicht bloß ein frei austauschbarer Hash. **Abnahme:** keine ungeprüften URLs/Redirects/Zip-Pfade oder stillen Abhängigkeitsänderungen, Code läuft nicht aus Datenpaketen, fehlgeschlagene Installation rücknehmbar; bestehende Offline-Korrektur- und Prüfverfahren verwenden, Nutzerkonten und Daten erhalten.
- [ ] **Q-18 · Sicherungsprofile und Wartungsaufgaben (P1; CMS-06, Q-04/05).** Geprüfte Profile für Inhalts-, Medien-, Konfigurations- und vollständige private Sicherung; Aufbewahrung, Quota, Verschlüsselung, Prüfung, protokollierte Wiederherstellung sowie begrenzte zeitgesteuerte Aufgaben (Sicherung, Index, Cache, Updateprüfung). Einheitliche Verwaltung in UI und CLI; keine freie Shell-Ausführung aus dem Admin. **Abnahme:** große Archive einschließlich >1 GB gestreamt und mit Prüfsummen getestet, sichere Wiederherstellung in bestehenden Installationen nach Sicherung/Plan, Prozessabbruch und Rücknahme; getrennte Zielsite, Sperren, sichtbarer Fehler-/Letzter-Lauf-Status, keine unbeabsichtigte Veröffentlichung.
- [ ] **Q-19 · Ableitbare Caches und Medienverarbeitung (P1; CMS-09/16, Q-01).** Veröffentlichung, Suche, gerenderte Seiten, CSS/JS und responsive Bildderivate gezielt cachen, Originale und Redaktionsdaten dabei unverändert lassen. Cache hinsichtlich Site, Freigabestatus, Revision, Design und Sprache trennen; übersichtliche Bereinigung, Zeit-/Größenbudgets und Leistungsdiagnose. **Abnahme:** nach Veröffentlichung/Rücknahme, Rechte- und Theme-Änderung sind alle betroffenen Ausgaben konsistent, keine privaten Inhalte oder unbereinigten Metadaten im öffentlichen Cache; kalter/warmgelaufener Betrieb und Cache-Neuaufbau auf allen Speichern messbar, Backup enthält keine unnötigen Derivate.

## Vollständiger Funktionskatalog

## 1. Content-Modellierung & Redaktion

- [ ] Strukturierte Inhalte weiter ausbauen: CMS-03 stellt feste Datensatztypen, Themen und ID-Relationen bereit; frei konfigurierbare Content-Types und Custom Fields fehlen noch.
- [ ] Wiederverwendbare Content-Blöcke, Fragmente, Komponenten und Templates ergänzen.
- [ ] Visuellen Editor mit Page-Builder und Inline-Editing bereitstellen.
- [x] Entwurfsvorschau, Versionshistorie, Vergleich und Wiederherstellung als Arbeitsentwurf für klassische und strukturierte Inhalte. Die öffentliche Fassung bleibt bis zur Freigabe unverändert (CMS-01/CMS-04).
- [ ] Papierkorb und weitergehende Archivierungsregeln ergänzen.
- [ ] Geplantes Veröffentlichen und automatisches Ablaufen von Inhalten ermöglichen.
- [ ] Content-Lifecycle um Prüfen, Freigeben und Archivieren erweitern. Erstellen, Entwurf und manuelles Publizieren sind bereits vorhanden.
- [x] Optionale Canonical-URLs sowie verwaltete 301-Weiterleitungen und Import von WordPress-Altadressen (CMS-05). Die Weiterleitung ist kein WordPress-Inhaltsimport.
- [ ] Weitergehende URL-Verwaltung prüfen, z. B. eigene 410-Regeln.
- [x] Vorhandene Titel-, Kurztext- und Adressfelder in die [SEO- und Suchvorschau](../features/seo/seo-redaktion.md) integrieren. Klassische/strukturierte Arbeitsfassung und aktuelle öffentliche Metadaten getrennt; keine zweite Datenhaltung.

## 2. Architektur & Ausspielung

- [x] Hybriden Einstieg umsetzen: serverseitiges HTML, optionale öffentliche REST-Lese-API und statische Lese-Demo aus derselben Anwendung. Die Demo nutzt separate, fiktive Daten.
- [x] [REST-Lese-API v1](../api/content-api.md): freigegebene Metadaten, Seitenfilter und begrenzte Abfragen; standardmäßig deaktiviert.
- [ ] Optional: API-Vertrag dokumentieren (z. B. OpenAPI) und stabile Client-Integration ergänzen; GraphQL erst bei einem konkreten Bedarf. Schreib-API erst nach Rollen, Audit und Freigabe.
- [ ] Webhooks, SDKs und eine CLI für redaktionelle und Integrationsaufgaben ergänzen. CLI für Einrichtung, Passwort, Migrationen, Sicherungen, Altadressen und Website-Prüfung ist vorhanden; weitergehende redaktionelle und Integrationsbefehle fehlen.
- [ ] Inhalte für weitere Kanäle wie Apps, Kiosk, E-Commerce, Newsletter und Social Media ausspielbar machen.
- [ ] Den ersten expliziten Produktions-CLI-Export aus CMS-16 weiter zu vollständiger Zielsite-Parität entwickeln; dynamische Funktionen und standortspezifische Komponenten bleiben getrennt. ISR, Edge-Auslieferung und CDN sind optionale Ausbaustufen.
- [ ] Caching sowie gezielte Cache-Invalidierung einführen.
- [ ] Vorschau für Headless-Frontends ermöglichen.
- [ ] Zentrale Content-Quelle und/oder Content Federation unterstützen.

## 3. Workflow & Zusammenarbeit

- [ ] Benutzerkonten mit Rollen- und Rechteverwaltung (RBAC) ergänzen. Derzeit gibt es eine einzelne gemeinsame Admin-Anmeldung.
- [ ] Teams, Zuständigkeiten und getrennte Mandantenbereiche einführen.
- [ ] Freigabeprozesse, Vier-Augen-Prinzip und redaktionelle Aufgaben unterstützen.
- [ ] Kommentare, Mentions und Benachrichtigungen ergänzen.
- [ ] Redaktionskalender bereitstellen.
- [ ] Audit-Log und Aktivitätshistorie für redaktionelle Änderungen einführen.
- [ ] Echtzeit-Kollaboration ermöglichen (optional).

## 4. Medien & DAM

- [x] Media Library für Bilder und PDF-Dokumente mit Metadaten, Alt-Text, Urheber, Nutzungsrecht und Fassungsverlauf (CMS-09); Videos und Focal Points fehlen.
- [ ] Tags und Nutzungshistorie für Medien verwalten.
- [x] Bildvarianten, responsive `srcset`-Ausgabe und Lazy Loading unterstützen (CMS-09); AVIF-Generierung fehlt.
- [ ] DAM-Integration ermöglichen.
- [ ] Medienrechte, Versionen und Nutzungshistorie verwalten.

## 5. Mehrsprachigkeit & Lokalisierung

- [ ] Locales und Märkte verwalten.
- [ ] Mehrsprachige URL-Strukturen und hreflang unterstützen.
- [ ] Übersetzungsworkflows bereitstellen.
- [ ] Translation Memory und optionale Maschinenübersetzung integrieren.
- [ ] Marktspezifische Inhalte, Preise, Währungen und Taxonomien ermöglichen.

## 6. SEO, Barrierefreiheit & Performance

- [x] [Schema.org-JSON-LD und Canonical-URLs](../api/structured-data.md) aus veröffentlichten CMS-Inhalten; ohne konfigurierte HTTPS-Basisadresse aus.
- [ ] Schema.org je Inhaltstyp erweitern; strukturierte Felder nachvollziehbar pflegen und mit dem HTML abgleichen.
- [ ] Sitemap, robots.txt und Open Graph ergänzen; kanonische URLs sind auch unter Content-Modellierung & Redaktion erfasst.
- [ ] WCAG-Unterstützung, Alt-Text-Pflichtfelder und Accessibility-Checker bereitstellen.
- [ ] Core Web Vitals und Performance-Monitoring integrieren.
- [x] Lokale öffentliche Link- und Redirect-Prüfung (Q-03). Externe Erreichbarkeit bleibt separat.
- [ ] SEO-Assistent erweitern: [integrierte Such-/Open-Graph-Vorschau](../features/seo/seo-redaktion.md) mit Längenhints vorhanden. Offen: optionale separate SEO-Titel/Beschreibungen, Social-Bildvorschau und weitergehende Inhaltsprüfung; keine Garantie für Suchmaschinen-Darstellung.

## 7. Sicherheit, Datenschutz & Compliance

- [ ] SSO (SAML/OIDC), MFA und SCIM unterstützen.
- [ ] Passwortpolitik und IP-Allowlist ergänzen. Session-Cookies, Inaktivitätsablauf und Anmeldebegrenzung sind bereits teilweise vorhanden.
- [ ] Verschlüsselung und zentrales Secrets-Management für die erforderlichen Daten und Dienste ausbauen. Datenbankzugangsdaten werden derzeit außerhalb des Webroots konfiguriert.
- [ ] DSGVO-Funktionen für Consent, Löschung, Retention und Anonymisierung ergänzen.
- [ ] Unterstützung und nachvollziehbare Prüfpunkte für NIS2, DORA und den EU AI Act erarbeiten.
- [ ] Vulnerability-Scanning und einen Prozess für Sicherheitsupdates einführen.
- [ ] Datenresidenz-Optionen für EU-Hosting, On-Premises und souveräne Cloud anbieten.
- [ ] Backups, Disaster Recovery, Monitoring und Auditierbarkeit umsetzen; Betrieb und Audit-Log sind auch unter Workflow & Zusammenarbeit und Extensierbarkeit & Betrieb erfasst.

## 8. Integrationen & Automatisierung

- [ ] Integrationen für CRM, PIM, DAM, E-Commerce und Marketing-Automation ergänzen.
- [ ] CDP, Analytics, Tag Manager, Formulare und Payments integrieren.
- [ ] Event-Bus und standardisierte Integrationsereignisse bereitstellen.
- [ ] Workflow-Automatisierung und Business Rules ermöglichen.
- [ ] Import-, Export- und Migrationstools bereitstellen. Ein sicherer, getesteter Datenwechsel ist derzeit noch manuell zu planen.

## 9. KI-Funktionen

- [ ] KI-Assistenz für Texte, Bilder, Übersetzungen, Alt-Texte und Tagging ergänzen.
- [ ] Semantische bzw. vektorisierte Suche bereitstellen.
- [ ] Chatbots und KI-Assistenten integrieren.
- [ ] MCP-/agentische Steuerung mit Governance unterstützen.
- [ ] Human-in-the-loop mit Freigaben, Kontrolle und Nachvollziehbarkeit umsetzen.
- [ ] Rechte- und Compliance-Prüfungen für KI-generierte Inhalte ergänzen.

## 10. Suche, Personalisierung & Analytics

- [x] Volltext- und Facettensuche bereitstellen. Siehe **Q-01 · Volltext- und Facettensuche** in der Querschnittliste.
- [ ] Semantische Suche ergänzen.
- [ ] Segmente, Personalisierung und Empfehlungen unterstützen.
- [ ] A/B-Tests und Experimente ermöglichen.
- [ ] Analytics-Dashboards bereitstellen.
- [ ] Content-Performance und Conversion-Tracking integrieren.

## 11. Multisite & Mandantenfähigkeit

- [x] [Website-Portfolio als Betriebsübersicht](../features/cms-20/website-portfolio.md): Ziele nach Marke, Land und Sprache filtern und getrennte Redaktionen öffnen.
- [ ] Mehrere Websites, Marken und Länder zentral bearbeiten oder veröffentlichen. Das Portfolio verlinkt auf getrennte Installationen; keine gemeinsame Multisite-Redaktion.
- [ ] Mandanten mit getrennten Rechten und Datenräumen unterstützen.
- [ ] White-Label und Theme-Verwaltung ermöglichen.
- [ ] Ein Design-System mit wiederverwendbaren Komponenten etablieren; wiederverwendbare Content-Bausteine sind auch unter Content-Modellierung & Redaktion erfasst.

## 12. Extensierbarkeit & Betrieb

- [x] Erweiterungsregister mit geprüften Manifesten, festen Fähigkeiten und Katalogprüfsumme. Eine Erweiterung ist Konfiguration, kein fremder Code. [Anleitung](../features/extensions/erweiterungen.md).
- [ ] Plugin-/Extension-Ökosystem und Marktplatz ermöglichen: fremden Code ausführen, isolieren und signierte Pakete aus einer externen Quelle beziehen. Das Register führt nur eigene, geprüfte Fähigkeiten aus.
- [ ] Custom Code und isolierte Plugins mit Sandboxing unterstützen.
- [x] PHP-Lint, HTTP-Verhalten mit JSON/SQLite/MariaDB, API- und JSON-LD-Prüfungen sowie reproduzierbarer Pages-Demo-Build in GitHub Actions.
- [ ] Für echte Installationen einen vom Demo-Deploy getrennten Release-, Sicherungs- und Rollback-Prozess dokumentieren. Live-Verifikation muss erwarteten Inhalt und kanonischen Host prüfen, nicht bloß HTTP 200.
- [ ] Automatische Updates aus dem fest konfigurierten öffentlichen Git-Repository ermöglichen. **Abnahme:** Nur die erlaubte Repository-Quelle und ein festgelegter Branch oder Release werden aktualisiert; Update-Ergebnis und Fehler sind nachvollziehbar, vorherige Dateien lassen sich wiederherstellen, und lokale Konfiguration, Daten sowie Zugangsdaten bleiben unverändert und werden nicht veröffentlicht.
- [ ] Staging- und Produktionsumgebungen definieren und betreiben.
- [ ] Container/Kubernetes, horizontale Skalierung und Multi-Region-Betrieb unterstützen.
- [ ] Monitoring, Logging, APM und Uptime/SLA etablieren.
- [x] [Dokumentationsverzeichnis](../README.md) mit [Hilfe](../help/README.md), Website-Vergleich und Roadmap anlegen.
- [x] Redaktionelle Hilfen, bebilderte Bedienwege, Fehlerdiagnose und Support-/Beitragsleitfäden ausbauen.
