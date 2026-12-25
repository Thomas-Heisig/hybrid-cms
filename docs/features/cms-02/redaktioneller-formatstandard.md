# Einheitliche Formatierung redaktioneller Texte

Die native CMS-Datenbank bleibt die einzige Quelle. Klassische Beiträge und strukturierte Kapitel werden mit denselben sicheren Dokumentbausteinen ausgegeben, sofern für den Inhalt die strukturierte Textdarstellung gewählt ist. Die Korrektur erfordert keinen Datenimport und verändert weder bestehende Fassungen noch Medienfreigaben.

- Überschriften: `#` bis `######`, mit dem Seitentitel als H1. Für neu geschriebene Texte mit `#` beginnen und Ebenen in Reihenfolge verwenden. Alte übertiefe Überschriften werden nachvollziehbar eingeordnet; bestehende `abschnitt-N`-Sprungmarken bleiben erhalten. Zusätzliche historische Überschriften haben eigene `unterabschnitt-N`-Anker.
- `*kursiv*` und `**fett**`; Gendersterne innerhalb von Wörtern bleiben Text. Quellcode und Roh-HTML bleiben escaped.
- Durch Leerzeilen getrennte gleichartige Listenpunkte bilden eine zusammenhängende Liste, sodass Quellen nicht jeweils erneut bei 1 beginnen.
- Interne Links können auf feste öffentliche CMS-Routen und Sprungmarken verweisen: `[Chronologie](structured.php?slug=ereignis)`, `[Themen](topics.php?slug=geschichte)`, `[Abschnitt](#abschnitt-1)`. Keine relative Administration, unsichere URL-Schemata oder Pfadtraversierung. Erreichbarkeit und Publikationsstatus werden weiterhin von der Zielseite bzw. Linkprüfung bestimmt.
- Medienrechte, Quellennachweise, Status, IDs und historische Versionen werden nicht verändert. Bilder mit fehlenden Rechten bleiben zurückgehalten.
- Für lange Beiträge: Einstieg, thematisch klare Zwischenüberschriften, zeitliche Einordnung, überprüfbare Fakten, separat markierte Überlieferung, Quellen, verknüpfte Inhalte. Die Struktur soll den Text unterstützen, nicht in jedem Beitrag identische leere Rubriken erzwingen.

Die Regressionen sind in `tests/accessibility_release_check.php` abgedeckt und werden in der PHP-CI ausgeführt.
