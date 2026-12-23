# CMS-12 · Forschung und Kennzahlen

Unter **Redaktion → Strukturierte Inhalte** ein Projekt oder einen anderen Inhalt öffnen. **Forschung und Kennzahlen** ist optional und lässt sich mit **Chronologie und Quellen** im selben Datensatz kombinieren.

| Feld | Pflege |
| --- | --- |
| Kennzahl und Einheit | Messgröße klar benennen. Eine Einheit gilt für beide Werte; nicht addieren, wenn sie nicht vergleichbar sind. |
| Ist-Wert und Stichtag | Beobachteten Wert und Datumsstand separat erfassen. Zahl ohne Tausendertrennzeichen (Dezimalkomma oder Dezimalpunkt), Datum JJJJ-MM-TT. |
| Modellprojektion und Zieldatum | Berechneten oder angenommenen Wert ausdrücklich getrennt erfassen. Die Projektion benötigt ein Zieldatum und dokumentierte Methode oder Modellannahmen. |
| Methode, Quelle und Quellenlink | Mess- und Berechnungsweg, Unsicherheit und Beleg transparent machen. Für den optionalen öffentlichen Quellenlink HTTPS verwenden. Weitere Quellen lassen sich über **Zitiert Quelle** verknüpfen. |
| DOI, ORCID iD, OSF-Kennung | Kennungen ohne URL. Unterstützt werden die übliche ASCII-Kurzform der DOI, die gruppierte ORCID mit gültiger Prüfziffer und die fünfstellige OSF-Projektkennung. |
| Dateibezeichnung und Download-Link | Optional eine öffentlich zugängliche Datei über einen HTTPS-Link angeben. Keine privaten Freigabe- oder Inhaberlinks eintragen. Das CMS lädt keine Datei hoch und verändert sie nicht. |

Ein Projekt kann ausschließlich Quellen, Kennungen oder einen Link zur Datei pflegen. Dafür sind keine Zahlen nötig. Bei einer Kennzahl müssen Bezeichnung, Einheit und mindestens ein datierter Wert vorhanden sein. Fehlende Werte bleiben als „Nicht angegeben“ erkennbar. Das CMS erzeugt keine Messwerte, Prognosen oder Quellenangaben.

**Arbeitsentwurf speichern** und anschließend ausdrücklich **Arbeitsentwurf veröffentlichen**. Der Forschungsblock erscheint auf der öffentlichen Detailseite und ist über die Suche auffindbar. Alte Fassungen lassen sich wiederherstellen, ohne die öffentliche Fassung sofort zu ändern. Beim Zurückziehen verschwindet auch der Forschungsblock aus der öffentlichen Ausgabe. Keine Datenbankmigration nötig: Der Block ist Bestandteil der vorhandenen Fassungen und Sicherungen.

Die Kennungen werden beim Anzeigen in Links zu [DOI](https://www.doi.org/the-identifier/what-is-a-doi/), [ORCID](https://support.orcid.org/hc/en-us/articles/360006897674-Structure-of-the-ORCID-Identifier) und [OSF](https://help.osf.io/article/746-download-individual-osf-wikis-metadata-and-logs) umgesetzt. Validiert wird das Format, nicht die tatsächliche Registrierung, Erreichbarkeit oder fachliche Güte. Die Redaktion prüft die Ziele vor dem Publizieren. API-Antworten und Schema.org erhalten durch diese Funktion keine neuen Felder.

## Historische und sachbezogene Inhalte

Die vorhandene Forschungsmaske enthält auch optionale Nachweise. Eine Kennzahl ist nicht nötig.

| Feld | Pflege |
| --- | --- |
| Belegte Feststellungen | Nur nachprüfbare Aussagen aus dem konkreten Beleg; keine Vermutungen. |
| Überlieferung oder ungesicherte Angaben | Sagen, mündliche Hinweise und widersprüchliche Angaben ausdrücklich als solche kennzeichnen. |
| Einordnung und Interpretation | Schlussfolgerungen als Deutung benennen; alternative Erklärungen und Unsicherheiten nicht verschweigen. |
| Quelle und Fundstelle | Autor/Herausgeber, Titel, Ausgabe/Jahr, Verlag oder Archiv. Fundstelle präzisieren: Druckseite, PDF-Seite, Blatt (z. B. 6r), Bestand, Signatur oder Abschnitt; nicht raten. Mehrere Quellen über **Zitiert Quelle** verbinden. |
| Zuletzt geprüft am | Datum, an dem die Redaktion den Beleg tatsächlich eingesehen hat. Kein automatischer Beweisstatus. |

Die Maske verlangt eine Quelle für belegte Feststellungen, Fundstelle und Prüfdatum. Unbekannte Angaben bleiben leer; ein belegtes Datum wird nicht aus einem Publikationsdatum abgeleitet. Die sichtbare Karte zeigt ausschließlich ausgefüllte Bereiche. Bestehende Forschungsblöcke bleiben ohne neue Felder unverändert. Neu gefüllte Felder benötigen auf allen Installationen den kompatiblen Core; vor einem Rückgang auf älteren Code die Daten und Fassungen sichern.

Für klassische Seiten und Beiträge im normalen Texteditor bieten sich dieselben Überschriften an, aber nur wenn diese Abschnitte tatsächlich Text enthalten:

- Kurzüberblick und zeitliche/räumliche Einordnung
- Belegte Feststellungen
- Überlieferung (falls vorhanden)
- Einordnung (falls nötig)
- Quellen und Literatur: bibliografische Angaben, genaue Fundstelle, öffentlicher Link, Einsichtdatum
- Bildnachweis: Urheber, Titel/Objekt, Quelle, Lizenz oder nachgewiesene Freigabe und ggf. Bearbeitung; unbekannte Rechte nicht als frei kennzeichnen.

Bilder und Lizenzdaten gehören zur vorhandenen Medienverwaltung (keine zweite Lizenzliste). Die Redaktion lässt die ursprüngliche öffentliche Fassung bestehen, speichert den Artikel als Arbeitsentwurf, prüft die Belege und veröffentlicht erst danach ausdrücklich. Bei Duplikaten zuerst prüfen, ob wirklich dieselbe Person, dasselbe Objekt und dieselbe Überlieferung gemeint sind. Identität, Verknüpfungen, alte Adressen und Versionsgeschichte erhalten; zusammenfassende und detailbezogene Beiträge können mit gezielten Verweisen nebeneinander bestehen.
