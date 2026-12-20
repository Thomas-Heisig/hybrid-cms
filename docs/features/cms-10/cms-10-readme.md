# CMS-10 · Bibliothek und Lernkapitel

Die Bibliothek verwendet die bestehenden strukturierten Inhalte: Unter
**Inhalte** nach **Kapitel** und gegebenenfalls Thema filtern. Die
[Suche](../querschnitt/q-01-suche-readme.md) findet veröffentlichte Kapitel
nach Text und Thema. Zurückgezogene Kapitel verschwinden beim nächsten Abruf.
Entwürfe bleiben privat; Änderungen an einem Arbeitsentwurf ändern die
veröffentlichte Fassung erst nach erneuter Veröffentlichung.

## Ein Lernkapitel anlegen

In der Redaktion unter **Strukturierte Inhalte** ein Kapitel anlegen, ein
veröffentlichtes Thema zuordnen und den Text mit `:::cms10` beginnen. Danach
stehen Überschriften (`#`, `##`, `###`) und die vorhandene strukturierte
Textsyntax zur Verfügung. Ab zwei Überschriften entsteht ein Inhaltsverzeichnis.
Die Überschriften erhalten der Reihenfolge nach die Sprungmarken
`#abschnitt-1`, `#abschnitt-2` usw. Nach Änderungen an Überschriften müssen
Weiterlinks auf ihre Gültigkeit geprüft werden.

Jeder Lernbaustein steht in einem eigenen Block; alle sechs Felder sind in
dieser Reihenfolge erforderlich:

```text
:::cms10
# Einführung
Kapiteltext
## Vertiefung
Weiterer Text
:::lernbaustein
Titel: Übung
Lernziel: Das Thema erklären
Dauer: 10
Mikroaufgabe: Ein Beispiel nennen
Quelle: https://example.org/
Weiterlink: #abschnitt-2
:::
```

Die Dauer ist eine ganze Zahl von 1 bis 9999 Minuten. Quelle und Weiterlink
sind HTTPS-Adressen ohne Zugangsdaten oder interne Adressen der Form
`structured.php?slug=kapitel-adresse`; als Weiterlink ist auch eine vorhandene
Sprungmarke möglich. Mehrere Blöcke können angehängt werden. Lernbausteine
werden nach dem Kapiteltext angezeigt. Fehlerhafte Blöcke werden beim
Speichern gemeldet und der Text bleibt im Formular erhalten.

Die Fassung einschließlich Lernbausteinen und Themenbeziehungen wird mit dem
bestehenden CMS-04-Verfahren gespeichert und veröffentlicht. Keine Migration
und kein neuer Speicher sind erforderlich. Bestehende Kapitel ohne
Formatkennung bleiben Klartext. Das CMS verwaltet keine Lern- oder Spielstände.
