# Native Medien-Textspuren (WebVTT)

Im Editor einer bestehenden Inhaltsfassung führt „Untertitel und Medien-Textspuren bearbeiten“ zur geschützten Admin-Seite. Zunächst muss eine Audio- oder Videodatei in der Medienbibliothek freigegeben und dieser Inhaltsfassung zugeordnet sein. Admin wählt die konkrete Datei, Art (Untertitel mit Sprecher-/Geräuschangaben, Übersetzung oder zeitliche visuelle Beschreibung), Sprache, Bezeichnung, öffentlichen Herkunfts-/Rechtenachweis und bestätigt ausdrücklich die geprüfte Berechtigung. WebVTT als UTF-8-Klartext eingeben, z. B.:

```vtt
WEBVTT

00:00:00.000 --> 00:00:05.000
[Sprecher] Beispieltext.

00:00:05.000 --> 00:00:08.500
[Geräusch] Tür fällt zu.
```

Unterstützt: UTF-8 (optional BOM), LF/CRLF, optionale einfache Cue-IDs, Zeitstempel im Format HH:MM:SS.mmm oder MM:SS.mmm. Nicht unterstützt: STYLE/REGION/NOTE-Regieblöcke, Formatierungs-Tags, Cue-Positionierungsattribute oder externe Quellen-URLs als Spur. Das ist eine bewusst eingeschränkte interoperable Klartext-Untermenge. Pro Spur max. 128 KiB und 2.000 Cues, pro Inhalt max. 8 Spuren und 512 KiB Text. Ein ungültiger Text bleibt zur Korrektur kopierbar, wird jedoch nicht gespeichert.

Speichern erzeugt eine normale neue Inhalts-Entwurfsfassung; die alte Publikation bleibt unverändert. Veröffentlichung und Wiederherstellung erfolgen wie beim übrigen Inhalt. Dieselbe Datei/Art/Sprache ersetzt die bisherige Spur in der neuen Fassung; Entfernen erzeugt ebenfalls einen Entwurf. Die Texte werden im bereits vorhandenen Inhalts-Metadatenfeld gespeichert, kein neues Datenbankschema, keine zusätzliche Inhaltsablage oder neue Originaldatei. Native HTML `<track>`-Elemente und Klartextalternativen sind auf Inhaltsseiten und Medienbibliothek nutzbar. Die Bibliothek verwendet für den Player die erste öffentliche passende Quellfassung; Textalternativlinks aller beteiligten Quellfassungen bleiben sichtbar.

Die lokal ausgelieferte Route `captions.php` prüft bei jedem Abruf die aktuell gültige veröffentlichte Inhaltsfassung sowie die exakte Medien-/Originaldateikennung und deren Rechtefreigabe. Unveröffentlichte, unberechtigte, zurückgezogene oder entfernte Spuren werden nicht ausgegeben. Kein direkter Dateizugriff, Medienoriginale unverändert, HTTP GET/HEAD, no-store und Content-Type text/vtt; die getrennte HTML-Textalternative ist ohne JavaScript oder Video nutzbar. Rechteentzug des Mediums sperrt auch dessen Spur, ohne Daten löschen zu müssen. Entzug einer Spur allein erfolgt durch die normale Freigabe der Entfernen-Fassung. Ein eigener Browser-Track-Preview vor Freigabe ist noch nicht verfügbar; Admin kann Text und Validierung kontrollieren.

Zeitliche visuelle Beschreibungen sind keine automatisch erzeugte Audiodeskription. Browserunterstützung für `kind=descriptions` und Untertitel bei reinen Audios variiert; die lesbare zeitlich gegliederte Textalternative bleibt erreichbar. Keine automatische Transkription, keine Rekonstruktion historischer Töne oder geschützter Texte, keine pauschale Medienfreigabe. Eine vollwertige Audiodeskriptions-Tonspur und redaktionelle Abdeckung erfordern getrennte geprüfte Aufnahme/Medienfreigabe; keine AA-Zertifizierung behaupten. Statische Export-Abdeckung bleibt gesondert.

Test: `php tests/media-captions.php` in der materialisierten Split-Distribution (bzw. `php split-distribution/tests/media-captions.php` mit materialisiertem Core). Synthetische SQLite-Testdaten: Parser und Begrenzung, Rechtebestätigung, Admin-Rolle, Versionskonflikt, exakte Verknüpfung, Draft/Publish/Entfernen, native Track- und Textalternative, Rechteentzug, Datenbankintegrität sowie tatsächliche localhost HTTP-GET/HEAD/VTT, HTML und POST 405; fremder Inhalt oder entzogene Rechte liefern 404. Keine echten Medien oder Nutzerdaten.
