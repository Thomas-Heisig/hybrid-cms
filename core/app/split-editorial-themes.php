<?php
declare(strict_types=1);

/** Two editorial layouts; they consume only the shared public CMS projection. */
function splitEditorialTheme(string|null $theme): bool
{
    return in_array($theme, ['zahlenforum', 'werkportraet', 'steinwerk', 'www1991', 'webkirmes', 'theme-builder'], true);
}

function splitEditorialPageCard(array $item): array
{
    return [
        'href' => 'index.php?seite=' . rawurlencode($item['slug']) . '&sprache=' . rawurlencode($item['language']),
        'label' => $item['title'],
        'summary' => $item['summary'] ?? '',
        'media' => $item['public_media'][0] ?? null,
    ];
}

function splitRenderEditorialCards(array $cards, string $title, string $id, string $sectionLabel, bool $numbered): void
{
    if ($cards === []) {
        return;
    }
    echo '<section class="editorial-section" id="' . h($id) . '"><header class="editorial-section-head">'
        . '<p class="editorial-kicker">' . h($sectionLabel) . '</p><h2>' . h($title) . '</h2></header>'
        . '<ul class="content-list editorial-card-grid">';
    foreach (array_values($cards) as $index => $card) {
        echo '<li><article>';
        if ($numbered) {
            echo '<p class="editorial-card-index" aria-hidden="true">' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) . '</p>';
        }
        if (is_array($card['media'] ?? null)) {
            echo splitRenderPublicMedia($card['media'], compactCredit: true);
        } else { echo splitWebsiteDefaultImageHtml(); }
        echo '<h3><a href="' . h($card['href']) . '">' . h($card['label']) . '</a></h3>';
        if (is_string($card['summary'] ?? null) && trim($card['summary']) !== '') {
            echo '<p>' . h($card['summary']) . '</p>';
        }
        echo '<a class="editorial-card-link" href="' . h($card['href']) . '" aria-label="'
            . h($card['label'] . ' weiterlesen') . '">Weiterlesen <span aria-hidden="true">→</span></a></article></li>';
    }
    echo '</ul></section>';
}

