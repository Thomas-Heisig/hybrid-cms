<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function structured_api_reply(int $status, array $response, string $method): never
{
    $json = json_encode(['version' => 1] + $response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    http_response_code($status);
    if ($method !== 'HEAD') { echo $json; }
    exit;
}

function structured_api_integer(string $key, int $min, int $max, ?int $default = null): ?int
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

function structured_api_item(\HybridCms\Content\StructuredItem $item): array
{
    $path = $item->type === \HybridCms\Content\StructuredType::topic
        ? 'topics.php?slug=' . rawurlencode($item->slug)
        : 'structured.php?slug=' . rawurlencode($item->slug);
    return [
        'id' => (string)$item->id,
        'type' => $item->type->value,
        'slug' => $item->slug,
        'title' => mb_substr($item->title, 0, 180),
        'summary' => mb_substr($item->summary, 0, 1000),
        'path' => $path,
        'relations' => \HybridCms\Content\getPublicRelationReferences($item->id),
    ];
}

if (getenv('CMS_STRUCTURED_API_ENABLED') !== '1' || ($_SERVER['PATH_INFO'] ?? '') !== '') {
    structured_api_reply(404, ['error' => 'not_found'], $method);
}
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    structured_api_reply(405, ['error' => 'method_not_allowed'], $method);
}

try {
    if (strlen($_SERVER['QUERY_STRING'] ?? '') > 256 ||
        array_diff(array_keys($_GET), ['id', 'type', 'topic', 'after', 'limit'])) {
        throw new InvalidArgumentException();
    }
    $id = structured_api_integer('id', 1, PHP_INT_MAX);
    $after = structured_api_integer('after', 0, PHP_INT_MAX, 0);
    $limit = structured_api_integer('limit', 1, 50, 20);
    // Load the enum only after the method/feature gate, before validating type filters.
    require_once __DIR__ . '/../app/content-model.php';
    $typeName = $_GET['type'] ?? null;
    $type = $typeName === null ? null :
        (is_string($typeName) ? \HybridCms\Content\StructuredType::tryFrom($typeName) : null);
    $topicSlug = $_GET['topic'] ?? null;
    if (($typeName !== null && $type === null) ||
        ($topicSlug !== null && (!is_string($topicSlug) || strlen($topicSlug) > 100 ||
            !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $topicSlug))) ||
        ($id !== null && count($_GET) !== 1)) {
        throw new InvalidArgumentException();
    }
} catch (InvalidArgumentException) {
    structured_api_reply(400, ['error' => 'invalid_query'], $method);
} catch (Throwable $error) {
    error_log('Structured content API unavailable: ' . get_class($error));
    structured_api_reply(503, ['error' => 'unavailable'], $method);
}

try {
    require_once __DIR__ . '/../app/relations.php';
    $storage = starterStorage();
    if ($id !== null) {
        $item = $storage->structuredItem($id, true);
        structured_api_reply($item === null ? 404 : 200,
            $item === null ? ['error' => 'not_found'] : ['item' => structured_api_item($item)], $method);
    }

    $rows = $topicSlug === null
        ? $storage->structuredItems(true, $type)
        : \HybridCms\Content\getItemsForTopic($storage->structuredItemBySlug($topicSlug, true) ?? 0);
    $rows = array_values(array_filter($rows, static fn(\HybridCms\Content\StructuredItem $item): bool => $item->id > $after));
    if ($type !== null && $topicSlug !== null) {
        $rows = array_values(array_filter($rows, static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type === $type));
    }
    // Relation traversal can return records in edge order. The v1 cursor uses
    // stable, ascending source IDs, not relation insertion order or title.
    usort($rows, static fn(\HybridCms\Content\StructuredItem $a, \HybridCms\Content\StructuredItem $b): int => $a->id <=> $b->id);
    $hasNext = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    structured_api_reply(200, [
        'items' => array_map('structured_api_item', $rows),
        'next_after' => $hasNext ? (string)$rows[array_key_last($rows)]->id : null,
    ], $method);
} catch (Throwable $error) {
    error_log('Structured content API unavailable: ' . get_class($error));
    structured_api_reply(503, ['error' => 'unavailable'], $method);
}
