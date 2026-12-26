<?php
declare(strict_types=1);

namespace HybridCms\Media;

require_once __DIR__ . '/local-image-paths.php';
require_once __DIR__ . '/subject.php';
require_once __DIR__ . '/public-read-snapshot.php';

use InvalidArgumentException;
use StarterStorage;
use StorageException;
use StorageValidationException;

const MAX_UPLOAD_BYTES = 8 * 1024 * 1024;
const MAX_ARCHIVE_UPLOAD_BYTES = 100 * 1024 * 1024;
const LARGE_TRANSFER_MEMORY = 512 * 1024 * 1024;
const MAX_LIBRARY_BYTES = 16 * 1024 * 1024;
const MAX_ARCHIVE_LIBRARY_BYTES = 1024 * 1024 * 1024;
// JSON carries Base64 copies in memory; this ceiling is independent of the streamed ZIP profile.
const MAX_ARCHIVE_JSON_MEDIA_BYTES = 128 * 1024 * 1024;
const MAX_LARGE_ARCHIVE_LIBRARY_BYTES = 2_000_000_000;
const ARCHIVE_BACKUP_MEMORY = 1024 * 1024 * 1024;
const ARCHIVE_REVIEW_REQUIRED = 'Unbekannt – bitte prüfen';
const MEDIA_CATEGORIES = [
    'uncategorized' => 'Nicht zugeordnet',
    'photo' => 'Fotografie',
    'illustration' => 'Illustration',
    'document' => 'Dokument',
];
const MAX_BULK_MEDIA = 200;
const MEDIA_FILE_TYPES = [
    'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
    'application/pdf' => 'pdf', 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav',
    'audio/ogg' => 'ogg', 'video/mp4' => 'mp4', 'video/webm' => 'webm',
    'video/youtube' => 'youtube',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    'text/plain' => 'txt', 'text/csv' => 'csv',
];
const MEDIA_PRESENTATION_TEXT = [
    'title'=>['Titel',180], 'description'=>['Beschreibung',1000], 'location'=>['Aufnahmeort',180],
    'captured_at'=>['Aufnahmedatum',40], 'source_url'=>['Herkunftswebseite',2048],
    'target_url'=>['Zieladresse',2048],
];
const MEDIA_COORDINATES = ['latitude'=>['Breitengrad',90], 'longitude'=>['Längengrad',180]];
const PUBLIC_IMAGE_CACHE_LIMIT = 512 * 1024;
const VARIANT_LIMITS = [
    'thumbnail' => [320, 320],
    'medium' => [1280, 1280],
    'large' => [1920, 1920],
];

function libraryLimit(): int
{
    return match (getenv('CMS_MEDIA_LIBRARY_PROFILE')) {
        'archive' => PHP_INT_SIZE >= 8 ? MAX_ARCHIVE_LIBRARY_BYTES : MAX_ARCHIVE_JSON_MEDIA_BYTES,
        'large-archive' => PHP_INT_SIZE >= 8 ? MAX_LARGE_ARCHIVE_LIBRARY_BYTES : MAX_ARCHIVE_JSON_MEDIA_BYTES,
        default => MAX_LIBRARY_BYTES,
    };
}

/** The larger policy is an explicit 64-bit archive option, not a default image limit. */
function uploadLimit(?string $mime = null): int
{
    if ($mime !== null && str_starts_with($mime, 'image/')) {
        return MAX_UPLOAD_BYTES;
    }
    return PHP_INT_SIZE >= 8 && in_array(getenv('CMS_MEDIA_LIBRARY_PROFILE'), ['archive', 'large-archive'], true)
        ? MAX_ARCHIVE_UPLOAD_BYTES : MAX_UPLOAD_BYTES;
}

/** Preserve existing large-document metadata when an installation's profile changes. */
function originalMetadataLimit(string $mime): int
{
    return str_starts_with($mime, 'image/') ? MAX_UPLOAD_BYTES : MAX_ARCHIVE_UPLOAD_BYTES;
}

function configuredMemoryLimit(): ?int
{
    $value = trim((string)ini_get('memory_limit'));
    if (!preg_match('/\A([0-9]{1,10})\s*([KMG]?)\z/iD', $value, $match)) {
        return null;
    }
    $multiplier = match (strtoupper($match[2])) {
        'K' => 1024, 'M' => 1024 * 1024, 'G' => 1024 * 1024 * 1024, default => 1,
    };
    $amount = filter_var(ltrim($match[1], '0') ?: '0', FILTER_VALIDATE_INT);
    return is_int($amount) && $amount <= intdiv(PHP_INT_MAX, $multiplier) ? $amount * $multiplier : null;
}

/** Bound in-memory document reads/writes; this is not a streaming upload implementation. */
function assertLargeTransferMemory(int $bytes): void
{
    if ($bytes <= MAX_UPLOAD_BYTES) { return; }
    $limit = configuredMemoryLimit();
    if ($limit === null || $limit < LARGE_TRANSFER_MEMORY ||
        $limit - memory_get_usage(true) < 2 * $bytes + 64 * 1024 * 1024) {
        throw new InvalidArgumentException('Für große Dokumente ist ein endliches PHP-memory_limit von mindestens 512 MiB und genügend freier Arbeitsspeicher erforderlich.');
    }
}

function archiveBackupAllowed(): bool
{
    $limit = configuredMemoryLimit();
    $library = libraryLimit();
    return PHP_SAPI === 'cli' &&
        in_array($library, [MAX_ARCHIVE_JSON_MEDIA_BYTES, MAX_ARCHIVE_LIBRARY_BYTES], true)
        && $limit !== null && $limit >= ARCHIVE_BACKUP_MEMORY
        && $limit - memory_get_usage(true) >= 768 * 1024 * 1024;
}

function unresolvedArchiveRights(string $creator, string $license): bool
{
    $marker = mb_strtolower(ARCHIVE_REVIEW_REQUIRED, 'UTF-8');
    return $marker === mb_strtolower(trim($creator), 'UTF-8') ||
        $marker === mb_strtolower(trim($license), 'UTF-8');
}

const LEGACY_ARCHIVE_FIELDS = [
    'legacyArchiveId', 'legacyArchiveFile', 'legacyArchiveCollection',
    'legacyArchiveCaption', 'legacyArchiveCredit',
];

function validateLegacyArchive(array $item): void
{
    if (array_intersect(LEGACY_ARCHIVE_FIELDS, array_keys($item)) === []) { return; }
    $id = $item['legacyArchiveId'] ?? null;
    $legacy = $item['legacyArchiveFile'] ?? null;
    $collection = $item['legacyArchiveCollection'] ?? null;
    if (!is_int($id) || $id < 1 || $id > 999999999 || !str_starts_with($item['mimeType'], 'image/') ||
        !is_string($legacy) || !\HybridCms\LocalImages\accepts($legacy) ||
        !is_string($collection) || preg_match('~\A[0-9]{4}/(0[1-9]|1[0-2])\z~D', $collection) !== 1) {
        throw new StorageException('CMS-09-Archivzuordnung ist ungültig.');
    }
    foreach (['legacyArchiveCaption', 'legacyArchiveCredit'] as $field) {
        $text = $item[$field] ?? null;
        if (!is_string($text) || strlen($text) > 8000 || !mb_check_encoding($text, 'UTF-8') ||
            mb_strlen($text, 'UTF-8') > 2000) {
            throw new StorageException('CMS-09-Archivmetadaten sind ungültig.');
        }
    }
}

function adoptedArchiveItem(array $item): bool
{
    $id = $item['legacyArchiveId'] ?? null;
    return is_int($id) && $id > 0 && $id <= 999999999 &&
        is_string($item['mimeType'] ?? null) && str_starts_with($item['mimeType'], 'image/');
}

function state(StarterStorage $store): array
{
    $state = $store->mediaState();
    if ($state === null) {
        throw new StorageException('Die Medienbibliothek ist nicht eingerichtet. Bitte bin/migrate-cms09.php ausführen.');
    }
    return normalizeState($state);
}

function items(StarterStorage $store, bool $includeDeleted = false): array
{
    $items = array_filter(state($store)['items'], static fn(array $item): bool =>
        $includeDeleted || !($item['deleted'] ?? false));
    usort($items, static fn(array $a, array $b): int => strcmp($b['updatedAt'], $a['updatedAt']));
    return array_values($items);
}

/** A legacy publication flag alone is never permission to serve a file. */
function publiclyAvailable(array $item): bool
{
    return !($item['deleted'] ?? false) && \HybridCms\Content\isPubliclyVisible($item)
        && !unresolvedArchiveRights($item['creator'], $item['license']);
}

function item(StarterStorage $store, int $id, bool $publicOnly = false): ?array
{
    if ($id < 1) { return null; }
    foreach (state($store)['items'] as $candidate) {
        if ($candidate['id'] === $id && !($candidate['deleted'] ?? false) &&
            (!$publicOnly || publiclyAvailable($candidate))) {
            return $candidate;
        }
    }
    return null;
}

