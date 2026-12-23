# Q-03 · Lokale Linkprüfung

**Betrieb & Sicherheit → Linkprüfung** öffnet die Eigentümer-Prüfung für die aktuelle Website. Auf **Öffentliche Links prüfen** klicken. Die Prüfung speichert nichts, ruft keine fremden Server auf und liest keine durch Linkziele angegebenen Dateien. Sie arbeitet mit den tatsächlich veröffentlichten Fassungen (auch bei gleichzeitig vorhandenem Arbeitsentwurf).

- Defekte klassische bzw. strukturierte Ziele: Adresse oder Freigabe prüfen.
- Redirect-Schleife oder nicht aufgelöste Kette: Regel anhand ihrer ID in der Redirect-Verwaltung prüfen. Das Laufzeit-System löst nur eine Weiterleitung zu einem veröffentlichten Ziel auf.
- Gültige Regeln: Zieladresse wird angezeigt; sie muss veröffentlicht sein.
- Geschützte/interne Ziele: nicht öffentlich verlinken.
- Nicht bewertet: externe Adressen, E-Mail, statische Dateien, nicht registrierte projektspezifische Routen, unbekannte Sprungmarken. Eine erfolgreiche lokale Prüfung ist **kein** Nachweis für die tatsächliche Online-Erreichbarkeit, HTTPS, Dateibytes oder Serverkonfiguration (CMS-07 bleibt maßgeblich).
- Der Bericht identifiziert die veröffentlichte Quellseite und die Linknummer im gerenderten Inhaltsbereich oder die Redirect-Regel-ID. Ungeprüfte Zieladressen werden absichtlich nicht ausgegeben; damit bleiben beispielsweise eingebettete Zugangsdaten, geheime Abfragewerte oder nichtöffentliche Zielnamen aus dem Diagnosebericht heraus.

Die Prüfung durchsucht die öffentliche Startnavigation, alle veröffentlichten klassischen Inhalte (nicht nur die ersten 50 der Startseite), strukturierte Beiträge/Kapitel und deren bekannte Katalogpfade. Sie berücksichtigt bekannte lokale Kernrouten, veröffentlichte Medienmetadaten und im Artikel/Kapitel erzeugte Inhaltsmarken. Vollständiges Layout, Footer, generierte Beziehungslisten, projektindividuelle Funktionen und externe Ziele sind nicht Bestandteil dieser Inhaltsprüfung.

Die Menge ist begrenzt: höchstens 5.000 Quellen, 20.000 Links, 4 MiB Link- und Ankerzeichen, 20.000 Weiterleitungen und 1.000 Ergebniszeilen. Ein unvollständiges Ergebnis muss als solches bearbeitet werden.

## Kommandozeile

Im Programmverzeichnis der betroffenen Instanz:

```sh
php bin/check-links.php
```

JSON-Ausgabe, Exit-Code 0 bei abgeschlossener Prüfung ohne bekannte Probleme, 1 bei Problemen oder unvollständiger Prüfung, 2 bei internem Fehler. Nicht bewertete externe oder statische Ziele sind kein Fehlernachweis.

## Erweiterung

Projektadapter dürfen über feste PHP-Funktionen das öffentliche klassische Inhaltsmarkup, die öffentliche Navigation oder das Ergebnis bestimmter zusätzlicher öffentlicher Routen an die Prüfung übergeben. Dabei dürfen ausschließlich tatsächlich veröffentlichte Inhalte der aktuellen Instanz ausgewertet werden. Keine HTTP-Abfrage, keine frei konfigurierbare Codeausführung. Die neutrale Demo verwendet diese Hooks nicht. Die gemeinsame Funktion `structuredNarrativeFormat()` wird sowohl vom öffentlichen strukturierten Detailrenderer als auch von der Linkprüfung verwendet. Ein vertrauenswürdiger Site-Adapter darf mit `hybridCmsSiteStructuredNarrativeFormat(StructuredItem $item)` die tatsächlich eingesetzte Darstellung (`plain` oder `structured`) festlegen. Ungültige Formate führen zu einem Fehler, nicht zu einem stillen Ausblenden vorhandener Verweise.

Die Tests `tests/q-03-link-audit.py` prüfen JSON und SQLite anhand neutraler Fixtures: veröffentlichte Fassung neben Arbeitsentwurf, nichtöffentliche Ziele, Weiterleitung, Schleifen und Ketten, strukturierte Inhalte, Pagination, geschützte Route, Sprungmarken, CSRF und unveränderte gespeicherte Daten.
