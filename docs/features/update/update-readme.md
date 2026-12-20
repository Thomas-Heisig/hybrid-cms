# Automatische Updates

**Status: nicht implementiert.** Die folgenden Angaben beschreiben die
Anforderungen; es gibt noch keinen Update-Befehl und keine Update-Funktion
in der Redaktion.

## Quelle und Konfiguration

Vorgesehen ist eine lokale Konfiguration außerhalb von `public/`, etwa
`var/update.json`. Sie muss die fest erlaubte öffentliche Repository-Adresse
`https://github.com/Thomas-Heisig/hybrid-cms.git`, den Referenztyp (`branch`,
`tag` oder `release`) und den Namen dieser Referenz enthalten. Eine andere
Repository-Adresse oder fehlende Pflichtangaben müssen zum Abbruch führen.
Zugangsdaten und andere Geheimnisse gehören nicht in die Update-Konfiguration.

Eine automatische Prüfung ist optional und standardmäßig ausgeschaltet.
Eine Prüfung allein darf niemals ein Update anwenden. Insbesondere darf ein
Aufruf keine andere Quelle oder Referenz als die konfigurierte auswählen.

## Prüfung, Anwendung und Wiederherstellung

- Die Prüfung soll lokalen Stand, verfügbaren Commit und, soweit verfügbar,
  eine Änderungszusammenfassung anzeigen. Netzwerkfehler müssen sichtbar sein.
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

Die beabsichtigte CLI ist `php bin/update.php --check`,
`php bin/update.php --apply` beziehungsweise
`php bin/update.php --rollback <backup-id>`. Fehler sollen Exit-Code 1 liefern.
In der Redaktion sind eine Statusanzeige, Prüfung und bestätigte Anwendung
vorgesehen.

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

Die Beschränkung auf eine fest erlaubte Quelle und eine konfigurierte
Referenz verhindert, dass die Update-Funktion versehentlich einen anderen
Repository- oder Branch-Stand übernimmt.
