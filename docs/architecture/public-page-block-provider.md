# Öffentliche funktionsgebundene Inhaltsbausteine

Dieser Core-Vertrag ist **optional und nicht produktiv aktiviert**. Er ergänzt die vorhandenen, unveränderten FAQ-, Person-, Quellen-, Öffnungszeiten- und Werkzeugblöcke. Redaktionsinhalte können keine PHP-Datei, JavaScript, Klasse, Callback, beliebige URL oder HTML-Fragment als Funktion registrieren.

`PublicBlockProvider::fromCanonicalSnapshot($state, $asOf)` liest ausschließlich die schon vorhandene kanonische öffentliche Projektion. Ein vertrauenswürdiger PHP-Aufrufer kann ihn für einen einzigen Renderdurchlauf mit `PublicBlockScope::run($provider, $render, $query)` bereitstellen. Die gleiche Momentaufnahme und Uhrzeit müssen auch die Seite, Verknüpfungen und Navigation bestimmen. Der Scope wird nach Rückkehr oder Ausnahme zurückgesetzt. Ohne registrierten Scope bleiben diese zusätzlichen Blocktypen wie unbekannte Blöcke unsichtbar, außer eine Installation besitzt den unten beschriebenen geprüften nativen Adapter. Es gibt keine automatische Dateisuche, dynamische PHP-Ausführung, Datenbankanlage oder zusätzliche Datenspeicherung.

| Typ | Syntax (eigene Textzeile) | Wirkung |
| --- | --- | --- |
| Wiederverwendung | `:::block reusable {"id":"hinweis"}` | Nur öffentliche kanonische Inhalte mit Rolle `reusable-block`, exakter Adresse und veröffentlichter Fassung, maximal 64 KiB Text. |
| Inhaltsfilter | `:::block content-filter {"version":"1"}` | Öffentliche Titel und kanonische Adressen, höchstens 100 Treffer; wiederverwendbare Fragmente sind kein Suchtreffer. |
| Chronologiefilter | `:::block chronology-filter {"version":"1"}` | Dasselbe, beschränkt auf die kanonische Rolle `chronology`. |

Ein optionaler Suchtext wird vom vertrauenswürdigen Controller explizit übergeben (maximal 160 UTF-8-Bytes); Titel werden ohne Ausgabe fremder HTML-Attribute gefiltert. Diese Listen sind eine neutrale, sichere Mindestdarstellung, noch **kein Ersatz** für standortspezifische Sortier-, Zeitachsen-, Formular-, Vorschau- und JavaScript-Funktionen. Die Adressen entsprechen dem isolierten kanonischen Routing. Im normalen CMS wird keine neue Route/Ansicht gewählt.

Wiederverwendbare strukturierte Fragmente verwenden die vorhandene Dokument-Blockanalyse für Überschriften, Absätze, Listen, Zitate und Code. Text bleibt escaped; Inline-Links, Medien, verschachtelte Funktionsblöcke und unbekannte Elemente werden nicht ausgeführt. Damit sind Selbstreferenz, zyklische Referenzen und ungelöste Medienrechte sicher. Rich-Media/Inline-Links erfordern den gleichen kanonischen Medien- und Adressprovider, nicht den alten nativen Fallback. Ein fehlender, fremd typisierter, zurückgezogener oder zeitlich gesperrter Block liefert keine öffentliche Ausgabe. Ein Entwurf verändert die veröffentlichte Einbettung nicht.

## Übergangsadapter für vorhandene native Sites

Ein einziger optionaler, fester, privater Installationspfad `app/site/page-blocks.php` kann die geprüften Funktionen `HybridCms\\Site\\PageBlocks\\values` und `render` für die drei genannten Typen liefern. Nur deploymentseitig geprüfter PHP-Code darf dort liegen; keine Auswahl über Daten oder Uploads, keine Dateisuche, keine symbolischen Links für den Adapter. Der Renderer muss ausschließlich bereits öffentliche native Projektionen verwenden. Ein kanonischer Scope hat immer Vorrang, auch bei ungültigen oder fehlenden Referenzen; es gibt keinen Fallback in native Daten. Ohne freigegebene, versionierte Altbausteine darf der Adapter diese nicht öffentlich ausgeben. Vor Umschaltung muss der konkrete Site-Bestand nach öffentlichen Referenzen geprüft werden; nicht stillschweigend sichtbare Inhalte ausblenden.

## Atomare Migration und nächste Abnahme

Ein eventuell vorhandener, getrennt gespeicherter Altbestand wiederverwendbarer Blöcke ist **kein** ausreichender Veröffentlichungsausweis. Vor Übernahme:
1. Aktuellen vollständigen Bestand und Originaldatei sichern; IDs, Label, Format, Body und alle referenzierenden Versionen inventarisieren, doppelte/unbekannte IDs und Zyklen dokumentieren. Keine Inhaltsversion ersetzen oder stillschweigend neu publizieren.
2. In einem isolierten kanonischen Restore je eindeutigem Block einen normalen versionierten Datensatz der Rolle `reusable-block` anlegen. Exakte Slugs erhalten, bei Kollisionen eine geprüfte Umleitung/Referenzzuordnung planen. Alte unveröffentlichte/ungeklärte Daten als Entwurf behalten. Rohoriginal und Zuordnung im selben migrationsgesicherten Backup erhalten.
3. Redaktionell freigegebene, zuvor öffentliche Blockfassung getrennt pinnen. Alle Referenzen, Originaldaten und alten Versionen nach dem Restore vergleichen, einschließlich Rücknahme, Zeitgrenzen und Entwurf. Keine parallelen Schreibwege beibehalten; eine neue Bearbeitungsoberfläche muss dieselben kanonischen Versions-/Rechtefunktionen nutzen.
4. Eine deploymentseitig geprüfte Seiteneinbindung muss für Chronologie- und Inhaltsfilter aus der **gleichen** öffentlichen Datenprojektion die bisherige Formular-/Zeitachsenfunktion nachbilden; keine Rückkehr zu privaten oder nativen Datensätzen. Generische Editoren sollen die Capability nur anbieten, wenn sie in der Installation wirklich verfügbar ist. Statischer Export, Suche, API, Schema.org, Vorschau und alle Themen müssen dieselbe Ausblendungsregel verwenden. Erst nach dieser Abnahme kann der bisherige Adapter entfernt werden.

Die synthetische CI prüft die tatsächliche `renderBody()`-Funktion mit JSON und SQLite, die veröffentlichte Fassung gegenüber Arbeitsfassung, Wechsel und Rücknahme, Rechte- und Zeitgrenzen, ungültige Syntax, HTML-Escaping, Rekursion und Wiederherstellung zwischen den Backends. Sie ist kein Nachweis einer produktiven Migration.

