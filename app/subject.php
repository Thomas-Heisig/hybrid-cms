<?php
declare(strict_types=1);

namespace HybridCms\Subject;

const KINDS = [
    'unassigned' => 'Nicht zugeordnet',
    'kirchen' => 'Kirchen und Friedhöfe',
    'bauwerke' => 'Höfe und Güter',
    'wohnen' => 'Wohngebäude',
    'wirtschaft' => 'Wirtschaftsgebäude',
    'muehlen' => 'Mühlen',
    'oeffentliche' => 'Öffentliche Gebäude',
    'archaeologie' => 'Archäologie und Gräber',
    'denkmale' => 'Gedenk- und Grenzsteine',
    'vereine' => 'Vereinsleben',
    'regionalgeschichte' => 'Weitere Regionalgeschichte',
    'weitere' => 'Weitere Orte',
];

/** Classify only explicit names; an unclear subject remains unassigned. */
function infer(string $title, string $kind = ''): string
{
    if ($kind === 'club_life') { return 'vereine'; }
    $text = mb_strtolower($title, 'UTF-8');
    if (preg_match('/wohn[-\/ ]*(?:und[-\/ ]*)?wirtschaftsgeb[äae]ude|wohn-wirtschaftsgebaeude|wohnhaus/u', $text)) {
        return 'wohnen';
    }
    if (preg_match('/scheune|backhaus|speicher|wirtschaftsgebäude|wirtschaftsgebaeude|werkstatt|hühnerstall|stall/u', $text)) {
        return 'wirtschaft';
    }
    if (preg_match('/kriegerdenkmal|kriegsgräber|kriegsgraeber|kilometerstein|gedenksteine|gedenksäule/u', $text)) {
        return 'denkmale';
    }
    if (preg_match('/kirche|kirchhof|friedhof|pastorat|pfarrhaus|orgel/u', $text)) { return 'kirchen'; }
    if (preg_match('/rathaus|amtshaus/u', $text)) { return 'oeffentliche'; }
    if (preg_match('/grabhügel|grabhuegel|großsteingrab|grosssteingrab|hünengrab|huenengrab|heidenwall|\blandwehr\b|\bburg\b|festung/u', $text)) {
        return 'archaeologie';
    }
    if (preg_match('/(?:mühle|muehle)(?!n(?:straße|strasse))/u', $text) && !str_contains($text, 'kulturhaus')) {
        return 'muehlen';
    }
    if (preg_match('/hofanlage|gulfhaus|(?<![[:alpha:]])hof(?:\b|-)|(?<![[:alpha:]])gut(?:\b|-)/u', $text)) {
        return 'bauwerke';
    }
    return $kind === 'chronology' ? 'regionalgeschichte' : 'unassigned';
}