function publicItem(StarterStorage $store, int $id): ?array
{
    try {
        if ($id < 1) { return null; }
        if ($store instanceof \CanonicalPublicRenderStorage) { return $store->publicPictureMetadata($id); }
        if (!\HybridCms\PublicReads\Snapshot::enabled()) { return item($store, $id, true); }
        $items = \HybridCms\PublicReads\Snapshot::read('media.public-item-index',
            static fn(): array => array_column(state($store)['items'], null, 'id'), $store);
        $candidate = $items[$id] ?? null;
        return $candidate !== null && publiclyAvailable($candidate) ? $candidate : null;
    } catch (\Throwable $error) {
        error_log('CMS-09 media lookup failed: ' . get_class($error) . ': ' . $error->getMessage());
        throw $error;
    }
}

function normalizeState(array $state): array
{
    $state = \starterMediaState($state);
    if (array_key_exists('next_version_id', $state)) {
        if (!is_int($state['next_version_id']) || $state['next_version_id'] < 1) {
            throw new StorageException('CMS-09-Fassungsspeicher ist beschädigt.');
        }
    } else {
        $state['next_version_id'] = 1;
    }
    $itemIds = $storageKeys = $archiveIds = [];
    foreach ($state['items'] as $entry) {
        validateItem($entry);
        if (isset($itemIds[$entry['id']]) || isset($storageKeys[$entry['storageKey']])) {
            throw new StorageException('CMS-09-Medien-IDs oder Speicherschlüssel kommen mehrfach vor.');
        }
        $itemIds[$entry['id']] = $storageKeys[$entry['storageKey']] = true;
        $archiveId = $entry['legacyArchiveId'] ?? null;
        if ($archiveId !== null) {
            if (isset($archiveIds[$archiveId])) {
                throw new StorageException('CMS-09-Archivkennungen kommen mehrfach vor.');
            }
            $archiveIds[$archiveId] = true;
        }
    }
    $versionIds = $versionNumbers = [];
    foreach ($state['versions'] as $entry) {
        if (!is_array($entry) || !is_int($entry['id'] ?? null) || $entry['id'] < 1 ||
            !is_int($entry['media_id'] ?? null) || $entry['media_id'] < 1 ||
            !is_int($entry['version_number'] ?? null) || $entry['version_number'] < 1 ||
            !isset($itemIds[$entry['media_id']]) || !is_array($entry['snapshot'] ?? null) ||
            ($entry['snapshot']['id'] ?? null) !== $entry['media_id'] ||
            ($entry['snapshot']['version'] ?? null) !== $entry['version_number'] ||
            isset($versionIds[$entry['id']]) || isset($versionNumbers[$entry['media_id']][$entry['version_number']])) {
            throw new StorageException('CMS-09-Fassungsverlauf ist beschädigt.');
        }
        validateItem($entry['snapshot']);
        $versionIds[$entry['id']] = $versionNumbers[$entry['media_id']][$entry['version_number']] = true;
    }
    $snapshotByItemVersion = [];
    foreach ($state['versions'] as $entry) {
        $snapshotByItemVersion[$entry['media_id']][$entry['version_number']] = $entry['snapshot'];
    }
    foreach ($state['items'] as $entry) {
        if (($snapshotByItemVersion[$entry['id']][$entry['version']] ?? null) !== $entry) {
            throw new StorageException('CMS-09-Medienfassung und aktueller Datensatz stimmen nicht überein.');
        }
    }
    $maxId = $itemIds === [] ? 0 : max(array_keys($itemIds));
    $maxVersionId = $versionIds === [] ? 0 : max(array_keys($versionIds));
    if ($state['next_id'] <= $maxId || $state['next_version_id'] <= $maxVersionId) {
        throw new StorageException('CMS-09-ID-Zähler ist ungültig.');
    }
    return $state;
}

function validateItem(array $item): void
{
    $requiredStrings = ['storageKey','filename','originalName','mimeType','altText','creator','license','path','createdAt','updatedAt'];
    foreach ($requiredStrings as $key) {
        if (!is_string($item[$key] ?? null)) { throw new StorageException('CMS-09-Metadaten sind beschädigt.'); }
    }
    if (!is_int($item['id'] ?? null) || $item['id'] < 1 ||
        !preg_match('/\A[a-f0-9]{32}\z/D', $item['storageKey']) ||
        !isset(MEDIA_FILE_TYPES[$item['mimeType']]) ||
        !is_int($item['size'] ?? null) || $item['size'] < 0 || $item['size'] > originalMetadataLimit($item['mimeType']) ||
        !in_array($item['status'] ?? null, ['draft','published'], true) ||
        !is_int($item['version'] ?? null) || $item['version'] < 1 ||
        !is_bool($item['deleted'] ?? null) || !is_array($item['variants'] ?? null)) {
        throw new StorageException('CMS-09-Metadaten sind ungültig.');
    }
    foreach (['filename'=>180,'originalName'=>180,'altText'=>500,'creator'=>180,'license'=>240,'createdAt'=>40,'updatedAt'=>40] as $key=>$max) {
        if (strlen($item[$key]) > $max || !mb_check_encoding($item[$key], 'UTF-8')) {
            throw new StorageException('CMS-09-Metadaten sind zu lang oder ungültig kodiert.');
        }
    }
    foreach (MEDIA_PRESENTATION_TEXT as $key => [, $max]) {
        if (array_key_exists($key, $item) && (!is_string($item[$key]) || strlen($item[$key]) > $max ||
            !mb_check_encoding($item[$key], 'UTF-8'))) {
            throw new StorageException('CMS-09-Metadaten sind zu lang oder ungültig kodiert.');
        }
    }
    foreach (MEDIA_COORDINATES as $key => [, $limit]) {
        if (array_key_exists($key, $item) &&
            (!is_string($item[$key]) || !validMetadataCoordinate($item[$key], $limit))) {
            throw new StorageException('CMS-09-Aufnahmeort ist ungültig.');
        }
    }
    foreach (['source_url', 'target_url'] as $key) {
        if (isset($item[$key]) && !validMetadataUrl($item[$key])) {
            throw new StorageException('CMS-09-Internetadresse ist ungültig.');
        }
    }
    if (array_key_exists('category', $item) && (!is_string($item['category']) || !isset(MEDIA_CATEGORIES[$item['category']]))) {
        throw new StorageException('CMS-09-Medienkategorie ist ungültig.');
    }
    if (array_key_exists('subject', $item) &&
        (!is_string($item['subject']) || !isset(\HybridCms\Subject\KINDS[$item['subject']]))) {
        throw new StorageException('CMS-09-Inhaltsart ist ungültig.');
    }
    if (array_key_exists('rating', $item) &&
        (!is_int($item['rating']) || $item['rating'] < 0 || $item['rating'] > 5)) {
        throw new StorageException('CMS-09-Bewertung ist ungültig.');
    }
    validateLegacyArchive($item);
    $extension = MEDIA_FILE_TYPES[$item['mimeType']];
    $image = str_starts_with($item['mimeType'], 'image/');
    $youtube = $item['mimeType'] === 'video/youtube';
    if (!$youtube && $item['size'] < 1) {
        throw new StorageException('CMS-09-Dateigröße ist ungültig.');
    }
    if ($youtube && ($item['size'] !== 0 || $item['filename'] !== 'original.youtube' ||
        $item['path'] !== '' || !is_string($item['youtubeId'] ?? null) ||
        preg_match('/\A[A-Za-z0-9_-]{11}\z/D', $item['youtubeId']) !== 1)) {
        throw new StorageException('CMS-09-YouTube-Metadaten sind ungültig.');
    }
    if (isset($item['youtubeId']) &&
        (!is_string($item['youtubeId']) || preg_match('/\A[A-Za-z0-9_-]{11}\z/D', $item['youtubeId']) !== 1 ||
         !in_array($item['mimeType'], ['video/youtube','video/mp4','video/webm'], true))) {
        throw new StorageException('CMS-09-YouTube-Kennung ist ungültig.');
    }
    if ($item['filename'] !== 'original.' . $extension ||
        (!$youtube && $item['path'] !== 'media/' . $item['storageKey'] . '/original.' . $extension)) {
        throw new StorageException('CMS-09-Originalpfad stimmt nicht mit dem Medientyp überein.');
    }
    if (!$image && $item['variants'] !== []) {
        throw new StorageException('CMS-09-Dateimetadaten enthalten unerlaubte Varianten.');
    }
    if ($image && $item['status'] === 'published' &&
        (!is_string($item['altText']) || trim($item['altText']) === '' ||
         trim($item['creator']) === '' || trim($item['license']) === '')) {
        throw new StorageException('CMS-09-Bildmetadaten sind unvollständig.');
    }
    // Imported legacy publication flags must remain repairable in the private
    // library. The public projection and every new publication enforce rights.
    if (!$youtube) { safeRelativePath($item['path']); }
    if ($image && array_diff(array_keys(VARIANT_LIMITS), array_keys($item['variants'])) !== []) {
        throw new StorageException('CMS-09-Bildvarianten fehlen.');
    }
    foreach ($item['variants'] as $name => $variant) {
        if (!isset(VARIANT_LIMITS[$name]) || !is_array($variant) ||
            ($variant['name'] ?? null) !== $name ||
            !is_int($variant['width'] ?? null) || $variant['width'] < 1 ||
            !is_int($variant['height'] ?? null) || $variant['height'] < 1) {
            throw new StorageException('CMS-09-Bildvariante ist ungültig.');
        }
        [$maxWidth, $maxHeight] = VARIANT_LIMITS[$name];
        if (!is_string($variant['path'] ?? null) || $variant['path'] !== 'media/' . $item['storageKey'] . '/' . $name . '.' . $extension ||
            $variant['width'] > $maxWidth || $variant['height'] > $maxHeight) {
            throw new StorageException('CMS-09-Variantenpfad stimmt nicht mit dem Medium überein.');
        }
        safeRelativePath($variant['path']);
    }
    validatePrivateSourceFiles($item, $image);
}

