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


## Betreiberoberfläche und CLI-Auftragsdienst

Unter **Sicherung → Git-Abgleich der Redaktion** speichert der angemeldete Hauptadministrator
mit CSRF-Schutz und ausdrücklicher Bestätigung einen kurzen privaten Auftrag. Es gibt keinen
HTTP-Hintergrundprozess und keine falsche Erfolgsmeldung für große Archive. Erst die Ausführung
mit `php bin/git-sync.php work` validiert und erstellt die Sicherung. Der Host-Betreiber kann
dieses Kommando nach bewusster Einrichtung regelmäßig über den Host-Scheduler ausführen
(z. B. jede Minute, mit ausreichend PHP-Memory und dem benötigten Medienprofil). Mehrere
Worker verändern nicht gleichzeitig den Auftrag. `php bin/git-sync.php status` zeigt den
Status, ohne Medienbytes zu exportieren. Ein unterbrochener Worker wird beim nächsten
Start als fehlgeschlagen dokumentiert; ein neuer Auftrag erfordert erneute Bestätigung.

Die erste Baseline-Prüfung veröffentlicht und speichert eine Baseline nur, wenn der
vollständige aktuelle native Snapshot exakt dem angegebenen geprüften Git-Paket entspricht.
Spätere Exporte verwenden diese fest gespeicherte Baseline. Der lokale Vergleichsplan
prüft die vollständige Online-Sicherung, behandelt eingegebene Git-Hashes aber ausdrücklich
als Betreiberangabe. Erst der getrennte FTPS-Vergleich validiert die Git-Objekte unabhängig.

Aufbewahrung: höchstens vier abgeschlossene Generationen, keine automatische Löschung.
Eine ältere, vollständig validierte Generation mit erfolgreichem Auftragsprotokoll kann
nach expliziter Bestätigung, dass sie extern übernommen und gesichert wurde, durch einen
separaten CLI-Auftrag entfernt werden. Die aktuelle, neueste, unbestätigte oder fehlgeschlagene
Generation bleibt erhalten. Unbekannte Dateien werden niemals gelöscht. Der vollständige
Prüfnachweis und das Bestätigungsprotokoll bleiben privat bestehen.

## Wiederkehrender privater Git-Vergleich (Vorbereitung, nicht aktiviert)

Die Datei [gandrikesarde-readonly-sync.yml.example](examples/gandrikesarde-readonly-sync.yml.example)
ist ein **inaktives** Review-Muster für das ausdrücklich autorisierte private
Heisig-Naturstein-Repository mit vorhandenem `ALFAHOSTING`-Secret. Sie darf erst
nach geprüftem Deployment und eingerichteter gemeinsamer Baseline, funktionsfähigem
CLI-Dienst und vorhandenem privatem Outbox-Export als Workflow installiert werden.
Der Betreiber legt eine fein begrenzte, ausschließlich lesende Berechtigung für das
private Gandrikesarde-Repository separat als `GANDRIKESARDE_READ_TOKEN` an; keine
FTP-Zugangsdaten werden kopiert. Die Platzhalter-Tool-Commit-ID ist durch einen
überprüften vollständigen Hybrid-CMS-Commit zu ersetzen. Der Workflow ist bis zur
expliziten Konfiguration `GANDRIKESARDE_SYNC_ENABLED=true` deaktiviert, und braucht
die bestätigten Baseline-/Fingerprint-/Programmvariablen.

Der Workflow nutzt nur zertifikatgeprüftes FTPS und überprüfte, gepinnte neutrale
Tools. Er gibt ausschließlich Prüfstatus/Fingerprints und eine separat gekennzeichnete
fest begrenzte Programmdaten-Stichprobe aus. Kein ZIP-Artefakt, keine Zugangsdaten,
keine Git-/Host-Schreibaktion. Eine Übereinstimmung der Programmdatendatei-Stichprobe
ist kein Nachweis für sämtliche Dateien einer Installation. Fehlender Export oder
unbestätigte Baseline führt nicht zu einer Datenübernahme.


## Git → Website: bewusst geprüfter, identitätserhaltender Übernahmeplan

Nur für einen **privat überprüften** FTPS-Vergleichsbericht mit
`status: git_changed_only` und `verified_git_objects: true`, der auf der
tatsächlich bestätigten gemeinsamen Baseline beruht. Der Bericht aus dem
Browser-Vergleich mit lediglich eingegebenen Git-Hashes reicht ausdrücklich
nicht. Eine beidseitige Abweichung, fehlende oder veraltete Baseline und
ein Online-Stand, der nach dem Vergleich verändert wurde, führen zum Abbruch.

