# Klassische Inhalte mehreren Themen zuordnen

1. **Strukturierte Inhalte** öffnen und Datensätze vom Typ **Thema** anlegen. Ein Thema ist im öffentlichen Themenverzeichnis erst nach seiner eigenen Veröffentlichung sichtbar.
2. Unter **Seiten & Beiträge** die Seite, den Beitrag oder das Projekt öffnen. Im Abschnitt **Themenzuordnung** auf **Themen manuell festlegen** wechseln.
3. Ein **Hauptthema** und bis zu zwölf **weitere Themen** wählen. Das Hauptthema erscheint am Artikel zuerst. Eine Seite mit Nebenthemen ist auch in deren Themenübersichten auffindbar, bleibt aber dieselbe Seite mit derselben Adresse.
4. Als **Entwurf** speichern oder **Veröffentlicht** wählen und speichern. Die Themen der bisherigen veröffentlichten Fassung bleiben bis zur Freigabe unverändert.

Eine leere manuelle Auswahl heißt „bewusst ohne Themen“. **Projektvorgabe verwenden** übernimmt die unveränderte Klassifikation der betreffenden Website. Ohne eigene Vorgabe zeigt das neutrale CMS keine Themen für den Inhalt. Seitenlayout, Inhaltstyp (Seite/Beitrag/Projekt), Text und URL ändern sich durch die Einordnung nicht.

Im Fassungsvergleich steht die Änderung unter **Themenzuordnung**. Eine alte Zuordnung wiederherzustellen bedeutet, die damalige Inhaltsfassung als Entwurf zu übernehmen. Ein zurückgezogenes Thema verschwindet aus der öffentlichen Navigation; die Zuweisung bleibt in der Redaktion erhalten. Wird ein Thema umbenannt oder ändert sich seine Adresse, bleibt die ID-Verknüpfung bestehen.

## Betrieb und Übernahme

Die Zuordnung wird in den vorhandenen Arbeits- und Veröffentlichungsfassungen gespeichert. Es ist keine zusätzliche Datenbankmigration nötig. Ein vollständiger CMS-06-Export enthält beide Stände; ein auf veröffentlichte Inhalte begrenzter Export enthält ausschließlich deren veröffentlichte Fassung. Übernahme eines Vollbackups bewahrt die Thema-IDs. Wenn strukturierte Themen bei einem selektiven Backup ausgelassen werden, erscheinen ihre Links nicht. Ohne vorhandene Zuordnungen bleiben alte Einträge unverändert.

Die PHP-Oberfläche zeigt die Zuordnung; das unveränderte Format der statischen Demo, die REST-Verträge und Suche geben diese neuen Metadaten noch nicht aus. Eine Site kann den eingebauten Redaktionsbaustein mit eigenen Themenslugs und Vorgaben verwenden. Der gemeinsam nutzbare Kern legt keine kundenspezifischen Themen oder Inhalte an.

Abnahme mit dem echten Editor und öffentlichen Routen: `python3 tests/classic-topics.py --backend json` (analog für SQLite und die ausdrücklich freigegebene isolierte MariaDB-Testinstanz).
