<?php
declare(strict_types=1);

namespace HybridCms\Search;

require_once __DIR__ . '/relations.php';
require_once __DIR__ . '/format.php';

use HybridCms\Content\StructuredType;
use function HybridCms\Content\getTopicsFor;
use function HybridCms\Content\isPubliclyVisible;

/**
 * Build from public snapshots on every request; no private working copy or
 * independently persisted index can outlive a withdrawal.
 *
 * @return list<array{id:int,type:string,title:string,body_text:string,topics:array,slug:string,url:string}>
 */
function buildSearchIndex(): array
{
    $store = \starterStorage();
    $index = [];
    if (\function_exists('HybridCms\UnifiedContent\isActive') && \HybridCms\UnifiedContent\isActive()) {
        // Read the canonical relation graph once, never once per search result.
        // Topic names and URLs must come from the public projection, not the
        // raw migration records (which also contain hidden material).
        $data = \HybridCms\UnifiedContent\canonicalData();
        if (!is_array($data)) { return []; }
        $relations = $data['relations'] ?? [];
        unset($data);
        return buildCanonicalSearchIndex(\HybridCms\UnifiedContent\publicRecords(), $relations);
    }
    $after = 0;
    do {
        $window = $store->publicContentWindow($after, 51, null);
        foreach ($window as $summary) {
            $after = (int)$summary['id'];
            $page = $store->publicPage($summary['slug']);
            if ($page === null || (int)$page['id'] !== $after || !isPubliclyVisible($page)) { continue; }
            $body = renderSearchIndexBody($page['body'], $page['body_format'] ?? 'plain');
            $index[] = [
                'id' => $after, 'type' => $page['type'], 'title' => $page['title'],
                'body_text' => html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '</h2>', '</h3>', '</h4>', '</summary>', '<br>'], ' ', $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'topics' => [], 'slug' => $page['slug'],
                'url' => 'index.php?seite=' . rawurlencode($page['slug']),
            ];
        }
    } while (count($window) === 51);

    foreach ($store->structuredItems(true) as $item) {
        if (!isPubliclyVisible($item->toArray())) { continue; }
        $topics = [];
        foreach (getTopicsFor($item) as $topic) {
            if (isPubliclyVisible($topic->toArray()) && $topic->type === StructuredType::topic) {
                $topics[] = ['id' => $topic->id, 'slug' => $topic->slug, 'title' => $topic->title];
            }
        }
        $index[] = [
            'id' => $item->id, 'type' => $item->type->value, 'title' => $item->title,
            'body_text' => \HybridCms\Chronology\searchText($item->body), 'topics' => $topics, 'slug' => $item->slug,
            'url' => ($item->type === StructuredType::topic ? 'topics.php?slug=' : 'structured.php?slug=') . rawurlencode($item->slug),
        ];
    }
    return $index;
}

/**
 * @param list<array> $publicRecords Already filtered by the canonical publication rules.
 * @param list<array> $relations Canonical directed edges (member belongsTo topic).
 */
function buildCanonicalSearchIndex(array $publicRecords, array $relations): array
{
    $topicRecords = [];
    foreach ($publicRecords as $record) {
        if (($record['type'] ?? '') === 'topic') {
            $id = (int)$record['canonical_id'];
            $topicRecords[$id] = ['id'=>$id, 'slug'=>$record['slug'], 'title'=>$record['title']];
        }
    }

    $topicsByMember = [];
    foreach ($relations as $edge) {
        if (($edge['relation'] ?? '') !== 'belongsTo') { continue; }
        $targetId = (int)($edge['target_id'] ?? 0);
        if (!isset($topicRecords[$targetId])) { continue; }
        $sourceId = (int)($edge['source_id'] ?? 0);
        if ($sourceId > 0) {
            // A migration can list the same edge from more than one source.
            $topicsByMember[$sourceId][$targetId] = $topicRecords[$targetId];
        }
    }

    $index = [];
    foreach ($publicRecords as $record) {
        $body = renderSearchIndexBody((string)($record['body'] ?? ''), (string)($record['body_format'] ?? 'plain'));
        $id = (int)$record['canonical_id'];
        $route = ($record['source_system'] ?? '') === 'structured'
            ? (($record['type'] ?? '') === 'topic' ? 'topics.php?slug=' : 'structured.php?slug=')
            : 'index.php?seite=';
        $index[] = [
            'id'=>$id, 'type'=>$record['type'], 'title'=>$record['title'],
            'body_text'=>html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '</h2>', '</h3>', '</h4>', '</summary>', '<br>'], ' ', $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'topics'=>array_values($topicsByMember[$id] ?? []), 'slug'=>$record['slug'],
            'url'=>$route . rawurlencode($record['slug']),
        ];
    }
    return $index;
}

