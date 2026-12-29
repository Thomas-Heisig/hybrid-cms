# Native Split-CMS: Hosting- und SQLite-Voraussetzungen

Der native Split-Core verwendet PHP ab 8.3 und PDO SQLite. Das geladene
PDO-Modul allein ist kein ausreichender Nachweis: SQLite mindestens 3.26.0,
JSON-Funktionen (insbesondere `json_type` für die Publikationsgrenze),
UPSERT, Fensterfunktionen und aktive Fremdschlüssel werden benötigt. Die
Mindestversion berücksichtigt auch Schema-Migrationen mit Tabellenumbenennung.
Das ist keine Änderung des klassischen JSON-/SQLite-/MariaDB-Startermodells.

## Vor der Installation, ohne Instanz oder Datenbank

```sh
php core/bin/check-host-capabilities.php --sqlite-only
```

Dieser Befehl prüft die tatsächliche Bibliothek dieser PHP-Kommandozeile
mit einer neu erzeugten In-Memory-Datenbank. Keine Website-Datei, kein
Schema, kein Konto und kein Kennwort werden gelesen oder geschrieben.
Die JSON-Ausgabe enthält Versions- und echte SQL-Prüfergebnisse, Exitcode
0 bedeutet bestanden, 2 nicht kompatibel. Ein Skript darf erst nach einer
erfolgreichen Prüfung initialisieren. CLI-Datenbank-, Site- und
Administratoreinrichtung verweigern eine unzureichende Laufzeit auch
selbst vor Schreiboperationen; die optionale Web-Ersteinrichtung prüft
ihr Web-PHP separat.

## PHP-Kommandozeile und Web-PHP

Hosting-Pakete können verschiedene PHP-Binaries und eine andere FPM-
Bibliothek im Web bereitstellen. Die gleiche PHP-Versionsnummer beweist
nicht dieselbe SQLite-Version. In der angemeldeten Administration
unter **Website-Diagnose → Betrieb und Leistung → Hosting-Scanner**
stehen die Version und tatsächlichen Funktionsprüfungen des Web-PHP.
Dynamischer Betrieb bzw. ein Cache helfen nicht bei fehlenden SQL-Funktionen.

Der Scanner listet ausschließlich vorhandene ausführbare Dateien aus
einer kleinen bekannten Pfadliste als mögliche CLI-Alternativen. Er
führt keine fremden Programme aus, erkennt keine Version aus einem
Pfadnamen und ändert keinen Webserver. Ein Administrator wählt im
Hosting-Panel einen passenden PHP-Handler; bei CLI-Befehlen ist der
konkrete, separat geprüfte PHP-Pfad zu verwenden. Beispiel, **nur falls
dieser Pfad tatsächlich installiert ist**:

```sh
/opt/plesk/php/tuxcare-php-8.3/bin/php core/bin/check-host-capabilities.php --sqlite-only
```

Ein kompatibler CLI-Befund gilt nicht automatisch für FPM. Beide müssen
vor einem produktiven Umzug nachgewiesen sein. Kein stiller Wechsel des
Datenbanktreibers, der Inhaltsspeicher oder der PHP-Konfiguration.
