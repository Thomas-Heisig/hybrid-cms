<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';
require_once __DIR__ . '/split-localization.php';

function splitWebsiteElementsDefaults(): array
{
    return ['schema_version' => 1, 'site_id' => splitSiteConfig()['site_id'], 'enabled' => false,
        'navigation' => [], 'footer_links' => [], 'footer_note' => '',
        'home_enabled' => false, 'home_heading' => '', 'home_cards' => [],
        'archive_heading' => '', 'archive_cards' => [], 'branding' => splitWebsiteBrandingDefaults(),
        'public_llms_index' => (splitSiteConfig()['public_llms_index'] ?? false) === true, 'public_cms_version' => false];
}

function splitWebsiteBrandingDefaults(): array
{
    return ['enabled' => false, 'name' => '', 'claim' => '', 'email' => '', 'phone' => '',
        'address' => '', 'social_links' => [], 'default_image' => ''];
}

function splitWebsiteBrandingValidate(mixed $value): array
{
    $defaults = splitWebsiteBrandingDefaults();
    if (!is_array($value) || count($value) !== count($defaults)
        || array_diff(array_keys($value), array_keys($defaults)) !== []
        || !is_bool($value['enabled'] ?? null)) {
        throw new InvalidArgumentException('Ungültige Website-Markenangaben.');
    }
    foreach (['name' => 120, 'claim' => 400, 'email' => 254, 'phone' => 64, 'address' => 600] as $field => $limit) {
        if (!is_string($value[$field] ?? null) || strlen($value[$field]) > $limit
            || !mb_check_encoding($value[$field], 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value[$field])) {
            throw new InvalidArgumentException('Ungültige öffentliche Marken- oder Kontaktangabe.');
        }
    }
    if ($value['email'] !== '' && !filter_var($value['email'], FILTER_VALIDATE_EMAIL)
        || $value['phone'] !== '' && !preg_match('/\A[+0-9][0-9+(). \/-]{2,63}\z/D', $value['phone'])) {
        throw new InvalidArgumentException('E-Mail oder Telefonnummer ungültig.');
    }
    if (!is_string($value['default_image'] ?? null)
        || ($value['default_image'] !== '' && !preg_match('/\A[a-f0-9]{32}:[a-f0-9]{32}\z/D', $value['default_image']))) {
        throw new InvalidArgumentException('Ungültiges Standardbild.');
    }
    if (!is_array($value['social_links'] ?? null) || !array_is_list($value['social_links']) || count($value['social_links']) > 8) {
        throw new InvalidArgumentException('Ungültige Social-Media-Liste.');
    }
    foreach ($value['social_links'] as $link) {
        $url = is_array($link) && is_string($link['url'] ?? null) ? $link['url'] : '';
        $parts = parse_url($url);
        if (!is_array($link) || count($link) !== 2 || !is_string($link['label'] ?? null)
            || trim($link['label']) === '' || strlen($link['label']) > 100
            || !mb_check_encoding($link['label'], 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $link['label'])
            || strlen($url) > 1024 || !filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])
            || !filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !str_contains($parts['host'], '.') || filter_var($parts['host'], FILTER_VALIDATE_IP)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || isset($parts['query']) || isset($parts['fragment']) || str_contains($url, '\\')) {
            throw new InvalidArgumentException('Social-Links benötigen eine direkte HTTPS-Profiladresse ohne Zusatzparameter.');
        }
    }
    return $value;
}

/** The stored name is only a public display label; site_id, site_key and canonical address stay unchanged. */
function splitWebsiteBranding(): array
{
    static $branding = null;
    return $branding ??= splitWebsiteElements()['branding'];
}

function splitWebsiteDisplayName(string $fallback): string
{
    $brand = splitWebsiteBranding();
    return $brand['enabled'] && trim($brand['name']) !== '' ? $brand['name'] : $fallback;
}

/** Default artwork resolves only from a published, rights-filtered media reference on this site. */
function splitWebsiteDefaultImage(): ?array
{
    static $loaded = false;
    static $result = null;
    if ($loaded) return $result;
    $loaded = true;
    $brand = splitWebsiteBranding();
    if (!$brand['enabled'] || $brand['default_image'] === '') return null;
    [$content, $mediaId] = explode(':', $brand['default_image']);
    foreach (splitPublishedPages(contentIds: [$content]) as $page) {
        foreach ($page['public_media'] as $media) {
            if ($media['media_id'] === $mediaId) {
                return $result = $media;
            }
        }
    }
    return null;
}

function splitWebsiteDefaultImageUrl(): ?string
{
    $media = splitWebsiteDefaultImage();
    return $media === null ? null : 'media.php?id=' . rawurlencode($media['media_id']) . '&file=' . rawurlencode($media['file_id']);
}

