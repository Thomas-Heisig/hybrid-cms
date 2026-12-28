# Interaktionsprinzipien im Hybrid CMS

Die einheitlichen Mikrointeraktionen sind bewusst klein, optional und funktionieren auch ohne JavaScript über die existierenden nativen Elemente. Beide neutralen Layouts laden dieselben kleinen Assets. Der Core übernimmt folgende Prinzipien dort, wo sie den Arbeitsfluss tatsächlich verbessern:

1. Erfolgspuls nur bei serverseitig bestätigten Erfolgsmeldungen (Rechner, Plugin, Weiterleitung, Theme), niemals als vorweggenommene Bestätigung oder auf allgemeine Statusmeldungen.
2. Aufklappen am bestehenden Element statt neuer Dialoge: HTML-Details/Übersichten behalten ihre ursprüngliche Position und Semantik.
3. Die beiden bestehenden Sidebar-Symbole wechseln mit einer kurzen Überblendung und minimalem Blur. Das Bedienelement und sein zugänglicher Name bleiben unverändert.
4. Begrenztes elastisches Tastgefühl nur bei den ausdrücklich markierten, harmlosen Menü-/Suchdisclosure-Schaltern. Kein Scroll-Sprung, kein erzwungenes oder manipuliertes Scrollverhalten.
5. Mask Reveal nur beim bewusst geöffneten Disclosure; keine Wartezeit oder animierte Seite beim Erstaufruf.
6. Fokus folgt der bewusst geöffneten Suche; Escape schließt sie und stellt Fokus ohne Scrollsprung wieder her. Bestehende Admin-Tastaturnavigation bleibt erhalten.
7. Häufige Aktionen behalten ihre bestehenden primären Positionen und stärkere Schrift; keine überraschende Sortierung.
8. Fitts: wichtige Touch-Ziele mindestens 44 px hoch, kleine ikonische Schalter auch mindestens 44 px breit (nur bei grobem Zeiger).
9. Hick: bestehende Details, Tabs, Menü- und Suchdisclosures geben schrittweise Optionen frei; alle Inhalte bleiben erreichbar, ohne neue konkurrierende Menüs.
10. Doherty: bei tatsächlicher Suchabgabe sofort ehrliche Statusmeldung und aria-busy; der Request wird weder aufgehalten noch künstlich verzögert, Rücknavigation setzt Zustand zurück.

Die Betriebssystem-Einstellung `prefers-reduced-motion: reduce` deaktiviert Bewegung und Blur; die Benutzerfunktion, textliche Rückmeldung, Touch-Ziele und Fokusnavigation bleiben erhalten. Keine Animation ist für Bedienbarkeit erforderlich. Zusätzliche separate Theme-/Expertenoptionen sind hierfür nicht nötig: Systemseitige Bewegungspräferenz gilt einheitlich in allen Themes.

Tests: `node tests/ux-interactions.cjs` (kein Autofokus auf Erstladung, bewusster Fokus, Escape, kein vorzeitiger Erfolg, echte Suchabgabe, Zurücksetzung, reduzierte Bewegung und 44px-Ziele) und `php tests/split-runtime.php`.