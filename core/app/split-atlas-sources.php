<?php
declare(strict_types=1);

function splitRenderAtlasSourceReferences(array $pages, ?string $language): void
{
    $query = trim($_GET['q'] ?? '');
    $relation = $_GET['beziehung'] ?? '';
    if (!is_string($relation) || ($relation !== ''
        && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $relation) !== 1)) {
        http_response_code(400);
        echo '<h1>Ungültiger Quellenfilter</h1>';
        return;
    }
    $topic = $_GET['thema'] ?? '';
    $sort = $_GET['sort'] ?? 'recent';
    $requestedPage = (int) ($_GET['page'] ?? '1');
    $topicLabels = [];
    foreach ($pages as $page) {
        if ($page['role_key'] === 'topic') {
            $topicLabels[$page['content_id']] = $page['title'];
        }
    }
    $items = [];
    $relations = [];
    foreach ($pages as $page) {
        foreach ($page['public_evidence'] as $evidence) {
            $relations[$evidence['relation_type']] = true;
            if (($relation !== '' && $relation !== $evidence['relation_type'])
                || ($topic !== '' && !in_array($topic, $page['topic_ids'], true))) {
                continue;
            }
            $text = implode(' ', array_filter([
                $page['title'],
                $page['summary'],
                $evidence['source_title'],
                $evidence['relation_type'],
                $evidence['locator'],
            ], 'is_string'));
            if ($query !== '' && mb_stripos($text, $query, 0, 'UTF-8') === false) {
                continue;
            }
            $items[] = ['page' => $page, 'evidence' => $evidence];
        }
    }
    if ($relation !== '' && !isset($relations[$relation])) {
        http_response_code(400);
        echo '<h1>Ungültiger Quellenfilter</h1>';
        return;
    }
    if ($sort === 'title') {
        usort($items, static fn(array $a, array $b): int =>
            strcmp(mb_strtolower($a['page']['title'], 'UTF-8'), mb_strtolower($b['page']['title'], 'UTF-8'))
            ?: strcmp(mb_strtolower($a['evidence']['source_title'], 'UTF-8'),
                mb_strtolower($b['evidence']['source_title'], 'UTF-8')));
    } elseif ($sort === 'oldest') {
        $items = array_reverse($items);
    }

    $languageParams = [];
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        $languageParams['sprache'] = $language ?? '';
    }
    $sourceListUrl = 'index.php?' . http_build_query(['ansicht' => 'quellen'] + $languageParams, '', '&', PHP_QUERY_RFC3986);
    $referencesUrl = 'index.php?' . http_build_query([
        'ansicht' => 'quellen',
        'darstellung' => 'nachweise',
    ] + $languageParams, '', '&', PHP_QUERY_RFC3986);
    $pageSize = 24;
    $lastPage = max(1, (int) ceil(count($items) / $pageSize));
    echo '<section class="atlas-listing atlas-source-references"><header class="atlas-catalog-hero">'
        . '<p class="atlas-eyebrow">Nachvollziehbare Geschichte</p><h1>Quellenhinweise</h1>'
        . '<p class="atlas-listing-intro">Redaktionell geprüfte Belege aus veröffentlichten Inhalten.</p>'
        . '</header><nav class="atlas-source-views" aria-label="Quellenübersichten">'
        . '<a href="' . h($sourceListUrl) . '">Quellen und Belege</a>'
        . '<a href="' . h($referencesUrl)
        . '" aria-current="page">Quellenhinweise</a></nav>'
        . '<form class="atlas-listing-filter" method="get" action="index.php">'
        . '<input type="hidden" name="ansicht" value="quellen">'
        . '<input type="hidden" name="darstellung" value="nachweise">';
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    echo '<label>Durchsuchen <input type="search" name="q" maxlength="128" value="' . h($query) . '"></label>'
        . '<label>Beziehungsart <select name="beziehung"><option value="">Alle Belege</option>';
    $relationLabels = [
        'cites' => 'Zitiert',
        'supports' => 'Stützt',
        'documents' => 'Dokumentiert',
        'mentions' => 'Erwähnt',
        'contradicts' => 'Widerspricht',
    ];
    $relationTypes = array_keys($relations);
    sort($relationTypes, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($relationTypes as $type) {
        $label = $relationLabels[$type] ?? ucfirst(str_replace(['-', '_'], ' ', $type));
        echo '<option value="' . h($type) . '"' . ($relation === $type ? ' selected' : '') . '>'
            . h($label) . '</option>';
    }
    echo '</select></label><label>Thema <select name="thema"><option value="">Alle Themen</option>';
    foreach ($topicLabels as $id => $label) {
        echo '<option value="' . h($id) . '"' . ($topic === $id ? ' selected' : '') . '>'
            . h($label) . '</option>';
    }
    echo '</select></label><label>Sortieren <select name="sort">';
    foreach (['recent' => 'Neueste zuerst', 'oldest' => 'Älteste zuerst', 'title' => 'Titel A–Z'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($sort === $value ? ' selected' : '') . '>'
            . h($label) . '</option>';
    }
    echo '</select></label><button type="submit">Filtern</button>';
    if ($query !== '' || $relation !== '' || $topic !== '' || $sort !== 'recent') {
        echo '<a class="atlas-catalog-reset" href="' . h($referencesUrl) . '">Filter zurücksetzen</a>';
    }
    echo '</form><p class="atlas-listing-count">' . count($items) . ' '
        . (count($items) === 1 ? 'Quellenhinweis' : 'Quellenhinweise') . '</p>';
    if ($items === []) {
        echo '<p>Keine geprüften Quellenhinweise gefunden.</p></section>';
        return;
    }
    if ($requestedPage > $lastPage) {
        echo '<p>Diese Ergebnisseite ist nicht verfügbar. '
            . '<a href="' . h($referencesUrl) . '">Zur ersten Seite</a></p></section>';
        return;
    }
    echo '<ul class="content-list atlas-listing-results">';
    foreach (array_slice($items, ($requestedPage - 1) * $pageSize, $pageSize) as $item) {
        $page = $item['page'];
        $evidence = $item['evidence'];
        $contentParams = ['seite' => $page['slug']] + $languageParams;
        $sourceParams = ['seite' => $evidence['source_slug']] + $languageParams;
        $contentUrl = 'index.php?' . http_build_query($contentParams, '', '&', PHP_QUERY_RFC3986);
        $sourceUrl = 'index.php?' . http_build_query($sourceParams, '', '&', PHP_QUERY_RFC3986);
        $label = $relationLabels[$evidence['relation_type']]
            ?? ucfirst(str_replace(['-', '_'], ' ', $evidence['relation_type']));
        echo '<li><article lang="' . h($page['language']) . '" dir="auto"><h2><a href="' . h($contentUrl) . '">'
            . h($page['title']) . '</a></h2><p class="atlas-entry-meta">' . h($label) . ' · Quelle: <a href="'
            . h($sourceUrl) . '">' . h($evidence['source_title']) . '</a></p>';
        if (is_string($evidence['locator']) && $evidence['locator'] !== '') {
            echo '<p>Fundstelle: ' . h($evidence['locator']) . '</p>';
        }
        if (is_string($page['summary']) && $page['summary'] !== '') {
            echo '<p>' . h($page['summary']) . '</p>';
        }
        echo '</article></li>';
    }
    echo '</ul>';
    if ($lastPage > 1) {
        $params = [
            'ansicht' => 'quellen',
            'darstellung' => 'nachweise',
            'page' => $requestedPage,
            'q' => $query,
            'beziehung' => $relation,
            'thema' => $topic,
            'sort' => $sort,
        ];
        if ($language !== null || array_key_exists('sprache', $_GET)) {
            $params['sprache'] = $language ?? '';
        }
        echo '<nav class="atlas-pagination" aria-label="Quellenhinweise">';
        if ($requestedPage > 1) {
            $params['page'] = $requestedPage - 1;
            echo '<a href="?' . h(http_build_query($params)) . '">← Zurück</a> ';
        }
        echo '<span>Seite ' . $requestedPage . ' von ' . $lastPage . '</span>';
        if ($requestedPage < $lastPage) {
            $params['page'] = $requestedPage + 1;
            echo ' <a href="?' . h(http_build_query($params)) . '">Weiter →</a>';
        }
        echo '</nav>';
    }
    echo '</section>';
}
