<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('HYBRID_CMS_SEARCH_FIXTURE') !== '1') {
    exit("Nur für isolierte Testinstallationen.\n");
}
require __DIR__ . '/../app/search.php';
require_once __DIR__ . '/../app/library.php';

use function HybridCms\Search\buildSearchIndex;
use function HybridCms\Search\listSearchableDetailUrls;
use function HybridCms\Search\searchByTopic;
use function HybridCms\Search\searchContent;

function checkSearch(bool $condition, string $message): void
{
    if (!$condition) { throw new LogicException($message); }
}

// Canonical IDs intentionally differ from legacy IDs. The common search
// path must not use a legacy lookup or expose topics outside this projection.
$canonicalPublic = [
    ['canonical_id'=>901, 'source_id'=>1, 'source_system'=>'classic', 'type'=>'post', 'slug'=>'beitrag', 'title'=>'Beitrag', 'body'=>'Wald'],
    ['canonical_id'=>902, 'source_id'=>1, 'source_system'=>'structured', 'type'=>'chapter', 'slug'=>'kapitel', 'title'=>'Kapitel', 'body'=>'Wald'],
    ['canonical_id'=>903, 'source_id'=>2, 'source_system'=>'structured', 'type'=>'topic', 'slug'=>'oeffentlich', 'title'=>'Öffentlich', 'body'=>'Wald'],
    ['canonical_id'=>904, 'source_id'=>3, 'source_system'=>'structured', 'type'=>'chapter', 'slug'=>'anderes', 'title'=>'Anderes', 'body'=>'Wald'],
];
$canonicalEdges = [
    ['source_id'=>901, 'target_id'=>903, 'relation'=>'belongsTo'],
    ['source_id'=>901, 'target_id'=>903, 'relation'=>'belongsTo'],
    ['source_id'=>902, 'target_id'=>903, 'relation'=>'belongsTo'],
    ['source_id'=>901, 'target_id'=>999, 'relation'=>'belongsTo'], // Hidden topic, absent from public projection.
    ['source_id'=>999, 'target_id'=>903, 'relation'=>'belongsTo'], // Hidden member, absent from public projection.
    ['source_id'=>903, 'target_id'=>904, 'relation'=>'belongsTo'], // Target is not a topic.
    ['source_id'=>904, 'target_id'=>903, 'relation'=>'relatedTo'], // Not a membership.
];
$canonicalIndex = \HybridCms\Search\buildCanonicalSearchIndex($canonicalPublic, $canonicalEdges);
checkSearch(count($canonicalIndex) === 4 && count($canonicalIndex[0]['topics']) === 1,
    'Kanonischer Themenindex enthält private oder doppelte Beziehungen.');
checkSearch($canonicalIndex[1]['topics'] === $canonicalIndex[0]['topics'] && $canonicalIndex[3]['topics'] === [],
    'Richtung oder Typ kanonischer Themenbeziehungen ist falsch.');
$canonicalMatches = \HybridCms\Search\filterMatchesForTopic($canonicalIndex, 'oeffentlich');
checkSearch(array_column($canonicalMatches, 'url') === ['index.php?seite=beitrag','structured.php?slug=kapitel'],
    'Kanonischer Themenfilter muss klassische und strukturierte Inhalte berücksichtigen.');
checkSearch(\HybridCms\Search\filterMatchesForTopic($canonicalIndex, 'privat') === [],
    'Nicht öffentliches Thema bleibt suchbar.');

function chapterResponse(string $slug): array
{
    $_GET = ['slug' => $slug];
    http_response_code(200);
    ob_start();
    require __DIR__ . '/../public/structured.php';
    return [http_response_code(), ob_get_clean()];
}