function splitRenderEditorialHome(string $theme, array $site, array $pages, array $settings): void
{
    if ($theme === 'theme-builder') {
        require_once __DIR__ . '/split-theme-builder.php';
        splitRenderThemeBuilderHome($site, $pages, $settings);
        return;
    }
    if ($theme === 'webkirmes') {
        require_once __DIR__ . '/split-webkirmes-theme.php';
        splitRenderKirmesHome($site, $pages, $settings);
        return;
    }
    if ($theme === 'steinwerk' || $theme === 'www1991') {
        splitRenderSpecializedThemeHome($theme, $site, $pages, $settings);
        return;
    }
    $elements = splitWebsiteElementsPublic();
    $cards = [];
    $archive = [];
    if ($elements !== null && $elements['home_enabled']) {
        $cards = $elements['home_cards'];
        $archive = $elements['archive_cards'];
    } else {
        $cards = array_map('splitEditorialPageCard', array_slice(array_values(array_filter($pages,
            static fn(array $item): bool => in_array($item['role_key'], ['topic', 'project', 'collection', 'service'], true))), 0, 12));
    }
    $recentPages = array_values(array_filter($pages, static fn(array $item): bool => in_array($item['role_key'], ['post', 'project'], true)));
    usort($recentPages, static fn(array $a, array $b): int =>
        strcmp((string) ($b['modified_at'] ?? $b['published_at'] ?? ''), (string) ($a['modified_at'] ?? $a['published_at'] ?? ''))
        ?: strcmp($a['content_id'], $b['content_id']));
    $recent = array_map('splitEditorialPageCard', array_slice($recentPages, 0, 3));
    $numbered = $theme === 'zahlenforum';
    $heading = trim($settings['hero_title'] ?? '') ?: $site['site_name'];
    $description = trim($settings['hero_intro'] ?? '') ?: ($site['site_description'] ?? '');
    $heroValue = $settings['hero_image'] ?? '';
    $heroImage = splitThemeMediaUrl($heroValue, $pages);
    $heroMedia = null;
    $artText = trim($settings['hero_art_text'] ?? '');
    $artCaption = trim($settings['hero_art_caption'] ?? '');
    if ($heroImage !== null && preg_match('/\A[a-f0-9]{32}\z/D', $heroValue) === 1) {
        foreach ($pages as $item) {
            foreach ($item['public_media'] as $candidate) {
                if ($candidate['media_id'] === $heroValue) {
                    $heroMedia = $candidate;
                    break 2;
                }
            }
        }
    }
    $discover = ($settings['discover'] ?? 'on') === 'on' && $cards !== [];
    $showArchive = ($settings['discover'] ?? 'on') === 'on' && $archive !== [];
    $showRecent = ($settings['recent'] ?? 'on') === 'on' && $recent !== [];
    $target = $discover ? '#editorial-discover' : ($showArchive ? '#editorial-collections' : ($showRecent ? '#editorial-recent' : ($pages !== [] ? 'index.php?ansicht=alle' : 'suche.php')));
    echo '<div class="editorial-home editorial-home-' . h($theme) . '">';
    if (($settings['hero'] ?? 'on') === 'on') {
        echo '<section class="editorial-hero"><div class="editorial-hero-copy">';
        if (trim($settings['hero_label'] ?? '') !== '') {
            echo '<p class="editorial-kicker">' . h($settings['hero_label']) . '</p>';
        }
        echo '<h1>' . h($heading) . '</h1>';
        if (is_string($description) && trim($description) !== '') {
            echo '<p class="editorial-lead">' . h($description) . '</p>';
        }
        echo '<div class="editorial-actions"><a class="editorial-button" href="' . h($target) . '">'
            . h(trim($settings['hero_button'] ?? '') ?: 'Entdecken') . ' <span aria-hidden="true">→</span></a>'
            . '<a class="editorial-textlink" href="suche.php">Suchen <span aria-hidden="true">↗</span></a></div></div>';
        echo '<div class="editorial-hero-art"' . ($heroMedia === null && $artText === '' && $artCaption === '' ? ' aria-hidden="true"' : '') . '>';
        if ($heroMedia !== null) {
            echo splitRenderPublicMedia($heroMedia, compactCredit: true);
        } elseif ($heroImage !== null) {
            echo '<img src="' . h($heroImage) . '" alt="" fetchpriority="high">';
        } else {
            echo '<span class="editorial-art-ring ring-one"></span><span class="editorial-art-ring ring-two"></span>'
                . '<span class="editorial-art-ring ring-three"></span>'
                . ($artText === '' ? '<span class="editorial-art-mark"></span>'
                    : '<span class="editorial-art-text">' . h($artText) . '</span>');
        }
        if ($artCaption !== '') {
            echo '<p class="editorial-art-caption">' . h($artCaption) . '</p>';
        }
        echo '</div></section>';
    } else {
        echo '<h1 class="editorial-home-title">' . h($heading) . '</h1>';
    }
    if ($discover) {
        splitRenderEditorialCards($cards, trim($settings['discover_title'] ?? '') ?: ($elements['home_heading'] ?? '') ?: 'Themen entdecken',
            'editorial-discover', $numbered ? '01 · Überblick' : 'Themen', $numbered);
    }
    if ($showArchive) {
        splitRenderEditorialCards($archive, ($elements['archive_heading'] ?? '') ?: 'Sammlungen', 'editorial-collections',
            $numbered ? '02 · Vertiefung' : 'Sammlungen', $numbered);
    }
    if ($showRecent) {
        splitRenderEditorialCards($recent, trim($settings['recent_title'] ?? '') ?: 'Neue Inhalte', 'editorial-recent',
            $numbered ? '03 · Aktuell' : 'Aktuell', $numbered);
    }
    if (!$discover && !$showArchive && !$showRecent) {
        echo '<section class="editorial-section"><h2>Inhalte entdecken</h2><p>' . ($pages !== [] ? '<a href="index.php?ansicht=alle">Alle veröffentlichten Inhalte ansehen</a>' : splitL('content.none')) . '</p></section>';
    }
    echo '</div>';
}

