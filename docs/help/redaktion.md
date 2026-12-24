# Redaktioneller Leitfaden

Dieser Leitfaden beschreibt den täglichen Arbeitsweg in der Redaktion. Die Beispiele verwenden die sichtbaren
Oberflächenbezeichnungen der aktuellen Installation.

## Bedienweg als Übersicht

```mermaid
flowchart LR
    A[Anmeldung] --> B[Seiten und Beiträge]
    B --> C[Neuen Entwurf erstellen]
    C --> D[Text, Adresse und Status prüfen]
    D --> E{Als Entwurf speichern?}
    E -->|Ja| F[Entwurf in Vorschau ansehen]
    E -->|Nein| G[Veröffentlicht wählen]
    F --> D
    G --> H[Freigabecheck]
    H -->|Fehler| D
    H -->|Bestanden| I[Veröffentlicht speichern]
    I --> J[Öffentliche Seite prüfen]
```

![Bedienweg vom Entwurf zur Veröffentlichung](assets/redaktioneller-arbeitsweg.svg)

## 1. Anmeldung und Arbeitsbereich öffnen

1. Die eigene Installation unter `/admin.php` öffnen.
2. Das bei der Einrichtung gesetzte Passwort verwenden.
3. Nach der Anmeldung zeigt die **Übersicht** den tatsächlichen Arbeitsstand einschließlich aller klassischen und strukturierten Inhalte, laufender Entwürfe und veröffentlichter Fassungen. Die Spalten können sich überschneiden, wenn eine Website bereits online ist und parallel ein Arbeitsentwurf existiert.
4. Die Seitenleiste ist nach **Redaktion**, **Website**, **Betrieb & Sicherheit** sowie **Zugänge & Erweiterungen** gegliedert. Installationseigene erlaubte Arbeitsbereiche werden in dieselbe Navigation übernommen. Die Schnellsuche (Strg/Kommando + K) filtert die erlaubten Menüpunkte; die Hauptnavigation ist auch ohne JavaScript vollständig benutzbar. Auf kleinen Displays lässt sich das Menü öffnen, mit Escape schließen und per Tastatur bedienen.
5. Ein Schnellzugriff öffnet seinen Arbeitsbereich direkt. Über die zusätzliche Schaltfläche „Öffnungsoptionen“ kann er in einem neuen Tab geöffnet werden; keine privilegierte Seite wird eingebettet.

Die öffentliche Website verwendet ein eigenes Layout. Ein angemeldeter Benutzer sieht deshalb nicht automatisch
dasselbe, was Besucher sehen.

## 2. Klassischen Inhalt erstellen

1. **Seiten & Beiträge** öffnet die vollständige Inhaltsliste. Titel, Typ, Status und Sortierung gelten für den gesamten Datenbestand, nicht nur für die gerade sichtbare Trefferseite. Ein Chip „Online“ schließt auch veröffentlichte Inhalte mit Arbeitsentwurf ein.
2. Einen vorhandenen Inhalt öffnen oder **Neuer Entwurf** wählen.
3. Titel, Seitenadresse, Text, Bausteine/Medien sowie Themen/Seitenzuordnung bearbeiten. Die Abschnitte lassen sich einzeln und gemeinsam öffnen oder schließen. Pflichtfelder bleiben Teil desselben Formulars.
4. Die Aktionsleiste zeigt die ungespeicherten Änderungen und bietet **Entwurf speichern** (Strg/Kommando + S), **Aktuelle Eingaben ansehen** (Strg/Kommando + Umschalt + P, neuer Tab), **Aktuelle Eingaben prüfen, ohne zu speichern** und **Veröffentlichen**. Der Browser warnt vor versehentlichem Verlassen eines geänderten Arbeitsentwurfs.
5. Über die Vorschau das tatsächliche Seitenlayout prüfen.
6. **Als neuen Entwurf duplizieren** kopiert nur die ausdrücklich gewählte gespeicherte Arbeitsfassung unter einer freien `-kopie`-Adresse. Original, Online-Fassung und Fassungsverlauf bleiben unangetastet. Eine zwischenzeitlich geänderte Fassungsnummer blockiert die Kopie.

Ein Entwurf erscheint nicht in öffentlichen Listen oder Detailseiten. Eine ungespeicherte Eingabe darf sich nicht
ohne vorheriges Speichern auf das öffentliche CMS auswirken.

## 3. Vorschau und Freigabe prüfen

- **Gespeicherte Vorschau** öffnet die zuletzt gespeicherte Entwurfsfassung.
- **Aktuelle Eingaben ansehen** rendert den gerade eingegebenen Text in einem neuen Tab, ohne ihn zu speichern.
- **Aktuelle Eingaben prüfen, ohne zu speichern** führt den Freigabecheck aus.

Vor der Veröffentlichung prüfen:

- Der Seitentitel ist eindeutig und verständlich.
- Die Seitenadresse ist stabil und enthält keine Tippfehler.
- Überschriften folgen einer logischen Reihenfolge.
- Links haben aussagekräftige Linktexte.
- Informative Bilder haben einen passenden Alt-Text.
- Dekorative Bilder sind als solche gekennzeichnet.
- Der [manuelle Freigabecheck](freigabecheck.md) ist für Tastatur, Fokus und Mobilansicht erledigt.

## 4. Veröffentlichen und kontrollieren

