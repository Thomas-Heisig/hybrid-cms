<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-media-catalog.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-image-edit.php';

function splitUploadMediaExtensions(): array
{
    return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'audio/mpeg' => 'mp3', 'video/mp4' => 'mp4', 'application/pdf' => 'pdf'];
}

function splitUploadMediaType(string $mime): string
{
    return str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'audio/') ? 'audio'
        : (str_starts_with($mime, 'video/') ? 'video' : 'other'));
}

function splitUploadedMediaAsset(string $root, string $siteId, string $mediaId): array
{
    return splitUploadedMediaAssetFromDirectory($root, $siteId, $mediaId, false);
}

function splitUploadedMediaAssetFromDirectory(string $root, string $siteId, string $mediaId, bool $purging): array
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1) {
        throw new SplitMediaIntegrityException('Ungültige Upload-Kennung.');
    }
    $path = splitMediaPath($root, 'content-data/content/cms/uploads/'
        . ($purging ? '.purge-' : '') . $mediaId . '/asset.json');
    if (!is_file($path) || !is_readable($path)) {
        throw new SplitMediaIntegrityException('Die Upload-Metadaten fehlen.');
    }
    $bytes = file_get_contents($path, false, null, 0, 65537);
    if ($bytes === false || strlen($bytes) > 65536) {
        throw new SplitMediaIntegrityException('Die Upload-Metadaten sind nicht lesbar oder zu groß.');
    }
    $record = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($record) || ($record['format'] ?? null) !== 'hybrid-cms-upload'
        || ($record['schema_version'] ?? null) !== 1 || ($record['site_id'] ?? null) !== $siteId
        || !is_array($record['asset'] ?? null) || ($record['asset']['asset_key'] ?? null) !== $mediaId
        || ($record['asset']['origin'] ?? null) !== 'upload') {
        throw new SplitMediaIntegrityException('Die Upload-Metadaten sind ungültig.');
    }
    $asset = splitValidateMediaAsset($record['asset']);
    $extensions = splitUploadMediaExtensions();
    if ($asset['deleted'] || count($asset['files']) !== 1
        || !is_string($asset['legacy_record']['createdAt'] ?? null)
        || !is_string($asset['legacy_record']['originalName'] ?? null)
        || !is_string($asset['legacy_record']['title'] ?? null)
        || !isset($extensions[$asset['files'][0]['mime_type']])
        || $asset['files'][0]['path'] !== 'uploads/' . $mediaId . '/original.'
            . $extensions[$asset['files'][0]['mime_type']]
        || $asset['files'][0]['byte_size'] < 1 || $asset['files'][0]['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT) {
        throw new SplitMediaIntegrityException('Der Upload-Datensatz ist ungültig.');
    }
    foreach (['title', 'originalName'] as $field) {
        $value = $asset['legacy_record'][$field];
        if ($value === '' || strlen($value) > 1000 || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen($value, 'UTF-8') > 255 || preg_match('~[\x00-\x1f\x7f/\\\\]~', $value)) {
            throw new SplitMediaIntegrityException('Die Upload-Metadaten sind ungültig.');
        }
    }
    splitImageEditProvenance($asset);
    return $asset;
}

/** Stream exactly the existing validated upload inventory, preserving entry order and pending/purge handling. */
function splitIterUploadedMediaAssets(string $root, string $siteId): Generator
{
    $directory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'uploads';
    if (!file_exists($directory) && !is_link($directory)) {
        return;
    }
    $directory = splitMediaPath($root, 'content-data/content/cms/uploads');
    if (!is_dir($directory)) {
        throw new SplitMediaIntegrityException('Das Upload-Verzeichnis ist ungültig.');
    }
    $count = 0;
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        $name = $entry->getFilename();
        if (preg_match('/\A\.pending-[a-f0-9]{32}\z/D', $name) === 1 && !$entry->isLink() && $entry->isDir()) {
            error_log('Unfinished media upload needs inspection: ' . $name);
            continue;
        }
        if (preg_match('/\A\.purge-[a-f0-9]{32}\z/D', $name) === 1 && !$entry->isLink() && $entry->isDir()) {
            error_log('Unfinished media purge needs inspection: ' . $name);
            continue;
        }
        if (preg_match('/\A[a-f0-9]{32}\z/D', $name) !== 1 || $entry->isLink() || !$entry->isDir()
            || $count >= SPLIT_MEDIA_ASSET_LIMIT) {
            throw new SplitMediaIntegrityException('Das Upload-Verzeichnis enthält einen ungültigen Eintrag.');
        }
        ++$count;
        yield splitUploadedMediaAsset($root, $siteId, $name);
    }
}