function splitEditorialArticleHeader(array $page, ?string $theme = null): string
{
    if ($theme === 'steinwerk') {
        return '<nav class="stone-breadcrumb" aria-label="Brotkrumennavigation"><a href="index.php">Startseite</a> / '
            . '<span aria-current="page">' . h($page['title']) . '</span></nav>'
            . '<header class="stone-article-header"><p class="stone-kicker">' . h(splitContentTypeLabel($page['role_key'])) . '</p>';
    }
    if ($theme === 'webkirmes') {
        return '<nav class="kirmes-path" aria-label="Brotkrumennavigation"><a href="index.php">Startseite</a> &gt; '
            . '<span aria-current="page">' . h($page['title']) . '</span></nav>'
            . '<header class="kirmes-article-header"><p class="kirmes-section-label">' . h(splitContentTypeLabel($page['role_key'])) . '</p>';
    }
    if ($theme === 'www1991') {
        return '<nav class="hypertext-path" aria-label="Brotkrumennavigation"><a href="index.php">Startseite</a> &gt; '
            . '<span aria-current="page">' . h($page['title']) . '</span></nav>'
            . '<header class="hypertext-article-header"><p class="hypertext-label">' . h(splitContentTypeLabel($page['role_key'])) . '</p>';
    }
    return '<nav class="editorial-breadcrumb" aria-label="Brotkrumennavigation"><a href="index.php">Startseite</a> / '
        . '<span aria-current="page">' . h($page['title']) . '</span></nav>'
        . '<header class="editorial-article-header"><p class="editorial-kicker">' . h(splitContentTypeLabel($page['role_key'])) . '</p>';
}

/** Prepare editorial projections only, using the same rights-filtered published CMS pages. */
function splitSpecializedThemeContent(array $pages): array
{
    $elements = splitWebsiteElementsPublic();
    $cards = [];
    $archive = [];
    if ($elements !== null && $elements['home_enabled']) {
        $cards = $elements['home_cards'];
        $archive = $elements['archive_cards'];
    } else {
        $cards = array_map('splitEditorialPageCard', array_slice(array_values(array_filter($pages,
            static fn(array $item): bool => in_array($item['role_key'], ['service','topic','collection','project','page'], true))), 0, 12));
    }
    $recentPages = array_values(array_filter($pages, static fn(array $item): bool => in_array($item['role_key'], ['post','project'], true)));
    usort($recentPages, static fn(array $a, array $b): int =>
        strcmp((string) ($b['modified_at'] ?? $b['published_at'] ?? ''), (string) ($a['modified_at'] ?? $a['published_at'] ?? ''))
        ?: strcmp($a['content_id'], $b['content_id']));
    return ['elements'=>$elements, 'cards'=>$cards, 'archive'=>$archive,
        'recent'=>array_map('splitEditorialPageCard', array_slice($recentPages, 0, 6))];
}

function splitSpecializedThemeHeroImage(array $pages, array $settings): array
{
    $value = $settings['hero_image'] ?? '';
    $url = splitThemeMediaUrl($value, $pages);
    $media = null;
    if ($url !== null && preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1) {
        foreach ($pages as $page) {
            foreach ($page['public_media'] as $candidate) {
                if ($candidate['media_id'] === $value) {
                    $media = $candidate;
                    break 2;
                }
            }
        }
    }
    return [$url, $media];
}

