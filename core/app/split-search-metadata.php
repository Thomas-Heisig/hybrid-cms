<?php
declare(strict_types=1);

function splitPublicBaseUrl(): ?string
{
    $site = splitSiteConfig();
    if (!array_key_exists('public_base_url', $site)) {
        return null;
    }
    $base = $site['public_base_url'];
    // A bare HTTPS origin is equivalent to its root path. Normalize once so
    // mail and metadata share the same explicit canonical base.
    if (is_string($base) && preg_match('~\\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\\z~D', $base) === 1) {
        $base .= '/';
    }
    if (!is_string($base) || strlen($base) > 2048
        || preg_match('~\Ahttps://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::([0-9]{1,5}))?'
            . '(/(?:[A-Za-z0-9_-]+/)*)\z~D', $base, $match) !== 1) {
        throw new SplitRuntimeException('Die öffentliche Basisadresse ist ungültig.');
    }
    if (strlen($match[1]) > 253) {
        throw new SplitRuntimeException('Der Host der öffentlichen Basisadresse ist zu lang.');
    }
    foreach (explode('.', $match[1]) as $label) {
        if (strlen($label) > 63 || preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/D', $label) !== 1) {
            throw new SplitRuntimeException('Der Host der öffentlichen Basisadresse ist ungültig.');
        }
    }
    if (isset($match[2]) && $match[2] !== '' && ((int) $match[2] < 1 || (int) $match[2] > 65535)) {
        throw new SplitRuntimeException('Der Port der öffentlichen Basisadresse ist ungültig.');
    }
    return $base;
}

