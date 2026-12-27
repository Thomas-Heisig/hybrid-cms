<?php
declare(strict_types=1);

/** Single bounded byte range; null denotes an invalid/unsatisfiable range. */
function splitAvByteRange(mixed $range, int $length): ?array
{
    if ($range === null) {
        return [0, $length - 1, false];
    }
    if (!is_string($range) || preg_match('/\Abytes=([0-9]{0,10})-([0-9]{0,10})\z/D', $range, $m) !== 1
        || ($m[1] === '' && ($m[2] === '' || (int) $m[2] === 0))) {
        return null;
    }
    $start = $m[1] === '' ? max(0, $length - (int) $m[2]) : (int) $m[1];
    $end = $m[1] === '' || $m[2] === '' ? $length - 1 : min($length - 1, (int) $m[2]);
    return $start >= $length || $end < $start ? null : [$start, $end, true];
}

/** Stream a published, rights-approved MP3/MP4 from the same verified file handle. */
function splitServePublicAv(string $path, array $record): never
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    $size = $record['byte_size'];
    $mime = $record['mime_type'];
    if (!is_int($size) || $size < 1 || $size > SPLIT_PUBLIC_AV_LIMIT
        || !in_array($mime, ['audio/mpeg', 'video/mp4'], true)
        || !is_string($record['checksum']) || preg_match('/\A[a-f0-9]{64}\z/D', $record['checksum']) !== 1) {
        throw new SplitMediaIntegrityException('Ungültige Audio-/Video-Integritätsdaten.');
    }
    $file = @fopen($path, 'rb');
    if ($file === false) {
        throw new SplitMediaIntegrityException('Mediendatei nicht lesbar.');
    }
    try {
        $stat = fstat($file);
        $prefix = fread($file, min(32, $size));
        if ($stat === false || $stat['size'] !== $size || !is_string($prefix)
            || (new finfo(FILEINFO_MIME_TYPE))->file($path) !== $mime) {
            throw new SplitMediaIntegrityException('Mediendatei stimmt nicht mit dem Katalog überein.');
        }
        $signature = $mime === 'audio/mpeg'
            ? str_starts_with($prefix, 'ID3') || (strlen($prefix) >= 2 && ord($prefix[0]) === 0xff && (ord($prefix[1]) & 0xe0) === 0xe0)
            : strlen($prefix) >= 12 && substr($prefix, 4, 4) === 'ftyp';
        if (!$signature || !rewind($file)) {
            throw new SplitMediaIntegrityException('Ungültiges Audio-/Videoformat.');
        }
        $hash = hash_init('sha256');
        $read = hash_update_stream($hash, $file);
        if ($read !== $size || !hash_equals($record['checksum'], hash_final($hash))) {
            throw new SplitMediaIntegrityException('Mediendatei stimmt nicht mit dem Katalog überein.');
        }
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        $range = splitAvByteRange($_SERVER['HTTP_RANGE'] ?? null, $size);
        if ($range === null) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            returnFromAv($file);
        }
        [$start, $end, $partial] = $range;
        if ($partial) {
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        $remaining = $end - $start + 1;
        header('Content-Length: ' . $remaining);
        if ($method !== 'HEAD') {
            if (fseek($file, $start) !== 0) {
                throw new SplitMediaIntegrityException('Der Medienbereich ist nicht verfügbar.');
            }
            while ($remaining > 0) {
                $chunk = fread($file, min(1048576, $remaining));
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        }
    } finally {
        fclose($file);
    }
    exit;
}

function returnFromAv($file): never
{
    fclose($file);
    exit;
}
