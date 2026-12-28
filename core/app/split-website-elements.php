<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';

function splitWebsiteElementsDefaults(): array
{
    return ['schema_version' => 1, 'site_id' => splitSiteConfig()['site_id'], 'enabled' => false,
        'navigation' => [], 'footer_links' => [], 'footer_note' => '',
        'home_enabled' => false, 'home_heading' => '', 'home_cards' => [],
        'archive_heading' => '', 'archive_cards' => []];
}

function splitWebsiteElementsValidate(mixed $value): array
{
    if (is_array($value) && count($value) === 6
        && array_diff(array_keys($value), ['schema_version', 'site_id', 'enabled', 'navigation', 'footer_links', 'footer_note']) === []) {
        $value += ['home_enabled' => false, 'home_heading' => '', 'home_cards' => [],
            'archive_heading' => '', 'archive_cards' => []];
    }
    if (is_array($value)) {
        foreach (['home_cards', 'archive_cards'] as $field) {
            if (is_array($value[$field] ?? null)) {
                foreach ($value[$field] as &$entry) {
                    if (is_array($entry) && count($entry) === 2) {
                        $entry += ['media_id' => ''];
                    }
                }
                unset($entry);
            }
        }
    }
    if (!is_array($value) || count($value) !== 11 || ($value['schema_version'] ?? null) !== 1
        || ($value['site_id'] ?? null) !== splitSiteConfig()['site_id'] || !is_bool($value['enabled'] ?? null)
        || !is_bool($value['home_enabled'] ?? null)) {
        throw new InvalidArgumentException('Ungültige Website-Bausteine.');
    }
    foreach (['footer_note', 'home_heading', 'archive_heading'] as $field) {
        if (!is_string($value[$field] ?? null) || strlen($value[$field]) > 720
            || !mb_check_encoding($value[$field], 'UTF-8')) {
            throw new InvalidArgumentException('Ungültige Website-Beschriftung.');
        }
    }
    foreach (['navigation', 'footer_links', 'home_cards', 'archive_cards'] as $field) {
        $limit = $field === 'navigation' ? 40 : 20;
        if (!is_array($value[$field] ?? null) || !array_is_list($value[$field]) || count($value[$field]) > $limit) {
            throw new InvalidArgumentException('Eine Linkliste ist ungültig oder enthält zu viele Einträge.');
        }
        foreach ($value[$field] as $entry) {
            $card = in_array($field, ['home_cards', 'archive_cards'], true);
            if (!is_array($entry)
                || array_diff(array_keys($entry), $card ? ['label', 'target', 'media_id']
                    : ($field === 'navigation' ? ['label', 'target', 'parent'] : ['label', 'target'])) !== []
                || !is_string($entry['label'] ?? null)
                || trim($entry['label']) === '' || strlen($entry['label']) > 400
                || !mb_check_encoding($entry['label'], 'UTF-8')
                || !is_string($entry['target'] ?? null)
                || preg_match('/\A(?:route:(?:home|search|editor|contact|image-library|places|places-map|places-list|chronology|chronology-index|chronology-events|topics|all-topics|people|posts|latest-posts|all-posts|legends|journeys|sources|source-references|collections|all-content|workshop)|content:[a-f0-9]{32})\z/D', $entry['target']) !== 1) {
                throw new InvalidArgumentException('Ein Website-Link ist ungültig.');
            }
            if ($card && (!str_starts_with($entry['target'], 'content:')
                || !is_string($entry['media_id'] ?? null)
                || ($entry['media_id'] !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $entry['media_id']) !== 1))) {
                throw new InvalidArgumentException('Startseitenkarten müssen auf Inhalte zeigen.');
            }
        }
    }
    // Navigation remains one editable list. Optional parent targets attach children to an
    // existing top-level link; nesting, cycles and ambiguous parent targets are invalid.
    $roots = [];
    foreach ($value['navigation'] as $entry) {
        if (!array_key_exists('parent', $entry) || $entry['parent'] === '') {
            $roots[$entry['target']] = ($roots[$entry['target']] ?? 0) + 1;
        }
    }
    foreach ($value['navigation'] as $entry) {
        $parent = $entry['parent'] ?? '';
        if (!is_string($parent) || (array_key_exists('parent', $entry) && $entry['parent'] === null)
            || ($parent !== '' && ($parent === $entry['target'] || ($roots[$parent] ?? 0) !== 1))) {
            throw new InvalidArgumentException('Untermenüs benötigen genau einen übergeordneten Hauptmenü-Link.');
        }
    }
    return $value;
}