function splitPublishedSeoMetadata(string $base, array $page): array
{
    $slug = $page['slug'] ?? null;
    $title = $page['title'] ?? null;
    $summary = $page['summary'] ?? '';
    $language = $page['language'] ?? null;
    $role = $page['role_key'] ?? null;
    if (!is_string($slug) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1
        || !is_string($title) || !is_string($summary) || !is_string($role)
        || !is_string($language) || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1) {
        throw new SplitRuntimeException('Die veröffentlichten SEO-Daten sind ungültig.');
    }
    $url = $base . 'index.php?seite=' . rawurlencode($slug);
    $article = $role === 'post';
    $structured = [
        '@context' => 'https://schema.org',
        '@type' => $article ? 'Article' : 'WebPage',
        'url' => $url,
        'inLanguage' => $language,
        $article ? 'headline' : 'name' => $title,
    ];
    if (trim($summary) !== '') {
        $structured['description'] = $summary;
    }
    $image = null;
    foreach ($page['public_media'] ?? [] as $media) {
        if (($media['usage_role'] ?? null) !== 'cover') {
            continue;
        }
        if (!is_string($media['media_id'] ?? null)
            || preg_match('/\A[a-f0-9]{32}\z/D', $media['media_id']) !== 1
            || !is_string($media['file_id'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $media['file_id']) !== 1) {
            error_log('Ungültige Kennung eines öffentlichen SEO-Titelbilds.');
            continue;
        }
        $image = [
            'url' => $base . 'media.php?id=' . rawurlencode($media['media_id'])
                . '&file=' . rawurlencode($media['file_id']),
            'alt' => is_string($media['alt_text'] ?? null) && $media['alt_text'] !== ''
                ? $media['alt_text'] : (is_string($media['title'] ?? null) ? $media['title'] : ''),
        ];
        $structured['image'] = $image['url'];
        break;
    }
    return [
        'url' => $url,
        'title' => $title,
        'description' => $summary,
        'type' => $article ? 'article' : 'website',
        'image' => $image,
        'json' => splitEncodeSeoJson($structured),
    ];
}

/** Canonical routes are based on configured HTTPS origin, never the incoming Host header. */
function splitSeoLandingUrl(string $base, ?string $view, array $site, ?string $language): string
{
    $params = $view === null ? [] : ['ansicht' => $view];
    if ($language !== null && $language !== $site['language']) {
        $params['sprache'] = $language;
    }
    return $params === [] ? $base : $base . 'index.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function splitSeoLandingMetadata(string $base, array $site, ?string $view, ?string $language, ?string $introduction = null): array
{
    $name = $site['site_name'];
    require_once __DIR__ . '/split-localization.php';
    $labels = ['orte'=>'places','chronik'=>'chronology','themen'=>'topics','beitraege'=>'stories',
        'sagen'=>'legends','personen'=>'people','quellen'=>'sources','sammlungen'=>'collections','alle'=>'all'];
    $description = $site['site_description'] ?? $introduction ?? '';
    if (!is_string($description) || !mb_check_encoding($description, 'UTF-8')) {
        $description = '';
    }
    $description = mb_strimwidth(trim(strip_tags($description)), 0, 320, '…', 'UTF-8');
    $title = $name;
    if ($view !== null) {
        $title = splitLocaleViewLabel($view) . ' · ' . $name;
        $description = splitLocaleText('seo.site',['description'=>splitLocaleText('seo.' . $labels[$view]),'site'=>$name]);
    }
    $url = splitSeoLandingUrl($base, $view, $site, $language);
    $structured = [
        '@context' => 'https://schema.org',
        '@type' => $view === null ? 'WebSite' : 'CollectionPage',
        'name' => $title,
        'url' => $url,
        'inLanguage' => $language ?? $site['language'],
    ];
    if ($description !== '') {
        $structured['description'] = $description;
    }
    return [
        'url' => $url,
        'title' => $title,
        'description' => $description,
        'type' => 'website',
        'json' => splitEncodeSeoJson($structured),
    ];
}

function splitSeoRequestFiltered(array $parameters): bool
{
    // Query parameters other than route/language represent a filter, preview,
    // pagination, or duplicate variant and must not become indexed URLs.
    return array_diff(array_keys($parameters), ['seite', 'ansicht', 'sprache']) !== [];
}


function splitHomeSeoMetadata(string $base, array $site): array
{
    return splitSeoLandingMetadata($base, $site, null, null);
}

function splitEncodeSeoJson(array $structured): string
{
    return json_encode($structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

function splitPublishedSeoAlternates(
    PDO $database,
    string $siteId,
    string $base,
    array $page,
    array $publishedPages,
    array $translations
): array {
    if (count($translations) > 64) {
        error_log('Zu viele öffentliche Übersetzungen für SEO: ' . $page['content_id']);
        return [];
    }
    $alternates = [];
    foreach ($translations as $translation) {
        if (!is_string($translation['slug']) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $translation['slug']) !== 1) {
            error_log('Ungültige Adresse einer öffentlichen Übersetzung: ' . $translation['content_id']);
            continue;
        }
        $reverse = splitPublishedTranslationLinks($database, $siteId, $translation, $publishedPages);
        if (count($reverse) > 64) {
            error_log('Zu viele öffentliche Übersetzungen für SEO: ' . $translation['content_id']);
            continue;
        }
        if (!in_array($page['content_id'], array_column($reverse, 'content_id'), true)) {
            continue;
        }
        $alternates[$translation['language']] = $base . 'index.php?seite=' . rawurlencode($translation['slug']);
    }
    if ($alternates === []) {
        return [];
    }
    $alternates[$page['language']] = $base . 'index.php?seite=' . rawurlencode($page['slug']);
    ksort($alternates);
    return $alternates;
}

function splitPublishedSeoHtml(array $metadata): string
{
    $description = trim($metadata['description']) === '' ? ''
        : '<meta property="og:description" content="' . h($metadata['description']) . '">'
            . '<meta name="twitter:description" content="' . h($metadata['description']) . '">';
    $alternates = '';
    foreach ($metadata['alternates'] ?? [] as $language => $url) {
        $alternates .= '<link rel="alternate" hreflang="' . h($language) . '" href="' . h($url) . '">';
    }
    $image = '';
    if (isset($metadata['image'])) {
        $image = '<meta property="og:image" content="' . h($metadata['image']['url']) . '">'
            . '<meta name="twitter:image" content="' . h($metadata['image']['url']) . '">'
            . ($metadata['image']['alt'] === '' ? '' : '<meta property="og:image:alt" content="'
                . h($metadata['image']['alt']) . '"><meta name="twitter:image:alt" content="'
                . h($metadata['image']['alt']) . '">');
    }
    return '<link rel="canonical" href="' . h($metadata['url']) . '">'
        . $alternates
        . '<meta property="og:url" content="' . h($metadata['url']) . '">'
        . '<meta property="og:type" content="' . h($metadata['type']) . '">'
        . '<meta property="og:title" content="' . h($metadata['title']) . '">'
        . '<meta name="twitter:card" content="summary">'
        . '<meta name="twitter:title" content="' . h($metadata['title']) . '">'
        . $description . $image
        . '<script type="application/ld+json">' . $metadata['json'] . '</script>';
}

/** Lightweight publication selection shared by public discovery documents. */
function splitPublicDiscoveryRows(PDO $database, string $siteId, string $now, bool $loreProjection = false): PDOStatement
{
    $query = $database->prepare(
        'SELECT v.slug, v.role_key, v.title, v.language'
        . ($loreProjection ? ', v.content_id, v.metadata_json, (SELECT f.value_json FROM content_field_values f '
            . 'JOIN content_field_definitions d ON d.site_id = f.site_id AND d.field_key = f.field_key '
            . "WHERE f.site_id = v.site_id AND f.version_id = v.version_id AND d.role_key = 'post' "
            . "AND d.field_key = 'inhaltsart' AND f.value_status = 'provided' AND d.public_visible = 1 AND d.sensitive = 0 LIMIT 1) AS lore_kind" : '')
        . ' FROM content_publications p '
        . 'JOIN content_versions v ON v.site_id = p.site_id AND v.version_id = p.version_id '
        . 'AND v.content_id = p.content_id '
        . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id AND i.deleted_at IS NULL '
        . "WHERE p.site_id = :site AND v.lifecycle = 'published' "
        . 'AND COALESCE(p.published_at, p.scheduled_at) <= :now '
        . 'AND (p.expires_at IS NULL OR p.expires_at > :expiry) '
        . 'AND p.version_id = (SELECT p2.version_id FROM content_publications p2 '
        . 'JOIN content_versions v2 ON v2.site_id = p2.site_id AND v2.version_id = p2.version_id '
        . 'AND v2.content_id = p2.content_id '
        . "WHERE p2.site_id = p.site_id AND p2.content_id = p.content_id AND v2.lifecycle = 'published' "
        . 'AND COALESCE(p2.published_at, p2.scheduled_at) <= :inner_now '
        . 'AND (p2.expires_at IS NULL OR p2.expires_at > :inner_expiry) '
        . 'ORDER BY COALESCE(p2.published_at, p2.scheduled_at) DESC, v2.version_no DESC LIMIT 1) '
        . "AND COALESCE(json_type(v.metadata_json, '$.public_unlisted'), '') <> 'true' "
        . ($loreProjection ? "AND (v.role_key = 'post' OR (v.role_key = 'topic' AND v.slug = 'sagen-und-legenden')) " : '')
        . 'ORDER BY v.content_id LIMIT 50001'
    );
    $query->execute(['site' => $siteId, 'now' => $now, 'expiry' => $now,
        'inner_now' => $now, 'inner_expiry' => $now]);
    return $query;
}

/** No bodies, private fields, or unlisted versions are hydrated to decide discovery links. */
function splitDiscoveryLoreAvailable(PDO $database, string $siteId, string $now): bool
{
    require_once __DIR__ . '/split-atlas-editorial.php';
    require_once __DIR__ . '/split-content-types.php';
    $query = splitPublicDiscoveryRows($database, $siteId, $now, true);
    $topics = [];
    $fallback = [];
    while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
        if ($row['role_key'] === 'topic') {
            $topics[] = $row;
            continue;
        }
        $kind = $row['lore_kind'] === null ? null : json_decode($row['lore_kind'], true, 32, JSON_THROW_ON_ERROR);
        $row['public_fields'] = [['field_key' => 'inhaltsart', 'value' => $kind]];
        if (splitAtlasIsLore($row)) { $query->closeCursor(); return true; }
        if (!is_string($kind) || trim($kind) === '') $fallback[] = $row;
    }
    $query->closeCursor();
    if ($topics === []) return false;
    foreach ($fallback as $row) {
        $row['topic_ids'] = splitContentTopicIds($database, $siteId, $row['content_id'], $row['metadata_json']);
        if (splitAtlasIsLore($row, $topics)) return true;
    }
    return false;
}

function splitSitemapXml(string $base): string
{
    $database = splitContentDatabase();
    $siteId = splitSiteConfig()['site_id'];
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $query = splitPublicDiscoveryRows($database, $siteId, $now);
    $locations = [$base => true];
    $roles = [];
    $count = 0;
    while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
        $slug = $row['slug'];
        $roles[$row['role_key']] = true;
        $count++;
        if ($count > 49999) {
            throw new SplitRuntimeException('Die Sitemap überschreitet das URL-Limit.');
        }
        if (!is_string($slug) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1) {
            throw new SplitRuntimeException('Eine veröffentlichte Inhaltsadresse ist für die Sitemap ungültig.');
        }
        $locations[$base . 'index.php?seite=' . rawurlencode($slug)] = true;
    }
    $query->closeCursor();
    foreach (splitPublicOverviewTypes() as $view => $role) {
        if ($view === 'sagen' && (!isset($roles['post']) || !splitDiscoveryLoreAvailable($database, $siteId, $now))) continue;
        if (($role === '' && $count > 0) || isset($roles[$role])) {
            $locations[splitSeoLandingUrl($base, $view, splitSiteConfig(), null)] = true;
        }
    }
    if (count($locations) > 50000) {
        throw new SplitRuntimeException('Die Sitemap überschreitet das URL-Limit.');
    }
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach (array_keys($locations) as $location) {
        $xml .= '<url><loc>' . htmlspecialchars($location, ENT_QUOTES | ENT_XML1, 'UTF-8') . "</loc></url>\n";
    }
    $xml .= "</urlset>\n";
    if (strlen($xml) > 52428800) {
        throw new SplitRuntimeException('Die Sitemap überschreitet das Größenlimit.');
    }
    return $xml;
}

function splitRobotsText(string $base): string
{
    $path = parse_url($base, PHP_URL_PATH);
    if (!is_string($path)) {
        throw new SplitRuntimeException('Der Pfad der öffentlichen Basisadresse ist ungültig.');
    }
    return "User-agent: *\nDisallow: " . $path . "admin\nDisallow: " . $path
        . "api-admin.php\nDisallow: " . $path . "preview.php\nDisallow: " . $path
        . "login.php\nDisallow: " . $path . "logout.php\nSitemap: " . $base . "sitemap.xml\n";
}