function validatePrivateSourceFiles(array $item, bool $image): void
{
    if (array_key_exists('sourceFiles', $item)) {
        if (!$image || !is_array($item['sourceFiles']) || !array_is_list($item['sourceFiles']) ||
            count($item['sourceFiles']) > 500) {
            throw new StorageException('CMS-09-Quelldateien sind ungültig.');
        }
        $names = [];
        foreach ($item['sourceFiles'] as $source) {
            if (!is_array($source) || !is_string($source['name'] ?? null) ||
                safeOriginalName($source['name']) !== $source['name'] || isset($names[$source['name']]) ||
                !is_string($source['mimeType'] ?? null) ||
                !in_array($source['mimeType'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) ||
                !is_int($source['width'] ?? null) || $source['width'] < 1 ||
                !is_int($source['height'] ?? null) || $source['height'] < 1 ||
                !is_string($source['path'] ?? null)) {
                throw new StorageException('CMS-09-Quelldatei ist ungültig.');
            }
            $extension = imageExtension($source['mimeType']);
            if ($source['path'] !== $item['path'] &&
                preg_match('~\Amedia/' . $item['storageKey'] . '/source-[a-f0-9]{64}\.' . $extension . '\z~D', $source['path']) !== 1) {
                throw new StorageException('CMS-09-Quelldateipfad ist ungültig.');
            }
            if ($source['path'] === $item['path'] && $source['mimeType'] !== $item['mimeType']) {
                throw new StorageException('CMS-09-Quelldateityp ist ungültig.');
            }
            safeRelativePath($source['path']);
            $names[$source['name']] = true;
        }
    }
}

/** Single grammar for live media, private storage and streamed ZIP restores. */
function mediaFilePathParts(string $path): ?array
{
    if (!preg_match('~\Amedia/([a-f0-9]{32})/((original|thumbnail|medium|large|source-[a-f0-9]{64})\.([a-z0-9]{2,4}))\z~D', $path, $parts)) {
        return null;
    }
    $mime = array_search($parts[4], MEDIA_FILE_TYPES, true);
    if ($mime === false || ($parts[3] !== 'original' && !str_starts_with($mime, 'image/'))) {
        return null;
    }
    return [$parts[1], $parts[2]];
}

function safeRelativePath(string $path): string
{
    if (mediaFilePathParts($path) === null) {
        throw new StorageException('CMS-09-Dateipfad ist ungültig.');
    }
    return $path;
}

function itemFilePaths(array $item): array
{
    if (($item['mimeType'] ?? null) === 'video/youtube' && ($item['path'] ?? null) === '') {
        return [];
    }
    return array_values(array_unique([
        $item['path'], ...array_column($item['variants'], 'path'), ...array_column($item['sourceFiles'] ?? [], 'path'),
    ]));
}

function youtubeVideoId(mixed $url): string
{
    if (!is_string($url) || strlen($url) > 2048) {
        throw new InvalidArgumentException('Bitte eine gültige YouTube-Adresse eingeben.');
    }
    $parts = parse_url(trim($url));
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' ||
        isset($parts['user']) || isset($parts['pass']) ||
        (isset($parts['port']) && $parts['port'] !== 443)) {
        throw new InvalidArgumentException('YouTube-Videos müssen über eine HTTPS-Adresse angegeben werden.');
    }
    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    $id = '';
    if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true) && $path === '/watch') {
        parse_str($parts['query'] ?? '', $query);
        $id = is_string($query['v'] ?? null) ? $query['v'] : '';
    } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'www.youtube-nocookie.com'], true) &&
        preg_match('~\A/embed/([A-Za-z0-9_-]{11})\z~D', $path, $match) === 1) {
        $id = $match[1];
    } elseif (in_array($host, ['youtu.be', 'www.youtu.be'], true) &&
        preg_match('~\A/([A-Za-z0-9_-]{11})\z~D', $path, $match) === 1) {
        $id = $match[1];
    }
    if (preg_match('/\A[A-Za-z0-9_-]{11}\z/D', $id) !== 1) {
        throw new InvalidArgumentException('Die YouTube-Adresse enthält keine gültige Video-ID.');
    }
    return $id;
}

function youtubeEmbedUrl(array $item): ?string
{
    $id = $item['youtubeId'] ?? null;
    return is_string($id) && preg_match('/\A[A-Za-z0-9_-]{11}\z/D', $id) === 1
        ? 'https://www.youtube-nocookie.com/embed/' . $id . '?rel=0'
        : null;
}

function createYoutubeVideo(StarterStorage $store, array $post): int
{
    $state = normalizeState(state($store));
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $state['revision']) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    $id = youtubeVideoId($post['video_url'] ?? null);
    foreach ($state['items'] as $existing) {
        if (!($existing['deleted'] ?? false) && ($existing['youtubeId'] ?? null) === $id) {
            throw new InvalidArgumentException('Dieses YouTube-Video ist bereits in der Medienbibliothek vorhanden.');
        }
    }
    $title = validateText($post['title'] ?? null, 'Titel', 180, true);
    $presentation = postedPresentationFields($post);
    $key = bin2hex(random_bytes(16));
    $now = gmdate('c');
    $item = [
        'id'=>$state['next_id']++,
        'storageKey'=>$key,
        'filename'=>'original.youtube',
        'originalName'=>'YouTube-' . $id,
        'mimeType'=>'video/youtube',
        'size'=>0,
        'altText'=>'',
        'creator'=>'',
        'license'=>'',
        'path'=>'',
        'variants'=>[],
        'youtubeId'=>$id,
        'title'=>$title,
        'target_url'=>'https://www.youtube.com/watch?v=' . $id,
        'status'=>'draft',
        'deleted'=>false,
        'version'=>1,
        'createdAt'=>$now,
        'updatedAt'=>$now,
    ];
    $item = array_replace($item, $presentation);
    $item['target_url'] = 'https://www.youtube.com/watch?v=' . $id;
    $state['items'][] = $item;
    snapshot($state, $item, 'YouTube-Video eingetragen');
    $store->saveMediaState($expected, $state);
    return $item['id'];
}

function attachYoutubeOriginal(StarterStorage $store, array $post, array $file): int
{
    $target = youtubeOriginalTarget($store, $post);
    $size = $file['size'] ?? null;
    if (!is_int($size) || $size < 1 || $size > uploadLimit()) {
        throw new InvalidArgumentException('Die Videodatei überschreitet das zulässige Größenlimit.');
    }
    assertLargeTransferMemory($size);
    $bytes = $store->readMediaUpload($file, $size);
    return saveYoutubeOriginal($store, $target, (string)($file['name'] ?? ''), $bytes);
}

function attachYoutubeOriginalFromBytes(StarterStorage $store, array $post, string $name, string $bytes): int
{
    return saveYoutubeOriginal($store, youtubeOriginalTarget($store, $post), $name, $bytes);
}

