# Website-Bestandsvergleich (P0.2)

Ein rein lesender, sitegebundener Fingerabdruckvergleich im Admin unter **Website-Diagnose → Bestandsvergleich**. Die beiden Installationen benötigen keinen direkten Netzwerkzugang zueinander. Erst ein Inventar herunterladen, dann auf der anderen Installation mit dem dort frisch ermittelten Bestand vergleichen. Die Richtung lässt sich beliebig wechseln. Inhalte werden dabei weder gespeichert noch veröffentlicht oder gelöscht; kein Datenbanktausch.

## Umfang

- **Öffentlich gelistete Inhalte:** stabile ID, öffentlich sichtbarer Titel/Adresse, je ein SHA-256 für eigentlichen Text und Route, öffentliche Felder/Chronik/effektive Layouts, gelistete Themen, geprüfte Quellen/Elternbeziehungen und öffentliche Übersetzungszuordnung, geordnete freigegebene Medienverwendungen, sowie tatsächliche veröffentlichte Fassung/Zeitstempel. Gleichheit der Darstellung/öffentlichen Projektion wird getrennt von abweichender Versionsidentität ausgewiesen; ungültige oder mehrdeutige Adressen werden sichtbar.
- **Verwendete freigegebene Mediendateien:** Foto-/Datei-ID, öffentliche Bezeichnung, Kataloghash aus deklariertem Dateihash, Größe, Lizenz, Urheber und öffentlichen Metadaten. Rechteprüfung, Upload-Herkunft und ggf. Rechtekette einer Bildbearbeitung werden wie im öffentlichen Renderer erneut geprüft. Nicht gelistete oder gesperrte Daten werden nicht exportiert.
- **Weiterleitungen:** IDs, Importidentitäts- und Zuordnungshash, sowie Zielstatus (aktiv, offen, mehrdeutig oder Ziel nicht veröffentlicht). Keine historische Quelle, Rohadresse oder Ziel-ID über die Paketdatei mitgeben. Alte Adressen werden nicht geändert.
- **Programm:** deklarierter Commit-Pin und Hash des dazu konsistenten installierten Programmanifests, getrennt vom Inhalt. Eine gleiche Manifestangabe ist kein Dateiintegritätsnachweis. Dafür gibt es den bestehenden Hosting-/Release-Check.

Nicht umfasst: unveröffentlichte/ungelistete Inhalte, interne Arbeitsfassungen und Beziehungen, persönliche Daten, Konten, OAuth/MCP-Zustand, private Recherche, E-Mails, nicht verwendete/gesperrte Medien, nichtöffentliche Rechtekorrespondenz, Theme-/Site-Konfigurationen, beliebige Projektdateien und vollständige Sicherungen. Für deren Abgleich werden eigene, ausdrücklich private und gesicherte Verfahren benötigt. Es gibt keine automatische Veröffentlichung oder Rücknahme.

## Prüftiefe

- **Schnell (Standard):** öffentlich nutzbaren Katalog und vorhandene Dateigröße prüfen. Gleiche Kataloghashes werden bei nicht beidseitig geprüften Bytes als „Dateibytes nicht beidseitig geprüft“ ausgewiesen, nicht als identische Datei.
- **Zusätzliche Dateihashes:** tatsächliche Datei im aufgelösten geschützten Instanzpfad nur nach aktueller Rechteprüfung in begrenzten Blöcken lesen. Tatsächlichen SHA-256 mit deklariertem Katalogchecksum vergleichen. Fehlende Dateien, abweichende Größe, falscher Hash, inkonsistente Katalogdaten oder Änderung während der Prüfung werden einzeln kenntlich gemacht. Dateiinhalt selbst wird niemals ausgegeben. Standard-Webbudget 256 MiB/20 Sekunden für das Lesen; über Budget liegende Dateien bleiben ausdrücklich ungeprüft. Der gesamte Seitenbestand bleibt inventarisiert, auch wenn nicht alle Dateihashes gerechnet werden konnten.

