<?php
declare(strict_types=1);

namespace HybridCms\Media;

use InvalidArgumentException;
use StarterStorage;
use StorageException;
use StorageValidationException;

const MAX_UPLOAD_BYTES = 8 * 1024 * 1024;
const MAX_LIBRARY_BYTES = 16 * 1024 * 1024;
const VARIANT_LIMITS = [
    'thumbnail' => [320, 320],
    'medium' => [1280, 1280],
    'large' => [1920, 1920],
];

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

function item(StarterStorage $store, int $id, bool $publicOnly = false): ?array
{
    if ($id < 1) { return null; }
    foreach (state($store)['items'] as $candidate) {
        if ($candidate['id'] === $id && !($candidate['deleted'] ?? false) &&
            (!$publicOnly || $candidate['status'] === 'published')) {
            return $candidate;
        }
    }
    return null;
}

function publicItem(StarterStorage $store, int $id): ?array
{
    try { return item($store, $id, true); }
    catch (\Throwable $error) {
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
    $itemIds = $storageKeys = [];
    foreach ($state['items'] as $entry) {
        validateItem($entry);
        if (isset($itemIds[$entry['id']]) || isset($storageKeys[$entry['storageKey']])) {
            throw new StorageException('CMS-09-Medien-IDs oder Speicherschlüssel kommen mehrfach vor.');
        }
        $itemIds[$entry['id']] = $storageKeys[$entry['storageKey']] = true;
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
        !in_array($item['mimeType'], ['image/jpeg','image/png','image/gif','image/webp','application/pdf'], true) ||
        !is_int($item['size'] ?? null) || $item['size'] < 1 || $item['size'] > MAX_UPLOAD_BYTES ||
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
    $extension = match ($item['mimeType']) {
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'application/pdf' => 'pdf',
    };
    if ($item['filename'] !== 'original.' . $extension ||
        $item['path'] !== 'media/' . $item['storageKey'] . '/original.' . $extension) {
        throw new StorageException('CMS-09-Originalpfad stimmt nicht mit dem Medientyp überein.');
    }
    if ($item['mimeType'] === 'application/pdf' && $item['variants'] !== []) {
        throw new StorageException('CMS-09-PDF-Metadaten enthalten unerlaubte Varianten.');
    }
    if ($item['mimeType'] !== 'application/pdf' &&
        (!is_string($item['altText']) || trim($item['altText']) === '' ||
         trim($item['creator']) === '' || trim($item['license']) === '')) {
        throw new StorageException('CMS-09-Bildmetadaten sind unvollständig.');
    }
    safeRelativePath($item['path']);
    if ($item['mimeType'] !== 'application/pdf' && array_diff(array_keys(VARIANT_LIMITS), array_keys($item['variants'])) !== []) {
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
}

function safeRelativePath(string $path): string
{
    if (!preg_match('~\Amedia/[a-f0-9]{32}/(?:original|thumbnail|medium|large)\.(?:jpg|png|gif|webp|pdf)\z~D', $path)) {
        throw new StorageException('CMS-09-Dateipfad ist ungültig.');
    }
    return $path;
}

function mediaRoot(bool $create = false): string
{
    $private = \starterPrivate();
    $root = $private . DIRECTORY_SEPARATOR . 'media';
    if (is_link($root)) { throw new StorageException('Das Medienverzeichnis darf kein symbolischer Link sein.'); }
    if (!is_dir($root) && $create && !mkdir($root, 0700) && !is_dir($root)) {
        throw new StorageException('Das private Medienverzeichnis konnte nicht angelegt werden.');
    }
    if (!is_dir($root)) {
        throw new StorageException('Das private Medienverzeichnis fehlt.');
    }
    $real = realpath($root);
    if ($real === false || $real !== $root || dirname($real) !== $private) {
        throw new StorageException('Das private Medienverzeichnis ist unsicher.');
    }
    return $real;
}

function mediaDirectory(string $key, bool $create = false): string
{
    if (!preg_match('/\A[a-f0-9]{32}\z/D', $key)) { throw new StorageException('CMS-09-Speicherschlüssel ist ungültig.'); }
    $root = mediaRoot($create);
    $directory = $root . DIRECTORY_SEPARATOR . $key;
    if (is_link($directory)) { throw new StorageException('Ein Medienpfad ist ein symbolischer Link.'); }
    if (!is_dir($directory) && $create && !mkdir($directory, 0700) && !is_dir($directory)) {
        throw new StorageException('Der private Medienordner konnte nicht angelegt werden.');
    }
    if (!is_dir($directory)) { throw new StorageException('Die private Mediendatei fehlt.'); }
    $real = realpath($directory);
    if ($real === false || dirname($real) !== $root || $real !== $directory) {
        throw new StorageException('Ein Medienpfad liegt außerhalb des privaten Verzeichnisses.');
    }
    return $real;
}

function absoluteFile(string $relative, bool $mustExist = true): string
{
    safeRelativePath($relative);
    [, $key, $filename] = explode('/', $relative);
    $directory = mediaDirectory($key);
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    if (is_link($path)) { throw new StorageException('Eine Mediendatei ist ein symbolischer Link.'); }
    if ($mustExist) {
        $real = realpath($path);
        if ($real === false || dirname($real) !== $directory || $real !== $path || !is_file($real)) {
            throw new StorageException('Die Mediendatei fehlt oder liegt außerhalb des privaten Verzeichnisses.');
        }
        return $real;
    }
    return $path;
}

function writePrivateFile(string $path, string $bytes): void
{
    $mask = umask(0077);
    try { $file = fopen($path, 'xb'); } finally { umask($mask); }
    if ($file === false) { throw new StorageException('Private Mediendatei konnte nicht exklusiv angelegt werden.'); }
    try {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = fwrite($file, substr($bytes, $offset, 65536));
            if (!$written) { throw new StorageException('Private Mediendatei konnte nicht vollständig geschrieben werden.'); }
            $offset += $written;
        }
        if (!fflush($file) || !fsync($file)) { throw new StorageException('Private Mediendatei konnte nicht synchronisiert werden.'); }
    } finally {
        fclose($file);
    }
}

function deleteStoredFiles(string $key): void
{
    $directory = mediaDirectory($key);
    foreach (['original.jpg','original.png','original.gif','original.webp','original.pdf',
        'thumbnail.jpg','thumbnail.png','thumbnail.gif','thumbnail.webp',
        'medium.jpg','medium.png','medium.gif','medium.webp',
        'large.jpg','large.png','large.gif','large.webp'] as $name) {
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($path)) { throw new StorageException('Ein Medienpfad ist ein symbolischer Link.'); }
        if (is_file($path) && !unlink($path)) { throw new StorageException('Mediendatei konnte nicht gelöscht werden.'); }
    }
    if (!rmdir($directory)) { throw new StorageException('Der Medienordner konnte nicht entfernt werden.'); }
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

function saveImageResource(\GdImage $image, string $mime, string $path): void
{
    $ok = match ($mime) {
        'image/jpeg' => imagejpeg($image, $path, 86),
        'image/png' => imagepng($image, $path, 6),
        'image/gif' => imagegif($image, $path),
        'image/webp' => function_exists('imagewebp') && imagewebp($image, $path, 86),
        default => false,
    };
    if (!$ok || !is_file($path) || filesize($path) === 0) {
        throw new StorageException('Eine Bildvariante konnte nicht erzeugt werden.');
    }
    chmod($path, 0600);
}

function prepareImageFiles(string $bytes, string $mime, string $key): array
{
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof \GdImage) { throw new InvalidArgumentException('Das Bild konnte nicht verarbeitet werden.'); }
    $width = imagesx($image);
    $height = imagesy($image);
    if ($width < 1 || $height < 1 || $width > 10000 || $height > 10000 || $width * $height > 40000000) {
        imagedestroy($image);
        throw new InvalidArgumentException('Die Bildabmessungen überschreiten das zulässige Limit.');
    }
    $extension = imageExtension($mime);
    $directory = mediaDirectory($key, true);
    $paths = [];
    try {
        $original = $directory . DIRECTORY_SEPARATOR . 'original.' . $extension;
        writePrivateFile($original, $bytes);
        $paths['original'] = 'media/' . $key . '/original.' . $extension;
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
            $file = $directory . DIRECTORY_SEPARATOR . $name . '.' . $extension;
            saveImageResource($variantImage, $mime, $file);
            imagedestroy($variantImage);
            $path = 'media/' . $key . '/' . $name . '.' . $extension;
            $paths[$name] = $path;
            $variants[$name] = ['name'=>$name,'width'=>$variantWidth,'height'=>$variantHeight,'path'=>$path];
        }
        return ['path'=>$paths['original'],'variants'=>$variants,'files'=>array_values($paths)];
    } catch (\Throwable $error) {
        imagedestroy($image);
        try { deleteStoredFiles($key); } catch (\Throwable) {}
        throw $error;
    } finally {
        if ($image instanceof \GdImage) { imagedestroy($image); }
    }
}

