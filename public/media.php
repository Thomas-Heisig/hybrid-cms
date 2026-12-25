<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
starterHeaders();

try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
    $variant = $_GET['variant'] ?? 'original';
    $preview = ($_GET['preview'] ?? null) === '1';
    if ($id === false || $id === null || $id < 1 || !is_string($variant) ||
        !in_array($variant, ['original','thumbnail','medium','large'], true)) {
        http_response_code(404);
        exit;
    }
    if ($preview) {
        session_name('STARTERCMS');
        if (!starterAuthenticated() && !(function_exists('hybridCmsSiteMayPreviewMedia')
            && hybridCmsSiteMayPreviewMedia(starterStorage()) === true)) {
            http_response_code(404);
            exit;
        }
    }
    $store = starterStorage();
    if ($store->mediaState() === null) {
        http_response_code(404);
        exit;
    }
    $item = \HybridCms\Media\item($store, $id, !$preview);
    if (!$preview && $item !== null && $item['mimeType'] === 'video/youtube' &&
        \HybridCms\Media\youtubeEmbedUrl($item) !== null) {
        header('Location: https://www.youtube.com/watch?v=' . rawurlencode($item['youtubeId']), true, 302);
        exit;
    }
    $file = $item === null ? null : \HybridCms\Media\fileFor($store, $item, $variant, $preview);
    if ($file === null) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $file['mimeType']);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (!str_starts_with($file['mimeType'], 'image/')) {
        $name = $item['originalName'];
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: ('download.' . \HybridCms\Media\MEDIA_FILE_TYPES[$file['mimeType']]);
        header('Content-Disposition: attachment; filename="' . addcslashes($fallback, '"\\') .
            '"; filename*=UTF-8\'\'' . rawurlencode($name));
    } else {
        header('Content-Disposition: inline');
    }
    header('Content-Length: ' . strlen($file['bytes']));
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        echo $file['bytes'];
    }
} catch (Throwable $error) {
    starterError($error);
}
