# Gemeinsame Artikelvorlage – Historische Dokumentation

Klassische Beiträge und strukturierte Detailtexte nutzen dieselbe ruhige Lesedarstellung. Spezielle Funktionsseiten und der Bibliotheks-Kapitelmodus bleiben eigenständig. Die Darstellung liest ausschließlich die vom CMS übergebene öffentliche Fassung (bzw. die ausdrücklich geschützte Entwurfsvorschau). Sie ändert keine Inhalte, Medienfreigaben, Rechte, IDs, Adressen oder Datenbanken.

## Redaktion

- Titel und Kurzbeschreibung erscheinen am Anfang, danach Text und bei vorhandener, freigegebener führender Aufnahme das Titelbild mit Originalbildnachweis. Ein dekoratives, fehlendes oder zurückgehaltenes Bild wird nicht zum Titelbild befördert. Das Bild bleibt vollständig sichtbar; keine automatische historische Bildbeschneidung.
- Ab zwei Überschriften entsteht automatisch ein einklappbares Inhaltsverzeichnis mit unveränderten Sprungmarken. Mobile Leser können es öffnen; Desktop-Leser sehen die schmale, mitlaufende Navigation in ausreichend breiten Ansichten.
- Der Lesebereich respektiert die Farb- und Schriftwahl des Designs. Der Footer bleibt bei Artikeln im Dokumentfluss, damit er keine Textzeilen überdeckt. Alle Inhalte bleiben ohne JavaScript erreichbar.
- Bestehende Chronologiebeziehungen werden als lineare Liste gezeigt; die ersten sechs Stationen sind offen, weitere Stationen und undatierte verknüpfte Inhalte bleiben über native Aufklappfelder zugänglich. Nur exakt belegte vollständige Daten erhalten die deutsche Anzeige TT.MM.JJJJ; Jahre und Zeiträume bleiben in ihrer Genauigkeit erhalten.
- Verwandte Inhalte dürfen ausschließlich bereits veröffentlichte Datensätze und verfügbare, freigegebene Vorschaubilder verwenden. Fehlende Bilder werden durch geeignete neutrale Platzhalter ersetzt. Quellenhinweise werden nicht automatisch einer Aussage zugeordnet; diese Zuordnung ist redaktionelle Arbeit.

## Personenkarte und Quellenhinweis einfügen

Im klassischen Editor **Bausteine und Medien** bzw. im strukturierten Editor **Historische Personen und Quellen**. Die beiden Formulare fügen Daten in den gewöhnlichen Text ein und speichern oder veröffentlichen nichts selbst. Der Text muss im strukturierten Format gerendert werden (im neutralen Core bei strukturierten Referenzen, in Installationen mit eigener expliziter Format-Policy entsprechend dieser).

Alternativ jeweils auf einer eigenen Zeile im strukturierten Text:

```text
:::block person {"name":"Name","lebensdaten":"Lebensdaten oder unbekannt","text":"Kurze quellenbelegte Biografie","quelle":"Autor, Werk, Seite, Archivsignatur"}
:::block source-note {"beleg":"Autor, Werk, Seitenzahl","hinweis":"Was genau ist belegt? Welche Datierung ist unsicher?"}
```

Eine Personenkarte ist kein automatisch erzeugter Stammbaum: Verwandtschaft muss aus ausdrücklich belegten Beziehungen stammen. Die Quellenhinweise können ausdrücklich eine ungeklärte Datierung oder eine Überlieferung benennen. Bildnachweise werden weiter in der Medienbibliothek gepflegt; die Angabe der Herkunft ist keine Nutzungsfreigabe. Keine automatischen Quellenangaben oder KI-generierten Porträts.

## Abnahme und Rollout

Die Artikelmodule `app/article-presentation.php`, `public/assets/article-presentation.css`, `public/assets/article-presentation.js` und `app/views/admin-reading-blocks.php` sind portabel. Installation nur als gemeinsames, getestetes Programmpaket; keine Kopie von var/, Zugangsdaten oder Datenbank. Die tatsächliche Inhaltsredaktion, insbesondere Bildrechte und historische Personendaten, bleibt separat. Die zentralen Veröffentlichungs- und Rechteprüfungen bleiben unangetastet.
