# Split-CMS: gemeinsame neutrale Programmbasis

Der neue SQLite-Split-Betrieb (CMS-Schema 1, Inhalts-Schema 5) wird unter
`core/` weiterentwickelt. Die neutralen HTTP-Einstiege und ausgelieferten
CSS-/JS-Dateien liegen während der Integration unter
`split-distribution/public/`. Die ältere Distribution in `app/`, `bin/`
und `public/` bleibt vorläufig für vorhandene Installationen und ihre
Regressionsprüfungen erhalten. Dies ist **kein produktiver Wechsel** der
bisherigen Distribution und keine zweite Datenquelle einer Split-Instanz.

## Neue, getrennte Instanz erstellen

```sh
python3 tools/build-split-distribution.py ../cms-split-test --demo
cd ../cms-split-test
php core/bin/initialize-split-databases.php .
php core/bin/initialize-site.php
# CMS_BOOTSTRAP_PASSWORD aus einem privaten, temporären Secret setzen,
# dann ein lokales Administratorkonto mit core/bin/bootstrap-admin.php anlegen.
php -S 127.0.0.1:8080 -t public
```

Der Builder verlangt einen neuen Ordner außerhalb des Repositorys. Er liest
nur ausdrücklich erlaubte, reguläre Git-Programmblobs, prüft deren Identität
und erstellt ein SHA-256-Programmmanifest. Er liest und kopiert weder
Projektinhalte noch aktive Datenbanken, Sicherungen oder Zugangsdaten.
`--demo` erzeugt ausschließlich eine neutrale Site-Konfiguration; keine
Benutzer oder Inhalte. `--include-tests` kopiert zusätzlich die synthetischen
Regressionstests. Der Webserver muss ausschließlich `public/` ausliefern.

Für eine produktive Installation werden die Projektkonfiguration und
Medien in `content-data/` separat übernommen. `private/config/` und
`private/state/` sind instanzspezifisch und niemals Release-Artefakte.
Eine aktive Instanz hat zwei klar getrennte Datenbanken: CMS-Konten,
Betriebszustand und Audit in `cms.sqlite`; Inhaltsidentitäten, Fassungen,
Veröffentlichungen, Beziehungen und Medien in `content.sqlite`. Es gibt
keinen stillen Fallback auf die alte Storage-Implementierung.

## Abgleich mit einem Projekt

```sh
python3 tools/check-split-distribution.py ../projekt --core-ref HEAD --project-ref HEAD
```

Das Werkzeug klassifiziert sämtliche versionierten Dateien unter `core/`
und `public/`; gemeinsame Pfade werden bytegenau über Git-Blob-ID **und
Dateimodus** verglichen. Ein zusätzlicher oder fehlender Pfad ist ein
Fehler. Projektspezifische Webroot-Grafiken müssen einzeln im
`content-data/site-config/core-adapters.json` des Projekts mit Grund
aufgeführt sein (`site-artwork`). SVG-Dateien sowie ausdrücklich
stillgelegte historische Website-CSS-/JS-Dateien (`retired-site-code`)
benötigen ihre exakte Blob-ID; Änderungen werden abgewiesen. Retired-Code
darf nicht durch die aktive gemeinsame Distribution referenziert werden.
Eine Core-Datei darf niemals als Site-Adapter ausgenommen werden. Veraltete
oder doppelte Ausnahmen sowie unbekannte Dateien sind Fehler. Es gibt keine
Wildcard-Freigaben und kein stilles Überschreiben.

## Geprüftes Programm-ZIP für ein Projekt

```sh
python3 tools/build-project-program-package.py ../projekt ../programm.zip
```

Das Werkzeug liest den exakten öffentlichen `coreSourceCommit` aus dem
versionierten Projekt-Manifest, führt die strikte Paritätsprüfung erneut aus
und erstellt ausschließlich ein neues ZIP mit den freigegebenen `core/`-
und neutralen `public/`-Programmdateien. Es liest die Programmblobs aus dem
festgelegten Core-Commit, nicht die Projekt-Datenbank. SHA-256, Git-Blob-ID,
Projektcommit und Core-Commit stehen im Manifest; die Archivdatei wird vor
Erfolgsmeldung vollständig zurückgelesen. Ein nicht klassifizierter Pfad,
eine Paritätsabweichung oder eine bestehende ZIP-Zieldatei blockiert die
Erstellung.

Das ZIP enthält keine Website-Inhalte, site-spezifischen Grafiken, alten
Site-Skripte, Passwörter, OAuth-Tokens, Kontakt- oder Laufzeitdatenbanken,
Tests oder Werkzeuge. Es ist **kein Komplettpaket einer fertigen Website**.
Für eine neue Instanz sind zusätzlich der geprüfte Projekt-Datenstand
(`content-data/`, gegebenenfalls geprüfter kanonischer Inhalts-Snapshot) und
separat eingerichtete private Betriebsdaten erforderlich. Bestehende
Instanzen werden durch die Paketerstellung niemals aktualisiert. Ein
Einspielen setzt eine extern bestätigte Rücksicherung und einen
ordnungsgemäßen Wartungs-/Umschaltvorgang voraus.

## Migrationsgrenze

Die alten Tests bleiben aktiv. Die Split-Tests umfassen isolierte SQLite-
Migrationen, editorielle Zustandsübergänge, Rechte und Medien, gesicherte
Vorschau, REST-/HTTP-Zugriff, Themes, Sicherung und Wiederherstellung sowie
Admin-JavaScript. Eine erfolgreiche Testinstanz allein bescheinigt keinen
verlustfreien Produktivwechsel. Vor dem Auslaufen des alten Layouts sind
insbesondere JSON-/MariaDB-Bestandsübernahme, der bisherige statische Export,
vollständiges Core-Update und Rollback, große Sicherungsimporte, die alte
Canonical-API und siteübergreifende Betriebsfunktionen einzeln nachzuweisen.
Eine reale Inhalte-/Medienübernahme benötigt zusätzlich einen validierten
Projektbestand sowie eine extern geprüfte Rücksicherung.

## Reproduzierbarkeit und Vorabprüfung

Ein unabhängiger [Release-Verifier und Staging-Prüfer](../split-core-update.md#reproduzierbare-release-abnahme-optional-ohne-php-hosting)
vergleicht zwei neutrale Builds des exakten Git-Commits, optional ein vorhandenes
neutrales Release und das projektspezifische Programm-ZIP. Die Prüfung ersetzt
keine PHP-Laufzeitabnahme und berührt keine produktive Installation.
