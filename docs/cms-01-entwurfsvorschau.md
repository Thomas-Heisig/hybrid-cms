# CMS-01 · Entwurfsvorschau

## Zweck und Geltungsbereich

Angemeldete Redaktion kann eine gespeicherte Entwurfsfassung im normalen Seitenlayout ansehen, bevor sie veröffentlicht wird. Die aktuelle Installation hat ein gemeinsames Administratorkonto; daher ist die Vorschau auf dieselbe gültige, nicht abgelaufene Redaktionssitzung beschränkt. Versionsnummern dienen der Konflikterkennung, nicht als Versionsarchiv. Historische Fassungen sind nicht verfügbar.

Die Vorschau verwendet `preview.php?id=<ID>&version=<Fassung>`. Nur ein weiterhin als Entwurf gespeicherter Datensatz mit exakt passender Versionsnummer ist abrufbar. Ungespeicherte Formulareingaben werden nicht übertragen; speichere den Entwurf zuerst, bevor du ihn öffnest.

## Trennung von Vorschau und öffentlicher Ausgabe

- Vorschau liest über `loadDraft()` und verwendet denselben Seitenrahmen und Inhaltsrenderer wie die öffentliche Seite.
- Der explizite Preview-Kontext (`data-preview="true"`) kennzeichnet die HTML-Ausgabe. Sie setzt `no-store` und `noindex`, enthält weder Canonical-URL noch Schema.org-Daten und darf nicht als öffentliche Freigabe interpretiert werden.
- Die Vorschau liest ausschließlich. Sie ruft keine Speicheroperation zum Speichern oder Veröffentlichen auf und ändert weder Status noch Fassungsnummer.
- Ohne gültige Redaktionssitzung, bei fehlendem Datensatz, falscher Fassung oder bereits veröffentlichtem Inhalt antwortet die Route mit einem nicht unterscheidbaren 404 ohne Entwurfsdaten.
- Öffentliche HTML-Listen und Detailseiten, die REST-Lese-API sowie Canonical-/Schema.org-Ausgabe prüfen den zentralen Sichtbarkeitsfilter `HybridCms\Content\isPubliclyVisible()`. Der Filter lässt ausschließlich `status=published` passieren.
- Ein Suchendpunkt ist in dieser Installation noch nicht implementiert. Jede spätere Suche oder jeder Feed muss denselben öffentlichen Sichtbarkeitsfilter anwenden.
- Der statische Demo-Export erzeugt nur aus den öffentlichen HTML-Routen seine festgelegten Ausgabedateien. Er nimmt weder die Vorschau-Route noch private Inhalte in das Artefakt auf.

## Abnahmekriterien

- [x] Die angemeldete Redaktion kann eine gespeicherte Entwurfsfassung im echten Seitenlayout öffnen.
- [x] Ohne gültige Redaktionssitzung ist die Preview-Route nicht erreichbar; Antworten legen keine Entwurfsinhalte offen.
- [x] Entwürfe erscheinen nicht in öffentlichen HTML-Listen oder Detailseiten, der REST-Lese-API, Canonical-/Schema.org-Ausgaben oder dem statischen Demo-Export.
- [x] Ein Suchendpunkt existiert derzeit nicht; ein späterer Endpunkt muss den zentralen Sichtbarkeitsfilter verwenden.
- [x] Öffnen der Vorschau ändert weder Veröffentlichungsstatus noch Versionsnummer oder gespeicherten Inhalt.
- [x] Preview-Ausgabe ist vom öffentlichen Kontext durch Markierung, `noindex`, `no-store` und ausgelassene öffentliche Metadaten getrennt.
- [x] Integrationstests prüfen abgewiesenen anonymen Zugriff, eingeloggte Vorschau, öffentliche Filter und unveränderten Speicher.

## Grenzen

Die Implementierung zeigt die letzte gespeicherte Entwurfsfassung. Sie bietet keine Versionshistorie, keinen Preview-Link für ungespeicherte Formulareingaben und keine separaten Redakteursrollen. Vorschau-URLs sind keine Freigabe und dürfen nicht als öffentliche, dauerhaft teilbare Links behandelt werden.
