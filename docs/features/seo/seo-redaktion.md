# SEO und Suchvorschau in der Redaktion

In **Seiten, Beiträge und Projekte** oder **Strukturierte Inhalte** den Sprungpunkt **SEO** wählen. Die Vorschau liegt direkt bei Titel, Adresse und Kurztext bzw. Kurzbeschreibung.

- Die aktuelle Formularfassung ist privat. Ihre Vorschau aktualisiert sich beim Tippen; ohne JavaScript zeigt sie die zuletzt geladenen Werte. Sie speichert nichts, benötigt keine externe Verbindung und veröffentlicht nichts.
- Titel, Kurzbeschreibung und Adresse sind dieselben redaktionellen Felder, aus denen das CMS die Suchmetadaten und Open Graph der veröffentlichten Fassung ableitet. Es gibt keine zusätzliche Datenkopie.
- Fehlende Kurzbeschreibungen sowie Titel über 60 oder Beschreibungen über 160 Zeichen werden als redaktionelle Hinweise angezeigt. Sie blockieren keine Freigabe und sind keine Suchmaschinen-Grenzwerte. Zeichen werden nicht automatisch abgeschnitten.
- Darunter stehen die aktuell veröffentlichten Metadaten, unabhängig vom Inhalt des Formulars. Speichern eines Entwurfs ändert diesen Bereich nicht. Veröffentlichen und Zurückziehen bleiben getrennte Aktionen.
- Für lokale oder ungekonfigurierte Installationen wird die Adresse relativ angezeigt. Die öffentliche Metadaten-Ausgabe benötigt eine gültige externe HTTPS-Basisadresse (siehe [Schema.org und Canonical](../../api/structured-data.md)). Die Redaktion ändert hier keine Host-Konfiguration.
- Projektspezifische öffentliche Metadaten können die neutrale Arbeitsvorschau ergänzen. Das CMS zeigt keine Garantie für die Darstellung bei Google oder anderen Suchmaschinen.

Noch nicht enthalten: unabhängige SEO-Overrides, Vorschau von Social-Bildern und externe Ranking-Messung. Die Browserabnahme führt die klassischen und strukturierten Eingaben, die Trennung von Entwurf und öffentlicher Ausgabe sowie den Betrieb ohne JavaScript mit JSON und SQLite aus. Die bestehende öffentliche Schema.org-Abnahme läuft zusätzlich mit MariaDB.
