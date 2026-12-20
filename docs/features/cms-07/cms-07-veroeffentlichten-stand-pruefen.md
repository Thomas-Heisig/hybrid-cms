# CMS-07 · Veröffentlichten Stand prüfen

## Ziel und Abgrenzung

Die Prüfung untersucht für jede explizit konfigurierte Site deren öffentliche HTTPS-Ausgabe. Sie liest weder den CMS-Speicher noch Entwürfe und verändert keine Inhalte, Veröffentlichungs- oder Freigabestatus. Die bestehende Sichtbarkeitslogik bleibt unverändert. Die öffentliche Ausgabe muss unabhängig vom verwendeten Speicher erreichbar sein.

Allgemeine CI-Prüfungen und Prüfungen von Nachbarprojekten sind getrennte Signale. Weder ein funktionierendes Nachbarprojekt noch eine erfolgreiche GitHub-Action ist ein Nachweis für die betroffene Site.

## Anforderungen und Abnahme

- Die Startseite liefert HTTP 200 und enthält den exakt erwarteten Titel **oder** den konfigurierten Inhaltsmarker.
- Das HTTPS-Endziel und genau ein absoluter Canonical-Link der Startseite nennen den konfigurierten kanonischen Host.
- Mindestens eine ausdrücklich konfigurierte Detailseite liefert nach Redirect-Auflösung HTTP 200 und nicht leeren Body-Text ohne Skripte und Styles, der sich vom Text der Startseite unterscheidet. Das Endziel darf nicht die Startseite sein und muss auf dem kanonischen Host liegen. Alle konfigurierten Detailseiten werden geprüft.
- Eine Hosting-Standardseite mit HTTP 200 ohne erwarteten Titel/Marker oder ohne passenden kanonischen Host ist ein Fehler, kein Erfolg. Befunde kennzeichnen eine mögliche Hosting-Standardseite.
- Fehlende oder ungültige Pflichtkonfiguration, fehlende Erreichbarkeit, TLS-Fehler, falscher Status, nicht passende Identität, ein fehlender oder falscher Canonical-Link, leere Detailseiten sowie nicht auflösbare oder unzulässige Redirects ergeben explizite Fehler.
- Ein konkreter Release-Nachweis ist optional, aber nie aus bloßer Erreichbarkeit ableitbar. Dazu müssen alle Detailseiten den exakt erwarteten Titel und gegebenenfalls ihren konfigurierten sichtbaren Marker besitzen. Startseite und jede konfigurierte Detailseite müssen genau eine übereinstimmende öffentliche Release-ID im HTML-Head ausliefern.
- Die Befunde enthalten UTC-Prüfzeitpunkt, Site-ID, Prüfung, Status, Nachricht und konkreten Lösungshinweis; bei Release-Prüfungen auch erwartete und beobachtete Release-ID. CLI und Redaktion verwenden dieselbe Prüflogik. CLI-Exitcode 0 erfordert ausschließlich erfolgreiche Prüfungen aller ausgewählten Sites; sonst 1.
- Die Redaktion benötigt Anmeldung und CSRF-Schutz. Es werden nur die konfigurierten Ziele geprüft, keine Antwortinhalte angezeigt und keine Zugangsdaten gesendet.

Redirects werden unabhängig von CMS-05 als HTTP-Redirects verfolgt: maximal fünf, ausschließlich HTTPS und nur zwischen dem konfigurierten Basis- und kanonischen Host. TLS wird geprüft; DNS-Adressen müssen öffentlich sein und werden für die Verbindung gebunden. Damit werden zukünftige Redirects berücksichtigt, ohne dem Server beliebige Netzwerkziele zu öffnen.
