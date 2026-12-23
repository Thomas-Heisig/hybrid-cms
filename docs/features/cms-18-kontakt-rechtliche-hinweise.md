# Kontakt und rechtliche Verweise

Der optionale Kontakt-Eingang bleibt standardmäßig deaktiviert. Wenn das Formular freigegeben ist, wird der Umgang mit Nachrichten vor Absenden beschrieben. Die Redaktion verarbeitet Nachrichten im privaten Eingang; es entsteht dadurch weder eine öffentliche Veröffentlichung noch eine automatische E-Mail-Weiterleitung. Die technische Formularsitzung schützt vor Missbrauch.

Bei veröffentlichten Rechtstexten aus `config/legal-pages.json` erkennt das neutrale Formular die Datenschutz-Slugs `datenschutzerklaerung`, `datenschutz` und `privacy` und zeigt einen direkten Link. Ein nicht veröffentlichter Datensatz wird nicht verlinkt.

Ein vertrauenswürdiger installierter Site-Adapter kann die folgenden optionalen Funktionen bereitstellen:

- `hybridCmsSitePrivacyNoticeUrl(): ?string`: veröffentlichte Datenschutzerklärung der eigenen öffentlichen Datenprojektion.
- `hybridCmsSiteContactInformation(): string`: sichere, vom Betreiber bestätigte Kontaktinformationen als HTML aus der **öffentlichen** Quelle. Beim Aufbau dynamischer Informationen müssen alle variablen Inhalte maskiert werden; niemals interne Kontaktdaten oder Entwürfe ausgeben.
- `hybridCmsSiteLegalOverviewUrl(): ?string`: veröffentlichte kanonische CMS-Übersicht, zu der `rechtliches.php` weiterleitet. Die Standardroute bleibt ohne Hook als Liste konfigurierter veröffentlichter Seiten verfügbar.

Die beiden URL-Hooks akzeptieren nur lokale CMS-Seitenpfade. Keine Benutzeranfrage und kein frei eingegebener Fremdlink bestimmt ein Weiterleitungsziel. Projektadaptern obliegt die Prüfung der Veröffentlichung in ihrer Datenprojektion. Vor Freigabe des Formulars müssen die rechtlichen Informationen, tatsächlichen Kontaktangaben, Zwecke, Rechtsgrundlage, Empfänger und Löschverfahren der einzelnen Website geprüft werden. Keine automatisch erzeugte Rechtskonformität.

Amtliche Hinweise: [§ 5 DDG](https://www.gesetze-im-internet.de/ddg/__5.html), [DSGVO Art. 12/13](https://eur-lex.europa.eu/legal-content/DE/TXT/?uri=CELEX%3A32016R0679), [§ 25 TDDDG](https://www.gesetze-im-internet.de/ttdsg/__25.html).

Die isolierte HTTP-Regression `tests/cms-18-legal-links.py` prüft veröffentlichte gegenüber privaten Rechtstexten, die Kontaktverknüpfung, lokale Weiterleitung und Abweisung unsicherer Hook-URLs.
