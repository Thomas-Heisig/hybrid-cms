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

try {
    $site = splitSiteInstance();
    $plugins = splitActivePlugins();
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
        splitHtmlStart($site, 'Seite nicht gefunden');
        echo '<h1>Seite nicht gefunden</h1><p>Diese Adresse ist nicht verfügbar.</p>';
        splitHtmlEnd();
        exit;
    }
    $slug = $_GET['seite'] ?? null;
    if ($slug !== null && (!is_string($slug)
        || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1)) {
        http_response_code(400);
        splitSecurityHeaders();
        splitHtmlStart($site, 'Ungültige Adresse');
        echo '<h1>Ungültige Adresse</h1><p>Bitte prüfen Sie den Seitenlink.</p>';
        splitHtmlEnd();
        exit;
    }
    $view = $_GET['ansicht'] ?? null;
    if ($view !== null && (!is_string($view) || !array_key_exists($view, splitPublicOverviewTypes()) || $slug !== null)) {
        http_response_code(400);
        splitSecurityHeaders();
        splitHtmlStart($site, 'Ungültige Ansicht');
        echo '<h1>Ungültige Ansicht</h1>';
        splitHtmlEnd();
        exit;
    }

    $explicitLanguage = array_key_exists('sprache', $_GET);
    $language = $_GET['sprache'] ?? '';
    if (!is_string($language) || ($language !== '' && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)) {
        http_response_code(400);
        splitSecurityHeaders();
        splitHtmlStart($site, 'Ungültige Sprache');
        echo '<h1>Ungültige Sprache</h1><p>Bitte einen Sprachcode wie de oder de-DE angeben.</p>';
        splitHtmlEnd();
        exit;
    }
    $language = $language === '' ? null : $language;
    $themePreview = splitThemePreview();
    $themeId = $themePreview['id'] ?? splitThemeSelection();
    $themeSettings = $themeId === null ? null : splitThemeEffectiveSettings($themeId);
    $atlasSettings = $themeId === 'heimatatlas' ? splitThemeEffectiveSettings('heimatatlas') : null;
    $languageSettings = $themeSettings;
    $pages = splitPublishedPages(language: $language);
    if ($languageSettings !== null && !$explicitLanguage && $slug === null
        && ($languageSettings['language_default'] ?? 'browser') !== 'all') {
        header('Vary: Accept-Language', false);
        $language = splitAtlasPreferredLanguage(
            $pages,
            $site['language'],
            ($languageSettings['language_default'] ?? 'browser') === 'browser'
                ? (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') : ''
        );
        if ($language !== null) {
            $pages = array_values(array_filter($pages, static fn(array $item): bool => $item['language'] === $language));
        }
    }
    $invalidAtlasOverview = $themeId === 'heimatatlas' && $view !== null
        && !splitAtlasOverviewParametersValid($view, $pages);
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
            http_response_code(404);
        }
    }
    $translations = [];
    $translationPages = [];
    if (is_array($page)) {
        $translationPages = $language === null ? $pages : splitPublishedPages();
        $translations = splitPublishedTranslationLinks(splitContentDatabase(), $site['site_id'], $page, $translationPages);
    }
    $seoMetadata = null;
    if (is_array($page) && $themePreview === null) {
        $publicBase = splitPublicBaseUrl();
        if ($publicBase !== null) {
            $seoMetadata = splitPublishedSeoMetadata($publicBase, $page);
            $seoMetadata['alternates'] = splitPublishedSeoAlternates(
                splitContentDatabase(), $site['site_id'], $publicBase, $page, $translationPages, $translations
            );
        }
    } elseif ($page === null && $slug === null && $view === null && !$explicitLanguage && $themePreview === null) {
        $publicBase = splitPublicBaseUrl();
        if ($publicBase !== null) {
            $seoMetadata = splitHomeSeoMetadata($publicBase, $site);
        }
    }
    splitSecurityHeaders();
    splitHtmlStart(
        $site,
        is_array($page) ? $page['title'] : match ($view) {
            'beitraege' => 'Beiträge', 'chronik' => 'Chronik', 'orte' => 'Orte', 'themen' => 'Themen', 'alle' => 'Alle Inhalte',
            default => 'Startseite',
        },
        description: is_array($page) && is_string($page['summary']) ? $page['summary'] : null,
        seoMetadata: $seoMetadata
    );
    echo splitPluginSlot($plugins, 'public.main.before');
    $languageQuery = $language === null
        ? ($explicitLanguage ? '&amp;sprache=' : '')
        : '&amp;sprache=' . rawurlencode($language);
    if ($themeId === 'heimatatlas') {
        echo '<details class="atlas-tools"><summary>Weitere Ansichten</summary>';
    }
    echo '<nav class="atlas-overviews" aria-label="Inhaltsübersichten">';
    $overviewLabels = ['beitraege' => 'Beiträge', 'chronik' => 'Chronik', 'orte' => 'Orte',
        'themen' => 'Themen', 'alle' => 'Alle Inhalte'];
    foreach ($overviewLabels as $overview => $label) {
        if ($overview !== 'beitraege') {
            echo ' · ';
        }
        echo '<a href="index.php?ansicht=' . $overview . $languageQuery . '"'
            . ($view === $overview ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    if (splitCalculatorState()['enabled']) {
        echo ' · <a href="calculator.php">Rechner und Tabellen</a>';
    }
    echo '</nav>';
    if ($view !== null) {
        $editorQuery = ['typ' => splitPublicOverviewTypes()[$view], 'sprache' => $language ?? ''];
        echo '<p><a href="admin-content.php?' . h(http_build_query($editorQuery, '', '&', PHP_QUERY_RFC3986))
            . '">Diese Übersicht in der Redaktion verwalten</a> '
            . '(Anmeldung erforderlich; nach der Anmeldung den Link erneut öffnen).</p>';
    }
    if ($themeId === 'heimatatlas') {
        echo '</details>';
    }
    if ($slug === null && ($languageSettings === null || ($languageSettings['language_selector'] ?? 'off') === 'on')) {
        echo '<form class="atlas-language-filter" method="get" action="index.php">'
            . ($view === null ? '' : '<input type="hidden" name="ansicht" value="' . h($view) . '">')
            . '<label for="content-language">Inhaltssprache (z. B. de oder de-DE)</label> '
            . '<input id="content-language" name="sprache" value="' . h($language ?? '') . '" '
            . 'pattern="[a-z]{2}(-[A-Z]{2})?" maxlength="5"> <button>Filtern</button></form>';
    }
    if ($themeId === 'heimatatlas' && ($view !== null || $slug !== null)
        && !in_array($atlasSettings['landscape_art'] ?? '', ['', 'none'], true)) {
        echo '<div class="atlas-illustration" aria-hidden="true"></div>';
    }
    if ($invalidAtlasOverview) {
        echo '<h1>Ungültige Übersicht</h1><p>Bitte Suchbegriff und Filter prüfen.</p>';
    } elseif ($themeId === 'heimatatlas' && $view !== null) {
        splitRenderAtlasOverview($view, $pages, $language);
    } elseif ($view === 'orte' || $view === 'themen') {
        echo '<h1>' . ($view === 'orte' ? 'Orte' : 'Themen entdecken') . '</h1>';
        $role = $view === 'orte' ? 'place' : 'topic';
        splitRenderTypeListing(array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === $role)));
    } elseif ($view === 'alle') {
        echo '<h1>Alle Inhalte</h1>';
        splitRenderTypeListing($pages);
    } elseif ($view === 'beitraege') {
        echo '<h1>Beiträge</h1>';
        splitRenderTypeListing(array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'post')));
    } elseif ($view === 'chronik') {
        $events = array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'chronology'));
        usort($events, static function (array $a, array $b): int {
            $aDate = $a['event_date'];
            $bDate = $b['event_date'];
            if (($aDate === '') !== ($bDate === '')) {
                return $aDate === '' ? 1 : -1;
            }
            return strcmp($aDate, $bDate) ?: strcasecmp($a['title'], $b['title']) ?: strcmp($a['content_id'], $b['content_id']);
        });
        echo '<h1>Chronik</h1>';
        splitRenderTypeListing($events, true);
    } elseif (is_array($page)) {
        echo '<article' . ($themeId === 'heimatatlas' ? ' class="atlas-article"' : '')
            . ' lang="' . h($page['language']) . '" dir="auto">'
            . ($themeId === 'heimatatlas' ? '<nav class="atlas-breadcrumb" aria-label="Brotkrumennavigation">'
                . '<a href="index.php">Startseite</a> / Inhalt</nav>' : '')
            . '<h1>' . h($page['title']) . '</h1>';
        if ($translations !== []) {
            echo '<nav aria-label="Weitere Sprachen" lang="' . h($site['language']) . '" dir="auto">'
                . '<p>Weitere Sprachen:</p><ul>';
            foreach ($translations as $translation) {
                echo '<li><a href="index.php?seite=' . rawurlencode($translation['slug']) . '&amp;sprache='
                    . rawurlencode($translation['language']) . '" hreflang="' . h($translation['language'])
                    . '" lang="' . h($translation['language']) . '">' . h($translation['title'])
                    . ' (' . h($translation['language']) . ')</a></li>';
            }
            echo '</ul></nav>';
        }
        if (is_string($page['summary']) && $page['summary'] !== '') {
            echo '<p class="lead">' . h($page['summary']) . '</p>';
        }
        $inlineMedia = splitInlineLegacyMedia(splitContentDatabase(), $site['site_id'], $page['body_json'],
            $page['body_format'], $page['public_media']);
        if (splitInlineGalleryItems($page['body_json'], $page['body_format'], $inlineMedia) !== []) {
            echo '<p><a href="gallery.php?seite=' . rawurlencode($page['slug']) . '">Bilder dieser Seite ansehen</a></p>';
        }
        $inlineIds = array_fill_keys(array_column($inlineMedia, 'media_id'), true);
        foreach ($page['public_media'] as $media) {
            if (!isset($inlineIds[$media['media_id']])) {
                echo splitRenderPublicMedia($media);
            }
        }
        foreach ($page['public_attachments'] as $attachment) {
            $url = 'media.php?id=' . rawurlencode($attachment['media_id']) . '&amp;file=' . rawurlencode($attachment['file_id']);
            echo '<figure><figcaption>' . h($attachment['title'] ?: 'Mediendatei') . '</figcaption>';
            if ($attachment['mime_type'] === 'audio/mpeg') {
                echo '<audio controls preload="metadata" src="' . $url . '">Audio wird nicht unterstützt.</audio>';
            } elseif ($attachment['mime_type'] === 'video/mp4') {
                echo '<video controls preload="metadata" src="' . $url . '">Video wird nicht unterstützt.</video>';
            } else {
                echo '<a href="' . $url . '">PDF herunterladen</a>';
            }
            echo '</figure>';
        }
        echo splitRenderPublicFields($page['public_fields']);
        echo splitRenderBody($page['body_json'], $page['body_format'], $inlineMedia);
        try {
            $workshopCatalog = splitWorkshopCatalog();
            if ($workshopCatalog !== null && $page['slug'] === $workshopCatalog['page_slug']
                && splitWorkshopInboxEnabled(splitWorkshopInbox(false), $site['site_id'])) {
                echo '<p><a href="workshop.php">Aufgaben der Themenwerkstatt ansehen</a></p>';
            }
        } catch (SplitRuntimeException | PDOException | JsonException $error) {
            error_log('Workshop link unavailable: ' . $error->getMessage());
        }
        echo splitRenderPublicEvidence($page['public_evidence']);
        if ($page['role_key'] === 'topic') {
            $members = array_values(array_filter($pages, static fn(array $item): bool =>
                $item['content_id'] !== $page['content_id']
                && in_array($page['content_id'], $item['topic_ids'], true)));
            echo '<section><h2>Inhalte zu diesem Thema</h2>';
            splitRenderTypeListing($members);
            echo '</section>';
        }
        echo '</article>';
    } elseif (is_string($slug)) {
        echo '<h1>Seite nicht gefunden</h1><p>Diese Seite ist nicht veröffentlicht.</p>';
        echo '<p><a href="index.php">Zur Startseite</a></p>';
    } elseif ($themeId === 'heimatatlas') {
        splitRenderAtlasHome($site, $pages, $languageQuery);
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
                echo '<li><article lang="' . h($item['language']) . '" dir="auto">';
                if (is_array($card['media'])) {
                    echo splitRenderPublicMedia($card['media']);
                }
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
            . '<p>Es gibt noch keine veröffentlichten Inhalte.</p>';
    } else {
        echo '<h1>' . h($site['site_name']) . '</h1><ul class="content-list">';
        foreach ($pages as $item) {
            echo '<li><article lang="' . h($item['language']) . '" dir="auto"><h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">'
                . h($item['title']) . '</a></h2>';
            if (is_string($item['summary']) && $item['summary'] !== '') {
                echo '<p>' . h($item['summary']) . '</p>';
            }
            echo '</article></li>';
        }
        echo '</ul>';
    }
    try {
        $contactDatabase = splitContactDatabase(false);
        if (splitContactEnabled($contactDatabase, $site['site_id'])) {
            echo '<p><a href="contact.php">Kontakt</a></p>';
        }
    } catch (SplitRuntimeException | PDOException $error) {
        error_log('Contact link unavailable: ' . $error->getMessage());
    }
    splitHtmlEnd(splitPluginSlot($plugins, 'public.footer.note'));
} catch (Throwable $error) {
    splitHttpError($error);
}

