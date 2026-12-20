# Freigabecheck verwenden

Der Freigabecheck ist in die angemeldete Redaktion unter `public/admin.php` eingebaut. Melde dich an und prüfe unter **„Freigabecheck: Barrierefreiheit & Vorschau“** den HTML-Ausschnitt. Er ist mit der zuletzt gespeicherten Fassung vorbefüllt; berücksichtige ungespeicherte Änderungen im Ausschnitt selbst. Wähle **„Prüfen und Vorschau anzeigen“**. Der Ausschnitt wird nicht gespeichert.

Die Prüfung meldet Überschriften mit fehlender oder übersprungener Ebene, nicht aussagekräftige Linktexte sowie Bildklassifikation und Alt-Text-Status. Für die redaktionelle Einordnung kann ein Bild mit `data-a11y-purpose="informative"` oder `data-a11y-purpose="decorative"` markiert werden. Ohne diese Angabe leitet der Check die Einordnung vorsichtig aus dem Alt-Text beziehungsweise `role="presentation"` ab. Unklare Bilder erfordern eine Entscheidung durch eine Person.

Die Vorschau lässt aktive Elemente und externe Bildquellen absichtlich nicht laden. Sie zeigt stattdessen sichere Bild-Platzhalter mit Klassifikation und Alt-Text-Status. Die drei manuellen Checkboxen werden nicht gespeichert; markiere sie nur nach dem jeweiligen Tastatur-, Fokus- oder Mobiltest.

Automatische Prüfungen erkennen nur ausgewählte, maschinenlesbare Hinweise. Sie beurteilen weder die inhaltliche Qualität eines Alt-Texts noch die vollständige Barrierefreiheit einer Seite. Verwende deshalb zusätzlich die [Freigabecheckliste](freigabecheck.md), führe die manuellen Tests aus und formuliere konkrete Hinweise statt einer pauschalen Konformitätsaussage.
