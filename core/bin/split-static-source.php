<?php
declare(strict_types=1);

// Read-only CLI adapter for the public rendering pipeline. Never serve this file over HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
putenv('CMS_PAGE_METRICS_DISABLE=1');
require_once __DIR__ . '/../app/split-runtime.php';
require_once __DIR__ . '/../app/split-search-metadata.php';
require_once __DIR__ . '/../app/split-page-metrics.php';
require_once __DIR__ . '/../app/split-media-captions.php';
require_once __DIR__ . '/../app/split-atlas-places.php';

try {
    // These are the only primary database handles used by the public renderer.
    splitContentDatabase()->exec('PRAGMA query_only = ON');
    splitCmsDatabase()->exec('PRAGMA query_only = ON');
    $site = splitSiteInstance();
    if (($argv[1] ?? '') === 'manifest' && $argc === 2) {
        $pages = splitPublishedPages();
        $rows = []; $media = []; $tracks = [];
        foreach ($pages as $page) {
            $rows[] = ['slug' => $page['slug'], 'language' => $page['language'], 'version' => $page['version_id'], 'title' => $page['title'], 'summary' => $page['summary'] ?? '', 'role' => $page['role_key']];
            foreach (array_merge($page['public_media'], $page['public_attachments']) as $asset) {
                $media[$asset['media_id'] . ':' . $asset['file_id']] = $asset['mime_type'] ?? 'image';
            }
            foreach (splitCaptionPublicTracks(splitContentDatabase(), $site['site_id'], $page) as $id => $track) {
                $tracks[$page['slug'] . ':' . $id] = true;
            }
        }
        $assets = [];
        $theme = splitThemeSelection();
        if ($theme !== null) {
            $catalog = splitThemeCatalog();
            foreach (splitThemeEffectiveSettings($theme) as $key => $value) {
                if (($catalog[$theme]['config_schema'][$key]['type'] ?? null) === 'media'
                    && is_string($value) && str_starts_with($value, 'asset:')) {
                    $url = splitThemeAssetUrl($value);
                    if ($url !== null) $assets[] = $url;
                }
            }
        }
        if ($theme === 'heimatatlas' && ($map = splitAtlasMapConfig()) !== null) {
            $assets[] = 'assets/' . $map['image'];
        }
        // Metadata only; do not dump content, site configuration, accounts, or private evidence.
        echo json_encode(['pages' => $rows, 'media' => $media, 'tracks' => $tracks,
            'language' => $site['language'], 'source_base' => splitPublicBaseUrl(),
            'views' => array_keys(splitPublicOverviewTypes()), 'assets' => $assets], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if (($argv[1] ?? '') !== 'render' || $argc !== 4) {
        throw new RuntimeException('Invalid static source invocation.');
    }
    $path = $argv[2];
    $raw = $argv[3];
    if (strlen($raw) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $raw)) throw new RuntimeException('Invalid query.');
    parse_str($raw, $query);
    foreach ($query as $value) if (!is_string($value)) throw new RuntimeException('Invalid query.');
    $allow = match ($path) {
        'index.php' => ['seite', 'ansicht', 'sprache'],
        'theme.php' => [],
        'theme-asset.php' => ['name'],
        'media.php' => ['id', 'file', 'thumb'],
        'bilderbibliothek.php' => ['id', 'file'],
        'captions.php' => ['seite', 'track', 'format'],
        default => throw new RuntimeException('Not a static export route.'),
    };
    if (array_diff(array_keys($query), $allow) !== []) throw new RuntimeException('Forbidden query.');
    if (($path === 'index.php' || $path === 'captions.php') && isset($query['seite'])) {
        // In particular, do not export a public-unlisted address, even when passed manually.
        $listed = splitDashboardPublicContent(splitContentDatabase(), $site['site_id']);
        if (!array_filter($listed, static fn(array $p): bool => !$p['unlisted'] && $p['slug'] === $query['seite'])) {
            throw new RuntimeException('Not a listed publication.');
        }
    }
    $file = dirname(__DIR__, 2) . '/public/' . $path;
    if (!is_file($file) || is_link($file)) throw new RuntimeException('Public renderer missing.');
    $_GET = $query; $_POST = $_COOKIE = $_FILES = $_REQUEST = [];
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/' . $path,
        'SCRIPT_FILENAME' => $file, 'REQUEST_URI' => '/' . $path . ($raw === '' ? '' : '?' . $raw),
        'HTTP_ACCEPT_LANGUAGE' => $site['language'], 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'];
    http_response_code(200);
    // Capture HTTP status even when a public endpoint uses exit; stdout is the representation.
    if (in_array($path, ['index.php', 'bilderbibliothek.php'], true)) ob_start();
    register_shutdown_function(static function (): void {
        $failure = error_get_last();
        $fatal = $failure !== null && in_array($failure['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true);
        fwrite(STDERR, "\nSTATIC_STATUS=" . ($fatal ? 503 : (http_response_code() ?: 200)) . "\n");
    });
    require $file;
} catch (Throwable $error) {
    // Do not include private filesystem paths or content in failure reports.
    fwrite(STDERR, "Static source rejected the request.\n");
    exit(1);
}