function splitAtlasPreferredLanguage(array $pages, string $siteLanguage, string $acceptLanguage): ?string
{
    $available = array_values(array_unique(array_column($pages, 'language')));
    $preferences = [];
    foreach (explode(',', substr($acceptLanguage, 0, 2048)) as $order => $range) {
        if (preg_match('/\A\s*([a-z]{2})(?:-([a-z]{2}))?(?:-[a-z0-9]{1,8})*'
            . '(?:\s*;\s*q=(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*\z/iD', $range, $match) !== 1) {
            continue;
        }
        $quality = isset($match[3]) ? (float) $match[3] : 1.0;
        if ($quality > 0) {
            $preferences[] = ['language' => strtolower($match[1])
                . (isset($match[2]) && $match[2] !== '' ? '-' . strtoupper($match[2]) : ''),
                'quality' => $quality, 'order' => $order];
        }
    }
    usort($preferences, static fn(array $a, array $b): int =>
        ($b['quality'] <=> $a['quality']) ?: ($a['order'] <=> $b['order']));
    foreach ($preferences as $preference) {
        $candidate = $preference['language'];
        if (in_array($candidate, $available, true)) {
            return $candidate;
        }
        $base = substr($candidate, 0, 2);
        if (in_array($base, $available, true)) {
            return $base;
        }
        if (substr($siteLanguage, 0, 2) === $base && in_array($siteLanguage, $available, true)) {
            return $siteLanguage;
        }
        foreach ($available as $publishedLanguage) {
            if (substr($publishedLanguage, 0, 2) === $base) {
                return $publishedLanguage;
            }
        }
    }
    return in_array($siteLanguage, $available, true) ? $siteLanguage : null;
}

