<?php
declare(strict_types=1);

namespace HybridCms\Zeitspuren;

/**
 * Opt-in, neutral templates. The CMS remains responsible for routing, authorization,
 * publication, media rights and content. This module has no storage or write operations.
 */
function selected(?string $preview = null): bool
{
    return \HybridCms\Design\selected($preview)['key'] === 'zeitspuren';
}

function active(): bool
{
    return ($GLOBALS['cmsZeitspurenTemplate'] ?? null) === true;
}

function viewKind(bool $home, ?array $content, string $script): string
{
    if ($home) { return 'home'; }
    $custom = $content['editorial_custom_type'] ?? '';
    // Only explicit editorial metadata can turn a record into a biography.
    if (in_array($custom, ['person','biografie','biography'], true)) { return 'biography'; }
    if ($content !== null && isset($content['body']) && is_string($content['body'])) {
        if (class_exists(\HybridCms\Content\StructuredItem::class)
            && function_exists('HybridCms\\Chronology\\readable')
            && isset($content['type']) && $content['type'] === 'reference'
            && (\HybridCms\Chronology\readable($content['body'])['meta']['kind'] ?? '') === 'place') {
            return 'place';
        }
    }
    return match ($script) {
        'chronologie.php' => 'chronology',
        'topics.php' => 'topics',
        'bilderbibliothek.php' => 'archive',
        'structured.php' => $content !== null ? 'article' : 'collections',
        'suche.php', 'suche' => 'search',
        'contact.php' => 'contact',
        default => $content !== null ? 'article' : 'page',
    };
}

function label(string $kind): string
{
    return match ($kind) {
        'home' => 'Entdeckungsraum',
        'biography' => 'Lebensgeschichte',
        'place' => 'Ort und Geschichte',
        'chronology' => 'Zeitreise',
        'topics' => 'Themenwelten',
        'archive' => 'Dokumente und Bildquellen',
        'collections' => 'Sammlungen',
        'search' => 'Entdecken und finden',
        'contact' => 'Kontakt',
        'article' => 'Lesen und entdecken',
        default => 'Wissen und Dokumentation',
    };
}

/** $links comes exclusively from the existing trusted server-side navigation renderer. */
function header(string $name, string $links, bool $sticky): void
{
    echo '<header class="header zeitspuren-header"' . ($sticky ? ' data-sticky="true"' : '') . '>'
        . '<a class="brand zeitspuren-brand" href="index.php"><svg aria-hidden="true" class="zeitspuren-mark" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3.75h10l4 4v12.5H5z"/><path d="M15 4v4h4M8 12h8M8 16h8"/></svg>'
        . \h($name) . '</a><nav class="public-nav zeitspuren-desktop" aria-label="Öffentliche Bereiche">' . $links
        . '</nav><details class="zeitspuren-menu"><summary><span aria-hidden="true">☰</span> Menü</summary>'
        . '<nav aria-label="Öffentliche Bereiche">' . $links . '</nav></details></header>';
}

function openView(string $kind, ?array $content = null): void
{
    echo '<div class="zeitspuren-view zeitspuren-view--' . \h($kind) . '" data-cms-template="zeitspuren:' . \h($kind) . '">';
    if ($kind !== 'home') {
        echo '<div class="zeitspuren-context"><span>' . \h(label($kind))
            . '</span><a href="index.php">Startseite</a></div>';
    }
    if (in_array($kind, ['biography', 'place'], true) && isset($content['body'])
        && is_string($content['body']) && \HybridCms\Chronology\hasBlock($content['body'])) {
        $meta = \HybridCms\Chronology\readable($content['body'])['meta'];
        $date = (string)($meta['event_date'] ?? '');
        $place = (string)($meta['place'] ?? '');
        if ($date !== '' || $place !== '') {
            echo '<aside class="zeitspuren-origin" aria-label="Zeitlicher und örtlicher Bezug"><dl>';
            if ($date !== '') { echo '<dt>Datierung</dt><dd>' . \h($date) . '</dd>'; }
            if ($place !== '') { echo '<dt>Ortsbezug</dt><dd>' . \h($place) . '</dd>'; }
            echo '<dt>Quelle</dt><dd>' . \h(($meta['source'] ?? '') !== '' ? $meta['source'] : 'Nicht dokumentiert') . '</dd></dl></aside>';
        }
    }
}

