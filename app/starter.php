<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/public-read-snapshot.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/format.php';
require_once __DIR__ . '/article-presentation.php';
require_once __DIR__ . '/plugins.php';
require_once __DIR__ . '/design-presets.php';
require_once __DIR__ . '/contact-inbox.php';

$siteThemeAdapter = __DIR__ . DIRECTORY_SEPARATOR . 'site-theme.php';
if (starterRegularLocalFile($siteThemeAdapter)) {
    require_once $siteThemeAdapter;
}
unset($siteThemeAdapter);

function starterRegularLocalFile(string $path): bool
{
    return is_file($path) && !is_link($path) && realpath($path) === $path;
}

function starterTheme(?string $designPreviewKey = null): array
{
    $theme = function_exists('hybridCmsSiteTheme') ? hybridCmsSiteTheme() : [];
    $theme = is_array($theme) ? $theme : [];
    $class = $theme['class'] ?? null;
    $class = is_string($class) && $class !== 'theme-stone' && preg_match('/\Atheme-[a-z0-9-]{1,63}\z/D', $class) === 1
        ? $class : '';
    $styles = $theme['styles'] ?? [];
    if (!is_array($styles) || !array_is_list($styles) || count($styles) > 8) {
        $styles = [];
    }
    $preset = \HybridCms\Design\selected($designPreviewKey);
    $activeStyles = starterThemeStyles($styles, $preset['stylesheet']);
    if ($preset['stylesheet'] !== null && in_array($preset['stylesheet'], $activeStyles, true)) {
        $class = trim($class . ' ' . $preset['class']);
    }
    return ['class' => $class, 'styles' => $activeStyles, 'key' => $preset['key']];
}

function starterThemeStyles(array $styles, ?string $presetCss = null): array
{
    $assets = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets';
    $approved = [];
    if ($presetCss !== null && starterRegularLocalFile($assets . DIRECTORY_SEPARATOR . $presetCss)) {
        $approved[] = $presetCss;
    }
    if (starterRegularLocalFile($assets . DIRECTORY_SEPARATOR . 'site.css')) {
        $approved[] = 'site.css';
    }
    foreach ($styles as $style) {
        if (!is_string($style) || preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\.css\z/D', $style) !== 1) {
            continue;
        }
        if ($style === 'public.css' || in_array($style, $approved, true)) {
            continue;
        }
        if (starterRegularLocalFile($assets . DIRECTORY_SEPARATOR . $style)) {
            $approved[] = $style;
        }
    }
    return $approved;
}

/** @return array{href:string,type:string}|null */
function starterSiteFavicon(StarterStorage $store): ?array
{
    if (!function_exists('hybridCmsSiteFavicon')) {
        return null;
    }
    try {
        $id = hybridCmsSiteFavicon($store);
        if (is_int($id) && $id > 0) {
            $media = starterMediaFavicon($store, $id);
            if ($media !== null) {
                return $media;
            }
        }
    } catch (\Throwable $problem) {
        error_log('CMS site favicon unavailable: ' . get_class($problem));
    }
    $fallback = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'favicon.svg';
    return starterRegularLocalFile($fallback) ? ['href' => 'favicon.svg', 'type' => 'image/svg+xml'] : null;
}

/** @return array{href:string,type:string}|null */
function starterMediaFavicon(StarterStorage $store, int $id): ?array
{
    if ($store->mediaState() === null) {
        return null;
    }
    $item = \HybridCms\Media\item($store, $id, true);
    if ($item === null || !in_array($item['mimeType'], ['image/png','image/jpeg','image/webp','image/gif'], true)) {
        return null;
    }
    $path = $item['variants']['thumbnail']['path'] ?? '';
    if ($path === '' || $store->mediaFileSize($path) < 1) {
        return null;
    }
    return ['href' => \HybridCms\Media\url($id, 'thumbnail'), 'type' => $item['mimeType']];
}

