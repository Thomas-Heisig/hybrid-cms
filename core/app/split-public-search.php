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

/** Only public, validated theme artwork is considered for decorative placeholders. */
function splitPublicSearchPlaceholders(array $settings): array
{
    require_once __DIR__ . '/split-website-elements.php';
    $default = splitWebsiteDefaultImageUrl();
    if ($default !== null) return [$default];
    $urls = [];
    foreach (['placeholder_1', 'placeholder_2', 'placeholder_3'] as $name) {
        $value = $settings[$name] ?? '';
        if (is_string($value) && (str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:'))) {
            $url = splitThemeAssetUrl($value);
            if ($url !== null) {
                $urls[] = $url;
            }
        }
    }
    return array_values(array_unique($urls));
}

function splitPublicSearchPlaceholder(array $urls, string $key, string $href, string $label = 'Kein Beitragsbild'): string
{
    $art = $urls === []
        ? '<svg viewBox="0 0 160 85" aria-hidden="true" focusable="false"><path d="M8 67Q29 50 52 66T92 65T152 67M12 72h136M29 61V38l19-15 19 15v23M38 61V47h10v14M93 61V33h19v28M89 33l14-20 13 20M100 48h7v13" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/></svg>'
        : '<img class="atlas-placeholder-art" src="' . h($urls[hexdec(substr(hash('sha256', $key), 0, 6)) % count($urls)])
            . '" alt="" loading="lazy" decoding="async">';
    return '<figure class="public-search-placeholder"><a class="public-search-visual-link" href="' . h($href)
        . '" aria-label="Zum Eintrag">' . $art . '</a><figcaption>'  . h($label) . splitWebsiteDefaultImageCredit() . '</figcaption></figure>';
}

/** Summary first; otherwise a short plain-text extract without rendering source markup. */
function splitPublicSearchIntro(array $item, int $max = 200): string
{
    $summary = is_string($item['summary'] ?? null) ? trim($item['summary']) : '';
    $text = $summary !== '' ? $summary : (is_string($item['body_json'] ?? null) ? splitPlainBody($item['body_json']) : '');
    $text = preg_replace('/^\s*![[^\]]*\]\([^)]*\)\s*$/mu', '', $text) ?? $text;
    $text = preg_replace('/^\s*(?:`{3}.*|:{3}block.*|#{1,6}\s+.*)$/mu', '', $text) ?? $text;
    $text = preg_replace('/\[([^\]]+)\]\([^)]*\)/u', '$1', $text) ?? $text;
    $text = preg_replace('/(?<!\w)[*_]{1,3}|[*_]{1,3}(?!\w)/u', '', strip_tags($text)) ?? $text;
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    if ($text === '') {
        return '';
    }
    return mb_strlen($text, 'UTF-8') > $max ? rtrim(mb_substr($text, 0, $max - 1, 'UTF-8')) . '…' : $text;
}