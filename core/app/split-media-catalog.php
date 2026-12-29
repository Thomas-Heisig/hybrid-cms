<?php
declare(strict_types=1);

const SPLIT_MEDIA_CATALOG_LIMIT = 8388608;
const SPLIT_MEDIA_ASSET_LIMIT = 5000;
const SPLIT_MEDIA_PREVIEW_LIMIT = 20971520;

final class SplitMediaIntegrityException extends RuntimeException
{
}

/** Resolve a path without following links or leaving the instance tree. */
function splitMediaPath(string $root, string $relative): string
{
    $resolvedRoot = realpath($root);
    if ($resolvedRoot === false || is_link($root) || !is_dir($resolvedRoot)
        || preg_match('~\A[a-zA-Z0-9._/-]+\z~D', $relative) !== 1) {
        throw new RuntimeException('Ungültiger Medienpfad.');
    }
    $path = $resolvedRoot;
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            throw new RuntimeException('Ungültiger Medienpfad.');
        }
        $path .= DIRECTORY_SEPARATOR . $part;
        clearstatcache(true, $path);
        $real = realpath($path);
        if (is_link($path) || $real === false
            || (PHP_OS_FAMILY === 'Windows' ? strcasecmp($real, $path) !== 0 : $real !== $path)) {
            throw new RuntimeException('Ungültiger Medienpfad.');
        }
    }
    return $path;
}

function splitValidateMediaAsset(mixed $asset): array
{
    $uploaded = is_array($asset) && ($asset['origin'] ?? null) === 'upload';
    if (!is_array($asset) || !is_string($asset['asset_key'] ?? null)
        || preg_match('/\A[a-f0-9]{32}\z/D', $asset['asset_key']) !== 1
        || ($uploaded ? !array_key_exists('legacy_media_id', $asset) || $asset['legacy_media_id'] !== null
            : !is_string($asset['legacy_media_id'] ?? null)
                || preg_match('/\A[1-9][0-9]{0,19}\z/D', $asset['legacy_media_id']) !== 1)
        || !is_bool($asset['deleted'] ?? null) || !is_array($asset['legacy_record'] ?? null)
        || !is_array($asset['files'] ?? null) || !array_is_list($asset['files'])
        || count($asset['files']) > 64) {
        throw new RuntimeException('Ungültiger Mediendatensatz.');
    }
    foreach ($asset['files'] as $file) {
        if (!is_array($file) || !is_string($file['path'] ?? null)
            || preg_match('~\A' . ($uploaded ? 'uploads/' : 'media/') . $asset['asset_key']
                . '/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}\z~D', $file['path']) !== 1
            || !is_string($file['mime_type'] ?? null) || strlen($file['mime_type']) > 100
            || !is_int($file['byte_size'] ?? null) || $file['byte_size'] < 0
            || !is_string($file['sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256']) !== 1) {
            throw new RuntimeException('Ungültige Mediendatei.');
        }
    }
    return $asset;
}

function splitMediaFilePath(string $root, string $storageKey): string
{
    if (preg_match('~\Amedia/[a-f0-9]{32}/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}\z~D', $storageKey) === 1) {
        return splitMediaPath($root, 'content-data/content/cms/native/' . $storageKey);
    }
    if (preg_match('~\Auploads/[a-f0-9]{32}/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}\z~D', $storageKey) === 1) {
        return splitMediaPath($root, 'content-data/content/cms/' . $storageKey);
    }
    throw new SplitMediaIntegrityException('Ungültiger Mediendateipfad.');
}

function splitMediaCatalog(string $root, string $siteKey, string $expectedFormat): array
{
    if (preg_match('/\A[a-z0-9][a-z0-9.-]{0,80}\z/D', $expectedFormat) !== 1) {
        throw new RuntimeException('Ungültiges Medienkatalogformat.');
    }
    $path = splitMediaPath($root, 'content-data/content/cms/media-catalog.json');
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Medienkatalog nicht verfügbar.');
    }
    $data = @file_get_contents($path, false, null, 0, SPLIT_MEDIA_CATALOG_LIMIT + 1);
    if ($data === false || strlen($data) > SPLIT_MEDIA_CATALOG_LIMIT) {
        throw new RuntimeException('Medienkatalog ist nicht lesbar oder zu groß.');
    }
    $catalog = json_decode($data, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($catalog) || ($catalog['format'] ?? null) !== $expectedFormat
        || ($catalog['schema_version'] ?? null) !== 1 || ($catalog['site_key'] ?? null) !== $siteKey
        || !isset($catalog['assets']) || !is_array($catalog['assets']) || !array_is_list($catalog['assets'])
        || count($catalog['assets']) > SPLIT_MEDIA_ASSET_LIMIT) {
        throw new RuntimeException('Ungültiger Medienkatalog.');
    }
    $keys = [];
    $ids = [];
    foreach ($catalog['assets'] as $asset) {
        splitValidateMediaAsset($asset);
        if (($asset['origin'] ?? null) === 'upload'
            || isset($keys[$asset['asset_key']]) || isset($ids[$asset['legacy_media_id']])) {
            throw new RuntimeException('Ungültiger Mediendatensatz.');
        }
        $keys[$asset['asset_key']] = true;
        $ids[$asset['legacy_media_id']] = true;
    }
    return $catalog['assets'];
}

function splitMediaPreview(string $root, array $assets, string $key, string $index, bool $attachments = false): array
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $key) !== 1
        || preg_match('/\A(?:0|[1-9][0-9]?)\z/D', $index) !== 1) {
        throw new InvalidArgumentException('Mediendatei nicht gefunden.');
    }
    $file = null;
    foreach ($assets as $asset) {
        if ($asset['asset_key'] === $key && !$asset['deleted']) {
            $file = $asset['files'][(int) $index] ?? null;
            break;
        }
    }
    $types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if ($attachments) {
        $types = array_merge($types, ['audio/mpeg', 'video/mp4', 'application/pdf']);
    }
    if (!is_array($file) || !in_array($file['mime_type'], $types, true)
        || $file['byte_size'] < 1 || $file['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT) {
        throw new InvalidArgumentException('Mediendatei nicht gefunden.');
    }
    return ['bytes' => splitReadVerifiedMediaFile($root, $file), 'mime_type' => $file['mime_type']];
}

function splitReadVerifiedMediaFile(string $root, array $file): string
{
    $path = splitMediaFilePath($root, $file['path']);
    if (!is_file($path) || !is_readable($path)) {
        throw new InvalidArgumentException('Mediendatei nicht gefunden.');
    }
    $bytes = @file_get_contents($path, false, null, 0, SPLIT_MEDIA_PREVIEW_LIMIT + 1);
    if ($bytes === false || strlen($bytes) !== $file['byte_size']
        || !hash_equals($file['sha256'], hash('sha256', $bytes))
        || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $file['mime_type']) {
        throw new SplitMediaIntegrityException('Die Mediendatei stimmt nicht mit dem Katalog überein.');
    }
    return $bytes;
}