1. Nach Vorschau und Freigabecheck **Veröffentlichen** in der Aktionsleiste wählen.
2. Die Änderung wird auf Grundlage der aktuellen, gültigen Fassungsnummer gespeichert.
3. Bei einem Freigabecheckfehler bleiben Eingaben erhalten; zuerst die gemeldeten Stellen korrigieren.
4. Die öffentliche Adresse in einem privaten Browserfenster öffnen.
5. Bei Bedarf **Website prüfen** aus der Redaktion verwenden.

„Nur speichern“ ersetzt nicht automatisch eine bereits veröffentlichte Fassung. Beim klassischen Inhalt bleibt eine
vorhandene öffentliche Fassung unverändert, wenn der Status weiter auf Entwurf steht.

## 5. Strukturierte Inhalte bearbeiten

Unter **Strukturierte Inhalte** werden Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen gepflegt.

Die Arbeitsfassung und die veröffentlichte Fassung werden getrennt behandelt:

1. Änderungen als **Arbeitsentwurf** speichern.
2. **Gespeicherten Arbeitsentwurf veröffentlichen** wählen.
3. Bei Bedarf Beziehungen in derselben Bearbeitungsansicht prüfen.
4. Eine öffentliche Fassung gezielt über **Öffentliche Fassung zurückziehen** entfernen.

Eine öffentliche Ausgabe wird erst durch **Gespeicherten Arbeitsentwurf veröffentlichen** ersetzt. Das Speichern allein reicht nicht. Für die Katalogkarte optional ein dekoratives öffentliches Kartenbild und ein Kartenziel eintragen. Im öffentlichen [Katalog](../features/cms-08/typfilter.md) Typ und Thema zusammen prüfen und das Ziel öffnen. Die [Suche](../features/querschnitt/q-01-suche-readme.md) prüft zusätzlich die Auffindbarkeit der veröffentlichten Detailseite.

## 6. Weiterleitungen und Sicherung

- Unter **Weiterleitungen** werden alte Seitenadressen auf veröffentlichte Ziele gebunden.
- Unter **Sicherung** lässt sich ein portables Inhaltsbackup herunterladen. **Speicherwechsel vorbereiten** zeigt nach Auswahl und Bestätigungen nur den Offline-Befehl.
- Vor einem Speicherwechsel Daten und Konfiguration getrennt sichern und die Wiederherstellung testweise durchführen.

## 7. Rechner und Tabellen pflegen

Wenn CMS-17 aktiviert ist, in der Redaktion **Rechner und Tabellen** öffnen. Rechner über Eingaben, Formel, Ergebniseinheit und Hinweise definieren; bei Tabellen Spalten und Zeilen eintragen. Rechner mit **Vorschau mit Beispieldaten** prüfen. **Definition speichern** übernimmt den gewählten Status sofort. Als Entwurf speichern nimmt einen bisher öffentlichen Rechner aus der Ausgabe. [Feldbeispiele und Sicherung](../features/cms-17/cms-17-readme.md).

Siehe auch:

- [HTML-Freigabecheck](freigabecheck-readme.md)
- [Manuelle Checkliste](freigabecheck.md)
- [Sicherung und Speicherwechsel](../features/cms-06/cms-06-readme.md)
- [Live-Stand prüfen](../features/cms-07/cms-07-betrieb-readme.md)

## Technischer Aufbau der Redaktion

Die gemeinsame Navigation (`app/admin-layout.php`) gruppiert nur die von der Installation freigegebenen Links. `app/admin-dashboard.php` nutzt dieselbe Registrierung für Schnellzugriffe. Der Inhaltslisten-Controller akzeptiert `ansicht=liste`, aber die bisherigen Editor-Adressen bleiben funktionsfähig. Die AJAX-freie Liste und alle Schreibaktionen laufen über dieselben bestehenden Schutzmechanismen: Sitzung, CSRF, native Speichertransaktion, Versionsabgleich und gegebenenfalls Rollenprüfung im jeweiligen Projektadapter. Duplizieren, Vorschau, Prüfen und Veröffentlichen bleiben getrennte Aktionen; das Layout fügt keine neue Berechtigung hinzu. CSS und JavaScript erhalten eine Dateiversionskennung. Inhaltsupdates verwenden dieselbe Komponente als eigenes Modul oder in einer installierten Betriebsansicht, mit getrenntem Sicherungsablauf.

Die Informationsarchitektur orientiert sich an [WordPress: Administration Screens](https://wordpress.org/documentation/article/administration-screens/), [WordPress: Dashboard](https://wordpress.org/documentation/article/dashboard-screen/) und [Joomla: System Dashboard](https://docs.joomla.org/J4.x%3ASystem_Dashboard). Die Oberfläche ist eine eigenständige Hybrid-CMS-Implementierung, kein übernommenes Joomla- oder WordPress-Theme.


## SEO und Suchvorschau

Die klassischen und strukturierten Editoren zeigen die voraussichtlichen Metadaten der aktuellen Eingaben und getrennt den veröffentlichten Stand. Titel, Kurztext und Adresse pflegen; Hinweise zur Länge sind unverbindlich. Details: [SEO und Suchvorschau](../features/seo/seo-redaktion.md).


## Gemeinsame Artikelvorlage

Die [Artikelvorlage für historische Dokumentationen](artikelvorlage.md) erklärt Lesedarstellung, Personen- und Quellenbausteine sowie die automatische Chronologie. Inhalte, Entwürfe und Medienrechte bleiben dabei in ihrem bestehenden Datenbestand.
