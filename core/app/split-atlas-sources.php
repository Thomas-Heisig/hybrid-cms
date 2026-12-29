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
    // Preserve the established semantic heritage-source key; also accept explicitly
    // typed original-source fields from installations using the generic `url` key.
    $url = splitPublicFieldHttpUrl(splitAtlasSourceField($page, 'source_url'));
    if ($url !== null) return $url;
    if (($page['role_key'] ?? '') !== 'source') return '';
    foreach ($page['public_fields'] ?? [] as $field) {
        if (($field['field_key'] ?? '') === 'url' && ($field['value_type'] ?? '') === 'url') {
            return splitPublicFieldHttpUrl($field['value'] ?? null) ?? '';
        }
    }
    return '';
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

function splitRenderAtlasSourcesLanding(array $pages, ?string $language): void
{
    $query = trim($_GET['q'] ?? '');
    $topic = $_GET['thema'] ?? '';
    $languageParams = $language !== null || array_key_exists('sprache', $_GET) ? ['sprache' => $language ?? ''] : [];
    $groups = [];
    $count = 0;
    $topics = [];
    foreach ($pages as $source) {
        if ($source['role_key'] === 'topic') {
            $topics[$source['content_id']] = $source['title'];
        }
        if ($source['role_key'] !== 'source' || ($topic !== '' && !in_array($topic, $source['topic_ids'], true))) {
            continue;
        }
        $provider = splitAtlasSourceField($source, 'source_provider') ?: 'Weitere Literatur und Sammlungen';
        $text = $source['title'] . ' ' . ($source['summary'] ?? '') . ' ' . $provider . ' ' . splitAtlasSourceOriginalUrl($source);
        if ($query !== '' && mb_stripos($text, $query, 0, 'UTF-8') === false) {
            continue;
        }
        $groups[$provider][] = $source;
        $count++;
    }
    ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
    echo '<section class="atlas-source-landing"><header class="atlas-catalog-hero"><p class="atlas-eyebrow">Wissen und Herkunft</p>'
        . '<h1>Quellen und Belege</h1><p class="atlas-listing-intro">Originale entdecken, historische Aussagen nachvollziehen und '
        . 'die Menschen hinter den Sammlungen kennenlernen.</p></header><nav class="atlas-source-entrypoints" aria-label="Quellenbereiche">';
    $links = [
        ['index.php?' . http_build_query(['ansicht' => 'quellen', 'darstellung' => 'nachweise'] + $languageParams), 'Nachweise', 'Welcher Beitrag verweist auf welche Quelle?'],
        ['bilderbibliothek.php', 'Bild- und Medienarchiv', 'Originalbilder, Ton, Video und Bildrechte.'],
        ['index.php?' . http_build_query(['ansicht' => 'sammlungen'] + $languageParams), 'Sammlungen', 'Zusammenhängende historische Bestände erkunden.'],
    ];
    foreach ($pages as $source) {
        if ($source['role_key'] === 'source' && ($source['page_layout']['type'] ?? '') === 'bibliografie') {
            $href = 'index.php?' . http_build_query(['seite' => $source['slug']] + $languageParams);
            echo '<a class="atlas-bibliography-entry" href="' . h($href) . '"><svg viewBox="0 0 120 78" aria-hidden="true">'
                . '<path d="M60 18C45 7 28 8 11 15v49c17-7 34-8 49 1c15-9 32-8 49-1V15c-17-7-34-8-49 3z" fill="#e9ddc9" stroke="currentColor" stroke-width="2"/>'
                . '<path d="M60 18v47M20 24c12-4 23-3 32 2M20 33c12-4 23-3 32 2M20 42c12-4 23-3 32 2M68 26c10-5 21-6 33-2M68 35c10-5 21-6 33-2M68 44c10-5 21-6 33-2" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>'
                . '</svg><strong>' . h($source['title']) . '</strong><span>Literatur nach Autorinnen und Autoren erkunden.</span></a>';
            break;
        }
    }
    foreach ($links as [$href, $label, $description]) {
        echo '<a href="' . h($href) . '"><strong>' . h($label) . '</strong><span>' . h($description) . '</span></a>';
    }
    echo '</nav><form class="atlas-source-search" method="get" action="index.php"><input type="hidden" name="ansicht" value="quellen">';
    if ($languageParams !== []) { echo '<input type="hidden" name="sprache" value="' . h($languageParams['sprache']) . '">'; }
    echo '<label>Quellen suchen <input type="search" name="q" maxlength="128" value="' . h($query) . '"></label>';
    if ($topic !== '') {
        echo '<input type="hidden" name="thema" value="' . h($topic) . '">';
    }
    echo '<button>Finden</button></form><h2>Quellengeber und Bestände <small>' . $count . ' Quellen</small></h2>';
    if ($groups === []) {
        echo '<p>Keine passenden Quellen gefunden.</p></section>';
        return;
    }
    echo '<div class="atlas-source-groups">';
    foreach ($groups as $provider => $entries) {
        usort($entries, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
        echo '<details class="atlas-source-group"' . (count($entries) <= 2 || $query !== '' ? ' open' : '') . '><summary>'
            . '<strong>' . h($provider) . '</strong><span>' . count($entries) . (count($entries) === 1 ? ' Quelle' : ' Quellen')
            . '</span></summary><ul>';
        foreach ($entries as $source) {
            $url = splitAtlasSourceOriginalUrl($source);
            $href = 'index.php?' . http_build_query(['seite' => $source['slug']] + $languageParams, '', '&', PHP_QUERY_RFC3986);
            echo '<li><a href="' . h($href) . '">' . h($source['title']) . '</a>';
            if ($url !== '') {
                echo ' <a class="atlas-source-original" href="' . h($url) . '" rel="noopener noreferrer">Originalquelle</a>';
            }
            if (($source['summary'] ?? '') !== '') { echo '<p>' . h($source['summary']) . '</p>'; }
            $status = splitAtlasSourceField($source, 'source_status');
            if ($status !== '') { echo '<small>' . h($status) . '</small>'; }
            echo '</li>';
        }
        echo '</ul></details>';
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