function currentLibraryBytes(array $state): int
{
    $bytes = 0;
    foreach ($state['items'] as $entry) {
        if ($entry['deleted'] ?? false) { continue; }
        foreach ([$entry['path'], ...array_column($entry['variants'], 'path')] as $path) {
            $file = absoluteFile($path);
            $size = filesize($file);
            if ($size === false || $bytes > MAX_LIBRARY_BYTES - $size) {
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
    $state = normalizeState(state($store));
    $expected = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT);
    if ($expected === false || $expected !== $state['revision']) {
        throw new StorageValidationException(\STORAGE_RECORD_REVISION_CONFLICT);
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) ||
        !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('Bitte eine Datei auswählen und den Upload erneut versuchen.');
    }
    $size = $file['size'] ?? null;
    if (!is_int($size) || $size < 1 || $size > MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('Die Datei muss zwischen 1 Byte und 8 MiB groß sein.');
    }
    $bytes = file_get_contents($file['tmp_name'], false, null, 0, MAX_UPLOAD_BYTES + 1);
    if (!is_string($bytes) || strlen($bytes) !== $size || strlen($bytes) > MAX_UPLOAD_BYTES) {
        throw new InvalidArgumentException('Die hochgeladene Datei ist unvollständig oder zu groß.');
    }
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->buffer($bytes);
    if (!is_string($mime)) { throw new InvalidArgumentException('Der Dateityp konnte nicht geprüft werden.'); }
    $originalName = safeOriginalName((string)($file['name'] ?? ''));
    $metadata = [
        'altText'=>validateText($post['alt_text'] ?? '', 'Alt-Text', 500, str_starts_with($mime, 'image/')),
        'creator'=>validateText($post['creator'] ?? '', 'Urheber', 180, str_starts_with($mime, 'image/')),
        'license'=>validateText($post['license'] ?? '', 'Nutzungsrecht', 240, str_starts_with($mime, 'image/')),
    ];
    $key = bin2hex(random_bytes(16));
    $prepared = null;
    if ($mime === 'application/pdf') {
        if (!str_starts_with($bytes, '%PDF-')) { throw new InvalidArgumentException('Die PDF-Datei ist ungültig.'); }
        $directory = mediaDirectory($key, true);
        $filename = 'original.pdf';
        writePrivateFile($directory . DIRECTORY_SEPARATOR . $filename, $bytes);
        $prepared = ['path'=>'media/' . $key . '/' . $filename,'variants'=>[]];
    } else {
        $mime = is_string($mime) ? $mime : '';
        imageExtension($mime);
        $imageInfo = @getimagesize($file['tmp_name']);
        if (!is_array($imageInfo) || ($imageInfo['mime'] ?? null) !== $mime) {
            throw new InvalidArgumentException('Der Bildinhalt passt nicht zum erkannten Dateityp.');
        }
        $prepared = prepareImageFiles($bytes, $mime, $key);
    }
    $additional = 0;
    foreach ([$prepared['path'], ...array_column($prepared['variants'], 'path')] as $path) {
        $size = filesize(absoluteFile($path));
        if ($size === false || $additional > MAX_LIBRARY_BYTES - $size) {
            deleteStoredFiles($key);
            throw new InvalidArgumentException('Die erzeugten Dateien überschreiten das Medienlimit.');
        }
        $additional += $size;
    }
    try {
        if (currentLibraryBytes($state) > MAX_LIBRARY_BYTES - $additional) {
            throw new InvalidArgumentException('Die Medienbibliothek ist voll (maximal 16 MiB einschließlich Varianten).');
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
        $state['items'][] = $item;
        snapshot($state, $item, 'Medium hochgeladen');
        $store->saveMediaState($expected, $state);
        return $item['id'];
    } catch (\Throwable $error) {
        deleteStoredFiles($key);
        throw $error;
    }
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
        'publish-media' => 'Medium veröffentlicht',
        'withdraw-media' => 'Medium zurückgezogen',
        'delete-media' => 'Medium gelöscht',
        default => throw new InvalidArgumentException('Unbekannte Medienaktion.'),
    };
    if ($action === 'save-media') {
        $item['altText'] = validateText($post['alt_text'] ?? '', 'Alt-Text', 500, str_starts_with($item['mimeType'], 'image/'));
        $item['creator'] = validateText($post['creator'] ?? '', 'Urheber', 180, str_starts_with($item['mimeType'], 'image/'));
        $item['license'] = validateText($post['license'] ?? '', 'Nutzungsrecht', 240, str_starts_with($item['mimeType'], 'image/'));
    } elseif ($action === 'publish-media') {
        if (str_starts_with($item['mimeType'], 'image/') &&
            ($item['altText'] === '' || $item['creator'] === '' || $item['license'] === '')) {
            throw new InvalidArgumentException('Vor der Veröffentlichung müssen Alt-Text, Urheber und Nutzungsrecht ausgefüllt sein.');
        }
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
    if ($action === 'delete-media') { deleteStoredFiles($item['storageKey']); }
    return $id;
}

function history(StarterStorage $store, int $id): array
{
    $entries = array_filter(state($store)['versions'], static fn(array $entry): bool => $entry['media_id'] === $id);
    usort($entries, static fn(array $a, array $b): int => $b['version_number'] <=> $a['version_number']);
    return array_values($entries);
}

function fileFor(array $item, string $variant, bool $allowDraft = false): ?array
{
    if (($item['deleted'] ?? false) || (!$allowDraft && $item['status'] !== 'published')) { return null; }
    if ($variant === 'original') {
        $path = $item['path'];
    } elseif (isset(VARIANT_LIMITS[$variant], $item['variants'][$variant])) {
        $path = $item['variants'][$variant]['path'];
    } else {
        return null;
    }
    return ['path'=>absoluteFile($path),'mimeType'=>$item['mimeType'],'item'=>$item];
}

function url(int $id, string $variant = 'original'): string
{
    return 'media.php?id=' . $id . '&variant=' . rawurlencode($variant);
}

function imageMarkup(int $id, string $class = 'public-card-image'): string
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
    if ($srcset !== []) { $html .= ' srcset="' . implode(', ', $srcset) . '" sizes="(max-width: 720px) 100vw, 720px"'; }
    $html .= ' alt="' . \h($item['altText']) . '" loading="lazy">';
    return $html;
}

function publicCredit(int $id): string
{
    $item = publicItem(\starterStorage(), $id);
    if ($item === null) { return ''; }
    $parts = array_filter([$item['creator'], $item['license']], static fn(string $part): bool => $part !== '');
    return $parts === [] ? '' : '<span class="media-credit">' . \h(implode(' · ', $parts)) . '</span>';
}

function imageBlockMarkup(int $id): string
{
    $image = imageMarkup($id, 'content-image');
    if ($image === '') { return ''; }
    $credit = publicCredit($id);
    return '<figure class="media-figure">' . $image .
        ($credit === '' ? '' : '<figcaption>' . $credit . '</figcaption>') . '</figure>';
}

function pdfLinkMarkup(int $id, string $label): string
{
    $item = publicItem(\starterStorage(), $id);
    if ($item === null || $item['mimeType'] !== 'application/pdf') { return \h($label); }
    $title = implode(' · ', array_filter([$item['originalName'], $item['creator'], $item['license']]));
    return '<a href="' . \h(url($id)) . '" title="' . \h($title) . '">' . \h($label) . '</a>';
}

function exportFiles(array $rawState): array
{
    $state = normalizeState($rawState);
    $bundle = [];
    $total = 0;
    foreach ($state['items'] as $item) {
        if ($item['deleted']) { continue; }
        $files = [];
        foreach ([$item['path'], ...array_column($item['variants'], 'path')] as $relative) {
            $path = absoluteFile($relative);
            $bytes = file_get_contents($path);
            if (!is_string($bytes) || $total > MAX_LIBRARY_BYTES - strlen($bytes)) {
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
    foreach ($bundle as $entry) {
        if (!is_array($entry) || !is_string($entry['storage_key'] ?? null) ||
            !isset($active[$entry['storage_key']]) || isset($seen[$entry['storage_key']]) ||
            !is_array($entry['files'] ?? null) || array_is_list($entry['files'])) {
            throw new InvalidArgumentException('CMS-09-Dateiarchiv ist ungültig.');
        }
        $item = $active[$entry['storage_key']];
        $expectedPaths = [$item['path'], ...array_column($item['variants'], 'path')];
        $expectedNames = array_map('basename', $expectedPaths);
        if (array_diff(array_keys($entry['files']), $expectedNames) !== [] ||
            array_diff($expectedNames, array_keys($entry['files'])) !== []) {
            throw new InvalidArgumentException('CMS-09-Dateiarchiv ist unvollständig.');
        }
        foreach ($expectedNames as $name) {
            if (!is_string($entry['files'][$name] ?? null)) {
                throw new InvalidArgumentException('CMS-09-Dateiarchiv enthält ungültige Daten.');
            }
            $bytes = base64_decode($entry['files'][$name], true);
            if (!is_string($bytes) || $bytes === '' || $total > MAX_LIBRARY_BYTES - strlen($bytes)) {
                throw new InvalidArgumentException('CMS-09-Dateiarchiv ist zu groß oder ungültig.');
            }
            $total += strlen($bytes);
        }
        $seen[$entry['storage_key']] = true;
    }
    if (count($seen) !== count($active)) { throw new InvalidArgumentException('CMS-09-Dateiarchiv enthält nicht alle Medien.'); }
}

function restoreFiles(array $rawState, array $bundle): void
{
    $state = normalizeState($rawState);
    validateFileBundle($state, $bundle);
    $active = [];
    foreach ($state['items'] as $item) {
        if (!$item['deleted']) { $active[$item['storageKey']] = $item; }
    }
    $seen = [];
    $prepared = [];
    $total = 0;
    foreach ($bundle as $entry) {
        if (!is_array($entry) || !is_string($entry['storage_key'] ?? null) ||
            !isset($active[$entry['storage_key']]) || isset($seen[$entry['storage_key']]) ||
            !is_array($entry['files'] ?? null)) {
            throw new InvalidArgumentException('CMS-09-Dateiarchiv ist ungültig.');
        }
        $item = $active[$entry['storage_key']];
        $expectedPaths = [$item['path'], ...array_column($item['variants'], 'path')];
        $expectedNames = array_map('basename', $expectedPaths);
        if (array_diff(array_keys($entry['files']), $expectedNames) !== [] ||
            array_diff($expectedNames, array_keys($entry['files'])) !== []) {
            throw new InvalidArgumentException('CMS-09-Dateiarchiv ist unvollständig.');
        }
        foreach ($expectedPaths as $relative) {
            $name = basename($relative);
            $bytes = base64_decode($entry['files'][$name], true);
            if (!is_string($bytes) || $bytes === '' || $total > MAX_LIBRARY_BYTES - strlen($bytes)) {
                throw new InvalidArgumentException('CMS-09-Dateiarchiv ist zu groß oder ungültig.');
            }
            $total += strlen($bytes);
            $prepared[] = [$relative, $bytes];
        }
        $seen[$entry['storage_key']] = true;
    }
    if (count($seen) !== count($active)) { throw new InvalidArgumentException('CMS-09-Dateiarchiv enthält nicht alle Medien.'); }
    $created = [];
    try {
        foreach ($prepared as [$relative, $bytes]) {
            [, $key] = explode('/', $relative);
            $directory = mediaDirectory($key, true);
            $path = absoluteFile($relative, false);
            if (is_file($path)) {
                if (!hash_equals(hash_file('sha256', $path), hash('sha256', $bytes))) {
                    throw new InvalidArgumentException('Vorhandene Mediendatei stimmt nicht mit dem Backup überein.');
                }
                continue;
            }
            writePrivateFile($path, $bytes);
            $created[] = [$directory, $path];
        }
    } catch (\Throwable $error) {
        foreach ($created as [$directory, $path]) {
            if (is_file($path) && !is_link($path)) { unlink($path); }
            if (count(scandir($directory) ?: []) <= 2) { rmdir($directory); }
        }
        throw $error;
    }
}

