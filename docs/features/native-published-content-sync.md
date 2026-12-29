# Nativer, gezielter Austausch veröffentlichter Inhalte (Eigentümer-CLI)

Eine optionale Offline-Erweiterung des bisherigen [gezielten Inhaltsabgleichs](targeted-content-sync.md). Sie ist **kein automatischer Web-/FTP-Abgleich**, kein allgemeiner Datenbankimport und nicht über HTTP/MCP erreichbar. Sie erhält stabile Inhalts- und Versions-IDs und übernimmt öffentliche Beiträge, Chronikdaten (inklusive vorhandener Datierungsgenauigkeit), Themen, öffentliche strukturierte Felder, verifizierte Quellenbezüge sowie zulässige öffentliche Beziehungen. Die aktuelle öffentliche Quellfassung bestimmt den Inhalt; alte **lokale** Fassungen bleiben erhalten. Nicht veröffentlichte Quellfassungen werden weder gelesen noch exportiert.

## Ablauf

1. Als Eigentümer auf der späteren **Zielinstanz** den Ausgangsstand für höchstens 100 ausdrücklich bestimmte Inhalts-IDs erfassen (keine Vollbestandsauswahl):
   ```sh
   php core/bin/sync-published-content.php baseline CONTENT_ID_1 CONTENT_ID_2 > baseline.json
   ```
   Die Datei enthält keine Texte, sondern Site, stabile erwartete IDs und Fingerabdrücke. Fehlende IDs sind ausdrücklich als fehlend markiert. Neuere lokale Entwürfe, offene Altentwürfe, archivierte/nicht veröffentlichte/gelöschte oder ablaufende Inhalte blockieren die Auswahl.
2. Dieselbe Datei auf der autoritativen **Quellinstanz** mit nachweislich öffentlicher Fassung verwenden:
   ```sh
   php core/bin/sync-published-content.php export baseline.json > delta.json
   ```
   Der Export vergleicht vorhandene unveränderliche Ausgangsfassungen nach ID und Hash; aktuelle öffentliche Fassung nach nativer Publikationslogik und `splitPublishedPages`. Die erstellte Prüfsumme ist eine Integritätsprüfung, keine digitale Herausgebersignatur. Nur kontrollierte, bekannte Paketquellen verwenden; die Prüfsumme unabhängig am Eigentümerterminal festhalten. Beide Installationen müssen für den Abgleich ruhen, besonders wenn externe Medienprüfdateien bearbeitet werden.
3. Datei zurück zur Zielinstanz und zunächst **nur prüfen**:
   ```sh
   php core/bin/sync-published-content.php preview delta.json
   ```
   Exitcode 0 = keine Konflikte, 2 = Konflikte, 1 = ungültiges/verweigertes Paket. Vorschau enthält je ID add/update/already/conflict, Beziehungen, Evidenz, Anzahl zusätzlich erhaltener lokaler öffentlicher Kanten und Konfliktgründe. Das Paket ist keine vollständige Spiegelung, falls lokale zusätzliche Kanten bestehen. Fehlende öffentlich definierte Felder, externe Quellen/Beziehungspartner, Rechte-/Dateiabweichungen, Adress-, ID- oder Versionskonflikte werden nicht automatisch repariert. Auf der Zielinstanz müssen diese geprüft und behoben werden.
4. Nur nach unabhängiger Kontrolle von **genau diesem** Paket, stabilen erwarteten Quellversions-IDs, Vorschau und Sicherung – als aktiver lokaler Administrator ausdrücklich bestätigen:
   ```sh
   php core/bin/sync-published-content.php apply delta.json --actor=ADMIN_ID --confirm=SHA256
   ```
   Eine `BEGIN IMMEDIATE`-Transaktion überprüft die Vorschau erneut, fügt ausgewählte fehlende Inhalts-IDs sowie die geprüften neuen veröffentlichten Fassungen/Kanten ein, prüft Fremdschlüssel und die echte öffentliche Zielprojektion samt Medien erneut und schreibt vollständig oder gar nicht. Weder alte Beiträge noch Kanten werden gelöscht. Die Admin-Auditspur dokumentiert Absicht und Abschluss getrennt; bei fehlendem Abschlussaudit nicht blind erneut anwenden. Wenn das Ziel separate redaktionelle Freigaben erzwingt, muss die normale lokale Freigabe genutzt werden; der Operator verweigert direkte Publikation.
