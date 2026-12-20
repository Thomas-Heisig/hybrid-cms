# CMS-02 · Barrierefreiheitscheck verwenden

Der CMS-02-Freigabecheck ist in die angemeldete Redaktion integriert.

## Schnellstart

1. Einen Entwurf unter `public/admin.php` öffnen.
2. Das Format **Strukturierter Text** wählen.
3. Mit **Aktuelle Eingaben prüfen, ohne zu speichern** die Eingabe prüfen.
4. Die gemeldeten Fehler korrigieren.
5. Die [manuelle Checkliste](../../help/freigabecheck.md) bearbeiten.
6. Erst danach **Veröffentlicht** wählen und speichern.

## Bildsyntax

- Informativ: `![Karte mit dem Zugang vom Parkplatz](assets/images/zugang.png)`
- Dekorativ: `!{decorative}(assets/images/trennlinie.png)`

Informative Bilder müssen eine inhaltlich passende Beschreibung erhalten. Eine leere oder fehlende Beschreibung blockiert die Veröffentlichung.

Externe Bildquellen und HTML-Bildmarkups werden nicht als freigegebene Bildquelle unterstützt. Bilder müssen als lokale Dateien unter `public/assets/images/` bereitgestellt werden.

## Grenzen

Der Check prüft ausgewählte maschinenlesbare Hinweise. Er bestätigt keine WCAG-Konformität und ersetzt weder eine Prüfung des Tastaturpfads noch die Beurteilung von Bildinformationen und Linkzielen.

Weitere technische Angaben stehen in der [CMS-02-Spezifikation](cms-02-freigabe-im-editor.md).
