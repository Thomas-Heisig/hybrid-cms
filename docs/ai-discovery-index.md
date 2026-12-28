# KI-lesbare öffentliche Website: Phase 1

Die Website besitzt bereits kanonische HTTPS-Links, OpenGraph- und Twitter-Metadaten, Schema.org-JSON-LD (Article/WebPage/WebSite/CollectionPage), hreflang, dynamische Sitemap und robots.txt sowie eine öffentliche JSON-Inhalts-API mit Quellenbezügen. Die folgenden Ergänzungen ersetzen diese Verfahren nicht.

## Optionaler Discovery-Index

Die neue Route `llms.txt` (Apache-Rewrite) bzw. `search-metadata.php?document=llms` ist standardmäßig deaktiviert (HTTP 404). Bewusst pro Website zulassen mit dem booleschen Feld `"public_llms_index": true` in `content-data/site-config/site.json`, zusammen mit der bereits benötigten konfigurierten kanonischen HTTPS-Adresse `public_base_url`. Prüfen, ob ein eigener statischer llms.txt existiert; wie bei sitemap.xml und robots.txt hat er Vorrang. Beim PHP-Entwicklungsserver die direkte PHP-Route verwenden.

Der Index wird aus derselben Auswahl aktuell gültiger Veröffentlichungen wie die Sitemap erzeugt. Er enthält die Startseite, vorhandene öffentliche Übersichten, Quellenübersicht, Sitemap/robots.txt und bis zu 2.000 gelistete Inhaltstitel mit kanonischen Links und Inhaltssprache. Er gibt keine Volltexte, Entwürfe, unlisted, abgelaufenen oder gelöschten Inhalte, anderen Mandanten, privaten Felder, Medienoriginale, Nutzer- oder Systemdaten bzw. geschützten API-Routen aus. Die normale Sitemap bleibt für größere Archive vollständig. Kein Cache und keine externen Anfragen. HTTP GET/HEAD, Fail-closed bei fehlerhafter oder fehlender Aktivierung. Änderungen an einer Veröffentlichung erscheinen beim nächsten Abruf.

`llms.txt` ist ein freiwilliger Orientierungshinweis, kein verbindlicher Webstandard und kein Ersatz für Zugriffsschutz, Robots-Regeln oder Nutzungsrechte. Keine Garantie für Aufnahme, Zitierung oder Ranking; keine automatische Änderung von robots.txt, kein Zulassen von GPTBot/anderen Trainingscrawlern, keine Änderung bestehender Rechte und keine automatische Anmeldung bei externen Suchdiensten. Bestehende eigene robots.txt-Regeln müssen weiter beachtet werden. Niemals vertrauliche Inhalte allein durch robots.txt oder noindex schützen.

Test: `php tests/ai-discovery-index.php`. Synthetische SQLite-Instanz; keine echte Website-Datenbank oder Netzverbindung. Prüft Opt-in, Mandantentrennung, Vorschau/Entwürfe, geplante/abgelaufene/gelöschte/unlisted Inhalte, neueste gültige Publikation, kanonische Links, Markdown-Escaping, Entzug der Listung und Ausgabegrenzen. Bestehende Sitemap-Auswahl wird über den gemeinsamen SQL-Filter unverändert gehalten.
