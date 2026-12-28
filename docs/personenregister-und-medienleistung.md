# Personenregister und schnelle Medienvorschauen

## Redaktion

Der neutrale Inhaltstyp **Person** nutzt dieselben Fassungen, Veröffentlichungen, Rechte und Beziehungen wie andere Inhalte. Die öffentliche Übersicht `index.php?ansicht=personen` zeigt ausschließlich aktuelle, veröffentlichte und gelistete Personen. Sie ist nach Sortiername alphabetisch geordnet, durchsuchbar und paginiert. Im Website-Editor kann `Personenverzeichnis` als Menü- oder Footerziel gewählt werden. Eine Website kann alternativ direkt auf die Übersicht verlinken.

Optional können pro Site öffentliche Textfelder `person_sort_name`, `person_life_dates`, `person_role` und `person_place` angelegt werden. Fehlt der Sortiername, wird der Titel genutzt. Verknüpfungen zu Veröffentlichungen und geprüften Quellen verwenden die bestehenden CMS-Beziehungen. Biografische Angaben, Bildrechte und Daten lebender Personen müssen vor Veröffentlichung redaktionell geprüft werden; private Kontaktdaten und sensible Felder gehören nicht in das öffentliche Register. Unbekannte Daten bleiben offen.

## Leistung

Die idempotenten Indizes in `core/database/schema/content-performance.sql` beschleunigen Versionsmedien, Dateivarianten und Quellenbezüge. Bei Neuinitialisierung und bei erneuter Ausführung von `php core/bin/initialize-split-databases.php <Instanz-Root>` werden diese Indizes ergänzend angelegt. Das Datenschema bleibt Version 5. Vor Anwendung an bestehenden Produktivdatenbanken eine überprüfte Sicherung erstellen.

Der öffentliche Medienendpunkt akzeptiert optional `thumb=320`, `thumb=640` oder `thumb=1280`. Kompakte Bilder, Karten und Lesebilder verwenden kleinere Vorschauen; die Originalansicht bleibt unverändert erreichbar. Die Vorschau wird aus dem geprüften Original erzeugt. Wie beim Original bleiben aktuelle Veröffentlichungen, Freigaben, Dateigröße, Prüfsummen und MIME-Typ zwingend. Für zurückgezogene oder ungeprüfte Dateien gibt es auch keine Vorschau. Es gibt keinen persistenten öffentlichen Cache, der einen Rechteentzug überlebt.