function splitUploadedMediaAssets(string $root, string $siteId): array
{
    return iterator_to_array(splitIterUploadedMediaAssets($root, $siteId), false);
}

function splitPendingMediaPurgeCount(string $root): int
{
    $directory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'uploads';
    if (!file_exists($directory) && !is_link($directory)) {
        return 0;
    }
    $directory = splitMediaPath($root, 'content-data/content/cms/uploads');
    $count = 0;
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        if (preg_match('/\A\.purge-[a-f0-9]{32}\z/D', $entry->getFilename()) === 1
            && !$entry->isLink() && $entry->isDir()) {
            $count++;
        }
    }
    return $count;
}

function splitPendingMediaUploadCount(string $root): int
{
    $directory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'uploads';
    if (!file_exists($directory) && !is_link($directory)) {
        return 0;
    }
    $directory = splitMediaPath($root, 'content-data/content/cms/uploads');
    $count = 0;
    foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
        if (preg_match('/\A\.pending-[a-f0-9]{32}\z/D', $entry->getFilename()) === 1
            && !$entry->isLink() && $entry->isDir()) {
            $count++;
        }
    }
    return $count;
}

function splitAllMediaAssets(string $root, array $site): array
{
    $assets = splitMediaCatalog($root, $site['site_key'], $site['media_catalog_format']);
    $keys = array_fill_keys(array_column($assets, 'asset_key'), true);
    foreach (splitIterUploadedMediaAssets($root, $site['site_id']) as $asset) {
        if (isset($keys[$asset['asset_key']])) {
            throw new SplitMediaIntegrityException('Eine Medienkennung ist mehrfach vorhanden.');
        }
        $keys[$asset['asset_key']] = true;
        $assets[] = $asset;
        if (count($assets) > SPLIT_MEDIA_ASSET_LIMIT) {
            throw new SplitMediaIntegrityException('Die Medienbibliothek überschreitet ihre Kapazitätsgrenze.');
        }
    }
    return $assets;
}

/** Capacity is the union of validated filesystem identities and same-site
 * native DB identities. Count only IDs, never retain all uploaded metadata.
 * A DB-only record still consumes capacity; duplicate filesystem identities
 * and invalid records remain errors, never silently skipped. */
function splitMediaCapacityCount(string $root, array $site, ?PDO $database = null): int
{
    $legacy = splitMediaCatalog($root, $site['site_key'], $site['media_catalog_format']);
    $keys = array_fill_keys(array_column($legacy, 'asset_key'), true);
    unset($legacy);
    foreach (splitIterUploadedMediaAssets($root, $site['site_id']) as $asset) {
        if (isset($keys[$asset['asset_key']])) throw new SplitMediaIntegrityException('Eine Medienkennung ist mehrfach vorhanden.');
        $keys[$asset['asset_key']] = true;
        if (count($keys) > SPLIT_MEDIA_ASSET_LIMIT) throw new SplitMediaIntegrityException('Die Medienbibliothek überschreitet ihre Kapazitätsgrenze.');
    }
    if ($database !== null) {
        $query = $database->prepare('SELECT media_id FROM media_assets WHERE site_id = :site');
        $query->execute(['site'=>$site['site_id']]);
        try {
            while (($id=$query->fetchColumn()) !== false) {
                if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D',$id)!==1) throw new SplitMediaIntegrityException('Ungültige Medienkennung in der Inhaltsdatenbank.');
                $keys[$id] = true;
                if (count($keys) > SPLIT_MEDIA_ASSET_LIMIT) throw new SplitMediaIntegrityException('Die Medienbibliothek überschreitet ihre Kapazitätsgrenze.');
            }
        } finally { $query->closeCursor(); }
    }
    return count($keys);
}

