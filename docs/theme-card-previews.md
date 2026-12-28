# Theme-Kartenvorschaubilder

Die Dateien `public/assets/theme-<theme-id>-preview.png` sind tatsächliche Browseraufnahmen der neutralen CMS-Musterwebsite **Musterwelt** in 1200 × 780 Pixeln. Sie enthalten keine Inhalte, Medien, Identitäten oder Konfigurationen einer realen Zielwebsite. Die schematischen Musterillustrationen werden ausschließlich im isolierten Fixture durch GD erzeugt. Alle Karten verwenden eine echte Theme-Engine und dieselben neutralen Beispielinhalte; die Galerie ist keine nachgezeichnete Designstudie.

Alle acht Laufzeit-Themes werden gerendert, einschließlich des Nordlicht-Bestandsaliases, auch wenn dieser nicht mehr auswählbar ist. Bei neuen Themes werden die Abbildungen über den installierten Theme-Katalog gefunden.

## Neu erzeugen (Entwicklung)

PHP mit PDO/SQLite und GD, Node.js mit WebSocket sowie ein Chromium-/Chrome-/Edge-Browser sind erforderlich. Auf Wunsch den Browserpfad über `CMS_TEST_CHROME` setzen. In einem separaten, explizit gewählten Ausgabeordner starten:

```
php tests/theme-card-previews.php <bestehender-Ausgabeordner>
```

Das Skript legt eine neue nur temporäre CMS-Instanz an, erzeugt synthetische Inhalte und Medien, startet einen lokalen PHP-Server und öffnet ein unsichtbares, eigenes Browserprofil. Es ändert ausschließlich die Auswahl der temporären Instanz, rendert jeweils die echte öffentliche Startseite mit dem betreffenden Theme, deaktiviert Bewegungsanimationen für stabile Aufnahmen und prüft tatsächliche Theme-Klasse, neutralen Seitentitel, sichtbare geladene Bilder und PNG-Abmessungen. Die fertigen PNGs erst nach Sichtprüfung in die jeweilige Core-Asset-Struktur übernehmen. Eine gesonderte reale Live-Vorschau bleibt weiterhin verfügbar; die Kartenscreenshots zeigen lediglich die neutrale Beispielseite.