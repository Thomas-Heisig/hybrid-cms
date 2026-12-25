# Redaktioneller Git-Abgleich (Online → Git, prüfbare Vorstufe)

Der Abgleich ist bewusst **keine Replikation einer laufenden SQLite-Datei**. Datenbank,
Konten, Passwörter, Sitzungen, Tokens, private Kontakt-/Leserpost und deren Uploads,
Server-Konfiguration, Plugin-Zugangsdaten und Cache-Dateien dürfen nie in Git gelangen.
Native redaktionelle Entwürfe, veröffentlichte Fassungen, Historie, Beziehungen,
Weiterleitungen, CMS-Medien und Rechnerdefinitionen werden nur im ausdrücklich
privaten Projekt-Repository verarbeitet. Sobald unbekannte Datentabellen oder
konfigurierte Erweiterungen erkannt werden, wird diese Stufe nicht freigegeben.

1. Vor dem Deployment den **gemeinsamen Stand** festhalten: einen tatsächlich in
   Git versionierten nativen Ordner (z.B. `content/cms/native`) mit `backup.json`,
   `manifest.json` und allen erwarteten `media/...`-Dateien, Commit-ID und
   vollständigem Inhaltsfingerprint. `php bin/git-sync.php fingerprint-native content/cms/native`
   überprüft Digests und Vollständigkeit; `fingerprint-zip DATEI` prüft ein
   vollständiges natives ZIP. Zeitstempel des Exports und Speichertreiber beeinflussen
   nicht den semantischen Fingerprint; alle Inhalte und Medienhashes tun es.
2. **Nur bei bestätigter gemeinsamer Baseline** auf dem Server lokal als Betreiber:
   `php bin/git-sync.php export BASELINE_COMMIT BASELINE_FINGERPRINT PROGRAM_COMMIT`.
   PROGRAM_COMMIT ist die deklarierte installierte Programmbasis, keine automatische
   Beweisführung über den tatsächlich laufenden Code. Kein Webzugang, keine
   Datenänderung, kein Git-Token erforderlich. Ein geplanter Host-Task kann denselben
   CLI-Aufruf nutzen; keine Zeitplanung oder automatische Ausführung wird aktiviert.
3. Der Export benutzt den bestehenden transaktionalen Storage-Snapshot, validiert
   das native Vollbackup mit allen Medienbytes und prüft erneut den unveränderten
   Quellenstand. Er legt unter privatem `var/git-sync-outbox/<generation>/` nur
   `native.zip` und `manifest.json` ab. Der feste `current.json`-Zeiger wechselt
   erst nach erfolgreicher Veröffentlichung einer validierten Generation atomar.
   Webroot muss ausschließlich public/ sein; niemals var/ öffentlich ausliefern
   oder Git-ignorierte Dateien pauschal hinzufügen. Alte Generationen erst nach
   bestätigter Übernahme manuell archivieren/entfernen.
4. In einem sauberen, privaten Checkout mit den Git-Commits und allen nativen Daten:
   `python3 tools/git-sync-ftps.py --root /meine-domain.de --baseline-commit SHA --baseline-fingerprint HASH --git-commit SHA --git-fingerprint HASH`.
   Der Operator stellt FTP_SERVER, FTP_PORT, FTP_USERNAME, FTP_PASSWORD ausschließlich
   als geschützte Prozessumgebung bereit. Nur Zertifikat-geprüftes FTPS mit
   verschlüsselter Datenverbindung, keine unsicheren Fallbacks. Der Abgleich liest
   ausschließlich den festen Outbox-Zeiger und das referenzierte Manifest/Archiv.
   Beide Git-Commits müssen lokal vorhanden sein, Baseline Vorfahr des Git-Stands.
   Die angegebenen Fingerprints werden aus den tatsächlichen Commit-Objekten
   unabhängig berechnet. Die temporären privaten Dateien werden gelöscht, keine
   Nutzdaten oder Zugangsdaten geloggt. `--native-path` erlaubt bei anderen
   Projekten den expliziten nativen Pfad im Commit.
5. Die Ausgabe ist ein privater Prüfplan, keine Schreiboperation:
   - identical: online & Git gleich (Daten), kein Import.
   - online_changed_review: nur online abgewichen; vollständige Sicherung und
     gemeinsamen Ausgangspunkt bestätigt; eine Redaktionsübernahme kann separat
     geprüft/als PR vorbereitet werden.
   - git_changed_only: Git hat Änderungen, Online blieb auf Baseline; nicht
     überschreiben.
   - conflict: beide abgewichen; redaktionell zusammenführen, nicht automatisch
     ersetzen.
   Fehlt die Baseline, das Paket, ein Byte, eine Berechtigung oder ändert sich
   der Zeiger während der Übertragung, gibt es keinen positiven Plan.

Die nächste Übernahme muss separat in eine neue Instanz importiert, auf Vollständigkeit
und öffentliche/protected Zustände geprüft und als privater PR mit erwarteter
Git-Basis zur Freigabe bereitgestellt werden. Dieses Werkzeug schreibt weder Git
Main noch den Webserver. Ein solcher Plan beweist nicht automatisch Core-Gleichheit
und ersetzt keine explizite Deploy-Verifikation.