function youtubeOriginalTarget(StarterStorage $store, array $post): array
{
    $state = normalizeState(state($store));
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    $id = filter_var($post['media_id'] ?? null, FILTER_VALIDATE_INT);
    $version = filter_var($post['media_version'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $state['revision'] || $id === false || $id < 1 ||
        $version === false || $version < 1) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    $index = null;
    foreach ($state['items'] as $candidateIndex => $candidate) {
        if ($candidate['id'] === $id && !($candidate['deleted'] ?? false)) {
            $index = $candidateIndex;
            break;
        }
    }
    if ($index === null || $state['items'][$index]['version'] !== $version ||
        $state['items'][$index]['mimeType'] !== 'video/youtube' ||
        $state['items'][$index]['status'] !== 'draft') {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    return ['state'=>$state, 'revision'=>$expected, 'id'=>$id, 'index'=>$index];
}

function saveYoutubeOriginal(StarterStorage $store, array $target, string $name, string $bytes): int
{
    $state = $target['state'];
    $expected = $target['revision'];
    $id = $target['id'];
    $index = $target['index'];
    if ($bytes === '' || strlen($bytes) > uploadLimit()) {
        throw new InvalidArgumentException('Die Videodatei überschreitet das zulässige Größenlimit.');
    }
    assertLargeTransferMemory(strlen($bytes));
    $mime = detectedFileType($bytes, $name);
    if (!in_array($mime, ['video/mp4', 'video/webm'], true)) {
        throw new InvalidArgumentException('Als Originaldatei sind nur MP4- und WebM-Videos zulässig.');
    }
    $safeName = safeOriginalName($name);
    $existingBytes = currentLibraryBytes($store, $state);
    if ($existingBytes > libraryLimit() - strlen($bytes)) {
        throw new InvalidArgumentException('Die Medienbibliothek hat nicht genug freien Speicher.');
    }
    $extension = MEDIA_FILE_TYPES[$mime];
    $path = 'media/' . $state['items'][$index]['storageKey'] . '/original.' . $extension;
    $store->writeMediaFile($path, $bytes);
    $item = $state['items'][$index];
    $item['filename'] = 'original.' . $extension;
    $item['originalName'] = $safeName;
    $item['mimeType'] = $mime;
    $item['size'] = strlen($bytes);
    $item['path'] = $path;
    $item['version']++;
    $item['updatedAt'] = gmdate('c');
    $state['items'][$index] = $item;
    snapshot($state, $item, 'Originaldatei ergänzt');
    try {
        $store->saveMediaState($expected, $state);
    } catch (\Throwable $error) {
        try { $store->deleteMediaFile($path); }
        catch (\Throwable $cleanupError) {
            error_log('CMS-09-Originaldatei konnte nach fehlgeschlagenem Speichern nicht entfernt werden: ' .
                get_class($cleanupError) . ': ' . $cleanupError->getMessage());
        }
        throw $error;
    }
    return $id;
}

function allowedMediaFileNames(): array
{
    $names = [];
    foreach (MEDIA_FILE_TYPES as $mime => $extension) {
        if ($mime === 'video/youtube') { continue; }
        $names[] = 'original.' . $extension;
        if (str_starts_with($mime, 'image/')) {
            foreach (array_keys(VARIANT_LIMITS) as $variant) {
                $names[] = $variant . '.' . $extension;
            }
        }
    }
    return $names;
}

function safeOriginalName(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', '-', $name) ?? '';
    $name = trim($name, ". \t\n\r\0\x0B");
    if ($name === '' || strlen($name) > 180 || !mb_check_encoding($name, 'UTF-8')) {
        throw new InvalidArgumentException('Der Dateiname ist ungültig oder zu lang.');
    }
    return $name;
}

function imageExtension(string $mime): string
{
    return match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => throw new InvalidArgumentException('Nur JPEG-, PNG-, GIF-, WebP-Bilder und PDF-Dateien sind zulässig.'),
    };
}

function encodeImageResource(\GdImage $image, string $mime): string
{
    ob_start();
    try {
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($image, null, 86),
            'image/png' => imagepng($image, null, 6),
            'image/gif' => imagegif($image),
            'image/webp' => function_exists('imagewebp') && imagewebp($image, null, 86),
            default => false,
        };
        $bytes = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    if (!$ok || !is_string($bytes) || $bytes === '') {
        throw new StorageException('Eine Bildvariante konnte nicht erzeugt werden.');
    }
    return $bytes;
}

function imageExif(string $bytes, string $mime): array
{
    if ($mime !== 'image/jpeg' || strlen($bytes) > MAX_UPLOAD_BYTES || !function_exists('exif_read_data')) {
        return [];
    }
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) { return []; }
    try {
        if (fwrite($stream, $bytes) !== strlen($bytes) || !rewind($stream)) { return []; }
        $data = @exif_read_data($stream, null, true);
        if (!is_array($data)) { return []; }
        return $data;
    } finally {
        fclose($stream);
    }
}

function exifCoordinate(mixed $parts, mixed $ref, string $positive, string $negative, int $limit): ?string
{
    if (!is_array($parts) || count($parts) !== 3 || !in_array($ref, [$positive, $negative], true)) { return null; }
    $numbers = [];
    foreach ($parts as $part) {
        if (!is_string($part) || !preg_match('/\A([0-9]{1,10})\/([0-9]{1,10})\z/D', $part, $match) ||
            (float)$match[2] === 0.0) { return null; }
        $numbers[] = (float)$match[1] / (float)$match[2];
    }
    if ($numbers[1] >= 60 || $numbers[2] >= 60) { return null; }
    $value = $numbers[0] + $numbers[1] / 60 + $numbers[2] / 3600;
    if ($value > $limit) { return null; }
    if ($ref === $negative) { $value = -$value; }
    $coordinate = rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');
    return $coordinate === '-0' ? '0' : $coordinate;
}

function imageMetadata(string $bytes, string $mime): array
{
    $data = imageExif($bytes, $mime);
    $result = ['technical' => []];
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime) {
        throw new StorageException('Die Bildabmessungen konnten nicht gelesen werden.');
    }
    $result['technical']['Abmessungen'] = $info[0] . ' × ' . $info[1] . ' px';
    $result['technical']['Format'] = $mime;
    foreach ([
        ['IFD0', 'Make', 'Kamerahersteller'], ['IFD0', 'Model', 'Kamera'],
        ['EXIF', 'DateTimeOriginal', 'Aufnahmedatum'], ['EXIF', 'ExposureTime', 'Belichtungszeit'],
        ['EXIF', 'FNumber', 'Blende'], ['EXIF', 'ISOSpeedRatings', 'ISO'],
        ['EXIF', 'FocalLength', 'Brennweite'], ['IFD0', 'Orientation', 'Ausrichtung'],
    ] as [$section, $key, $label]) {
        $value = $data[$section][$key] ?? null;
        if ((is_string($value) || is_int($value)) && strlen((string)$value) <= 180 &&
            mb_check_encoding((string)$value, 'UTF-8')) {
            $result['technical'][$label] = (string)$value;
        }
    }
    $gps = $data['GPS'] ?? [];
    $latitude = exifCoordinate($gps['GPSLatitude'] ?? null, $gps['GPSLatitudeRef'] ?? null, 'N', 'S', 90);
    $longitude = exifCoordinate($gps['GPSLongitude'] ?? null, $gps['GPSLongitudeRef'] ?? null, 'E', 'W', 180);
    if ($latitude !== null && $longitude !== null) {
        $result['latitude'] = $latitude;
        $result['longitude'] = $longitude;
    }
    $date = $data['EXIF']['DateTimeOriginal'] ?? null;
    if (is_string($date) && preg_match('/\A[0-9]{4}:[0-9]{2}:[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/D', $date)) {
        $result['captured_at'] = $date;
    }
    return $result;
}

/** Re-encode public image responses so original embedded metadata never leaves private storage. */
function publicImageBytes(string $bytes, string $mime): string
{
    if ($bytes === '' || strlen($bytes) > MAX_UPLOAD_BYTES) {
        throw new StorageException('Das öffentliche Bild überschreitet das Medienlimit.');
    }
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime ||
        $info[0] < 1 || $info[1] < 1 || $info[0] > 10000 || $info[1] > 10000 ||
        $info[0] * $info[1] > 40000000) {
        throw new StorageException('Das öffentliche Bild konnte nicht geprüft werden.');
    }
    $limit = configuredMemoryLimit();
    if ($limit !== null && $limit - memory_get_usage(true) < $info[0] * $info[1] * 8 + 48 * 1024 * 1024) {
        throw new StorageException('Für die geschützte Bildausgabe steht nicht genug Arbeitsspeicher zur Verfügung.');
    }
    $orientation = $mime === 'image/jpeg' ? (int)(imageExif($bytes, $mime)['IFD0']['Orientation'] ?? 1) : 1;
    if (!function_exists('imagecreatefromstring')) {
        throw new StorageException('Die öffentliche Bildausgabe benötigt die PHP-GD-Erweiterung.');
    }
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof \GdImage) { throw new StorageException('Das öffentliche Bild konnte nicht verarbeitet werden.'); }
    try {
        if (in_array($orientation, [2, 5, 7], true) && !imageflip($image, IMG_FLIP_HORIZONTAL)) {
            throw new StorageException('Die Bildausrichtung konnte nicht korrigiert werden.');
        }
        if ($orientation === 4 && !imageflip($image, IMG_FLIP_VERTICAL)) {
            throw new StorageException('Die Bildausrichtung konnte nicht korrigiert werden.');
        }
        $angle = match ($orientation) { 3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0 };
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if (!$rotated instanceof \GdImage) { throw new StorageException('Die Bildausrichtung konnte nicht korrigiert werden.'); }
            imagedestroy($image);
            $image = $rotated;
        }
        if ($mime === 'image/png' || $mime === 'image/webp') {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        return encodeImageResource($image, $mime);
    } finally {
        imagedestroy($image);
    }
}

/** A fixed 256-slot derived cache, never a public path or part of a backup. */
function publicImageCachePath(string $mediaPath): ?string
{
    $directory = \starterPrivate() . DIRECTORY_SEPARATOR . 'public-image-cache';
    if (is_link($directory) ||
        (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) ||
        realpath($directory) !== $directory) {
        return null;
    }
    $path = $directory . DIRECTORY_SEPARATOR . substr(hash('sha256', $mediaPath), 0, 2) . '.cache';
    return is_link($path) ? null : $path;
}

function readPublicImageCache(?string $path, string $key): ?string
{
    if ($path === null || !is_file($path) || is_link($path) || realpath($path) !== $path) { return null; }
    $record = @file_get_contents($path, false, null, 0, PUBLIC_IMAGE_CACHE_LIMIT + 131);
    if (!is_string($record) || strlen($record) < 131 || strlen($record) > PUBLIC_IMAGE_CACHE_LIMIT + 130) { return null; }
    $parts = explode("\n", $record, 3);
    if (count($parts) !== 3 || !hash_equals($key, $parts[0]) ||
        !hash_equals(hash('sha256', $parts[2]), $parts[1])) { return null; }
    return $parts[2];
}

