# CMS-08 · Öffentlicher Katalog

Der PHP-Katalog verwendet strukturierte Inhalte, ihre veröffentlichten Fassungen und Themenbeziehungen. Eine Datenbankmigration ist nicht nötig; ältere Fassungen ohne Kartenfelder bleiben verwendbar.

1. In der Redaktion einen strukturierten Datensatz bearbeiten und bei Bedarf ein **Kartenbild** und ein **Kartenziel** eintragen. Das Bild ist dekorativ und wird mit leerem Alt-Text ausgegeben. Erlaubt sind lokale Rasterbilder wie `assets/images/beispiel.jpg`; der Titel und Kurztext müssen die Karte ohne Bild verständlich machen.
2. Als Kartenziel entweder einen internen strukturierten Slug oder eine vollständige HTTP- bzw. HTTPS-Adresse angeben. Ohne Ziel öffnet die Karte ihre eigene Detailseite. Externe Links sind gekennzeichnet.
3. Den Arbeitsentwurf speichern und ausdrücklich veröffentlichen. Die öffentliche Karte verwendet nur die veröffentlichte Fassung; ein späterer Entwurf bleibt unsichtbar.
4. Öffentlich `structured.php` öffnen und Typ und/oder veröffentlichtes Thema auswählen. Beide Filter lassen sich kombinieren; Trefferzahl und Leerzustand beziehen sich auf die Schnittmenge. Mit **Alle anzeigen** bzw. **Alle Themen** kann der jeweilige Filter zurückgesetzt werden.

Die Bilddatei muss separat im öffentlichen Ordner bereitgestellt werden. Ihr Pfad wird erst mit der zugehörigen Fassung angezeigt, die Datei selbst ist aber unabhängig davon direkt öffentlich abrufbar. Für vertrauliche Entwurfsdateien ist eine spätere Medienverwaltung erforderlich. Die [statische Lese-Demo](https://thomas-heisig.github.io/hybrid-cms/inhalte.html) bietet weiterhin nur den Typfilter. Klassische Beiträge und Seiten sind nicht Teil des Katalogs.
