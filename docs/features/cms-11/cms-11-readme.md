# CMS-11 · Chronologie und Quellen

## Redaktionsweg

Unter **Redaktion → Strukturierte Inhalte** einen Datensatz öffnen oder einen Arbeitsentwurf anlegen. Unter **Chronologie und Quellen** eine Art wählen: Ereignis, Ort, Vereinsleben, Sage/mündliche Überlieferung, archivierte Abschrift oder redaktionelle Einordnung. Themen bleiben Filter, keine Chronologieeinträge. Ohne Art und ohne weitere Angaben ist die Chronologie für den Datensatz ausgeschaltet.

| Feld | Bedeutung |
| --- | --- |
| Ereignisdatum | Datum, auf das sich der Inhalt bezieht. Zulässig sind JJJJ, JJJJ-MM, JJJJ-MM-TT, `um JJJJ`, `ab JJJJ` und `JJJJ/JJJJ`. Bei einem Zeitraum darf das Ende nicht vor dem Anfang liegen. Unbekannte Datierungen leer lassen; unsichere Angaben im Text einordnen. |
| Veröffentlicht oder erfasst am | Datum der Veröffentlichung oder Aufzeichnung, getrennt vom Ereignis. Im Text angeben, welcher Fall gemeint ist. Dieselben ISO-Formate sind möglich. |
| Redaktionell geprüft am | Datum eines tatsächlich durchgeführten redaktionellen Abgleichs (JJJJ-MM-TT). Das CMS prüft keine externen Quellen. |
| Quellenangabe / Quellenlink | Autor, Archiv und Signatur oder Literaturstelle, mit optionalem HTTP(S)-Link. Der CMS-Server ruft die Adresse nicht ab. |
| Überlieferung oder Abschrift | Was überliefert ist und wie es vorliegt, getrennt vom eigenen Befund. |
| Redaktionelle Einordnung | Was die Redaktion daraus ableitet, einschließlich Unsicherheiten und Widersprüchen. |

Orte und Ereignisse als eigene strukturierte Datensätze anlegen und über **Verknüpfte Inhalte** verbinden. **Zitiert Quelle** verweist auf einen strukturierten Quellendatensatz. Einen klassischen veröffentlichten Beitrag kann man optional über seinen Slug verknüpfen. Nicht veröffentlichte Ziele bleiben öffentlich unbenannt. Eine Sage bleibt auch mit Ereignisdatum eine Überlieferung, keine bestätigte Tatsache.

**Arbeitsentwurf speichern** und den Stand prüfen, dann **Arbeitsentwurf veröffentlichen**. Der Inhalt und seine Chronologieangaben bilden gemeinsam eine Fassung. Speichern und Wiederherstellen ändern die öffentliche Ausgabe erst bei einer neuen Veröffentlichung; Zurückziehen entfernt den Eintrag aus Suche und Chronologie.

## Öffentliche Ansicht

In **Inhalte** führt bei vorhandenen veröffentlichten Einträgen ein Link zu **Chronologie und Quellen** (direkt: `chronologie.php`). Die Liste ist nach Suchbegriff, Art sowie Ereignis-, Erfassungs- oder Prüfdatum filter- und sortierbar. Fehlende Daten stehen am Ende. Jahres- und Monatsangaben behalten ihre sichtbare Genauigkeit; für die Reihenfolge zählt der Beginn des angegebenen Zeitraums.

Auf der Detailseite stehen Datierung, Quelle, Überlieferung/Abschrift und redaktionelle Einordnung unter separaten Bezeichnungen. Auch die globale Suche berücksichtigt die veröffentlichten Angaben.

## Betrieb und Grenzen

Die Funktion benötigt keine neue Datenbank oder Migration. Der Editor speichert das typisierte Chronologiemodell mit dem strukturierten Text im vorhandenen Versions- und Sicherungsformat. Altbestände ohne dieses Modell bleiben unverändert. Die GitHub-Pages-Demo exportiert diese dynamische Suchseite nicht. Die öffentliche REST-API und Schema.org erhalten durch CMS-11 keine neuen Felder.

Chronologie-Einträge können eine inhaltliche Art für Suche und Darstellung tragen. Ungefähre Datierungen und Zeiträume bleiben in ihrer eingegebenen Form sichtbar; sortiert wird nach ihrem Anfang.
