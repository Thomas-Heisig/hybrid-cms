# Erweiterungspunkt für CMS-Funktionsseiten

Ein installierter, vertrauenswürdiger Site-Adapter (`app/site-theme.php`) kann öffentliche Funktionsübersichten an normale CMS-Seiten binden. Keine weitere Inhaltsdatenbank ist nötig: Die Einleitung wird aus dem öffentlichen CMS-Projektionsmodell gelesen. Der Kern bleibt unabhängig von installierten Projekt- oder Seitennamen.

Optionale Adapterfunktionen:

- `hybridCmsSiteGuardPublicRoute(): void` wird bei öffentlichen Headern (nicht Admin-Headern) aufgerufen. Der Adapter entscheidet ausschließlich über zuvor registrierte Übersichts-Routen. Er darf vor der eigentlichen Verarbeitung einen sicheren 404-/410-Status mit neutraler Erklärung ausgeben und beenden. Ohne Hook bleibt das alte Verhalten unverändert. Kein Nutzerpfad darf als PHP-Datei oder Callable ausgeführt werden.
- `hybridCmsSitePublicRouteIntro(StarterStorage $store): ?array` liefert die **öffentliche**, bereits freigegebene Projektion der gewünschten CMS-Seite (title, excerpt, body, body_format) für die aktuell angeforderte Funktionsübersicht, sonst null. Der Kern rendert den Titel und Inhalt über die normalen Text-/Blockrenderer, nicht über Roh-HTML/PHP. Auf Startseite, Entwurfsvorschau und Inhaltsdetail arbeitet der jeweilige Originalrenderer unverändert weiter. Der Adapter prüft URL und Status und darf niemals einen Editor- oder Arbeitsentwurfs-Datensatz liefern.
- `hybridCmsSitePublicRouteHrefVisible(string $href, StarterStorage $store): bool` kann eine ausgeblendete Übersichtsseite im Brotkrumenpfad als bloßen Text markieren. Menü-, Sitemap- und andere projektspezifische Linkprojektionen sollen dieselbe Adapterentscheidung verwenden.

Nicht gebundene Seiten behalten ihre bestehende Veröffentlichung. Diese API erfindet keine zusätzlichen Inhalte und installiert keine Plugins. Die Konfigurations-/Redaktionsoberfläche für Routen verbleibt im jeweiligen Adapter. Bereits vorhandene explizite Brotkrumen bleiben erhalten; Ansichten ohne Pfad erhalten einen einfachen öffentlich sichtbaren Rückfall auf Startseite/aktuelle Seite. Startseite und Vorschau bekommen keinen künstlichen Pfad.