function splitWebsiteElements(): array
{
    $path = splitSiteConfigFile('website-elements.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Website-Bausteine dürfen kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return splitWebsiteElementsDefaults();
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 32769) : false;
    if ($bytes === false || strlen($bytes) > 32768) {
        throw new SplitRuntimeException('Die Website-Bausteine sind nicht lesbar oder zu groß.');
    }
    try {
        return splitWebsiteElementsValidate(json_decode($bytes, true, 16, JSON_THROW_ON_ERROR));
    } catch (InvalidArgumentException | JsonException $error) {
        throw new SplitRuntimeException('Die gespeicherten Website-Bausteine sind ungültig.', 0, $error);
    }
}

function splitWebsiteElementsRevision(array $elements): string
{
    return hash('sha256', json_encode($elements, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function splitWebsiteUnavailableContentTargets(PDO $database, string $siteId, array $elements, array $publicTargets): array
{
    $query = $database->prepare('SELECT deleted_at FROM content_items WHERE site_id = :site AND content_id = :id');
    $statuses = [];
    foreach (['navigation', 'footer_links', 'home_cards', 'archive_cards'] as $field) {
        if (!is_array($elements[$field] ?? null)) {
            continue;
        }
        foreach ($elements[$field] as $entry) {
            $target = is_array($entry) ? ($entry['target'] ?? null) : null;
            if (!is_string($target) || isset($publicTargets[$target]) || isset($statuses[$target])
                || preg_match('/\Acontent:([a-f0-9]{32})\z/D', $target, $matches) !== 1) {
                continue;
            }
            $query->execute(['site' => $siteId, 'id' => $matches[1]]);
            $item = $query->fetch(PDO::FETCH_ASSOC);
            $statuses[$target] = $item === false ? 'Inhalt nicht gefunden'
                : ($item['deleted_at'] !== null ? 'Inhalt gelöscht' : 'Inhalt derzeit nicht öffentlich verfügbar');
        }
    }
    return $statuses;
}

function splitSaveWebsiteElements(array $elements, string $expected, string $actorId): void
{
    $elements = splitWebsiteElementsValidate($elements);
    if (preg_match('/\A[a-f0-9]{64}\z/D', $expected) !== 1) {
        throw new InvalidArgumentException('Ungültiger Bearbeitungsstand.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $published = splitPublishedPages();
    $available = array_fill_keys(array_column($published, 'content_id'), true);
    $availableMedia = [];
    foreach ($published as $page) {
        foreach ($page['public_media'] as $media) {
            $availableMedia['content:' . $page['content_id'] . ':' . $media['media_id']] = true;
        }
    }
    $path = splitSiteConfigFile('website-elements.json');
    splitAtomicSiteConfigUpdate($path, 'website-elements', static function () use (
        $elements, $expected, $actorId, $siteId, $cms, $available, $availableMedia
    ): ?string {
        $previous = splitWebsiteElements();
        if (!hash_equals(splitWebsiteElementsRevision($previous), $expected)) {
            throw new InvalidArgumentException('Die Website-Bausteine wurden geändert. Bitte neu laden.');
        }
        $previousTargets = array_column(array_merge(
            $previous['navigation'], $previous['footer_links'], $previous['home_cards'], $previous['archive_cards']
        ), 'target');
        foreach (array_merge(
            $elements['navigation'], $elements['footer_links'], $elements['home_cards'], $elements['archive_cards']
        ) as $entry) {
            $target = $entry['target'];
            if (str_starts_with($target, 'content:') && !isset($available[substr($target, 8)])
                && !in_array($target, $previousTargets, true)) {
                throw new InvalidArgumentException('Neue Inhaltslinks müssen auf veröffentlichte Inhalte zeigen.');
            }
        }
        $previousMedia = [];
        foreach (array_merge($previous['home_cards'], $previous['archive_cards']) as $card) {
            if ($card['media_id'] !== '') {
                $previousMedia[$card['target'] . ':' . $card['media_id']] = true;
            }
        }
        foreach (array_merge($elements['home_cards'], $elements['archive_cards']) as $card) {
            $pair = $card['target'] . ':' . $card['media_id'];
            if ($card['media_id'] !== '' && !isset($availableMedia[$pair]) && !isset($previousMedia[$pair])) {
                throw new InvalidArgumentException('Kartenbilder müssen freigegeben und der veröffentlichten Zielfassung zugeordnet sein.');
            }
        }
        if (hash_equals(splitWebsiteElementsRevision($elements), $expected)) {
            return null;
        }
        splitRecordAudit($cms, $siteId, $actorId, 'website_elements.change_requested', 'site', $siteId,
            [], gmdate('Y-m-d\TH:i:s\Z'));
        return json_encode($elements, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }, static function () use ($cms, $siteId, $actorId): void {
        splitRecordAudit($cms, $siteId, $actorId, 'website_elements.changed', 'site', $siteId,
            [], gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitWebsiteElementsPublic(): ?array
{
    static $loaded = false;
    static $cached = null;
    if ($loaded) {
        return $cached;
    }
    $elements = splitWebsiteElements();
    if (!$elements['enabled']) {
        $loaded = true;
        return null;
    }
    $routes = ['route:home' => 'index.php', 'route:search' => 'suche.php', 'route:editor' => 'admin.php',
        'route:workshop' => 'workshop.php', 'route:journeys' => 'workshop.php?ansicht=reisen',
        'route:image-library' => 'bilderbibliothek.php', 'route:places' => 'index.php?ansicht=orte',
        'route:places-map' => 'index.php?ansicht=orte&darstellung=karte',
        'route:places-list' => 'index.php?ansicht=orte&darstellung=liste',
        'route:chronology' => 'index.php?ansicht=chronik',
        'route:chronology-index' => 'index.php?ansicht=chronik',
        'route:chronology-events' => 'index.php?ansicht=chronik&art=event',
        'route:topics' => 'index.php?ansicht=themen', 'route:people' => 'index.php?ansicht=personen',
        'route:all-topics' => 'index.php?ansicht=themen',
        'route:posts' => 'index.php?ansicht=beitraege', 'route:legends' => 'index.php?ansicht=sagen',
        'route:latest-posts' => 'index.php?ansicht=beitraege&sort=recent',
        'route:all-posts' => 'index.php?ansicht=beitraege&sort=title',
        'route:sources' => 'index.php?ansicht=quellen',
        'route:source-references' => 'index.php?ansicht=quellen&darstellung=nachweise',
        'route:collections' => 'index.php?ansicht=sammlungen', 'route:all-content' => 'index.php?ansicht=alle'];
    if (in_array('route:contact', array_column(array_merge($elements['navigation'], $elements['footer_links']), 'target'), true)) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-contact.php';
        try {
            if (splitContactPublicLinkAvailable($elements['site_id'])) {
                $routes['route:contact'] = 'contact.php';
            }
        } catch (SplitRuntimeException | PDOException $error) {
            error_log('Contact link unavailable: ' . $error->getMessage());
        }
    }
    $pages = [];
    $pageData = [];
    $contentTargets = array_filter(array_column(array_merge($elements['navigation'], $elements['footer_links'],
        $elements['home_cards'], $elements['archive_cards']), 'target'),
        static fn(string $target): bool => str_starts_with($target, 'content:'));
    $contentIds = array_values(array_unique(array_map(static fn(string $target): string => substr($target, 8), $contentTargets)));
    foreach ($contentIds === [] ? [] : splitPublishedPages(contentIds: $contentIds) as $page) {
        $key = 'content:' . $page['content_id'];
        $pages[$key] = 'index.php?seite=' . rawurlencode($page['slug']);
        $pageData[$key] = $page;
    }
    $targets = $routes + $pages;
    foreach (['navigation', 'footer_links'] as $field) {
        $links = [];
        foreach ($elements[$field] as $entry) {
            if (isset($targets[$entry['target']])) {
                $link = ['label' => $entry['label'], 'href' => $targets[$entry['target']]];
                if ($field === 'navigation') {
                    // Resolve only published parents; an otherwise valid child remains reachable
                    // as a top-level link when its parent is withdrawn.
                    $parent = $entry['parent'] ?? '';
                    $link['parent_href'] = $targets[$parent] ?? '';
                }
                $links[] = $link;
            }
        }
        $elements[$field] = $links;
    }
    foreach (['home_cards', 'archive_cards'] as $field) {
        $cards = [];
        foreach ($elements[$field] as $entry) {
            $page = $pageData[$entry['target']] ?? null;
            if (is_array($page)) {
                $selectedMedia = null;
                foreach ($page['public_media'] as $media) {
                    if ($media['media_id'] === $entry['media_id']) {
                        $selectedMedia = $media;
                        break;
                    }
                }
                $cards[] = ['label' => $entry['label'], 'href' => $pages[$entry['target']],
                    'summary' => $page['summary'], 'media' => $selectedMedia];
            }
        }
        $elements[$field] = $cards;
    }
    $loaded = true;
    return $cached = $elements;
}

function splitWebsiteLegacyElements(): ?array
{
    $base = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'site';
    $path = $base . DIRECTORY_SEPARATOR . 'website-elements.json';
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-media-catalog.php';
    $path = splitMediaPath(splitRuntimeRoot(), 'content-data/content/cms/site/website-elements.json');
    if (!is_file($path) || !is_readable($path)) {
        throw new SplitRuntimeException('Die alten Website-Bausteine sind nicht lesbar.');
    }
    $bytes = file_get_contents($path, false, null, 0, 131073);
    if ($bytes === false || strlen($bytes) > 131072) {
        throw new SplitRuntimeException('Die alten Website-Bausteine sind nicht lesbar oder zu groß.');
    }
    $data = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new SplitRuntimeException('Die alten Website-Bausteine sind ungültig.');
    }
    return $data;
}

/** Render one level of CMS-configured navigation. Parent links remain clickable
 * inside their native keyboard-operable disclosure; hidden content is never linked. */
function splitWebsiteNavigationHtml(array $links, bool $separateSearch = false, string $atlasInstance = ""): string
{
    $children = [];
    $roots = [];
    foreach ($links as $link) {
        if (($link['parent_href'] ?? '') === '') {
            $roots[$link['href']] = true;
        }
    }
    foreach ($links as $link) {
        $parent = $link['parent_href'] ?? '';
        if ($parent !== '' && isset($roots[$parent])) {
            $children[$parent][] = $link;
        }
    }
    $html = '';
    $seen = [];
    foreach ($links as $link) {
        $parent = $link['parent_href'] ?? '';
        if (($parent !== '' && isset($roots[$parent]))
            || ($separateSearch && $link['href'] === 'suche.php' && $parent === '')) {
            continue;
        }
        if (isset($seen[$link['href']])) {
            continue;
        }
        $seen[$link['href']] = true;
        $entry = splitWebsiteNavigationLink($link);
        if ($atlasInstance !== '' && isset($children[$link['href']])) {
            $submenu = '';
            $childSeen = [$link['href'] => true];
            foreach ($children[$link['href']] as $child) {
                if (!isset($childSeen[$child['href']])) {
                    $childSeen[$child['href']] = true;
                    $submenu .= splitWebsiteNavigationLink($child);
                }
            }
            $html .= '<div class="website-nav-item">' . $entry
                . ($submenu === '' ? '' : '<details class="website-nav-group" name="atlas-subnav-' . h($atlasInstance)
                    . '"><summary aria-label="Untermenü ' . h($link['label']) . '"><span class="atlas-sr-only">Untermenü '
                    . h($link['label']) . '</span></summary><div>' . $submenu . '</div></details>') . '</div>';
            continue;
        }
        if (!isset($children[$link['href']])) {
            $html .= $entry;
            continue;
        }
        $html .= '<details class="website-nav-group"><summary>' . h($link['label']) . '</summary><div>'
            . $entry;
        foreach ($children[$link['href']] as $child) {
            $html .= splitWebsiteNavigationLink($child);
        }
        $html .= '</div></details>';
    }
    return $html;
}

function splitWebsiteNavigationLink(array $link): string
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $href = $link['href'];
    $parts = parse_url($href);
    $active = is_array($parts) && ($parts['path'] ?? '') === $script;
    if ($active && $script === 'index.php') {
        parse_str($parts['query'] ?? '', $target);
        foreach (['seite', 'ansicht', 'sort', 'darstellung', 'art'] as $parameter) {
            if (($target[$parameter] ?? null) !== ($_GET[$parameter] ?? null)) {
                $active = false;
            }
        }
    }
    $language = $_GET['sprache'] ?? null;
    if (($parts['path'] ?? '') === 'index.php' && is_string($language)
        && ($language === '' || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) === 1)) {
        $href .= (str_contains($href, '?') ? '&' : '?') . 'sprache=' . rawurlencode($language);
    }
    return '<a href="' . h($href) . '"' . ($active ? ' aria-current="page"' : '') . '>'
        . h($link['label']) . '</a>';
}
