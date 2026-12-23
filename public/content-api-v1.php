<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function content_api_reply(int $status, array $response, string $method): never
{
    $json = json_encode(['version' => 1] + $response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    http_response_code($status);
    if ($method !== 'HEAD') { echo $json; }
    exit;
}

function content_api_integer(string $key, int $min, int $max, ?int $default = null): ?int
{
    if (!array_key_exists($key, $_GET)) { return $default; }
    $value = $_GET[$key];
    if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value)) {
        throw new InvalidArgumentException();
    }
    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    if ($number === false) { throw new InvalidArgumentException(); }
    return $number;
}

function content_api_item(array $row): array
{
    $item = [
        'id' => (string)$row['id'],
        'type' => $row['type'],
        'slug' => $row['slug'],
        'title' => mb_substr($row['title'], 0, 180),
        'summary' => mb_substr($row['excerpt'], 0, 1000),
        // Relative to the site's public root, never built from request headers.
        'path' => 'index.php?seite=' . rawurlencode($row['slug']),
    ];
    $date = \HybridCms\ClassicMetadata\date($row);
    if ($date !== null) { $item['editorial_publication_date'] = $date; }
    return $item;
}

if (getenv('CMS_PUBLIC_API_ENABLED') !== '1' || ($_SERVER['PATH_INFO'] ?? '') !== '') {
    content_api_reply(404, ['error' => 'not_found'], $method);
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    content_api_reply(405, ['error' => 'method_not_allowed'], $method);
}
try {
    if (strlen($_SERVER['QUERY_STRING'] ?? '') > 256 || array_diff(array_keys($_GET), ['id', 'type', 'after', 'limit'])) {
        throw new InvalidArgumentException();
    }
    $id = content_api_integer('id', 1, PHP_INT_MAX);
    $after = content_api_integer('after', 0, PHP_INT_MAX, 0);
    $limit = content_api_integer('limit', 1, 50, 20);
    $type = $_GET['type'] ?? null;
    if (($type !== null && !in_array($type, ['page', 'post', 'project'], true))
        || ($id !== null && count($_GET) !== 1)) {
        throw new InvalidArgumentException();
    }
} catch (InvalidArgumentException) {
    content_api_reply(400, ['error' => 'invalid_query'], $method);
}

try {
    require_once __DIR__ . '/../app/storage.php';
    $storage = starterStorage();
    if ($id !== null) {
        $row = $storage->publicContentSummary($id);
        content_api_reply($row === null ? 404 : 200,
            $row === null ? ['error' => 'not_found'] : ['item' => content_api_item($row)], $method);
    }

    $rows = $storage->publicContentWindow($after, $limit + 1, $type);
    $hasNext = count($rows) > $limit;
    if ($hasNext) { array_pop($rows); }
    content_api_reply(200, [
        'items' => array_map('content_api_item', $rows),
        'next_after' => $hasNext ? (string)$rows[array_key_last($rows)]['id'] : null,
    ], $method);
} catch (Throwable $error) {
    error_log('Content API unavailable: ' . get_class($error));
    content_api_reply(503, ['error' => 'unavailable'], $method);
}