function starterAuthenticated(): bool
{
    startSession();
    if (empty($_SESSION['admin'])) { return false; }
    $installation = $_SESSION['installation'] ?? null;
    if (!is_string($installation) || !hash_equals(starterInstallationId(), $installation)) {
        unset($_SESSION['admin'],$_SESSION['password_version'],$_SESSION['last_activity'],$_SESSION['installation']);
        return false;
    }
    $version = starterStorage()->passwordVersion();
    $valid = $version !== '' && (int)($_SESSION['last_activity'] ?? 0) >= time()-3600 &&
        is_string($_SESSION['password_version'] ?? null) && hash_equals($version,$_SESSION['password_version']);
    if (!$valid) {
        unset($_SESSION['admin'],$_SESSION['password_version'],$_SESSION['last_activity'],$_SESSION['installation']);
        return false;
    }
    $_SESSION['last_activity'] = time();
    return true;
}

/** Sticky headers are on unless explicitly disabled in the PHP environment. */
function starterStickyEnabled(string $key): bool
{
    $value = getenv($key);
    return !is_string($value) || !in_array(strtolower($value), ['0', 'false', 'no', 'off'], true);
}

/** A valid host environment setting overrides the optional site theme adapter. */
function starterFooterMode(?array $expert = null): string
{
    static $mode = null;
    if ($mode === null) {
        $mode = starterNormalizeFooterMode(getenv('CMS_STICKY_FOOTER'))
            ?? ($expert['footer_mode'] ?? starterSiteFooterMode());
    }
    return $mode;
}

function starterNormalizeFooterMode(mixed $value): ?string
{
    return is_string($value) ? match (strtolower(trim($value))) {
        '0', 'false', 'no', 'off', 'static' => 'static',
        '1', 'true', 'yes', 'on', 'sticky' => 'sticky',
        'fixed' => 'fixed',
        default => null,
    } : null;
}

function starterSiteFooterMode(): string
{
    if (function_exists('hybridCmsSiteFooterMode')) {
        try {
            $value = hybridCmsSiteFooterMode();
            if (in_array($value, ['static', 'sticky', 'fixed'], true)) {
                return $value;
            }
        } catch (\Throwable $problem) {
            error_log('CMS site footer mode unavailable: ' . get_class($problem));
        }
    }
    return 'sticky';
}

