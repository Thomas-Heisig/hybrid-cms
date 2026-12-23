# Öffentliche Identität und Schema.org

Die JSON-LD-Ausgabe ist standardmäßig aus. Setze **`CMS_PUBLIC_BASE_URL`** in der
Serverumgebung der konkreten Website, beispielsweise
`https://www.example.org/wissen/`. Gemeint ist die echte externe HTTPS-Adresse, nicht
der Pfad zum Dokumentenstamm. Ein DNS-Name ist erforderlich. Querystring, Fragment,
Zugangsdaten, IP-Adressen und lokale Adressen sind nicht zugelassen. Bei fehlender
oder ungültiger Einstellung fehlen sowohl JSON-LD als auch der kanonische Link.

- Startseite: [WebSite](https://schema.org/WebSite)
- Veröffentlichter Beitrag: [Article](https://schema.org/Article)
- Veröffentlichte Seite oder veröffentlichtes Projekt: [WebPage](https://schema.org/WebPage)

Titel, Kurztext und ggf. Publikationsdatum kommen aus demselben öffentlichen Datensatz
wie die HTML-Seite, unabhängig vom gewählten Speicher. Die kanonische URL und die
Identität des Webauftritts kommen allein aus der Konfiguration, nie aus Request- oder
Proxy-Headern. Artikelinhalt, Medien, Konto- und Administrationsdaten werden nicht
ausgegeben. Auf Fehlerseiten, Entwürfen und in der Redaktion fehlt JSON-LD auch
dann, wenn die Basisadresse gesetzt ist. Die Content Security Policy bleibt unverändert.

Der statische Demo-Build soll diese Variable nicht setzen. Eine Suchindexierung,
Zitation oder Rich-Result-Darstellung lässt sich mit JSON-LD nicht garantieren.


## SEO und Suchvorschau

Die klassischen und strukturierten Editoren zeigen die voraussichtlichen Metadaten der aktuellen Eingaben und getrennt den veröffentlichten Stand. Titel, Kurztext und Adresse pflegen; Hinweise zur Länge sind unverbindlich. Details: [SEO und Suchvorschau](../features/seo/seo-redaktion.md).
