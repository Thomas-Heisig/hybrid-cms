# Hybrid CMS: Hilfe

**Neue Split-Distribution:** [Redaktion und Betrieb im Split-CMS](split-redaktion.md).
Die nachfolgenden Bedienwege für klassische und strukturierte Inhalte
beschreiben die bisherige Distribution; die Split-Instanz verwendet ein
gemeinsames Inhaltsmodell und einen einheitlichen Editor.

- [CMS-02 · Barrierefreiheitscheck verwenden](../features/cms-02/cms-02-readme.md)
- [HTML-Freigabecheck verwenden](freigabecheck-readme.md)
- [Manuelle Freigabecheckliste](freigabecheck.md)
- [Redaktioneller Leitfaden mit bebilderten Bedienwegen](redaktion.md)
- [Inhalte finden und Websites überblicken](redaktionsbereiche-und-portfolio.md)
- [Kontakt-Eingang einrichten und verwenden](../features/cms-18-contact-inbox.md)
- [Öffentliche Links und Weiterleitungen prüfen](../features/querschnitt/q-03-linkpruefung.md)
- [Mehrdatei-Programmkorrekturen prüfen und zurücknehmen](../features/update/programmpaket-readme.md)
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
| **Strukturierte Inhalte** | Leistungen, Referenzen, Projekte, Kapitel, Quellen und Themen einschließlich Beziehungen, Kartenbild und Kartenziel pflegen. |
| **Medienbibliothek** | Bilder und PDFs hochladen, Metadaten pflegen, Vorschau öffnen sowie Medien veröffentlichen oder zurückziehen. [Anleitung](../features/cms-09/cms-09-readme.md) |
| **Kontakt-Eingang** | Optionales öffentliches Kontaktformular aktivieren, private Anfragen lesen und gezielt löschen. [Anleitung](../features/cms-18-contact-inbox.md) |
| **Weiterleitungen** | Alte Adressen mit veröffentlichten Zielen verbinden. |
| **Sicherung** | Backup herunterladen oder unter **Speicherwechsel vorbereiten** den Offline-Befehl anzeigen. Die Oberfläche führt den Wechsel nicht aus. |
| **Erweiterungen** | Lokale Katalogeinträge installieren, aktivieren, deaktivieren oder entfernen. [Anleitung](../features/extensions/erweiterungen.md) |
| **Rechner und Tabellen** | Bei aktiviertem CMS-17 Definitionen anlegen und mit Beispieldaten prüfen. [Anleitung](../features/cms-17/cms-17-readme.md) |
| **Website prüfen** | Eine konfigurierte Website nach Veröffentlichung prüfen. Der Knopf löst kein Deployment aus. |

## Demo oder eigenes CMS?

- Die [öffentliche GitHub-Pages-Demo](https://thomas-heisig.github.io/hybrid-cms/) zeigt fertige Seiten mit fiktiven Inhalten. Dort gibt es keinen Login, keine Redaktion und keine schreibende Datenbank.
- Für Redaktion und Speicher braucht es PHP. Nur `public/` darf der Dokumentenstamm sein; `var/`, `app/`, `bin/` und Backups bleiben außerhalb.
- [Chronologie und Quellen](../features/cms-11/cms-11-readme.md): Ereignis, Quelle und redaktionelle Einordnung getrennt pflegen und nach Veröffentlichung durchsuchen.
- [Forschung und Kennzahlen](../features/cms-12/cms-12-readme.md): Ist-Werte, Modellprojektionen, Methoden, Kennungen und Quellen getrennt pflegen.
- Die [öffentliche Lese-API](../api/content-api.md) und [Schema.org-Daten](../api/structured-data.md) müssen bewusst eingerichtet werden. Sie veröffentlichen keine Entwürfe.

[Deployment und bestätigter Live-Stand](../deployment.md)

## Öffentliche Inhalte finden

- **Inhalte** öffnet den [Katalog](../features/cms-08/typfilter.md) für strukturierte Inhalte. Typ und Thema kombinieren; die Trefferzahl gilt für die Schnittmenge. **Alle anzeigen** bzw. **Alle Themen** setzt den jeweiligen Filter zurück. Die Pages-Demo bietet nur den Typfilter.
- **Suche** findet veröffentlichte Seiten, Beiträge und strukturierte Inhalte über Titel und Text. Ab zwei Zeichen suchen oder nur ein Thema wählen. Der Themenfilter erfasst strukturierte Zuordnungen; klassische Seiten haben diese nicht. [Suchhilfe](../features/querschnitt/q-01-suche-readme.md)
- **Rechner und Tabellen** erscheinen öffentlich nur bei aktivem CMS-17 und veröffentlichten Definitionen. Anders als bei Seiten und strukturierten Inhalten gilt der gewählte Status beim Speichern sofort.

## Häufige Fragen

**Eine gespeicherte Seite fehlt öffentlich:** Status und Seitenadresse kontrollieren, dann den direkten Link ohne Anmeldung öffnen.

**Beim Speichern wurde die Fassung abgelehnt:** Jemand hat den Inhalt seit dem Öffnen verändert. Den Text zuerst außerhalb des Formulars für den Vergleich sichern, den Eintrag neu laden und die Änderungen bewusst zusammenführen.

**Der Speicher soll gewechselt werden:** Die Auswahl nicht in `var/storage.json` umstellen. Den [Sicherungs- und Speicherwechsel aus CMS-06](../features/cms-06/cms-06-readme.md) verwenden: Daten und Konfiguration getrennt sichern, eine Wiederherstellung an einem leeren Testziel prüfen und erst dann im Wartungsfenster umstellen.

**Kopf- oder Fußzeile soll mitscrollen:** In der PHP-Serverumgebung `CMS_STICKY_HEADER=0` bzw. `CMS_STICKY_FOOTER=0` setzen. Das betrifft die öffentliche Website, nicht die Redaktion oder die bereits gebaute Demo.

**Eine Erweiterung fehlt oder erscheint falsch:** Unter **Erweiterungen → Status** nach einer Meldung sehen. Die [Erweiterungshilfe](../features/extensions/erweiterungen.md#sicherung-und-fehlersuche) erklärt Katalog, Prüfsummen und Wiederherstellung.

**Kartenbild ist nicht sichtbar:** Prüfen, ob das Medium veröffentlicht ist und im strukturierten Inhalt die richtige Medien-ID verwendet wird. Medienentwürfe sind auch über direkte Datei-Adressen nicht öffentlich abrufbar. [Medienbibliothek](../features/cms-09/cms-09-readme.md)

**Rechner-Arbeitsbereich fehlt:** Installation und Aktivierung laut [CMS-17-Leitfaden](../features/cms-17/cms-17-readme.md) prüfen. Die statische Demo hat keinen Rechner.

Geplantes steht in der [Roadmap](../roadmap/TODO.md).