function closeView(): void
{
    echo '</div>';
}

/** Stable homepage slots; private installations pass their own published editorial projections. */
function home(callable $hero, callable $topics, callable $recent, callable $discovery): void
{
    echo '<div class="zeitspuren-portal">';
    echo '<section class="zeitspuren-hero" aria-label="Willkommen">'; $hero(); echo '</section>';
    echo '<section class="zeitspuren-themes" aria-label="Themenwelten">'; $topics(); echo '</section>';
    echo '<section class="zeitspuren-recent" aria-label="Neu und aktuell">'; $recent(); echo '</section>';
    echo '<section class="zeitspuren-explore" aria-label="Weitere Entdeckungen">'; $discovery(); echo '</section>';
    echo '</div>';
}

/** Linked cards remain ordinary, accessible links, not script-only tiles. */
function cards(array $cards, string $label): void
{
    if ($cards === []) { return; }
    echo '<ul class="public-card-grid zeitspuren-bento" aria-label="' . \h($label) . '">';
    foreach ($cards as $i => $card) {
        echo '<li><a href="' . \h($card['href']) . '"><span class="zeitspuren-card-number" aria-hidden="true">'
            . str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) . '</span><span class="public-card-title">'
            . \h($card['title']) . '</span>';
        if ($card['summary'] !== '') { echo '<p class="public-card-excerpt">' . \h($card['summary']) . '</p>'; }
        echo '<span class="public-card-link">Entdecken <span aria-hidden="true">→</span></span></a></li>';
    }
    echo '</ul>';
}

function neutralHome(\StarterStorage $store, array $pages, array $structured, array $topics): void
{
    $topicCards = array_map(static fn($item): array => [
        'href'=>'topics.php?slug=' . rawurlencode($item->slug),
        'title'=>$item->title, 'summary'=>$item->summary,
    ], $topics);
    $pageCards = array_map(static fn(array $page): array => [
        'href'=>'index.php?seite=' . rawurlencode($page['slug']),
        'title'=>$page['title'], 'summary'=>$page['excerpt'],
    ], $pages);
    $structuredCards = array_map(static fn($item): array => [
        'href'=>'structured.php?slug=' . rawurlencode($item->slug),
        'title'=>$item->title, 'summary'=>$item->summary,
    ], $structured);

    home(
        static function () use ($store, $pages, $structured, $topics): void {
            echo '<div class="zeitspuren-hero-copy"><p class="eyebrow">Entdecken · Lesen · Verstehen</p><h1>'
                . \h($store->name()) . '</h1><p class="lead">Ein digitales Wissensmagazin mit veröffentlichten Beiträgen, Themen und Quellen.</p>'
                . '<p class="zeitspuren-actions"><a class="public-button" href="topics.php">Themenwelten entdecken</a> <a href="chronologie.php">Zur Zeitreise →</a></p></div>'
                . '<dl class="zeitspuren-hero-facts"><div><dt>' . count($pages) . '</dt><dd>Beiträge und Seiten</dd></div>'
                . '<div><dt>' . count($structured) . '</dt><dd>Strukturierte Inhalte</dd></div>'
                . '<div><dt>' . count($topics) . '</dt><dd>Themen</dd></div></dl>';
        },
        static function () use ($topicCards, $pageCards): void {
            echo '<h2>Wissen entdecken</h2>';
            cards($topicCards, 'Themen');
            echo '<h3>Beiträge und Seiten</h3>';
            if ($pageCards === []) { echo '<p class="public-empty">Keine Inhalte veröffentlicht.</p>'; }
            else { cards($pageCards, 'Beiträge und Seiten'); }
        },
        static function () use ($structuredCards): void {
            if ($structuredCards !== []) { echo '<h2>Sammlungen</h2>'; cards($structuredCards, 'Sammlungen'); }
        },
        static function (): void {
            echo '<h2>Neue Wege durch das Wissen</h2><nav class="zeitspuren-quicklinks" aria-label="Entdeckungswege">'
                . '<a href="chronologie.php">Chronik</a><a href="chronologie.php?kind=place">Orte</a>'
                . '<a href="structured.php?type=source">Quellen</a><a href="suche">Suche</a></nav>';
        },
    );
}

