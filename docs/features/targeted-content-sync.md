# Gezielter Inhaltsabgleich zwischen Installationen

**Erste P0.2-Ausbaustufe (29.12.2026):** Weiterleitungszuordnungen und ausgewählte öffentliche Texte zwischen zwei getrennten Installationen derselben Website übertragen. Keine Kopie einer Inhaltsdatenbank, der Programmdateien oder einer privaten Instanz. Der Abgleich funktioniert in beiden Richtungen, weil Quelle und Ziel je Vorgang ausdrücklich gewählt werden. Kein automatischer Netzwerkdienst und keine gemeinsame Datenbank.

## In der Verwaltung

Unter **Inhaltspakete importieren → Gezielter Abgleich** oder **Weiterleitungen → Zuordnungen abgleichen**. Nur Administratoren dürfen diese Ansicht benutzen. Bestehende Einzelbearbeitung und der bisherige Import neuer Inhaltsentwürfe bleiben verfügbar.

### A. Alte Adressen direkt an den richtigen veröffentlichten Beitrag binden

1. **Zielinstallation** (diejenige, die später die Änderung erhalten soll): Mit Filter bzw. eindeutigen IDs maximal 100 Altadressen auswählen, Export ausdrücklich bestätigen. JSON herunterladen.
2. **Quellinstallation** (mit gewünschter, bereits korrekt eingetragener Zuordnung): Dieses Ausgangspaket unter „Änderungspaket ableiten“ einlesen. Nur die tatsächlich abweichenden, eindeutig veröffentlichten und gelisteten Ziele werden in ein Delta geschrieben. Eine übereinstimmende Zeile wird übersprungen; eine private, nicht öffentliche, fehlende oder nicht eindeutig identifizierte Zuordnung verhindert die ungesicherte Ableitung.
3. **Zielinstallation**: Delta-Datei unter „Nur prüfen“ öffnen. Als übernehmbar bezeichnete Zeilen haben einen nachweislich unveränderten Ausgangsstand. Bereits übernommene Zeilen erzeugen keine zweite Änderung. Konflikte bleiben sichtbar, können nicht ausgewählt oder automatisch überschrieben werden. Den richtigen Inhalt verlinkt die Vorschau direkt.
4. Auswahl einzeln prüfen, ausdrücklich die öffentlichen Weiterleitungsänderungen bestätigen und übernehmen. Alle ausgewählten Zuordnungen werden in einer Inhaltsdatenbank-Transaktion geschrieben oder keine. Danach den Linkaudit erneut ausführen.

Das Basispaket enthält nur Site-Kennung, 32-stellige Redirect-IDs, den SHA-256 der unveränderlichen Importidentität und jeweils die bisherige Status-/Ziel-ID. Das Delta enthält zusätzlich die gewünschte direkte Ziel-ID. Alte Pfade, ursprüngliche Importziele, Herkunft, Zeitstempel und historische Inhalte bleiben byteweise unverändert; sie werden nicht im Paket mitgegeben. Keine Löschung, keine neue Altadresse, keine automatische Aufhebung einer Zuordnung. Öffentliche Zieladressen werden aus der **tatsächlich veröffentlichten** Fassung des Zielsystems bestimmt, nicht aus importierten Slugs.

Die Baseline muss vom Zielsystem kommen. Der SHA-256 bindet die Importidentität; er ist keine Authentizitätssignatur fremder Dateien. Administratoren dürfen nur bekannte Paketquellen verwenden. Keine Zugangsdaten, Rechtekorrespondenz, private Artikel, Mail, Personen- oder Mediendaten in diese JSON-Dateien aufnehmen.

### B. Öffentliche Beitragstexte bezogen auf die echte Ausgangsfassung abgleichen

