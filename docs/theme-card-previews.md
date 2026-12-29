# Theme-Kartenvorschaubilder

Die Dateien `public/assets/theme-<theme-id>-preview.png` sind tatsächliche Browseraufnahmen der neutralen CMS-Musterwebsite **Musterwelt** in 1200 × 780 Pixeln. Sie enthalten keine Inhalte, Medien, Identitäten oder Konfigurationen einer realen Zielwebsite. Die schematischen Musterillustrationen werden ausschließlich im isolierten Fixture durch GD erzeugt. Alle Karten verwenden eine echte Theme-Engine und dieselben neutralen Beispielinhalte; die Galerie ist keine nachgezeichnete Designstudie.

Alle neun Laufzeit-Themes werden gerendert, einschließlich des Nordlicht-Bestandsaliases, auch wenn dieser nicht mehr auswählbar ist. Bei neuen Themes werden die Abbildungen über den installierten Theme-Katalog gefunden.

## Neu erzeugen (Entwicklung)

PHP mit PDO/SQLite und GD, Node.js mit WebSocket sowie ein Chromium-/Chrome-/Edge-Browser sind erforderlich. Auf Wunsch den Browserpfad über `CMS_TEST_CHROME` setzen. In einem separaten, explizit gewählten Ausgabeordner starten:

```
php tests/theme-card-previews.php <bestehender-Ausgabeordner>
```

Das Skript legt eine neue nur temporäre CMS-Instanz an, erzeugt synthetische Inhalte und Medien, startet einen lokalen PHP-Server und öffnet ein unsichtbares, eigenes Browserprofil. Es ändert ausschließlich die Auswahl der temporären Instanz, rendert jeweils die echte öffentliche Startseite mit dem betreffenden Theme, deaktiviert Bewegungsanimationen für stabile Aufnahmen und prüft tatsächliche Theme-Klasse, neutralen Seitentitel, sichtbare geladene Bilder und PNG-Abmessungen. Die fertigen PNGs erst nach Sichtprüfung in die jeweilige Core-Asset-Struktur übernehmen. Eine gesonderte reale Live-Vorschau bleibt weiterhin verfügbar; die Kartenscreenshots zeigen lediglich die neutrale Beispielseite.
Automatische Systemlinks werden ausschließlich für tatsächlich veröffentlichte, gelistete Inhaltstypen, verfügbare Funktionen bzw. ausdrücklich konfigurierte Navigation dargestellt. Sagen und Märchen werden von sonstigen Beiträgen unterschieden. Ohne veröffentlichte Inhalte und ohne bewusst gesetzte Navigation wird kein leerer Quicklink-Balken erzeugt. Die neutrale Musterwelt enthält bewusst keine Sagen. Der Browser prüft daher in allen neun Themes auch bei 390 CSS-Pixeln, dass nur sachlich passende Systemlinks und keine ungenutzten Sagen-, Orts-, Chronik- oder Personenverzeichnisse angezeigt werden, keine ausgeblendeten Ziele im Tab-Verlauf liegen und die Seite nicht horizontal überläuft. Eine weitere Browserprüfung rendert jedes Theme ohne veröffentlichte Inhalte und ohne konfigurierte Navigation. Direkt aufrufbare Übersichten bleiben unabhängig von der Navigation erhalten.