$store = starterStorage();
$mode = $argv[1] ?? '';
if ($mode === 'seed') {
    $topic = $store->saveStructuredItem(0, 0, [
        'type'=>'topic', 'status'=>'published', 'slug'=>'natur', 'title'=>'Natur',
        'summary'=>'', 'body'=>'',
    ], []);
    $other = $store->saveStructuredItem(0, 0, [
        'type'=>'topic', 'status'=>'published', 'slug'=>'technik', 'title'=>'Technik',
        'summary'=>'', 'body'=>'',
    ], []);
    $hiddenTopic = $store->saveStructuredItem(0, 0, [
        'type'=>'topic', 'status'=>'draft', 'slug'=>'privates-thema', 'title'=>'GEHEIMES THEMA',
        'summary'=>'', 'body'=>'',
    ], []);
    $store->saveStructuredItem(0, 0, [
        'type'=>'chapter', 'status'=>'published', 'slug'=>'kapitel-natur', 'title'=>'Ökologie',
        'summary'=>'', 'body'=>":::cms10\n# Einführung\nDie Bäume wachsen im Wald.\n## Vertiefung\nMehr Text.\n"
            . ":::lernbaustein\nTitel: Übung\nLernziel: Blattbestimmung\nDauer: 10\n"
            . "Mikroaufgabe: Ein Blatt untersuchen\nQuelle: https://example.org/quelle\nWeiterlink: #abschnitt-2\n:::",
    ], ['belongsTo'=>[$topic, $hiddenTopic]]);
    $store->saveStructuredItem(0, 0, [
        'type'=>'chapter', 'status'=>'published', 'slug'=>'kapitel-technik', 'title'=>'Technik',
        'summary'=>'', 'body'=>'Die Bäume stehen hier ebenfalls.',
    ], ['belongsTo'=>[$other]]);
    $store->saveStructuredItem(0, 0, [
        'type'=>'chapter', 'status'=>'draft', 'slug'=>'privates-kapitel', 'title'=>'GEHEIMER ENTWURF',
        'summary'=>'', 'body'=>'Die Bäume sind geheim.',
    ], ['belongsTo'=>[$topic]]);
    for ($i = 0; $i < 52; $i++) {
        $store->save(0, 0, [
            'type'=>'page', 'status'=>'published', 'slug'=>'klassisch-' . $i,
            'title'=>'Klassische Seite ' . $i, 'excerpt'=>'', 'body'=>$i === 0 ? 'KlassischesSuchwort' : 'Inhalt',
        ]);
    }
    echo "seeded\n";
    exit;
}

$chapter = $store->structuredItemBySlug('kapitel-natur', false);
checkSearch($chapter !== null, 'Kapitel fehlt.');
$classic = $store->publicPage('klassisch-0');
checkSearch($classic !== null, 'Klassische Seite fehlt vor dem Testschritt.');
$classicEditor = $store->editorPage((int)$classic['id']);
checkSearch($classicEditor !== null, 'Klassische Arbeitsfassung fehlt.');
if ($mode === 'draft') {
    $store->saveStructuredItem($chapter->id, $chapter->version, [
        'type'=>'chapter', 'status'=>'draft', 'slug'=>'kapitel-natur', 'title'=>'NEUER GEHEIMER TITEL',
        'summary'=>'', 'body'=>'NEUER GEHEIMER TEXT',
    ], []);
    $store->save((int)$classic['id'], (int)$classicEditor['version'], [
        'type'=>'page', 'status'=>'draft', 'slug'=>'klassisch-0',
        'title'=>'KLASSISCHER GEHEIMER ENTWURF', 'excerpt'=>'', 'body'=>'KLASSISCHER GEHEIMER TEXT',
    ]);
} elseif ($mode === 'withdraw') {
    $store->saveStructuredItem($chapter->id, $chapter->version, ['status'=>'withdrawn'], []);
    $store->save((int)$classic['id'], (int)$classicEditor['version'], [
        'type'=>'page', 'status'=>'draft', 'slug'=>'klassisch-0',
        'title'=>'KLASSISCHER GEHEIMER ENTWURF', 'excerpt'=>'', 'body'=>'KLASSISCHER GEHEIMER TEXT',
        'withdraw'=>true,
    ]);
} elseif ($mode !== 'check') {
    throw new LogicException('Unbekannter Testschritt.');
}

$index = buildSearchIndex();
$serialized = json_encode($index, JSON_THROW_ON_ERROR);
checkSearch(!str_contains($serialized, 'GEHEIM') && !str_contains($serialized, 'privates-thema'),
    'Private Inhalte oder Beziehungen im Index.');
checkSearch(count(searchContent('KlassischesSuchwort')['results']) === ($mode === 'withdraw' ? 0 : 1),
    'Klassische Veröffentlichung oder Rücknahme jenseits der 50er-Grenze ist falsch.');
checkSearch(searchContent('')['results'] === [] && searchContent('')['message'] !== ''
    && searchContent('x')['results'] === [] && searchContent('x')['message'] !== '',
    'Leere und kurze Anfragen müssen eine Meldung liefern.');
checkSearch(searchContent('nichts-gefunden')['results'] === []
    && searchContent('nichts-gefunden')['message'] !== '', 'Leerergebnis fehlt.');
