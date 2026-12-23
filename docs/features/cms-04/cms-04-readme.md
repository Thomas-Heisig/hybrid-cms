# CMS-04 · Fassungen verwenden

## Wie Fassungen entstehen

Jedes erfolgreiche Speichern in der Redaktion legt eine neue Fassung an. Datum, Autor:in und Änderungskurztext werden dabei gespeichert. Die bisherige Fassung bleibt unverändert.

Unter **CMS-04 · Fassungshistorie** werden alle Fassungen aufgelistet. Die aktuell öffentliche Fassung ist gekennzeichnet. Bei klassischen Inhalten verwendet die normale Redaktion die Kennung `admin`. Eine Projektintegration kann beim Speichern eine zuvor serverseitig geprüfte Redaktionskennung übergeben; ein Formularfeld kann diese nicht setzen. Die Kennung steht in der Fassung und im Arbeitsentwurf, nicht im öffentlichen Artikel. Ein vollständiges privates Backup erhält sie; ein Export ohne Entwürfe ersetzt sie durch `admin`. Passwörter, Tokens und andere Zugangsdaten gehören nie in eine Redaktionskennung.

## Vergleichen

Zwei Fassungen in den Feldern **Fassung A** und **Fassung B** auswählen und **Fassungen vergleichen** wählen. Der Vergleich zeigt geänderte Felder sowie entfernte und hinzugefügte Textzeilen.

## Als Entwurf wiederherstellen

Bei **Als Entwurf wiederherstellen** erscheint eine Bestätigung: Die ausgewählte Fassung wird als Entwurf übernommen, die öffentliche Fassung bleibt unverändert.

Nach erfolgreicher Wiederherstellung öffnet der Editor den neuen Arbeitsentwurf. Es wird nicht veröffentlicht.

## Konfliktverhalten

Wurde der Arbeitsentwurf zwischenzeitlich geändert, meldet CMS-04 einen Konflikt. Der aktuelle Entwurf wird nicht überschrieben. Die Redaktion kann ihn öffnen und die Wiederherstellung erst nach bewusster Entscheidung erneut ausführen.

## Redaktionelles Erstveröffentlichungsdatum

Unter **Seiten & Beiträge → Titel, Adresse und Kurztext** kann ein bekanntes Datum der ursprünglichen Veröffentlichung angegeben werden. Dazu nur belegte Kalenderdaten verwenden; bei unbekanntem Datum bleibt das Feld leer. Eine bestehende Angabe kann entfernt werden. Technischer Freigabezeitpunkt und originale Erstveröffentlichung sind getrennt. Das Feld ist Teil der Arbeitsfassungen und der Veröffentlichung, der Vorschau, des Fassungsvergleichs sowie der Wiederherstellung. Ein alter Client, der das Feld nicht sendet, behält die bisherige Angabe; ein neu publizierter Inhalt ohne redaktionelles Datum bleibt ohne diese zusätzliche sichtbare Datumsangabe. Schema.org verwendet bei Artikeln dann weiterhin die technische Veröffentlichungsdatumsangabe. Redaktionelle Angaben werden nicht aus Überschriften, Importzeiten oder anderen historischen Ereignissen abgeleitet.
