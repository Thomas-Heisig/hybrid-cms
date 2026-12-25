# Q-06 · Isolierte HTTP-Redaktion

Diese Ausbaustufe schaltet **keine bestehende Installation** um. Sie nutzt
die tatsächlichen Einstiegspunkte `admin.php`, `index.php`,
`structured.php` und `topics.php` im lokalen Prüfserver und denselben
kanonischen Store sowie die gemeinsame Fassade. Eine gewöhnliche
Installation ohne Prüfmodus verwendet unverändert ihre native Redaktion;
es gibt keine automatische Migration und keinen stillen Fallback bei
einer fehlerhaft konfigurierten Prüfinstallation.

## Bedienung im isolierten Prüfmodus

- Ein Menüpunkt **Alle Inhalte**, aushilfsweise führen die beiden alten
  Menü-URLs in dieselbe Inhaltsliste. Rollen sind fachliche Eigenschaften
  desselben Datensatzes: Beitrag, Seite, Thema, Kategorie, Ort, Chronik,
  Quelle, Sammlung/Übersicht, Navigation, Projekt, Leistung, Referenz, Kapitel.
- Such- und Rollenfilter, neue Inhalte, gemeinsamer Text-/Titel-/Adresseditor
  sowie ein gemeinsames durchsuchbares Feld für globale Inhaltsbeziehungen,
  gespeicherte öffentliche
  Fassung und Versionsübersicht.
- Optionaler Veröffentlichungszeitraum mit expliziter Zeitzone; die Auswahl „Zeitgrenzen ausdrücklich ändern“ speichert beide Angaben als Workflowfelder derselben Arbeitsfassung. Ohne Auswahl bleiben auch alte, ungeklärte Werte unverändert. Kein Zeitpunkt allein veröffentlicht einen Entwurf.
- Entwurf speichern, gespeicherte Fassung ausdrücklich veröffentlichen,
  Veröffentlichung zurückziehen; veraltete Bearbeitungen erhalten HTTP 409.
- Alte veröffentlichte Adressen werden an die richtige globale Identität
  gebunden; auch gleichlautende alte Namensräume bleiben getrennt. Die
  öffentliche Prüfseite und ihre zugeordneten Inhalte lesen ausschließlich
  die veröffentlichten Fassungen und Beziehungen.

## Sicherheitsgrenze

Der neue Prüfrouter ist nur mit PHP-CLI-Server und expliziter
`CMS_CANONICAL_ISOLATED_TEST=1`-Umgebung auf Loopback verfügbar.
Ein zu der leeren Testinstallation passender privater Marker ist Pflicht.
Die bisherige Datenbank dient dort ausschließlich der echten
Administrator-Anmeldung und enthält keine Inhalte oder Weiterleitungen;
jeder Aufruf prüft das. Alte Schreibbefehle und alle nicht freigegebenen
HTTP-Einstiegspunkte werden abgewiesen. Es gibt keinen request-basierten
Schalter, keine HTTP-Migration, keinen Download der Datenbank, keinen
Zugang über eine reguläre Produktions-Webserver-Konfiguration.

Die bestehende Owner-Authentifizierung, Passwortprüfung, Rate-Limit,
Sitzungserneuerung/-ablauf und Bindung an die serverseitig geprüfte
Installations-ID, CSRF-Prüfung und Abmeldung gelten für
die neue Redaktion. Redaktionskonten/RBAC werden in diesem Inkrement
nicht erweitert; der Owner ist der einzig zugelassene Bearbeiter.
Der Prüfmodus nutzt nur escaped Textdarstellung – er publiziert keine
ungeprüften Bilder oder aktives HTML. Dies ist kein Ersatz für die
bisherigen Freigabe-/Barrierefreiheits- und Medienrechteprüfungen.

## Reproduzierbar prüfen

```sh
python3 tests/canonical-editorial-http.py
```

Der Test erstellt zwei getrennte frische temporäre Installationen (JSON
und SQLite), richtet Testpasswörter ein, erzeugt ausschließlich fiktive
Inhalte und öffnet einen Loopback-PHP-Server mit den echten Entrypoints.
Er prüft die normale native Redaktion ohne Schalter, fehlerhaften
Prüfmodus ohne Router, Anmeldung/CSRF und Abweisung einer absichtlich manipulierten Installations-ID in der serverseitigen Sitzung, alte URLs, Entwurfs-/Publikationsgrenze,
Rollen und Beziehungen, Versionskonflikt, ungültige Zeiterfassung (422), Zeitgrenzen nur nach expliziter Veröffentlichung, Ausblendung zugehöriger Listen/Relationen, Rückzug, Abmeldung und
Sperre alter Writer. Danach müssen beide nativen Inhaltsspeicher leer sein.
Anschließend werden ausschließlich im temporären Test ein falscher Marker
und ein absichtlich angelegter Legacy-Datensatz nachgewiesen: beide
Konstellationen müssen vor jedem redaktionellen Zugriff HTTP 503 liefern.

## Vor produktiver Migration weiterhin offen

Der vollständige Block-/Richtexteditor, Freigabecheck, mediengebundene
Rechte/Upload, individuelle Feldschemata (Ortskoordinaten, Chronikdaten,
Quellenattribute), redaktionelle Vorschlagsannahme, Revisionen wiederherstellen,
übersichtliche Beziehungen bei großen Datenmengen, Rollen/Berechtigungen
einschließlich Team/Mandanten, produktiver Router/Theme und alle
Such-/API-/MCP-/Schema-/Menü-/Sammlungs-/Chronik-/Kartendarstellungen,
Weiterleitungen, Import/Export und komplette Sicherung/Restore müssen
noch auf den kanonischen Vertrag umgestellt werden. Die statischen
Projektkategorien und redaktionellen Sidecars sind noch nicht vollständig
migriert. Vor Freigabe ist die komplette Aufrufermatrix sowie ein
isolierter vollständiger Restore-/Public-Paritäts-/Rollback-Nachweis nötig.
Der aktuelle Produktionsmodus bleibt unangetastet.
