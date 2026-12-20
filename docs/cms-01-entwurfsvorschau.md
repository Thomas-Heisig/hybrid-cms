# CMS-01 · Entwurfsvorschau

## Zweck und Geltungsbereich

Angemeldete Redaktion kann eine gespeicherte Entwurfsfassung und ihre aktuellen ungespeicherten Eingaben im normalen Seitenlayout ansehen, bevor sie veröffentlicht werden. Die aktuelle Installation hat ein gemeinsames Administratorkonto; daher ist die Vorschau auf dieselbe gültige, nicht abgelaufene Redaktionssitzung beschränkt. Versionsnummern dienen der Konflikterkennung, nicht als Versionsarchiv. Historische Fassungen sind nicht verfügbar.

**Gespeicherte Fassung:** Über „Gespeicherten Entwurf in der Vorschau öffnen“ wird `preview.php?id=<ID>&version=<Fassung>` geöffnet. Nur ein weiterhin als Entwurf gespeicherter Datensatz mit exakt passender Versionsnummer ist abrufbar. Nach einer Änderung oder Veröffentlichung führt der alte Link nicht zur neuen Fassung.

**Aktuelle Eingaben:** „Aktuelle Eingaben ansehen (neuer Tab)“ öffnet eine Vorschau per POST, während das Formular im ursprünglichen Tab unverändert bleibt. Die Übertragung benötigt die gültige Redaktionssitzung und das bestehende CSRF-Token. Der Server rendert nur Titel, Kurztext, Inhalt und Textformat. Die Daten erscheinen nicht in der Adresse und gelangen nicht in den Speicher. Auch bei ausgewähltem Status „Veröffentlicht“ ändert diese Aktion den Status nicht.

## Trennung von Vorschau und öffentlicher Ausgabe

- Gespeicherte Vorschau liest über `loadDraft()`; aktuelle Eingaben gehen ausschließlich an den Vorschau-Endpunkt. Beide verwenden denselben Seitenrahmen und Inhaltsrenderer wie die öffentliche Seite.
- Der explizite Preview-Kontext (`data-preview="true"`) kennzeichnet die HTML-Ausgabe. Sie setzt `no-store` und `noindex`, enthält weder Canonical-URL noch Schema.org-Daten und darf nicht als öffentliche Freigabe interpretiert werden.
- Die Vorschau liest ausschließlich. Sie ruft keine Speicheroperation zum Speichern oder Veröffentlichen auf und ändert weder Status noch Fassungsnummer.
- Ohne gültige Redaktionssitzung, bei fehlendem Datensatz, falscher Fassung oder bereits veröffentlichtem Inhalt antwortet die Route mit einem nicht unterscheidbaren 404 ohne Entwurfsdaten.
- Öffentliche HTML-Listen und Detailseiten, die REST-Lese-API sowie Canonical-/Schema.org-Ausgabe prüfen den zentralen Sichtbarkeitsfilter `HybridCms\Content\isPubliclyVisible()`. Der Filter lässt ausschließlich `status=published` passieren.
- Ein Suchendpunkt ist in dieser Installation noch nicht implementiert. Jede spätere Suche oder jeder Feed muss denselben öffentlichen Sichtbarkeitsfilter anwenden.
- Der statische Demo-Export erzeugt nur aus den öffentlichen HTML-Routen seine festgelegten Ausgabedateien. Er nimmt weder die Vorschau-Route noch private Inhalte in das Artefakt auf.

## Abnahmekriterien

- [x] Die angemeldete Redaktion kann die gespeicherte Fassung und aktuelle ungespeicherte Eingaben im echten Seitenlayout öffnen.
- [x] Ohne gültige Redaktionssitzung ist die Preview-Route nicht erreichbar; Antworten legen keine Entwurfsinhalte offen.
- [x] Entwürfe erscheinen nicht in öffentlichen HTML-Listen oder Detailseiten, der REST-Lese-API, Canonical-/Schema.org-Ausgaben oder dem statischen Demo-Export.
- [x] Ein Suchendpunkt existiert derzeit nicht; ein späterer Endpunkt muss den zentralen Sichtbarkeitsfilter verwenden.
- [x] Öffnen der Vorschau ändert weder Veröffentlichungsstatus noch Versionsnummer oder gespeicherten Inhalt.
- [x] Preview-Ausgabe ist vom öffentlichen Kontext durch Markierung, `noindex`, `no-store` und ausgelassene öffentliche Metadaten getrennt.
- [x] Integrationstests prüfen abgewiesenen anonymen Zugriff, eingeloggte Vorschau, öffentliche Filter und unveränderten Speicher.

## Grenzen

Vorschau ersetzt weder Speichern noch Veröffentlichen. Historische Fassungen, getrennte Redakteursrollen und teilbare Vorschau-Links sind nicht enthalten. Die ungespeicherte Vorschau ist nicht per GET abrufbar; die gespeicherte Vorschau ist keine öffentliche Freigabe.