5. Native Links und öffentliche Ausgabe prüfen. Erst dann darf ein geprüftes öffentliches Datenpaket (keine DB) im dafür vorgesehenen **privaten Website-Repository** abgelegt werden. Git-Programm-Sync selbst aktualisiert die Inhaltsdatenbank nicht. Die Quell- und Zielinstallation sind getrennt und nicht dauerhaft gekoppelt.

Für ältere kompatible Installationen mit unverändertem Core kann dieselbe geprüfte PHP-Datei auch außerhalb des Webroots als temporäre Eigentümerdatei ausgeführt werden: `CMS_INSTANCE_ROOT=/sicher/absoluter/instanzpfad php /sicher/operator/sync-published-content.php …`. Niemals unter `public/` ablegen. Die echte native Instanz wird über ihren Core geladen, nicht über ein fremdes Schema. Entfernen der temporären Datei nach Eigentümerwartung ist möglich; die Betriebsdaten bleiben erhalten. In Windows PowerShell den Pfad zuvor über `$env:CMS_INSTANCE_ROOT = 'F:\\…'` wählen.

## Bewusste Grenzen

- Exportiert nur gelistete, dauerhaft aktuelle, tatsächlich veröffentlichte Inhalte der ausgewählten Site. Keine Entwürfe, nicht gelisteten, geschützten oder ausgelaufenen Texte, privaten Recherchefelder/Mails/Konten/Zugänge, Auditdaten oder kompletten Datenbankdateien. Baseline-Fingerabdrücke sind ausschließlich gegenseitige Änderungswächter; sie enthalten keinen Klartext geschützter Felder.
- Textformat Klar-/Strukturtext ohne dynamische Funktionsblöcke; unterstützte Standard-Lese-/Themenrollen. Nur geprüfte native Zeit-, Themen- und Layoutangaben. Unbekannte Metadaten, die auf der Quelle seit der Ausgangsfassung geändert wurden oder bei neuen IDs vorliegen, werden nicht unkontrolliert kopiert. Sie blockieren den Export zur gesonderten Prüfung. Unveränderte unbekannte Metadaten bestehender Zielinhalte und lokal vertrauliche Felder bleiben lokal erhalten. Lokale Felddefinitionen werden nicht überschrieben; keine Änderung von Rollen, Regeln, Freigaben oder Konfigurationsdateien.
- Native Versionen bleiben stabil adressierbar; ausgelassene nicht öffentliche Zwischenfassungen haben absichtlich keine Kopie. Originale Veröffentlichungszeit, Datumstext, ID, Body, Titel, Kurztext, Sprache werden erhalten. Lokaler Importakteur wird im Audit protokolliert, nicht als fremder Quellbenutzer übertragen.
- Medienpaket enthält ausschließlich Medien- und Datei-ID, erlaubte Referenzrolle, Reihenfolge und SHA-256 des tatsächlich freigegebenen Originals. Die Quelldatei wird durch die native Rechteschranke und Byteprüfung kontrolliert; Zielmedium und passende Freigabe müssen unabhängig vorhanden sein. **Keine** Übertragung von Medienbytes, Urheberrechtsfreigaben, Rechteprüfungen, privaten Referenzen oder Originaldateien. Nicht öffentliche Quellmedien oder alte lokale private Medienzuordnungen blockieren die Übernahme zur gesonderten Prüfung.
- Ausgewählte gerichtete Beziehungen in beide Richtungen mit öffentlich gelisteten Endpunkten sowie verifizierte Evidenz. Unbekannte Beziehungstypen, fehlende abhängige IDs und abweichende stabile Kanten blockieren. Zusätzliche lokale Kanten werden nicht gelöscht; die Vorschau weist ihre Anzahl aus. Eine Beziehung zu einem unbekannten oder privaten Ziel wird nicht übernommen.
- Paketdatei maximal 16 MiB; Admin/Owner muss genaue Pfade, Site, authentische Quelle, Hash und Auswahl kontrollieren. Keine HTTP-Einrichtung, keine Zugangsdaten im Paket, keine automatischen Git-Schreibaktionen.

## Regressionstest

```sh
python3 tests/native-public-content-sync.py
```

Der Test erzeugt zwei frische synthetische Instanzen. Er prüft alte und neue stabile IDs, Quell-DB unverändert, Altersversion erhalten, Datierung als Jahr, öffentliches boolesches Themenfeld, öffentliche Quellen/Evidenz/Medienreferenzen, unabhängige Zielrechte, Query-/Paketprüfung, private Daten aus dem Export ausgeschlossen, lokale private Felder erhalten, Konflikt bei neuerem Entwurf und byteunveränderte Ziel-DB bei verweigertem Import, fehlgeschlagenen manipulierten Hash sowie idempotente Wiederholung.
