<?php
declare(strict_types=1);

namespace HybridCms\StarterProfiles;

/** A generic website-type catalog, never site/product data and never executable templates. */
function catalog(): array
{
    return [
        'praxis' => [
            'label' => 'Praxis-Informationsseite',
            'emphasis' => 'Öffentliche Orientierung: wichtige Hinweise, Zeiten und Anfahrt zuerst.',
            'pages' => [
                ['praxis', 'Praxis im Überblick', 'page', ['Was die Praxis anbietet', 'So ist die Praxis erreichbar']],
                ['leistungen', 'Leistungen und Vorbereitung', 'page', ['Leistungen', 'Allgemeine Hinweise vor dem Besuch']],
                ['sprechzeiten', 'Sprechzeiten und Anfahrt', 'page', ['Reguläre Zeiten und Unterbrechungen', 'Ausnahmen und Vertretung', 'Barrierefreier Zugang und Anfahrt']],
                ['hinweise', 'Aktuelle Hinweise', 'page', ['Gültigkeitszeitraum', 'Öffentlicher Hinweis']],
            ],
        ],
        'handwerk' => [
            'label' => 'Handwerk und Betrieb',
            'emphasis' => 'Bildgestützter öffentlicher Betriebskatalog: Leistungen, Materialien und Referenzen.',
            'pages' => [
                ['betrieb', 'Betrieb und Werkstatt', 'page', ['Über den Betrieb', 'Arbeitsweise und Region']],
                ['leistungen', 'Leistungen im Überblick', 'page', ['Leistungsbereiche', 'Was zum Auftrag gehört']],
                ['materialien', 'Material und Verarbeitung', 'page', ['Materialwahl', 'Verarbeitung und Pflege']],
                ['referenzen', 'Referenzen und Ausführungen', 'page', ['Öffentlich freigegebene Beispiele', 'Bildnachweise']],
                ['kontakt', 'Kontakt und Anfahrt', 'page', ['Öffentliche Kontaktdaten', 'Anfahrt']],
            ],
        ],
        'portfolio' => [
            'label' => 'Persönliche Website und Portfolio',
            'emphasis' => 'Person, Arbeit und Quellen: ruhige Leseseiten, Projekte und externe Nachweise.',
            'pages' => [
                ['profil', 'Über mich', 'page', ['Profil', 'Schwerpunkte']],
                ['projekte', 'Projekte und Interessen', 'page', ['Projektübersicht', 'Mehr zu den Projekten']],
                ['projekt-entwurf', 'Projekt im Detail', 'project', ['Ausgangslage', 'Vorgehen und Ergebnis', 'Quellen und externe Nachweise']],
                ['bibliothek', 'Bibliothek und Veröffentlichungen', 'page', ['Themen und Kapitel', 'Quellen und Publikationsnachweise']],
            ],
        ],
        'themenprojekt' => [
            'label' => 'Sach- und Modellprojekt',
            'emphasis' => 'Erklärung, Annahmen, Quellen und verschiedene Datenstände klar trennen.',
            'pages' => [
                ['ueberblick', 'Worum es geht', 'page', ['Ausgangspunkt', 'Ziel und Grenzen']],
                ['methodik', 'Annahmen und Methode', 'page', ['Annahmen', 'Rechenweg und Grenzen']],
                ['datenstand', 'Datenstand und Quellen', 'page', ['Beobachtete Werte', 'Modellannahmen und Szenarien', 'Quellen und Stichtag']],
                ['aenderungen', 'Stand und Änderungen', 'page', ['Aktueller Stand', 'Änderungen und offene Fragen']],
            ],
        ],
        'regionalarchiv' => [
            'label' => 'Regionalgeschichte und Kulturarchiv',
            'emphasis' => 'Themenräume, Quellen und bebilderte Archivartikel; historische Einordnung von Überlieferung trennen.',
            'pages' => [
                ['regionalgeschichte', 'Geschichte der Region', 'page', ['Orte und historische Spuren', 'Weiterführende Beiträge']],
                ['sagen-und-legenden', 'Sagen und Legenden', 'page', ['Überlieferung', 'Historische Einordnung']],
                ['gruppenarchiv', 'Gruppe und gemeinsames Handwerk', 'page', ['Die Gruppe', 'Handwerk und Aktivitäten']],
                ['bildarchiv', 'Bilder und Nachweise', 'page', ['Bildauswahl', 'Urheber und Nutzungsrechte']],
                ['archivbeitrag-entwurf', 'Archivbeitrag im Detail', 'post', ['Befund', 'Einordnung', 'Quellen und Bildnachweise']],
            ],
        ],
    ];
}

function profile(string $key): array
{
    $item = catalog()[$key] ?? null;
    if ($item === null) {
        throw new \InvalidArgumentException('Unbekannter Website-Typ. Mit --list die verfügbaren Typen anzeigen.');
    }
    return $item;
}

/** All entries are neutral working outlines; the storage forces draft status. */
function proposals(array $profile): array
{
    return array_map(static function (array $page): array {
        [$slug, $title, $type, $sections] = $page;
        $body = implode("\n\n", array_map(
            static fn(string $section): string => '# ' . $section . "\n\n[Redaktionell ausarbeiten.]",
            $sections,
        ));
        return [
            'slug' => $slug,
            'title' => $title,
            'type' => $type,
            'excerpt' => '',
            'body' => $body,
            'body_format' => 'structured',
        ];
    }, $profile['pages']);
}
