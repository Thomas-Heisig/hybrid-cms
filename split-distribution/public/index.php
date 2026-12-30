<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-redirects.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-plugins.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-contact.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-workshop-inbox.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-calculators.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-search-metadata.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-chronology.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-places.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-topics.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-sources.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-editorial.php';
require_once dirname(__DIR__) . '/core/app/split-person-directory.php';
require_once dirname(__DIR__) . '/core/app/split-editorial-themes.php';
require_once dirname(__DIR__) . '/core/app/split-page-metrics.php';
require_once dirname(__DIR__) . '/core/app/split-public-html-cache.php';
require_once dirname(__DIR__) . '/core/app/split-public-directory.php';

$publicHtmlCache = splitPublicHtmlCacheBegin();
if (isset($publicHtmlCache['hit'])) { splitPublicHtmlCacheServe($publicHtmlCache); return; }

try {
    $site = splitSiteInstance();
    $localization = splitLocalizationPolicy($site);
    splitLocaleInitialize($site,$localization);
    $plugins = splitActivePlugins(PHP_SAPI !== 'cli');
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $mount = is_string($script) && preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*index\.php\z~D', $script) === 1
        && preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $script) !== 1
        ? substr($script, 0, -strlen('index.php')) : '/';
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : false;
    if (!is_string($path) || !str_starts_with($path, $mount)) {
        http_response_code(400);
        exit('Ungültige Adresse.');
    }
    $localPath = '/' . ltrim(substr($path, strlen($mount)), '/');
    // Explicit, local historical query identities must be resolved ahead of the
    // generic index/home and pinned presentation handlers. Native queries are excluded.
    $rawQuery = parse_url($uri, PHP_URL_QUERY);
    $legacyQuerySource = is_string($rawQuery) ? splitRedirectQueryAliasSource($localPath . '?' . $rawQuery) : null;
    if ($legacyQuerySource !== null && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        $target = splitRedirectTarget($legacyQuerySource);
        if ($target !== null) {
            splitSecurityHeaders();
            header('Cache-Control: no-store');
            // Validated installation configuration, never the incoming Host/Forwarded headers.
            header('Location: ' . (splitPublicBaseUrl() ?? $mount) . 'index.php?seite=' . rawurlencode($target), true, 302);
            exit;
        }
    }
    if (is_string($rawQuery) && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        $legacyViewRoute = splitLegacyViewRoute($localPath, $rawQuery);
        if ($legacyViewRoute !== null) {
            splitSecurityHeaders();
            header('Cache-Control: no-store');
            header('Location: ' . (splitPublicBaseUrl() ?? $mount) . $legacyViewRoute, true, 302);
            exit;
        }
    }
    require_once dirname(__DIR__) . '/core/app/split-compatibility-presentation.php';
    if (splitCompatibilityHandle($site, $localPath)) return;
    $unmatchedPath = !in_array($localPath, ['/', '/index.php'], true);
    if ($unmatchedPath) {
        $query = parse_url($uri, PHP_URL_QUERY);
        $target = splitRedirectTarget($localPath . (is_string($query) ? '?' . $query : ''));
        if ($target !== null) {
            splitSecurityHeaders();
            header('Cache-Control: no-store');
            header('Location: ' . $mount . 'index.php?seite=' . rawurlencode($target), true, 302);
            exit;
        }
        http_response_code(404);
        splitSecurityHeaders();
        splitHtmlStart($site, splitLocaleText('error.not_found'));
        echo '<h1>' . splitL('error.not_found') . '</h1><p>' . splitL('error.not_found_help') . '</p>';
        splitHtmlEnd();
        exit;
    }
    $slug = $_GET['seite'] ?? null;
    if ($slug !== null && (!is_string($slug)
        || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1)) {
        http_response_code(400);
        splitSecurityHeaders();
        splitHtmlStart($site, splitLocaleText('error.address'));
        echo '<h1>' . splitL('error.address') . '</h1><p>' . splitL('error.address_help') . '</p>';
        splitHtmlEnd();
        exit;
    }
    $view = $_GET['ansicht'] ?? null;
    if ($view !== null && (!is_string($view) || !array_key_exists($view, splitPublicOverviewTypes()) || $slug !== null)) {
        http_response_code(400);
        splitSecurityHeaders();
        splitHtmlStart($site, splitLocaleText('error.view'));
        echo '<h1>' . splitL('error.view') . '</h1>';
        splitHtmlEnd();
        exit;
    }

    $explicitLanguage = array_key_exists('sprache', $_GET);
    $language = $_GET['sprache'] ?? '';
    if (!is_string($language) || ($language !== '' && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)) {
        http_response_code(400);
        splitSecurityHeaders();
        splitHtmlStart($site, splitLocaleText('error.language'));
        echo '<h1>' . splitL('error.language') . '</h1><p>' . splitL('error.language_help') . '</p>';
        splitHtmlEnd();
        exit;
    }
    $language = $language === '' ? null : $language;
    $themePreview = splitThemePreview();
    $themeId = $themePreview['id'] ?? splitThemeSelection();
    $editorialTheme = splitEditorialTheme($themeId);
    $themeSettings = $themeId === null ? null : splitThemeEffectiveSettings($themeId);
    $languageSettings = $themeSettings;
    $pages = splitPublishedPages(language: $language);
    $mode = splitLocaleMode($localization,$languageSettings);
    if (!$explicitLanguage && $slug === null && $mode !== 'all') {
        // Explicit addresses, including an explicit empty filter, always take precedence.
        if ($mode === 'browser' || $localization['content_mode'] === 'inherit') header('Vary: Accept-Language', false);
        $language = splitLocalePreferred(array_column($pages,'language'),$localization['default_locale'],
            $mode === 'browser' ? (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') : '',
            $localization['enabled_locales'], $localization['content_mode'] === 'inherit' && $localization['enabled_locales'] === []
                && $localization['default_locale'] === $site['language']);
        if ($language !== null) {
            $pages = array_values(array_filter($pages, static fn(array $item): bool => $item['language'] === $language));
        }
    }
    $invalidAtlasOverview = $view === 'personen' ? !splitPersonDirectoryParametersValid($pages)
        : (($themeId === 'heimatatlas' || $view === 'chronik') && $view !== null && !splitAtlasOverviewParametersValid($view, $pages));
    if ($invalidAtlasOverview) {
        http_response_code(400);
    }
    $page = null;
    if (is_string($slug)) {
        foreach ($pages as $candidate) {
            if ($candidate['slug'] === $slug) {
                $page = $candidate;
                break;
            }
        }
        if ($page === null) {
            // Unlisted publications remain reachable only through their exact address.
            $direct = splitPublishedPages(slug: $slug, language: $language, includeUnlisted: true);
            $page = $direct[0] ?? null;
        }
        if ($page === null) {
            http_response_code(404);
        }
    }
    splitLocaleInitialize($site,$localization,is_array($page) ? $page['language'] : $language,$language,$explicitLanguage);
    $unlisted = is_array($page) && !empty($page['public_unlisted']);
    $translations = [];
    $translationPages = [];
    if (is_array($page)) {
        $translationPages = $language === null ? $pages : splitPublishedPages();
        $translations = splitPublishedTranslationLinks(splitContentDatabase(), $site['site_id'], $page, $translationPages);
    }
    $seoMetadata = null;
    $filteredSeo = splitSeoRequestFiltered($_GET);
    if (is_array($page) && !$unlisted && !$filteredSeo && $themePreview === null) {
        $publicBase = splitPublicBaseUrl();
        if ($publicBase !== null) {
            $seoMetadata = splitPublishedSeoMetadata($publicBase, $page);
            $seoMetadata['alternates'] = splitPublishedSeoAlternates(
                splitContentDatabase(), $site['site_id'], $publicBase, $page, $translationPages, $translations
            );
        }
    } elseif ($page === null && $slug === null && !$invalidAtlasOverview && !$filteredSeo && $themePreview === null) {
        $publicBase = splitPublicBaseUrl();
        if ($publicBase !== null) {
            $seoMetadata = splitSeoLandingMetadata(
                $publicBase, $site, $view, $language, $themeSettings['hero_intro'] ?? null
            );
        }
    }
    splitSecurityHeaders();
    if ($unlisted || $themePreview !== null) {
        header('X-Robots-Tag: noindex, nofollow');
    } elseif ($filteredSeo || $invalidAtlasOverview) {
        header('X-Robots-Tag: noindex, follow');
    }
    splitHtmlStart(
        $site,
        is_array($page) ? $page['title'] : splitWebsiteOverviewLabel($view ?? '', true),
        description: is_array($page) && is_string($page['summary']) ? $page['summary']
            : ($seoMetadata['description'] ?? null),
        seoMetadata: $seoMetadata,
        noindex: $unlisted || $themePreview !== null,
        publicPages: $pages
    );
    echo splitPluginSlot($plugins, 'public.main.before');
    $languageQuery = $language === null
        ? ($explicitLanguage ? '&amp;sprache=' : '')
        : '&amp;sprache=' . rawurlencode($language);
    if ($themeId !== 'heimatatlas') {
    $availableOverviews = splitAtlasOverviewAvailability($pages);
    $overviewLinks = [];
    foreach (splitPublicOverviewTypes() as $overview => $role) {
        if (!isset($availableOverviews[$overview])) continue;
        $label = splitWebsiteOverviewLabel($overview, fallback: $overview === 'personen' ? splitLocaleText('view.people') : null);
        $overviewLinks[] = '<a href="index.php?ansicht=' . $overview . $languageQuery . '"'
            . ($view === $overview ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    if (splitPublicCalculatorAvailable()) {
        $overviewLinks[] = '<a href="calculator.php">' . splitL('nav.calculators') . '</a>';
    }
    if ($overviewLinks !== []) {
        echo '<nav class="atlas-overviews" aria-label="' . splitL('nav.overviews') . '">' . implode(' · ', $overviewLinks) . '</nav>';
    }
    if ($view !== null) {
        $editorQuery = ['typ' => splitPublicOverviewTypes()[$view], 'sprache' => $language ?? ''];
        echo '<p><a href="admin-content.php?' . h(http_build_query($editorQuery, '', '&', PHP_QUERY_RFC3986))
            . '">' . splitL('nav.manage_overview') . '</a> ' . splitL('nav.login_notice') . '</p>';
    }
    }
    if ($slug === null && ($languageSettings === null || ($languageSettings['language_selector'] ?? 'off') === 'on')) {
        // Preserve the established free-entry filter/empty value, and add safe
        // published suggestions without loading other content bodies or media.
        $localeOptions = splitLocaleAvailable(array_keys(splitPublishedLocaleCounts(splitContentDatabase(),$site['site_id'],gmdate('Y-m-d\TH:i:s\Z'))),$localization['enabled_locales']);
        echo '<form class="atlas-language-filter" method="get" action="index.php">'
            . ($view === null ? '' : '<input type="hidden" name="ansicht" value="' . h($view) . '">')
            . '<label for="content-language">' . splitL('language.filter') . '</label> '
            . '<input id="content-language" name="sprache" value="' . h($language ?? '') . '" '
            . 'pattern="[a-z]{2}(-[A-Z]{2})?" maxlength="5" list="content-languages"><datalist id="content-languages">';
        foreach ($localeOptions as $locale) echo '<option value="' . h($locale) . '">' . h(splitLocaleLabel($locale)) . '</option>';
        echo '</datalist> <button>' . splitL('language.apply') . '</button> '
            . '<a href="index.php?' . ($view === null ? '' : 'ansicht=' . h($view) . '&amp;') . 'sprache=">' . splitL('language.all') . '</a></form>';
    }
    // Each overview already provides its own hero; never add a second decorative banner.
    $breadcrumb = $themeId === 'heimatatlas' && $view !== null && !$invalidAtlasOverview
        ? splitAtlasOverviewBreadcrumb($view, $languageQuery) : '';
    if ($invalidAtlasOverview) {
        echo '<h1>' . splitL('error.overview') . '</h1><p>' . splitL('error.overview_help') . '</p>';
    } elseif ($view === 'personen') {
        splitRenderPersonDirectory($pages, $language);
    } elseif ($themeId === 'heimatatlas' && $view === 'orte') {
        splitRenderAtlasPlaces($pages, $language);
    } elseif ($themeId === 'heimatatlas' && $view === 'chronik') {
        splitRenderAtlasChronology($pages, $language);
    } elseif ($themeId === 'heimatatlas' && $view === 'themen') {
        splitRenderAtlasTopics($pages, $language);
    } elseif ($themeId === 'heimatatlas' && $view !== null) {
        splitRenderAtlasOverview($view, $pages, $language);
    } elseif (in_array($view, ['orte', 'themen', 'quellen', 'sammlungen'], true)) {
        echo '<h1>' . ($view === 'themen' ? splitL('view.topics_discover') : h(splitWebsiteOverviewLabel($view))) . '</h1>';
        $role = splitPublicOverviewTypes()[$view];
        splitRenderTypeListing(array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === $role)));
    } elseif ($view === 'alle') {
        echo '<h1>' . splitL('view.all') . '</h1>';
        splitRenderTypeListing($pages);
    } elseif (in_array($view, ['beitraege', 'sagen'], true)) {
        echo '<h1>' . h(splitWebsiteOverviewLabel($view)) . '</h1>';
        splitRenderTypeListing(array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'post'
            && splitAtlasIsLore($item, $pages) === ($view === 'sagen'))));
    } elseif ($view === 'chronik') {
        $events = array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'chronology'));
        $early = ($_GET['vorgeschichte'] ?? '') === '1';
        $events = splitChronologyScope($events, $early);
        usort($events, static fn(array $a, array $b): int => splitAtlasEventDateCompare($a, $b, ($_GET['sort'] ?? 'chronology_desc') !== 'chronology'));
        echo '<h1>' . splitL('view.chronology') . '</h1>';
        splitRenderChronologyScope($language, ['sort' => $_GET['sort'] ?? 'chronology_desc'], $early);
        splitRenderTypeListing($events, true);
    } elseif (is_array($page)) {
        // Child-template layout defaults affect rendering only, never the canonical version.
        $page['page_layout'] = splitThemeChildLayout($themeId, $page['role_key'], $page['page_layout']);
        if ($themeId === 'heimatatlas') {
            $breadcrumb = '<nav class="atlas-breadcrumb" aria-label="Brotkrumennavigation">'
                . '<a href="' . splitAtlasHomeHref($languageQuery) . '">Startseite</a> / '
                . splitAtlasBreadcrumb($page, $pages, $languageQuery) . '</nav>';
        }
        $inlineMedia = splitInlineLegacyMedia(splitContentDatabase(), $site['site_id'], $page['body_json'],
            $page['body_format'], $page['public_media']);
        $bibliographyPage = ($page['page_layout']['type'] ?? '') === 'bibliografie';
        $personPortrait = splitPersonPortrait($page);
        $personPortraitId = $personPortrait['media_id'] ?? null;
        $coverId = $themeId === 'heimatatlas' && ($bibliographyPage
            || in_array($page['role_key'], ['post', 'place', 'chronology', 'chapter', 'source', 'person'], true))
            ? ($page['public_media'][0]['media_id'] ?? null) : null;
        $readingImages = $themeId === 'heimatatlas'
            ? splitAtlasSupplementalImages(array_values(array_filter($page['public_media'],
                static fn(array $image): bool => $image['media_id'] !== $personPortraitId)), $inlineMedia, $coverId) : [];
        $hasReadingToc = $themeId === 'heimatatlas' && count(splitAtlasArticleHeadings($page)) >= 2;
        $leftImages = $hasReadingToc ? $readingImages : [];
        $rightImages = $hasReadingToc ? [] : $readingImages;
        $attachmentGroups = splitAtlasAttachmentGroups($page['public_attachments'], $themeId === 'heimatatlas',
            $page['slug'], splitCaptionPublicTracks(splitContentDatabase(), $site['site_id'], $page));
        echo '<article' . ($themeId === 'heimatatlas' ? ' class="atlas-article"' : ($editorialTheme ? ' class="ed-editorial-article"' : ''))
            . ' lang="' . h($page['language']) . '" dir="auto">'
            . ($themeId === 'heimatatlas' ? splitAtlasStartReading($page, $leftImages) . '<header class="atlas-article-header" id="atlas-leseanfang"><p class="atlas-eyebrow">'
                . h(splitAtlasEditorialLabel($page, $pages)) . '</p>' : ($editorialTheme ? splitEditorialArticleHeader($page, $themeId) : ''))
            . '<h1>' . h($page['title']) . '</h1>';
        if ($themeId === 'heimatatlas' && $page['role_key'] === 'chronology' && $page['event_date'] !== '') {
            echo '<p class="atlas-entry-meta">' . h($page['event_date'])
                . (\HybridCms\Chronology\isApproximateDate($page['event_date']) ? ' · Ungefähre Datierung' : '') . '</p>';
        }
        if ($translations !== []) {
            echo '<nav aria-label="' . splitL('language.other') . '" lang="' . h(splitLocaleRequest()['ui']) . '" dir="auto">'
                . '<p>' . splitL('language.other_label') . '</p><ul>';
            foreach ($translations as $translation) {
                echo '<li><a href="index.php?seite=' . rawurlencode($translation['slug']) . '&amp;sprache='
                    . rawurlencode($translation['language']) . '" hreflang="' . h($translation['language'])
                    . '" lang="' . h($translation['language']) . '">' . h($translation['title'])
                    . ' (' . h($translation['language']) . ')</a></li>';
            }
            echo '</ul></nav>';
        }
        $layoutLead = splitContentLayoutLead($page['summary'], $page['page_layout']);
        if ($layoutLead !== '') {
            echo '<p class="lead">' . h($layoutLead) . '</p>';
        }
        if ($themeId === 'heimatatlas') {
            echo splitAtlasArticleJumpLinks($page, $readingImages !== [], $attachmentGroups !== []) . '</header>';
        } elseif ($editorialTheme) {
            echo '</header>';
        }

        if (splitInlineGalleryItems($page['body_json'], $page['body_format'], $inlineMedia) !== []) {
            echo '<p><a href="gallery.php?seite=' . rawurlencode($page['slug']) . '">Bilder dieser Seite ansehen</a></p>';
        }
        if ($themeId === 'heimatatlas') {
            foreach ($inlineMedia as &$inlineItem) {
                $inlineItem['atlas_reading_image'] = true;
            }
            unset($inlineItem);
        }
        $inlineIds = array_fill_keys(array_column($inlineMedia, 'media_id'), true);
        $readingCover = '';
        $portraitBlock = $page['role_key'] === 'person' ? splitRenderPersonPortrait($page) : '';
        if ($themeId === 'heimatatlas' && $bibliographyPage) {
            // Bibliographies are document indexes, not illustrated longreads.
            $coverId = $page['public_media'][0]['media_id'] ?? null;
        }
        if ($themeId === 'heimatatlas' && !$bibliographyPage && in_array($page['role_key'], ['post', 'place', 'chronology', 'chapter', 'source', 'person'], true)) {
            $cover = $page['public_media'][0] ?? null;
            if (is_array($cover) && $cover['media_id'] === $personPortraitId) {
                $coverId = $personPortraitId; // The original appears in the shared portrait frame.
            } elseif (is_array($cover)) {
                $coverId = $cover['media_id'];
                $drawing = ($themeSettings['cover_art'] ?? 'drawing') === 'drawing';
                $readingCover = '<div class="atlas-reading-cover" id="atlas-title-image">'
                    . splitRenderPublicMedia($cover, compactCredit: true, readingImage: true, coverIllustration: true)
                    . ($drawing && !splitPublicMediaAiIllustration($cover) ? '<small class="atlas-cover-note"><span role="img" aria-label="Zeichnungsdarstellung" title="Zeichnungsdarstellung nach dem Original">✎</span> nach Original</small>' : '')
                    . '</div>';
                // Keep an explicitly dated inline original at its editorial position when the cover is a drawing.
                if (!$drawing) {
                    foreach ($inlineMedia as &$inlineItem) {
                        if ($inlineItem['media_id'] === $coverId || $inlineItem['file_id'] === $cover['file_id']) {
                            $inlineItem['atlas_cover_shown'] = true;
                        }
                    }
                    unset($inlineItem);
                }
            } elseif ($page['role_key'] !== 'person') {
                $readingCover = '<div class="atlas-reading-cover atlas-reading-placeholder" id="atlas-title-image">'
                    . splitAtlasCardPlaceholder(null, $page['slug']) . '</div>';
            }
            echo splitAtlasArticleTimeline($page, $pages);
        }
        foreach ($page['public_media'] as $media) {
            if ($media['media_id'] !== $coverId && $media['media_id'] !== $personPortraitId && !isset($inlineIds[$media['media_id']])) {
                if ($themeId === 'heimatatlas') {
                    // Unplaced, rights-cleared images are rendered once in a supplementary rail.
                    continue;
                }
                echo splitRenderPublicMedia($media, readingImage: $themeId === 'heimatatlas')
                    . ($themeId === 'heimatatlas' ? '' : '<p class="media-credit"><a href="bilderbibliothek.php?id='
                    . rawurlencode($media['media_id']) . '&amp;file=' . rawurlencode($media['file_id'])
                     . '">Bilddetails und Quellenangaben</a></p>');
            }
        }
        if ($themeId !== 'heimatatlas') {
            if ($page['public_media'] === []) echo splitWebsiteDefaultImageHtml();
            echo splitRenderPublicFields($page['public_fields']);
        }
        $bodyLayout = $page['page_layout'];
        if ($themeId === 'heimatatlas' && ($bodyLayout['type'] ?? '') === 'uebersicht' && splitAtlasArticleToc($page) !== '') {
            $bodyLayout = null;
        }
        $renderedBody = splitRenderContentLayoutBody($page['body_json'], $page['body_format'], $bodyLayout, $inlineMedia);
        $readingCover = $portraitBlock . $readingCover;
        if ($readingCover !== '') {
            // Place the cover alongside the first real paragraph, without disturbing explicit inline media.
            if (preg_match('/<p(?:\s[^>]*)?>/i', $renderedBody, $paragraph, PREG_OFFSET_CAPTURE) === 1) {
                $offset = $paragraph[0][1];
                $renderedBody = substr_replace($renderedBody, $readingCover, $offset, 0);
            } else {
                $renderedBody = $readingCover . $renderedBody;
            }
        }
        $remainingAttachments = [];
        $mediaSectionId = 'medienwiedergabe';
        foreach ($attachmentGroups as $anchor => $players) {
            if ($anchor !== '' && preg_match('/<h[1-6] id="' . preg_quote($anchor, '/') . '">.*?<\/h[1-6]>/s',
                $renderedBody, $match, PREG_OFFSET_CAPTURE) === 1) {
                $headingEnd = $match[0][1] + strlen($match[0][0]);
                $nextHeading = preg_match('/<h[1-6](?:\s|>)/', $renderedBody, $next, PREG_OFFSET_CAPTURE, $headingEnd)
                    === 1 ? $next[0][1] : strlen($renderedBody);
                $section = '<section class="atlas-article-media atlas-inline-player"' . ($mediaSectionId !== ''
                    ? ' id="' . $mediaSectionId . '"' : '') . ' aria-label="Medien zu diesem Abschnitt">'
                    . implode('', $players) . '</section>';
                $mediaSectionId = '';
                $renderedBody = substr_replace($renderedBody, $section, $nextHeading, 0);
            } else {
                array_push($remainingAttachments, ...$players);
            }
        }
        echo $themeId === 'heimatatlas' ? '<div class="atlas-article-flow">' . $renderedBody . '</div>' : $renderedBody;
        if ($themeId !== 'heimatatlas' && $remainingAttachments !== []) {
            echo '<section class="atlas-article-media"' . ($mediaSectionId !== '' ? ' id="' . $mediaSectionId . '"' : '')
                . '><h2>Audio, Video und Dokumente</h2>' . implode('', $remainingAttachments) . '</section>';
        }

        try {
            $workshopCatalog = splitWorkshopCatalog();
            if ($workshopCatalog !== null && $page['slug'] === $workshopCatalog['page_slug']
                && splitWorkshopInboxEnabled(splitWorkshopInbox(false), $site['site_id'])) {
                echo '<p><a href="workshop.php">Aufgaben der Themenwerkstatt ansehen</a></p>';
            }
        } catch (SplitRuntimeException | PDOException | JsonException $error) {
            error_log('Workshop link unavailable: ' . $error->getMessage());
        }
        if ($themeId === 'heimatatlas') {
            echo '</div>' . splitAtlasArticleContext($page, $pages, $rightImages, $remainingAttachments, $mediaSectionId) . '</div>';
        } else {
            echo splitRenderPublicEvidence($page['public_evidence']);
        }
        if ($page['role_key'] === 'topic') {
            $members = array_values(array_filter($pages, static fn(array $item): bool =>
                $item['content_id'] !== $page['content_id']
                && in_array($page['content_id'], $item['topic_ids'], true)));
            if ($themeId === 'heimatatlas') {
                splitRenderAtlasTopicMembers($page, $members, $pages, $languageQuery);
            } else {
                echo '<section><h2>Inhalte zu diesem Thema</h2>';
                splitRenderTypeListing($members);
                echo '</section>';
            }
        } elseif ($themeId === 'heimatatlas') {
            splitRenderAtlasRelated($page, $pages, $languageQuery);
        }
        echo splitRenderChildArticleNavigation($page,$pages);
        echo '</article>';
    } elseif (is_string($slug)) {
        echo '<h1>' . splitL('error.not_found') . '</h1><p>' . splitL('error.unpublished') . '</p>';
        echo '<p><a href="index.php">Zur Startseite</a></p>';
    } elseif ($themeId === 'heimatatlas') {
        splitRenderAtlasHome($site, $pages, $languageQuery);
    } elseif ($editorialTheme) {
        splitRenderEditorialHome($themeId, $site, $pages, $themeSettings);
    } elseif ($language === null && ($websiteElements = splitWebsiteElementsPublic()) !== null && $websiteElements['home_enabled']) {
        echo '<h1>' . h($site['site_name']) . '</h1>';
        $cardCount = 0;
        foreach ([
            ['home_cards', 'home_heading', 'Hauptthemen'],
            ['archive_cards', 'archive_heading', 'Weitere Sammlungen'],
        ] as [$field, $heading, $fallback]) {
            $cards = $websiteElements[$field];
            if ($cards === []) {
                continue;
            }
            $cardCount += count($cards);
            echo '<section><h2>' . h($websiteElements[$heading] !== '' ? $websiteElements[$heading] : $fallback)
                . '</h2><ul class="content-list">';
            foreach ($cards as $card) {
                echo '<li><article lang="' . h($site['language']) . '" dir="auto">';
                if (is_array($card['media'])) {
                    echo splitRenderPublicMedia($card['media']);
                } else { echo splitWebsiteDefaultImageHtml(); }
                echo '<h3><a href="' . h($card['href']) . '">' . h($card['label']) . '</a></h3>';
                if (is_string($card['summary']) && $card['summary'] !== '') {
                    echo '<p>' . h($card['summary']) . '</p>';
                }
                echo '</article></li>';
            }
            echo '</ul></section>';
        }
        if ($cardCount === 0) {
            echo '<p>Es sind keine Startseitenkarten mit veröffentlichten Inhalten verfügbar.</p>';
        }
    } elseif ($pages === []) {
        echo '<h1>' . h($site['site_name']) . '</h1>'
            . '<p>' . splitL('content.none') . '</p>';
    } else {
        echo '<h1>' . h($site['site_name']) . '</h1><ul class="content-list">';
        foreach ($pages as $item) {
            echo '<li><article lang="' . h($item['language']) . '" dir="auto">'
                . ($item['public_media'] === [] ? splitWebsiteDefaultImageHtml() : '') . '<h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">'
                . h($item['title']) . '</a></h2>';
            if (is_string($item['summary']) && $item['summary'] !== '') {
                echo '<p>' . h($item['summary']) . '</p>';
            }
            echo '</article></li>';
        }
        echo '</ul>';
    }
    $atlasFooterExtras = [];
    $footerLinks = $themeId === 'heimatatlas' ? (splitWebsiteElementsPublic()['footer_links'] ?? []) : [];
    $footerHrefs = array_column($footerLinks, 'href');
    try {
        if (splitContactPublicLinkAvailable($site['site_id'])) {
            if ($themeId !== 'heimatatlas') {
                echo '<p><a href="contact.php">Kontakt</a></p>';
            } elseif (!in_array('contact.php', $footerHrefs, true)) {
                $atlasFooterExtras[] = '<a href="contact.php">Kontakt</a>';
            }
        }
    } catch (SplitRuntimeException | PDOException $error) {
        error_log('Contact link unavailable: ' . $error->getMessage());
    }
    if ($themeId === 'heimatatlas' && $view !== null) {
        echo '<p class="atlas-editor-link"><a href="admin-content.php?'
            . h(http_build_query(['typ' => splitPublicOverviewTypes()[$view], 'sprache' => $language ?? ''], '', '&', PHP_QUERY_RFC3986))
            . '">Übersicht bearbeiten</a> <small>(Redaktion)</small></p>';
    }
    if ($themeId === 'heimatatlas' && splitPublicCalculatorAvailable() && !in_array('calculator.php', $footerHrefs, true)) {
        $atlasFooterExtras[] = '<a href="calculator.php">Rechner und Tabellen</a>';
    }
    $extraNav = $atlasFooterExtras === [] ? '' : '<nav aria-label="Weitere Angebote">' . implode('', $atlasFooterExtras) . '</nav>';
    splitHtmlEnd($extraNav . splitPluginSlot($plugins, 'public.footer.note'), breadcrumb: $breadcrumb);
    splitRecordPageHit($site['site_id'], (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
        (int) (http_response_code() ?: 200), $page, $themePreview !== null);
    splitPublicHtmlCacheFinish($publicHtmlCache, $page, $themePreview !== null);
} catch (Throwable $error) {
    splitHttpError($error);
}

