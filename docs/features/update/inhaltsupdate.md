# Inhaltsupdates prüfen und als Entwürfe übernehmen

Der Einstieg liegt in der Redaktion unter **Betrieb & Sicherheit → Inhaltsupdates**. Installationen können den Bereich in einer gemeinsamen Betriebsansicht gruppieren. Inhaltsupdates, Programmupdates und Sicherungen bleiben getrennte Abläufe.

In der angemeldeten Redaktion **Inhaltsupdates** öffnen. **Neue Beiträge als Entwürfe anlegen** lädt mit einem Klick genau das freigegebene GitHub-Paket und übernimmt nur freie Adressen. **Nur prüfen** zeigt eine unverbindliche Vorschau. Sehr wichtig: Bestehende Beiträge, auch zurückgezogene oder nur intern gespeicherte, sowie geschützte Adressen (strukturierte Beiträge und bekannte Weiterleitungen) werden übersprungen. Nichts wird veröffentlicht, überschrieben, zurückgezogen oder gelöscht. Die frühere Adresse `admin-content-update.php` leitet weiter zum gemeinsamen Arbeitsbereich.

Dateien aus einer anderen Quelle über **JSON-Paket manuell prüfen** laden und den geprüften Stand ausdrücklich mit **Neue Beiträge aus dieser Datei als Entwürfe anlegen** übernehmen. Bei einer fehlerhaften Datei bleibt der letzte erfolgreiche Prüfbericht erhalten. Prüfung und Übernahme sind getrennt: Vor jeder Übernahme wird unter der Schreibsperre der aktuelle Stand geprüft. Der private Übernahmebericht unterscheidet angelegte und übersprungene Adressen. Er nennt Zeit und Paketprüfsumme; im Fehlerfall findet keine teilweise Übernahme statt. Ein wiederholter Klick legt keine Dubletten oder zusätzlichen Fassungen an.

Der Backup-Import ist getrennt und verwendet dieses Format nicht.

## GitHub-Quelle einmal freigeben, je Paketversion festlegen

Auf dem Host außerhalb von `public/` in `var/content-update-source.json` hinterlegen:

```json
{
  "repository": "beispiel/inhalte",
  "commit": "0123456789abcdef0123456789abcdef01234567",
  "path": "daten/inhalte.json",
  "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
}
```

Die Beispielwerte sind Platzhalter. Für jede neue freigegebene Fassung den vollständigen Git-Commit und den SHA-256 **der konkreten Datei im Commit** von einem eigenen, vertrauenswürdigen Rechner eintragen. Branch-Namen, frei eingebbare Netzadressen, Redirects und Tokens sind nicht erlaubt. GitHub muss die Datei öffentlich unter seinem festen Raw-Host bereitstellen; echte private Inhalte dürfen nicht dafür in ein öffentliches Repository kopiert werden. Serverseitig ist PHP-cURL nötig. Kann die Installation die Verbindung nicht selbst sicher öffnen, bleibt das manuelle Einlesen möglich. Es gibt keinen unbeaufsichtigten Download oder automatischen Wechsel auf eine neue Paketversion.

## Dateiformat

```json
{
  "format": "hybrid-cms-content-update-v1",
  "entries": [
    {
      "slug": "beispiel",
      "title": "Ein Beispiel",
      "excerpt": "Kurzer Überblick",
      "body": "Nur Text oder CMS-Blocksyntax.",
      "type": "post",
      "body_format": "plain"
    }
  ]
}
```

Die Datei ist maximal 1 MiB groß und enthält maximal 250 klassische Einträge (Typ `page`, `post` oder `project`; Format `plain` oder `structured`). Das Paket enthält keine Passwörter, Installationsdaten, Medien-Dateien, Theme-Konfiguration, Löschanweisungen, Publikationsflags oder ausführbare Erweiterungen. Die Vorschau führt den Renderer nicht aus und verarbeitet kein Paket-Markup als Roh-HTML. Daten liegen nur außerhalb des Webroots. Nach der Vorschau darf die Redaktion die vorbereitete Generation auswählen; eine veraltete Prüfgeneration wird nicht geladen. Der letzte Prüfbericht und der Übernahmebericht sind nur für Administrationsanmeldungen erreichbar.

## Transaktion und Grenzen

- JSON verwendet den exklusiven Content-Lock und eine einmalige atomare Ersetzung des normalen JSON-Speichers; ohne neue Einträge bleibt der Dateistand unverändert.
- SQLite und MariaDB verwenden die native redaktionelle Speichertransaktion und dieselbe SQL-Sperre wie andere Bearbeitungen. Ein Schreibfehler an einem späteren Eintrag rollt alle zuvor eingefügten Einträge derselben Aktion zurück.
- Die angelegten Entwürfe und ihre ersten Fassungen sehen in der Redaktion aus wie andere Entwürfe und bleiben aus der öffentlichen Website, API, Suche und Export ausgeschlossen. Veröffentlichung bleibt eine getrennte Aktion.
- Vorhandene lokale Daten, Einstellungen, Medien und Zugangsdaten sind nicht Teil des Pakets. Abweichende Inhalte an bestehenden Adressen bleiben zur manuellen Redaktion. Gleiches gilt für eine kontrollierte Aktualisierung vorhandener Entwürfe mit Versionsabgleich; die automatische Übernahme bietet sie bewusst nicht an.
