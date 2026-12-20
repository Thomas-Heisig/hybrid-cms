# Leitfaden für Beiträge

Beiträge sollten kleine, überprüfbare Änderungen enthalten und bestehende Dokumentations- und Testmuster erhalten.

## Beitragstypen

Gute Beiträge sind zum Beispiel:

- Fehlerkorrekturen mit reproduzierbarem Testfall
- Ergänzungen zur Dokumentation eines tatsächlich vorhandenen Verhaltens
- Reduktions- oder Korrektursicherungen bestehender Prüfläufe
- neue Tests für einen bekannten Fehler
- barrierearme Texte und bebilderte Bedienwege

Nicht als fertigen Beitrag ankündigen:

- geplante Funktionen, die noch nicht implementiert sind
- eine pauschale Behauptung der Barrierefreiheit
- Hosting-, Produkt- oder Zugangsdaten aus einer privaten Installation
- Änderungen an der Demo, als wären sie ein Deployment

## Arbeitsablauf

1. Repository und aktuellen Branch aktualisieren.
2. Einen kleinen, abgegrenzten Zweck festlegen.
3. Bestehende Dateien und vergleichbare Implementierungen prüfen.
4. Änderung lokal vornehmen.
5. Bei Änderungen an Funktionen, Bedienung oder Konfiguration im selben Pull Request README-Kurzübersicht, Hilfe, betroffenen Fachleitfaden und Roadmap auf veraltete Aussagen prüfen. Bei Änderungen am Betrieb zusätzlich Migration, Sicherungsumfang und Deployment dokumentieren.
6. Den kleinsten passenden PHP- oder Dokumentationscheck ausführen.
7. `git diff --check` und `git diff --stat` prüfen.
8. Änderungen mit einer nachvollziehbaren Zusammenfassung und Testnachweis einreichen.

Für PHP- oder Dokumentationsänderungen keine privaten Daten, Passwortwerte oder lokalen Pfade in den Patch aufnehmen.

## Lokale Dokumentationsprüfung

Nach Änderungen an Markdown-Dateien Links und relative Pfade prüfen. Beispielsweise mit PowerShell:

```powershell
git diff --check
git diff --stat
git --no-pager diff -- docs
```

Die Repository-Tests vor und nach einer PHP-Änderung ausführen. Bei einem PHP-Syntaxproblem zuerst die aktive
PHP-Version prüfen:

```sh
php --version
php -m
php -l public/admin.php
```

Weitere Hinweise stehen in [PHP- und Sonar-Meldungen abgleichen](quality-tooling.md).

## Dokumentationsstil

- Aussagen auf tatsächlichen Programm- und Demo-Ständen halten.
- UI-Bezeichnungen so nennen, wie sie in der Oberfläche erscheinen.
- Entwurf, Vorschau und Veröffentlichung klar trennen.
- Keine falsche Gleichsetzung von GitHub Pages mit einer PHP-Installation herstellen.
- Keine Daten- oder Zugangsdaten in Beispiele eintragen.
- Relative Links zum Repositorypfad verwenden.
- Screenshots oder Diagramme nur ergänzen, wenn sie einen konkreten Bedienweg verständlicher machen.

## Pull-Request-Inhalt

Eine kurze Beschreibung enthält:

- Ziel und betroffene Bereiche
- was sich für Redaktion oder Betrieb konkret verändert
- getestete Befehle und Ergebnisse
- bekannte Grenzen
- mögliche Auswirkungen auf Daten, Sicherheit oder Deployment

Führende oder zusätzliche Änderungen nicht „mitnehmen“. Ein Review kann gezielt einen kleinen Fix oder eine
Dokumentkorrektur fordern.

## Supportbeiträge

Bei einer Fehlermeldung oder Supportanfrage zuerst:

1. [Fehlerdiagnose](fehlerdiagnose.md) verwenden.
2. Reproduzierbare Schritte erfassen.
3. Keine privaten Daten anhängen.
4. Commit, PHP-Version, gewählten Speicher und Prüfergebnis nennen.

## Änderungsgrenzen

- Kein fremder PHP-Code oder Plug-in-Code in das Register aufnehmen.
- Keine Datenbankzugänge in Repository oder Konfigurationsdateien speichern.
- Keine Produktionsdaten in die GitHub-Pages-Demo übernehmen.
- Keine Statusmeldung als Live-Nachweis verwenden, bevor Zielhost, Inhalt und HTTPS geprüft wurden.
