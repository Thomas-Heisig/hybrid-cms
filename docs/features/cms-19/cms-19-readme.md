# CMS-19 · Private KI- und Redaktionsvorschläge

## Ablauf

1. Redaktion anmelden und `admin-ai-proposal.php` öffnen (Menüeintrag **KI- und Redaktionsvorschläge**).
2. Seitentitel, freie Adresse, Typ, optionalen Kurztext, Herkunft (z. B. Redaktion oder ein Modell), Quellenhinweise und Vorschlagstext einfügen. Pro Quelle sind Titel, URL oder Signatur sowie der Bezug zur Aussage sinnvoll. Keine Geheimnisse im Text hinterlegen. Die Angaben sind redaktionelle Angaben; das CMS hat die Quellen nicht selbst geprüft.
3. **Zur privaten Prüfung** zeigt genau den Text einschließlich der Quellen und Herkunft an. Dieser Schritt speichert keinen Inhalt in der Datenbank. Die Vorschau liegt höchstens 15 Minuten in der aktuellen Anmeldesitzung; ein neuer Vorschlag ersetzt sie.
4. Zum Übernehmen ausdrücklich das Kontrollkästchen bestätigen und **Als neuen Entwurf übernehmen** wählen. Nur die geprüften serverseitig gehaltenen Daten werden als neuer Arbeitsentwurf gespeichert. Eine vorhandene Adresse führt zum Fehler, bestehende Inhalte bleiben unverändert.
5. Im normalen Inhaltseditor Text, Quellen und Herkunft kontrollieren, bearbeiten und erst nach dem üblichen Freigabecheck bewusst veröffentlichen. Die erste Arbeitsfassung bleibt in der vorhandenen Versionshistorie mit Zeit, Bearbeiter und Quellenhinweisen nachvollziehbar.
6. **Vorschlag verwerfen** löscht die private Vorschau. Die Vorschau ist nicht im Backup oder in öffentlichen Ausgaben; akzeptierte Entwürfe folgen den gewöhnlichen Inhalts- und Sicherungsregeln.

## Sicherheit und Grenzen

- Kein eigener API-Schreibzugriff, kein Modellaufruf, kein automatisches Abrufen eingefügter URLs und keine autonome Veröffentlichung. Manuell vorbereitete lokal erzeugte oder anderswo erstellte Vorschläge können importiert werden, nicht automatisiert freigegeben.
- Bestehende Owner-Anmeldung, CSRF, kurzlebiger Review-Token, Escaping und native Speicherprüfung. Die Übernahme verbraucht den Token, wiederholte oder veraltete Anfragen speichern nichts. Die Adresse wird im Speicher unter seinen nativen Sperren geprüft.
- Keine neue Speichertabelle und keine Schemaänderung. JSON, SQLite und MariaDB verwenden denselben klassischen Arbeitsentwurf. Die Vorschau ist bewusst keine dauerhafte Aufgabenliste. Die Herkunft und Quellen sind Inhalt der ersten Fassung, keine gesonderte bestätigte externe Identität.
- Diese neutrale Seite verwendet die Owner-Berechtigung. Websites mit eigenen Redaktionskonten müssen beim Einbinden eine geeignete edit-Berechtigung und den tatsächlichen Fassungsschreiber an den eigenen Adapter binden; niemals eine anonyme oder reine API-Identität als menschliche Freigabe ausgeben.
- Bestehende Website-eigene lokale Modell-Generatoren können die Eingabefelder befüllen. Die neutrale Prüfung selbst übermittelt keine Daten. Beim Austausch einer site-spezifischen Route ggf. vorhandene Rollenprüfung, Audit-Aufzeichnung und den lokalen Generator getrennt übernehmen.

## Abnahme

`python3 tests/cms19-proposal-http.py json` bzw. `sqlite` in einer frischen PHP-Testumgebung; MariaDB nur mit dediziertem Wegwerf-Testziel (CI). Der Test startet eine getrennte HTTP-Instanz, prüft Gastzugriff, CSRF, Quellenpflicht, Escape, Wechsel und Verwerfen eines Vorschlags, falschen Token, fehlende Bestätigung, exakte Übernahme trotz manipuliertem POST, Adresskonflikt, native Versionshistorie und Unsichtbarkeit für Startseite, Detailseite, öffentliche API und Suche.

Im statischen GitHub-Pages-Demoexport bleibt das Backend ohnehin ausgeschlossen. Mit einem akzeptierten privaten Entwurf greift auch der bestehende Export ausschließlich auf veröffentlichte Fassungen zu. Ein produktiver Site-Adapter und eine tatsächliche KI-Anbindung sind getrennte Arbeitsschritte.