function splitWebsiteDefaultImageCredit(): string
{
    $media = splitWebsiteDefaultImage();
    if ($media === null) return '';
    $label = trim((string) ($media['creator'] ?? ''));
    $license = trim((string) ($media['license'] ?? ''));
    if ($license !== '') $label .= ($label === '' ? '' : ' · ') . $license;
    if ($label === '') $label = str_starts_with(splitSiteConfig()['language'], 'en') ? 'Image source' : 'Bildquelle';
    return ' · <a href="bilderbibliothek.php?id=' . h(rawurlencode($media['media_id']))
        . '&amp;file=' . h(rawurlencode($media['file_id'])) . '">' . h($label) . '</a>';
}

function splitWebsiteDefaultImageHtml(): string
{
    $url = splitWebsiteDefaultImageUrl();
    return $url === null ? '' : '<figure class="website-default-image"><img class="atlas-placeholder-art" src="'
        . h($url) . '" alt="" loading="lazy" decoding="async"><figcaption>'
        . (str_starts_with(splitSiteConfig()['language'], 'en') ? 'Site illustration' : 'Website-Illustration') . splitWebsiteDefaultImageCredit() . '</figcaption></figure>';
}

function splitWebsiteBrandFooter(): string
{
    $brand = splitWebsiteBranding();
    if (!$brand['enabled']) return '';
    $english = str_starts_with(splitSiteConfig()['language'], 'en');
    $links = '';
    if ($brand['email'] !== '') $links .= '<a href="mailto:' . h($brand['email']) . '">' . h($brand['email']) . '</a> ';
    if ($brand['phone'] !== '') $links .= '<a href="tel:' . h(preg_replace('/[^+0-9]/', '', $brand['phone'])) . '">' . h($brand['phone']) . '</a> ';
    if ($brand['address'] !== '') $links .= '<span>' . h($brand['address']) . '</span>';
    $html = $links === '' ? '' : '<div class="website-public-contact" aria-label="' . ($english ? 'Contact' : 'Kontakt') . '">' . $links . '</div>';
    if ($brand['social_links'] !== []) {
        $html .= '<nav class="website-social-links" aria-label="Social Media">';
        foreach ($brand['social_links'] as $link) {
            $html .= '<a rel="noopener noreferrer" href="' . h($link['url']) . '">' . h($link['label']) . '</a>';
        }
        $html .= '</nav>';
    }
    return $html;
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
    if (is_array($value) && !array_key_exists('branding', $value)) {
        $value['branding'] = splitWebsiteBrandingDefaults();
    }
    if (is_array($value) && !array_key_exists('public_llms_index', $value)) {
        $value['public_llms_index'] = (splitSiteConfig()['public_llms_index'] ?? false) === true;
    }
    if (is_array($value) && !array_key_exists('public_cms_version', $value)) $value['public_cms_version'] = false;
    if (!is_array($value) || count($value) !== 14 || !is_bool($value['public_cms_version'] ?? null) || !is_bool($value['public_llms_index'] ?? null) || ($value['schema_version'] ?? null) !== 1
        || ($value['site_id'] ?? null) !== splitSiteConfig()['site_id'] || !is_bool($value['enabled'] ?? null)
        || !is_bool($value['home_enabled'] ?? null)) {
        throw new InvalidArgumentException('Ungültige Website-Bausteine.');
    }
    $value['branding'] = splitWebsiteBrandingValidate($value['branding'] ?? null);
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
                || preg_match('/\A(?:route:(?:home|search|editor|contact|image-library|places|places-map|places-list|chronology|chronology-index|chronology-events|topics|all-topics|people|posts|latest-posts|all-posts|legends|journeys|sources|source-references|collections|all-content|workshop|projects|calculators)|content:[a-f0-9]{32}|app:[a-z][a-z0-9-]{0,62})\z/D', $entry['target']) !== 1) {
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
    $brandImages = [];
    foreach ($published as $page) {
        foreach ($page['public_media'] as $media) {
            $availableMedia['content:' . $page['content_id'] . ':' . $media['media_id']] = true;
            // public_media already contains rights-filtered image types only.
            $brandImages[$page['content_id'] . ':' . $media['media_id']] = true;
        }
    }
    $path = splitSiteConfigFile('website-elements.json');
    splitAtomicSiteConfigUpdate($path, 'website-elements', static function () use (
        $elements, $expected, $actorId, $siteId, $cms, $available, $availableMedia, $brandImages
    ): ?string {
        $previous = splitWebsiteElements();
        if (!hash_equals(splitWebsiteElementsRevision($previous), $expected)) {
            throw new InvalidArgumentException('Die Website-Bausteine wurden geändert. Bitte neu laden.');
        }
        $brandImage = $elements['branding']['default_image'];
        if ($brandImage !== '' && !isset($brandImages[$brandImage])
            && $brandImage !== $previous['branding']['default_image']) {
            throw new InvalidArgumentException('Standardbild muss freigegeben und einer veröffentlichten Fassung zugeordnet sein.');
        }
        $previousTargets = array_column(array_merge(
            $previous['navigation'], $previous['footer_links'], $previous['home_cards'], $previous['archive_cards']
        ), 'target');
        $availableApplications = [];
        if (array_filter(array_merge($elements['navigation'], $elements['footer_links']),
            static fn(array $entry): bool => str_starts_with($entry['target'], 'app:')) !== []) {
            require_once __DIR__ . '/split-application-navigation.php';
            $availableApplications = splitApplicationPublicTargets();
        }
        foreach (array_merge(
            $elements['navigation'], $elements['footer_links'], $elements['home_cards'], $elements['archive_cards']
        ) as $entry) {
            $target = $entry['target'];
            if (str_starts_with($target, 'content:') && !isset($available[substr($target, 8)])
                && !in_array($target, $previousTargets, true)) {
                throw new InvalidArgumentException('Neue Inhaltslinks müssen auf veröffentlichte Inhalte zeigen.');
            }
            if (str_starts_with($target, 'app:') && !isset($availableApplications[$target])
                && !in_array($target, $previousTargets, true)) {
                throw new InvalidArgumentException('Neue Anwendungslinks benötigen eine ausdrücklich öffentliche, geprüfte Registrierung.');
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
    require_once __DIR__ . '/split-project-catalog.php';
    if (splitProjectPublicCatalogAvailable()) $routes['route:projects'] = 'projects.php';
    if(in_array('route:calculators',array_column(array_merge($elements['navigation'],$elements['footer_links']),'target'),true)){
        require_once __DIR__.'/split-calculators.php';if(splitPublicCalculatorAvailable())$routes['route:calculators']='calculator.php';
    }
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
    $applications = [];
    if (array_filter(array_merge($elements['navigation'], $elements['footer_links']), static fn(array $entry): bool => str_starts_with($entry['target'], 'app:')) !== []) {
        require_once __DIR__ . '/split-application-navigation.php';
        $applications = splitApplicationPublicTargets();
    }
    $targets = $routes + $pages;
    foreach ($applications as $key => $application) $targets[$key] = $application['href'];
    foreach (['navigation', 'footer_links'] as $field) {
        $links = [];
        foreach ($elements[$field] as $entry) {
            if (isset($targets[$entry['target']])) {
                $link = ['label' => $entry['label'], 'href' => $targets[$entry['target']]];
                if (isset($applications[$entry['target']])) {
                    $application = $applications[$entry['target']];
                    if ($link['label'] === $application['label']) $link['label'] = splitApplicationLabel($application, splitLocaleRequest()['document']);
                    $link['application'] = true;
                }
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

/** Use only exact native overview destinations from the current site's published
 * navigation, never a similarly named article, filtered child, or another site. */
function splitWebsiteOverviewLabel(string $view, bool $timeline = false, ?array $elements = null, ?string $fallback = null): string
{
    $elements ??= splitWebsiteElementsPublic();
    $href = 'index.php?ansicht=' . $view;
    foreach (['navigation','footer_links'] as $group) {
        foreach ($elements[$group] ?? [] as $link) {
            if (($link['href'] ?? null) === $href && is_string($link['label'] ?? null) && trim($link['label']) !== '') return $link['label'];
        }
    }
    return $fallback ?? splitLocaleViewLabel($view, $timeline);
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
    if (($link['application'] ?? false) === true) {
        $requested = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $path = $parts['path'] ?? '';
        $active = is_string($requested) && ($requested === $path || (str_ends_with($path, '/') && $requested === $path . 'index.php'));
    }
    if ($active && $script === 'index.php') {
        parse_str($parts['query'] ?? '', $target);
        foreach (['seite', 'ansicht', 'sort', 'darstellung', 'art'] as $parameter) {
            if (($target[$parameter] ?? null) !== ($_GET[$parameter] ?? null)) {
                $active = false;
            }
        }
    }
    // Only listing routes carry a content filter. A direct content link must
    // remain reachable even when its own language differs from the current view.
    if (($link['application'] ?? false) !== true && ($parts['path'] ?? '') === 'index.php') {
        parse_str($parts['query'] ?? '', $targetParameters);
        $filter = splitLocaleFilterQuery();
        if (!array_key_exists('seite',$targetParameters) && !array_key_exists('sprache',$targetParameters) && $filter !== []) {
            $href .= (str_contains($href, '?') ? '&' : '?') . http_build_query($filter,'','&',PHP_QUERY_RFC3986);
        }
    }
    return '<a href="' . h($href) . '"' . ($active ? ' aria-current="page"' : '') . '>'
        . h($link['label']) . '</a>';
}
