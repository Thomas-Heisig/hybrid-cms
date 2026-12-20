# Freigabecheck direkt im Editor

**Redaktion → Inhalt ändern**: Mit „Aktuelle Eingaben prüfen, ohne zu speichern“
prüfst du den Text und das gewählte Format, auch wenn sie noch nicht gespeichert
sind. Mit „Veröffentlicht“ + „Speichern“ wird dieselbe Prüfung auf dem Server
wiederholt. Fehler verhindern die Freigabe; deine Eingaben bleiben im Formular.
Du kannst die Fehler beheben oder die Fassung als Entwurf speichern. Warnungen
(z. B. „Hier klicken“) beurteilst du im Kontext. Die getrennte HTML-Analyse bleibt
ein Hilfsmittel und kann die Prüfung beim Veröffentlichen nicht ersetzen.

## Strukturierter Text

- Klartext bleibt wie bisher und interpretiert kein HTML oder Bild-Markup. Wähle
  „Strukturierter Text“, wenn Überschriften, Links und Bilder benötigt werden.
- Der Titel des Beitrags ist H1. Im Text beginnen die Abschnitte mit
  `# Überschrift` (H2). `## Unterabschnitt` ist H3, `### Detail` H4.
- Gib das Ziel des Links an: `[Wegbeschreibung zur Werkstatt](https://beispiel.de/anfahrt)`.
- Informative Bilder stehen allein in einer Zeile, z. B.
  `![Karte mit dem Zugang vom Parkplatz](assets/images/zugang.png)`.
  Eine leere oder unsichtbare Beschreibung verhindert die Veröffentlichung.
- Zierbilder müssen ausdrücklich dekorativ sein:
  `!{decorative}(assets/images/trennlinie.png)`. Die Ausgabe erhält `alt=""`.
  Informationen oder Funktionen im Bild machen es nicht dekorativ.
- Keine externen Bildquellen, kein HTML und keine Uploadfunktion. Die verantwortliche
  Person stellt freigegebene Rasterbilder im Ordner `public/assets/images/` bereit
  (PNG, JPEG, GIF, WebP oder AVIF; Buchstaben, Ziffern, Bindestrich und Unterstrich
  im Namen). Dateien in diesem Ordner sind öffentlich, auch wenn der Beitrag
  Entwurf ist. Prüfe Rechte und Dateiinhalte vorher und verwende dort nichts Privates.

## Was trotzdem manuell geprüft werden muss

Gehe die öffentliche Ansicht mit Tab und Umschalt+Tab durch, prüfe Reihenfolge
und sichtbaren Tastaturfokus. Prüfe auch das Layout auf schmalem Bildschirm
und ob Alt-Texte die wesentliche Bildinformation vermitteln. Die manuelle
Prüfliste ist eine Orientierung, kein gespeichertes Freigabeprotokoll. Weder
der automatische Check noch die Vorschau bestätigen WCAG-Konformität.