function starterHeaders(bool $admin = false): void
{
    $frameSources = $admin ? " frame-src 'self' https://www.youtube-nocookie.com;" : '';
    header("Content-Security-Policy: default-src 'self';$frameSources base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cache-Control: no-store');
    if (getenv('CMS_CANONICAL_ISOLATED_TEST') !== false) {
        require_once __DIR__.'/canonical-editorial-http.php';
        canonicalTestGuard();
    }
    \HybridCms\PublicReads\Snapshot::forRequest($admin, $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['SCRIPT_NAME'] ?? null);
    if ($admin) {
        header('X-Robots-Tag: noindex, nofollow');
    } elseif (function_exists('hybridCmsSiteGuardPublicRoute')) {
        hybridCmsSiteGuardPublicRoute();
    }
}

/**
 * The public identity is explicit per installation, never inferred from Host,
 * forwarded headers, the development server or the database driver.
 */
function starterPublicBaseUrl(): ?string
{
    $configured = getenv('CMS_PUBLIC_BASE_URL');
    if ($configured === false && function_exists('hybridCmsSitePublicBaseUrl')) {
        $configured = hybridCmsSitePublicBaseUrl();
    }
    if (!is_string($configured) || $configured === '' || strlen($configured) > 1024 ||
        !filter_var($configured, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($configured);
    return is_array($parts) ? starterCanonicalBase($parts) : null;
}

function starterCanonicalBase(array $parts): ?string
{
    if (($parts['scheme'] ?? '') !== 'https' ||
        array_intersect(['user','pass','query','fragment'], array_keys($parts))) {
        return null;
    }
    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    // A real DNS-shaped name is required. Reject local names and numeric hosts.
    if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
        !preg_match('/\.[a-z][a-z0-9-]*\z/D', $host) ||
        str_ends_with($host, '.localhost') || str_ends_with($host, '.local') ||
        !preg_match('~\A(?:/[A-Za-z0-9._\~-]+)*/?\z~D', $path) ||
        array_intersect(['.', '..'], explode('/', $path))) {
        return null;
    }
    $port = isset($parts['port']) && $parts['port'] !== 443 ? ':' . $parts['port'] : '';
    return 'https://' . $host . $port . rtrim($path, '/') . '/';
}

const STARTER_WEBSITE_FRAGMENT = '#website';

/** The supplied record must be the same publicPage() projection already rendered in HTML. */
function starterPageMetadata(string $name, bool $home, ?array $published): ?array
{
    if (http_response_code() >= 400 || ($home && $published !== null) ||
        (!$home && ($published === null || !\HybridCms\Content\isPubliclyVisible($published)))) {
        return null;
    }
    $base = starterPublicBaseUrl();
    if ($base === null) {
        return null;
    }
    if ($home) {
        $parts = [$base, ['@type'=>'WebSite', '@id'=>$base . STARTER_WEBSITE_FRAGMENT, 'name'=>$name]];
    } else {
        $parts = starterContentMetadata($base, $published);
    }
    return $parts === null ? null : starterEncodeMetadata(...$parts);
}

function starterContentMetadata(string $base, array $published): ?array
{
    $slug = $published['slug'] ?? null;
    $title = $published['title'] ?? null;
    if (!is_string($slug) || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) ||
        !is_string($title) || $title === '') {
        return null;
    }
    $type = $published['type'] ?? null;
    if (in_array($type, ['service','reference','project','chapter','source','topic'], true) &&
        array_key_exists('summary', $published)) {
        return starterStructuredMetadata($base,$slug,$title,$type,$published['summary']);
    }
    return strlen($slug) <= 100 && in_array($type, ['post','page','project'], true)
        ? starterClassicMetadata($base,$slug,$title,$type,$published) : null;
}

function starterStructuredMetadata(string $base, string $slug, string $title, string $type, mixed $summary): array
{
    $route = $type === 'topic' ? 'topics.php' : 'structured.php';
    $url = $base . $route . '?slug=' . rawurlencode($slug);
    $schemaType = match ($type) {
        'service' => 'Service',
        'topic' => 'Thing',
        default => 'CreativeWork',
    };
    $data = ['@type'=>$schemaType,'@id'=>$url . '#item','name'=>$title,'mainEntityOfPage'=>['@id'=>$url]];
    if (is_string($summary) && $summary !== '') {
        $data['description'] = $summary;
    }
    $data['isPartOf'] = ['@id'=>$base . STARTER_WEBSITE_FRAGMENT];
    return [$url,$data];
}

function starterClassicMetadata(string $base, string $slug, string $title, string $type, array $published): array
{
    $url = $base . 'index.php?seite=' . rawurlencode($slug);
    if ($type === 'post') {
        $data = ['@type'=>'Article','@id'=>$url . '#article','headline'=>$title,'mainEntityOfPage'=>['@id'=>$url]];
        $date = \HybridCms\ClassicMetadata\date($published) ?? starterRecordedPublicationDate($published['published_at'] ?? '');
        if ($date !== null) {
            $data['datePublished'] = $date;
        }
    } else {
        $data = ['@type'=>'WebPage','@id'=>$url,'name'=>$title];
        $date = \HybridCms\ClassicMetadata\date($published);
        if ($date !== null) { $data['datePublished'] = $date; }
    }
    $excerpt = $published['excerpt'] ?? null;
    if (is_string($excerpt) && $excerpt !== '') {
        $data['description'] = $excerpt;
    }
    $data['isPartOf'] = ['@id'=>$base . STARTER_WEBSITE_FRAGMENT];
    if (function_exists('hybridCmsSiteClassicMetadata')) {
        $data = hybridCmsSiteClassicMetadata($published, $data);
    }
    return [$url,$data];
}

function starterRecordedPublicationDate(mixed $value): ?string
{
    if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})T/', $value, $parts) ||
        !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
        return null;
    }
    // Use the recorded calendar date; do not infer a publication time.
    return substr($value, 0, 10);
}

function starterEncodeMetadata(string $url, array $data): array
{
    $data += ['@context'=>'https://schema.org', 'inLanguage'=>'de', 'url'=>$url];
    // This is an HTML script raw-text element, so "<" must never be literal.
    $openGraph = [
        'og:url' => $url,
        'og:title' => $data['headline'] ?? $data['name'],
        'og:type' => $data['@type'] === 'Article' ? 'article' : 'website',
    ];
    if (isset($data['description'])) {
        $openGraph['og:description'] = $data['description'];
    }
    return ['url'=>$url, 'openGraph'=>$openGraph, 'json'=>json_encode($data,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)];
}

