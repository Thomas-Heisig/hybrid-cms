# Optionale Git-Redaktion: veröffentlichte Textdaten vergleichen

Die PHP-Redaktion und deren SQLite-Bestand bleiben maßgeblich; die Option ist
standardmäßig ausgeschaltet. Es wird kein GitHub-Konto verbunden, keine
Berechtigung angefordert, kein Checkout oder Branch im Webprozess ausgeführt
und keine Veröffentlichung angestoßen.

Unter **Inhaltspakete importieren → Optionale Git-Redaktion** als Administrator
bei Bedarf die Option einschalten. Dann:

1. Einen aktuell öffentlich **gelisteten** Inhalt suchen und seinen Text
ausdrücklich als JSON herunterladen. Ausgegeben werden nur Titel, Kurztext,
bei portablen Texten auch `body`, sowie neutrale Inhalts-/Fassungsidentität und
SHA-256 der Ausgangsfassung. Keine Medienbinärdaten, Autorenkonten, privaten
Felder, Recherche, E-Mails, Zugangsdaten, Entwürfe, unlisted Inhalte oder
Programmdaten. Texte mit Funktions-/Medienelementen werden nicht als Rohtext
exportiert; dort sind nur Titel und Kurztext portable Felder.
2. Die Datei in einem **ausdrücklich privaten** Git-Redaktionsordner oder Branch
speichern. Nur Werte unter `fields` verändern, Identität, Feldumfang und Digest
unverändert lassen. Commit im privaten Branch erstellen. Kein Konflikt mit SQL:
Git ist hier ein optionaler Arbeitsweg für Änderungen, keine zweite
Hauptdatenbank und kein automatisches Website-Deployment.
3. Die bearbeitete JSON-Datei erneut hochladen oder einfügen. Der Server
vergleicht den überprüften tatsächlich veröffentlichten Ausgangsstand mit
aktuellem CMS-Entwurf und Git-Werten; unbekannte oder private Fassungen werden
abgewiesen. Änderungen ohne Konflikt sind vorausgewählt, Konflikte nicht.
4. Einzelne Felder prüfen und auswählen. Konfliktübernahme zusätzlich bestätigen.
Der geprüfte Vorschlag gilt 15 Minuten, die aktuelle Fassung und Upload-Digest
werden bei der Übernahme erneut geprüft. Es entsteht ausschließlich ein neuer
normaler Entwurf; bestehende Entwürfe, veröffentlichte Fassung, Medienbeziehungen,
Metadaten und Quellen bleiben erhalten. Den Entwurf anschließend regulär prüfen
und veröffentlichen. Die normale Freigabepflicht bleibt unverändert.
5. Option jederzeit ausschalten; dabei werden keine Inhalte oder Git-Dateien
gelöscht. Die normale Redaktion funktioniert davor, währenddessen und danach.

Die optionale Datenform ist von Pages CMS inspiriert, aber unabhängig vom
externen Dienst. Ein konfigurierter externer Editor/automatisierter Git-Abruf
muss separat geprüft und explizit eingerichtet werden; es gibt keine
automatische bidirektionale Replikation, keine Übergabe von Datenbankdateien
und keine automatische Branch-Freigabe. Das Feldschema ist bewusst zunächst
klein. Weitere portable Felder, Medienexport sowie eine vollständige
Git-Konflikt-Hierarchie sind getrennte Aufgaben mit der gleichen Sichtbarkeits-
und Rechteprüfung.

Test: `python3 tests/git-editorial-option.py` aus einer materialisierten
Split-Distribution mit PHP. Synthetische Inhalte, reale Admin-Anmeldung,
öffentliche/geschützte Fassung, SHA-Prüfung, Feldkonflikte und Entwurfserstellung.