/** Existing chronology entries only; no new dates or interpretations. */
function chronologySummary(array $entries): void
{
    $dated = 0;
    $undated = 0;
    foreach ($entries as $entry) {
        if (($entry['meta']['event_date'] ?? '') === '') { $undated++; } else { $dated++; }
    }
    echo '<aside class="zeitspuren-time-summary" aria-label="Zeitreise in Zahlen"><div><strong>' . $dated
        . '</strong><span>mit Datierung</span></div><div><strong>' . $undated
        . '</strong><span>ohne Datierung</span></div><p>Ungefähre Datierungen und Überlieferungen bleiben als solche kenntlich. Nur veröffentlichte Einträge.</p></aside>';
}

/** A pin requires published, explicitly verified map evidence independent of historical verification. */
function verifiedPin(array $entry): ?array
{
    $meta = $entry['meta'] ?? [];
    $item = $entry['item'] ?? null;
    if (($meta['kind'] ?? '') !== 'place' || $item === null
        || ($item->status ?? null) !== \HybridCms\Content\ContentStatus::published) {
        return null;
    }
    if (\HybridCms\Chronology\hasMapFields($meta)) {
        try {
            $checked = \HybridCms\Chronology\normalize($meta);
        } catch (\InvalidArgumentException) {
            return null;
        }
        if (($checked['map_verification'] ?? '') !== 'verified') { return null; }
        return ['lat'=>(float)$checked['map_latitude'], 'lon'=>(float)$checked['map_longitude'],
            'title'=>$item->title, 'slug'=>$item->slug, 'source'=>$checked['map_source_url'],
            'provenance'=>$checked['map_provenance'], 'license'=>$checked['map_license']];
    }
    if (($meta['verification'] ?? '') !== 'verified') { return null; }
    // Legacy fallback: only explicit map marker coordinates, not map-centre coordinates or addresses.
    $source = (string)($meta['source_url'] ?? '');
    $parts = parse_url($source);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || !in_array(strtolower((string)($parts['host'] ?? '')), ['www.openstreetmap.org','openstreetmap.org'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return null;
    }
    parse_str((string)($parts['query'] ?? ''), $query);
    $lat = $query['mlat'] ?? '';
    $lon = $query['mlon'] ?? '';
    if (!is_string($lat) || !is_string($lon) || !is_numeric($lat) || !is_numeric($lon)
        || !is_finite((float)$lat) || !is_finite((float)$lon)
        || abs((float)$lat) > 90 || abs((float)$lon) > 180) {
        return null;
    }
    return ['lat'=>(float)$lat, 'lon'=>(float)$lon, 'title'=>$item->title, 'slug'=>$item->slug, 'source'=>$source, 'provenance'=>'Expliziter historisch geprüfter OSM-Kartenmarker',
        'license'=>'© OpenStreetMap-Mitwirkende; ODbL'];
}

/**
 * Local schematic with keyboard-operable numbered links; no tracking, geocoding,
 * external map embeds or invented coordinates. The equivalent list is always visible.
 */
function places(array $entries, bool $browse = false): void
{
    $places = array_values(array_filter($entries, static fn(array $entry): bool => ($entry['meta']['kind'] ?? '') === 'place'
        && ($entry['item']->status ?? null) === \HybridCms\Content\ContentStatus::published));
    if ($places === []) { return; }
    $pins = array_values(array_filter(array_map(verifiedPin(...), $places)));
    echo '<section class="zeitspuren-places" id="zeitspuren-places" aria-label="Orte und Karte"><h2>Orte entdecken</h2>';
    if ($browse) {
        echo '<form method="get" action="chronologie.php" class="zeitspuren-place-query"><input type="hidden" name="kind" value="place">'
            . '<label>Orte in der Zeitreise suchen <input type="search" name="q" maxlength="160"></label> <button type="submit">Filtern</button></form>';
    }
    if ($pins !== []) {
        $minLat = min(array_column($pins, 'lat')); $maxLat = max(array_column($pins, 'lat'));
        $minLon = min(array_column($pins, 'lon')); $maxLon = max(array_column($pins, 'lon'));
        echo '<p>Schematische Lagekarte aus ausdrücklich belegten Koordinaten, ohne Straßenkarte und ohne Maßstab.</p>'
            . '<svg class="zeitspuren-map" viewBox="0 0 640 360" role="group" aria-label="Schematische Lagekarte mit nummerierten Orten">'
            . '<rect x="18" y="18" width="604" height="324" rx="8" fill="none" stroke="currentColor"/>';
        foreach ($pins as $i => $pin) {
            $x = 44 + 552 * ($maxLon === $minLon ? .5 : ($pin['lon'] - $minLon) / ($maxLon - $minLon));
            $y = 44 + 272 * ($maxLat === $minLat ? .5 : ($maxLat - $pin['lat']) / ($maxLat - $minLat));
            echo '<a href="structured.php?slug=' . rawurlencode($pin['slug']) . '" aria-label="' . \h($pin['title']) . '" tabindex="0">'
                . '<circle cx="' . number_format($x, 2, '.', '') . '" cy="' . number_format($y, 2, '.', '') . '" r="19"/>'
                . '<text x="' . number_format($x, 2, '.', '') . '" y="' . number_format($y + 5, 2, '.', '') . '" text-anchor="middle">'
                . ($i + 1) . '</text></a>';
        }
        echo '</svg>';
        echo '<ol class="zeitspuren-pin-list">';
        foreach ($pins as $pin) {
            echo '<li><a href="structured.php?slug=' . rawurlencode($pin['slug']) . '">' . \h($pin['title']) . '</a>'
                . ' · <a href="' . \h($pin['source']) . '" rel="noopener noreferrer">Angegebene Kartenquelle</a>'
                . ' · ' . \h($pin['provenance']) . ' · ' . \h($pin['license']) . '</li>';
        }
        echo '</ol>';
    } else {
        echo '<p>Für die veröffentlichten Orte liegen noch keine ausdrücklich belegten Kartenkoordinaten vor. Die Ortsliste bleibt vollständig nutzbar.</p>';
    }
    echo '<details class="zeitspuren-location-list" open><summary>Alle veröffentlichten Orte (' . count($places) . ')</summary><ul>';
    foreach ($places as $entry) {
        $item = $entry['item'];
        echo '<li><a href="structured.php?slug=' . rawurlencode($item->slug) . '">' . \h($item->title) . '</a></li>';
    }
    echo '</ul></details></section>';
}

/** An attribution already approved by the media renderer stays visible; the disclosure adds context. */
function imageContext(string $location, string $credit, string $description): void
{
    echo '<details class="zeitspuren-origin"><summary>Herkunft und Kontext des Bildes</summary><dl>';
    foreach (['Herkunft / Rechte'=>$credit, 'Aufnahmeort'=>$location, 'Beschreibung'=>$description] as $label => $value) {
        echo '<dt>' . \h($label) . '</dt><dd>' . \h(trim($value) !== '' ? $value : 'Nicht dokumentiert') . '</dd>';
    }
    echo '</dl><p>Die Bildquelle dokumentiert die Herkunft; sie ist keine zusätzliche Nutzungsfreigabe.</p></details>';
}
