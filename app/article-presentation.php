<?php
declare(strict_types=1);

/** Presentation of an already authorized/public article; no data queries or writes. */
function cmsReadingHeader(array $page, string $eyebrow = ''): void
{
    echo '<header class="cms-reading-header">';
    if ($eyebrow !== '') {
        echo '<p class="eyebrow">' . h($eyebrow) . '</p>';
    }
    echo '<h1>' . h((string)$page['title']) . '</h1>';
    if (function_exists('HybridCms\\ClassicMetadata\\date')) {
        $date = \HybridCms\ClassicMetadata\date($page);
        if ($date !== null) {
            echo '<p class="article-publication-date">Erstveröffentlicht am <time datetime="' . h($date) . '">'
                . h(\HybridCms\ClassicMetadata\displayDate($page) ?? '') . '</time></p>';
        }
    }
    $intro = trim((string)($page['excerpt'] ?? ''));
    if ($intro !== '') {
        echo '<p class="lead">' . h($intro) . '</p>';
    }
    if (getenv('CMS_STATIC_EXPORT') !== '1') {
        echo '<nav class="cms-reading-jumps" aria-label="Zusatzinformationen" hidden></nav>';
    }
    echo '</header>';
}

/** Reuse the ordinary rights-aware image renderer. Do not select hidden or decorative media. */
function cmsReadingFeature(array &$blocks): string
{
    $index = ($blocks[0]['kind'] ?? '') === 'heading' ? 1 : 0;
    $block = $blocks[$index] ?? [];
    $kind = $block['kind'] ?? '';
    if (!in_array($kind, ['image', 'media-image'], true)
        || ($block['decorative'] ?? false) || ($block['purpose'] ?? '') === 'decorative') {
        return '';
    }
    $image = renderDocumentBlock($block);
    // Missing, withheld, or broken media remains in its original position.
    if (!str_contains($image, '<img ') || str_contains($image, 'image-placeholder') || str_contains($image, 'bildplatzhalter') || str_contains($image, 'media-unavailable')) {
        return '';
    }
    $heading = $index === 1 ? renderDocumentBlock($blocks[0]) : '';
    array_splice($blocks, 0, $index + 1);
    return '<div class="cms-reading-feature article-body">' . $heading . $image . '</div>';
}

/** Informative image blocks, including withheld placeholders, keep their original meaning. */
function cmsReadingHasInformativeImage(string $body, string $format): bool
{
    if ($format !== 'structured') { return false; }
    foreach (documentBlocks($body) as $block) {
        if (in_array($block['kind'], ['image', 'media-image'], true)
            && !($block['decorative'] ?? false) && ($block['purpose'] ?? '') !== 'decorative') {
            return true;
        }
    }
    return false;
}

/** Headings and their existing anchors are never changed by presentation. */
function cmsReadingContents(array $blocks): string
{
    $headings = array_values(array_filter($blocks, static fn(array $block): bool => $block['kind'] === 'heading'));
    if (count($headings) < 2) {
        return '';
    }
    $static = getenv('CMS_STATIC_EXPORT') === '1';
    $markup = ($static ? '' : '<details class="cms-reading-details" open><summary>In diesem Beitrag</summary>')
        . '<nav class="contents-nav" aria-label="Inhaltsverzeichnis">'
        . ($static ? '<strong>In diesem Beitrag</strong>' : '') . '<ol>';
    foreach ($headings as $heading) {
        $markup .= '<li><a href="#' . h($heading['anchor']) . '">' . h($heading['text']) . '</a></li>';
    }
    return $markup . '</ol></nav>' . ($static ? '' : '</details>');
}

function cmsReadingNarrative(string $body, string $format, bool $promoteFeature = true): string
{
    if ($format !== 'structured') {
        return '<div class="cms-reading-layout"><div class="article-body">' . renderBody($body, $format) . '</div></div>';
    }
    $blocks = documentBlocks($body);
    $contents = cmsReadingContents($blocks);
    $feature = $promoteFeature ? cmsReadingFeature($blocks) : '';
    $bodyMarkup = implode('', array_map(renderDocumentBlock(...), $blocks));
    // Keep source sequence: feature is the first content block, optionally introduced by its heading.
    return $feature . '<div class="cms-reading-layout' . ($contents !== '' ? ' cms-reading-layout--toc' : '') . '">'
        . ($contents === '' ? '' : '<aside class="cms-reading-toc">' . $contents . '</aside>')
        . '<div class="article-body">' . $bodyMarkup . '</div></div>';
}

function cmsReadingArticle(array $page, string $extraImage = '', string $eyebrow = ''): void
{
    echo '<article><div class="cms-reading-article">';
    cmsReadingHeader($page, $eyebrow !== '' ? $eyebrow : (($page['type'] ?? '') === 'post' ? 'Beitrag' : ''));
    if ($extraImage !== '') {
        echo '<div class="cms-reading-feature">' . $extraImage . '</div>';
    }
    echo cmsReadingNarrative((string)$page['body'], (string)($page['body_format'] ?? 'plain'), $extraImage === '');
    echo '</div></article>';
}

/** Format only known complete dates. Preserve year/range/uncertainty without falsely asserting precision. */
function cmsReadingDateLabel(string $date): string
{
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts)
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        return $parts[3] . '.' . $parts[2] . '.' . $parts[1];
    }
    if (preg_match('/\A(\d{4})\/(\d{4})\z/D', $date, $parts)) {
        return $parts[1] . '–' . $parts[2];
    }
    return $date;
}

function cmsReadingTimelineEntry(string $date, string $url, string $title): string
{
    $datetime = preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/D', $date, $parts) === 1
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
    $label = h(cmsReadingDateLabel($date));
    $time = $datetime ? '<time datetime="' . h($date) . '">' . $label . '</time>'
        : '<span class="cms-timeline-date">' . $label . '</span>';
    return '<li>' . $time . '<a href="' . h($url) . '">' . h($title) . '</a></li>';
}

/** All entries are kept, but the list remains a clear linear sequence. Undated relations are separate. */
function cmsReadingTimeline(array $dated, array $undated, string $allUrl = ''): string
{
    if ($dated === [] && $undated === []) { return ''; }
    $html = '<section class="public-section article-chronology cms-reading-timeline" aria-labelledby="article-chronology">'
        . '<h2 id="article-chronology">Chronologie zum Thema</h2>';
    if ($dated !== []) {
        $initial = array_slice($dated, 0, 6);
        $rest = array_slice($dated, 6);
        $html .= '<ol>' . implode('', $initial) . '</ol>';
        if ($rest !== []) {
            // Keep the complete sequence accessible with no JavaScript.
            $html .= '<details class="cms-timeline-more"><summary>Weitere ' . count($rest)
                . ' Stationen anzeigen</summary><ol start="7">' . implode('', $rest) . '</ol></details>';
        }
    }
    if ($undated !== []) {
        $html .= '<details class="cms-timeline-undated"><summary>Zugeordnete Inhalte ohne Datum ('
            . count($undated) . ')</summary><ul>' . implode('', $undated) . '</ul></details>';
    }
    if ($allUrl !== '') { $html .= '<p><a href="' . h($allUrl) . '">Vollständige Chronologie zu diesem Beitrag</a></p>'; }
    return $html . '</section>';
}
