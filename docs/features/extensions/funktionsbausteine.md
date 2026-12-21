# Funktionsbausteine: Konzept und Abnahme

**Ein Thema ordnet ein, ein Seitentyp gestaltet, ein Baustein tut etwas.**
Ein Beitrag kann beispielsweise „Regionalgeschichte“ als Hauptthema haben,
zusätzlich unter „Gebäude und Orte“ erscheinen, das Layout „Leseseite“
verwenden und einen Quellenblock sowie eine Galerie enthalten. Das bleibt
eine Seite mit einer öffentlichen Adresse.

## Erlaubte Erweiterungswege

| Art | Bearbeitung | Technische Grenze |
| --- | --- | --- |
| Strukturierter Text und HTML | Redaktionsfreundliche Textfelder und geprüfte, eng begrenzte HTML-Strukturen. | Bestehende sichere Textausgabe zuerst nutzen. Falls ein HTML-Block hinzukommt: serverseitige erlaubte Elemente, Attribute und Adressen; keine ausführbaren oder eingebetteten Inhalte, keine fremden Styles. |
| PHP | Einen freigegebenen Baustein wählen und dessen Felder pflegen. | Nur registrierte, im Repository geprüfte Implementierungen, feste Parameter mit Typen und Grenzen. Keine PHP-Eingabe, Dateiauswahl, Paketinstallation oder Codeausführung aus redaktionellen Eingaben. |
| JavaScript | Interaktionen wie Filter, aufklappbare Hilfen und bereits geprüfte Rechner einschalten. | Skripte werden als fest zugeordnete eigene Assets geladen, nur wenn der Baustein sie benötigt. Statische oder serverseitige Ausgabe bleibt lesbar; keine frei einfügbaren Skripte oder externen Skriptadressen. |
| Separater Dienst | Ein Projekt kann bei konkretem Bedarf eine getrennte Anwendung anbinden. | Eigenständige Laufzeit und Rechte. Java wäre ein solcher Dienst, nicht ein ausführbarer Inhalt im CMS. Kein freier Netzzugriff oder Zugangsschlüssel in öffentlichen Blockdaten. |

Der [Erweiterungskatalog](erweiterungen.md) verwaltet bereits geprüfte
Fähigkeiten. Eine redaktionelle Platzierung auf einer einzelnen Seite ist ein
separater Schritt: Freigabe und Platzierung dürfen nicht verwechselt werden.
Der Bausteinkatalog zeigt Namen, Zweck, erforderliche Angaben und ob der
Baustein für Vorschau, Veröffentlichung und statischen Export unterstützt ist.

## Gemeinsame Abnahme

1. **Versionen und Veröffentlichung:** Auswahl und Parameter gehören zur
   Inhaltsfassung. Ein geänderter Entwurf ändert die öffentliche Seite nicht.
   Sicherung, Wiederherstellung und Rücknahme behalten dieselbe Zuordnung.
2. **Grenzen:** Unbekannte oder deaktivierte Bausteine laufen nicht. Der
   Editor zeigt eine verständliche Meldung. Die öffentliche Ausgabe lädt keine
   fremden Programme oder unveröffentlichte Einstellungen und verrät keine
   internen Pfade oder Zugangsdaten.
3. **Vorschau:** Ein freigegebener Seitentyp kann denselben Baustein in
   Vorschau und veröffentlichter Fassung zeigen. Keine versteckte
   Veröffentlichung durch die Vorschau.
4. **Statische Ausgabe:** Texte, Öffnungszeiten und sichtbare Hinweise
   bleiben lesbar. Ein dynamischer Rechner bekommt eine geprüfte statische
   Alternative oder einen ausdrücklich gesetzten Link zur Anwendung.
   Hinweise mit Ablauf brauchen einen erneuten Export oder eine dynamische
   Seite, damit sie nicht dauerhaft im statischen Artefakt stehen.
5. **Projekttest:** Keine persönlichen Daten in Musterprofilen. Wirkliche
   Produktionsdaten bleiben in ihrem eigenen Datenraum.

## Erste Bausteine

- **Praxis:** Sprechzeiten mit geteilten Tagesintervallen, Ausnahmen und
  befristeten Hinweisen. Kein Gesundheitsformular.
- **Handwerk:** öffentliche Leistungs- und Materialkarten, Referenzen, Galerie
  und Downloads. Kein Zugang zu Angeboten oder Betriebsdaten.
- **Portfolio:** Projekte, Quellenkennungen, Bibliothekskapitel und Lernaufgaben.
- **Konzeptportal:** Quellen, Stichtage, Tabellen und geprüfte Rechner. Die
  Regeln eines einzelnen Modells bleiben beim Projekt.
- **Regionales Wissensportal:** A–Z, Themenintro, Chronologie, Bildindex und
  Quellenangaben. Historische Bilder und aktuelle Seiten getrennt kennzeichnen.

Siehe [Website-Profile](../../roadmap/fuenf-website-profile.md).