Eine größere Installation kann das Inventar auf einem vertrauenswürdigen Betreiberrechner direkt in eine private Datei schreiben (bis 8 GiB und 300 Sekunden Dateiprüfbudget, weiterhin begrenzt):

```sh
php core/bin/export-sync-inventory.php --deep > /privat/website-inventar.json
```

Der Befehl ohne Schalter erstellt das schnelle Inventar. Beide Aufrufe sind CLI-only, keine öffentliche Downloadroute. Die JSON-Datei enthält nur öffentliche Bezeichnungen, IDs und Fingerabdrücke; sie ist dennoch ein interner Prüfbeleg, keine öffentliche Liste der CMS-Datenbank. Ein Selbsthash schützt vor zufälliger Veränderung, keine Authentizitätssignatur fremder Inventare. Nur Dateien bekannter eigener Installationen vergleichen.

## Bedienung und Gültigkeit

Bestände derselben Site-ID und derselben Prüfschema-Version werden verglichen. Getrennte Kategorien **gleich**, **nur Fassung abweichend**, **inhaltlich unterschiedlich**, **nur hier**, **nur andere Instanz**, **Dateibytes nicht beidseitig geprüft**, **Prüfung nötig**. Der Admin zeigt Summen und die ersten 100 Befunde je Gruppe; vollständiger Vergleich als JSON herunterladbar. Öffentliche Inhalte der lokalen Instanz können im Editor geöffnet, bekannte Altadressen direkt im gezielten Abgleich geprüft werden. Keine Übernahme über das Inventar selbst. Verwendung des [gezielten Inhaltsabgleichs](targeted-content-sync.md) nach Prüfung.

Der Export nutzt eine Lesetransaktion für den DB-Bestand; Mediendateien können während einer lang laufenden Prüfung separat geändert werden, weshalb der tatsächliche Dateistand vor/nach der Prüfung kontrolliert wird. Die Zeitschnitte werden angezeigt; bei wesentlichen Änderungen zwischen ihnen neuen Export erzeugen. Das Inventar muss dieselbe Site-ID haben; maximal 5.000 gelistete Inhalte, 10.000 verwendete Mediendateien und 10.000 Redirects, JSON bis 8 MiB. Bei größerem oder inkonsistentem Bestand keine scheinbar vollständige Teilliste ausgeben.

## Nachweis

```sh
python3 tests/sync-inventory.py
```

Zwei getrennte synthetische CMS-Installationen über echte HTTP-Endpunkte, CLI und tatsächliche Testbilddateien: unterschiedliche Inhalte, semantisch gleiche Texte mit unterschiedlichen Fassungen, private/ungelistete Daten ausgeschlossen, geänderte öffentliche Beziehungen, entfallene Freigabe, fehlende Datei und bei identischer Größe manipulierte Bytes, tatsächliche Prüfbudgetüberschreitung, Altadressen, falsche Site, Paketmanipulation, CSRF, unveränderte Datenbanken. Rollen und die Diagnose-Navigation prüfen zusätzlich die vorhandenen Backend-Seitenregister- und Browserregressionen.

Automatische gegenseitig authentifizierte Verbindung, tatsächliche Übernahme strukturierter Felder/Medien samt Freigaben und private Bestandsabnahme bleiben eigene P0.2-Schritte.

**Synthetische Messung (29.12.2026, PHP 8.4/Linux):** 1.200 gelistete Beiträge, 1.600 freigegebene kleine Testbilder: Kataloginventar in 1,103 s (1.008.693 Byte); erneute Dateihash-Prüfung in 1,003 s (1.002.290 Byte), alle 1.600 Dateihashes bestätigt. Die zweite Messung profitiert möglicherweise vom warmen Dateisystem. Keine Messung am produktiven Hosting, keine Aussage zum Durchsatz großer Bild-/Videoarchive.