function splitRenderStoneCards(array $cards, string $title, string $id, string $kicker, bool $projects = false): void
{
    if ($cards === []) return;
    echo '<section id="' . h($id) . '" class="stone-section' . ($projects ? ' stone-projects' : '')
        . '"><header class="stone-section-head"><p class="stone-kicker">' . h($kicker) . '</p><h2>'
        . h($title) . '</h2></header><ul class="stone-card-grid">';
    foreach ($cards as $card) {
        echo '<li><article class="stone-card">';
        if (is_array($card['media'] ?? null)) {
            echo splitRenderPublicMedia($card['media'], compactCredit: true, previewHref: $card['href']);
        } else { echo splitWebsiteDefaultImageHtml(); }
        echo '<h3><a href="' . h($card['href']) . '">' . h($card['label']) . '</a></h3>';
        if (is_string($card['summary'] ?? null) && trim($card['summary']) !== '') {
            echo '<p>' . h($card['summary']) . '</p>';
        }
        echo '<a class="stone-textlink" href="' . h($card['href']) . '" aria-label="' . h($card['label'] . ' weiterlesen')
            . '">Weiterlesen <span aria-hidden="true">→</span></a></article></li>';
    }
    echo '</ul></section>';
}

function splitRenderHypertextEntries(array $cards, string $title, string $id): void
{
    if ($cards === []) return;
    echo '<section id="' . h($id) . '" class="hypertext-section"><h2>' . h($title) . '</h2><ul class="hypertext-entry-list">';
    foreach ($cards as $card) {
        echo '<li><a href="' . h($card['href']) . '">' . h($card['label']) . '</a>';
        if (is_string($card['summary'] ?? null) && trim($card['summary']) !== '') {
            echo '<p>' . h($card['summary']) . '</p>';
        }
        echo '</li>';
    }
    echo '</ul></section>';
}

