# Freigegebene Funktionsblöcke pro Inhalt

In einer klassischen Seite, einem Beitrag oder Projekt das Textformat
**Strukturierter Text** auswählen. Einen Block als eigene Zeile einsetzen:

```text
:::block faq {"frage":"Kann ich die Seite ohne Anmeldung lesen?","antwort":"Freigegebene Inhalte sind öffentlich. Entwürfe bleiben in der Redaktion."}
```

Der FAQ-Block erscheint an genau dieser Stelle als aufklappbare Frage mit
Antwort. Dies funktioniert per Tastatur und ohne JavaScript. Andere Seiten
werden durch das Einfügen nicht geändert. Mit der Entwurfsvorschau prüfen,
dann nach den üblichen Regeln freigeben. In Klartext und in einem eingezäunten
Codebeispiel bleibt dieselbe Zeile normaler, inaktiver Text.

Die Feldnamen sind verbindlich, Inhalte sind kurze Texte auf einer Zeile.
Maxtiefe und Länge sind beschränkt. Keine HTML-Tags, URLs zu Skripten,
HTML-Ereignisattribute, PHP, JavaScript oder Dateipfade werden ausgeführt.
HTML-Zeichen in Frage und Antwort erscheinen als Text. Ein ungültiger oder
unbekannter Block verhindert die Freigabe über den Editor, kann aber im
Entwurf korrigiert werden. Er wird nie als aktiver Inhalt gerendert.

## Entwicklung neuer Blöcke

Der Quellkatalog steht in `app/page-blocks.php`. Ein neuer Block benötigt
eine ausdrücklich freigegebene Kennung, eine feste Datenschnittstelle mit
Validierung und einen geprüften, expliziten Renderer. Seine Darstellung und
optionale lokale JavaScript-Dateien sind Teil eines Programm-Reviews, nicht
des Inhaltspakets. Dateien, Handler-Namen und Script-URLs lassen sich nicht
im Editor angeben. Dieser Katalog ist getrennt von den installierbaren,
bereits nach festen Global-Slots arbeitenden CMS-Erweiterungen.

Die öffentliche [statische Lesedemo](https://thomas-heisig.github.io/hybrid-cms/erste-inhalte.html)
zeigt den gleichen Block ohne eine Redaktion oder ausführbaren Inhalt.

## Einfügen im Editor

Im strukturierten Text stehen **Frage und Antwort** sowie **Öffnungszeiten** zur Auswahl. Die Eingabe fügt einen Baustein in den noch nicht gespeicherten Text ein. Danach weiter über Vorschau, Freigabe und Veröffentlichen. [Öffnungszeiten und befristete Hinweise](../cms-13/oeffnungszeiten.md) beschreiben die zulässigen Angaben. Der Wochenplan ist über das Formular pflegbar; Termine für Schließtage und Hinweise lassen sich im strukturierten Baustein ergänzen. Status und befristete Hinweise werden im öffentlichen PHP-Aufruf anhand der Zeitzone berechnet. Eine statische Ausgabe mit tagesaktuellem Status erfordert später einen dynamischen Dienst oder zeitgesteuerten Neubau.
