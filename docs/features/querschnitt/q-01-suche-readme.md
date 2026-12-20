# Q-01 · Suche verwenden

In einer PHP-Installation **Suche** in der Navigation öffnen oder `/suche` aufrufen. Mindestens zwei Zeichen eingeben und bei Bedarf ein Thema wählen; alternativ nur ein Thema auswählen. Die Zahlen zeigen die öffentlichen Treffer pro Thema. Die Treffer führen zu den jeweiligen Detailseiten.

Die Suche berücksichtigt Titel und Inhalt veröffentlichter klassischer und strukturierter Datensätze sowie veröffentlichte Themen und Beziehungen. Entwürfe und zurückgezogene Inhalte erscheinen nicht. Während ein neuer Entwurf bearbeitet wird, bleibt die zuletzt veröffentlichte Fassung auffindbar. Nach einer Rücknahme verschwindet sie bei der nächsten Anfrage.

**Beispiel:** Suche nach „Stein“ und wähle anschließend ein veröffentlichtes Thema. Wenn eine klassische Seite ohne Thema erwartet wird, wieder **Alle Themen** wählen. Die Zahlen in der Themenliste zeigen die Texttreffer je Thema vor Anwendung des gewählten Themenfilters; die Trefferliste zeigt dagegen nur die tatsächlich gewählte Kombination. Der Katalog unter **Inhalte** ist davon getrennt und filtert Karten nach Typ und Thema, nicht nach Volltext.

Der Index wird bei jeder Anfrage in PHP aus dem ausgewählten JSON-, SQLite- oder MariaDB-Speicher aufgebaut. Es gibt keinen externen Suchdienst und keinen separaten JSON-Suchendpunkt. Die statische Demo hat keine PHP-Suche.

CMS-07 prüft weiterhin ausdrücklich konfigurierte Detailseiten, auch ohne Suche. Die optionale PHP-Funktion `listSearchableDetailUrls()` kann später die Ermittlung solcher Seiten unterstützen, ersetzt aber keine Prüfung und ändert keine CMS-07-Konfiguration.

Weitere Einzelheiten stehen in der [Spezifikation](q-01-suche.md).
