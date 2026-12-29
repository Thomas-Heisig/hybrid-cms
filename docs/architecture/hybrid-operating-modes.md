# Hybrid CMS: Betriebsarten und Erweiterungsgrenzen

Ziel ist eine gemeinsame, neutrale Redaktions- und Anwendungsbasis, die auf
unterschiedlichen Hosting-Angeboten funktioniert. Eine weitere Betriebsart darf
keine vorhandenen Funktionen oder Daten löschen. Die PHP-Redaktion ist die
verbindliche Quelle – ein HTML-Release ist eine abgeleitete Veröffentlichung,
kein zweiter Inhaltsbestand.

## Drei Betriebsarten

| Betriebsart | Öffentliche Ausgabe | Redaktion / Funktionen | Voraussetzungen |
| --- | --- | --- | --- |
| Dynamisch | PHP rendert Anfragen, wie bisher | Alle vorhandenen freigeschalteten Funktionen, je Website | PHP 8.3+, SQLite und geeigneter Webserver |
| Statisches Lese-Release | Vorgefertigte HTML-Dateien und freigegebene Assets | Weiterhin PHP auf der Redaktionsinstanz; dynamische Ziele benötigen ihren Dienst | Öffentlich einfacher statischer Webspace; Build auf Rechner oder CI mit PHP |
| Eigenständige Projekte | Individuelle statische Build-Pakete oder separat gehostete Serveranwendungen | Katalog, Projektbeschreibung, eigenständige Authentifizierung und Daten | Dedizierte Projekt-Origin, Serverruntime nur wenn die App sie braucht |

Die zweite Betriebsart reduziert nicht den Funktionsumfang des CMS; sie stellt
bewusst nur das veröffentlichte Leseangebot als Dateien bereit. Wenn der
öffentliche Auftritt alle interaktiven Funktionen ohne Netzwerkzugriff auf ein
Backend bereitstellen soll, ist rein statisches Hosting nicht gleichwertig.
Suche, Rechner und clientseitige Funktionen können je nach Umsetzung lokal
arbeiten; Kontaktformulare, Redaktionsupload, dynamische API, E-Mail, geschützte
Entwürfe und MCP bleiben serverseitig. Weder ein externes Formular noch eine
veraltete statische Seite darf irrtümlich als aktuelle dynamische Funktion
erscheinen. Eine zurückgezogene Veröffentlichung erfordert das erneute
Erzeugen und Bereitstellen des Lese-Releases.

## Core und Projekte sind unabhängig

1. Gemeinsame Programmpakete enthalten nur freigegebene, versionierte Core- und
   öffentliche Programmdateien. Standortkonfiguration, private Dateien, Konten,
   Inhalte, Medien und Datenbanken werden nicht durch Programmupdates ersetzt.
2. Funktionserweiterungen werden explizit aktiviert, mit nachvollziehbarer
   Version, Fähigkeiten, Abhängigkeiten und gewähltem Berechtigungsumfang. Keine
   ungeprüfte Ausführung von Fremdcode aus einem redaktionellen Upload.
3. Theme- und Layout-Overrides sind instanzspezifisch und update-sicher; sie
   verändern nicht das Inhaltsmodell. Die Standardvorlagen bleiben verfügbar.
4. Bildableitungen sind regenerierbare, freigegebene Varianten. Originale,
   Urheberinformationen und private Entwürfe behalten ihre eigene Behandlung.
5. Rechner und Projekte können aus Standardbausteinen aufgebaut oder individuell
   erstellt werden. Deklarative Rechnerformeln werden im vorhandenen sicheren
   Auswertungsmodell geprüft. Eigene Anwendungen erhalten einen getrennten
   [Projekt-Deployment-Prozess](../features/static-project-hosting.md), keine
   implizite CMS-Programmausführung.

## Abnahme vor einem Wechsel

- Jede Site in Kopie mit identischen Programmpaket-Hashes und unabhängigem
  Datenbestand testen. Automatisierte Regressionstests und Backup/Restore
  bestätigen die Programmbasis, nicht den Zustand eines konkreten Live-Hosts.
- Öffentliches Lese-Release auf Vollständigkeit des freigegebenen Inhalts,
  richtige Quellen- und Medienbeziehungen, Theme, Navigation, Suchindex und
  Links auf den tatsächlich verfügbaren dynamischen Dienst prüfen. Kein Export
  von privaten Arbeitsfassungen, Recherche, E-Mails, Zugangsdaten oder Uploads.
- Statische Ausgabe separat testen und veröffentlichen. Das bisherige
  produktive PHP-Angebot nicht als Teil des Builds deaktivieren oder ersetzen.
- Projekte vor Listung auf tatsächliche Erreichbarkeit, sichere isolierte
  Origin und ggf. eigene Zugriffskontrolle prüfen. Kein allgemeiner Installer
  aus beliebigen Repositories oder Editor-Eingaben.
- Mit Main-Commit, Prüfbericht und vorherigem Release einen klaren
  Rücksetzpunkt erhalten. Im Zweifel die bisherige Betriebsart beibehalten.
