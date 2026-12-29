# Neue Website im Browser einrichten

Für eine **neue, leere Split-Installation** gibt es den geschützten
Einrichtungsassistenten. Bestehende Websites, Konfigurationen, Datenbanken,
Benutzer und Inhalte bleiben unverändert. Das Verfahren ist kein
Passwort-Reset und kein Update oder Umzug.

## 1. Einmalig beim Eigentümer vorbereiten

Der vertrauenswürdige Paket-Ersteller (lokal, außerhalb des Webservers)
erstellt eine leere Distribution aus einem geprüften Git-Stand. Er wählt den
konkreten Hostnamen ohne Port oder Pfad und einen eindeutigen Website-Schlüssel.
Die getrennte Eigentümerdatei muss außerhalb des Website-Verzeichnisses und
Git-Checkouts liegen und darf noch nicht existieren.

```sh
python3 tools/build-split-distribution.py /private/neue-instanz \
  --web-setup-host website.example \
  --web-setup-site-id meine-website \
  --web-setup-key-file /private/eigentuemer-schluessel.txt
```

Der Paket-Ersteller übergibt die Website-Dateien und den einmaligen Schlüssel
**getrennt**. Die Schlüsseldatei enthält einen zufälligen 256-Bit-Code und
bleibt ausschließlich beim Eigentümer; nicht öffentlich teilen, hochladen,
in Git speichern oder in ein Website-Archiv aufnehmen. Unter Linux wird sie
Modus 0600 angelegt; unter Windows muss das lokale Zielverzeichnis von
vornherein durch Eigentümer-ACLs geschützt sein. In der Website liegt nur der
Hash mit Host-, Site- und Ablaufbindung.

Die Freigabe gilt ab Erstellung höchstens 120 Minuten und ist auf
zwölf Versuche begrenzt. Ein bestätigter Browser erhält eine widerrufbare,
15 Minuten gültige Einrichtungssitzung; die Freigabe selbst endet weiterhin
zum ursprünglich festgelegten Zeitpunkt. Nach ihrer Benutzung ist kein
erneutes Einrichten möglich.

## 2. Website beim Hosting einmalig bereitstellen

* Die Domain und ihr gültiges HTTPS-Zertifikat beim Anbieter einrichten.
  Die Domain muss direkt und serverseitig unter genau dem gewählten
  Hostnamen bedient werden. Weiterleitungsheader zählen nicht als TLS-Nachweis.
* Den vorbereiteten Ordner einschließlich der privaten Geschwisterordner
  hochladen. Der tatsächliche Web-Stamm (DocumentRoot) muss `public/` sein.
  `core/`, `private/` und `content-data/` sind Geschwister außerhalb
  des öffentlichen Web-Stamms. Keine Alias-/Symlink-Freigaben dieser Ordner.
* PHP 8.3 oder neuer, [PDO SQLite mindestens 3.26.0 mit geprüften SQL-Funktionen](split-host-requirements.md), mbstring und Sitzungen aktivieren. Der
  PHP-Prozess benötigt Schreibrechte für die neuen privaten Verzeichnisse;
  private Freigabedatei 0600, private Verzeichnisse nicht von anderen Benutzern
  beschreibbar. Dateiübertragungen dürfen die privaten Rechte nicht aufheben.
  Das Hosting muss exklusive Hardlinks und Dateisperren über die neuen
  Zielverzeichnisse unterstützen (der Assistent prüft dies vor der Installation).

Die Zuordnung der Domain, das Zertifikat, die Host-Verzeichnisrechte und
mögliche Server-Aliase sind Aufgaben des Hosting-Anbieters. Der Assistent
ändert keine Providereinstellungen und lockert keine Schutzmaßnahmen.

## 3. Im Browser fertigstellen

1. `https://website.example/setup.php` öffnen. Den Eigentümerschlüssel
   in das Formular eingeben; niemals in die URL.
