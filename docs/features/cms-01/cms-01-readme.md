# CMS-01 · Entwurfsvorschau verwenden

In der Redaktion gibt es zwei Vorschauwege:

1. **„Aktuelle Eingaben ansehen (neuer Tab)“** zeigt, was gerade im Formular steht, einschließlich des gewählten Textformats. Du musst dafür nicht speichern. Der Editor bleibt zum Weiterarbeiten offen.
2. **„Gespeicherten Entwurf in der Vorschau öffnen“** zeigt genau die gespeicherte Fassung eines Entwurfs. Nach dem Speichern einer neuen Fassung den aktuellen Link aus dem Editor öffnen.

Beide Wege benötigen eine gültige Redaktionssitzung. Ungespeicherte Eingaben werden per Formular und mit CSRF-Schutz übertragen, nicht in der Adresse. Eine falsche oder veraltete Fassungsnummer, ein bereits veröffentlichter Datensatz oder eine fehlende Anmeldung geben für den gespeicherten Entwurf keine Daten preis.

Vorschau speichert und veröffentlicht nichts. Sie nutzt das gleiche Seitenlayout, lässt Canonical- und Schema.org-Metadaten bewusst weg und wird nicht gecacht. Entwürfe erscheinen nicht in öffentlichem HTML, REST-API oder im statischen Demo-Export. Die Vorschau ist kein öffentlicher Freigabelink.

Zum Prüfen statt Ansehen: [Freigabecheck im Editor](../cms-02/cms-02-freigabe-im-editor.md).