function savePublicImageCache(?string $path, string $key, string $public): void
{
    if ($path === null || strlen($public) > PUBLIC_IMAGE_CACHE_LIMIT) { return; }
    $directory = dirname($path);
    $temporary = @tempnam($directory, 'sanitized-');
    if ($temporary === false) { return; }
    try {
        $record = $key . "\n" . hash('sha256', $public) . "\n" . $public;
        if (dirname($temporary) === $directory &&
            @file_put_contents($temporary, $record, LOCK_EX) === strlen($record) && !is_link($path)) {
            @rename($temporary, $path);
        }
    } finally {
        if (is_file($temporary)) { @unlink($temporary); }
    }
}

function sanitizedPublicImage(string $path, string $bytes, string $mime): string
{
    $file = publicImageCachePath($path);
    $sign = hash('sha256', "media-presentation-v1\0" . $mime . "\0" .
        (function_exists('exif_read_data') ? 'exif' : 'without-exif') . "\0" . $bytes);
    $cached = readPublicImageCache($file, $sign);
    if ($cached !== null) { return $cached; }
    $public = publicImageBytes($bytes, $mime);
    savePublicImageCache($file, $sign, $public);
    return $public;
}

function prepareImageFiles(StarterStorage $store, string $bytes, string $mime, string $key): array
{
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime) {
        throw new InvalidArgumentException('Der Bildinhalt passt nicht zum erkannten Dateityp.');
    }
    $width = (int)$info[0];
    $height = (int)$info[1];
    if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000 || $width * $height > 40000000) {
        throw new InvalidArgumentException('Die Bildabmessungen überschreiten das zulässige Limit.');
    }
    $limit = configuredMemoryLimit();
    if ($limit !== null && $limit - memory_get_usage(true) < $width * $height * 8 + 48 * 1024 * 1024) {
        throw new InvalidArgumentException('Für die Bildverarbeitung steht nicht genug PHP-Arbeitsspeicher zur Verfügung.');
    }
    $extension = imageExtension($mime);
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof \GdImage) { throw new InvalidArgumentException('Das Bild konnte nicht verarbeitet werden.'); }
    $paths = [];
    try {
        $original = 'media/' . $key . '/original.' . $extension;
        $store->writeMediaFile($original, $bytes);
        $paths['original'] = $original;
        $variants = [];
        foreach (VARIANT_LIMITS as $name => [$maxWidth, $maxHeight]) {
            $scale = min(1, $maxWidth / $width, $maxHeight / $height);
            $variantWidth = max(1, (int)floor($width * $scale));
            $variantHeight = max(1, (int)floor($height * $scale));
            $variantImage = imagecreatetruecolor($variantWidth, $variantHeight);
            if (!$variantImage instanceof \GdImage) { throw new StorageException('Bildvariante konnte nicht vorbereitet werden.'); }
            if ($mime === 'image/png' || $mime === 'image/gif' || $mime === 'image/webp') {
                imagealphablending($variantImage, false);
                imagesavealpha($variantImage, true);
                $transparent = imagecolorallocatealpha($variantImage, 0, 0, 0, 127);
                imagefilledrectangle($variantImage, 0, 0, $variantWidth, $variantHeight, $transparent);
            }
            if (!imagecopyresampled($variantImage, $image, 0, 0, 0, 0, $variantWidth, $variantHeight, $width, $height)) {
                imagedestroy($variantImage);
                throw new StorageException('Bildvariante konnte nicht skaliert werden.');
            }
            $path = 'media/' . $key . '/' . $name . '.' . $extension;
            try { $encoded = encodeImageResource($variantImage, $mime); }
            finally { imagedestroy($variantImage); }
            $store->writeMediaFile($path, $encoded);
            $paths[$name] = $path;
            $variants[$name] = ['name'=>$name,'width'=>$variantWidth,'height'=>$variantHeight,'path'=>$path];
        }
        return ['path'=>$paths['original'],'variants'=>$variants,'files'=>array_values($paths)];
    } catch (\Throwable $error) {
        cleanNewFiles($store, $paths);
        throw $error;
    } finally {
        if ($image instanceof \GdImage) { imagedestroy($image); }
    }
}

/** Only remove this operation's successfully created files, never a colliding key's directory. */
function cleanNewFiles(StarterStorage $store, array $paths): void
{
    foreach (array_reverse($paths) as $path) {
        try { $store->deleteMediaFile($path); }
        catch (\Throwable $cleanupError) { error_log('CMS-09-Bereinigung fehlgeschlagen: ' . $cleanupError->getMessage()); }
    }
}

function currentLibraryBytes(StarterStorage $store, array $state): int
{
    $bytes = 0;
    $limit = libraryLimit();
    foreach ($state['items'] as $entry) {
        if ($entry['deleted'] ?? false) { continue; }
        foreach (itemFilePaths($entry) as $path) {
            $size = $store->mediaFileSize($path);
            if ($bytes > $limit - $size) {
                throw new StorageException('Die Medienbibliothek überschreitet ihr Speicherlimit.');
            }
            $bytes += $size;
        }
    }
    return $bytes;
}

function validateText(mixed $value, string $label, int $max, bool $required): string
{
    if (!is_string($value) || strlen($value) > $max || !mb_check_encoding($value, 'UTF-8')) {
        throw new InvalidArgumentException('Ungültige Eingabe: ' . $label . '.');
    }
    $value = trim($value);
    if ($required && $value === '') { throw new InvalidArgumentException($label . ' ist erforderlich.'); }
    return $value;
}

function validMetadataCoordinate(string $value, int $limit): bool
{
    return $value === '' || (preg_match('/\A-?[0-9]{1,3}(?:\.[0-9]{1,8})?\z/D', $value) === 1 &&
        abs((float)$value) <= $limit);
}

function validMetadataUrl(string $value): bool
{
    if ($value === '') { return true; }
    $parts = parse_url($value);
    return is_array($parts) && !isset($parts['user']) && !isset($parts['pass']) &&
        in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) &&
        filter_var($value, FILTER_VALIDATE_URL) !== false;
}

/** Validate only submitted fields; an omitted legacy value must not be overwritten. */
function postedPresentationFields(array $post): array
{
    $fields = [];
    foreach (MEDIA_PRESENTATION_TEXT as $key => [$label, $maximum]) {
        if (array_key_exists($key, $post)) {
            $fields[$key] = validateText($post[$key], $label, $maximum, false);
            if (in_array($key, ['source_url', 'target_url'], true) && !validMetadataUrl($fields[$key])) {
                throw new InvalidArgumentException($label . ' muss eine HTTP- oder HTTPS-Adresse ohne Zugangsdaten sein.');
            }
        }
    }
    foreach (MEDIA_COORDINATES as $key => [$label, $limit]) {
        if (!array_key_exists($key, $post)) { continue; }
        $coordinate = str_replace(',', '.', validateText($post[$key], $label, 16, false));
        if (!validMetadataCoordinate($coordinate, $limit)) {
            throw new InvalidArgumentException($label . ' ist ungültig.');
        }
        $fields[$key] = $coordinate;
    }
    if (array_key_exists('category', $post)) {
        $category = $post['category'];
        if (!is_string($category) || !isset(MEDIA_CATEGORIES[$category])) {
            throw new InvalidArgumentException('Bitte eine gültige Medienkategorie auswählen.');
        }
        $fields['category'] = $category;
    }
    if (array_key_exists('subject', $post)) {
        $subject = $post['subject'];
        if (!is_string($subject) || !isset(\HybridCms\Subject\KINDS[$subject])) {
            throw new InvalidArgumentException('Bitte eine gültige inhaltliche Art auswählen.');
        }
        $fields['subject'] = $subject;
    }
    if (array_key_exists('rating', $post)) {
        if (!is_string($post['rating']) || preg_match('/\A[0-5]\z/D', $post['rating']) !== 1) {
            throw new InvalidArgumentException('Bitte eine gültige Bewertung auswählen.');
        }
        $fields['rating'] = (int)$post['rating'];
    }
    return $fields;
}

function applyMediaEdits(array $item, array $post): array
{
    foreach (['alt_text'=>['altText','Alt-Text',500], 'creator'=>['creator','Urheber',180],
        'license'=>['license','Nutzungsrecht',240]] as $key => [$field, $label, $maximum]) {
        if (in_array($key, ['creator', 'license'], true) && isset($post[$key . '_choice']) && $post[$key . '_choice'] !== '') {
            $post[$key] = $post[$key . '_choice'];
        }
        if (array_key_exists($key, $post)) {
            $item[$field] = validateText($post[$key], $label, $maximum, false);
        }
    }
    return array_replace($item, postedPresentationFields($post));
}

function assertMediaPublishable(array $item): void
{
    if (str_starts_with($item['mimeType'], 'image/') &&
        ($item['altText'] === '' || $item['creator'] === '' || $item['license'] === '')) {
        throw new InvalidArgumentException('Vor der Veröffentlichung müssen Alt-Text, Urheber und Nutzungsrecht ausgefüllt sein.');
    }
    if (unresolvedArchiveRights($item['creator'], $item['license'])) {
        throw new InvalidArgumentException('Vor der Veröffentlichung müssen Urheber und Nutzungsrecht geprüft und ergänzt werden.');
    }
}

