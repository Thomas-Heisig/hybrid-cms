# PHP- und Sonar-Meldungen abgleichen

Erst sicherstellen, dass GitHub, SonarQube und VS Code dieselbe Revision prüfen.
Im Repository-Ordner:

```sh
git status --short --branch
git rev-parse HEAD
php --version
php --ini
php -m
php tests/accessibility_release_check.php
```

Der Server und die Redaktion verwenden PHP 8.3 oder neuer, `dom`, `mbstring`
und den PDO-Treiber des jeweiligen SQL-Speichers. Prüfe bei einem fehlenden
PHP-Linter, welches PHP das VS-Code-Terminal bzw. der dort gewählte Interpreter
verwendet. Unter WSL VS Code im WSL-Workspace öffnen, wenn die PHP-Installation
dort liegt. Keine privaten Programmpfade oder Zugangsdaten ins Repository
schreiben. [PHP-Validierung in VS Code](https://code.visualstudio.com/docs/languages/php)

Bei SonarQube zuerst Projekt, Branch, letzte Analyse und Regel-ID vergleichen.
Bei der IDE-Erweiterung die Projektbindung und Analyse-Ausgabe prüfen. Eine
ältere oder lokal abweichende Revision kann andere Befunde liefern.
[Projektbindung in SonarQube für VS Code](https://docs.sonarsource.com/sonarqube-for-vs-code/connect-your-ide/setup)

Für einen konkreten Befund genügen Commit, Datei/Zeile, Regel-ID,
Meldung und Quelle aus dem VS-Code-Tab **Probleme** bzw. der SonarQube-Ansicht.
Keine Tokens, internen Zugangsdaten oder Inhalte von Produktionsdatenbanken
mitsenden. Eine grüne PHP-Syntaxprüfung ist kein SonarQube-Qualitätsnachweis.