checkSearch(searchContent('GEHEIMER ENTWURF')['results'] === [], 'Entwurf in Textsuche.');
checkSearch(!str_contains(json_encode(searchContent('Baeume'), JSON_THROW_ON_ERROR), 'GEHEIM'),
    'Entwurf oder privates Thema in Treffern oder Facetten.');
$text = searchContent('baeume');
$topic = searchByTopic('natur');
$combined = searchContent('BÄUME', ['topic'=>'natur']);
if ($mode === 'withdraw') {
    checkSearch(count($text['results']) === 1 && $topic['results'] === [] && $combined['results'] === [],
        'Zurückgezogenes Kapitel bleibt suchbar.');
    checkSearch(!in_array('structured.php?slug=kapitel-natur', listSearchableDetailUrls(), true),
        'Zurückgezogene Detailseite bleibt in URL-Liste.');
    checkSearch(searchContent('Blattbestimmung', ['topic'=>'natur'])['results'] === [],
        'Lernziel eines zurückgezogenen Kapitels bleibt suchbar.');
    [$status, $html] = chapterResponse('kapitel-natur');
    checkSearch($status === 404 && !str_contains($html, 'Blattbestimmung'),
        'Zurückgezogenes Lernkapitel ist öffentlich noch sichtbar.');
} else {
    checkSearch(count($text['results']) === 2 && count($topic['results']) === 1
        && count($combined['results']) === 1 && $combined['results'][0]['title'] === 'Ökologie',
        'Text-, Themen- oder kombinierte Suche falsch.');
    checkSearch(array_column($text['facets'], 'count', 'slug') === ['natur'=>1, 'technik'=>1],
        'Facetten zählen nicht ausschließlich öffentliche Treffer.');
    checkSearch(searchByTopic('natur', ['query'=>'baeume'])['results'] === $combined['results'],
        'Kombination über Themensuche liefert andere Treffer.');
    checkSearch(in_array('structured.php?slug=kapitel-natur', listSearchableDetailUrls(), true),
        'Veröffentlichte Detailseite fehlt in URL-Liste.');
    $publicChapter = $store->structuredItemBySlug('kapitel-natur', true);
    checkSearch($publicChapter !== null && count(searchContent('Blattbestimmung', ['topic'=>'natur'])['results']) === 1,
        'Veröffentlichtes Lernziel ist nicht über Text und Thema auffindbar.');
    $chapterHtml = \HybridCms\Library\renderLearningChapter($publicChapter->body);
    checkSearch(str_contains($chapterHtml, 'href="#abschnitt-2"') && str_contains($chapterHtml, 'id="abschnitt-2"'),
        'Interne Sprungmarke des veröffentlichten Kapitels fehlt.');
    [$status, $html] = chapterResponse('kapitel-natur');
    checkSearch($status === 200 && str_contains($html, 'href="#abschnitt-2"')
        && str_contains($html, 'id="abschnitt-2"') && str_contains($html, 'Blattbestimmung')
        && !str_contains($html, 'NEUER GEHEIMER TEXT'), 'Öffentliche Kapitelansicht oder Fassungsisolierung.');
    if ($mode === 'check') {
        require_once __DIR__ . '/../app/admin-structured.php';
        $invalid = ":::cms10\n:::lernbaustein\nTitel: Unvollständig\n:::";
        $rejected = false;
        try {
            $store->saveStructuredItem($chapter->id, $chapter->version, [
                'type'=>'chapter', 'status'=>'draft', 'slug'=>'kapitel-natur',
                'title'=>'Fehlerhaft', 'summary'=>'', 'body'=>$invalid,
            ], []);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        $unchanged = $store->structuredItemBySlug('kapitel-natur', false);
        checkSearch($rejected && $unchanged !== null && $unchanged->version === $chapter->version
            && $unchanged->body === $chapter->body,
            'Ungültige Kapitel müssen auch direkt beim Speichern ohne Änderungen abgelehnt werden.');
        $attempt = \HybridCms\AdminStructured\handleAction($store, 'save-structured', [
            'structured_id'=>'0', 'structured_version'=>'0', 'structured_type'=>'chapter',
            'structured_slug'=>'fehlerhaft', 'structured_title'=>'Fehlerhaft', 'structured_summary'=>'',
            'structured_body'=>$invalid,
        ]);
        checkSearch($attempt['error'] !== '' && ($attempt['attempt']['values']['body'] ?? '') === $invalid
            && $store->structuredItemBySlug('fehlerhaft', false) === null,
            'Ungültiger Lernbaustein muss abgelehnt und die Eingabe erhalten werden.');
    }
}
echo "$mode passed\n";