1. Auf der Zielinstallation die bereits veröffentlichte gelistete Fassung über die [optionale Git-Redaktion](git-editorial-option.md) exportieren.
2. Auf der Quellinstallation mit aktivierter Git-Redaktionsoption unter „Änderungspaket ableiten“ verwenden. Das System übernimmt aus der aktuell veröffentlichten Quellfassung nur Titel, Kurztext sowie einen portablen Klar-/Strukturtext, sofern der Ziel-Export dieses Feld enthält. Es ändert nicht Ausgangsversion und Ausgangs-Hash des Zielsystems.
3. Auf der Zielinstallation das Text-Vorschlagspaket in der **Git-Redaktion** vergleichen. Damit wird die tatsächliche frühere öffentliche Ausgangsversion im Zielsystem überprüft; neuere Entwürfe und Feldkonflikte bleiben sichtbar.
4. Nur die gewünschten Felder in eine **neue Arbeitsfassung** übernehmen, anschließend im normalen Editor prüfen. Öffentliche Artikel werden durch diesen Vorgang niemals automatisch veröffentlicht. Medien oder nicht portable Funktionsblöcke werden nicht transportiert; dafür bleiben die bestehenden CMS-Funktionen verantwortlich.

## Vertrauens- und Konfliktgrenzen

- Gleiches Site-ID und identische Importidentität, gültiger Ausgangsstatus und tatsächliches eindeutiges öffentliches Ziel vorausgesetzt.
- Vorschau ist an Session, Administrator, SHA-256 der Paketbytes und Fingerprint der konkret angezeigten Zielinformationen gebunden; Gültigkeit 15 Minuten. Änderung seit Vorschau erfordert erneuten Vergleich. Fremde/mehrdeutige Altadressen oder private/abgelaufene Ziele niemals aktivieren.
- Schreibtransaktion wiederholt alle Prüfungen. Bei konkurrierender Änderung, einem ungültigen ausgewählten Datensatz oder einem Datenbankfehler Rollback des gesamten ausgewählten Redirect-Batches. Es wird kein Inhalts- oder Versionsdatensatz gelöscht oder überschrieben.
- Das bestehende separate CMS-Audit hält vor der Datenänderung die Absicht und die alten/neuen Ziel-IDs fest. Nach Commit wird die Durchführung bestätigt. Bei Fehler der abschließenden Audit-Buchung wird genau dieser Zustand gemeldet, keine stillschweigende erneute Anwendung.
- Kein Zugriff auf GitHub, FTP, externe Dienste oder beliebige Dateien aus einem Webrequest; JSON-Import maximal 1 MiB, keine PHP/SQL/Shell-Ausführung. Übertragung kann lokal oder via privaten, geprüften Git-Paketordner erfolgen; veröffentliche nicht versehentlich ganze Datenbanken.
- Rollen, private Datenbereiche, Uploads, Medienrechte und Datenbankschemata werden niemals übertragen.

## Test und noch offene P0.2-Ausbaustufen

```sh
python3 tests/targeted-content-sync.py
```

Der Test in einer mit Tests materialisierten Split-Distribution startet zwei getrennte synthetische CMS-Instanzen per lokalem HTTP. Er prüft Querübernahme, Quell- und Zielintegrität, Konflikte bei konkurrierender Zuordnung und geänderter Vorschau, falsche Site, manipulierte Paketdaten, abgelehnte private/mehrdeutige Ziele, CSRF, Audit und unveränderte Importdaten, idempotenten Abgleich sowie öffentliche Textübernahme ausschließlich als neuen Entwurf.

Offen bleiben direkte, gegenseitig authentifizierte Peer-Verbindungen und automatischer Austausch ausdrücklich ausgewählter Datensätze, revisionsbezogene Medien-/Rechteketten, weitere versionierte strukturierte Felder, Beziehungen und neue/gelöschte Inhalte mit Konfliktregeln, sichere Abnahmekopie und Standorttests. Die alte Datenbank wird dafür **nicht** ersetzt. Eine echte Website muss separat aktualisiert werden; eine grüne Core-CI allein korrigiert alte produktive Daten nicht.
