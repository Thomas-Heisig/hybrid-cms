<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';

const CMS_SITEMAP_URL_LIMIT = 50000;
const CMS_SITEMAP_BATCH_SIZE = 50;

function publicSitemapAdd(array &$locations, string $url): void
{
    $locations[$url] = true;
    if (count($locations) > CMS_SITEMAP_URL_LIMIT) {
        throw new RuntimeException('Sitemap URL limit exceeded.');
    }
}

/** Use the same registered-route visibility policy as navigation and breadcrumbs. */
function publicSitemapAddVisible(array &$locations, StarterStorage $store, string $base, string $url): void
{
    if (!str_starts_with($url, $base)) {
        throw new RuntimeException('Sitemap URL is outside the configured public base.');
    }
    $href = substr($url, strlen($base));
    if (!function_exists('hybridCmsSitePublicRouteHrefVisible') ||
        hybridCmsSitePublicRouteHrefVisible($href, $store)) {
        publicSitemapAdd($locations, $url);
    }
}

function publicSitemapLocations(StarterStorage $store, string $base): array
{
    $locations = [$base => true];
    foreach (['suche', 'topics.php', 'structured.php', 'structured.php?type=chapter', 'chronologie.php'] as $route) {
        publicSitemapAddVisible($locations, $store, $base, $base . $route);
    }
    $siteRoutes = function_exists('hybridCmsSiteSitemapRoutes') ? hybridCmsSiteSitemapRoutes() : [];
    foreach (array_slice($siteRoutes, 0, 20) as $route) {
        if (is_string($route) && preg_match('/\A[a-z0-9][a-z0-9-]{0,80}\.php\z/D', $route)) {
            publicSitemapAddVisible($locations, $store, $base, $base . $route);
        }
    }
    if (starterLegalPages($store) !== []) {
        publicSitemapAddVisible($locations, $store, $base, $base . 'rechtliches.php');
    }
    $cursor = 0;
    do {
        $batch = $store->publicContentWindow($cursor, CMS_SITEMAP_BATCH_SIZE, null);
        foreach ($batch as $published) {
            $id = (int) $published['id'];
            if ($id <= $cursor) {
                throw new RuntimeException('Sitemap content window did not advance.');
            }
            $cursor = $id;
            $entry = starterContentMetadata($base, $published);
            if ($entry !== null) {
                publicSitemapAddVisible($locations, $store, $base, $entry[0]);
            }
        }
    } while (count($batch) === CMS_SITEMAP_BATCH_SIZE);

    foreach ($store->structuredItems(true) as $published) {
        $entry = starterContentMetadata($base, $published->toArray());
        if ($entry !== null) {
            publicSitemapAddVisible($locations, $store, $base, $entry[0]);
        }
    }
    return array_keys($locations);
}

function publicSitemapXml(StarterStorage $store, string $base): string
{
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach (publicSitemapLocations($store, $base) as $url) {
        $xml .= '<url><loc>' . htmlspecialchars($url, ENT_QUOTES | ENT_XML1, 'UTF-8') . "</loc></url>\n";
    }
    // A sitemap is limited to 50 MB before compression.
    if (strlen($xml) + 10 > 52428800) {
        throw new RuntimeException('Sitemap size limit exceeded.');
    }
    return $xml . "</urlset>\n";
}

function publicRobotsText(?string $base): string
{
    if ($base === null) {
        return "User-agent: *\nDisallow: /\n";
    }
    $mount = (string) parse_url($base, PHP_URL_PATH);
    return "User-agent: *\nDisallow: " . $mount . "admin.php\nDisallow: "
        . $mount . "preview.php\nSitemap: " . $base . "sitemap.xml\n";
}

starterHeaders();
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD', true, 405);
    exit;
}
$document = $_GET['document'] ?? null;
try {
    $base = starterPublicBaseUrl();
    if ($document === 'robots') {
        header('Content-Type: text/plain; charset=UTF-8');
        if ($method === 'GET') {
            echo publicRobotsText($base);
        }
    } elseif ($document === 'sitemap' && $base !== null) {
        $xml = publicSitemapXml(starterStorage(), $base);
        header('Content-Type: application/xml; charset=UTF-8');
        if ($method === 'GET') {
            echo $xml;
        }
    } else {
        header('Content-Type: text/plain; charset=UTF-8', true, 404);
    }
} catch (Throwable $problem) {
    starterError($problem);
}
