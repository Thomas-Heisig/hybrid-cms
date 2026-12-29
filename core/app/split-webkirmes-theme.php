<?php
declare(strict_types=1);

/** A late-1990s portal with genuine content boxes and an accessible directory. */
function splitRenderKirmesCards(array $cards, string $title, string $id, string $color): void
{
    if ($cards === []) return;
    echo '<section id="' . h($id) . '" class="kirmes-box kirmes-box--' . h($color) . '"><h2>' . h($title)
        . '</h2><ul class="content-list kirmes-card-grid">';
    foreach ($cards as $card) {
        echo '<li><article class="kirmes-card">';
        if (is_array($card['media'] ?? null)) {
            echo splitRenderPublicMedia($card['media'], compactCredit: true, previewHref: $card['href']);
        } else { echo splitWebsiteDefaultImageHtml(); }
        echo '<h3><span aria-hidden="true" class="kirmes-pixel"></span><a href="' . h($card['href']) . '">' . h($card['label']) . '</a></h3>';
        if (is_string($card['summary'] ?? null) && trim($card['summary']) !== '') echo '<p>' . h($card['summary']) . '</p>';
        echo '<a class="kirmes-more" href="' . h($card['href']) . '" aria-label="' . h($card['label'] . ' weiterlesen') . '">Weiterlesen &gt;</a></article></li>';
    }
    echo '</ul></section>';
}

function splitRenderKirmesHome(array $site, array $pages, array $settings): void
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
    echo '<div class="kirmes-home"><header class="kirmes-masthead"><div class="kirmes-banner">'
        . '<span class="kirmes-pixel-star" aria-hidden="true">✦</span><div>';
    if (($settings['hero'] ?? 'on') === 'on' && $heroLabel !== '') echo '<p class="kirmes-eyebrow">' . h($heroLabel) . '</p>';
    echo '<h1>' . h($heading) . '</h1></div><span class="kirmes-pixel-star" aria-hidden="true">✦</span></div>';
    if (($settings['hero'] ?? 'on') === 'on') {
        echo '<div class="kirmes-welcome"><div>';
        if ($intro !== '') echo '<p>' . h($intro) . '</p>';
        echo '<p><a class="kirmes-button" href="' . h($target) . '">' . h($button) . ' &gt;</a></p></div>';
        if ($heroMedia !== null) echo splitRenderPublicMedia($heroMedia, compactCredit: true);
        elseif ($heroUrl !== null) echo '<figure><img src="' . h($heroUrl) . '" alt="" decoding="async"></figure>';
        else echo '<div class="kirmes-sticker" aria-hidden="true"><span>WWW</span><span>★ ★ ★</span></div>';
        if ($artText !== '' || $artCaption !== '') echo '<p class="kirmes-art-caption">' . h(trim($artText . ' ' . $artCaption)) . '</p>';
        echo '</div>';
    }
    echo '</header><div class="kirmes-layout"><aside class="kirmes-sidebar"><nav aria-label="Inhaltsverzeichnis" class="kirmes-box kirmes-box--blue"><h2>Wegweiser</h2><ul>';
    if ($discover !== []) echo '<li><a href="#theme-discover">' . h($discoverTitle) . '</a></li>';
    if ($archive !== []) echo '<li><a href="#theme-archive">' . h($archiveTitle) . '</a></li>';
    if ($recent !== []) echo '<li><a href="#theme-recent">' . h($recentTitle) . '</a></li>';
    echo ($pages !== [] ? '<li><a href="index.php?ansicht=alle">Alle Inhalte</a></li>' : '') . '<li><a href="suche.php">Suche</a></li></ul></nav>'
        . '<div class="kirmes-sidebar-badges" aria-hidden="true"><span>HTML</span><span>WWW</span><span>LINKS</span></div></aside><div class="kirmes-content">';
    splitRenderKirmesCards($discover,$discoverTitle,'theme-discover','green');
    splitRenderKirmesCards($archive,$archiveTitle,'theme-archive','orange');
    splitRenderKirmesCards($recent,$recentTitle,'theme-recent','pink');
    if ($discover === [] && $archive === [] && $recent === []) echo '<section class="kirmes-box kirmes-box--green"><h2>Inhalte entdecken</h2><p>' . ($pages !== [] ? '<a href="index.php?ansicht=alle">Veröffentlichte Inhalte ansehen</a>' : splitL('content.none')) . '</p></section>';
    echo '</div></div></div>';
}