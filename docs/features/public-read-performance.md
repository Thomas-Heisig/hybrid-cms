# Lesesnapshot für öffentliche Seiten

Für öffentliche HTML-GET/HEAD-Ansichten wird ein temporärer PHP-Lesesnapshot mit
klarer Allowlist der Seitencontroller gestartet. Er endet mit der Antwort, vor
einer Vorschau und vor nativen Schreibtransaktionen. Keine Datenbankmigration,
kein persistenter Cache und keine Änderung der HTTP-Cache-Regeln.

- Wiederholte native Seitenabfragen derselben Adresse nutzen das einmal gelesene
  veröffentlichte Ergebnis; auch ein Nullergebnis wird nur innerhalb der Antwort
  gespeichert. Separate Speicherobjekte bleiben getrennt.
- Die veröffentlichten strukturierten Datensätze werden je Speicherobjekt einmal
  gelesen; der Typfilter wird danach angewendet. Private Übersichten und
  redaktionelle Arbeitsstände benutzen nicht den Snapshot.
- Die Anzeige von Medienreferenzen und Urhebernachweisen validiert die
  Medienbibliothek einmal, statt sie für jede Karte und ihren Nachweis erneut
  vollständig einzulesen. Bei jeder Ausgabe bleibt die Publikations- und
  Rechteprüfung aktiv. Direkte Datei- und Vorschauzugriffe sowie Admin und API
  benutzen unverändert frische Abfragen. Kein geänderter Schutz von Dateien.
- Ist die optionale kanonische öffentliche Projektion eingerichtet, werden deren
  sichtbare Datensätze für öffentliche Navigation und Inhaltssuche einmal gelesen.
  Die Arbeitsfassung wird weiterhin nicht in öffentliche Projektionen übernommen.

Die Test-Suite `tests/public-read-performance.php` prüft deterministisch 300
identische Loader-Aufrufe (1 tatsächlicher Ladevorgang), die Trennung von
Speicherobjekten, Nullergebnissen und neuen Antwort-Snapshots. Sie prüft reale
JSON- und SQLite-Fassungen, strukturierte Rücknahmen, Medienrechte sowie
Direktzugriff und Mutation mit aktiviertem Snapshot. Die gemessenen
Fixture-Zeiten sind informativ, nicht als Hosting-Geschwindigkeitszusage zu
verstehen. Die bisherigen HTTP- und Rechteprüfungen bleiben verpflichtend.
