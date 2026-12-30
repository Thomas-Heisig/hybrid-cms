<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'chronology.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-atlas-places.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-chronology.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-editorial.php';
require_once dirname(__DIR__) . '/core/app/split-public-search.php';

try {
    splitSecurityHeaders();
    header('X-Robots-Tag: noindex, follow');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $site = splitSiteInstance();
    $localeFilter = splitLocaleFilterQuery();
    $localeLanguage = ($localeFilter['sprache'] ?? '') === '' ? null : $localeFilter['sprache'];
    splitLocaleInitialize($site,splitLocalizationPolicy($site),$localeLanguage,$localeLanguage,$localeFilter !== []);
    $search = $_GET['q'] ?? '';
    $type = $_GET['typ'] ?? 'all';
    $topicId = $_GET['thema'] ?? '';
    $from = $_GET['von'] ?? '';
    $to = $_GET['bis'] ?? '';
    $page = $_GET['page'] ?? '1';
    $view = $_GET['ansicht'] ?? 'karten';
    if (!is_string($view) || !in_array($view, ['karten', 'liste'], true) || !is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !is_string($type) || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1
        || !is_string($topicId) || ($topicId !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $topicId) !== 1)
        || !is_string($from) || ($from !== '' && preg_match('/\A[0-9]{1,4}\z/D', $from) !== 1)
        || !is_string($to) || ($to !== '' && preg_match('/\A[0-9]{1,4}\z/D', $to) !== 1)
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $page) !== 1 || (int) $page > 20001) {
        http_response_code(400);
        exit('Die Suche ist ungültig.');
    }
    $search = trim($search);
    $fromYear = $from === '' ? null : (int) $from;
    $toYear = $to === '' ? null : (int) $to;
    if (($fromYear !== null && ($fromYear < 1 || $fromYear > 9999))
        || ($toYear !== null && ($toYear < 1 || $toYear > 9999))
        || ($fromYear !== null && $toYear !== null && $fromYear > $toYear)) {
        http_response_code(400);
        exit('Der Zeitraum ist ungültig.');
    }

    // Search ranks the complete current public projection before paging its
    // results. Repeated OFFSET scans only rebuild the same full catalog.
    $allPages = splitPublishedPages();

    $topicPages = array_values(array_filter(
        $allPages,
        static fn(array $item): bool => $item['role_key'] === 'topic'
    ));
    $topicLabels = [];
    foreach ($topicPages as $topicPage) {
        $topicLabels[$topicPage['content_id']] = $topicPage['title'];
    }
    if ($topicId !== '' && !isset($topicLabels[$topicId])) {
        http_response_code(400);
        exit('Das gewählte Thema ist ungültig.');
    }

    $roleLabels = [
        'mineral' => splitLocaleText('directory.minerals'),
        'page' => 'Seiten',
        'post' => 'Beiträge',
        'place' => 'Orte',
        'chronology' => 'Zeitreise',
        'topic' => 'Themen',
        'source' => 'Quellen',
        'collection' => 'Bibliothek',
        'reference' => 'Referenzen',
        'chapter' => 'Kapitel',
        'project' => 'Projekte',
        'service' => 'Leistungen',
        'category' => 'Kategorien',
        'navigation' => 'Navigation',
    ];
    $types = ['all'=>splitLocaleText('search.all_areas'),'places'=>splitLocaleText('search.places'),'media'=>splitLocaleText('search.media')];
    foreach ($allPages as $item) {
        if ($item['role_key'] !== 'place') {
            $types[$item['role_key']] ??= $roleLabels[$item['role_key']] ?? splitContentTypeLabel($item['role_key']);
        }
    }
    if (!isset($types[$type])) {
        http_response_code(400);
        exit('Der gewählte Suchbereich ist ungültig.');
    }

    $placeIds = [];
    if ($type === 'places') {
        $placeIds = array_fill_keys(
            array_column(splitAtlasPlaces($allPages), 'content_id'),
            true
        );
    }
    $hasDateFilter = $fromYear !== null || $toYear !== null;
    $hasActiveFilters = $type !== 'all' || $topicId !== '' || $hasDateFilter;
    $shouldSearch = $search !== '' || $hasActiveFilters;
    $results = [];
    $seenMedia = [];
    foreach ($shouldSearch ? $allPages : [] as $item) {
        if (($type !== 'all' && $type !== 'media'
                && ($type === 'places' ? !isset($placeIds[$item['content_id']]) : $item['role_key'] !== $type))
            || ($topicId !== '' && !in_array($topicId, $item['topic_ids'], true))) {
            continue;
        }
        if ($hasDateFilter) {
            $years = \HybridCms\Chronology\eventDateYears($item['event_date']);
            if ($years === null || ($fromYear !== null && ($years[1] ?? $years[0]) < $fromYear)
                || ($toYear !== null && $years[0] > $toYear)) {
                continue;
            }
        }

        $textParts = [
            $item['title'],
            $item['slug'],
            $item['summary'],
            $item['event_date'],
            splitPlainBody($item['body_json']),
        ];
        foreach ($item['topic_ids'] as $relatedTopicId) {
            if (isset($topicLabels[$relatedTopicId])) {
                $textParts[] = $topicLabels[$relatedTopicId];
            }
        }
        foreach ($item['public_fields'] as $field) {
            $textParts[] = is_string($field['value']) ? $field['value']
                : json_encode($field['value'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $pageText = implode(' ', array_filter($textParts, 'is_string'));
        $pageMatches = $search === '' || mb_stripos($pageText, $search, 0, 'UTF-8') !== false;
        if ($type !== 'media' && $pageMatches) {
            $results[] = ['kind' => 'page', 'item' => $item];
        }
        if ($type !== 'all' && $type !== 'media') {
            continue;
        }
        foreach (['public_media', 'public_attachments'] as $mediaKey) {
            foreach ($item[$mediaKey] as $media) {
                $mediaKeyId = $media['media_id'] . ':' . $media['file_id'];
                if (isset($seenMedia[$mediaKeyId])) {
                    continue;
                }
                $mediaText = implode(' ', array_filter(
                    [$media['title'], $media['alt_text'], $media['creator'], $media['license'], $item['title']],
                    'is_string'
                ));
                if ($search === '' || mb_stripos($mediaText, $search, 0, 'UTF-8') !== false) {
                    $seenMedia[$mediaKeyId] = true;
                    $results[] = ['kind' => 'media', 'item' => $media, 'source' => $item];
                }
            }
        }
    }
    $results = splitRankPublicSearchResults($results, $search);
    $searchParams = ['q' => $search, 'typ' => $type, 'thema' => $topicId, 'von' => $from, 'bis' => $to] + $localeFilter;
    $theme = splitThemePreview()['id'] ?? splitThemeSelection();
    $placeholderUrls = $view === 'karten' && $theme !== null
        ? splitPublicSearchPlaceholders(splitThemeEffectiveSettings($theme)) : [];
    $number = (int) $page;
    $skip = ($number - 1) * 24;
    $pageResults = array_slice($results, $skip, 25);
    $hasMore = count($pageResults) > 24;
    if ($hasMore) {
        array_pop($pageResults);
    }

    splitHtmlStart($site, splitLocaleText('search.title'), publicPages: $allPages);
    echo '<h1>' . splitL('search.title') . '</h1><form class="public-search public-search-form" method="get" role="search" aria-label="' . splitL('search.advanced') . '">'
        . '<div class="public-search-field public-search-field--query"><label for="q">' . splitL('search.query') . '</label>'
        . '<input type="search" id="q" name="q" maxlength="128" value="' . h($search) . '"></div>'
        . '<div class="public-search-field public-search-field--filter"><label for="typ">' . splitL('search.area') . '</label><select id="typ" name="typ">';
    foreach ($types as $typeValue => $typeLabel) {
        echo '<option value="' . h($typeValue) . '"' . ($type === $typeValue ? ' selected' : '') . '>'
            . h($typeLabel) . '</option>';
    }
    echo '</select></div><div class="public-search-field public-search-field--filter"><label for="thema">' . splitL('search.topic') . '</label><select id="thema" name="thema">'
        . '<option value="">' . splitL('search.all_topics') . '</option>';
    foreach ($topicLabels as $id => $label) {
        echo '<option value="' . h($id) . '"' . ($topicId === $id ? ' selected' : '') . '>'
            . h($label) . '</option>';
    }
    echo '</select></div><div class="public-search-field"><label for="von">' . splitL('search.from_year') . '</label>'
        . '<input id="von" name="von" type="number" min="1" max="9999" value="' . h($from) . '"></div>'
        . '<div class="public-search-field"><label for="bis">' . splitL('search.to_year') . '</label>'
        . '<input id="bis" name="bis" type="number" min="1" max="9999" value="' . h($to) . '"></div>'
        . ($localeFilter === [] ? '' : '<input type="hidden" name="sprache" value="' . h($localeFilter['sprache']) . '">')
        . '<input type="hidden" name="ansicht" value="' . h($view) . '"><button type="submit">' . splitL('nav.search_submit') . '</button></form>';
    if (!$shouldSearch) {
        echo '<p>' . splitL('search.instructions') . '</p>';
    } elseif ($results === []) {
        echo '<p>' . splitL('search.empty') . '</p>';
    } else {
        echo '<div class="public-search-toolbar"><p role="status">' . splitL('search.hits',['count'=>count($results)]) . '</p>'
            . '<nav aria-label="' . splitL('search.views') . '" class="public-search-view">';
        foreach (['karten'=>splitLocaleText('search.cards'),'liste'=>splitLocaleText('search.list')] as $choice=>$label) {
            echo '<a href="?' . h(http_build_query($searchParams + ['ansicht' => $choice, 'page' => $number])) . '"'
                . ($view === $choice ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
        }
        echo '</nav></div><ul class="public-search-results public-search-results--' . h($view) . '">';
        foreach ($pageResults as $result) {
            $item = $result['item'];
            if ($result['kind'] === 'media') {
                $mediaUrl = 'bilderbibliothek.php?' . http_build_query([
                    'id' => $item['media_id'],
                    'file' => $item['file_id'],
                ]);
                echo '<li class="public-search-card"><article lang="' . h($result['source']['language']) . '" dir="auto">';
                if ($view === 'karten') {
                    if (!isset($item['mime_type']) || str_starts_with($item['mime_type'], 'image/')) {
                        echo splitRenderPublicMedia($item, compactCredit: true, previewHref: $mediaUrl);
                    } else {
                        $mediumLabel = match ($item['mime_type']) {
                            'audio/mpeg' => 'Audio', 'video/mp4' => 'Video', 'application/pdf' => 'Dokument',
                            default => 'Medium',
                        };
                        echo splitPublicSearchPlaceholder([], $item['media_id'], $mediaUrl, $mediumLabel);
                    }
                }
                echo '<div class="public-search-copy"><p class="public-search-meta">Medium · <a href="index.php?seite='
                    . rawurlencode($result['source']['slug']) . '">' . h($result['source']['title']) . '</a></p>'
                    . '<h2><a href="' . h($mediaUrl) . '">'
                    . h(is_string($item['title']) && $item['title'] !== '' ? $item['title'] : 'Medium') . '</a></h2>';
                $mediaIntro = is_string($item['alt_text'] ?? null) && trim($item['alt_text']) !== ''
                    ? $item['alt_text'] : ($item['creator'] ?? '');
                if (is_string($mediaIntro) && $mediaIntro !== '') {
                    echo '<p>' . h(splitPublicSearchIntro(['summary' => $mediaIntro])) . '</p>';
                }
                echo '</div></article></li>';
                continue;
            }
            $role = $item['role_key'] === 'place' || isset($placeIds[$item['content_id']])
                ? 'Ort' : ($roleLabels[$item['role_key']] ?? splitContentTypeLabel($item['role_key']));
            if (in_array($item['role_key'], ['post', 'chronology'], true)) {
                $role = splitAtlasEditorialLabel($item, $allPages);
            }
            $href = 'index.php?seite=' . rawurlencode($item['slug']);
            echo '<li class="public-search-card"><article lang="' . h($item['language']) . '" dir="auto">';
            if ($view === 'karten') {
                // public_media is already rights-filtered and puts the explicit cover first.
                if (isset($item['public_media'][0])) {
                    echo splitRenderPublicMedia($item['public_media'][0], compactCredit: true, previewHref: $href);
                } else {
                    echo splitPublicSearchPlaceholder($placeholderUrls, $item['slug'], $href);
                }
            }
            echo '<div class="public-search-copy"><p class="public-search-meta">' . h($role) . '</p>'
                . '<h2><a href="' . h($href) . '">' . h($item['title']) . '</a></h2>';
            $intro = splitPublicSearchIntro($item);
            if ($intro !== '') {
                echo '<p>' . h($intro) . '</p>';
            }
            echo '</div></article></li>';
        }
        echo '</ul>';
    }
    if ($shouldSearch && $results !== []) {
        echo '<nav aria-label="' . splitL('search.results') . '">';
        if ($number > 1) {
            echo '<a href="?' . h(http_build_query($searchParams + ['ansicht' => $view, 'page' => $number - 1])) . '">' . splitL('paging.previous') . '</a> ';
        }
        echo splitL('paging.page',['number'=>$number]);
        if ($hasMore && $number < 20001) {
            echo ' <a href="?' . h(http_build_query($searchParams + ['ansicht' => $view, 'page' => $number + 1])) . '">' . splitL('paging.next') . '</a>';
        } elseif ($hasMore) {
            echo ' · Weitere Ergebnisse vorhanden; bitte die Suche verfeinern.';
        }
        echo '</nav>';
    }
    $breadcrumb = $theme === 'heimatatlas'
        ? '<nav class="atlas-breadcrumb" aria-label="Brotkrumennavigation"><a href="index.php">Startseite</a> / <span aria-current="page">Suche</span></nav>'
        : '';
    splitHtmlEnd(breadcrumb: $breadcrumb);
} catch (Throwable $error) {
    splitHttpError($error);
}
