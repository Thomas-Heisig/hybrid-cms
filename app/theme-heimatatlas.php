<?php
declare(strict_types=1);

namespace HybridCms\Heimatatlas;

/**
 * Opt-in editorial atlas renderer. No persistence, private-data lookup, invented
 * geography, media selection or rights override. Content and links are supplied
 * by existing public projections, editor preview or guarded site adapters.
 */
function active(): bool
{
    return ($GLOBALS['cmsHeimatatlasTemplate'] ?? null) === true;
}

function viewKind(bool $home, ?array $content, string $script): string
{
    if ($home) { return 'home'; }
    $legacy = \HybridCms\Zeitspuren\viewKind(false, $content, $script);
    if ($script === 'workshop.php') { return 'workshop'; }
    $type = $content['type'] ?? $content['role'] ?? '';
    if (in_array($type, ['source', 'chapter', 'topic', 'category', 'place', 'chronology', 'navigation', 'collection'], true)) {
        return $type;
    }
    return $legacy;
}

/** Neutral line-art brand mark, not a depiction of an actual historic site. */
/** These two fixed, decorative program assets are not editorial media or source photos. */
function decorativeAsset(string $name): ?array
{
    $sizes = ['heimatatlas-bildmarke.webp'=>[240,106],'heimatatlas-landschaft.webp'=>[1024,234]];
    if (!isset($sizes[$name]) || !function_exists('starterRegularLocalFile')) { return null; }
    $relative = 'assets/design/' . $name;
    if (!\starterRegularLocalFile(dirname(__DIR__) . '/public/' . $relative)) { return null; }
    return ['src'=>$relative,'width'=>$sizes[$name][0],'height'=>$sizes[$name][1]];
}

function mark(): string
{
    $mark = decorativeAsset('heimatatlas-bildmarke.webp');
    if ($mark !== null) {
        return '<img class="atlas-mark" src="' . \h($mark['src']) . '" width="' . $mark['width']
            . '" height="' . $mark['height'] . '" alt="" aria-hidden="true" decoding="async">';
    }
    return '<svg class="atlas-mark" viewBox="0 0 84 44" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M3 39h78M16 38V16m-7 11 7-5 8 6M16 15C4 18 2 7 11 7 12-1 24 2 24 10 34 9 35 22 24 23M37 38V22l12-10 12 10v16M49 12V5m-6 7h12M45 38v-9h8v9M34 22l15-12 15 12M62 38V27l8-6 8 6v11M68 38v-7h4v7"/>'
        . '</svg>';
}

/** Trusted $links is the existing server-side navigation projection. */
function header(string $name, string $links, bool $sticky): void
{
    echo '<header class="header atlas-header"' . ($sticky ? ' data-sticky="true"' : '') . '>'
        . '<a class="brand atlas-brand" href="index.php">' . '<span class="atlas-brand-emblem">' . mark() . '</span><span class="atlas-brand-name">' . \h($name) . '</span></a>'
        . '<nav class="public-nav atlas-desktop" aria-label="Öffentliche Bereiche">' . $links . '</nav>'
        . '<details class="atlas-menu"><summary><span aria-hidden="true">☰</span> Menü</summary>'
        . '<nav aria-label="Öffentliche Bereiche">' . $links . '</nav></details>'
        . searchForm()
        . '</header>';
}

function searchForm(): string
{
    if (getenv('CMS_STATIC_EXPORT') === '1') { return ''; }
    if (function_exists('hybridCmsSiteRouteVisible') && !\hybridCmsSiteRouteVisible('search', \starterStorage())) { return ''; }
    return '<form class="atlas-search" action="suche" method="get" role="search">'
        . '<label for="atlas-site-search" class="atlas-visually-hidden">Website durchsuchen</label>'
        . '<input id="atlas-site-search" name="q" type="search" maxlength="160" placeholder="Website durchsuchen …">'
        . '<button type="submit" aria-label="Suchen"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg></button></form>'
        . '<a class="atlas-search-compact" href="suche" aria-label="Suche öffnen">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m15.5 15.5 5 5"/></svg></a>';
}

function openView(string $kind): void
{
    $diagnostic = getenv('CMS_STATIC_EXPORT') === '1' ? '' : ' data-cms-template="heimatatlas:' . \h($kind) . '"';
    echo '<div class="atlas-view atlas-view--' . \h($kind) . '"' . $diagnostic . '>';
    if (in_array($kind, ['topics','topic','category','chronology','archive','collections','workshop','search','source','collection'], true)) {
        $landscape = decorativeAsset('heimatatlas-landschaft.webp');
        if ($landscape !== null) {
            echo '<img class="atlas-masthead-engraving" src="' . \h($landscape['src']) . '" width="' . $landscape['width']
                . '" height="' . $landscape['height'] . '" alt="" aria-hidden="true" decoding="async">';
        }
    }
}

function closeView(): void
{
    echo '</div>';
}

