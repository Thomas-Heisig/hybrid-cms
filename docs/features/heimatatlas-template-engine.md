# Heimatatlas 1.1 · Gestaltung und Zeitreise

Heimatatlas ist ein PHP-Renderer mit eigenem responsivem Theme-Paket, nicht bloß ein Farbprofil. Die vorhandene CMS-Inhaltsbasis bleibt allein maßgeblich; die Gestaltung speichert keine Kopien von Beiträgen oder Ereignissen.

## Bedienung

- **Gestaltung → Heimatatlas:** Titel, Einleitung, Logo, Bühnenbild, Regionen und Farben lassen sich einstellen. Vorhandene individuelle Farb-, Schrift- und Experteneinstellungen bleiben erhalten. Für die grüne Papier-Optik der Referenz in der Gestaltung nur Akzentfarbe auf #21472d und Seitenhintergrund auf #f5f0e7 setzen; nicht sämtliche Website-Overrides zurücksetzen, wenn die projektspezifischen Bilder und Texte beibehalten werden sollen.
- **Regionen → Zeitreise:** Bis zu drei Slugs veröffentlichter, historisch datierter Chronikeinträge mit Komma trennen. Nur vorhandene öffentlich sichtbare Ereignisse werden als direkte Links dargestellt. Ohne passende Auswahl werden verfügbare Jahreswerte aus der Chronologie angeboten. Unbekannte oder nicht veröffentlichte Ereignisse erzeugen keine künstlichen Datenpunkte.
- **Website-Bausteine → Navigation:** Ein Eintrag mit einem übergeordneten Ziel wird als Untermenü geführt. Das Ziel muss eindeutig unter den Hauptmenüeinträgen stehen; keine Verschachtelung oder Kreisbeziehung. Das Hauptziel bleibt selbst erreichbar. Ohne verfügbaren Elternlink bleibt ein sichtbares Kind direkt erreichbar; nicht veröffentlichte Ziele werden nicht verlinkt.
- **Website-Bausteine → Fußzeile:** Rechtstexte, Redaktion, Kontakt und weitere öffentlich erreichbare Inhalte hier pflegen. Die Suche wird beim Heimatatlas als eigenständige Suchfunktion angezeigt, wenn ein entsprechender Hauptmenü-Link konfiguriert ist.
- **Zeitreise:** Die Übersicht zeigt ausschließlich veröffentlichte Chronikeinträge, mit Datum auf-/absteigend, Suchbegriff, Themen- und Jahresfilter. Jahrhundert-, Jahreszeit- und Jahresbereichsangaben bleiben im Original erhalten und werden für Jahresfilter ausgewertet. Fehlende Datierungen stehen am Ende. 24 Ergebnisse pro Seite. Die ältere Adresse `chronologie.php` führt kontrolliert zur neuen Übersicht.
- **Quellen und Sammlungen:** Eigene Übersichten greifen auf die jeweiligen CMS-Inhaltstypen zu. Beitragsdetails zeigen die passenden öffentlichen Themen und weitere Inhalte; Quellenverweise werden nur nach Veröffentlichung und dokumentierter Prüfung angezeigt.

## Gestaltung und Medien

Design-Illustrationen werden aus freigegebenen Website-Gestaltungsdateien geladen und als Illustration gekennzeichnet. Bei einem zugeordneten realen veröffentlichten Bild werden Titel, Urheber und Lizenz aus der öffentlichen Medienverwendung angezeigt. Das Design lädt keine ungeprüften Medien als Hintergrundbilder. Die mobile Hauptnavigation nutzt native aufklappbare Menüs und einen eigenen Sucheinstieg; der Desktop-Kopf nutzt das gleiche CMS-Menü.

## Technische Prüfung

`php tests/atlas-theme.php` prüft auf einer isolierten SQLite-Testinstanz den echten HTML-/HTTP-Weg einschließlich Publikationsgrenzen, Menüs, Zeitpunkten, Jahresfiltern, Seitenwechsel, Quellen und Kompatibilitäts-Weiterleitung. Die Prüfung verändert keine produktiven Daten.
