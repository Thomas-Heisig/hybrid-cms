# Einheitliche redaktionelle Karten

Die gemeinsame Bildauflösung unterscheidet „kein Bild hinterlegt“ von einem ausdrücklich verknüpften, aber nicht öffentlich verfügbaren Bild. Ein nicht freigegebenes explizites Bild wird nie durch ein anderes Foto verdeckt. Semantische informative Bildblöcke sind Kandidaten; dekorative Bildblöcke und beliebige Links aus Fließtext sind keine Cover.

Die neutrale Darstellung verwendet die veröffentlichten Medienvarianten und die einmalige Urheber-/Lizenzangabe. Themenillustration und Bild aus verknüpftem Beitrag sind als solche gekennzeichnet und kein historischer Beleg. Das Standort-Rendering darf ausschließlich die vorhandenen, veröffentlichten redaktionellen Relationen auswerten. Titelähnlichkeit ist keine Zuordnungsgrundlage. Ein Bild lässt sich später im CMS freigeben, ohne Karteninhalte zu kopieren.

Redaktionelle Inhalte, Medienzustände, Datenbank und Konfiguration bleiben unverändert. `php tests/content-card.php` prüft die gemeinsame Regel, inklusive nicht verfügbarer und dekorativer Bilder. Standorttests prüfen Sichtbarkeit und Widerruf in der tatsächlichen Medienbibliothek.

Wenn die Medien-Metadaten ausdrücklich zugleich „Fotograf nicht ausgewiesen“ und „Lizenz im Original nicht ausgewiesen“ enthalten, zeigt die Kartenansicht das Bild nicht erneut. Die automatische Auswahl überspringt dieses Bild und bevorzugt den nächsten geeigneten informativen Bildblock; fehlt dieser, bleibt ein neutraler Rechte-Platzhalter sichtbar. Bestehende redaktionelle Bildverwendungen und Medien-Freigaben werden dabei nicht verändert.
