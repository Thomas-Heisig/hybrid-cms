# Echte Theme-Vorschau

In **Gestaltung → Themes** öffnet die Vorschau auf jeder Theme-Karte die aktuelle veröffentlichte Website in genau diesem Theme. Desktop- und Mobilansicht sind umschaltbar, eine interaktive Vollansicht steht im neuen Tab zur Verfügung. Die gespeicherten Einstellungen und das aktive Theme bleiben unverändert. Es wird nur die ausgewählte Vorschau geladen.

Die eingebettete Vorschau ist ausschließlich für angemeldete Administratoren verfügbar, nutzt ein sitzungs- und websitegebundenes, 20 Minuten gültiges HMAC-Token und ist auf einen schreibgeschützten GET-Aufruf von index.php beschränkt. Nur diese explizit signierte Einbettung erlaubt gleichursprüngliche Frames; Formulare und Skripte werden durch die Sandbox gesperrt. Reguläre öffentliche und Adminseiten sind weiterhin nicht einbettbar. Entwürfe werden nicht zur Vorschau hinzugefügt.
## Redaktionelle Live-Textvorschau

Die authentifizierte POST-Vorschau `preview-unsaved.php` markiert erfolgreich gerendertes HTML mit `X-CMS-Preview: unsaved-v1`. Der Editor prüft HTTP-Erfolg, HTML-Medientyp und diesen Marker, nicht die übersetzte Hinweismeldung. Damit funktionieren native Seiten und Betreiber-gepinnte Kompatibilitätsvorlagen gleichermaßen. Fehlende Anmeldung, Fehler oder der separate Freigabecheck werden nicht als Vorschau angezeigt. Die eingebettete Anzeige bleibt sandbox-isoliert und erhält eine restriktive CSP (keine Skripte oder Formularaktionen). Sie verändert keine gespeicherten Fassungen; interaktive Rechner sind im getrennt geöffneten, geschützten Vorschaufenster prüfbar.