/** Use the same public topic projection for filtering and facet counting. */
function filterMatchesForTopic(array $matches, string $topic): array
{
    return array_values(array_filter($matches, static fn(array $item): bool =>
        in_array($topic, array_column($item['topics'], 'slug'), true)));
}

function renderSearchIndexBody(string $body, string $format): string
{
    $hadFlag = array_key_exists('hybridCmsSearchIndexBuilding', $GLOBALS);
    $previousFlag = $GLOBALS['hybridCmsSearchIndexBuilding'] ?? null;
    $GLOBALS['hybridCmsSearchIndexBuilding'] = true;
    try {
        return \renderBody($body, $format);
    } finally {
        if ($hadFlag) {
            $GLOBALS['hybridCmsSearchIndexBuilding'] = $previousFlag;
        } else {
            unset($GLOBALS['hybridCmsSearchIndexBuilding']);
        }
    }
}

function normalizeSearchText(string $text): string
{
    $text = mb_strtolower($text, 'UTF-8');
    if (class_exists(\Normalizer::class)) {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
    }
    return str_replace(['ä', 'ö', 'ü', 'ß', 'ae', 'oe', 'ue'], ['a', 'o', 'u', 'ss', 'a', 'o', 'u'], $text);
}

/** @return array{results:array,facets:array,message:string} */
function searchContent(string $query, array $options = []): array
{
    return searchIndex($query, $options, true);
}

/** @return array{results:array,facets:array,message:string} */
function searchByTopic(string $topic, array $options = []): array
{
    if ($topic === '') { return ['results' => [], 'facets' => [], 'message' => 'Bitte ein Thema auswählen.']; }
    $query = $options['query'] ?? '';
    if (!is_string($query)) { throw new \InvalidArgumentException('Ungültiger Suchtext.'); }
    $options['topic'] = $topic;
    return searchIndex($query, $options, trim($query) !== '');
}

/** @return array{results:array,facets:array,message:string} */
function searchIndex(string $query, array $options, bool $requireQuery): array
{
    $query = trim($query);
    if (!mb_check_encoding($query, 'UTF-8') || strlen($query) > 500) {
        return ['results' => [], 'facets' => [], 'message' => 'Bitte einen gültigen Suchtext mit höchstens 500 Bytes eingeben.'];
    }
    if ($requireQuery && mb_strlen($query, 'UTF-8') < 2) {
        return ['results' => [], 'facets' => [], 'message' => 'Bitte mindestens zwei Zeichen eingeben oder ein Thema auswählen.'];
    }
    $topic = $options['topic'] ?? '';
    if (!is_string($topic) || strlen($topic) > 100 || ($topic !== '' && !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $topic))) {
        return ['results' => [], 'facets' => [], 'message' => 'Bitte ein gültiges Thema auswählen.'];
    }
    $needle = normalizeSearchText($query);
    $matches = [];
    $facets = [];
    foreach (buildSearchIndex() as $item) {
        $title = normalizeSearchText($item['title']);
        $body = normalizeSearchText($item['body_text']);
        $score = $needle === '' ? 1 : (str_contains($title, $needle) ? 2 : 0) + (str_contains($body, $needle) ? 1 : 0);
        if ($score === 0) { continue; }
        foreach ($item['topics'] as $facet) {
            $slug = $facet['slug'];
            if (!isset($facets[$slug])) { $facets[$slug] = $facet + ['count' => 0]; }
            $facets[$slug]['count']++;
        }
        $matches[] = [
            'id' => $item['id'], 'type' => $item['type'], 'title' => $item['title'],
            'topics' => $item['topics'], 'url' => $item['url'], 'score' => $score,
        ];
    }
    if ($topic !== '') {
        $matches = filterMatchesForTopic($matches, $topic);
    }
    usort($matches, static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['title'], $b['title']) ?: strcmp($a['url'], $b['url']));
    uasort($facets, static fn(array $a, array $b): int => strcmp($a['title'], $b['title']) ?: strcmp($a['slug'], $b['slug']));
    return ['results' => $matches, 'facets' => array_values($facets), 'message' => $matches ? '' : 'Keine Treffer gefunden.'];
}

/** @return list<string> */
function listSearchableDetailUrls(): array
{
    return array_column(buildSearchIndex(), 'url');
}
