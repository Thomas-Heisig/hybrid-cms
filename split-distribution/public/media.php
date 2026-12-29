<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-media-catalog.php';
require_once dirname(__DIR__) . '/core/app/split-public-av.php';
require_once dirname(__DIR__) . '/core/app/split-media-thumbnails.php';

$legacyAlias = false;
try {
    $site = splitSiteInstance();
    $mediaId = $_GET['id'] ?? null;
    $fileId = $_GET['file'] ?? null;
    $thumb = $_GET['thumb'] ?? null;
    // Exact historic image URL: only GET/HEAD, one untouched lower-case ID, no thumb,
    // duplicate/coerced/encoded/extra parameters or implicit file selection otherwise.
    if (!array_key_exists('file', $_GET)) {
        $legacyAlias = true;
        header('Cache-Control: no-store');
        if (!is_string($mediaId) || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
            || count($_GET) !== 1 || ($_SERVER['QUERY_STRING'] ?? '') !== 'id=' . $mediaId
            || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            http_response_code(404); exit;
        }
        $fileId = splitPublicMediaOriginalAliasFileId(splitContentDatabase(), $site['site_id'], $mediaId);
    }
    if (!is_string($mediaId) || !is_string($fileId)
        || ($thumb !== null && (!is_string($thumb) || !in_array($thumb, ['320', '640', '1280'], true)))) {
        http_response_code(404);
        exit;
    }
    // An ID-only alias must not make a known-but-unlisted article's media discoverable.
    // The existing explicit file route's rights and visibility rules are unchanged.
    $record = splitPublicMediaRecord(splitContentDatabase(), $site['site_id'], $mediaId, $fileId, listedOnly: $legacyAlias);
    if ($legacyAlias && is_array($record) && (!is_string($record['storage_key'] ?? null)
        || preg_match('~\A(?:media|uploads)/' . $mediaId . '/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}\z~D', $record['storage_key']) !== 1)) $record = null;
    if (!is_array($record)) {
        http_response_code(404);
        exit;
    }
    if ($thumb !== null && !str_starts_with($record['mime_type'], 'image/')) {
        http_response_code(404);
        exit;
    }
    if (in_array($record['mime_type'], ['audio/mpeg','video/mp4'], true)) {
        splitServePublicAv(splitMediaFilePath(splitRuntimeRoot(), $record['storage_key']), $record);
    }
    if (!is_int($record['byte_size']) || $record['byte_size'] < 1
        || $record['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT
        || !is_string($record['checksum'])
        || preg_match('/\A[a-f0-9]{64}\z/D', $record['checksum']) !== 1) {
        throw new SplitMediaIntegrityException('Die Mediendatei enthält ungültige Integritätsdaten.');
    }
    $path = splitMediaFilePath(splitRuntimeRoot(), $record['storage_key']);
    if (!is_file($path) || !is_readable($path)) {
        throw new SplitMediaIntegrityException('Die Mediendatei fehlt.');
    }
    $bytes = @file_get_contents($path, false, null, 0, SPLIT_MEDIA_PREVIEW_LIMIT + 1);
    if ($bytes === false || strlen($bytes) !== $record['byte_size']
        || !hash_equals($record['checksum'], hash('sha256', $bytes))
        || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $record['mime_type']) {
        throw new SplitMediaIntegrityException('Die Mediendatei stimmt nicht mit dem Katalog überein.');
    }
    if (in_array($record['mime_type'], ['audio/mpeg', 'video/mp4', 'application/pdf'], true)) {
        require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
            . DIRECTORY_SEPARATOR . 'split-media-upload.php';
        if (splitValidateUploadedMedia($bytes) !== $record['mime_type']) {
            throw new SplitMediaIntegrityException('Der Dateityp ist ungültig.');
        }
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header('Content-Type: ' . $record['mime_type']);
        if ($record['mime_type'] === 'application/pdf') {
            header('Content-Disposition: attachment; filename="dokument.pdf"');
        } else {
            header('Accept-Ranges: bytes');
            $range = $_SERVER['HTTP_RANGE'] ?? null;
            if ($range !== null) {
                $length = strlen($bytes);
                if (!is_string($range) || preg_match('/\Abytes=([0-9]{0,10})-([0-9]{0,10})\z/D', $range, $matches) !== 1
                    || ($matches[1] === '' && $matches[2] === '')) {
                    http_response_code(416);
                    header('Content-Range: bytes */' . $length);
                    exit;
                }
                $start = $matches[1] === '' ? max(0, $length - (int) $matches[2]) : (int) $matches[1];
                $end = $matches[1] === '' || $matches[2] === '' ? $length - 1 : min($length - 1, (int) $matches[2]);
                if ($start >= $length || $end < $start || ($matches[1] === '' && (int) $matches[2] === 0)) {
                    http_response_code(416);
                    header('Content-Range: bytes */' . $length);
                    exit;
                }
                http_response_code(206);
                header('Content-Range: bytes ' . $start . '-' . $end . '/' . $length);
                $bytes = substr($bytes, $start, $end - $start + 1);
            }
        }
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }
    $imageInfo = @getimagesizefromstring($bytes);
    if (!is_array($imageInfo) || ($imageInfo['mime'] ?? null) !== $record['mime_type']
        || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1
        || $imageInfo[0] > 8000 || $imageInfo[1] > 8000
        || $imageInfo[0] * $imageInfo[1] > 20000000) {
        throw new SplitMediaIntegrityException('Die Bildabmessungen sind ungültig oder zu groß.');
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        throw new SplitRuntimeException('Die Bildverarbeitung ist nicht verfügbar.');
    }
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof GdImage) {
        throw new SplitMediaIntegrityException('Die Mediendatei ist kein unterstütztes Bild.');
    }
    // Re-encode JPEGs instead of inflating them to PNG; GD strips source EXIF/GPS and other metadata.
    $outputMime = $record['mime_type'] === 'image/jpeg' && function_exists('imagejpeg') ? 'image/jpeg' : 'image/png';
    if ($thumb !== null) {
        $scale = min(1.0, (int) $thumb / max($imageInfo[0], $imageInfo[1]));
        $width = max(1, (int) round($imageInfo[0] * $scale));
        $height = max(1, (int) round($imageInfo[1] * $scale));
        $preview = imagecreatetruecolor($width, $height);
        if (!$preview instanceof GdImage) { imagedestroy($image); throw new SplitRuntimeException('Vorschau nicht verfügbar.'); }
        imagealphablending($preview, false);
        imagesavealpha($preview, true);
        imagefill($preview, 0, 0, imagecolorallocatealpha($preview, 0, 0, 0, 127));
        if (!imagecopyresampled($preview, $image, 0, 0, 0, 0, $width, $height, $imageInfo[0], $imageInfo[1])) {
            imagedestroy($preview); imagedestroy($image); throw new SplitRuntimeException('Vorschau nicht verfügbar.');
        }
        imagedestroy($image);
        $image = $preview;
        // Preserve the smaller JPEG output for photographs; transparent formats stay PNG.
    }
    // Existing full-size output is unchanged. For previews negotiate the compact modern format only
    // after the current publication, rights, file checksum, MIME and pixel bounds have all passed.
    $negotiated = null;
    if ($thumb !== null && in_array($record['mime_type'], ['image/jpeg', 'image/png', 'image/webp'], true)
        && splitPublicThumbWantsWebp($_SERVER['HTTP_ACCEPT'] ?? null)) {
        $negotiated = splitEncodePublicThumbWebp($image);
    }
    if ($thumb !== null) {
        header('Vary: Accept');
    }
    ob_start();
    try {
        if ($negotiated !== null) {
            $outputMime = 'image/webp';
            $output = $negotiated;
        } else {
            $encoded = $outputMime === 'image/jpeg' ? @imagejpeg($image, null, $thumb === null ? 90 : 85) : @imagepng($image, null, $thumb === null ? 6 : 4);
            if (!$encoded) {
                throw new SplitRuntimeException('Das Bild konnte nicht sicher verarbeitet werden.');
            }
            $output = ob_get_contents();
            if (!is_string($output)) {
                throw new SplitRuntimeException('Das Bild konnte nicht sicher verarbeitet werden.');
            }
        }
    } finally {
        ob_end_clean();
        imagedestroy($image);
    }
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('Content-Type: ' . $outputMime);
    header('Content-Length: ' . strlen($output));
    echo $output;
} catch (InvalidArgumentException) {
    http_response_code(404);
} catch (Throwable $error) {
    if ($legacyAlias && !headers_sent()) {
        header('Cache-Control: no-store');
        http_response_code(404);
        exit;
    }
    splitHttpError($error);
}
