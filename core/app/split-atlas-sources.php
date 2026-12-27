<?php
declare(strict_types=1);

function splitAtlasSourceField(array $page, string $key): string
{
    foreach ($page['public_fields'] ?? [] as $field) {
        if ($field['field_key'] === $key && is_string($field['value'])) {
            return $field['value'];
        }
    }
    return '';
}

function splitAtlasSourceOriginalUrl(array $page): string
{
    $url = splitAtlasSourceField($page, 'source_url');
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) ? $url : '';
}

function splitRenderAtlasSourceDirectory(array $pages, array $languageParams, string $query): void
{
    $sources = [];
    foreach ($pages as $source) {
        if ($source['role_key'] !== 'source') {
            continue;
        }
        $provider = splitAtlasSourceField($source, 'source_provider');
        $credit = splitAtlasSourceField($source, 'source_credit');
        $url = splitAtlasSourceOriginalUrl($source);
        if ($provider === '' && $url === '') {
            continue;
        }
        if ($query !== '' && mb_stripos($source['title'] . ' ' . $provider . ' ' . $credit . ' ' . $url,
            $query, 0, 'UTF-8') === false) {
            continue;
        }
        $sources[$provider !== '' ? $provider : 'Weitere Quellen'][] = $source;
    }
    if ($sources === []) {
        return;
    }
    ksort($sources, SORT_NATURAL | SORT_FLAG_CASE);
    echo '<section class="atlas-source-directory"><h2>Wer unsere Heimatgeschichte bewahrt</h2>'
        . '<p>Unser Dank gilt den Menschen und Institutionen, die historische Dokumente, Bilder und Wissen zugänglich machen. '
        . 'Besuchen Sie die Originalangebote und entdecken Sie ihre Sammlungen selbst.</p><div class="atlas-source-partners">';
    foreach ($sources as $provider => $entries) {
        echo '<article><h3>' . h($provider) . '</h3><ul>';
        foreach ($entries as $source) {
            $href = 'index.php?' . http_build_query(['seite' => $source['slug']] + $languageParams, '', '&', PHP_QUERY_RFC3986);
            $url = splitAtlasSourceOriginalUrl($source);
            $credit = splitAtlasSourceField($source, 'source_credit');
            $status = splitAtlasSourceField($source, 'source_status');
            echo '<li><a href="' . h($href) . '">' . h($source['title']) . '</a>';
            if ($url !== '') {
                echo ' · <a href="' . h($url) . '" rel="noopener noreferrer">Originalquelle</a>';
            }
            if ($status !== '') { echo '<small>' . h($status) . '</small>'; }
            if ($credit !== '') { echo '<p>' . h($credit) . '</p>'; }
            echo '</li>';
        }
        echo '</ul></article>';
    }
    echo '</div></section>';
}

/** Existing public cites relations are useful references, not verified evidence. */
function splitAtlasAdditionalCitations(array $pages): array
{
    $byId = array_column($pages, null, 'content_id');
    $joined = [];
    $query = splitContentDatabase()->prepare("SELECT from_content_id, to_content_id, label FROM content_relations WHERE site_id = ? AND relation_type = 'cites' ORDER BY sort_order, relation_id");
    $query->execute([splitSiteConfig()['site_id']]);
    foreach ($query->fetchAll() as $row) {
        $from = $byId[$row['from_content_id']] ?? null;
        $to = $byId[$row['to_content_id']] ?? null;
        if ($from === null || $to === null || $to['role_key'] !== 'source') {
            continue;
        }
        $joined[$from['content_id']][] = ['source_content_id' => $to['content_id'],
            'source_slug' => $to['slug'], 'source_title' => $to['title'], 'relation_type' => 'cites',
            'locator' => $row['label'], 'citation_only' => true];
    }
    return $joined;
}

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
    $citations = splitAtlasAdditionalCitations($pages);
    $sourcePages = array_column($pages, null, 'content_id');
    foreach ($pages as $page) {
        $evidenceRows = $page['public_evidence'];
        $verifiedKeys = [];
        foreach ($evidenceRows as $evidence) {
            $verifiedKeys[$evidence['source_content_id'] . ':' . $evidence['relation_type']] = true;
        }
        foreach ($citations[$page['content_id']] ?? [] as $citation) {
            if (!isset($verifiedKeys[$citation['source_content_id'] . ':' . $citation['relation_type']])) {
                $evidenceRows[] = $citation;
            }
        }
        foreach ($evidenceRows as $evidence) {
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
        . '<p class="atlas-listing-intro">Quellen, Originalangebote und Belege aus veröffentlichten Inhalten. Zitationen sind von unabhängig geprüften Nachweisen getrennt.</p>'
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
    echo '</form>';
    if ($relation === '' && $topic === '' && $requestedPage === 1) {
        splitRenderAtlasSourceDirectory($pages, $languageParams, $query);
    }
    echo '<p class="atlas-listing-count">' . count($items) . ' '
        . (count($items) === 1 ? 'Quellenhinweis' : 'Quellenhinweise') . '</p>';
    if ($items === []) {
        echo '<p>Keine passenden Quellenverknüpfungen gefunden.</p></section>';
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
        $original = splitAtlasSourceOriginalUrl($sourcePages[$evidence['source_content_id']] ?? []);
        if ($original !== '') {
            echo '<p><a href="' . h($original) . '" rel="noopener noreferrer">Zur Originalquelle</a></p>';
        }
        if ($evidence['citation_only'] ?? false) {
            echo '<small>Im Beitrag verknüpfte Quelle; nicht als unabhängig geprüfter Beleg eingestuft.</small>';
        }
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