/** Call inside the same content DB write reservation as the new insertion. */
function splitAssertMediaCapacity(string $root, array $site, PDO $database, int $additional = 1): void
{
    if ($additional < 1 || $additional > SPLIT_MEDIA_ASSET_LIMIT
        || $additional > SPLIT_MEDIA_ASSET_LIMIT - splitMediaCapacityCount($root, $site, $database)) {
        throw new InvalidArgumentException('Die Medienbibliothek hat ihre Kapazitätsgrenze erreicht.');
    }
}

/** Resolve only the requested asset; validate the legacy catalog and detect cross-origin collisions. */
function splitMediaAssetByKey(string $root, array $site, string $mediaId): ?array
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1) {
        throw new InvalidArgumentException('Mediendatei nicht gefunden.');
    }
    $asset = null;
    foreach (splitMediaCatalog($root, $site['site_key'], $site['media_catalog_format']) as $legacy) {
        if ($legacy['asset_key'] === $mediaId) {
            $asset = $legacy;
            break;
        }
    }
    $directory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'uploads';
    if (!file_exists($directory) && !is_link($directory)) {
        return $asset;
    }
    $directory = splitMediaPath($root, 'content-data/content/cms/uploads');
    if (!is_dir($directory)) {
        throw new SplitMediaIntegrityException('Das Upload-Verzeichnis ist ungültig.');
    }
    $requested = $directory . DIRECTORY_SEPARATOR . $mediaId;
    if (!file_exists($requested) && !is_link($requested)) {
        return $asset;
    }
    if ($asset !== null) {
        throw new SplitMediaIntegrityException('Eine Medienkennung ist mehrfach vorhanden.');
    }
    return splitUploadedMediaAsset($root, $site['site_id'], $mediaId);
}

function splitWriteNewMediaFile(string $path, string $bytes): void
{
    $handle = fopen($path, 'xb');
    if ($handle === false) {
        throw new SplitMediaIntegrityException('Eine Upload-Datei konnte nicht angelegt werden.');
    }
    try {
        $length = strlen($bytes);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($bytes, $offset));
            if ($written === false || $written === 0) {
                throw new SplitMediaIntegrityException('Eine Upload-Datei konnte nicht vollständig gespeichert werden.');
            }
            $offset += $written;
        }
        if (!fflush($handle)) {
            throw new SplitMediaIntegrityException('Eine Upload-Datei konnte nicht abgeschlossen werden.');
        }
    } finally {
        fclose($handle);
    }
}