2. Nach bestätigter Freigabe zeigt die Seite die Voraussetzungen an.
   Website-Name, Sprache und Startdesign auswählen. Den persönlichen Login,
   Anzeigenamen und ein mindestens 16 Zeichen langes Kennwort wählen
   (maximal 72 UTF-8-Bytes wie bei der vorhandenen Eigentümer-Einrichtung).
3. Bewusst bestätigen. Das System legt zwei neue, leere SQLite-Datenbanken,
   Website-Konfiguration, Designauswahl, einen leeren, an den Website-Schlüssel gebundenen Medienkatalog und das erste Administratorkonto an.
   Es wird kein vorhandener Inhalt überschrieben und keine Mail versendet.
   Die Einrichtung wechselt zur regulären Anmeldung; das Kennwort wurde
   nicht in Klartext gespeichert und der Einrichtungszugang ist deaktiviert.
4. Optional im geschützten Administrationsbereich E-Mail einrichten
   (E-Mail → Einstellungen). Die vorhandenen TLS- und
   Berechtigungsprüfungen gelten unverändert. Inhalte und Design lassen sich
   danach auf den normalen Arbeitsflächen bearbeiten.

Es sind nach dem Upload keine Kommandozeilen für die Browser-Installation
nötig. Der bisherige Einrichtungsweg per Kommandozeile bleibt unverändert
verfügbar. Beim ausdrücklich neuen, gestoppten CLI-Erststart vor
jeder Site-Registrierung und ausschließlich mit leeren Datenbanken kann
`php core/bin/initialize-site.php --fresh-media-catalog` verwendet werden.
Das erzeugt denselben echten leeren Medienkatalog; bereits registrierte
Websites, vorhandene Dateien, Medien, Inhalte oder sonstige
Instanzkonfigurationen verweigern diesen Modus. Der normale CLI-Aufruf
für bestehende Import-/Migrationsabläufe bleibt unverändert. Ein fehlender
oder beschädigter Katalog im Bestand muss aus gesicherten Originaldaten
wiederhergestellt werden und wird niemals durch einen leeren ersetzt.

## Unterbrechung und bestehende Installation

Falsche oder abgelaufene Freigaben, eine HTTP-Verbindung, fremde Hostnamen,
unzulässige Verzeichnisse sowie vorhandene Daten oder Benutzer sperren den
Einrichtungszugang. Dies ist beabsichtigt; richten Sie keinen zweiten
Eigentümer desselben Systems darüber ein. Die bestehende Website wird
weiter regulär angemeldet.

Die Vorbereitung erfolgt außerhalb der sichtbaren Instanz. Ein privates
Journal enthält nur die erwarteten Dateihashes; ausschließlich eigene,
unveränderte vorbereitete Dateien werden mit exklusiven Hardlinks
bereitgestellt. Die Website-Konfiguration wird zuletzt aktiviert. Bei einer
Unterbrechung nach Anlage des Journals kann der berechtigte Eigentümer
innerhalb der Freigabezeit den Schritt „Einrichtung fortsetzen“ nutzen.
Bei Ablauf, Fremdänderung, unvollständiger Vorbereitung vor dem Journal
oder unklarem Zustand keine Dateien pauschal löschen: Hosting-Verwalter
prüft die neue isolierte Instanz (einschließlich Journal und Dateirechten)
und verwendet nötigenfalls ein **neues leeres** Zielverzeichnis mit neu
erstelltem Paket. Keine bereits vorhandenen Installationsdaten ersetzen.

Backups und ZIP-Importe dürfen weder aktive Freigaben noch temporäre
Einrichtungsdateien transportieren. Nach erfolgreicher Anlage werden die
Freigabe und temporären Dateien entfernt. Falls die Aufräumphase unterbrochen
wurde, bleibt die installierte Website gesperrt gegen erneute Einrichtung;
ein Verwalter muss die ausschließlich zur Einrichtung gehörenden
temporären Dateien identifizieren, bevor wieder Sicherungen erstellt werden.
