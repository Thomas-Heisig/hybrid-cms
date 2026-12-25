# Template-Vertrag und Gestaltung: Zeitspuren

Die bestehende Auswahl **Gestaltung** entscheidet weiterhin über Design und Expert-Einstellungen. Neu ist der interne, geschlossene PHP-Templatevertrag `app/theme-templates.php`. Er kennt zwei Rendererfamilien: `native` für alle bisherigen Themes (keine Änderung ihrer Templates und Daten) und `zeitspuren` für die neue historische Entdeckungsoberfläche. Jede bestehende Design-ID, gespeicherte Expert-Anpassung, Medienfreigabe und Veröffentlichung bleibt gültig. Es gibt keine zweite Einstellung, keinen weiteren Datenbestand, keine frei eingebbaren PHP-Dateinamen und keine dynamischen Includes.

## Anwenden

1. Redaktion → Gestaltung → **Zeitspuren · Entdeckungsmagazin und Museum** → Vorschau.
2. Die eigene PHP-Shell, responsive Menüs, Startseiten-Slots und der Kontext der Route werden serverseitig gebaut. Beiträge/Detailseiten verwenden weiterhin die gemeinsame CMS-Lesevorlage; explizit als Biografie gekennzeichnete Datensätze erhalten den biografischen Kontext. Keine Erkennung von Personen aus Namen.
3. Das Thema optional mit Expert-Einstellungen gestalten, dann explizit aktivieren. Vorhandene Themen bleiben wählbar und verwenden weiterhin ihren nativen CMS-Seitenaufbau.
4. Über Zeitreise/Chronologie sind die bestehenden Filter, Prüfstatus und verknüpften veröffentlichten Quellen erreichbar. Karten und Bildherkunft sind progressive Zusatzmodule.

## Daten- und Rechte-Grenzen

* Alle Inhalte kommen aus bereits veröffentlichten Projektionen, Relationen und den vorhandenen Freigabeprüfungen. Kein Automatismus veröffentlicht Entwürfe oder Medien.
* Die lokale schematische Karte verwendet ausschließlich veröffentlichte Orte mit explizit geprüftem Kartenpunkt. In **Chronologie und Quellen** werden Koordinatenpaar, Herkunft/Aussage, Karten-Quellenlink, Lizenz/Quellenvermerk sowie eigener Karten-Prüfstatus und Prüfdatum erfasst. Diese Felder ändern weder historische Quellenangabe noch historischen Prüfstatus. Ein noch ungeprüfter Kartenpunkt bleibt von der Karte ausgeschlossen. Bestehende historisch geprüfte HTTPS-OpenStreetMap-Markierungsquellen (`mlat`, `mlon`) bleiben als Rückfall nutzbar. Kartenmittelpunkte, Ortsnamen oder Anschriften allein werden nicht geocodiert. Wenn keine belegten Koordinaten vorliegen, gibt es einen transparenten Hinweis und die weiterhin vollständige Ortsliste. Koordinaten und Quellen bleiben in den bestehenden Datensätzen.
* Fotoherkunft-/Kontextkarten ergänzen die Freigabe und die sichtbaren Original-Bildnachweise. Nicht belegte Felder bleiben als „Nicht dokumentiert“ erkennbar. Herkunft ist keine neue Lizenz.
* Keine externen Karten, Schriften, Tracking-Pixel oder Skripte nötig. Menüs, Links und Inhaltsstruktur funktionieren ohne JavaScript; verknüpfte Originalansichten bleiben erreichbar. Ein dezenter scrollbezogener Bildeffekt wird nur in unterstützten Browsern bei nicht reduzierter Bewegung aktiviert; kein Text wird für eine Animation verborgen.
* Die Website bleibt nach dem Wechsel auf eine vorhandene Vorlage dieselbe. Alle Verwaltungsdaten und Zugänge bleiben getrennt.

## Prüfung

Die Design-HTTP-Prüfung umfasst die neue Auswahl und die geschützte Vorschau ohne Schreibvorgang. Browserprüfungen verwenden die realen PHP-Einstiege mit synthetischen Testdaten bzw. isolierten Kopien; keine Live-DB wird angefasst. Kontrast, Zoom, Tastaturbedienung und Rechte der jeweiligen veröffentlichten Originale bleiben zusätzlich redaktionell zu prüfen.
