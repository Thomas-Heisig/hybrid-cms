# Q-01 · Volltext- und Facettensuche

## Zweck und Abnahme

- [x] Veröffentlichte Kapitel und andere Inhalte sind über Text und zugeordnete Themen auffindbar; Text und Thema lassen sich kombinieren.
- [x] Entwürfe erscheinen weder im Index noch in Treffern oder Facetten; eine veröffentlichte Fassung bleibt bei einem unveröffentlichten Änderungsentwurf sichtbar.
- [x] Zurückgezogene Inhalte verschwinden bei der nächsten Anfrage einschließlich ihrer Facettenbeiträge.
- [x] Die CMS-07-Prüfung ausdrücklich konfigurierter Detailseiten bleibt ohne Suche nutzbar. Die Suche ist eine optionale Ergänzung und kein Ersatz.
- [x] Leere oder zu kurze Texteingaben und ergebnislose Anfragen erhalten verständliche Meldungen; eine reine Themenauswahl ist möglich.

## Suchindex

`HybridCms\Search\buildSearchIndex()` liest über die Speicherabstraktion öffentliche Fassungen klassischer und strukturierter Inhalte einschließlich öffentlicher Themen. Sie wendet `HybridCms\Content\isPubliclyVisible()` an. Die klassischen Inhalte werden seitenweise vollständig gelesen; ihre Themenliste ist leer, da CMS-03-Beziehungen nur für strukturierte Inhalte gelten. Strukturierte Themenzuordnungen stammen aus den öffentlichen `belongsTo`-Beziehungen. Indexfelder sind `id`, `type`, `title`, `body_text`, `topics`, `slug` und `url`. Klassische und strukturierte IDs bilden getrennte Namensräume; die URL unterscheidet sie.

Wenn die optionale kanonische Inhaltsmigration aktiv ist, nutzt die Suche die öffentliche kanonische Projektion für Seiten, Beiträge und strukturierte Inhalte. Die gerichteten `belongsTo`-Beziehungen (Inhalt → Thema) werden einmal anhand der veröffentlichten Themen indexiert. Sowohl Themenfilter als auch Facetten nutzen diese Projektion, sodass private Themen nicht erscheinen, klassische Zuordnungen berücksichtigt und doppelte Kanten nicht mehrfach gezählt werden. Die Relationsauflösung benötigt damit einen Durchlauf über die Kanten und zwei über die öffentlichen Datensätze, statt pro Inhalt erneut den vollständigen Graphen einzulesen und zu durchsuchen.

Der Index entsteht bei jeder Anfrage im PHP-Prozess neu, ohne externe Dienste oder persistente Indexdatei. Dadurch wirken Veröffentlichungen und Rücknahmen bei nachfolgenden Anfragen, ohne dass ein Reindexierungsschritt erforderlich ist. Bei großen Beständen steigen Laufzeit und Speicherbedarf; eine transaktionsübergreifende Momentaufnahme über parallele Änderungen wird nicht zugesichert.

## Öffentliche Ausgabe

`GET /suche?q=...&topic=...` und `suche.php` zeigen HTML; `topic` ist der Slug eines veröffentlichten Themas. Textsuche erfordert mindestens zwei Zeichen und findet Teilzeichenfolgen in Titel oder Text, unabhängig von Groß-/Kleinschreibung und mit einfacher deutscher Umlautnormalisierung. Ein höherer Score bevorzugt Titel- gegenüber Texttreffern. Eine Anfrage ohne Text kann allein nach Thema filtern.

`searchContent()` und `searchByTopic()` liefern `results`, `facets` und `message`; Treffer enthalten `id`, `type`, `title`, `topics`, `url` und `score`. Die Facetten zählen öffentliche Texttreffer **vor** Anwendung des ausgewählten Themas, damit Alternativen sichtbar bleiben. Bei ausschließlich gewähltem Thema zählen sie alle öffentlichen Inhalte; ein gewähltes öffentliches Thema ohne Treffer wird in der Oberfläche mit null angezeigt. Suchtext wird nicht als HTML ausgegeben. Ein JSON-Suchendpunkt wird nicht angeboten; bestehende optionale APIs bleiben unverändert.

## Trennung von CMS-07

Die Suche prüft nicht, ob eine veröffentlichte Site tatsächlich erreichbar ist. `listSearchableDetailUrls()` liefert relative öffentliche Detailadressen als mögliche Eingabe für eine spätere Integration. CMS-07 übernimmt diese Liste nicht automatisch und bleibt ausschließlich für die Prüfung seiner ausdrücklich konfigurierten Detailseiten verantwortlich. Es benötigt weder Suchindex noch Suchkonfiguration.

## Prüfung

`tests/q-01-suche.py --backend json` bzw. `--backend sqlite` startet eine isolierte Installation und prüft Suchfunktionen und HTTP-Ausgabe. `--backend mysql` benötigt eine eigens bereitgestellte leere Testdatenbank. `tests/cms-07-verify-site.php` prüft CMS-07 unabhängig von der Suche.
