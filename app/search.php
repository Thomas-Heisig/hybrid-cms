<?php
declare(strict_types=1);

namespace HybridCms\Search;

require_once __DIR__ . '/relations.php';
require_once __DIR__ . '/format.php';

use HybridCms\Content\StructuredType;
use function HybridCms\Content\getItemsForTopic;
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
    $after = 0;
    do {
        $window = $store->publicContentWindow($after, 51, null);
        foreach ($window as $summary) {
            $after = (int)$summary['id'];
            $page = $store->publicPage($summary['slug']);
            if ($page === null || (int)$page['id'] !== $after || !isPubliclyVisible($page)) { continue; }
            $body = \renderBody($page['body'], $page['body_format'] ?? 'plain');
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
    $topicId = null;
    foreach (buildSearchIndex() as $item) {
        if ($item['type'] === 'topic' && $item['slug'] === $topic) { $topicId = $item['id']; }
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
        $ids = $topicId === null ? [] : array_fill_keys(array_map(
            static fn($item): int => $item->id,
            getItemsForTopic($topicId),
        ), true);
        $matches = array_values(array_filter($matches, static fn(array $item): bool =>
            !str_starts_with($item['url'], 'index.php?') && isset($ids[$item['id']])));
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