/** Real template slots with stable structural order, no new data or content source. */
function home(callable $hero, callable $discovery, callable $recent, callable $more): void
{
    echo '<div class="atlas-home"><section class="atlas-hero" aria-label="Einstieg">';
    $hero();
    echo '</section><section class="atlas-discovery" aria-label="Entdecken">';
    $discovery();
    echo '</section><section class="atlas-recent" aria-label="Aktuelle Inhalte">';
    $recent();
    echo '</section><section class="atlas-more" aria-label="Weitere Inhalte">';
    $more();
    echo '</section></div>';
}

/** Portable fixture/home for installations without a site-specific homepage. */
function neutralHome(\StarterStorage $store, array $pages, array $structured, array $topics): void
{
    home(
        static function () use ($store): void {
            echo '<div class="atlas-hero-copy"><p class="eyebrow">Digitaler Wissensatlas</p><h1>'
                . \h($store->name()) . '</h1><p class="lead">Entdecken Sie veröffentlichte Inhalte, Themen und Quellen.</p>'
                . '<p><a class="public-button" href="topics.php">Themen entdecken <span aria-hidden="true">→</span></a></p></div>';
        },
        static function () use ($topics): void {
            echo '<h2 class="atlas-section-heading">Auf Spurensuche</h2>';
            if ($topics === []) { echo '<p class="public-empty">Keine Themen veröffentlicht.</p>'; return; }
            echo '<ul class="public-card-grid atlas-card-grid">';
            foreach ($topics as $topic) {
                echo '<li>' . \cmsCardLink('topics.php?slug=' . rawurlencode($topic->slug), $topic->title, $topic->summary, '', \cmsCardStructuredImage($topic)) . '</li>';
            }
            echo '</ul>';
        },
        static function () use ($store, $pages): void {
            echo '<h2 class="atlas-section-heading">Neu und aktuell</h2>';
            if ($pages === []) { echo '<p class="public-empty">Keine Inhalte veröffentlicht.</p>'; return; }
            echo '<ul class="public-card-grid atlas-card-grid">';
            foreach ($pages as $page) {
                $full = $store->publicPage($page['slug']) ?? $page;
                echo '<li>' . \cmsCardLink('index.php?seite=' . rawurlencode($page['slug']), $page['title'], $page['excerpt'], '', \cmsCardClassicImage($full)) . '</li>';
            }
            echo '</ul>';
        },
        static function () use ($structured): void {
            if ($structured === []) { return; }
            echo '<h2 class="atlas-section-heading">Weitere Inhalte</h2><ul class="public-card-grid atlas-card-grid">';
            foreach ($structured as $item) {
                echo '<li>' . \cmsCardLink('structured.php?slug=' . rawurlencode($item->slug), $item->title, $item->summary, $item->type->label(), \cmsCardStructuredImage($item)) . '</li>';
            }
            echo '</ul>';
        },
    );
}

/** Three-column long reading form. Existing source headings are real links; no
 * invented bibliography, claims about source quality or publication of private media. */
function article(array $page, string $extraImage, string $eyebrow): void
{
    $format = (string)($page['body_format'] ?? 'plain');
    $body = (string)($page['body'] ?? '');
    $blocks = $format === 'structured' ? \documentBlocks($body) : [];
    $contents = $format === 'structured' ? \cmsReadingContents($blocks) : '';
    $sourceHeadings = array_values(array_filter($blocks, static fn(array $block): bool =>
        ($block['kind'] ?? '') === 'heading' && preg_match('/\b(Quellen|Literatur|Belege|Nachweise|Bibliografie)\b/ui', (string)($block['text'] ?? '')) === 1));
    echo '<article class="atlas-article cms-reading-article">';
    if ($contents !== '') { echo '<aside class="atlas-article-toc cms-reading-toc">' . $contents . '</aside>'; }
    echo '<div class="atlas-article-main">';
    \cmsReadingHeader($page, $eyebrow);
    if ($extraImage !== '') { echo '<div class="cms-reading-feature">' . $extraImage . '</div>'; }
    elseif ($format === 'structured') { echo \cmsReadingFeature($blocks); }
    echo '<div class="article-body">' . ($format === 'structured'
        ? implode('', array_map(\renderDocumentBlock(...), $blocks))
        : \renderBody($body, $format)) . '</div></div>';
    echo '<aside class="atlas-article-sources" aria-label="Quellenlage"><h2>Quellenlage</h2>';
    if ($sourceHeadings === []) {
        echo '<p>In diesem Beitrag ist kein gesonderter Quellenabschnitt ausgewiesen.</p>';
    } else {
        echo '<p>Quellen- und Nachweisabschnitte dieser Fassung:</p><ul>';
        foreach ($sourceHeadings as $heading) {
            echo '<li><a href="#' . \h($heading['anchor']) . '">' . \h($heading['text']) . '</a></li>';
        }
        echo '</ul>';
    }
    echo '</aside></article>';
}