function splitAtlasPreferredLanguage(array $pages, string $siteLanguage, string $acceptLanguage): ?string
{
    return splitLocalePreferred(array_column($pages,'language'),$siteLanguage,$acceptLanguage,legacy:true);
}

function splitAtlasHomeHref(string $languageQuery): string
{
    return 'index.php' . ($languageQuery === '' ? '' : '?' . substr($languageQuery, strlen('&amp;')));
}

function splitAtlasOverviewBreadcrumb(string $view, string $languageQuery): string
{
    return '<nav class="atlas-breadcrumb atlas-overview-breadcrumb" aria-label="Brotkrumennavigation"><a href="'
        . splitAtlasHomeHref($languageQuery) . '">Startseite</a> / <span aria-current="page">'
        . h(splitWebsiteOverviewLabel($view, true)) . '</span></nav>';
}

function splitAtlasBreadcrumb(array $page, array $pages = [], string $languageQuery = ''): string
{
    $views = ['place'=>'orte','chronology'=>'chronik','topic'=>'themen','post'=>'beitraege',
        'person'=>'personen','source'=>'quellen','collection'=>'sammlungen'];
    $view = splitAtlasIsLore($page, $pages) ? 'sagen' : ($views[$page['role_key']] ?? 'alle');
    return '<a href="index.php?ansicht=' . $view . $languageQuery . '">' . h(splitWebsiteOverviewLabel($view, true))
        . '</a> / <span aria-current="page">' . h($page['title']) . '</span>';
}