function snapshot(array &$state, array $item, string $summary): void
{
    $state['versions'][] = [
        'id'=>$state['next_version_id']++,
        'media_id'=>$item['id'],
        'version_number'=>$item['version'],
        'created_at'=>gmdate('c'),
        'change_summary'=>$summary,
        'snapshot'=>$item,
    ];
}

function upload(StarterStorage $store, array $file, array $post): int
{
    $current = state($store);
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $current['revision']) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    $size = $file['size'] ?? null;
    if (!is_int($size) || $size < 1 || $size > uploadLimit()) {
        throw new InvalidArgumentException('Die Datei überschreitet das zulässige Größenlimit.');
    }
    assertLargeTransferMemory($size);
    // Read the expected size plus the storage helper's one-byte overflow check.
    $bytes = $store->readMediaUpload($file, $size);
    return storeBytes($store, $bytes, (string)($file['name'] ?? ''), $post);
}

function detectedFileType(string $bytes, string $name): string
{
    $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!is_string($detected)) { throw new InvalidArgumentException('Der Dateityp konnte nicht geprüft werden.'); }
    if (isset(MEDIA_FILE_TYPES[$detected]) && str_starts_with($detected, 'image/')) {
        return $detected;
    }
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $allowed = [
        'pdf' => ['application/pdf', ['application/pdf']],
        'mp3' => ['audio/mpeg', ['audio/mpeg']],
        'wav' => ['audio/wav', ['audio/wav', 'audio/x-wav', 'audio/vnd.wave']],
        'ogg' => ['audio/ogg', ['audio/ogg', 'application/ogg']],
        'mp4' => ['video/mp4', ['video/mp4']],
        'webm' => ['video/webm', ['video/webm']],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', ['application/zip', 'application/vnd.openxmlformats-officedocument.presentationml.presentation']],
        'txt' => ['text/plain', ['text/plain']],
        'csv' => ['text/csv', ['text/plain', 'text/csv']],
    ];
    if (!isset($allowed[$extension]) || !in_array($detected, $allowed[$extension][1], true) ||
        ($extension === 'pdf' && !str_starts_with($bytes, '%PDF-')) ||
        (in_array($extension, ['txt', 'csv'], true) && (!mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")))) {
        throw new InvalidArgumentException('Der Dateityp ist nicht zulässig oder passt nicht zur Dateiendung.');
    }
    if (in_array($extension, ['docx', 'xlsx', 'pptx'], true)) {
        validateOfficeFile($bytes, $extension);
    }
    return $allowed[$extension][0];
}

/** Office packages are inspected without extracting their contents or parsing XML. */
function validateOfficeFile(string $bytes, string $extension): void
{
    if (!class_exists(\ZipArchive::class)) {
        throw new InvalidArgumentException('Für Office-Dateien wird die PHP-ZIP-Erweiterung benötigt.');
    }
    $private = \starterPrivate();
    $temporary = tempnam($private, 'cms-media-');
    if ($temporary === false) {
        throw new StorageException('Die Office-Datei konnte nicht geprüft werden.');
    }
    try {
        if (dirname($temporary) !== $private || file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new StorageException('Die Office-Datei konnte nicht geprüft werden.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($temporary, \ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('Die Office-Datei ist ungültig.');
        }
        try {
            validateOfficeDirectory($zip, $extension);
        } finally {
            $zip->close();
        }
    } finally {
        if (!unlink($temporary)) { error_log('Temporäre Office-Datei konnte nicht entfernt werden.'); }
    }
}

function validateOfficeDirectory(\ZipArchive $zip, string $extension): void
{
    $required = match ($extension) {
        'docx' => 'word/document.xml',
        'xlsx' => 'xl/workbook.xml',
        'pptx' => 'ppt/presentation.xml',
    };
    if ($zip->numFiles > 2048 || !$zip->statName('[Content_Types].xml') || !$zip->statName($required)) {
        throw new InvalidArgumentException('Die Office-Datei ist unvollständig oder passt nicht zur Dateiendung.');
    }
    $inflatedBytes = 0;
    $seen = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entry = $zip->statIndex($index);
        if (!is_array($entry)) {
            throw new InvalidArgumentException('Die Office-Datei enthält ungültige Einträge.');
        }
        $name = strtolower($entry['name']);
        $size = $entry['size'];
        if (!is_int($size) || $size < 0 || $size > 64 * 1024 * 1024 - $inflatedBytes ||
            ($entry['encryption_method'] ?? 0) !== 0 || isset($seen[$name]) ||
            str_ends_with($name, '/vbaproject.bin')) {
            throw new InvalidArgumentException('Office-Dateien mit Makros, Verschlüsselung, doppelten Einträgen oder über 64 MiB entpackter Größe sind nicht zulässig.');
        }
        $inflatedBytes += $size;
        $seen[$name] = true;
    }
}

function storeBytes(StarterStorage $store, string $bytes, string $name, array $post, ?string $storageKey = null): int
{
    $state = state($store);
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $state['revision']) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    if ($bytes === '' || strlen($bytes) > uploadLimit()) {
        throw new InvalidArgumentException('Die Datei überschreitet das zulässige Größenlimit.');
    }
    assertLargeTransferMemory(strlen($bytes));
    $mime = detectedFileType($bytes, $name);
    if (strlen($bytes) > uploadLimit($mime)) {
        throw new InvalidArgumentException('Bilder dürfen höchstens 8 MiB groß sein.');
    }
    $originalName = safeOriginalName($name);
    $metadata = [
        'altText'=>validateText($post['alt_text'] ?? '', 'Alt-Text', 500, str_starts_with($mime, 'image/')),
        'creator'=>validateText($post['creator'] ?? '', 'Urheber', 180, str_starts_with($mime, 'image/')),
        'license'=>validateText($post['license'] ?? '', 'Nutzungsrecht', 240, str_starts_with($mime, 'image/')),
    ];
    $presentation = postedPresentationFields($post);
    $key = $storageKey ?? bin2hex(random_bytes(16));
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $key)) {
        throw new InvalidArgumentException('Ungültiger Speicherschlüssel.');
    }
    foreach ($state['items'] as $entry) {
        if ($entry['storageKey'] === $key) {
            throw new InvalidArgumentException('Dieser Speicherschlüssel ist bereits vergeben.');
        }
    }
    $libraryLimit = libraryLimit();
    $existingBytes = currentLibraryBytes($store, $state);
    if ($existingBytes > $libraryLimit - strlen($bytes)) {
        throw new InvalidArgumentException('Die Medienbibliothek hat nicht genug freien Speicher.');
    }
    if (!str_starts_with($mime, 'image/')) {
        $filename = 'original.' . MEDIA_FILE_TYPES[$mime];
        $path = 'media/' . $key . '/' . $filename;
        $store->writeMediaFile($path, $bytes);
        $prepared = ['path'=>$path,'variants'=>[],'files'=>[$path]];
    } else {
        $prepared = prepareImageFiles($store, $bytes, $mime, $key);
    }
    try {
        $additional = 0;
        foreach ([$prepared['path'], ...array_column($prepared['variants'], 'path')] as $path) {
            $size = $store->mediaFileSize($path);
            if ($additional > $libraryLimit - $size) {
                throw new InvalidArgumentException('Die erzeugten Dateien überschreiten das Medienlimit.');
            }
            $additional += $size;
        }
        if ($existingBytes > $libraryLimit - $additional) {
            throw new InvalidArgumentException('Die Medienbibliothek ist voll (maximal ' . intdiv($libraryLimit, 1024 * 1024) . ' MiB einschließlich Varianten).');
        }
        $item = [
            'id'=>$state['next_id']++,
            'storageKey'=>$key,
            'filename'=>'original.' . pathinfo($prepared['path'], PATHINFO_EXTENSION),
            'originalName'=>$originalName,
            'mimeType'=>$mime,
            'size'=>strlen($bytes),
            'altText'=>$metadata['altText'],
            'creator'=>$metadata['creator'],
            'license'=>$metadata['license'],
            'path'=>$prepared['path'],
            'variants'=>$prepared['variants'],
            'status'=>'draft',
            'deleted'=>false,
            'version'=>1,
            'createdAt'=>gmdate('c'),
            'updatedAt'=>gmdate('c'),
        ];
        $item += $presentation;
        $state['items'][] = $item;
        snapshot($state, $item, 'Medium hochgeladen');
        $store->saveMediaState($expected, $state);
        return $item['id'];
    } catch (\Throwable $error) {
        cleanNewFiles($store, $prepared['files']);
        throw $error;
    }
}

function selectedMediaIds(mixed $raw): array
{
    if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > MAX_BULK_MEDIA) {
        throw new InvalidArgumentException('Bitte zwischen einem und ' . MAX_BULK_MEDIA . ' Medien auswählen.');
    }
    $ids = [];
    foreach ($raw as $value) {
        $id = (is_string($value) || is_int($value)) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($id === false || $id < 1 || isset($ids[$id])) {
            throw new InvalidArgumentException('Die Medienauswahl ist ungültig.');
        }
        $ids[$id] = true;
    }
    return $ids;
}

