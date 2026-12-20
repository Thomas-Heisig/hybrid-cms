# CMS-02 · Freigabecheck im Editor

## Zweck

CMS-02 verbindet automatische Prüfungen mit einem dokumentierten manuellen Barrierefreiheitstest. Die Prüfung läuft auf Anforderung im Editor und unmittelbar vor dem Speichern mit Status `Veröffentlicht`. Eine reine [Entwurfsvorschau](../cms-01/cms-01-readme.md) speichert und veröffentlicht nichts; sie ist keine Freigabeprüfung.

## Automatische Prüfung

- Der Server prüft das aus den aktuellen Feldern gerenderte HTML. Klartext bleibt escaped; nur der strukturierte Text erzeugt eingegebene Überschriften, Links und Bilder.
- Überschriften folgen einer vorgegebenen Ebenenfolge; übersprungene oder fehlende Ebenen werden gemeldet.
- Links müssen aussagekräftige sichtbare Texte enthalten.
- Informative Bilder benötigen einen nicht leeren Alt-Text.
- Dekorative Bilder werden ausdrücklich als dekorativ markiert und erhalten `alt=""`.
- Fehler verhindern die Veröffentlichung. Warnungen können redaktionell eingeordnet werden.

## Redaktionelle Nutzung

In der Redaktion prüft **Aktuelle Eingaben prüfen, ohne zu speichern** den gerade eingegebenen Text. Beim Speichern mit Status `Veröffentlicht` wiederholt der Server dieselbe Prüfung. Bei Fehlern bleibt die Eingabe erhalten und der Status wird nicht öffentlich gesetzt.

Strukturierte Texte verwenden:

- `# Überschrift` für H2
- `## Unterabschnitt` für H3
- `### Detail` für H4
- `[Aussagekräftiger Linktext](https://beispiel.de/)` für Links
- `![Informative Bildbeschreibung](assets/images/beispiel.png)` für informative Bilder
- `!{decorative}(assets/images/trennlinie.png)` für dekorative Bilder

Der Titel des Beitrags wird als H1 verwendet.

Lokale Bildpfade sind auf Rasterbilder unter `public/assets/images/` begrenzt. Die Datei muss vorhanden sein und Bildtyp und Endung müssen zusammenpassen. Dateien in diesem Ordner sind direkt öffentlich, auch wenn ein Beitrag Entwurf ist. Dort nur bereits zur Veröffentlichung freigegebene Bilder ablegen. Es gibt keinen Upload und keine externen Bildquellen.

Der Check gilt für den Editor der Seiten, Beiträge und Projekte. CMS-03 behält den separaten Klartexteditor für strukturierte Datensätze.

## Manuelle Prüfung

Automatische Prüfungen ersetzen keine menschliche Beurteilung. Vor jeder Freigabe sind Tastaturbedienung, sichtbarer Fokus, schmale Mobilansichten und die Aussagekraft der Alt-Texte manuell zu prüfen.

Siehe die [Nutzungsanleitung](cms-02-readme.md) und die [manuelle Checkliste](../../help/freigabecheck.md).

## Abnahme

- [x] Informative Bilder ohne Alt-Text blockieren die Veröffentlichung.
- [x] Dekorative Bilder werden mit leerem `alt` ausgegeben.
- [x] Überschriftenhierarchie und Linktexte werden geprüft.
- [x] Die Prüfung verwendet dieselbe Serverlogik für Editorprüfung und Veröffentlichung.
- [x] Tastatur, Fokus und Mobilansicht werden als manuelle Checkliste geführt.
