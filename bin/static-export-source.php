<?php
declare(strict_types=1);

// An isolated, explicit CLI reader for export-static.py. Never web-accessible.
if (PHP_SAPI !== 'cli' || $argc < 2) { exit(2); }

function exportStaticManifest(): array
{
    require_once __DIR__ . '/../app/starter.php';
    require_once __DIR__ . '/../app/chronology.php';
    $store = starterStorage();
    $classic = array_column($store->contents(true), 'slug');
    $items = $topics = [];
    $structured = $store->structuredItems(true);
    foreach ($structured as $item) {
        if ($item->type === \HybridCms\Content\StructuredType::topic) {
            $topics[] = $item->slug;
        } else {
            $items[] = $item->slug;
        }
    }
    $events = \HybridCms\Chronology\publicEntries($structured, '', '', 'event_desc');
    return [
        'classic' => $classic, 'structured' => $items, 'topics' => $topics,
        'legal' => starterLegalPages($store) !== [],
        'chronologyPages' => max(1, (int)ceil(count($events) / 30)),
        'base' => starterPublicBaseUrl(),
    ];
}

function exportStaticMedia(int $id, string $variant): void
{
    require_once __DIR__ . '/../app/starter.php';
    $store = starterStorage();
    $item = \HybridCms\Media\publicItem($store, $id);
    // Refuse unsupported types before opening their bytes, including audio.
    if ($item === null || !in_array($item['mimeType'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true)) {
        exit(4);
    }
    $file = \HybridCms\Media\fileFor($store, $item, $variant, false);
    if ($file === null) { exit(4); }
    // Preserve only public, static-safe image responses and PDFs in this increment.
    if (!in_array($file['mimeType'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'], true)) {
        exit(4);
    }
    echo $file['mimeType'] . "\n" . $file['bytes'];
}

function exportStaticLocalImage(string $relative): void
{
    require_once __DIR__ . '/../app/starter.php';
    // Only the two neutral, decorative program assets, never another image directory.
    $decorative = in_array($relative, ['assets/design/heimatatlas-bildmarke.webp','assets/design/heimatatlas-landschaft.webp'], true);
    if (!$decorative && !\HybridCms\LocalImages\accepts($relative)) { exit(3); }
    $expectedRoot = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public';
    $root = realpath($expectedRoot);
    if ($root === false || $root !== $expectedRoot || is_link($expectedRoot)) { exit(3); }
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    if (!starterRegularLocalFile($path) || filesize($path) > \HybridCms\Media\MAX_UPLOAD_BYTES) {
        exit(3);
    }
    $bytes = file_get_contents($path);
    $mime = $bytes === false ? null : (@getimagesizefromstring($bytes)['mime'] ?? null);
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) { exit(3); }
    echo $mime . "\n" . \HybridCms\Media\publicImageBytes($bytes, $mime);
}

function exportStaticRender(string $route, string $query): void
{
    $routes = ['index.php','structured.php','topics.php','rechtliches.php','chronologie.php','design-settings.css.php'];
    if (!in_array($route, $routes, true)) { exit(3); }
    parse_str($query, $_GET);
    if ($route === 'design-settings.css.php' && $_GET !== []) { exit(3); }
    $_POST = $_COOKIE = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/' . $route . ($query === '' ? '' : '?' . $query);
    $_SERVER['SCRIPT_NAME'] = '/' . $route;
    $_SERVER['HTTPS'] = 'on';
    http_response_code(200);
    register_shutdown_function(static function (): void {
        if (http_response_code() !== 200 || error_get_last() !== null &&
            in_array(error_get_last()['type'], [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR], true)) {
            exit(3);
        }
    });
    $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . $route;
    if (!is_file($script) || is_link($script) || realpath($script) !== $script) { exit(3); }
    require $script;
}

try {
    putenv('CMS_STATIC_EXPORT=1');
    switch ($argv[1]) {
        case 'manifest':
            if ($argc !== 2) { exit(2); }
            echo json_encode(exportStaticManifest(), JSON_THROW_ON_ERROR);
            break;
        case 'render':
            if ($argc !== 4) { exit(2); }
            exportStaticRender($argv[2], $argv[3]);
            break;
        case 'media':
            if ($argc !== 4 || !preg_match('/\A[1-9][0-9]{0,8}\z/D', $argv[2]) ||
                !in_array($argv[3], ['original','thumbnail','medium','large'], true)) { exit(2); }
            exportStaticMedia((int)$argv[2], $argv[3]);
            break;
        case 'local-image':
            if ($argc !== 3) { exit(2); }
            exportStaticLocalImage($argv[2]);
            break;
        default:
            exit(2);
    }
} catch (Throwable $problem) {
    fwrite(STDERR, "Öffentliche Exportquelle konnte nicht gelesen werden.\n");
    exit(3);
}