function bulkMediaFields(array $post): array
{
    $fields = [];
    foreach (['creator'=>['Urheber',180], 'license'=>['Nutzungsrecht',240]] as $key => [$label, $maximum]) {
        if (array_key_exists($key, $post)) {
            $value = validateText($post[$key], $label, $maximum, false);
            if ($value !== '') {
                $fields[$key] = $value;
            }
        }
    }
    if (array_key_exists('category', $post) && $post['category'] !== '') {
        $fields += postedPresentationFields(['category' => $post['category']]);
    }
    if (array_key_exists('subject', $post) && $post['subject'] !== '') {
        $fields += postedPresentationFields(['subject' => $post['subject']]);
    }
    if ($fields === []) {
        throw new InvalidArgumentException('Bitte mindestens eine zu ändernde Angabe ausfüllen.');
    }
    return $fields;
}

/** One revision-checked commit for the entire selection; no visibility or file changes. */
function bulkUpdate(StarterStorage $store, array $post): int
{
    $state = state($store);
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $state['revision']) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    $selected = selectedMediaIds($post['media_ids'] ?? null);
    $fields = bulkMediaFields($post);
    $updated = 0;
    $now = gmdate('c');
    foreach ($state['items'] as $index => $item) {
        if (!isset($selected[$item['id']]) || $item['deleted']) {
            continue;
        }
        $item = array_replace($item, $fields);
        if ($item['status'] === 'published') {
            assertMediaPublishable($item);
        }
        $item['version']++;
        $item['updatedAt'] = $now;
        $state['items'][$index] = $item;
        snapshot($state, $item, 'Metadaten gemeinsam bearbeitet');
        $updated++;
    }
    if ($updated !== count($selected)) {
        throw new InvalidArgumentException('Ein ausgewähltes Medium ist nicht mehr vorhanden.');
    }
    $store->saveMediaState($expected, $state);
    return $updated;
}

