# Lesedarstellung für Besucher

Die gemeinsame öffentliche PHP-Oberfläche bietet im Kopfbereich neben der Navigation den aufklappbaren Bereich **Lesedarstellung**. Dort wählen Leser unabhängig voneinander die Schriftgröße (Standard, 125 % oder 150 %) und den Kontrast (Designstandard oder hoher Kontrast). **Zurücksetzen** stellt die in Gestaltung → Themes → Lesedarstellung gewählten Standardwerte des Websitebetreibers wieder her.

- Sichtbarkeit des Schalters, Schriftgröße und Kontrast sind pro Theme konfigurierbar. Ohne Auswahl gelten die Website-Vorgaben; das aktive Theme bleibt unverändert. Auch bei verborgenem Schalter werden bereits gespeicherte Browserpräferenzen berücksichtigt. Die Optionen ändern weder Theme-Konfiguration noch Inhalte oder freigegebene Medien.
- Die Auswahl wird ausschließlich in der lokalen Speicherung des Browsers unter der Site-ID abgelegt (keine Anmeldung, Cookies, Tracking oder Übertragung). Bei blockierter Speicherung gilt sie auf der geöffneten Seite.
- Native Eingabeelemente sind mit Tastatur, Touch und Browser-Zoom nutzbar; der Bereich wird erst bei verfügbarem JavaScript angezeigt. Ohne JavaScript bleiben sämtliche Inhalte und die eigene Browser-Zoomfunktion verfügbar.
- Der hohe Kontrast legt eine helle kontrastreiche Farbpalette über die gemeinsamen Tokens; Originalbilder werden nicht umgefärbt. Die Betriebssystemfunktion für erzwungene Farben und der Druck bleiben eigenständige Darstellungswege.
- Diese Funktion ersetzt keine vollständige WCAG-Abnahme: Gestaltung, Inhaltsqualität, Texte, Medien und alle individuellen Site-Adapter müssen weiterhin geprüft werden. Der statische Export ist hiervon noch nicht abgedeckt.

Der Code befindet sich in der gemeinsamen PHP-Ausgabe (`core/app/split-runtime.php`), in zwei lokal ausgelieferten Assets und den Regressionstests für die unabhängigen Optionen, Rücksetzung, Persistenz, ungültige Werte und blockierte Browserspeicherung.
