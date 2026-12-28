# Redaktion und Betrieb mit dem Split-CMS

Diese Anleitung gilt für die neue, getrennte [Split-Distribution](../architecture/split-distribution.md),
erkennbar an der Redaktionsnavigation **Inhaltsliste** sowie **Editor & Fassungen**.
Die älteren Anleitungen für die bisherige Distribution bleiben als
Kompatibilitätsdokumentation bestehen.

## Inhalte in einem gemeinsamen Modell

- **Inhaltsliste:** Seiten, Beiträge, Orte, Themen, Kategorien und weitere
  Inhaltstypen mit Suche, Filter und Status auf derselben Datenbasis finden.
- **Editor & Fassungen:** Ein Inhalt hat eine stabile Identität, einen
  Inhaltstyp sowie getrennte Arbeits- und Veröffentlichungsfassungen.
  Änderungen an einem Entwurf verändern den öffentlichen Inhalt nicht.
  Frühere Fassungen bleiben nachvollziehbar.
- **Seitendarstellung:** [Layout einer Inhaltsfassung](../features/content-layout.md)
  bearbeiten, einschließlich Leseseite, Übersicht und Bibliografie mit Suche
  und Buchstabenregister. Unbekannte ältere Layoutwerte bleiben erhalten;
  Gestaltung ändert weder Rolle noch globales Theme und wird mit der Fassung versioniert.
- **Verknüpfungen:** Themenzugehörigkeit, verwandte Inhalte und Quellen
  als Beziehungen zu konkreten CMS-Inhalten erfassen; bisherige native
  Typen `belongsTo`, `relatedTo` und `cites` behalten ihre Bedeutung.
- **Freigabe:** Entweder veröffentlichen oder zuerst zur Prüfung übergeben,
  abhängig von der Instanzkonfiguration. Admin- und Redaktionskonten haben
  unterschiedliche Rechte. Freigabestatus, Publikationszeitpunkt und
  Bildrechte sind unabhängig von der Bearbeitung.
- **Chronologie:** Ereignisdatum exakt oder als belegte Näherung eintragen,
  beispielsweise „um 860“ oder „im 19. Jahrhundert“. Unbekannte Datierungen
  bleiben unbekannt. Die Zeitreise sortiert nach Ereignisdatum, nicht nach
  dem Zeitpunkt der Veröffentlichung.

## Gestaltung und Medien

Im Bereich **Website-Bausteine** Navigation, Fußbereich und Startseitenkarten
verwalten. Unter **Themes** ein Design auswählen und konfigurieren, seine
Live-Vorschau prüfen und die gewünschte Fassung aktivieren. Heimatatlas
unterstützt eine eigene [Template-Struktur mit Zeitreise](../features/heimatatlas-template-engine.md).
Statische Vorschauabbildungen sind optional; die aktuelle Vorschau nutzt
die tatsächlichen Inhalte und Einstellungen.

Über **Medien** Dateien, Titel, Alt-Text, Urheber, Lizenz und Verwendungsorte
bearbeiten. Eine veröffentlichte Fassung zeigt nur zulässige, freigegebene
Medien. Fehlende Rechte dürfen nicht mit einer bloßen Dateizuordnung ersetzt
werden.

## Sichere Wartung

- **Sicherung und Wiederherstellung:** Die beiden SQLite-Datenbanken haben
  getrennte Zuständigkeiten. Eine konsistente externe Sicherung muss
  vollständig und in einer neuen Instanz wiederherstellbar sein, bevor
  bestehende Daten ersetzt werden.
- **MCP-Zugang:** [Einrichtung, OAuth, Widerruf und Rollen](../features/mcp-split-maintenance.md).
  Es gibt kein gemeinsames Standardpasswort und keine im Repository
  hinterlegten Zugangstokens. Der Zugang arbeitet mit begrenzten Rollen und
  Berechtigungen. Keine Code- oder Shell-Ausführung über die Redaktion.
- **Programmstand:** Der neutrale Core wird unter `core/` gepflegt; die
  erzeugte Distribution trennt Programmdateien von Projektinhalten und
  privaten Laufzeitdateien. Der exakte Git-Abgleich ist ein eigener
  Prüfschritt; ein verdecktes Überschreiben des Inhaltsbestandes ist
  unzulässig.

Die neue Distribution ist noch nicht der vollständige Ersatz aller
bisherigen Betriebsfunktionen. Offene Aufgaben werden in der
[Roadmap](../roadmap/TODO.md) geführt.

## Beschleunigte Redaktion

Die Inhaltsliste, die erweiterte Inhaltsübersicht und das Dashboard ermitteln zuerst einmal die neueste Fassung pro Inhalt und wenden erst danach ihre bisherigen Filter an. Sortierung, Seitenumfang, Rollen und Veröffentlichungsstatus ändern sich dadurch nicht.

Ein einzelner authentifizierter Medienabruf prüft gezielt das angeforderte Medium und seinen aktuellen Datenbankstatus, statt alle Upload-Metadaten zu laden. Nach Authentifizierung und Statusprüfung wird die Sitzung freigegeben, damit parallele Vorschauen einander nicht unnötig blockieren. Private Medien bleiben ohne Browser-Cache; Dateiprüfsummen, MIME-Prüfung, Rollen und Papierkorb bleiben wirksam. Die vollständige Medienübersicht prüft weiterhin den ganzen Katalog. Tests decken auch fehlende Datenbank, beschädigte Dateien, Kollisionen und unbefugte Abrufe ab.

