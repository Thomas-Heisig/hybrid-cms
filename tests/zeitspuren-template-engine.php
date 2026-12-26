<?php
declare(strict_types=1);
// No database, file write, credentials, or real historical content.
require_once __DIR__ . '/../app/content-model.php';
require_once __DIR__ . '/../app/design-presets.php';

function checkTemplate(bool $ok, string $msg): void {
    if (!$ok) { throw new RuntimeException($msg); }
}
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use HybridCms\Content\ContentStatus;

foreach (\HybridCms\Design\presets() as $key => $preset) {
    checkTemplate(\HybridCms\TemplateEngine\family($key) === (in_array($key, ['zeitspuren','heimatatlas'], true) ? $key : 'native'), 'Unexpected renderer');
}
\HybridCms\TemplateEngine\activate('theme-standard design-standard');
checkTemplate(!\HybridCms\Zeitspuren\active(), 'Existing template changed');
\HybridCms\TemplateEngine\activate('design-zeitspuren');
checkTemplate(\HybridCms\Zeitspuren\active(), 'Template not active');
checkTemplate(\HybridCms\Zeitspuren\viewKind(false, [], 'chronologie.php') === 'chronology', 'Chronology template missing');
checkTemplate(\HybridCms\Zeitspuren\viewKind(false, ['editorial_custom_type'=>'person'], 'index.php') === 'biography', 'Explicit biography missing');
$make = static fn(ContentStatus $status) => new StructuredItem(1, StructuredType::reference, $status, '', '', 'test-ort', 'Test <Ort>', '', '', 1);
$entry = ['meta'=>['kind'=>'place','verification'=>'verified','source_url'=>'https://www.openstreetmap.org/?mlat=50.25&mlon=9.4'], 'item'=>$make(ContentStatus::published)];
$pin = \HybridCms\Zeitspuren\verifiedPin($entry);
checkTemplate($pin !== null && $pin['lat'] === 50.25 && $pin['lon'] === 9.4, 'Published explicit pin not recognized');
foreach (['https://openstreetmap.org/#map=10/50/9','https://other.invalid/?mlat=50&mlon=9','https://user@openstreetmap.org/?mlat=50&mlon=9','https://openstreetmap.org/?mlat=91&mlon=9'] as $url) {
    $changed = $entry; $changed['meta']['source_url'] = $url;
    checkTemplate(\HybridCms\Zeitspuren\verifiedPin($changed) === null, 'Invented or unsuitable map coordinate accepted');
}
$draft = $entry; $draft['item'] = $make(ContentStatus::draft);
$uncertain = $entry; $uncertain['meta']['verification'] = 'unverified';
checkTemplate(\HybridCms\Zeitspuren\verifiedPin($draft) === null, 'Draft pin exposed');
checkTemplate(\HybridCms\Zeitspuren\verifiedPin($uncertain) === null, 'Unverified pin exposed');
$placeMeta = [
    'kind'=>'place','verification'=>'unverified','source'=>'Historische Datierung noch offen',
    'source_url'=>'https://historical.example.invalid/source',
    'map_latitude'=>'53.025','map_longitude'=>'8.548','map_provenance'=>'Amtlicher Ortsnamenspunkt <nicht Ortsmitte>',
    'map_source_url'=>'https://geo.example.invalid/places','map_license'=>'CC BY 4.0 · Quelle <Geo>',
    'map_verification'=>'verified','map_verified_date'=>'2026-01-01',
];
$encoded = \HybridCms\Chronology\encode('Historische Erzählung', $placeMeta);
$decoded = \HybridCms\Chronology\parse($encoded);
checkTemplate($decoded['content'] === 'Historische Erzählung' && $decoded['meta']['source'] === $placeMeta['source']
    && $decoded['meta']['verification'] === 'unverified', 'Map data changed historical metadata');
$newEntry = ['meta'=>$decoded['meta'],'item'=>$make(ContentStatus::published)];
$pin = \HybridCms\Zeitspuren\verifiedPin($newEntry);
checkTemplate($pin !== null && $pin['lat'] === 53.025 && $pin['source'] === $placeMeta['map_source_url']
    && $pin['license'] === $placeMeta['map_license'], 'Independent verified map point missing');
