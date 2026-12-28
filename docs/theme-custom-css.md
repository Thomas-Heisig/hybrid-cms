# Begrenztes eigenes CSS im Theme-Expertenmodus

Die Konfiguration **Eigenes CSS (Expert)** ergänzt die gemeinsamen Design-Einstellungen. Sie wird pro Theme als `custom_css` in der bestehenden Website-Theme-Konfiguration gespeichert, nicht in der Core-CSS-Datei. Deshalb kann der Core aktualisiert werden, ohne diese Website-Einstellungen zu ersetzen. Die geltenden Backup-/Wiederherstellungsregeln für Website-Konfigurationen gelten unverändert.

## Bedienung

1. Im Admin unter Themes das gewünschte Theme konfigurieren.
2. In **Eigenes CSS (Expert)** den Website-Override aktivieren und beispielsweise Folgendes eintragen:

```css
h2 { color: #355577; font-size: 28px; }
.atlas-card { border-color: #355577; border-style: solid; border-width: 1px; border-radius: 8px; }
```

3. **Speichern und echte Vorschau öffnen** speichert unter der bestehenden Bearbeitungsrevision und öffnet die gesicherte Desktop-/Mobilvorschau. Das gewählte Theme wird nicht aktiviert. Auf einem bereits aktiven Theme wirkt das gespeicherte CSS sofort. Bei einer Testanpassung kann zunächst ein inaktives Theme gewählt werden.
4. Einzelnes CSS zurücksetzen: nur den Website-Override dieses Felds abwählen und speichern. Alle anderen Einstellungen bleiben erhalten.

## Bewusste Grenzen

Dies ist kein Upload- oder Ausführungsmechanismus für beliebiges CSS. Der Parser akzeptiert bis zu 2048 ASCII-Bytes, maximal 16 verschiedene Regeln und 64 Eigenschaften insgesamt (höchstens 8 pro Regel). Jede Regel benötigt genau einen freigegebenen Selektor. Die aktuelle Selektor- und Eigenschaftsliste wird im Editor aus dem tatsächlichen Register angezeigt. Farbwerte sind Hexwerte; Längen, Typografie und Rahmen sind auf begrenzte Werte beschränkt. Pixel-Schriftgrößen werden bei der Ausgabe in relative rem-Werte umgerechnet, damit die Lesedarstellung weiterhin vergrößern kann. Keine URLs, Funktionen, Variablen, At-Regeln, Kommentare, Escape-Sequenzen, HTML, Pseudoklassen/-elemente, Attributselektoren oder Verkettungen. Sichtbarkeit, Positionierung, Formulare, Skripte und Berechtigungen können nicht manipuliert werden. Der Server rekonstruiert ausschließlich validierte Regelbestandteile im öffentlichen Inhaltsbereich des jeweiligen Themes. Quellenangaben werden nicht entfernt; die Lesedarstellung mit hohem Kontrast bleibt verfügbar.

Fehlerhafte Regeln werden vollständig abgelehnt; der zuletzt gespeicherte Stand bleibt erhalten. Der Benutzer sieht den fehlerhaften Entwurf im Editor und kann ihn korrigieren. Normale Theme-Defaults bleiben unverändert, wenn der CSS-Override leer oder deaktiviert ist.

## Tests

`php tests/theme-custom-css.php` prüft erlaubte Regeln, Eingabe- und Größenlimits, CSS-Injektionsversuche, Anmeldung, Revisionen, Vorschau, Backend-Isolation sowie gezieltes Zurücksetzen. Die Chromium-Prüfung vergleicht tatsächliche berechnete Stile einer CMS-Seite. Es werden ausschließlich temporäre Testinstanzen genutzt.