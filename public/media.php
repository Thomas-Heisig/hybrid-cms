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
    $audio = str_starts_with($file['mimeType'], 'audio/');
    $forceDownload = $audio && ($_GET['download'] ?? null) === '1';
    if ($audio && !$forceDownload) {
        header('Content-Disposition: inline');
    } elseif (!str_starts_with($file['mimeType'], 'image/')) {
        $name = $item['originalName'];
        $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: ('download.' . \HybridCms\Media\MEDIA_FILE_TYPES[$file['mimeType']]);
        header('Content-Disposition: attachment; filename="' . addcslashes($fallback, '"\\') .
            '"; filename*=UTF-8\'\'' . rawurlencode($name));
    } else {
        header('Content-Disposition: inline');
    }
    $length = strlen($file['bytes']);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($audio) {
        header('Accept-Ranges: bytes');
        // Without a strong validator, ignore If-Range and send the complete representation.
        $rangeHeader = $method === 'GET' && !isset($_SERVER['HTTP_IF_RANGE'])
            ? ($_SERVER['HTTP_RANGE'] ?? null) : null;
        $range = \HybridCms\Media\audioByteRange(is_string($rangeHeader) ? $rangeHeader : null, $length);
        if ($range === false) {
            http_response_code(416);
            header('Content-Range: bytes */' . $length);
            header('Content-Length: 0');
            exit;
        }
        if (is_array($range)) {
            [$first, $last] = $range;
            $count = $last - $first + 1;
            http_response_code(206);
            header('Content-Range: bytes ' . $first . '-' . $last . '/' . $length);
            header('Content-Length: ' . $count);
            echo substr($file['bytes'], $first, $count);
            exit;
        }
    }
    header('Content-Length: ' . $length);
    if ($method === 'GET') {
        echo $file['bytes'];
    }
} catch (Throwable $error) {
    starterError($error);
}