foreach ([
    ['map_latitude'=>'91'], ['map_longitude'=>'-181'], ['map_longitude'=>''],
    ['map_latitude'=>'1e2'], ['map_source_url'=>'javascript:alert(1)'],
    ['map_source_url'=>'https://user:pw@example.invalid/'], ['map_license'=>''],
    ['map_provenance'=>''], ['map_verified_date'=>''], ['map_verified_date'=>'2026-02-31'],
    ['kind'=>'event'], ['map_verification'=>'']
] as $patch) {
    $changed = array_replace($placeMeta, $patch);
    try {
        \HybridCms\Chronology\normalize($changed);
        throw new RuntimeException('Invalid map data accepted');
    } catch (InvalidArgumentException) {}
    checkTemplate(\HybridCms\Zeitspuren\verifiedPin(['meta'=>$changed,'item'=>$make(ContentStatus::published)]) === null,
        'Invalid map data leaked to map');
}
$pending = $newEntry;
$pending['meta']['map_verification'] = 'unreviewed';
checkTemplate(\HybridCms\Zeitspuren\verifiedPin($pending) === null, 'Unreviewed map point leaked');
$withdrawn = $newEntry; $withdrawn['item'] = $make(ContentStatus::withdrawn);
checkTemplate(\HybridCms\Zeitspuren\verifiedPin($withdrawn) === null, 'Withdrawn new map point leaked');
ob_start(); \HybridCms\Zeitspuren\places([$newEntry]); $newHtml = (string)ob_get_clean();
checkTemplate(str_contains($newHtml, 'CC BY 4.0') && str_contains($newHtml, 'Quelle &lt;Geo&gt;')
    && !str_contains($newHtml, '<nicht Ortsmitte>'), 'Map provenance or license missing/unsafe');
$provenance = \HybridCms\Chronology\renderProvenance($decoded['meta']);
checkTemplate(str_contains($provenance, 'Belegter Kartenpunkt') && str_contains($provenance, 'Nicht bestätigt')
    && str_contains($provenance, 'Kartenquelle öffnen'), 'Map and historical evidence not separated');
ob_start(); \HybridCms\Zeitspuren\places([$entry,$draft]); $html = (string)ob_get_clean();
checkTemplate(str_contains($html, 'id="zeitspuren-places"') && str_contains($html, 'Test &lt;Ort&gt;')
    && !str_contains($html, 'Test <Ort>') && str_contains($html, 'Alle veröffentlichten Orte (1)'),
    'Map anchor missing, labels unsafe or draft appeared');

foreach (['app/theme-heimatatlas.php','public/assets/design-heimatatlas.css','app/theme-zeitspuren.php','public/assets/design-zeitspuren.css','public/assets/design-standard.css','public/assets/article-presentation.css'] as $sharedDesign) {
    $source=file_get_contents(dirname(__DIR__).'/'.$sharedDesign);
    checkTemplate(is_string($source) && !str_contains(strtolower($source), 'gandrikesarde'),
        'Shared design contains a project-specific selector or brand.');
}
\HybridCms\TemplateEngine\activate('theme-standard design-heimatatlas');
checkTemplate(\HybridCms\Heimatatlas\active() && !\HybridCms\Zeitspuren\active(), 'Atlas family did not activate independently');
ob_start();
\HybridCms\TemplateEngine\header('Test <Atlas>', '<a href="topics.php">Themen</a>', false);
\HybridCms\TemplateEngine\begin(true, null, 'index.php');
\HybridCms\Heimatatlas\home(fn()=>print('<h1>Test</h1>'), fn()=>print('A'), fn()=>print('B'), fn()=>print('C'));
\HybridCms\TemplateEngine\end();
$atlas = (string)ob_get_clean();
checkTemplate(str_contains($atlas, 'data-cms-template="heimatatlas:home"') && str_contains($atlas, 'class="atlas-menu"')
    && str_contains($atlas, 'Test &lt;Atlas&gt;') && !str_contains($atlas, 'Test <Atlas>')
    && str_contains($atlas, 'class="atlas-hero"'), 'Atlas header, mobile navigation, home slots or escaping');
checkTemplate(\HybridCms\Heimatatlas\viewKind(false, ['type'=>'source'], 'structured.php') === 'source', 'Atlas role dispatch missing');
\HybridCms\TemplateEngine\activate('design-standard');
checkTemplate(!\HybridCms\Heimatatlas\active() && !\HybridCms\Zeitspuren\active(), 'Atlas altered other design');
echo "Zeitspuren and Heimatatlas template contracts, map visibility and escaping passed\n";
