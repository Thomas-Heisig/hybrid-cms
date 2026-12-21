# Fünf Website-Profile, ein CMS-Kern

Ein Profil ist eine **Startkonfiguration**, keine eigene CMS-Version. Ein Profil
schlägt Navigation, Inhaltstypen, Layouts und Bausteine vor. Später darf die
Redaktion jeden Baustein ergänzen, entfernen oder anders sortieren. Pro Seite
werden Layout und Themen getrennt gewählt: eine Seite kann einem Hauptthema
und mehreren weiteren Themen angehören, hat aber genau eine öffentliche Adresse.

| Profil | Wiederverwendbare Teile | Abnahmekriterium | Gehört nicht hinein |
| --- | --- | --- | --- |
| Praxis-Website | Leistungen, Team, regelmäßige Sprechzeiten, geteilte Tagesintervalle, befristete Urlaubsmeldung/Vertretung, Anfahrt, klarer Kontakt | Wird die Praxis vorübergehend geschlossen, ersetzt die datierte Meldung die reguläre Zeit und verschwindet nach Ablauf. Kontakt und Vertretung sind auf dem Handy ohne Anmeldung auffindbar. | Patientenakten, Gesundheitsdaten, medizinische Beratung und nicht freigegebene Online-Terminprozesse |
| Handwerks-Website | Leistungen, Materialien, Projekte/Referenzen, filterbare Bildergalerie, Beiträge, Kontakt, Downloads | Beispielleistung „Treppen“ führt zu passenden Projekten und Material; Galerie meldet nur tatsächliche Treffer; Kontakt und Downloads sind zugänglich. | Kundenportal, Aufträge, Angebote, Mitarbeiter-, Produktions- und Finanzdaten |
| Person, Forschung und Lernen | Porträt, Vita, Themen, Projekte, Fachbibliothek, Kapitel und Lernaufgaben, Quellen/DOI/ORCID/OSF sowie Downloads | Ein Forschungsprojekt lässt sich über sein Hauptthema und seine Zusatzthemen finden, ohne Duplikate. Kapitel sind als eigene Lesestrecke mit Quellen erreichbar. | Private Profile und persönliche Daten ohne Freigabe |
| Sach- und Konzeptportal | Fachwiki, Langfassung, Quellen, Chronologie, Datentabellen, veröffentlichte Downloads und optionale Rechner-/Dashboard-Blöcke | Startseite erklärt das Modell; Rechner stehen auf eigenen Seiten. Stichtag, Datenquelle und Annahmen bleiben sichtbar und Ist-Zahlen werden nicht mit Modellwerten vermischt. | Projektspezifische Modellformeln im Basiskern; echte Zahlungs- oder Finanzdaten |
| Regionales Wissensportal | Orte, Epochen, Themen, A–Z, Chronologie, Sagen, Bildgalerie/Bildindex, Quellen, historische Adressen und separate Archivsektion | Aktive Inhalte bleiben Teil der Themen und über A–Z auffindbar. Historische Quelle, heutige Einordnung und Erzählung sind unterscheidbar; Bildrechte und Kennzeichnung bleiben erhalten; alte Adressen führen zum richtigen Eintrag. | Pauschale Archivkennzeichnung nach Importdatum; ungeprüfte Bilder oder nicht freigegebene Inhalte |

## Gemeinsame Regeln

- Jede Installation besitzt eigenen Datenraum, Konfiguration, Medien, Navigation
  und Redaktion. Der zentrale Programmstand darf nie andere Site-Daten kopieren.
- Typen wie Textseite, Übersicht, Galerie oder Bibliografie verändern Präsentation,
  nicht Inhaltsidentität, Freigabe oder Adresse. Module und Themen sind kombinierbar.
- Öffentliche Ausgabe kann statisch sein; Login, Entwürfe und Backups bleiben in
  der geschützten PHP-Redaktion. Veröffentlichung, Suche, API, Metadaten und Export
  dürfen dieselbe unveröffentlichte Fassung nicht versehentlich ausgeben.
- Barrierearme Navigation, sichtbarer Tastaturfokus, Lesbarkeit und revisionsfeste
  Altadressen auf Handy und Desktop prüfen. Jede produktive Site erhält ihren
  eigenen CMS-07-Prüfsatz.
- Beispielprofile enthalten fiktive Inhalte. Ein Wechsel zu einem anderen Profil
  darf existierende Texte, Medien oder Rechte nicht ohne explizite Entscheidung
  ersetzen.

## Priorität

1. Profilvorlagen mit neutralen Beispieldaten sowie Mehrfachthemen als gemeinsame
   Basis. Die bestehenden Bausteine für Galerie, Bibliothek, Suche und Chronologie nutzen.
2. Sprechzeiten, Ausnahmezeiten und befristete Besucherhinweise zuerst als
   wiederverwendbare Funktionslücke schließen. Zeitzone und Rückkehr zur regulären
   Anzeige testen.
3. Forschungs- und Zahlenblöcke vervollständigen und projekteigene Rechner nur als
   getrennte, geprüfte Erweiterungen einbinden.
4. Eine Site pro Profil als getrennte Testinstanz abnehmen. Ein funktionierendes
   Beispielprofil ist noch keine Migration oder Live-Freigabe einer Originalsite.

Siehe [Website-Vergleich](website-vergleich.md), [Roadmap](TODO.md) und
[CMS-07](../features/cms-07/cms-07-betrieb-readme.md).