function splitAtlasOverviewParametersValid(string $view, array $pages): bool
{
    $query = $_GET['q'] ?? '';
    $sort = $_GET['sort'] ?? ($view === 'chronik' ? 'chronology_desc' : ($view === 'orte' ? 'relevance' : 'recent'));
    $topic = $_GET['thema'] ?? '';
    $year = $_GET['jahr'] ?? '';
    $page = $_GET['page'] ?? '1';
    $type = $_GET['typ'] ?? '';
    $topics = array_column(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'topic'), 'content_id');
    return is_string($query) && strlen($query) <= 128 && mb_check_encoding($query, 'UTF-8')
        && is_string($sort) && in_array($sort, $view === 'chronik'
            ? ['recent', 'oldest', 'title', 'chronology', 'chronology_desc']
            : ($view === 'orte' ? ['recent', 'oldest', 'title', 'relevance'] : ['recent', 'oldest', 'title']), true)
        && splitAtlasYearParameter($year) && ($view === 'chronik' || $year === '') && splitAtlasPageParameter($page)
        && is_string($topic) && ($topic === '' || ($view !== 'themen' && in_array($topic, $topics, true)))
        && ($view !== 'alle' || (is_string($type) && ($type === ''
            || in_array($type, array_column($pages, 'role_key'), true))))
        && ($view !== 'chronik' || splitAtlasChronologyParametersValid())
        && ($view !== 'orte' || (splitAtlasPlacesCategoriesValid($pages, $_GET['kategorie'] ?? [])
            && is_string($_GET['darstellung'] ?? 'karte')
            && in_array($_GET['darstellung'] ?? 'karte', ['karte', 'liste'], true)))
        && ($view === 'orte' || !array_key_exists('darstellung', $_GET)
            || ($view === 'quellen' && is_string($_GET['darstellung']) && $_GET['darstellung'] === 'nachweise'))
        && ($view !== 'quellen' || !array_key_exists('beziehung', $_GET)
            || (is_string($_GET['beziehung'])
                && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $_GET['beziehung']) === 1));
}

