# Q-04 / Q-05 – Mehrdatei-Programmkorrektur im Wartungsfenster

## Redaktion: vor der Wartung prüfen

Unter **Updates → Mehrdatei-Programmupdate prüfen** stellt die angemeldete Redaktion den identischen, SHA-gebundenen Plan wie `php bin/program-package.php --plan` zusammen. Das Ergebnis zeigt alle geprüften Dateien und Prüfsummen sowie den kopierbaren Wartungsbefehl. Die Prüfung schreibt keine Programmdatei; der Browser installiert kein Mehrdatei-Update. Erforderlich sind derselbe unprivilegierte Installationsinhaber, POSIX, Git, PHP-Prozessfunktionen und ein nachweisbarer Git-Ausgangsstand. Fehlt diese Umgebung, muss der separat dokumentierte Release-Updateweg des Projekts verwendet werden. Vor Installation Sicherung und Wiederherstellung prüfen, Website und Worker stoppen; anschließende Live-Prüfung bleibt eigenständig. Der Wartungsbefehl revalidiert den Plan. Bei aktivem Journal zeigt die Redaktion den tatsächlichen Dateizustand und den Rücknahmebefehl; abweichende Dateien verhindern eine automatische Rücknahme. Inhaltsupdates und Sicherungen bleiben getrennt.

Diese geprüfte Erweiterung ist bewusst **kein allgemeiner Live-Installer**. Sie erlaubt eine ausdrücklich freigegebene Änderung von zwei bis fünf vorhandenen neutralen PHP-Programmdateien (v1), oder zwei bis zwölf ausdrücklich zugelassenen neutralen PHP-Modulen (v2). Ein separates Verfahren zur Installation beliebiger vollständiger Versionen, neuer Dateien, Plugins, Datenmigrationen oder individueller Websites ist weiterhin offen. Die bisherige Einzeldatei-Prüfung in der Redaktion bleibt erhalten.

## Voraussetzungen

- PHP-CLI 8.3+, Git, POSIX-Dateisystem mit atomarem `rename()`, Datei- und Verzeichnis-`fsync()`; normaler lokaler Quell-Checkout von Hybrid CMS. Windows-Dateisysteme sind für diese Korrektur noch nicht freigegeben.
- Sicherheitsgrenze: Updates unter einem normalen, dedizierten POSIX-Benutzerkonto ausführen, **niemals als Root, mit erhöhten Rechten oder per sudo**. Das Konto muss Installations- und `var/`-Verzeichnis, Programmdateien sowie Update-Sperrdatei und Journal selbst besitzen. Verzeichnisse und Programmdateien dürfen für fremde Benutzer weder gruppen- noch weltbeschreibbar sein; Verzeichnisvorfahren müssen vom Installationskonto oder Root kontrolliert sein (systemeigener Sticky-Ordner wie `/tmp` erlaubt). Journal und Sperrdatei sind ausschließlich für den Eigentümer les-/schreibbar (0600). Das CMS lehnt abweichende Besitzer, unsichere Dateirechte sowie nicht prüfbare POSIX-Rechte ab. Prozesse desselben Benutzerkontos und Root bleiben vertrauenswürdig; dieses Verfahren isoliert keine Prozesse mit derselben UID.
- Eigentümer, Gruppe und Rechte der bestehenden Programmdateien müssen unverändert übernommen werden können; keine symbolischen oder harten Links. Das Programm verweigert lokales Überschreiben abweichender Dateien unter `app/`, `bin/`, `config/` oder `public/`.
- In `var/update.json` die bereits unterstützte offizielle Quelle `https://github.com/Thomas-Heisig/hybrid-cms.git`, einen festen Branch oder Tag/Release und den bewusst freigegebenen 40-stelligen Commit unter `approved_commit` eintragen. Das Werkzeug akzeptiert keine alternativen Download-URLs, Credentials oder ungebundene Archive.
- Einen vollständigen geprüften Sicherungsstand der Installation einschließlich Daten und lokaler Einstellungen bereitstellen. Vor tatsächlichem Einspielen den Webserver/PHP-Worker stoppen oder die Website außerhalb des CMS in ein Wartungsfenster versetzen. Mehrere Dateiaustausche sind einzeln atomar, nicht als eine über alle Dateien atomare Transaktion; währenddessen darf keine öffentliche Anfrage ausgeführt werden.

