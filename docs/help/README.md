# Hybrid CMS: Hilfe

- [CMS-02 · Barrierefreiheitscheck verwenden](../features/cms-02/cms-02-readme.md)
- [HTML-Freigabecheck verwenden](freigabecheck-readme.md)
- [Manuelle Freigabecheckliste](freigabecheck.md)
- [Redaktioneller Leitfaden mit bebilderten Bedienwegen](redaktion.md)
- [Fehlerdiagnose und Support](fehlerdiagnose.md)
- [Beitragsleitfaden](beitragen.md)

## Erste Schritte

1. [Eigene Instanz einrichten](../../README.md#lokaler-start). Bei der **Ersteinrichtung** [JSON, SQLite oder MySQL/MariaDB](../../README.md#speicherwahl-bei-einer-neuen-installation) wählen. Der Start mit SQLite benötigt keinen Datenbankserver.
2. In der eigenen Installation `admin.php` öffnen und das bei der Einrichtung gesetzte Passwort verwenden. Ein Standardpasswort gibt es nicht.
3. In der Übersicht **Seiten & Beiträge** wählen, dann **Neuer Entwurf**. Dort Titel, Seitenadresse und Inhalt eintragen und zunächst als **Entwurf** speichern. Entwürfe erscheinen nicht öffentlich. Die Redaktion ist als eigenes Backend mit Seitenleiste, Übersicht mit Kennzahlen und getrennten Arbeitsbereichen aufgebaut; die öffentliche Website nutzt weiterhin ihr eigenes Layout.
4. Zum Veröffentlichen den Eintrag öffnen, **Veröffentlicht** wählen und speichern. Danach die öffentliche Seite in einem privaten Browserfenster prüfen. Zum Zurückziehen eines **klassischen** Inhalts die eigene Aktion **Veröffentlichung zurücknehmen und als Entwurf speichern** wählen. Nur den Arbeitsentwurf zu speichern, lässt die bisherige Fassung online. Für **strukturierte Inhalte** gibt es die getrennten Schritte **Als Arbeitsentwurf speichern**, **Gespeicherten Arbeitsentwurf veröffentlichen** und **Öffentliche Fassung zurückziehen**. Die öffentliche Fassung einschließlich ihrer Beziehungen bleibt bis zur Freigabe unverändert.

## Wo finde ich was?

| Seitenleiste | Aufgabe |
| --- | --- |
| **Übersicht** | Inhalt, Status und Einstieg in die Arbeitsbereiche. |
| **Seiten & Beiträge** | Klassische Inhalte bearbeiten, Vorschau öffnen, Fassungen vergleichen und veröffentlichen. |
| **Strukturierte Inhalte** | Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen sowie deren Beziehungen pflegen. |
| **Weiterleitungen** | Alte Adressen mit veröffentlichten Zielen verbinden. |
| **Sicherung** | Speicher und Sicherungsstatus prüfen. Einen Speicherwechsel erst nach einem getesteten Export und Import durchführen. |
| **Erweiterungen** | Lokale Katalogeinträge installieren, aktivieren, deaktivieren oder entfernen. [Anleitung](../features/extensions/erweiterungen.md) |
| **Website prüfen** | Eine konfigurierte Website nach Veröffentlichung prüfen. Der Knopf löst kein Deployment aus. |

## Demo oder eigenes CMS?

- Die [öffentliche GitHub-Pages-Demo](https://thomas-heisig.github.io/hybrid-cms/) zeigt fertige Seiten mit fiktiven Inhalten. Dort gibt es keinen Login, keine Redaktion und keine schreibende Datenbank.
- Für Redaktion und Speicher braucht es PHP. Nur `public/` darf der Dokumentenstamm sein; `var/`, `app/`, `bin/` und Backups bleiben außerhalb.
- Die [öffentliche Lese-API](../api/content-api.md) und [Schema.org-Daten](../api/structured-data.md) müssen bewusst eingerichtet werden. Sie veröffentlichen keine Entwürfe.

[Deployment und bestätigter Live-Stand](../deployment.md)

## Öffentliche Inhalte filtern

In der öffentlichen Navigation **Inhalte** öffnen und beispielsweise **Projekte** oder **Referenzen** wählen. Die Trefferzahl gilt nur für die gewählte Liste; **Alle anzeigen** setzt den Filter zurück. Entwürfe und zurückgezogene Inhalte werden nicht angezeigt. **Themen** bleibt eine eigene Übersicht. In der GitHub-Pages-Demo funktioniert der Filter über vorbereitete Seiten mit Beispieldaten.

[Typfilter in PHP und in der Demo prüfen](../features/cms-08/typfilter.md).

## Häufige Fragen

**Eine gespeicherte Seite fehlt öffentlich:** Status und Seitenadresse kontrollieren, dann den direkten Link ohne Anmeldung öffnen.

**Beim Speichern wurde die Fassung abgelehnt:** Jemand hat den Inhalt seit dem Öffnen verändert. Den Text zuerst außerhalb des Formulars für den Vergleich sichern, den Eintrag neu laden und die Änderungen bewusst zusammenführen.

**Der Speicher soll gewechselt werden:** Die Auswahl nicht in `var/storage.json` umstellen. Den [Sicherungs- und Speicherwechsel aus CMS-06](../features/cms-06/cms-06-readme.md) verwenden: Daten und Konfiguration getrennt sichern, eine Wiederherstellung an einem leeren Testziel prüfen und erst dann im Wartungsfenster umstellen.

**Kopf- oder Fußzeile soll mitscrollen:** In der PHP-Serverumgebung `CMS_STICKY_HEADER=0` bzw. `CMS_STICKY_FOOTER=0` setzen. Das betrifft die öffentliche Website, nicht die Redaktion oder die bereits gebaute Demo.

**Eine Erweiterung fehlt oder erscheint falsch:** Unter **Erweiterungen → Status** nach einer Meldung sehen. Die [Erweiterungshilfe](../features/extensions/erweiterungen.md#wenn-etwas-fehlt) erklärt Katalog, Prüfsummen und Wiederherstellung.

Weitere Hilfe zu Medien, Suche und Rollen hier ergänzen, sobald diese Funktionen tatsächlich verfügbar sind. Geplantes steht in der [Roadmap](../roadmap/TODO.md).