function starterPublicReleaseId(bool $home, ?array $published, bool $isPreview): ?string
{
    if ($isPreview || (!$home && !\HybridCms\Content\isPubliclyVisible($published ?? []))) {
        return null;
    }
    $release = getenv('CMS_PUBLIC_RELEASE_ID');
    // Keep this public marker format aligned with the CMS-07 verifier.
    return is_string($release) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D', $release) === 1
        ? $release : null;
}

/** Render desktop and mobile links from one catalogue. */
function starterPublicNavigation(bool $home): string
{
    $links = [
        ['index.php', 'Startseite'],
        ['structured.php', 'Inhalte'],
        ['structured.php?type=chapter', 'Bibliothek'],
        ['topics.php', 'Themen'],
        ['suche', 'Suche'],
        ['admin.php', 'Redaktion'],
    ];
    if (\HybridCms\ContactInbox\available()) {
        array_splice($links, -1, 0, [['contact.php', 'Kontakt']]);
    }
    if (\HybridCms\Zeitspuren\active()) {
        array_splice($links, 4, 0, [['chronologie.php', 'Zeitreise'], ['chronologie.php?kind=place', 'Orte']]);
    }
    $html = '';
    foreach ($links as [$href, $label]) {
        $current = $home && $href === 'index.php' ? ' aria-current="page"' : '';
        $class = $href === 'admin.php' ? ' class="public-nav-admin"' : '';
        $html .= '<a' . $class . ' href="' . h($href) . '"' . $current . '>' . h($label) . '</a>';
    }
    return $html;
}

function starterPage(
    string $title,
    bool $schemaHome = false,
    ?array $schemaContent = null,
    bool $isPreview = false,
    ?string $designPreviewKey = null,
): void
{
    if ($isPreview) { \HybridCms\PublicReads\Snapshot::end(); }
    $store = starterStorage();
    $name = $store->name();
    $routeIntro = !$schemaHome && !$isPreview && $schemaContent === null
        && function_exists('hybridCmsSitePublicRouteIntro') ? hybridCmsSitePublicRouteIntro($store) : null;
    if (is_array($routeIntro)) {
        $title = (string) $routeIntro['title'];
    }
    $GLOBALS['starterFallbackBreadcrumb'] = !$schemaHome && !$isPreview
        ? [['label' => 'Startseite', 'href' => 'index.php'], ['label' => $title]] : [];
    $preview = $isPreview ? $designPreviewKey : null;
    $theme = starterTheme($preview);
    \HybridCms\TemplateEngine\activate($theme['class']);
    $expert = \HybridCms\Design\activeExpert($preview);
    $portableNavigation = !function_exists('hybridCmsSiteMobileMenu') && !function_exists('hybridCmsSitePrimaryCollectionLinks')
        && starterRegularLocalFile(dirname(__DIR__) . '/public/assets/site-design-navigation.css');
    $links = $portableNavigation ? starterPublicNavigation($schemaHome) : '';
    $favicon = starterSiteFavicon($store);
    $metadata = $isPreview ? null : starterPageMetadata($name, $schemaHome, $schemaContent);
    $release = starterPublicReleaseId($schemaHome, $schemaContent, $isPreview);
    $stickyHeader = starterStickyEnabled('CMS_STICKY_HEADER');
    $footerMode = starterFooterMode($expert); ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title . ' · ' . $name) ?></title>