1. Das exakte native Voll-ZIP des überprüften privaten Git-Pakets bereitstellen.
   Nur die native `backup.json`, `manifest.json` und alle darin geprüften
   `media/...`-Dateien, keine laufende Datenbank, keine Zugangsdaten, keine
   privaten Leserpost-/Uploaddateien oder Server-Konfiguration. Der
   Fingerprint muss dem Git-Objektvergleich entsprechen.
2. In einer **neuen, leeren, nicht angemeldeten** separaten CMS-Instanz mit
   dem gewünschten Speichertreiber, den erforderlichen Schema-Migrationen
   und dem geprüften Programmstand:
   `php bin/git-sync.php prove-restore GitVollbackup.zip --confirm-disposable`
   als private JSON-Prüfdatei speichern. Der bestehende native Import wird
   ausgeführt, vollständig wieder exportiert und der Fingerprint aller
   Datensätze/Fassungen/Medien geprüft. Kein produktives Ziel benutzen.
3. Auf der tatsächlich administrierten Website die exakte Git-ZIP-Datei,
   den unabhängigen FTPS-Vergleichsbericht und den Restore-Nachweis privat
   bereitstellen. Auf dem Host:
   `php bin/git-sync.php stage-git-apply GitVollbackup.zip Vergleich.json RestoreProof.json`.
   Dieses Kommando validiert alle Prüfsummen, prüft den aktuellen Online-Export
   und erzeugt eine **neue überprüfte Vorplanung**, ohne Inhalte zu ändern.
   Existieren in beiden Ständen gleiche Medienpfade mit verschiedenen Bytes,
   wird nicht ersetzt. Andere bereits vorhandene private Dateien werden bei
   der Anwendung ausschließlich byteidentisch wiederverwendet oder die
   Übernahme wird abgebrochen. Die Planung speichert ausschließlich ein neues
   privates Eingangs-ZIP sowie die Belege. Ein Studio-/Site-spezifisches
   Layoutpaket oder Programmupdate ist nicht Bestandteil des nativen ZIPs.
4. Vor der Anwendung **extern nachweisbar** Schreibzugriff auf die Installation
   unterbinden (Wartungsfenster; Redaktion, Import/Export-Worker und FTP-Dateiänderungen
   anhalten). Ohne tatsächlich eingerichtete Wartung nicht anwenden. Es gibt
   keine automatische Website-Abschaltung und keine geplante Übernahme.
   Erst nach Prüfung des zurückgegebenen Plan-IDs und Bestätigungshash:
   `php bin/git-sync.php apply-git-plan PLAN_ID BESTÄTIGUNGSHASH --maintenance-owner-verified`.
   Der bestehende Backup-Ersatz-Lock, erneut vollständige Vorher-Sicherung
   und der transaktionale Zielstand-Fingerprint schützen den nativen
   Datenbank-Commit. Anders als beim üblichen vollständigen Restore werden
   Medienpfade in diesem streng begrenzten, expliziten Modus **nicht neu
   vergeben**: identische vorhandene Dateien bleiben; neue werden exklusiv
   angelegt; widersprechende Bytes werden nicht überschrieben; alte Medienbytes
   werden für den Rückweg aufbewahrt. Nach Commit wird der komplette
   Fingerprint erneut geprüft, erst dann die gemeinsame Baseline aktualisiert.
5. Rückweg im bestätigten Wartungsfenster:
   `php bin/git-sync.php rollback-git-plan PLAN_ID BESTÄTIGUNGSHASH --maintenance-owner-verified`.
   Nur wenn der aktuelle Stand noch exakt dem übernommenen Git-Fingerprint
   entspricht und das aufbewahrte Vorher-ZIP vollständig verifiziert ist,
   wird der vorige Stand transaktional und identitätserhaltend
   wiederhergestellt und erneut vollständig geprüft. Spätere Änderungen
   führen zum Abbruch. Kein automatischer Rollback über zwischenzeitliche
   Redaktion oder einem unklaren Datenzustand.
   
Das Tool bewahrt den Plan, die Git-ZIP-Datei, den Vorher-Stand und die
Bestätigungen privat und löscht sie **nicht automatisch**; höchstens drei
Planverzeichnisse werden angelegt, danach ist eine bewusste externe Sicherung
und Bereinigung erforderlich. Im Fehlerfall (z. B. Stromausfall nach Commit
vor Rücklesenachweis) verbleibt der vollständige Rückweg. Der Plan darf nicht
blind wiederholt werden. Die Installation muss dann zunächst auf ihren
tatsächlichen nativen Fingerprint geprüft werden. Dies ist keine Atomizität
gegenüber unkontrollierten externen Dateischreibvorgängen: Ohne tatsächlich
exklusive Wartung, ausreichende Host-Laufzeit und geprüften freien Speicher
keine produktive Anwendung. Keine rohe SQLite-Kopie, kein automatisches
Git-/Website-Überschreiben.
