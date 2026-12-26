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
    if (function_exists('HybridCms\\Heimatatlas\\active') && \HybridCms\Heimatatlas\active()) {
        \HybridCms\Heimatatlas\article($page, $extraImage, $eyebrow);
        return;
    }
    echo '<article><div class="cms-reading-article">';
    cmsReadingHeader($page, $eyebrow);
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

/** A single rights-aware card image decision. An unavailable explicit reference is
 * intentionally distinct from no reference: it cannot be silently replaced. */
function cmsCardReference(string $reference, string $alt = ''): array
{
    if ($reference === '') { return ['kind'=>'none']; }
    if (preg_match('/\Amedia:([1-9][0-9]{0,8})\z/D', $reference, $match) === 1) {
        $id = (int)$match[1];
    } elseif (\HybridCms\LocalImages\accepts($reference)) {
        $id = function_exists('hybridCmsSiteManagedLocalImageId')
            ? hybridCmsSiteManagedLocalImageId($reference) : null;
        if ($id === null) {
            if (function_exists('hybridCmsSiteLocalImageAvailable') && !hybridCmsSiteLocalImageAvailable($reference)) {
                return ['kind'=>'unavailable'];
            }
            $root = realpath(dirname(__DIR__) . '/public');
            $file = $root === false ? '' : $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $reference);
            return $file !== '' && is_file($file) && !is_link($file) && realpath($file) === $file
                ? ['kind'=>'local', 'src'=>$reference, 'alt'=>$alt] : ['kind'=>'unavailable'];
        }
    } else {
        return ['kind'=>'unavailable'];
    }
    $item = is_int($id) && $id > 0 ? \HybridCms\Media\publicItem(starterStorage(), $id) : null;
    if ($item === null || !str_starts_with($item['mimeType'], 'image/')) { return ['kind'=>'unavailable']; }
    $image = ['kind'=>'media', 'id'=>$id];
    if (!cmsCardMediaReuseAllowed($item)) { $image['card_reuse'] = false; }
    return $image;
}

/** Explicit unknown photographer AND original licence markers are not a
 * verified reusable cover. This is separate from editorial body publication. */
function cmsCardMediaReuseAllowed(array $item): bool
{
    $unknownCreator = mb_stripos((string)($item['creator'] ?? ''), 'Fotograf nicht ausgewiesen', 0, 'UTF-8') !== false;
    $unknownLicense = mb_stripos((string)($item['license'] ?? ''), 'Lizenz im Original nicht ausgewiesen', 0, 'UTF-8') !== false;
    return !($unknownCreator && $unknownLicense);
}

/** Image blocks are examined semantically, not by arbitrary URL/title regex. */
function cmsCardNarrativeImage(string $body, string $format, ?callable $resolve = null): array
{
    if ($format !== 'structured') { return ['kind'=>'none']; }
    $resolve ??= 'cmsCardReference';
    $withheld = false;
    foreach (documentBlocks($body) as $block) {
        $candidate = null;
        if ($block['kind'] === 'media-image' && !$block['decorative']) {
            $candidate = $resolve('media:' . $block['media_id'], '');
        } elseif ($block['kind'] === 'image' && $block['purpose'] === 'informative') {
            $candidate = $resolve($block['src'], $block['alt']);
        }
        if ($candidate === null) { continue; }
        if (($candidate['card_reuse'] ?? true) === false) {
            $withheld = true;
            continue;
        }
        return $candidate;
    }
    return ['kind'=>$withheld ? 'unavailable' : 'none'];
}

/** A neutral cover resolution for classic pages, including explicit image fields. */
function cmsCardClassicImage(array $page, ?callable $resolve = null): array
{
    $resolve ??= 'cmsCardReference';
    $image = $resolve((string)($page['image'] ?? ''), '');
    return $image['kind'] !== 'none' ? $image
        : cmsCardNarrativeImage((string)($page['body'] ?? ''), (string)($page['body_format'] ?? 'plain'), $resolve);
}

function cmsCardStructuredImage(\HybridCms\Content\StructuredItem $item, ?callable $resolve = null): array
{
    $resolve ??= 'cmsCardReference';
    $image = $resolve($item->image, '');
    if ($image['kind'] !== 'none') { return $image; }
    $body = $item->body;
    if (function_exists('HybridCms\\Chronology\\readable')) { $body = \HybridCms\Chronology\readable($body)['content']; }
    if (function_exists('HybridCms\\Research\\readable')) { $body = \HybridCms\Research\readable($body)['content']; }
    return cmsCardNarrativeImage($body, structuredNarrativeFormat($item), $resolve);
}

/** The descriptor is generated only by the public resolver; credit is emitted once. */
function cmsCardImageMarkup(array $image, string $class = 'public-card-image'): string
{
    $kind = ($image['card_reuse'] ?? true) === false ? 'unavailable' : $image['kind'];
    if ($kind === 'media') {
        $markup = \HybridCms\Media\imageMarkup((int)$image['id'], $class, false);
        if ($markup !== '') { return $markup . \HybridCms\Media\publicCredit((int)$image['id']) . cmsCardRelatedImageNote($image); }
        $kind = 'unavailable';
    }
    if ($kind === 'local' || $kind === 'illustration') {
        $markup = '<img class="' . h($class) . '" src="' . h($image['src']) . '" alt="" width="640" height="320" loading="lazy" decoding="async">';
        return $markup . ($kind === 'illustration' ? '<span class="cms-card-image-note">Themenillustration · kein Bildbeleg</span>' : '') . cmsCardRelatedImageNote($image);
    }
    if (function_exists('hybridCmsSiteCardEmptyMarkup')) { return hybridCmsSiteCardEmptyMarkup($kind, $class); }
    return '<span class="' . h($class) . ' public-card-image--empty" aria-hidden="true"></span>'
        . '<span class="cms-card-image-note">' . ($kind === 'unavailable' ? 'Bild derzeit nicht verfügbar' : 'Kein Bild hinterlegt') . '</span>';
}

function cmsCardRelatedImageNote(array $image): string
{
    return !empty($image['related']) ? '<span class="cms-card-image-note">Bild aus verknüpftem Beitrag · kein eigener Bildbeleg</span>' : '';
}

/** Shared semantic card; caller retains the list, filter and route semantics. */
function cmsCardLink(string $url, string $title, string $excerpt, string $label, array $image, string $action = 'Inhalt ansehen →', bool $external = false): string
{
    return '<a href="' . h($url) . '"' . ($external ? ' rel="noopener"' : '') . '>'
        . cmsCardImageMarkup($image)
        . ($label === '' ? '' : '<p class="eyebrow">' . h($label) . '</p>')
        . '<span class="public-card-title">' . h($title) . '</span>'
        . ($excerpt === '' ? '' : '<p class="public-card-excerpt">' . h($excerpt) . '</p>')
        . '<span class="public-card-link">' . h($action) . '</span></a>';
}
