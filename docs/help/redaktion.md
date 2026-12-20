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
3. Nach der Anmeldung in der Seitenleiste **Übersicht** oder direkt einen Arbeitsbereich wählen.

Die öffentliche Website verwendet ein eigenes Layout. Ein angemeldeter Benutzer sieht deshalb nicht automatisch
dasselbe, was Besucher sehen.

## 2. Klassischen Inhalt erstellen

1. **Seiten & Beiträge** öffnen.
2. **Neuer Entwurf** wählen.
3. Titel, Seitenadresse und Inhalt eintragen.
4. Zuerst **Entwurf** wählen und speichern.
5. Über die Vorschau das tatsächliche Seitenlayout prüfen.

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

1. Status **Veröffentlicht** wählen.
2. Mit **Speichern** abschließen.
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