## Vorbereitung und Bedienung

Im Quell-Checkout:

1. `php bin/program-package.php --plan`

   Der Nur-Prüfen-Plan lädt den ausdrücklich freigegebenen Zielcommit aus der festen Quelle und vergleicht exakt die vorhandenen Programmdateien mit dem offiziellen Ausgangscommit. Er liefert JSON mit Quellstand, Zielstand, Dateiliste, vorherigen/neuen SHA-256-Prüfsummen, Größen, Dateimodus und einem installationsgebundenen `fingerprint`. Keine Programmdatei oder Datenbank wird verändert.
2. Nach Prüfung des Plans im bestätigten Wartungsfenster: `php bin/program-package.php --apply <fingerprint> --maintenance-confirmed`

   Erneuter Abruf und Prüfung des Zielcommits und der lokalen Dateien unter derselben Update-Sperre. Nur der identische Plan wird ausgeführt. Die Bestätigung ist eine Bedienvoraussetzung, kein technischer Nachweis abgeschalteter Webserver.
3. `php bin/program-package.php --status`

   Liefert den geprüften Zustand der einzelnen Dateien und die private Rücknahme-ID. Zustände: `patched`, `original`, `unterbrochen` (gemischt), `abweichend` (unbekannte Änderung). Erst wenn alle Soll-Prüfsummen bestätigt sind, kann die Website wieder gestartet werden. PHP-Codecache/Worker nach Start erneuern.
4. Eine tatsächliche Zielsite nach dem Start mit CMS-07 und ihrem kanonischen HTTPS-Host, erwartetem Marker und Detailseiten prüfen. Eine grüne CI ist hierfür nicht ausreichend. Bei Fehler die Website erneut in Wartung setzen.
5. Rücknahme, auch unmittelbar nach Prozessabbruch: `php bin/program-package.php --rollback <id> --maintenance-confirmed`

   Die Rücknahme benötigt weder die Git-Quelle noch eine vorhandene Update-Konfiguration. Sie prüft vor jeder Rücknahme sämtliche Dateien. Bei fremden Änderungen wird nichts überschrieben, bis der Betreiber diese geprüft hat. Nach einem unterbrochenen Rückweg kann die gleiche Rücknahme erneut gestartet werden. Das Journal wird erst nach Rücklesen aller Originale abgeschlossen. Danach Neustart und erneute Zielsite-Prüfung nach CMS-07.

Anwenden verändert nicht `HEAD`, die Datenbankbeschreibung, Datenbankdateien, Medien, Passwörter oder lokale Konfiguration. Weitere Einzel- oder Mehrdatei-Korrekturen bleiben gesperrt, solange das Paket-Rücknahmejournal aktiv ist. Nach der Entscheidung für einen dauerhaften neuen Grundstand ist eine separate, normal geprüfte Quellcode-Installation erforderlich. Nie das Rücknahmejournal von Hand löschen, um einen anderweitigen Updatevorgang zu erzwingen.

## Freigabevertrag im offiziellen Repository

Im freigegebenen Zielcommit muss die reguläre Datei `core-program-package.json` enthalten sein. Beispielstruktur (Platzhalterwerte sind **nicht** verwendbar):

```json
{
  "format": "hybrid-cms-core-package-v1",
  "base": "<40-Zeichen-Commit des offiziellen Ausgangsstands>",
  "files": [
    {"path": "app/calculator.php", "before": "<64-Zeichen-SHA256>", "after": "<64-Zeichen-SHA256>"},
    {"path": "app/format.php", "before": "<64-Zeichen-SHA256>", "after": "<64-Zeichen-SHA256>"}
  ],
  "backends": ["json", "sqlite", "mysql"],
  "data_migration": false,
  "config_change": false
}
```