<?php
if ($favicon !== null) {
    echo '<link rel="icon" href="' . h($favicon['href']) . '" type="' . h($favicon['type']) . '">' . PHP_EOL;
}
if ($isPreview) { echo '<meta name="robots" content="noindex,nofollow">' . PHP_EOL; }
if ($release !== null) {
    echo '<meta name="cms-release" content="' . h($release) . '">' . PHP_EOL;
}
if ($metadata !== null) {
    echo '<link rel="canonical" href="' . h($metadata['url']) . '">' . PHP_EOL .
        '<script type="application/ld+json">' . $metadata['json'] . '</script>' . PHP_EOL;
    if (isset($metadata['openGraph']['og:description'])) {
        echo '<meta name="description" content="' . h($metadata['openGraph']['og:description']) . '">' . PHP_EOL;
    }
    foreach ($metadata['openGraph'] as $property => $value) {
        echo '<meta property="' . h($property) . '" content="' . h($value) . '">' . PHP_EOL;
    }
}
?><link rel="stylesheet" href="assets/public.css">
<?php
foreach ($theme['styles'] as $style) {
    echo '<link rel="stylesheet" href="assets/' . h($style) . '">' . PHP_EOL;
}
if ($portableNavigation) { echo '<link rel="stylesheet" href="assets/site-design-navigation.css">' . PHP_EOL; }
if ($expert !== null) {
    $query = $preview !== null ? '?vorschau=' . rawurlencode($preview) : '';
    echo '<link rel="stylesheet" href="design-settings.css.php' . h($query) . '">' . PHP_EOL;
}
if (function_exists('hybridCmsSiteHead')) { echo hybridCmsSiteHead(); }
echo '<link rel="stylesheet" href="assets/article-presentation.css">' . PHP_EOL;
if (getenv('CMS_STATIC_EXPORT') !== '1') {
    echo '<script src="assets/article-presentation.js" defer></script>' . PHP_EOL;
}
?>
</head>
<body class="theme-stone starter<?= $theme['class'] === '' ? '' : ' ' . h($theme['class']) ?>" data-footer-mode="<?= h($footerMode) ?>"<?= $isPreview ? ' data-preview="true"' : '' ?><?= $stickyHeader ? ' data-sticky-header="true"' : '' ?><?= $footerMode === 'sticky' ? ' data-sticky-footer="true"' : '' ?><?= function_exists('hybridCmsSiteBodyAttributes') ? hybridCmsSiteBodyAttributes() : ' data-site-design="' . h($theme['key']) . '"' ?><?= $expert !== null ? ' data-design-custom="true"' : '' ?>>
<a class="skip" href="#inhalt">Zum Inhalt springen</a>
<?php if (!\HybridCms\TemplateEngine\header($name, starterPublicNavigation($schemaHome), $stickyHeader)): ?>
<header class="header"<?= $stickyHeader ? ' data-sticky="true"' : '' ?>>
<a class="brand" href="index.php"><?= h($name) ?></a>
<nav class="public-nav" aria-label="Öffentliche Bereiche">
<?php if ($portableNavigation) { echo $links; } else { ?>
<a href="index.php"<?= $schemaHome ? ' aria-current="page"' : '' ?>>Startseite</a>
<?php if (function_exists('hybridCmsSitePrimaryCollectionLinks')) { echo hybridCmsSitePrimaryCollectionLinks(); } else { ?>
<a href="structured.php">Inhalte</a>
<a href="structured.php?type=chapter">Bibliothek</a>
<?php } ?>
<a href="topics.php">Themen</a>
<a href="suche">Suche</a>
<?php if (!function_exists('hybridCmsSitePrimaryCollectionLinks') && \HybridCms\ContactInbox\available()): ?><a href="contact.php">Kontakt</a><?php endif; ?>
<a class="public-nav-admin" href="admin.php">Redaktion</a>
<?php } ?>
</nav>
<?php if ($portableNavigation) { ?>
<details class="site-mobile-menu"><summary>Menü</summary>
<nav class="site-mobile-links" aria-label="Öffentliche Bereiche"><?= $links ?></nav></details>
<?php } elseif (function_exists('hybridCmsSiteMobileMenu')) { echo hybridCmsSiteMobileMenu($schemaHome); } ?>
</header>
<?php endif; ?>
<main id="inhalt" class="starter-main" tabindex="-1">
<?php \HybridCms\TemplateEngine\begin($schemaHome, $schemaContent, basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'))); ?>
<?php if ($isPreview) {
    $banner = $designPreviewKey === null
        ? 'Entwurfsvorschau · nicht veröffentlicht · diese Ansicht ändert den Status nicht'
        : 'Gestaltungsvorschau · nur sichtbar für die Redaktion · nicht gespeichert';
    echo '<aside class="preview-banner" role="status">' . h($banner) . '</aside>' . PHP_EOL;
} ?>
<?php
    if (!$isPreview) {
        echo \HybridCms\Plugins\renderSlot('public.main.before');
        if (is_array($routeIntro)) {
            starterRenderPublicRouteIntro($routeIntro);
        }
    }
}