function splitRenderAtlasOverview(string $view, array $pages, ?string $language): void
{
    if ($view === 'quellen' && ($_GET['darstellung'] ?? '') === 'nachweise') {
        splitRenderAtlasSourceReferences($pages, $language);
        return;
    }
    if ($view === 'quellen') {
        splitRenderAtlasSourcesLanding($pages, $language);
        return;
    }
    $settings = splitThemeEffectiveSettings('heimatatlas');
    $ownerPostLabel = splitWebsiteOverviewLabel('beitraege', fallback: '');
    $storyContext = splitAtlasStoryContext($pages, $ownerPostLabel);
    $postLabel = splitWebsiteOverviewLabel('beitraege', fallback: $storyContext ? 'Historische Geschichten' : null);
    $views = [
        'orte' => ['place', $settings['places_title'] ?? 'Orte entdecken', 'Orte und Bauwerke mit Geschichte entdecken.'],
        'chronik' => ['chronology', 'Zeitreise', 'Ereignisse und Überlieferungen der Region in zeitlicher Folge erkunden.'],
        'themen' => ['topic', 'Themen entdecken', 'Geschichte und Orte thematisch erschließen.'],
        'beitraege' => ['post', $storyContext ? 'Beiträge und Erzählungen' : $postLabel,
            $storyContext ? 'Historische Beiträge, Familiengeschichten, Kultur und Lebenswege – mit Quellen und klarer Einordnung.'
                : 'Veröffentlichte Beiträge zu den Themen dieser Website – mit Quellen und weiterführenden Inhalten.'],
        'sagen' => ['post', 'Sagen und Märchen', 'Literarische und mündliche Überlieferung – getrennt von historisch belegten Ereignissen.'], 
        'quellen' => ['source', 'Quellen und Belege', 'Veröffentlichte Quellen und Belege entdecken.'],
        'sammlungen' => ['collection', 'Sammlungen', 'Zusammengehörige veröffentlichte Inhalte entdecken.'],
        'alle' => [null, 'Alle Inhalte', 'Alle veröffentlichten Inhalte dieser Website entdecken.'],
    ];
    [$role, $heading, $intro] = $views[$view];
    $query = $_GET['q'] ?? '';
    $sort = $_GET['sort'] ?? ($view === 'chronik' ? 'chronology_desc' : 'recent');
    $topic = $_GET['thema'] ?? '';
    $year = $_GET['jahr'] ?? '';
    $requestedPage = (int) ($_GET['page'] ?? '1');
    $catalog = in_array($view, ['alle', 'sammlungen'], true);
    $stories = in_array($view, ['beitraege', 'sagen'], true);
    $type = $view === 'alle' ? ($_GET['typ'] ?? '') : '';
    $topics = [];
    $types = [];
    foreach ($pages as $item) {
        if ($item['role_key'] === 'topic') {
            $topics[$item['content_id']] = $item['title'];
        }
        if ($view === 'alle') {
            $types[$item['role_key']] = splitContentTypeLabel($item['role_key']);
        }
    }
    asort($types, SORT_NATURAL | SORT_FLAG_CASE);
    $query = trim($query);
    $items = array_values(array_filter($pages, static function (array $item) use ($role, $query, $topic, $year, $type, $stories, $view, $pages): bool {
        if (($stories && splitAtlasIsLore($item, $pages) !== ($view === 'sagen')) || ($role !== null && $item['role_key'] !== $role)
            || ($type !== '' && $item['role_key'] !== $type)
            || ($topic !== '' && !in_array($topic, $item['topic_ids'], true))
            || ($year !== '' && !\HybridCms\Chronology\eventDateIncludesYear($item['event_date'], (int) $year))) {
            return false;
        }
        return $query === '' || mb_stripos($item['title'] . ' ' . ($item['summary'] ?? ''), $query, 0, 'UTF-8') !== false;
    }));
    if ($sort === 'title') {
        usort($items, static fn(array $a, array $b): int =>
            strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'))
            ?: strcmp($a['content_id'], $b['content_id']));
    } elseif (in_array($sort, ['chronology', 'chronology_desc'], true)) {
        usort($items, static fn(array $a, array $b): int =>
            splitAtlasEventDateCompare($a, $b, $sort === 'chronology_desc'));
    } elseif ($sort === 'oldest') {
        $items = array_reverse($items);
    }
    $languageQuery = $language === null
        ? (array_key_exists('sprache', $_GET) ? '&sprache=' : '')
        : '&sprache=' . rawurlencode($language);
    echo '<section class="atlas-listing' . ($catalog ? ' atlas-catalog atlas-catalog-' . h($view) : '')
        . ($stories ? ' atlas-stories' : '') . '">';
    if ($catalog || $stories) {
        echo '<header class="atlas-catalog-hero">';
    }
    echo '<p class="atlas-eyebrow">' . ($stories ? ($view === 'sagen' ? 'Überlieferung und Literatur' : ($storyContext ? 'Geschichten aus der Region' : 'Beiträge entdecken'))
            : ($view === 'sammlungen' ? 'Geschichte bewahren' : 'Geschichte entdecken'))
        . '</p><h1>' . h($heading) . '</h1><p class="atlas-listing-intro">' . h($intro) . '</p>';
    if ($stories) {
        echo '<nav class="atlas-lane-switch" aria-label="Inhaltsarten"><a href="' . h('index.php?ansicht=beitraege' . $languageQuery)
            . '"' . ($view === 'beitraege' ? ' aria-current="page"' : '') . '>' . h($postLabel) . '</a>'
            . (($view === 'sagen' || splitAtlasLoreNavigationAvailable($pages)) ? '<a href="'
            . h('index.php?ansicht=sagen' . $languageQuery) . '"' . ($view === 'sagen' ? ' aria-current="page"' : '')
            . '>Sagen und Märchen</a>' : '') . '</nav>';
        if ($view === 'sagen') { echo '<p><a href="' . h('index.php?ansicht=chronik&art=legend' . $languageQuery) . '">Dokumentierte Sagenüberlieferung im Quellenarchiv</a></p>'; }
        echo '<p class="atlas-stories-count">' . count($items)
            . (count($items) === 1 ? ' veröffentlichter Beitrag' : ' veröffentlichte Beiträge') . '</p>';
    }
    if ($catalog || $stories) {
        echo '</header>';
    }
    echo '<form class="atlas-listing-filter" method="get" action="index.php"><input type="hidden" name="ansicht" value="'
        . h($view) . '">';
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    if ($stories && $topic !== '') {
        echo '<input type="hidden" name="thema" value="' . h($topic) . '">';
    }
    echo '<label>' . ($stories ? '<span class="atlas-sr-only">Beiträge durchsuchen</span>' : 'Durchsuchen')
        . ' <input' . ($catalog || $stories ? ' type="search"' : '') . ' name="q" maxlength="128"'
        . ($stories ? ' placeholder="Beiträge durchsuchen"' : '') . ' value="' . h($query) . '"></label>'
        . '<label>' . ($stories ? '<span class="atlas-sr-only">Sortieren</span>' : 'Sortieren') . ' <select name="sort">';
    $sorts = ['recent' => 'Neueste zuerst', 'oldest' => 'Älteste zuerst', 'title' => 'Titel A–Z'];
    if ($view === 'chronik') {
        $sorts = ['chronology_desc' => 'Ereignisdatum: neueste zuerst', 'chronology' => 'Ereignisdatum: älteste zuerst'] + $sorts;
    }
    foreach ($sorts as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($sort === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label>';
    if ($view === 'alle' && $types !== []) {
        echo '<label>Inhaltstyp <select name="typ"><option value="">Alle Inhaltstypen</option>';
        foreach ($types as $key => $label) {
            echo '<option value="' . h($key) . '"' . ($type === $key ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        echo '</select></label>';
    }
    if ($view !== 'themen' && !$stories && $topics !== []) {
        echo '<label>Thema <select name="thema"><option value="">Alle Themen</option>';
        foreach ($topics as $id => $label) {
            echo '<option value="' . h($id) . '"' . ($topic === $id ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        echo '</select></label>';
    }
    if ($view === 'chronik') {
        echo '<label>Historisches Jahr <input name="jahr" inputmode="numeric" pattern="[1-9][0-9]{0,3}"'
            . ' maxlength="4" placeholder="z. B. 1900" value="' . h($year) . '"></label>';
    }
    echo '<button>Filtern</button>';
    if (($catalog || $stories) && ($query !== '' || $type !== '' || $topic !== '' || $sort !== 'recent')) {
        echo '<a class="atlas-catalog-reset" href="'
            . h(splitAtlasOverviewHref($view, $language, '', 'recent', '', '', 1)) . '">Filter zurücksetzen</a>';
    }
    echo '</form>';
    if ($stories && $topics !== []) {
        echo '<nav class="atlas-stories-topics" aria-label="Beiträge nach Thema filtern"><a href="'
            . h(splitAtlasOverviewHref($view, $language, $query, $sort, '', '', 1)) . '"'
            . ($topic === '' ? ' aria-current="true"' : '') . '>Alle Themen</a>';
        $topicIndex = 0;
        $moreOpen = $topic !== '' && !array_key_exists($topic, array_slice($topics, 0, 6, true));
        foreach ($topics as $id => $label) {
            if ($topicIndex++ === 6) {
                echo '<details' . ($moreOpen ? ' open' : '') . '><summary>Weitere Themen</summary><div>';
            }
            echo '<a href="' . h(splitAtlasOverviewHref($view, $language, $query, $sort, $id, '', 1)) . '"'
                . ($topic === $id ? ' aria-current="true"' : '') . '>' . h($label) . '</a>';
        }
        if ($topicIndex > 6) {
            echo '</div></details>';
        }
        echo '</nav>';
    }
    if ($catalog) {
        $otherView = $view === 'alle' ? 'sammlungen' : 'alle';
        echo '<div class="atlas-catalog-results-heading"><p class="atlas-listing-count">' . count($items) . ' '
            . (count($items) === 1 ? 'Eintrag' : 'Einträge') . '</p><nav aria-label="Weitere Übersichten">'
            . '<a href="' . h('index.php?ansicht=' . $otherView . $languageQuery) . '">'
            . ($view === 'alle' ? 'Sammlungen' : 'Alle Inhalte') . '</a>'
            . '<a href="' . h('index.php?ansicht=themen' . $languageQuery) . '">Themen entdecken</a></nav></div>';
    } elseif (!$stories) {
        echo '<p class="atlas-listing-count">' . count($items) . ' '
        . (count($items) === 1 ? 'Eintrag' : 'Einträge') . '</p>';
    }
    if ($items === []) {
        echo '<p>Keine passenden veröffentlichten Inhalte vorhanden.';
        if ($catalog || $stories) {
            echo ' <a href="' . h(splitAtlasOverviewHref($view, $language, '', 'recent', '', '', 1))
                . '">Alle anzeigen</a>';
        }
        echo '</p></section>';
        return;
    }
    $pageSize = $stories ? 7 : 24;
    $lastPage = (int) ceil(count($items) / $pageSize);
    if ($requestedPage > $lastPage) {
        echo '<p>Diese Ergebnisseite ist nicht verfügbar. <a href="'
            . h(splitAtlasOverviewHref($view, $language, $query, $sort, $topic, $year, 1, $type)) . '">Zur ersten Seite</a></p></section>';
        return;
    }
    echo '<ul class="content-list atlas-listing-results' . ($view === 'chronik' ? ' atlas-chronology' : '') . '">';
    foreach (array_slice($items, ($requestedPage - 1) * $pageSize, $pageSize) as $index => $item) {
        $featuredStory = $stories && $index === 0;
        echo '<li><article' . ($featuredStory ? ' class="atlas-stories-feature"' : '')
            . ' lang="' . h($item['language']) . '" dir="auto">';
        if (isset($item['public_media'][0])) {
            echo splitRenderPublicMedia($item['public_media'][0], compactCredit: $catalog || $stories,
                hoverCredit: $featuredStory, previewHref: splitAtlasLinkHref('index.php?seite=' . rawurlencode($item['slug']), $languageQuery));
        } else {
            echo splitAtlasCardPlaceholder(splitAtlasLinkHref('index.php?seite=' . rawurlencode($item['slug']), $languageQuery));
        }
        echo '<div>';
        if ($view === 'alle' || $stories) {
            echo '<p class="atlas-entry-meta">' . h(splitAtlasEditorialLabel($item, $pages)) . '</p>';
        }
        if ($view === 'chronik') {
            echo '<p class="atlas-entry-meta">' . h($item['event_date'] === '' ? splitLocaleText('content.no_date') : $item['event_date']) . '</p>';
        }
        if ($stories && is_string($item['published_at'])
            && preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T/', $item['published_at'], $date) === 1
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            echo '<time class="atlas-stories-date" datetime="' . h($date[1] . '-' . $date[2] . '-' . $date[3])
                . '">Veröffentlicht: ' . h($date[3] . '.' . $date[2] . '.' . $date[1]) . '</time>';
        }
        $itemUrl = 'index.php?seite=' . rawurlencode($item['slug']) . (($catalog || $stories) ? $languageQuery : '');
        echo '<h2><a href="' . h($itemUrl) . '">' . h($item['title'])
            . '<span aria-hidden="true" class="atlas-card-arrow"> →</span></a></h2>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p' . ($stories ? ' class="atlas-story-summary"' : '') . '>' . h($item['summary']) . '</p>';
        }
        if ($item['public_evidence'] !== []) {
            echo '<p class="atlas-entry-meta">' . count($item['public_evidence']) . ' Quellenbezüge</p>';
        }
        if ($stories) {
            $storyTopics = array_values(array_filter(array_unique($item['topic_ids']),
                static fn(string $id): bool => isset($topics[$id])));
            if ($storyTopics !== []) {
                echo '<div class="atlas-stories-tags">';
                foreach ($storyTopics as $topicIndex => $id) {
                    if (!$featuredStory && $topicIndex === 1) {
                        echo '<details class="atlas-stories-more-tags"><summary>+'
                            . (count($storyTopics) - 1) . (count($storyTopics) === 2 ? ' Thema' : ' Themen')
                            . '</summary><div>';
                    }
                    echo '<a href="' . h(splitAtlasOverviewHref($view, $language, $query, $sort, $id, '', 1))
                        . '">' . h($topics[$id]) . '</a>';
                }
                if (!$featuredStory && count($storyTopics) > 1) {
                    echo '</div></details>';
                }
                echo '</div>';
            }
        }
        echo '</div></article></li>';
    }
    echo '</ul>';
    if ($lastPage > 1) {
        echo '<nav class="atlas-pagination" aria-label="Ergebnisseiten">';
        if ($requestedPage > 1) {
            echo '<a href="' . h(splitAtlasOverviewHref($view, $language, $query, $sort, $topic, $year, $requestedPage - 1, $type))
                . '">← Zurück</a>';
        }
        if ($stories) {
            echo '<span class="atlas-sr-only">Seite ' . $requestedPage . ' von ' . $lastPage . '</span>';
            $pageNumbers = array_unique([1, $lastPage, ...range(max(1, $requestedPage - 2), min($lastPage, $requestedPage + 2))]);
            sort($pageNumbers);
            $previous = 0;
            foreach ($pageNumbers as $number) {
                if ($previous !== 0 && $number > $previous + 1) {
                    echo '<span aria-hidden="true">…</span>';
                }
                if ($number === $requestedPage) {
                    echo '<span class="atlas-stories-current-page" aria-current="page">' . $number . '</span>';
                } else {
                    echo '<a href="' . h(splitAtlasOverviewHref($view, $language, $query, $sort, $topic, $year, $number))
                        . '" aria-label="Seite ' . $number . '">' . $number . '</a>';
                }
                $previous = $number;
            }
        } else {
            echo '<span>Seite ' . $requestedPage . ' von ' . $lastPage . '</span>';
        }
        if ($requestedPage < $lastPage) {
            echo '<a href="' . h(splitAtlasOverviewHref($view, $language, $query, $sort, $topic, $year, $requestedPage + 1, $type))
                . '">Weiter →</a>';
        }
        echo '</nav>';
    }
    echo '</section>';
}

function splitRenderAtlasIllustration(string $value, array $pages, ?string $href = null, bool $compactCredit = false): string
{
    if ($value === '' || $value === 'none') {
        return '';
    }
    if (str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:')) {
        $url = splitThemeAssetUrl($value);
        if ($url === null) { return ''; }
        $img = '<img src="' . h($url) . '" alt="" loading="lazy">';
        if ($href !== null) {
            $img = '<a class="atlas-preview-image-link" href="' . h($href) . '" aria-label="Themenbereich öffnen">' . $img . '</a>';
        }
        return '<figure>' . $img . '<figcaption>Illustration</figcaption></figure>';
    }
    foreach ($pages as $page) {
        foreach ($page['public_media'] as $image) {
            if ($image['media_id'] === $value) {
                return splitRenderPublicMedia($image, compactCredit: $compactCredit, previewHref: $href);
            }
        }
    }
    error_log('Konfigurierte Theme-Illustration ist nicht öffentlich verfügbar.');
    return '';
}

function splitAtlasHeroCredit(string $value, array $pages): string
{
    if (str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:')) {
        return 'Illustration · Gestaltungsvorlage';
    }
    foreach ($pages as $page) {
        foreach ($page['public_media'] as $image) {
            if ($image['media_id'] === $value) {
                return implode(' · ', array_filter([$image['title'], $image['creator'], $image['license']],
                    static fn(mixed $part): bool => is_string($part) && $part !== ''));
            }
        }
    }
    return '';
}

/** Configured site placeholder artwork is decorative, never a historical source.
 * Choose a stable variation for each URL/content key, not an unrelated photo. */
function splitAtlasPlaceholderArt(?string $key = null): ?string
{
    $default = splitWebsiteDefaultImageUrl();
    if ($default !== null) return '<img class="atlas-placeholder-art" src="' . h($default) . '" alt="" loading="lazy" decoding="async">';
    static $urls = null;
    if ($urls === null) {
        $urls = [];
        $settings = splitThemeEffectiveSettings('heimatatlas');
        foreach (['placeholder_1', 'placeholder_2', 'placeholder_3'] as $name) {
            $value = $settings[$name] ?? '';
            if (is_string($value) && (str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:'))) {
                $url = splitThemeAssetUrl($value);
                if ($url !== null) $urls[] = $url;
            }
        }
        $urls = array_values(array_unique($urls));
    }
    if ($urls === []) return null;
    $index = hexdec(substr(hash('sha256', $key ?? 'atlas-placeholder'), 0, 6)) % count($urls);
    return '<img class="atlas-placeholder-art" src="' . h($urls[$index]) . '" alt="" loading="lazy" decoding="async">';
}

function splitAtlasCardPlaceholder(?string $href = null, ?string $key = null): string
{
    if ($key === null && $href !== null) {
        $query = parse_url(html_entity_decode($href, ENT_QUOTES, 'UTF-8'), PHP_URL_QUERY);
        parse_str(is_string($query) ? $query : '', $params);
        $key = is_string($params['seite'] ?? null) ? $params['seite'] : $href;
    }
    $art = splitAtlasPlaceholderArt($key) ?? '<svg viewBox="0 0 160 85" aria-hidden="true" focusable="false">'
        . '<path d="M8 67Q29 50 52 66T92 65T152 67M12 72h136" fill="none" stroke="currentColor" stroke-width="1.4"/>'
        . '<path d="M29 61V38l19-15 19 15v23M38 61V47h10v14M93 61V33h19v28M89 33l14-20 13 20M100 48h7v13" '
        . 'fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>'
        . '<path d="M74 61V35m0 1c-10-12-19 0-12 9l12 5 11-6c8-11-3-21-11-8m59 25V42m0 1c-11-10-16 0-9 7l9 2 9-5c7-8-2-15-9-4" '
        . 'fill="none" stroke="currentColor" stroke-width="1.2"/></svg>';
    if ($href !== null) {
        $art = '<a class="atlas-preview-image-link" href="' . h($href) . '" aria-label="Zum Beitrag">' . $art . '</a>';
    }
    return '<figure class="atlas-card-placeholder">' . $art
        . '<figcaption>Illustration · kein historisches Bild hinterlegt' . splitWebsiteDefaultImageCredit() . '</figcaption></figure>';
}

function splitAtlasLinkHref(string $href, string $languageQuery): string
{
    return $href . str_replace('&amp;', '&', $languageQuery);
}

function splitAtlasRecentEdited(array $pages): array
{
    $recent = array_values(array_filter($pages, static fn(array $page): bool => $page['role_key'] === 'post'));
    usort($recent, static fn(array $a, array $b): int => strcmp((string) ($b['modified_at'] ?? $b['published_at'] ?? ''),
        (string) ($a['modified_at'] ?? $a['published_at'] ?? ''))
        ?: strcmp($a['content_id'], $b['content_id']));
    return array_slice($recent, 0, 3);
}

function splitAtlasRelatedPages(array $page, array $pages): array
{
    $database = splitContentDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $query = $database->prepare("SELECT from_content_id, to_content_id FROM content_relations WHERE site_id = :site "
        . "AND relation_type IN ('relatedTo', 'cites') AND (from_content_id = :from OR to_content_id = :to) "
        . "ORDER BY sort_order, relation_id");
    $query->execute(['site' => $siteId, 'from' => $page['content_id'], 'to' => $page['content_id']]);
    $ids = [];
    foreach ($query->fetchAll() as $relation) {
        $id = $relation['from_content_id'] === $page['content_id'] ? $relation['to_content_id'] : $relation['from_content_id'];
        $ids[$id] = true;
    }
    preg_match_all('~index\\.php\\?seite=([a-z0-9-]+)~', splitPlainBody($page['body_json'], 200000), $matches);
    $links = array_fill_keys($matches[1], true);
    $linked = [];
    foreach ($pages as $item) {
        if ($item['content_id'] !== $page['content_id'] && (isset($ids[$item['content_id']]) || isset($links[$item['slug']]))) {
            $linked[$item['content_id']] = $item;
        }
    }
    return $linked;
}

function splitRenderAtlasRelated(array $page, array $pages, string $languageQuery = ''): void
{
    $linked = splitAtlasRelatedPages($page, $pages);
    $topics = array_values(array_filter($pages, static fn(array $item): bool =>
        $item['role_key'] === 'topic' && in_array($item['content_id'], $page['topic_ids'], true)));
    if ($topics !== []) {
        echo '<section class="atlas-related"><h2>Zugeordnete Themen</h2><ul class="atlas-related-links">';
        foreach ($topics as $topic) {
            echo '<li><a href="index.php?seite=' . rawurlencode($topic['slug']) . $languageQuery . '">' . h($topic['title']) . '</a></li>';
        }
        echo '</ul></section>';
    }
    $evidenceIds = array_fill_keys(array_column($page['public_evidence'], 'source_content_id'), true);
    $places = array_values(array_filter($linked, static fn(array $item): bool => $item['role_key'] === 'place'));
    $sources = array_values(array_filter($linked, static fn(array $item): bool => $item['role_key'] === 'source' && !isset($evidenceIds[$item['content_id']])));
    $loreEvents = array_values(array_filter($linked, static fn(array $item): bool => $item['role_key'] === 'chronology' && splitAtlasIsLore($item)));
    if ($places !== [] || $sources !== [] || $loreEvents !== []) {
        echo '<section class="atlas-linked-groups" aria-label="Verknüpfte Orte, Quellen und Überlieferungen">';
        foreach ([['Orte in diesem Inhalt', $places], ['Verknüpfte Quellen', $sources], ['Überlieferte Ereignisse', $loreEvents]] as [$label, $items]) {
            if ($items === []) { continue; }
            echo '<div><h2>' . $label . '</h2><ul>';
            splitAtlasRelatedList(array_slice($items, 0, 4), $languageQuery);
            echo '</ul>';
            splitAtlasMoreRelations(array_slice($items, 4), $languageQuery);
            echo '</div>';
        }
        echo '</section>';
    }
    $chronology = array_values(array_filter($linked, static fn(array $item): bool =>
        $item['role_key'] === 'chronology' && !splitAtlasIsLore($item)));
    if ($chronology !== []) {
        usort($chronology, 'splitAtlasEventDateCompare');
        echo '<section class="atlas-related"><h2>Verknüpfte Zeitreise</h2><ol class="atlas-related-timeline">';
        foreach (array_slice($chronology, 0, 4) as $item) {
            echo '<li><a href="index.php?seite=' . rawurlencode($item['slug']) . $languageQuery . '"><strong>'
                . h($item['event_date'] === '' ? 'Ohne Datierung' : splitAtlasChronologyDate($item['event_date'])) . '</strong><span>' . h($item['title'])
                . '</span><small>' . h(splitAtlasEditorialLabel($item)) . '</small></a></li>';
        }
        echo '</ol>';
        splitAtlasMoreRelations(array_slice($chronology, 4), $languageQuery);
        echo '</section>';
    }
    $related = array_filter($linked, static fn(array $item): bool => !in_array($item['role_key'], ['place','source','chronology','topic'], true));
    $label = 'Weiterführende Beiträge';
    if ($related === []) {
        // Only a limited same-type fallback, and never mix historical biographies with legends.
        $related = array_values(array_filter($pages, static fn(array $item): bool =>
            $item['content_id'] !== $page['content_id'] && !isset($linked[$item['content_id']])
            && $item['role_key'] === $page['role_key'] && $item['role_key'] === 'post'
            && array_intersect($page['topic_ids'], $item['topic_ids']) !== []
            && splitAtlasIsLore($item, $pages) === splitAtlasIsLore($page, $pages)));
        usort($related, static fn(array $a, array $b): int => count(array_intersect($page['topic_ids'], $b['topic_ids']))
            <=> count(array_intersect($page['topic_ids'], $a['topic_ids'])));
        $related = array_slice($related, 0, 3);
        $label = splitAtlasIsHistoricalStory($page) || splitAtlasStoryContext($pages, splitWebsiteOverviewLabel('beitraege', fallback: ''))
            ? 'Weitere Geschichten zum Thema' : 'Weitere Beiträge zum Thema';
    }
    if ($related === []) { return; }
    echo '<section class="atlas-related"><h2>' . h($label) . '</h2><ul class="atlas-related-grid">';
    foreach (array_slice($related, 0, 6) as $item) {
        $url = 'index.php?seite=' . rawurlencode($item['slug']) . $languageQuery;
        echo '<li><article class="atlas-related-card">';
        echo $item['role_key'] === 'person' ? splitRenderPersonPortrait($item, html_entity_decode($url, ENT_QUOTES, 'UTF-8'))
            : (isset($item['public_media'][0]) ? splitRenderPublicMedia($item['public_media'][0], compactCredit: true, previewHref: html_entity_decode($url, ENT_QUOTES, 'UTF-8'))
                : splitAtlasCardPlaceholder(html_entity_decode($url, ENT_QUOTES, 'UTF-8')));
        echo '<div class="atlas-related-card-copy"><p class="atlas-eyebrow">' . h(splitAtlasEditorialLabel($item, $pages))
            . '</p><h3><a href="' . $url . '">' . h($item['title']) . '<span aria-hidden="true" class="atlas-card-arrow"> →</span></a></h3>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h(mb_strimwidth($item['summary'], 0, 220, '.', 'UTF-8')) . '</p>';
        }
        echo '</div></article></li>';
    }
    echo '</ul>';
    splitAtlasMoreRelations(array_slice($related, 6), $languageQuery);
    echo '</section>';
}

function splitAtlasRelatedList(array $items, string $languageQuery): void
{
    foreach ($items as $item) {
        echo '<li><a href="index.php?seite=' . rawurlencode($item['slug']) . $languageQuery . '">' . h($item['title']) . '</a></li>';
    }
}

function splitAtlasMoreRelations(array $items, string $languageQuery): void
{
    if ($items === []) { return; }
    echo '<details class="atlas-more-relations"><summary>' . count($items) . ' weitere verknüpfte Inhalte</summary><ul>';
    splitAtlasRelatedList($items, $languageQuery);
    echo '</ul></details>';
}

function splitRenderAtlasTopicMembers(array $page, array $members, array $pages, string $languageQuery): void
{
    $groups = [];
    foreach ($members as $item) {
        $view = match ($item['role_key']) {
            'post' => splitAtlasIsLore($item, $pages) ? 'sagen' : 'beitraege',
            'place' => 'orte', 'chronology' => 'chronik', 'person' => 'personen', 'source' => 'quellen', 'collection' => 'sammlungen', default => 'alle',
        };
        $groups[$view][] = $item;
    }
    $labels = ['orte' => 'Orte und Bauwerke', 'chronik' => 'Zeitreise', 'beitraege' => splitWebsiteOverviewLabel('beitraege', fallback: splitAtlasStoryContext($pages, splitWebsiteOverviewLabel('beitraege', fallback: '')) ? 'Historische Geschichten' : null),
        'sagen' => 'Sagen und Märchen', 'personen' => 'Personenverzeichnis', 'quellen' => 'Quellen und Belege', 'sammlungen' => 'Sammlungen', 'alle' => 'Weitere Inhalte'];
    echo '<section class="atlas-topic-members atlas-related"><h2>Inhalte zu diesem Thema</h2>';
    if ($members === []) {
        echo '<p>Keine veröffentlichten Inhalte vorhanden.</p></section>';
        return;
    }
    echo '<p>' . count($members) . ' Inhalte insgesamt · <a href="index.php?ansicht=alle&amp;thema='
        . rawurlencode($page['content_id']) . $languageQuery . '">Alle Inhalte dieses Themas</a></p><div class="atlas-topic-lanes">';
    foreach ($labels as $view => $label) {
        $items = $groups[$view] ?? [];
        if ($items === []) { continue; }
        // Folkloric chronology stays reachable via All, not in the default fact-only chronology.
        $destination = $view === 'chronik' && count(array_filter($items, static fn(array $i): bool => splitAtlasIsLore($i))) > 0
            ? 'alle&amp;typ=chronology' : $view;
        echo '<section class="atlas-topic-lane"><h3>' . h($label) . ' <small>' . count($items) . '</small></h3><ul>';
        foreach (array_slice($items, 0, 3) as $item) {
            echo '<li><a href="index.php?seite=' . rawurlencode($item['slug']) . $languageQuery . '">' . h($item['title']) . '</a></li>';
        }
        if (count($items) > 3) {
            echo '<li><a href="index.php?ansicht=' . $destination . '&amp;thema=' . rawurlencode($page['content_id'])
                . $languageQuery . '">' . ($view === 'alle' ? 'Alle Inhalte des Themas' : 'Alle ' . count($items) . ' anzeigen') . ' →</a></li>';
        }
        echo '</ul></section>';
    }
    echo '</div></section>';
}

function splitRenderAtlasTimeline(array $events, string $languageQuery, string $configuredAnchors = ''): void
{
    $years = [];
    $bySlug = [];
    $events = splitChronologyScope($events, false);
    foreach ($events as $event) {
        $range = \HybridCms\Chronology\eventDateYears($event['event_date']);
        if ($range !== null) {
            $years[$range[0]] = true;
            $bySlug[$event['slug']] = ['event' => $event, 'year' => $range[0]];
        }
    }
    $anchors = [];
    foreach (array_slice(explode(',', $configuredAnchors), 0, 3) as $slug) {
        $slug = trim($slug);
        if (isset($bySlug[$slug]) && !isset($anchors[$slug])) {
            $anchors[$slug] = $bySlug[$slug];
        }
    }
    $years = array_keys($years);
    sort($years, SORT_NUMERIC);
    if ($anchors === [] && $years === []) {
        return;
    }
    echo '<div class="atlas-timeline" aria-label="Historische Zeitpunkte">';
    if ($anchors !== []) {
        foreach ($anchors as $anchor) {
            $event = $anchor['event'];
            $dateLabel = \HybridCms\Chronology\isApproximateDate($event['event_date'])
                ? $event['event_date'] : (string) $anchor['year'];
            echo '<a href="index.php?seite=' . rawurlencode($event['slug']) . $languageQuery . '">'
                . '<strong>' . h($dateLabel) . '</strong><small>' . h($event['title']) . '</small></a>';
        }
    } else {
        $selectedYears = array_unique([$years[0], $years[intdiv(count($years) - 1, 2)], $years[count($years) - 1]]);
        foreach ($selectedYears as $year) {
            echo '<a href="index.php?ansicht=chronik&amp;jahr=' . $year . $languageQuery . '"><strong>'
                . $year . '</strong><small>Ereignisse</small></a>';
        }
    }
    echo '</div>';
}

function splitRenderAtlasHome(array $site, array $pages, string $languageQuery): void
{
    $settings = splitThemeEffectiveSettings('heimatatlas');
    $elements = splitWebsiteElementsPublic();
    $configuredHome = is_array($elements) && $elements['home_enabled'];
    $availableOverviews = splitAtlasOverviewAvailability($pages, $elements);
    $catalog = splitThemeCatalog();
    $explicitSettings = splitThemeLayeredOverrides($catalog['heimatatlas'], splitThemePresentationStored('heimatatlas', $catalog['heimatatlas']));
    if ($configuredHome && $languageQuery !== '') {
        $allowed = array_fill_keys(array_map(static fn(array $page): string =>
            'index.php?seite=' . rawurlencode($page['slug']), $pages), true);
        foreach (['home_cards', 'archive_cards'] as $field) {
            $elements[$field] = array_values(array_filter($elements[$field], static fn(array $card): bool =>
                isset($allowed[$card['href']])));
        }
    }
    if ($configuredHome) {
        $seen = [];
        foreach (['home_cards', 'archive_cards'] as $field) {
            $elements[$field] = array_values(array_filter($elements[$field], static function (array $card) use (&$seen): bool {
                if (isset($seen[$card['href']])) { return false; }
                $seen[$card['href']] = true;
                return true;
            }));
        }
    }
    echo '<div class="atlas-home">';
    if ($settings['hero'] === 'on') {
        $heroCredit = splitAtlasHeroCredit($settings['hero_image'], $pages);
        echo '<section class="atlas-hero"><div class="atlas-hero-copy"><p class="atlas-eyebrow">'
            . h($settings['hero_label']) . '</p><h1>' . h($settings['hero_title']) . '</h1><p>'
            . h($settings['hero_intro']) . '</p><a class="atlas-button" href="'
            . ($settings['discover'] === 'on' ? '#spurensuche' : (isset($availableOverviews['orte']) ? 'index.php?ansicht=orte' . $languageQuery : 'suche.php')) . '">' . h($settings['hero_button']) . ' →</a></div>'
            . ($heroCredit !== '' ? '<small class="atlas-hero-credit">' . h($heroCredit) . '</small>' : '')
            . '</section>';
    }
    if ($settings['discover'] === 'on') {
        echo '<section id="spurensuche"><h2 class="atlas-section-title">' . h($settings['discover_title'])
            . '</h2><ul class="atlas-grid atlas-discover-grid">';
        $storyContext = splitAtlasStoryContext($pages, splitWebsiteOverviewLabel('beitraege', fallback: ''));
        $features = [
            'places' => ['Orte', 'orte', 'Dörfer, Bauwerke und besondere Orte entdecken.', 'place', $settings['place_art'] ?? ''],
            'chronology' => ['Zeitreise', 'chronik', 'Ereignisse und Stationen der Ortsgeschichte erkunden.', 'chronology', ''],
            'topics' => ['Themen', 'themen', 'Geschichte nach Themen und Zusammenhängen erschließen.', 'topic', $settings['landscape_art'] ?? ''],
            'stories' => [splitWebsiteOverviewLabel('beitraege', fallback: $storyContext ? 'Geschichten' : null), 'beitraege',
                $storyContext ? 'Erinnerungen, Lebenswege und Geschichten aus der Region.' : 'Beiträge, Wissen und Perspektiven zu den Themen dieser Website.', 'post', $settings['story_art'] ?? ''],
            'legends' => ['Sagen und Märchen', 'sagen', 'Erzähltraditionen und überlieferte Sagen erkunden.', 'post', ''],
            'sources' => ['Quellen und Belege', 'quellen', 'Originalquellen und historische Nachweise entdecken.', 'source', ''],
            'collections' => ['Sammlungen', 'sammlungen', 'Zusammenhängende historische Bestände erkunden.', 'collection', ''],
        ];
        foreach ($features as &$feature) $feature[0] = splitWebsiteOverviewLabel($feature[1], fallback: $feature[0]);
        unset($feature);
        // Stored choices are deliberate even before the first matching content is published.
        foreach (range(1, 4) as $slot) {
            $choice = $explicitSettings['discover_slot_' . $slot] ?? '';
            if (isset($features[$choice])) $availableOverviews[$features[$choice][1]] = true;
        }
        $features = array_filter($features, static fn(array $feature): bool => isset($availableOverviews[$feature[1]]));
        $shown = 0;
        if ($configuredHome && $elements['home_cards'] !== []) {
            $cards = array_slice($elements['home_cards'], 0, 4);
            splitRenderAtlasConfiguredCards($cards, $languageQuery);
            $shown = count($cards);
        }
        $order = [];
        foreach (range(1, 4) as $slot) {
            $choice = $settings['discover_slot_' . $slot] ?? '';
            if (isset($features[$choice]) && !isset($order[$choice])) { $order[$choice] = true; }
        }
        $order += array_fill_keys(array_keys($features), true);
        foreach (array_keys($order) as $key) {
            if ($shown >= 4) { break; }
            [$label, $view, $description, $role, $artValue] = $features[$key];
            $href = splitAtlasLinkHref('index.php?ansicht=' . $view, $languageQuery);
            $matches = array_values(array_filter($pages, static fn(array $page): bool =>
                $page['role_key'] === $role && ($role === 'post' ? splitAtlasIsLore($page, $pages) === ($key === 'legends') : ($role !== 'chronology' || !splitAtlasIsLore($page, $pages)))));
            echo '<li><article class="atlas-card atlas-feature">';
            if ($key === 'chronology') {
                echo '<figure class="atlas-discover-timeline"><div class="atlas-timeline-illustration">';
                splitRenderAtlasTimeline($matches, $languageQuery, $settings['timeline_anchors'] ?? '');
                echo '</div><figcaption><a class="atlas-preview-image-link" href="' . h($href)
                    . '">Zeitreise öffnen</a></figcaption></figure>';
            } else {
                $art = splitRenderAtlasIllustration($artValue, $pages, $href, compactCredit: true);
                echo $art !== '' ? $art : splitAtlasCardPlaceholder($href);
            }
            echo '<div class="atlas-card-copy"><h3><a href="' . h($href) . '">' . h($label) . '</a></h3><div class="atlas-discover-body"><p>'
                . h($description) . '</p><p class="atlas-count">' . (count($matches) === 0 ? 'Keine passenden Inhalte veröffentlicht' : count($matches) . ' veröffentlichte Einträge') . '</p>';
            echo '</div></div></article></li>';
            $shown++;
        }
        echo '</ul>';
        if ($shown === 0) echo '<p>' . splitL('content.none') . '</p>';
        $secondary = [];
        if (isset($availableOverviews['themen'])) $secondary[] = '<a href="index.php?ansicht=themen' . $languageQuery . '">Nach Themen stöbern <span aria-hidden="true">→</span></a>';
        if (isset($availableOverviews['sagen'])) $secondary[] = '<a href="index.php?ansicht=sagen' . $languageQuery . '">Sagen und Märchen <span aria-hidden="true">→</span></a>';
        if ($settings['recent'] !== 'on' && isset($availableOverviews['quellen'])) $secondary[] = '<a href="index.php?ansicht=quellen' . $languageQuery . '">Quellen und Belege <span aria-hidden="true">→</span></a>';
        if ($secondary !== []) echo '<nav class="atlas-home-secondary" aria-label="Weitere Einstiege">' . implode('', $secondary) . '</nav>';
        echo '</section>';
    }
    if ($settings['recent'] === 'on') {
        $recent = splitAtlasRecentEdited($pages);
        echo '<section class="atlas-recent"><div class="atlas-recent-heading"><h2 class="atlas-section-title">'
            . h($settings['recent_title']) . '</h2>' . (isset($availableOverviews['quellen']) ? '<p class="atlas-source-link"><a href="index.php?ansicht=quellen'
            . $languageQuery . '"><span aria-hidden="true">ⓘ</span> '
            . h($settings['source_link_label'] ?? 'Unsere Quellen und Transparenz') . ' →</a></p>' : '') . '</div>';
        if ($recent === []) {
            $storyContext = splitAtlasStoryContext($pages, splitWebsiteOverviewLabel('beitraege', fallback: ''));
            echo '<div class="atlas-empty"><div><p class="atlas-eyebrow">' . ($storyContext ? 'Aktuelles aus der Region' : 'Aktuelles') . '</p>'
                . '<h3>' . ($storyContext ? 'Hier entstehen neue Geschichten' : 'Hier entstehen neue Beiträge') . '</h3><p>Keine passenden Inhalte veröffentlicht.</p>'
                . (isset($availableOverviews['beitraege']) ? '<a href="index.php?ansicht=beitraege' . $languageQuery . '">' . h(splitWebsiteOverviewLabel('beitraege', fallback: $storyContext ? 'Geschichten' : null)) . ' →</a>' : '') . '</div></div>';
        } else {
            echo '<ul class="atlas-grid atlas-recent-grid">';
            $topicLabels = array_column(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'topic'),
                'title', 'content_id');
            foreach ($recent as $index => $item) {
                $href = splitAtlasLinkHref('index.php?seite=' . rawurlencode($item['slug']), $languageQuery);
                echo '<li><article class="atlas-card">';
                if (isset($item['public_media'][0])) {
                    echo splitRenderPublicMedia($item['public_media'][0], compactCredit: true, previewHref: $href);
                } else {
                    echo splitAtlasCardPlaceholder($href);
                }
                $assignedTopics = array_intersect_key($topicLabels, array_fill_keys($item['topic_ids'], true));
                echo '<div class="atlas-card-copy atlas-recent-copy"><p class="atlas-eyebrow">' . h($assignedTopics === [] ? splitContentTypeLabel($item['role_key'])
                    : (string) reset($assignedTopics)) . '</p><h3><a href="' . h($href) . '">' . h($item['title']) . '</a></h3><div class="atlas-recent-body">';
                $edited = (string) ($item['modified_at'] ?? $item['published_at'] ?? '');
                if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})/', $edited, $date) === 1) {
                    echo '<p class="atlas-entry-meta">Bearbeitet am ' . h($date[3] . '.' . $date[2] . '.' . $date[1]) . '</p>';
                }
                if (is_string($item['summary']) && $item['summary'] !== '') {
                    echo '<p>' . h($item['summary']) . '</p>';
                }
                echo '<a href="index.php?seite=' . rawurlencode($item['slug']) . $languageQuery
                    . '">Zum Artikel →</a></div></div></article></li>';
            }
            echo '</ul>';
        }
        echo '</section>';
    }
    echo '</div>';
}

function splitRenderAtlasConfiguredCards(array $cards, string $languageQuery = ''): void
{
    foreach ($cards as $card) {
        $href = splitAtlasLinkHref($card['href'], $languageQuery);
        echo '<li><article class="atlas-card">';
        if (is_array($card['media'])) {
            echo splitRenderPublicMedia($card['media'], compactCredit: true, previewHref: $href);
        } else {
            echo splitAtlasCardPlaceholder($href);
        }
        echo '<div class="atlas-card-copy"><h3><a href="' . h($href) . '">' . h($card['label']) . '</a></h3><div class="atlas-discover-body">';
        if (is_string($card['summary']) && $card['summary'] !== '') {
            echo '<p>' . h($card['summary']) . '</p>';
        }
        echo '<a href="' . h($href) . '">Entdecken →</a></div></div></article></li>';
    }
}

function splitRenderTypeListing(array $items, bool $showDate = false): void
{
    if ($items === []) {
        echo '<p>' . splitL('content.empty') . '</p>';
        return;
    }
    $isDirectory = count($items) > 24 || isset($_GET['page']) || isset($_GET['q']) || (!$showDate && isset($_GET['sort']));
    if ($isDirectory) {
        try {
            $window = splitPublicDirectoryWindow($items, $_GET, $showDate);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            echo '<p role="alert">' . splitL('directory.invalid') . '</p>';
            return;
        }
        $items = $window['items'];
        $base = splitPublicDirectoryHref($_GET, 1, '', '');
        $baseQuery = parse_url($base, PHP_URL_QUERY);
        parse_str(is_string($baseQuery) ? $baseQuery : '', $hidden);
        echo '<form method="get" action="index.php" role="search" class="public-search public-search-form" aria-label="' . splitL('directory.filter') . '">';
        foreach ($hidden as $key => $value) echo '<input type="hidden" name="' . h($key) . '" value="' . h($value) . '">';
        echo '<div class="public-search-field public-search-field--query"><label for="directory-query">' . splitL('directory.query') . '</label>'
            . '<input type="search" id="directory-query" name="q" maxlength="128" value="' . h($window['query']) . '"></div>';
        if (!$showDate) {
            echo '<div class="public-search-field"><label for="directory-sort">' . splitL('directory.sort') . '</label><select name="sort" id="directory-sort">';
            foreach (['title'=>'directory.title_asc', 'title_desc'=>'directory.title_desc', 'recent'=>'directory.recent'] as $value => $label) {
                echo '<option value="' . $value . '"' . ($window['sort'] === $value ? ' selected' : '') . '>' . splitL($label) . '</option>';
            }
            echo '</select></div>';
        } elseif ($window['sort'] !== '') {
            echo '<input type="hidden" name="sort" value="' . h($window['sort']) . '">';
        }
        echo '<button>' . splitL('directory.submit') . '</button></form>';
        echo '<p class="directory-count">' . splitL('directory.total', ['count'=>$window['total']])
            . ($window['total'] > 0 ? ' · ' . splitL('directory.page', ['page'=>$window['page'],'last'=>$window['last']]) : '') . '</p>';
        if ($items === []) {
            echo '<p>' . splitL('content.empty') . '</p>';
            return;
        }
    }
    echo '<ul class="content-list">';
    foreach ($items as $item) {
        echo '<li><article lang="' . h($item['language']) . '" dir="auto">';
        if ($showDate) {
            echo '<p>' . h($item['event_date'] === '' ? splitLocaleText('content.no_date') : $item['event_date']) . '</p>';
        }
        echo '<h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">' . h($item['title']) . '</a></h2>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        echo '</article></li>';
    }
    echo '</ul>';
    if ($isDirectory && $window['last'] > 1) {
        echo '<nav class="atlas-pagination" aria-label="' . splitL('directory.pagination') . '">';
        if ($window['page'] > 1) {
            echo '<a rel="prev" href="' . h(splitPublicDirectoryHref($_GET, $window['page'] - 1, $window['query'], $window['sort'])) . '">' . splitL('directory.previous') . '</a> ';
        }
        echo '<span aria-current="page">' . splitL('directory.page', ['page'=>$window['page'],'last'=>$window['last']]) . '</span>';
        if ($window['page'] < $window['last']) {
            echo ' <a rel="next" href="' . h(splitPublicDirectoryHref($_GET, $window['page'] + 1, $window['query'], $window['sort'])) . '">' . splitL('directory.next') . '</a>';
            if ($window['page'] + 1 < $window['last']) echo ' <a href="' . h(splitPublicDirectoryHref($_GET, $window['last'], $window['query'], $window['sort'])) . '">' . splitL('directory.last') . '</a>';
        }
        echo '</nav>';
    }
}
