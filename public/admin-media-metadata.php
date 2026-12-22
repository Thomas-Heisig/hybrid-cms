<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
starterHeaders(true);
header('Cache-Control: no-store, private');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    session_name('STARTERCMS');
    if (!starterAuthenticated()) {
        http_response_code(404);
        exit;
    }
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $store = starterStorage();
    $item = is_int($id) && $id > 0 && $store->mediaState() !== null
        ? \HybridCms\Media\item($store, $id) : null;
    if ($item === null || !str_starts_with($item['mimeType'], 'image/')) {
        http_response_code(404);
        exit;
    }
    $bytes = $store->readMediaFile($item['path']);
    if ($bytes === '' || strlen($bytes) > \HybridCms\Media\MAX_UPLOAD_BYTES) {
        http_response_code(422);
        exit;
    }
    $metadata = \HybridCms\Media\imageMetadata($bytes, $item['mimeType']);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $error) {
    starterError($error);
}