function splitValidateUploadedImage(string $bytes): string
{
    if (strlen($bytes) < 1 || strlen($bytes) > SPLIT_MEDIA_PREVIEW_LIMIT) {
        throw new InvalidArgumentException('Das Bild ist leer oder größer als 20 MiB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $info = @getimagesizefromstring($bytes);
    if (!is_string($mime) || !isset($extensions[$mime]) || !is_array($info) || ($info['mime'] ?? null) !== $mime
        || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1 || $info[0] > 8000 || $info[1] > 8000
        || $info[0] * $info[1] > 20000000) {
        throw new InvalidArgumentException('Nur gültige JPEG-, PNG-, GIF- oder WebP-Bilder bis 20 Megapixel sind erlaubt.');
    }
    if (!function_exists('imagecreatefromstring')) {
        throw new SplitMediaIntegrityException('Die Bildverarbeitung ist nicht verfügbar.');
    }
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof GdImage) {
        throw new InvalidArgumentException('Das Bild kann nicht sicher verarbeitet werden.');
    }
    imagedestroy($image);
    return $mime;
}

function splitValidateUploadedMedia(string $bytes): string
{
    if ($bytes === '' || strlen($bytes) > SPLIT_MEDIA_PREVIEW_LIMIT) {
        throw new InvalidArgumentException('Die Datei ist leer oder größer als 20 MiB.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!is_string($mime) || !isset(splitUploadMediaExtensions()[$mime])) {
        throw new InvalidArgumentException('Nur JPEG, PNG, GIF, WebP, MP3, MP4 und PDF sind erlaubt.');
    }
    if (str_starts_with($mime, 'image/')) {
        return splitValidateUploadedImage($bytes);
    }
    $valid = match ($mime) {
        'audio/mpeg' => str_starts_with($bytes, 'ID3')
            || (strlen($bytes) >= 2 && ord($bytes[0]) === 0xff && (ord($bytes[1]) & 0xe0) === 0xe0),
        'video/mp4' => strlen($bytes) >= 12 && substr($bytes, 4, 4) === 'ftyp',
        'application/pdf' => str_starts_with($bytes, '%PDF-') && str_contains(substr($bytes, -1024), '%%EOF'),
        default => false,
    };
    if (!$valid) {
        throw new InvalidArgumentException('Die Mediendatei hat ein ungültiges Format.');
    }
    return $mime;
}

function splitSaveUploadedMedia(PDO $database, array $site, string $path, string $name, string $actorId): string
{
    if ($site['site_id'] !== splitSiteConfig()['site_id'] || !is_uploaded_file($path)
        || $name === '' || strlen($name) > 1000 || !mb_check_encoding($name, 'UTF-8')
        || mb_strlen($name, 'UTF-8') > 255 || preg_match('~[\x00-\x1f\x7f/\\\\]~', $name)) {
        throw new InvalidArgumentException('Ungültige Upload-Datei oder ungültiger Dateiname.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site['site_id'], $actorId);
    $bytes = file_get_contents($path, false, null, 0, SPLIT_MEDIA_PREVIEW_LIMIT + 1);
    if ($bytes === false) {
        throw new InvalidArgumentException('Die hochgeladene Datei ist nicht lesbar.');
    }
    return splitStoreMediaBytes($database, $site, $bytes, $name, $actorId);
}

/** Store authenticated upload bytes or server-generated raster edit bytes as a new, unverified media asset. */
function splitStoreMediaBytes(PDO $database, array $site, string $bytes, string $name, string $actorId, ?array $provenance = null): string
{
    if ($site['site_id'] !== splitSiteConfig()['site_id'] || $name === '' || strlen($name) > 1000
        || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 255
        || preg_match('~[\x00-\x1f\x7f/\\\\]~', $name)) {
        throw new InvalidArgumentException('Ungültiger Dateiname.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site['site_id'], $actorId);
    $mime = splitValidateUploadedMedia($bytes);
    if ($provenance !== null && !splitEditableImageMime($mime)) {
        throw new InvalidArgumentException('Nur Rasterbilder dürfen aus der Bildbearbeitung gespeichert werden.');
    }
    $extensions = splitUploadMediaExtensions();
    $root = splitRuntimeRoot();
    $id = bin2hex(random_bytes(16));
    $created = gmdate('Y-m-d\TH:i:s\Z');
    $storage = 'uploads/' . $id . '/original.' . $extensions[$mime];
    $file = ['path' => $storage, 'mime_type' => $mime, 'byte_size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    $asset = [
        'asset_key' => $id, 'origin' => 'upload', 'legacy_media_id' => null, 'deleted' => false,
        'legacy_record' => ['title' => $name, 'originalName' => $name, 'createdAt' => $created],
        'files' => [$file],
    ];
    if ($provenance !== null) {
        $asset['legacy_record']['imageEdit'] = $provenance;
        splitImageEditProvenance($asset);
        $asset['legacy_record']['altText'] = $provenance['source_attribution']['alt_text'];
        $asset['legacy_record']['creator'] = $provenance['source_attribution']['creator'];
        $asset['legacy_record']['license'] = $provenance['source_attribution']['license'];
    }
    $record = ['format' => 'hybrid-cms-upload', 'schema_version' => 1, 'site_id' => $site['site_id'], 'asset' => $asset];
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > 65536) {
        throw new InvalidArgumentException('Die Bild- oder Upload-Metadaten sind zu groß.');
    }
    $audit = ['mime_type' => $mime, 'byte_size' => strlen($bytes)];
    if ($provenance !== null) {
        $audit += ['image_edit' => true, 'source_media_id' => $provenance['source_media_id'], 'operations' => $provenance['operations']];
    }
    // Serialize the capacity check and insertion with every other native
    // upload/pinned-import writer. A rejected admission makes no audit or files.
    $database->exec('BEGIN IMMEDIATE');
    $transaction = true;
    $oldMask = umask(0077);
    try {
        splitAssertMediaCapacity($root, $site, $database);
        splitRecordAudit($cms, $site['site_id'], $actorId, 'media.upload.requested', 'media_asset', $id, $audit, $created);
        $parent = splitMediaPath($root, 'content-data/content/cms');
        $directory = $parent . DIRECTORY_SEPARATOR . 'uploads';
        if (!file_exists($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
            throw new SplitMediaIntegrityException('Das Upload-Verzeichnis konnte nicht erstellt werden.');
        }
        $directory = splitMediaPath($root, 'content-data/content/cms/uploads');
        $pending = $directory . DIRECTORY_SEPARATOR . '.pending-' . $id;
        $target = $directory . DIRECTORY_SEPARATOR . $id;
        if (!mkdir($pending, 0700)) {
            throw new SplitMediaIntegrityException('Das Upload-Arbeitsverzeichnis konnte nicht erstellt werden.');
        }
        splitWriteNewMediaFile($pending . DIRECTORY_SEPARATOR . basename($storage), $bytes);
        splitWriteNewMediaFile($pending . DIRECTORY_SEPARATOR . 'asset.json', $json);
        splitInsertUploadedMedia($database, $site['site_id'], $asset);
        if (file_exists($target) || is_link($target) || !rename($pending, $target)) {
            throw new SplitMediaIntegrityException('Der Upload konnte nicht dauerhaft bereitgestellt werden.');
        }
        $database->exec('COMMIT');
        $transaction = false;
    } catch (Throwable $error) {
        if ($transaction) {
            try { $database->exec('ROLLBACK'); } catch (Throwable) { /* Retain pending/renamed files for existing recovery procedure. */ }
        }
        throw $error;
    } finally {
        umask($oldMask);
    }
    splitRecordAudit($cms, $site['site_id'], $actorId, 'media.upload.completed', 'media_asset', $id,
        $audit, gmdate('Y-m-d\TH:i:s\Z'));
    return $id;
}

function splitInsertUploadedMedia(PDO $database, string $siteId, array $asset): void
{
    $file = $asset['files'][0];
    $attribution = splitImageEditProvenance($asset)['source_attribution'] ?? ['alt_text'=>null, 'creator'=>null, 'license'=>null];
    $database->prepare(
        'INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, checksum, title, '
        . 'alt_text, creator, license, rights_status, created_at, status, deleted, metadata_json) '
        . "VALUES (:site, :media, :storage, :type, :mime, :checksum, :title, :alt_text, :creator, :license, 'unverified', :created, 'active', 0, :metadata)"
    )->execute([
        'site' => $siteId, 'media' => $asset['asset_key'], 'storage' => $asset['asset_key'],
        'type' => splitUploadMediaType($file['mime_type']),
        'mime' => $file['mime_type'], 'checksum' => $file['sha256'], 'title' => $asset['legacy_record']['title'],
        'created' => $asset['legacy_record']['createdAt'],
        'metadata' => json_encode($asset['legacy_record'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ] + $attribution);
    $database->prepare(
        'INSERT INTO media_files (site_id, file_id, media_id, variant_key, storage_key, mime_type, byte_size, checksum) '
        . "VALUES (:site, :file, :media, 'original', :storage, :mime, :size, :checksum)"
    )->execute([
        'site' => $siteId, 'file' => hash('sha256', $asset['asset_key'] . "\0" . $file['path']),
        'media' => $asset['asset_key'], 'storage' => $file['path'], 'mime' => $file['mime_type'],
        'size' => $file['byte_size'], 'checksum' => $file['sha256'],
    ]);
}
