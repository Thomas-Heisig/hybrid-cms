<?php
declare(strict_types=1);

/** Rank public search matches; filters and the rights-aware result set remain untouched. */
function splitPublicSearchTextScore(string $value, string $search): int
{
    $value = trim($value);
    if ($value === '' || $search === '') {
        return 0;
    }
    if (mb_strtolower($value, 'UTF-8') === mb_strtolower($search, 'UTF-8')) {
        return 100;
    }
    return mb_stripos($value, $search, 0, 'UTF-8') !== false ? 70 : 0;
}

function splitPublicSearchRank(array $result, string $search): int
{
    $item = $result['item'];
    $titleScore = splitPublicSearchTextScore((string) ($item['title'] ?? ''), $search);
    if ($result['kind'] === 'media') {
        return $titleScore === 0 ? 0 : $titleScore - 15;
    }
    if ($titleScore > 0) {
        // Prefer a directly matching article, rather than a passing mention in newer material.
        $role = $item['role_key'] ?? '';
        return $titleScore + (in_array($role, ['page', 'post', 'place', 'topic'], true) ? 20 : 0);
    }
    if (splitPublicSearchTextScore((string) ($item['slug'] ?? ''), $search) > 0) {
        return 45;
    }
    return splitPublicSearchTextScore((string) ($item['summary'] ?? ''), $search) > 0 ? 25 : 0;
}

function splitRankPublicSearchResults(array $results, string $search): array
{
    if ($search === '') {
        return $results;
    }
    foreach ($results as $index => &$result) {
        $result['_search_rank'] = splitPublicSearchRank($result, $search);
        $result['_search_index'] = $index;
    }
    unset($result);
    usort($results, static fn(array $a, array $b): int =>
        ($b['_search_rank'] <=> $a['_search_rank']) ?: ($a['_search_index'] <=> $b['_search_index']));
    foreach ($results as &$result) {
        unset($result['_search_rank'], $result['_search_index']);
    }
    unset($result);
    return $results;
}