function splitAtlasOverviewParametersValid(string $view, array $pages): bool
{
    $query = $_GET['q'] ?? '';
    $sort = $_GET['sort'] ?? ($view === 'chronik' ? 'chronology' : 'recent');
    $topic = $_GET['thema'] ?? '';
    $topics = array_column(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'topic'), 'content_id');
    return is_string($query) && strlen($query) <= 128 && mb_check_encoding($query, 'UTF-8')
        && is_string($sort) && in_array($sort, $view === 'chronik'
            ? ['recent', 'oldest', 'title', 'chronology'] : ['recent', 'oldest', 'title'], true)
        && is_string($topic) && ($topic === '' || ($view !== 'themen' && in_array($topic, $topics, true)));
}

function splitRenderAtlasOverview(string $view, array $pages, ?string $language): void
{
    $settings = splitThemeEffectiveSettings('heimatatlas');
    $views = [
        'orte' => ['place', $settings['places_title'] ?? 'Orte entdecken', 'Orte und Bauwerke mit Geschichte entdecken.'],
        'chronik' => ['chronology', 'Chronologie und Quellen', 'Ereignisse und Überlieferungen der Region erkunden.'],
        'themen' => ['topic', 'Themen entdecken', 'Geschichte und Orte thematisch erschließen.'],
        'beitraege' => ['post', 'Beiträge und Erzählungen', 'Ortsgeschichte, Kultur und Lebenswege entdecken.'],
        'alle' => [null, 'Alle Inhalte', 'Alle veröffentlichten Inhalte dieser Website entdecken.'],
    ];
    [$role, $heading, $intro] = $views[$view];
    $query = $_GET['q'] ?? '';
    $sort = $_GET['sort'] ?? ($view === 'chronik' ? 'chronology' : 'recent');
    $topic = $_GET['thema'] ?? '';
    $topics = [];
    foreach ($pages as $item) {
        if ($item['role_key'] === 'topic') {
            $topics[$item['content_id']] = $item['title'];
        }
    }
    $query = trim($query);
    $items = array_values(array_filter($pages, static function (array $item) use ($role, $query, $topic): bool {
        if (($role !== null && $item['role_key'] !== $role)
            || ($topic !== '' && !in_array($topic, $item['topic_ids'], true))) {
            return false;
        }
        return $query === '' || mb_stripos($item['title'] . ' ' . ($item['summary'] ?? ''), $query, 0, 'UTF-8') !== false;
    }));
    if ($sort === 'title') {
        usort($items, static fn(array $a, array $b): int =>
            strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'))
            ?: strcmp($a['content_id'], $b['content_id']));
    } elseif ($sort === 'chronology') {
        usort($items, static fn(array $a, array $b): int =>
            (($a['event_date'] === '') <=> ($b['event_date'] === ''))
            ?: strcmp($a['event_date'], $b['event_date'])
            ?: strcmp($a['title'], $b['title']));
    } elseif ($sort === 'oldest') {
        $items = array_reverse($items);
    }
    echo '<section class="atlas-listing"><p class="atlas-eyebrow">Geschichte entdecken</p><h1>'
        . h($heading) . '</h1><p class="atlas-listing-intro">' . h($intro) . '</p>'
        . '<form class="atlas-listing-filter" method="get" action="index.php"><input type="hidden" name="ansicht" value="'
        . h($view) . '">';
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    echo '<label>Durchsuchen <input name="q" maxlength="128" value="' . h($query) . '"></label>'
        . '<label>Sortieren <select name="sort">';
    $sorts = ['recent' => 'Neueste zuerst', 'oldest' => 'Älteste zuerst', 'title' => 'Titel A–Z'];
    if ($view === 'chronik') {
        $sorts = ['chronology' => 'Ereignisdatum'] + $sorts;
    }
    foreach ($sorts as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($sort === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label>';
    if ($view !== 'themen' && $topics !== []) {
        echo '<label>Thema <select name="thema"><option value="">Alle Themen</option>';
        foreach ($topics as $id => $label) {
            echo '<option value="' . h($id) . '"' . ($topic === $id ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        echo '</select></label>';
    }
    echo '<button>Filtern</button></form><p class="atlas-listing-count">' . count($items) . ' '
        . (count($items) === 1 ? 'Eintrag' : 'Einträge') . '</p>';
    if ($items === []) {
        echo '<p>Keine passenden veröffentlichten Inhalte vorhanden.</p></section>';
        return;
    }
    echo '<ul class="content-list atlas-listing-results">';
    foreach ($items as $item) {
        echo '<li><article lang="' . h($item['language']) . '" dir="auto">';
        if (isset($item['public_media'][0])) {
            echo splitRenderPublicMedia($item['public_media'][0]);
        } else {
            echo splitRenderAtlasIllustration($settings['placeholder_1'] ?? '', $pages);
        }
        echo '<div>';
        if ($view === 'alle') {
            echo '<p class="atlas-entry-meta">' . h(splitContentTypeLabel($item['role_key'])) . '</p>';
        }
        if ($view === 'chronik') {
            echo '<p class="atlas-entry-meta">' . h($item['event_date'] === '' ? 'Ohne Ereignisdatum' : $item['event_date']) . '</p>';
        }
        echo '<h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">' . h($item['title']) . '</a></h2>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        if ($item['public_evidence'] !== []) {
            echo '<p class="atlas-entry-meta">' . count($item['public_evidence']) . ' geprüfte Quellenbezüge</p>';
        }
        echo '</div></article></li>';
    }
    echo '</ul></section>';
}

function splitRenderAtlasIllustration(string $value, array $pages): string
{
    if ($value === '' || $value === 'none') {
        return '';
    }
    if (str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:')) {
        $url = splitThemeAssetUrl($value);
        return $url === null ? '' : '<figure><img src="' . h($url)
            . '" alt=""><figcaption>Illustration</figcaption></figure>';
    }
    foreach ($pages as $page) {
        foreach ($page['public_media'] as $image) {
            if ($image['media_id'] === $value) {
                return splitRenderPublicMedia($image);
            }
        }
    }
    error_log('Konfigurierte Theme-Illustration ist nicht öffentlich verfügbar.');
    return '';
}

function splitRenderAtlasHome(array $site, array $pages, string $languageQuery): void
{
    $settings = splitThemeEffectiveSettings('heimatatlas');
    $elements = splitWebsiteElementsPublic();
    $configuredHome = is_array($elements) && $elements['home_enabled'];
    if ($configuredHome && $languageQuery !== '') {
        $allowed = array_fill_keys(array_map(static fn(array $page): string =>
            'index.php?seite=' . rawurlencode($page['slug']), $pages), true);
        foreach (['home_cards', 'archive_cards'] as $field) {
            $elements[$field] = array_values(array_filter($elements[$field], static fn(array $card): bool =>
                isset($allowed[$card['href']])));
        }
    }
    echo '<div class="atlas-home">';
    if ($settings['hero'] === 'on') {
        echo '<section class="atlas-hero"><div class="atlas-hero-copy"><p class="atlas-eyebrow">'
            . h($settings['hero_label']) . '</p><h1>' . h($settings['hero_title']) . '</h1><p>'
            . h($settings['hero_intro']) . '</p><a class="atlas-button" href="index.php?ansicht=orte'
            . $languageQuery . '">' . h($settings['hero_button']) . ' →</a></div>'
            . (str_starts_with($settings['hero_image'], 'asset:')
                ? '<small class="atlas-hero-credit">Illustration</small>' : '')
            . '</section>';
    }
    if ($settings['discover'] === 'on') {
        echo '<section><h2 class="atlas-section-title">' . h($settings['discover_title']) . '</h2><ul class="atlas-grid">';
        if ($configuredHome && $elements['home_cards'] !== []) {
            splitRenderAtlasConfiguredCards($elements['home_cards']);
        } else {
            $features = [
                'place' => ['Orte', 'orte', 'Dörfer, Bauwerke und besondere Orte entdecken.',
                    $settings['place_art'] ?? '', 'Zu den Orten'],
                'chronology' => ['Zeitreise', 'chronik', 'Ereignisse und Stationen der Ortsgeschichte erkunden.',
                    '', 'Zur Zeitreise'],
                'post' => ['Geschichten', 'beitraege', 'Erinnerungen, Lebenswege und Geschichten aus der Region.',
                    $settings['story_art'] ?? '', 'Zu den Geschichten'],
            ];
            foreach ($features as $role => [$label, $view, $description, $placeholder, $action]) {
                $matches = array_values(array_filter($pages, static fn(array $page): bool => $page['role_key'] === $role));
                echo '<li><article class="atlas-card atlas-feature">';
                if ($role !== 'chronology') {
                    if (isset($matches[0]['public_media'][0])) {
                        echo splitRenderPublicMedia($matches[0]['public_media'][0]);
                    } else {
                        echo splitRenderAtlasIllustration($placeholder, $pages);
                    }
                }
                echo '<div class="atlas-card-copy">';
                if ($role === 'chronology') {
                    echo '<div class="atlas-timeline" aria-hidden="true"><span></span><span></span><span></span></div>';
                }
                echo '<h3>' . h($label) . '</h3><p>' . h($description) . '</p><p class="atlas-count">'
                    . (count($matches) === 0 ? 'Keine passenden Inhalte veröffentlicht' : count($matches) . ' veröffentlichte Einträge')
                    . '</p><a href="index.php?ansicht=' . $view . $languageQuery . '">' . h($action) . ' →</a>'
                    . '</div></article></li>';
            }
        }
        echo '</ul></section>';
    }
    if ($settings['recent'] === 'on') {
        echo '<section><h2 class="atlas-section-title">' . h($settings['recent_title']) . '</h2>';
        if ($configuredHome && $elements['archive_cards'] !== []) {
            echo '<ul class="atlas-grid">';
            splitRenderAtlasConfiguredCards($elements['archive_cards']);
            echo '</ul>';
        } elseif ($pages === []) {
            echo '<div class="atlas-empty"><div><p class="atlas-eyebrow">Aktuelles aus der Region</p>'
                . '<h3>Hier entstehen neue Geschichten</h3><p>Keine passenden Inhalte veröffentlicht.</p>'
                . '<a href="index.php?ansicht=beitraege' . $languageQuery . '">Zu den Geschichten →</a></div></div>';
        } else {
            echo '<ul class="atlas-grid">';
            foreach (array_slice($pages, 0, 3) as $index => $item) {
                echo '<li><article class="atlas-card">';
                if (isset($item['public_media'][0])) {
                    echo splitRenderPublicMedia($item['public_media'][0]);
                } else {
                    echo splitRenderAtlasIllustration($settings['placeholder_' . ($index + 1)] ?? '', $pages);
                }
                echo '<div><h3>' . h($item['title']) . '</h3>';
                if (is_string($item['summary']) && $item['summary'] !== '') {
                    echo '<p>' . h($item['summary']) . '</p>';
                }
                echo '<a href="index.php?seite=' . rawurlencode($item['slug']) . $languageQuery
                    . '">Zum Artikel →</a></div></article></li>';
            }
            echo '</ul>';
        }
        echo '</section>';
    }
    echo '</div>';
}

function splitRenderAtlasConfiguredCards(array $cards): void
{
    foreach ($cards as $card) {
        echo '<li><article class="atlas-card">';
        if (is_array($card['media'])) {
            echo splitRenderPublicMedia($card['media']);
        }
        echo '<div><h3>' . h($card['label']) . '</h3>';
        if (is_string($card['summary']) && $card['summary'] !== '') {
            echo '<p>' . h($card['summary']) . '</p>';
        }
        echo '<a href="' . h($card['href']) . '">Entdecken →</a></div></article></li>';
    }
}

function splitRenderTypeListing(array $items, bool $showDate = false): void
{
    if ($items === []) {
        echo '<p>Keine veröffentlichten Inhalte vorhanden.</p>';
        return;
    }
    echo '<ul class="content-list">';
    foreach ($items as $item) {
        echo '<li><article>';
        if ($showDate) {
            echo '<p>' . h($item['event_date'] === '' ? 'Ohne Ereignisdatum' : $item['event_date']) . '</p>';
        }
        echo '<h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">' . h($item['title']) . '</a></h2>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        echo '</article></li>';
    }
    echo '</ul>';
}