function splitRenderSpecializedThemeHome(string $theme, array $site, array $pages, array $settings): void
{
    $data = splitSpecializedThemeContent($pages);
    $elements = $data['elements'];
    $discover = ($settings['discover'] ?? 'on') === 'on' ? $data['cards'] : [];
    $archive = ($settings['discover'] ?? 'on') === 'on' ? $data['archive'] : [];
    $recent = ($settings['recent'] ?? 'on') === 'on' ? $data['recent'] : [];
    $heading = trim($settings['hero_title'] ?? '') ?: $site['site_name'];
    $intro = trim($settings['hero_intro'] ?? '') ?: ($site['site_description'] ?? '');
    $heroLabel = trim($settings['hero_label'] ?? '');
    $discoverTitle = trim($settings['discover_title'] ?? '') ?: ($elements['home_heading'] ?? '') ?: 'Inhalte entdecken';
    $archiveTitle = ($elements['archive_heading'] ?? '') ?: 'Sammlungen';
    $recentTitle = trim($settings['recent_title'] ?? '') ?: 'Neue Inhalte';
    $target = $discover !== [] ? '#theme-discover' : ($archive !== [] ? '#theme-archive' : ($recent !== [] ? '#theme-recent' : ($pages !== [] ? 'index.php?ansicht=alle' : 'suche.php')));
    $button = trim($settings['hero_button'] ?? '') ?: 'Inhalte entdecken';
    [$heroUrl, $heroMedia] = splitSpecializedThemeHeroImage($pages, $settings);
    $artText = trim($settings['hero_art_text'] ?? '');
    $artCaption = trim($settings['hero_art_caption'] ?? '');
    if ($theme === 'steinwerk') {
        echo '<div class="stone-home">';
        if (($settings['hero'] ?? 'on') === 'on') {
            echo '<section class="stone-hero"><div class="stone-hero-copy">';
            if ($heroLabel !== '') echo '<p class="stone-kicker">' . h($heroLabel) . '</p>';
            echo '<h1>' . h($heading) . '</h1>';
            if ($intro !== '') echo '<p class="stone-intro">' . h($intro) . '</p>';
            echo '<div class="stone-actions"><a class="stone-button" href="' . h($target) . '">' . h($button)
                . '</a><a class="stone-textlink" href="suche.php">Suchen <span aria-hidden="true">→</span></a></div></div>'
                . '<div class="stone-stage">';
            if ($heroMedia !== null) {
                echo splitRenderPublicMedia($heroMedia, compactCredit: true);
            } elseif ($heroUrl !== null) {
                echo '<img src="' . h($heroUrl) . '" alt="" fetchpriority="high">';
            } else {
                echo '<div class="stone-artwork" aria-hidden="true"><span></span><span></span><span></span><span></span></div>';
            }
            if ($artText !== '' || $artCaption !== '') echo '<p class="stone-stage-caption">' . h(trim($artText . ' ' . $artCaption)) . '</p>';
            echo '</div></section>';
        } else {
            echo '<h1>' . h($heading) . '</h1>';
        }
        splitRenderStoneCards($discover, $discoverTitle, 'theme-discover', 'Überblick');
        splitRenderStoneCards($archive, $archiveTitle, 'theme-archive', 'Sammlungen', true);
        splitRenderStoneCards($recent, $recentTitle, 'theme-recent', 'Aktuell', true);
        if ($discover === [] && $archive === [] && $recent === []) echo '<p>' . ($pages !== [] ? '<a class="stone-textlink" href="index.php?ansicht=alle">Alle veröffentlichten Inhalte ansehen</a>' : splitL('content.none')) . '</p>';
        echo '</div>';
        return;
    }
    echo '<div class="hypertext-home"><header class="hypertext-hero"><h1>' . h($heading) . '</h1>';
    if (($settings['hero'] ?? 'on') === 'on') {
        if ($heroLabel !== '') echo '<p class="hypertext-label">' . h($heroLabel) . '</p>';
        if ($intro !== '') echo '<p class="hypertext-intro">' . h($intro) . '</p>';
        if ($heroMedia !== null) {
            echo splitRenderPublicMedia($heroMedia, compactCredit: true);
        } elseif ($heroUrl !== null) {
            echo '<figure><img src="' . h($heroUrl) . '" alt="" loading="lazy" decoding="async"></figure>';
        }
        if ($artText !== '' || $artCaption !== '') echo '<p>' . h(trim($artText . ' ' . $artCaption)) . '</p>';
    }
    echo '<p class="hypertext-actions"><a href="' . h($target) . '">' . h($button) . '</a>'
        . '<a href="suche.php">Suche</a>' . ($pages !== [] ? '<a href="index.php?ansicht=alle">Alle veröffentlichten Inhalte</a>' : '') . '</p></header>'
        . '<div class="hypertext-index"><nav class="hypertext-directory" aria-label="Inhaltsverzeichnis"><h2>Inhaltsverzeichnis</h2><ul>';
    if ($discover !== []) echo '<li><a href="#theme-discover">' . h($discoverTitle) . '</a></li>';
    if ($archive !== []) echo '<li><a href="#theme-archive">' . h($archiveTitle) . '</a></li>';
    if ($recent !== []) echo '<li><a href="#theme-recent">' . h($recentTitle) . '</a></li>';
    echo ($pages !== [] ? '<li><a href="index.php?ansicht=alle">Alle Inhalte</a></li>' : '') . '<li><a href="suche.php">Suche</a></li></ul></nav><div>';
    splitRenderHypertextEntries($discover, $discoverTitle, 'theme-discover');
    splitRenderHypertextEntries($archive, $archiveTitle, 'theme-archive');
    splitRenderHypertextEntries($recent, $recentTitle, 'theme-recent');
    if ($discover === [] && $archive === [] && $recent === []) echo '<p>' . ($pages !== [] ? '<a href="index.php?ansicht=alle">Veröffentlichte Inhalte ansehen</a>' : splitL('content.none')) . '</p>';
    echo '</div></div></div>';
}