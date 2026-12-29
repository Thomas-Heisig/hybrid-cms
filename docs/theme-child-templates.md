# Kindvorlagen und Vorlagenvererbung

Eine Installation kann eigene, versionierte Kindvorlagen für jede vorhandene
Core-Basisvorlage anlegen. Anders als eine Kopie des Core-Themes bleibt dabei
der **vollständige Renderer der Basisvorlage** (Header, Navigation, Startseite,
Inhalts-, Übersichts- und Suchseiten, Footer und die vorhandenen Funktionen)
erhalten. Kindvorlagen übernehmen nur definierte Gestaltungs- und
Layoutvorgaben. Der Core bleibt neutral; Website-spezifische Anpassungen
bleiben im getrennten Website-Datenbestand.

## Im CMS verwenden

1. **Gestaltung → Themes**, gewünschte Basisvorlage konfigurieren.
2. Gewünschte Gestaltungsoptionen speichern. Unter **Kindvorlage als neue
   Version anlegen** Kennung, Anzeigename und Version eingeben, z. B.
   `meine-edition`, `Meine Edition`, `1.0.0`.
3. Optional für einzelne Inhaltstypen einen vorhandenen Layouttyp wählen.
   Die Kindvorlage übernimmt die gespeicherten Overrides der Basisvorlage
   (und gegebenenfalls bereits geerbte Overrides); nicht veränderte
   Core-Standards bleiben bewusst geerbt.
4. Eine neue Version wird **nicht automatisch aktiviert**. In der
   Konfiguration unter **Vorlagenvererbung** die gewünschte Version wählen,
   den Website-Override aktivieren und speichern. Die vorhandene
   authentifizierte Live-Vorschau verwendet diese Einstellungen.
5. Individuelle Website-Overrides haben weiterhin Vorrang. Bei Bedarf
   **Nur Website-Overrides entfernen (Kindvorlage behalten)** verwenden.
   Inhaltsfassungen mit einem expliziten Layout behalten dieses.
6. Weitere Versionen unter derselben Kennung aber neuer Versionsnummer
   speichern. Vorherige Versionen bleiben auswählbar. Auswahl der
   Basisvorlage oder ein vollständiger Reset entfernt die aktive
   Kindvorlagen-Auswahl, nicht die gespeicherten Kindvorlagen-Versionen.

Die Layoutvorgaben gelten **für die Darstellung** von einzelnen Inhalten mit
dem jeweiligen Typ, sofern ihr eigenes Layout nicht ausdrücklich festgelegt
ist. Sie erzeugen keine neue Inhaltsfassung, schreiben keine Datenbank um und
verändern weder Veröffentlichungsstatus noch Zugriffs- und Medienrechte.
Bestehende Standardvorlagen für neu angelegte Inhalte und deren Versionierung
bleiben eigenständig und unverändert.

## Dateien, Sicherheit und Updates

`content-data/site-config/theme-child-templates.json` ist eine separate
Website-Konfigurationsdatei (maximal 32 Versionen und 64 KiB), die mit den
Website-Daten gesichert wird. Beispiel, mit der echten lokalen Site-ID:

```json
{
  "schema_version": 1,
  "site_id": "beispiel",
  "profiles": [
    {
      "id": "meine-edition",
      "version": "1.0.0",
      "name": "Meine Edition",
      "extends": "heimatatlas",
      "defaults": {
        "accent": "#315447",
        "body_size": "18",
        "hero_title": "Unser Heimatatlas"
      },
      "layouts": {
        "post": "uebersicht",
        "chapter": "artikel"
      }
    }
  ]
}
```

Die Auswahl wird in der normalen Theme-Konfiguration unter
`child_template` als `meine-edition@1.0.0` gespeichert. Der Core validiert
Version, Website-ID, existierende Basisvorlage, alle überschriebenen Felder
und alle Layouttypen; beliebige Skripte, PHP-Templates, HTML, externe
Dateipfade und ungeprüftes CSS sind keine Kindvorlagenfelder.
Eigene CSS-Werte unterliegen der bereits bestehenden strengen
CSS-Eingabevalidierung. Aktivieren eines Bildverweises unterliegt weiterhin
den vorhandenen Regeln für freigegebene Medien bzw. Website-Dateien.
Nur Administratoren können Versionen anlegen, mit CSRF-Prüfung,
Änderungsstandsschutz, atomarem Speichern und Auditprotokoll. Eine Version
kann über die Oberfläche nicht überschrieben werden. Ein Betreiber sollte
Versionen bei dateibasierter Wartung ebenfalls unverändert lassen.

Fehlt eine ausgewählte Version oder ist der optionale Katalog beschädigt,
wird die vollständige Basisvorlage verwendet; gespeicherte Einstellungen
und die Versionsauswahl bleiben bestehen. Die Administration zeigt den
Fehler an. Falls ein künftiger Core inkompatible Felder entfernt, muss die
Kindvorlage geprüft bzw. in einer neuen Version angepasst werden. Eine
Wiederherstellung des alten Datenstands stellt auch die alte Auswahl wieder
her. Es gibt keine Änderung an bestehenden Themes oder Inhalten ohne
ausdrückliche Auswahl einer Kindvorlage.