function update(StarterStorage $store, array $post, string $action): int
{
    $state = normalizeState(state($store));
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    $id = filter_var($post['media_id'] ?? null, FILTER_VALIDATE_INT);
    $version = filter_var($post['media_version'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $state['revision'] || $id === false || $id < 1 || $version === false || $version < 1) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    $index = null;
    foreach ($state['items'] as $candidateIndex => $candidate) {
        if ($candidate['id'] === $id && !($candidate['deleted'] ?? false)) { $index = $candidateIndex; break; }
    }
    if ($index === null || $state['items'][$index]['version'] !== $version) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    $item = $state['items'][$index];
    $summary = match ($action) {
        'save-media' => 'Metadaten bearbeitet',
        'publish-media', 'save-publish-media' => 'Medium veröffentlicht',
        'withdraw-media' => 'Medium zurückgezogen',
        'delete-media' => 'Medium gelöscht',
        default => throw new InvalidArgumentException('Unbekannte Medienaktion.'),
    };
    if ($action === 'save-media' || $action === 'save-publish-media') {
        $item = applyMediaEdits($item, $post);
        if ($action === 'save-media' && $item['status'] === 'published') {
            assertMediaPublishable($item);
        }
    }
    if ($action === 'publish-media' || $action === 'save-publish-media') {
        assertMediaPublishable($item);
        $item['status'] = 'published';
    } elseif ($action === 'withdraw-media') {
        if ($item['status'] !== 'published') { throw new InvalidArgumentException('Dieses Medium ist nicht veröffentlicht.'); }
        $item['status'] = 'draft';
    } elseif ($action === 'delete-media') {
        $item['deleted'] = true;
    }
    $item['version']++;
    $item['updatedAt'] = gmdate('c');
    $state['items'][$index] = $item;
    snapshot($state, $item, $summary);
    $store->saveMediaState($expected, $state);
    if ($action === 'delete-media' && itemFilePaths($item) !== []) {
        $store->deleteMediaFiles($item['storageKey']);
    }
    return $id;
}

function history(StarterStorage $store, int $id): array
{
    $entries = array_filter(state($store)['versions'], static fn(array $entry): bool => $entry['media_id'] === $id);
    usort($entries, static fn(array $a, array $b): int => $b['version_number'] <=> $a['version_number']);
    return array_values($entries);
}

function fileFor(StarterStorage $store, array $item, string $variant, bool $allowDraft = false): ?array
{
    if (($item['deleted'] ?? false) || (!$allowDraft && !publiclyAvailable($item)) ||
        ($item['mimeType'] === 'video/youtube' && ($item['path'] ?? '') === '')) { return null; }
    $mime = $item['mimeType'];
    if ($variant === 'original') {
        $path = $item['path'];
    } elseif (isset(VARIANT_LIMITS[$variant], $item['variants'][$variant])) {
        $path = $item['variants'][$variant]['path'];
    } elseif ($allowDraft) {
        $path = null;
        foreach ($item['sourceFiles'] ?? [] as $source) {
            if (basename($source['path']) === $variant) {
                $path = $source['path'];
                $mime = $source['mimeType'];
                break;
            }
        }
        if ($path === null) { return null; }
    } else {
        return null;
    }
    if ($path === $item['path'] && !str_starts_with($item['mimeType'], 'image/')) {
        assertLargeTransferMemory($store->mediaFileSize($path));
    }
    $bytes = $store->readMediaFile($path);
    if (!$allowDraft && str_starts_with($item['mimeType'], 'image/')) {
        $bytes = sanitizedPublicImage($path, $bytes, $item['mimeType']);
    }
    return ['bytes'=>$bytes,'mimeType'=>$mime,'item'=>$item];
}

function url(int $id, string $variant = 'original'): string
{
    return 'media.php?id=' . $id . '&variant=' . rawurlencode($variant);
}

function imageMarkup(int $id, string $class = 'public-card-image', bool $decorative = false): string
{
    $item = publicItem(\starterStorage(), $id);
    if ($item === null || !str_starts_with($item['mimeType'], 'image/')) { return ''; }
    $srcset = [];
    $seenWidths = [];
    foreach (['thumbnail','medium','large'] as $name) {
        if (isset($item['variants'][$name])) {
            $width = (int)$item['variants'][$name]['width'];
            if (!isset($seenWidths[$width])) {
                $srcset[] = \h(url($id, $name)) . ' ' . $width . 'w';
                $seenWidths[$width] = true;
            }
        }
    }
    $html = '<img class="' . \h($class) . '" src="' . \h(url($id, 'medium')) . '"';
    // Reserve the validated intrinsic aspect ratio before a lazy image loads.
    $medium = $item['variants']['medium'] ?? null;
    if (is_array($medium) && is_int($medium['width'] ?? null) && $medium['width'] > 0 &&
        is_int($medium['height'] ?? null) && $medium['height'] > 0) {
        $html .= ' width="' . $medium['width'] . '" height="' . $medium['height'] . '"';
    }
    if ($srcset !== []) { $html .= ' srcset="' . implode(', ', $srcset) . '" sizes="(max-width: 720px) 100vw, 720px"'; }
    $html .= ' alt="' . \h($decorative ? '' : $item['altText']) . '" loading="lazy">';
    return $html;
}

function publicCredit(int $id): string
{
    $item = publicItem(\starterStorage(), $id);
    if ($item === null) { return ''; }
    $parts = array_filter([$item['creator'], $item['license']], static fn(string $part): bool => $part !== '');
    return $parts === [] ? '' : '<span class="media-credit">' . \h(implode(' · ', $parts)) . '</span>';
}

function imageBlockMarkup(int $id, bool $decorative = false): string
{
    $image = imageMarkup($id, 'content-image', $decorative);
    if ($image === '') { return ''; }
    $credit = publicCredit($id);
    return '<figure class="media-figure">' . $image .
        ($credit === '' ? '' : '<figcaption>' . $credit . '</figcaption>') . '</figure>';
}

function fileLinkMarkup(int $id, string $label, bool $pdfOnly = false): string
{
    $item = publicItem(\starterStorage(), $id);
    if ($item === null || str_starts_with($item['mimeType'], 'image/') ||
        ($pdfOnly && $item['mimeType'] !== 'application/pdf')) { return \h($label); }
    if ($item['mimeType'] === 'video/youtube' && youtubeEmbedUrl($item) !== null) {
        return '<a href="' . \h('https://www.youtube.com/watch?v=' . $item['youtubeId']) . '">' . \h($label) . '</a>';
    }
    if (str_starts_with($item['mimeType'], 'audio/')) {
        if (getenv('CMS_STATIC_EXPORT') === '1') {
            return '<span class="media-audio-offline">' . \h($label)
                . ' <span class="static-export-note">Audio nur auf der Website verfügbar.</span></span>';
        }
        $playUrl = url($id);
        return '<span class="media-audio"><span class="media-audio-label">' . \h($label) .
            '</span> <audio controls preload="none" aria-label="' . \h('Audio abspielen: ' . $label) .
            '"><source src="' . \h($playUrl) . '" type="' . \h($item['mimeType']) .
            '"></audio> <a class="media-audio-download" href="' . \h($playUrl . '&download=1') .
            '" download aria-label="' . \h('Audio herunterladen: ' . $label) . '">Audio herunterladen</a></span>';
    }
    $title = implode(' · ', array_filter([$item['originalName'], $item['creator'], $item['license']]));
    return '<a href="' . \h(url($id)) . '" title="' . \h($title) . '">' . \h($label) . '</a>';
}


/** A single bounded HTTP byte range; null means that no range was requested. */
function audioByteRange(?string $header, int $length): array|false|null
{
    if ($header === null) { return null; }
    if ($length < 1 || strlen($header) > 128 ||
        preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/D', $header, $match) !== 1 ||
        ($match[1] === '' && $match[2] === '')) {
        return false;
    }
    // Clamp huge decimal values before converting to an integer, even on 32-bit PHP.
    $bounded = static function(string $value) use ($length): int {
        $value = ltrim($value, '0');
        if ($value === '') { return 0; }
        $limit = (string)$length;
        if (strlen($value) > strlen($limit) ||
            (strlen($value) === strlen($limit) && strcmp($value, $limit) > 0)) { return $length; }
        return (int)$value;
    };
    if ($match[1] === '') {
        $suffix = $bounded($match[2]);
        return $suffix > 0 ? [$length - $suffix, $length - 1] : false;
    }
    $start = $bounded($match[1]);
    $end = $match[2] === '' ? $length - 1 : min($bounded($match[2]), $length - 1);
    return $start < $length && $start <= $end ? [$start, $end] : false;
}

function pdfLinkMarkup(int $id, string $label): string
{
    return fileLinkMarkup($id, $label, true);
}

function backupLibraryLimit(): int
{
    return archiveBackupAllowed() ? MAX_ARCHIVE_JSON_MEDIA_BYTES : MAX_LIBRARY_BYTES;
}

function exportFiles(StarterStorage $store, array $rawState): array
{
    $state = normalizeState($rawState);
    $limit = backupLibraryLimit();
    if (currentLibraryBytes($store, $state) > $limit) {
        throw new StorageException('Die JSON-Mediensicherung überschreitet ihr Speicherlimit. Verwende eine ZIP-Vollsicherung.');
    }
    $bundle = [];
    $total = 0;
    foreach ($state['items'] as $item) {
        if ($item['deleted']) { continue; }
        $files = [];
        foreach (itemFilePaths($item) as $relative) {
            $bytes = $store->readMediaFile($relative);
            if ($total > $limit - strlen($bytes)) {
                throw new StorageException('CMS-09-Dateien überschreiten das Backup-Limit.');
            }
            $total += strlen($bytes);
            $files[basename($relative)] = base64_encode($bytes);
        }
        $bundle[] = ['storage_key'=>$item['storageKey'],'files'=>$files];
    }
    return $bundle;
}

function validateFileBundle(array $rawState, array $bundle): void
{
    $state = normalizeState($rawState);
    $active = [];
    foreach ($state['items'] as $item) {
        if (!$item['deleted']) { $active[$item['storageKey']] = $item; }
    }
    $seen = [];
    $total = 0;
    $limit = backupLibraryLimit();
    foreach ($bundle as $entry) {
        if (!is_array($entry) || !is_string($entry['storage_key'] ?? null) ||
            !isset($active[$entry['storage_key']]) || isset($seen[$entry['storage_key']]) ||
            !is_array($entry['files'] ?? null) ||
            ($entry['files'] !== [] && array_is_list($entry['files']))) {
            throw new InvalidArgumentException('CMS-09-Dateiarchiv ist ungültig.');
        }
        $item = $active[$entry['storage_key']];
        $expectedPaths = itemFilePaths($item);
        $expectedNames = array_map('basename', $expectedPaths);
        if (array_diff(array_keys($entry['files']), $expectedNames) !== [] ||
            array_diff($expectedNames, array_keys($entry['files'])) !== []) {
            throw new InvalidArgumentException('CMS-09-Dateiarchiv ist unvollständig.');
        }
        foreach ($expectedNames as $name) {
            if (!is_string($entry['files'][$name] ?? null)) {
                throw new InvalidArgumentException('CMS-09-Dateiarchiv enthält ungültige Daten.');
            }
            $encoded = $entry['files'][$name];
            if (strlen($encoded) > 4 * (int)ceil(($limit - $total) / 3)) {
                throw new InvalidArgumentException('CMS-09-Dateiarchiv überschreitet das Medienlimit.');
            }
            $bytes = base64_decode($encoded, true);
            if (!is_string($bytes) || $bytes === '' || $total > $limit - strlen($bytes)) {
                throw new InvalidArgumentException('CMS-09-Dateiarchiv ist zu groß oder ungültig.');
            }
            $total += strlen($bytes);
        }
        $seen[$entry['storage_key']] = true;
    }
    if (count($seen) !== count($active)) { throw new InvalidArgumentException('CMS-09-Dateiarchiv enthält nicht alle Medien.'); }
}

function restoreFiles(StarterStorage $store, array $rawState, array $bundle): array
{
    $state = normalizeState($rawState);
    validateFileBundle($state, $bundle);
    $created = [];
    try {
        foreach ($bundle as $entry) {
            foreach ($entry['files'] as $filename => $encoded) {
                $relative = 'media/' . $entry['storage_key'] . '/' . $filename;
                $bytes = base64_decode($encoded, true);
                if (!is_string($bytes)) {
                    throw new InvalidArgumentException('CMS-09-Dateiarchiv enthält ungültige Daten.');
                }
                if ($store->writeMediaFile($relative, $bytes, true)) {
                    $created[] = $relative;
                }
                unset($bytes);
            }
        }
    } catch (\Throwable $error) {
        removeCreatedFiles($store, $created);
        throw $error;
    }
    return $created;
}

function restoreFilesFromDirectory(
    StarterStorage $store,
    array $rawState,
    string $directory,
    array $sourceKeysByTarget = [],
    bool $allowIdenticalExisting = false,
): array {
    $state = normalizeState($rawState);
    if (is_link($directory) || !is_dir($directory) || realpath($directory) !== $directory) {
        throw new StorageException('Das geprüfte ZIP-Medienverzeichnis ist nicht verfügbar.');
    }
    $created = [];
    $total = 0;
    $limit = libraryLimit();
    try {
        foreach ($state['items'] as $item) {
            if ($item['deleted']) { continue; }
            $sourceKey = $sourceKeysByTarget[$item['storageKey']] ?? $item['storageKey'];
            if (!is_string($sourceKey) || !preg_match('/\A[a-f0-9]{32}\z/D', $sourceKey)) {
                throw new InvalidArgumentException('CMS-09-ZIP enthält einen ungültigen Speicherschlüssel.');
            }
            foreach (itemFilePaths($item) as $relative) {
                $filename = basename($relative);
                $sourceDirectory = $directory . DIRECTORY_SEPARATOR . $sourceKey;
                $sourcePath = $sourceDirectory . DIRECTORY_SEPARATOR . $filename;
                if (is_link($sourceDirectory) || is_link($sourcePath) ||
                    !is_dir($sourceDirectory) || realpath($sourceDirectory) !== $sourceDirectory ||
                    !is_file($sourcePath) || realpath($sourcePath) !== $sourcePath) {
                    throw new StorageException('Eine geprüfte CMS-09-Datei fehlt im ZIP-Zwischenspeicher.');
                }
                $size = filesize($sourcePath);
                if (!is_int($size) || $size < 1 || $total > $limit - $size) {
                    throw new InvalidArgumentException('CMS-09-ZIP überschreitet das Medienlimit.');
                }
                if ($allowIdenticalExisting) {
                    \HybridCms\Backup\assertZipMediaReadBudget($size);
                } elseif ($relative === $item['path'] && !str_starts_with($item['mimeType'], 'image/')) {
                    assertLargeTransferMemory($size);
                }
                $bytes = file_get_contents($sourcePath);
                if (!is_string($bytes) || strlen($bytes) !== $size) {
                    throw new StorageException('Eine CMS-09-Datei aus dem ZIP ist unvollständig.');
                }
                $total += $size;
                $destination = 'media/' . $item['storageKey'] . '/' . $filename;
                if ($store->writeMediaFile($destination, $bytes, $allowIdenticalExisting)) { $created[] = $destination; }
                unset($bytes);
            }
        }
    } catch (\Throwable $error) {
        removeCreatedFiles($store, $created);
        throw $error;
    }
    return $created;
}

function removeCreatedFiles(StarterStorage $store, array $created): void
{
    foreach (array_reverse($created) as $relative) {
        try { $store->deleteMediaFile($relative); }
        catch (\Throwable $cleanupError) {
            error_log('CMS-09-Bereinigung fehlgeschlagen: ' . get_class($cleanupError) . ': ' . $cleanupError->getMessage());
        }
    }
}

function removeStateFiles(StarterStorage $store, array $rawState): array
{
    $state = normalizeState($rawState);
    $warnings = [];
    foreach ($state['items'] as $item) {
        if ($item['deleted'] || itemFilePaths($item) === []) { continue; }
        try { $store->deleteMediaFiles($item['storageKey']); }
        catch (\Throwable $error) {
            $warnings[] = 'Alte Mediendatei für Datensatz ' . (int)$item['id'] . ' konnte nicht entfernt werden.';
            error_log('CMS-09-Altdatenbereinigung fehlgeschlagen: ' . get_class($error) . ': ' . $error->getMessage());
        }
    }
    return $warnings;
}