Der vollständige Git-Diff darf nur diese vorhandenen Programmdateien als Modifikation und die Freigabedatei selbst als Hinzufügung oder Modifikation enthalten; keine unerwarteten, umbenannten, gelöschten oder neu hinzukommenden Programmdateien. Die gemeinsame feste Zulassungsliste der bisherigen Einzelkorrektur umfasst `app/calculator.php`, `app/format.php`, `app/relations.php`, `app/redirects.php` und `app/verification.php`. Das v2-Format `hybrid-cms-core-package-v2` nutzt dieselbe Manifeststruktur, erweitert jedoch nur den Mehrdatei-Bereich um `app/accessibility.php`, `app/classic-metadata.php`, `app/chronology.php`, `app/diff.php`, `app/page-blocks.php`, `app/research.php` und `app/search.php`. V1 und Einzelkorrektur behalten den ursprünglichen Umfang. Grenzen: höchstens 512 KiB je Datei und 2.500.000 Byte insgesamt je altem/neuem Stand, damit das dauerhafte private Rollbackjournal vor dem ersten Schreibzugriff sicher gelesen werden kann. Keine Updates des Update-Programms selbst, Zugangskontrollen, Storage, Backup, Konfiguration, öffentlichen Einstiegspunkten, Zugangsdaten, Daten oder Medien. Alle Programmblobs, Pfade, Prüfsummen und PHP-Syntax werden geprüft.

Vor der Wiederherstellung werden auch die ursprünglichen PHP-Bytes syntaktisch geprüft, Dateieigentum und Journalrechte verifiziert. `php bin/update.php --status` und der Einzeldatei-Bereich melden ein aktives Mehrdatei-Journal ausdrücklich; Rücknahme ausschließlich über das Paket-CLI.

Das Journal `var/core-package-rollback.json` enthält ausschließlich die vorherigen Programmbytes der freigegebenen Pfade, Prüfsummen, Dateiattribute und Installationskennung; es wird vor der ersten Änderung dauerhaft in privatem Bereich gesichert. Einzel- und Mehrdateioperationen benutzen dieselbe Sperre. Update-Protokoll und Rücknahmesicherung dürfen nicht veröffentlicht werden.

## Retest und Grenzen

`python3 tests/program-package.py --backend json --profile v1` oder `--backend sqlite --profile v2` legt eine echte frische CMS-Installation und eine rein synthetische isolierte Git-Quelle an. Der Test prüft vollständige Programmdaten, konkrete alte/neue Prüfsummen, verweigerte stale Plans, zusätzliche Änderungen, Traversal, Symlinks und falsche Hashes, im v2-Profil sechs reale Moduldateien und die Verweigerung von v1-Downgrade, zu großer Gesamtgröße, neuen Dateien, Bootstrap-/Auth-Änderungen und erweiterter Einzelkorrektur, Stop des Prozesses nach einer tatsächlichen atomaren Änderung, Fehler-Rücknahme, Netzwerk-freie Wiederherstellung und Unverändertheit realer Datenbankdateien und synthetischer privater Daten. In der isolierten GitHub-CI werden zusätzlich eine tatsächlich fremdbesessene Sperr- und Journaldatei sowie eine simulierte erhöhte CLI abgelehnt; das Opt-in dafür ist ausschließlich in der CI gesetzt. Das Verhalten auf einer echten gehosteten Zielsite und die vollständige Ein-Klick-Mehrdatei-Installation im Browser werden damit noch nicht bestätigt.

## Entpackte Projektinstallation ohne Git

Ein vertrauenswürdiger Projektadapter kann die neutrale Browser-Prüfung `assets/program-release-preview.js` für den festen Repository-Namen, Paketschlüssel und Dateinamen einbinden. Der Bediener lädt aus **demselben selbst geöffneten, freigegebenen Release** den Versions-/Paketnachweis (JSON bis 4 MiB) und das Programm-ZIP (bis 100 MiB) herunter, wählt beide im Browser aus und prüft Version, Dateigröße und SHA-256 mittels WebCrypto. Nichts wird hochgeladen oder installiert. Das ist keine Signaturprüfung und kein Nachweis der Herkunft eines beliebig gewählten JSON; der bestätigte Projekt-Updateassistent muss seine eigenen Paketprüfungen durchführen. Inhaltspakete und große Backups sind hiervon ausgeschlossen.
