<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-public-search.php';

$results = [
    ['kind' => 'page', 'item' => ['title' => 'Neue Geschichte', 'role_key' => 'post', 'slug' => 'neu']],
    ['kind' => 'page', 'item' => ['title' => 'Hasen-Ahlers: Datierung', 'role_key' => 'chronology']],
    ['kind' => 'media', 'item' => ['title' => 'Hasen-Ahlers: Foto']],
    ['kind' => 'page', 'item' => ['title' => 'Hasen-Ahlers und seine Geschichte', 'role_key' => 'post']],
    ['kind' => 'page', 'item' => ['title' => 'Hasen-Ahlers', 'role_key' => 'post']],
];
$ranked = splitRankPublicSearchResults($results, 'HASEN-AHLERS');
if ($ranked !== [$results[4], $results[3], $results[1], $results[2], $results[0]]) {
    throw new RuntimeException('Direkte Titelübereinstimmung und Beitrag müssen vor bloßer Erwähnung erscheinen.');
}
if (splitRankPublicSearchResults($results, '') !== $results
    || splitPublicSearchTextScore('  Ältere Quellen  ', 'ältere quellen') !== 100) {
    throw new RuntimeException('Reihenfolge leerer Suche oder Unicode-Abgleich ist fehlerhaft.');
}
$entry = file_get_contents(dirname(__DIR__) . '/public/suche.php');
foreach (['X-Robots-Tag: noindex, follow', 'splitRankPublicSearchResults($results, $search)', "'reference' => 'Referenzen'", "'chapter' => 'Kapitel'", 'type="search" id="q"', 'Brotkrumennavigation'] as $required) {
    if (!str_contains($entry, $required)) {
        throw new RuntimeException('Öffentliche Suchkomponente fehlt: ' . $required);
    }
}
echo "Öffentliche Suche: Ranking, Unicode, Beschriftungen und Indexschutz erfolgreich.\n";

// The archive shares the same public projection, but runs its own package CLI fixture.
require __DIR__ . '/public-media-library.php';
