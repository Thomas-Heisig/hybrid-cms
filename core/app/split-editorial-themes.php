<?php
declare(strict_types=1);

/** Two editorial layouts; they consume only the shared public CMS projection. */
function splitEditorialTheme(string|null $theme): bool
{
    return in_array($theme, ['zahlenforum', 'werkportraet'], true);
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
        }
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
    $target = $discover ? '#editorial-discover' : ($showArchive ? '#editorial-collections' : ($showRecent ? '#editorial-recent' : 'index.php?ansicht=alle'));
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
        echo '<section class="editorial-section"><h2>Inhalte entdecken</h2><p><a href="index.php?ansicht=alle">Alle veröffentlichten Inhalte ansehen</a></p></section>';
    }
    echo '</div>';
}

function splitEditorialArticleHeader(array $page): string
{
    return '<nav class="editorial-breadcrumb" aria-label="Brotkrumennavigation"><a href="index.php">Startseite</a> / '
        . '<span aria-current="page">' . h($page['title']) . '</span></nav>'
        . '<header class="editorial-article-header"><p class="editorial-kicker">' . h(splitContentTypeLabel($page['role_key'])) . '</p>';
}
