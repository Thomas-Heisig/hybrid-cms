<?php
declare(strict_types=1);
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
require_once __DIR__ . '/../app/chronology.php';
require_once __DIR__ . '/../app/research.php';

function check(bool $ok, string $label): void {
    if (!$ok) { throw new RuntimeException($label); }
}
function rejects(array $fields): void {
    try { \HybridCms\Research\encode('Text', $fields); }
    catch (InvalidArgumentException $expected) { return; }
    throw new RuntimeException('Invalid evidence accepted');
}
$legacy = \HybridCms\Research\encode('Alter Text', ['source'=>'Buch']);
check(!str_contains($legacy, 'checked_on'), 'Legacy block gained empty fields');
check(\HybridCms\Research\parse($legacy)['content'] === 'Alter Text', 'Old text changed');
check(\HybridCms\Research\encode('Alter Text', \HybridCms\Research\parse($legacy)['meta']) === $legacy, 'Old block changed after round trip');
check(\HybridCms\Research\encode('Unverändert', []) === 'Unverändert', 'Empty template writes data');
$fields = ['source'=>'Autor: Werk, 1990', 'source_locator'=>'Archiv XY, Bestand 5, Blatt 6r', 'checked_on'=>'2024-02-29',
    'findings'=>'Befund <script>', 'transmission'=>'Nach mündlicher Überlieferung', 'interpretation'=>'Eine mögliche Deutung'];
$body = \HybridCms\Research\encode('Erzähltext', $fields);
$parsed = \HybridCms\Research\parse($body);
check($parsed['content'] === 'Erzähltext', 'Narrative changed');
foreach ($fields as $key=>$value) { check($parsed['meta'][$key] === $value, 'Lost ' . $key); }
$out = \HybridCms\Research\render($parsed['meta']);
check(str_contains($out, 'Quellen und Einordnung'), 'Historical heading missing');
check(str_contains($out, 'Belegte Feststellungen') && str_contains($out, 'Überlieferung oder ungesicherte Angaben') && str_contains($out, 'Einordnung und Interpretation'), 'Labels missing');
check(str_contains($out, 'Blatt 6r') && str_contains($out, 'datetime="2024-02-29"'), 'Citation locator or date missing');
check(!str_contains($out, '<script>') && str_contains($out, '&lt;script&gt;'), 'Escaping failed');
check(str_contains(\HybridCms\Research\searchText($body), 'Blatt 6r'), 'Source locator not searchable');
check(!str_contains(\HybridCms\Research\render(\HybridCms\Research\parse($legacy)['meta']), 'Zuletzt geprüft am'), 'Empty heading displayed');
rejects(['source'=>'Buch', 'checked_on'=>'2023-02-29']);
rejects(['checked_on'=>'2024-02-29']);
rejects(['findings'=>'Unbelegte Behauptung']);
rejects(['source_locator'=>'Blatt 6r']);
rejects(['source_url'=>'javascript:alert(1)', 'findings'=>'Etwas']);
check(str_contains(\HybridCms\Research\encode('Text', ['transmission'=>'Nicht überprüft']), 'Nicht überprüft'), 'Unverified tradition incorrectly blocked');
echo "Research evidence checks passed\n";


// Shared editorial template, independent of stored content and production data.
require_once __DIR__ . '/../app/article-presentation.php';
$headings = [
    ['kind'=>'heading','anchor'=>'abschnitt-1','text'=>'Start <script>'],
    ['kind'=>'heading','anchor'=>'abschnitt-2','text'=>'Ergebnis'],
];
$nav = cmsReadingContents($headings);
check(str_contains($nav, '<details class="cms-reading-details" open>')
    && str_contains($nav, 'href="#abschnitt-1"') && str_contains($nav, '&lt;script&gt;'), 'Reading TOC lost anchors or escaping');
check(cmsReadingContents([$headings[0]]) === '', 'Single heading created a table of contents');
check(cmsReadingDateLabel('1942-07-15') === '15.07.1942', 'German date format missing');
check(cmsReadingDateLabel('1941/1943') === '1941–1943', 'Historical range changed');
check(cmsReadingDateLabel('1942-02-31') === '1942-02-31', 'Invented corrected date');
$entries = array_map(static fn(int $i): string => cmsReadingTimelineEntry('1942', 'structured.php?slug=demo-' . $i, 'Eintrag ' . $i), range(1,8));
$timeline = cmsReadingTimeline($entries, ['<li><a href="structured.php?slug=undated">Ohne Datum</a></li>']);
check(substr_count($timeline, 'structured.php?slug=demo-') === 8 && str_contains($timeline, 'Weitere 2 Stationen')
    && str_contains($timeline, 'Zugeordnete Inhalte ohne Datum') && str_contains($timeline, 'start="7"'),
    'Timeline lost records or retained invalid chronology');
check(!str_contains($timeline, 'datetime="1942"'), 'Year incorrectly treated as exact HTML date');
echo "Reading presentation checks passed\n";
