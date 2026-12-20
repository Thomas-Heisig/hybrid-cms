# Automatische Updates

**Status: nur die manuelle Update-Prüfung ist implementiert.** Anwendung und
Rollback sind nicht implementiert und melden ausdrücklich einen Fehler. In
der Redaktion ist die Anwendung deaktiviert.

## Quelle und Konfiguration

Die lokale Konfiguration `var/update.json` liegt außerhalb von `public/`.
Sie muss die fest erlaubte öffentliche Repository-Adresse
`https://github.com/Thomas-Heisig/hybrid-cms.git`, den Referenztyp (`branch`,
`tag` oder `release`) und den Namen dieser Referenz enthalten. Eine andere
Repository-Adresse oder fehlende Pflichtangaben müssen zum Abbruch führen.
Zugangsdaten und andere Geheimnisse gehören nicht in die Update-Konfiguration.
Beispiel:

```json
{
  "repository_url": "https://github.com/Thomas-Heisig/hybrid-cms.git",
  "ref_type": "branch",
  "ref_name": "main",
  "auto_check": false
}
```

Eine automatische Prüfung ist noch nicht implementiert; `auto_check` muss
fehlen oder `false` sein. `check_interval` und `rollback_dir` können für
spätere Implementierungen angegeben werden, haben derzeit aber keine Wirkung.
Eine Prüfung allein wendet niemals ein Update an. Sie fragt ausschließlich
die konfigurierte Branch- oder Tag-Referenz der fest erlaubten HTTPS-Adresse
ab, ohne Git-Zugangsdaten oder Umleitungen zu verwenden. Ein Release wird
anhand seines Git-Tags geprüft. Tags werden in einem privaten temporären
Repository zusätzlich auf den referenzierten Commit geprüft.

## Prüfung, Anwendung und Wiederherstellung

- Die Prüfung zeigt den lokalen Git-Commit und den verfügbaren Commit an.
  Sie erfordert Git, einen Git-Checkout und in PHP aktivierte
  Prozessfunktionen wie `proc_open`; nicht eingecheckte Änderungen
  werden dabei nicht als eigener Stand berücksichtigt. Eine
  Änderungszusammenfassung ist noch nicht verfügbar. Netzwerkfehler werden
  gemeldet.
- Die Anwendung soll erst nach expliziter Bestätigung erfolgen und zuvor
  lokale Änderungen an den betroffenen Programmdateien erkennen, statt sie
  stillschweigend zu überschreiben.
- Vor der Anwendung sollen die betroffenen Programmdateien gesichert und
  anschließend verifiziert werden. Bei einem Fehler ist die Wiederherstellung
  zu versuchen; auch ein Fehler der Wiederherstellung muss sichtbar sein.
- Die Wiederherstellung soll anhand einer Sicherungskennung auch später
  ausgelöst werden können.
- Prüfungen, Anwendungen und Wiederherstellungen sollen außerhalb des
  Webroots mit Zeit und Ergebnis protokolliert werden, ohne Zugangsdaten
  oder Geheimnisse zu protokollieren.

`php bin/update.php --check` führt nur die Prüfung aus. Die Aufrufe
`php bin/update.php --apply` und `php bin/update.php --rollback <backup-id>`
melden derzeit einen Fehler und verändern keine Programmdateien. Fehler
liefern Exit-Code 1. In der Redaktion zeigt **Updates** die konfigurierte
Quelle, den Git-Stand und die letzten Log-Einträge; dort kann die Prüfung
manuell ausgelöst werden. Ein Update lässt sich dort noch nicht anwenden.

### Festgelegten Upstream-Stand vergleichen

Ein abgeleitetes CMS-Projekt kann mit
`UpdateChecker::checkPinnedUpstream($baseline)` seinen eingecheckten
Hybrid-CMS-Basiscommit mit `main` des festen **öffentlichen Hybrid-CMS-Repos**
vergleichen. Dazu muss der Projektcode eine kleingeschriebene Hex-Kennung
mit 40 bis 64 Stellen angeben. Die Prüfung benötigt weder eine lokale
`var/update.json` noch einen lokalen Git-Checkout, aber Git, aktivierte
PHP-Prozessfunktionen und das private `var/` für das Ergebnisprotokoll.

Diese Prüfung liest nur die feste Upstream-Referenz. Ein anderer Commit
bedeutet nicht, dass er installiert werden kann oder dass er in der
Git-Historie neuer ist. Die Methode greift nicht auf ein privates
Projektrepository zu und wendet keine Änderungen an.

## Schutz lokaler Daten und Kompatibilität

`var/`, `.env` und `config/` sowie lokale Inhalte, Medien und Zugangsdaten
dürfen weder überschrieben noch in die Programmdatei-Sicherung oder ein
öffentliches Update-Paket aufgenommen werden. Dies gilt unabhängig davon,
ob JSON, SQLite oder MariaDB verwendet wird.

Da `config/` auch versionierte Erweiterungskataloge enthält und neue
Programmversionen Datenmigrationen benötigen können, darf ein potenziell
inkompatibles Update nicht einfach unter Auslassung dieser Schritte als
erfolgreich gemeldet werden. Stattdessen ist ein sicherer Abbruch mit
Hinweisen für die manuelle Aktualisierung erforderlich. Eine Prüfung mit
CMS-07 kann nach der Aktualisierung zusätzlich die veröffentlichte Website
verifizieren; sie ersetzt keine lokale Sicherung oder Kompatibilitätsprüfung.

### Verbindliche Kompatibilitätsfreigabe

Ein künftiger automatisch installierbarer Zielstand muss ein versioniertes,
maschinenlesbares Kompatibilitätsmanifest enthalten. Dieses muss mindestens
das Format des Manifests, die unterstützten Ausgangsstände und die
Kompatibilität der bestehenden Daten und lokalen Konfiguration ausdrücklich
angeben. Die Freigabe muss für alle unterstützten Speicherarten gelten oder
die jeweils unterstützten Speicherarten eindeutig benennen. Erforderliche
Migrationen dürfen nicht stillschweigend übersprungen werden.

Fehlt das Manifest, ist es ungültig oder unbekannt, oder deckt es den
installierten Ausgangsstand beziehungsweise den aktiven Speicher nicht ab,
muss die Anwendung vor Änderungen abbrechen. Auch eine fehlende oder
unbekannte Angabe zu Datenmigrationen oder lokalen Konfigurationsänderungen
ist ein Abbruchgrund. Eine Betreiberbestätigung ersetzt diese Freigabe nicht.
Die reine Update-Prüfung bleibt davon getrennt und darf den verfügbaren
Zielstand und den Grund für eine fehlende Installierbarkeit anzeigen.

Derzeit gibt es weder ein solches Manifest noch eine Implementierung seiner
Prüfung; bestehende Repository-Stände sind daher nicht automatisch freigegeben.
Die Update-Prüfung beurteilt die Kompatibilität noch nicht.

Die Beschränkung auf eine fest erlaubte Quelle und eine konfigurierte
Referenz verhindert, dass die Update-Funktion versehentlich einen anderen
Repository- oder Branch-Stand übernimmt.