/** Render only the already-published page projection supplied by a site adapter. */
function starterRenderPublicRouteIntro(array $page): void
{
    echo '<section class="public-section public-route-intro" aria-label="' . h((string)$page['title']) . '">';
    echo '<h2>' . h((string)$page['title']) . '</h2>';
    if (($page['excerpt'] ?? '') !== '') {
        echo '<p class="lead">' . h((string)$page['excerpt']) . '</p>';
    }
    echo '<div class="article-body">' . renderBody((string)$page['body'], (string)($page['body_format'] ?? 'plain')) . '</div></section>';
}

/** The same article presentation is used for public and private views. */
/** Internal navigation only; the final list item is the current view. */
function starterBreadcrumb(array $items): void
{
    if ($items === []) {
        return;
    }
    $GLOBALS['starterFallbackBreadcrumb'] = [];
    echo '<nav class="public-breadcrumb" aria-label="Brotkrumen"><ol>';
    foreach ($items as $index => $item) {
        $label = h($item['label']);
        echo '<li>';
        if ($index === array_key_last($items)) {
            echo '<span aria-current="page">' . $label . '</span>';
        } elseif (isset($item['href']) && (!function_exists('hybridCmsSitePublicRouteHrefVisible')
            || hybridCmsSitePublicRouteHrefVisible($item['href'], starterStorage()))) {
            echo '<a href="' . h($item['href']) . '">' . $label . '</a>';
        } else {
            echo '<span>' . $label . '</span>';
        }
        echo '</li>';
    }
    echo '</ol></nav>';
}

/** The installation selects existing public pages; no texts are supplied by the CMS. */
function starterLegalPages(StarterStorage $store): array
{
    $file = dirname(__DIR__) . '/config/legal-pages.json';
    if (!starterRegularLocalFile($file) || !is_readable($file)) {
        return [];
    }
    $json = file_get_contents($file, false, null, 0, 4097);
    if ($json === false || strlen($json) > 4096) {
        return [];
    }
    $slugs = json_decode($json, true, 4);
    if (!is_array($slugs) || !array_is_list($slugs) || count($slugs) > 20) {
        return [];
    }
    $pages = [];
    foreach ($slugs as $slug) {
        if (!is_string($slug) || strlen($slug) > 100 || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)) {
            continue;
        }
        $page = $store->publicPage($slug);
        if ($page !== null && $page['type'] === 'page') {
            $pages[$slug] = $page;
        }
    }
    return $pages;
}

function starterArticle(array $page): void
{
    cmsReadingArticle($page);
}

function starterEnd(): void
{
    $footerMode = starterFooterMode();
    $legacySticky = $footerMode === 'sticky' ? ' data-sticky="true"' : '';
    $legalLink = starterLegalPages(starterStorage()) === [] ? '' : '<a href="rechtliches.php">Rechtliches</a>';
    $contactLink = \HybridCms\ContactInbox\available() ? '<a href="contact.php">Kontakt</a>' : '';
    $navigation = function_exists('hybridCmsSiteFooterLinks')
        ? hybridCmsSiteFooterLinks()
        : '<a href="index.php">Startseite</a><a href="structured.php">Inhalte</a><a href="topics.php">Themen</a><a href="suche">Suche</a>' . $legalLink . $contactLink . '<a href="admin.php">Redaktion</a>';
    starterBreadcrumb($GLOBALS['starterFallbackBreadcrumb'] ?? []);
    \HybridCms\TemplateEngine\end();
    echo '</main><footer class="starter-footer" data-footer-mode="' . h($footerMode) . '"' . $legacySticky
        . '><div class="starter-footer-identity"><span class="starter-footer-brand">' . h(starterStorage()->name()) . '</span>'
        . \HybridCms\Plugins\renderSlot('public.footer.note')
        . '<span class="starter-footer-note">Öffentliche Ansicht · Entwürfe bleiben privat</span></div>'
        . '<nav class="starter-footer-navigation" aria-label="Fußzeilennavigation">' . $navigation
        . '</nav></footer></body></html>';
    \HybridCms\PublicReads\Snapshot::end();
}

function starterText(array $input, string $key, int $max): string
{
    $value = $input[$key] ?? null;
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Eingabe nicht gültig: ' . $key);
    }
    return trim($value);
}

function starterError(Throwable $error): never
{
    if (function_exists('canonicalRenderAbort')) canonicalRenderAbort();
    // Do not disclose database paths or exception contents to public visitors.
    error_log('CMS request failed: ' . get_class($error) . ': ' . $error->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Die Website ist vorübergehend nicht verfügbar.');
}
