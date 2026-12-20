# CMS-07 · Je Zielsite anwenden

## Ziel und Abgrenzung

Jede echte Zielsite erhält einen eigenen Eintrag in `config/sites.json` außerhalb des Webroots. Nach jedem Deployment wird die betroffene Site einzeln über ihre öffentliche HTTPS-Ausgabe geprüft. `--all` führt dieselbe Prüfung nacheinander für jede konfigurierte Site aus; es aggregiert keine Sites zu einer gemeinsamen Prüfung.

Eine grüne GitHub-Action, ein funktionierendes Nachbarprojekt oder die neutrale GitHub-Pages-Demo ist kein Nachweis für eine echte Zielsite. Die Prüfung gibt keine Seiteninhalte oder Zugangsdaten aus und verändert weder Inhalte noch Freigabe- oder Veröffentlichungsstatus.

## Anforderungen und Abnahme

- Jeder Eintrag enthält eine eindeutige ID, HTTPS-Basisadresse, erwarteten Titel oder Inhaltsmarker der Startseite, kanonischen HTTPS-Host und mindestens eine Detailseite. Fehlende oder ungültige Pflichtangaben werden bereits beim Laden mit Site-ID gemeldet; vor einer Korrektur startet keine Prüfung.
- Startseite, kanonischer Host und jede konfigurierte Detailseite werden nach den [CMS-07-Prüfregeln](cms-07-veroeffentlichten-stand-pruefen.md) geprüft. Eine Hosting-Standardseite mit HTTP 200 ohne erwartete Identität oder passenden Host ist ein Fehler.
- CLI-Aufrufe mit Site-ID oder `--all` geben je geprüfter Site ihre einzelnen Befunde aus. Mindestens ein Fehler ergibt Exitcode 1; nur wenn alle ausgewählten Sites die Pflichtprüfungen bestehen, ergibt sich Exitcode 0.
- `--after-deploy <site-id>` und **Nach Deployment prüfen** starten dieselben Prüfungen für genau eine Site und kennzeichnen den manuellen Anlass sowie den UTC-Zeitpunkt des Prüfabschlusses. Sie führen kein Deployment aus und belegen nicht, wann oder ob eines stattgefunden hat.
- Ein konkreter Release-Nachweis benötigt zusätzlich die konfigurierte Release-ID und die in CMS-07 verlangten Identitäten der Detailseiten. Ohne diese Angaben bedeutet ein erfolgreiches Ergebnis lediglich **ERREICHBAR**, nicht **RELEASE BESTÄTIGT**.
- In der authentifizierten Redaktion stehen für jede konfigurierte Site **Jetzt prüfen** und **Nach Deployment prüfen** zur Verfügung. Fehler und Lösungshinweise werden einzeln angezeigt; Ergebnisse gelten nur für die aktuelle Anfrage.
- Redirect-Ketten werden unabhängig vom CMS-Speicher und von CMS-05 über HTTP aufgelöst. Die bestehenden Grenzen für HTTPS, erlaubte Hosts, öffentliche IP-Adressen und Anzahl der Redirects gelten unverändert.

Die Bereitstellung des Werkzeugs ersetzt nicht die tatsächliche Konfiguration und Prüfung jeder realen Zielsite. Bis diese durchgeführt wurde, bleibt der entsprechende Betriebspunkt offen.
