<?php
declare(strict_types=1);

/** Bounded, deterministic edits of verified raster images. No upload or publication in preview. */
function splitImageEditOperations(array $input): array
{
    $rules = ['rotate' => [0, 270], 'crop_left' => [0, 45], 'crop_top' => [0, 45],
        'crop_right' => [0, 45], 'crop_bottom' => [0, 45], 'brightness' => [-50, 50],
        'contrast' => [-50, 50], 'max_edge' => [0, 4096]];
    if (array_diff(array_keys($input), array_keys($rules)) !== [] || count($input) !== count($rules)) {
        throw new InvalidArgumentException('Ungültige Bildbearbeitungsoptionen.');
    }
    $result = [];
    foreach ($rules as $key => [$min, $max]) {
        $value = $input[$key] ?? null;
        if ((!is_int($value) && (!is_string($value) || preg_match('/\A-?(?:0|[1-9][0-9]{0,3})\z/D', $value) !== 1))
            || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException('Ungültiger Wert für die Bildbearbeitung.');
        }
        $result[$key] = (int) $value;
    }
    if (!in_array($result['rotate'], [0, 90, 180, 270], true)
        || !in_array($result['max_edge'], [0, 320, 640, 1280, 1920, 2560, 4096], true)
        || $result['crop_left'] + $result['crop_right'] >= 90
        || $result['crop_top'] + $result['crop_bottom'] >= 90) {
        throw new InvalidArgumentException('Ungültige Drehung, Größe oder Zuschnittgrenze.');
    }
    return $result;
}

function splitImageEditDefaults(): array
{
    return array_fill_keys(['rotate', 'crop_left', 'crop_top', 'crop_right', 'crop_bottom', 'brightness', 'contrast', 'max_edge'], 0);
}

function splitEditableImageMime(string $mime): bool
{
    return in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true);
}

/** Validate immutable lineage stored alongside the uploaded draft; existing uploads have none. */
function splitImageEditProvenance(array $asset): ?array
{
    $legacy = $asset['legacy_record'];
    if (!array_key_exists('imageEdit', $legacy)) {
        return null;
    }
    $source = $legacy['imageEdit'];
    $keys = ['source_media_id', 'source_file_id', 'source_sha256', 'operations', 'source_attribution'];
    if (($asset['origin'] ?? null) !== 'upload' || !is_array($source)
        || array_diff(array_keys($source), $keys) !== [] || count($source) !== count($keys)
        || !is_string($source['source_media_id'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D', $source['source_media_id']) !== 1
        || $source['source_media_id'] === $asset['asset_key']
        || !is_string($source['source_file_id'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $source['source_file_id']) !== 1
        || !is_string($source['source_sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $source['source_sha256']) !== 1
        || !is_array($source['operations'] ?? null) || !is_array($source['source_attribution'] ?? null)) {
        throw new SplitMediaIntegrityException('Die Herkunft der Bildbearbeitung ist ungültig.');
    }
    try {
        if (splitImageEditOperations($source['operations']) !== $source['operations']
            || $source['operations'] === splitImageEditDefaults()) {
            throw new InvalidArgumentException('Ungültige gespeicherte Bearbeitung.');
        }
    } catch (InvalidArgumentException $error) {
        throw new SplitMediaIntegrityException('Die gespeicherten Bildbearbeitungsoptionen sind ungültig.', 0, $error);
    }
    $fields = ['alt_text', 'creator', 'license'];
    if (count($source['source_attribution']) !== count($fields)
        || array_diff(array_keys($source['source_attribution']), $fields) !== []) {
        throw new SplitMediaIntegrityException('Die Herkunftsangaben der Bildbearbeitung sind ungültig.');
    }
    foreach ($fields as $field) {
        $value = $source['source_attribution'][$field];
        if ($value !== null && (!is_string($value) || strlen($value) > 16000 || !mb_check_encoding($value, 'UTF-8'))) {
            throw new SplitMediaIntegrityException('Die Herkunftsangaben der Bildbearbeitung sind ungültig.');
        }
    }
    return $source;
}

/** Only approved, unchanged source file identity and inherited legal attribution can permit public use. */
function splitImageEditSourceAllowsPublic(PDO $database, string $siteId, array $asset, array $metadata, bool $verifySourceFile = false): bool
{
    $source = splitImageEditProvenance($asset);
    if ($source === null) {
        return true;
    }
    try {
        $query = $database->prepare('SELECT a.title, a.alt_text, a.creator, a.license, f.storage_key, f.byte_size '
            . 'FROM media_assets a JOIN media_files f ON f.site_id=a.site_id AND f.media_id=a.media_id '
            . "WHERE a.site_id=:site AND a.media_id=:media AND a.status='active' AND a.deleted=0 "
            . "AND a.rights_status='approved' AND f.file_id=:file AND f.checksum=:checksum "
            . "AND f.mime_type IN ('image/jpeg','image/png','image/webp')");
        $query->execute(['site'=>$siteId, 'media'=>$source['source_media_id'], 'file'=>$source['source_file_id'],
            'checksum'=>$source['source_sha256']]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (!is_array($row) || !hash_equals($source['source_file_id'],
                hash('sha256', $source['source_media_id'] . "\0" . $row['storage_key']))
            || ($metadata['creator'] ?? null) !== $row['creator']
            || ($metadata['license'] ?? null) !== $row['license']) {
            return false;
        }
        $path = splitMediaFilePath(splitRuntimeRoot(), $row['storage_key']);
        if (!is_file($path) || !is_readable($path) || filesize($path) !== (int) $row['byte_size']
            || ($verifySourceFile && !hash_equals($source['source_sha256'], hash_file('sha256', $path) ?: ''))) {
            return false;
        }
        // Generated copies must always originate in a real original, never a derivative chain or loop.
        if (str_starts_with($row['storage_key'], 'uploads/')) {
            $sourceAsset = splitUploadedMediaAsset(splitRuntimeRoot(), $siteId, $source['source_media_id']);
            if (splitImageEditProvenance($sourceAsset) !== null || $sourceAsset['files'][0]['path'] !== $row['storage_key']
                || $sourceAsset['files'][0]['sha256'] !== $source['source_sha256']) {
                return false;
            }
        }
        return splitMediaReviewAllowsPublic($siteId, $source['source_media_id'], $row);
    } catch (Throwable $error) {
        error_log('Image edit source cannot be confirmed: ' . $source['source_media_id']);
        return false;
    }
}

/** Load one exact catalog file and its current active database identity before any edit. */
function splitImageEditSource(PDO $database, array $site, string $mediaId, string $index): array
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
        || preg_match('/\A(?:0|[1-9][0-9]?)\z/D', $index) !== 1) {
        throw new InvalidArgumentException('Ungültige Bilddatei.');
    }
    $asset = splitMediaAssetByKey(splitRuntimeRoot(), $site, $mediaId);
    $file = $asset['files'][(int) $index] ?? null;
    if (!is_array($asset) || $asset['deleted'] || splitImageEditProvenance($asset) !== null
        || !is_array($file) || !splitEditableImageMime($file['mime_type'])
        || $file['byte_size'] < 1 || $file['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT) {
        throw new InvalidArgumentException('Nur aktive Originalbilder (JPEG, PNG oder WebP) können bearbeitet werden.');
    }
    $fileId = hash('sha256', $mediaId . "\0" . $file['path']);
    $query = $database->prepare('SELECT a.title,a.alt_text,a.creator,a.license,a.rights_status '
        . 'FROM media_assets a JOIN media_files f ON f.site_id=a.site_id AND f.media_id=a.media_id '
        . "WHERE a.site_id=:site AND a.media_id=:media AND a.status='active' AND a.deleted=0 "
        . 'AND f.file_id=:file AND f.storage_key=:storage AND f.checksum=:checksum AND f.mime_type=:mime AND f.byte_size=:bytes');
    $query->execute(['site'=>$site['site_id'], 'media'=>$mediaId, 'file'=>$fileId, 'storage'=>$file['path'],
        'checksum'=>$file['sha256'], 'mime'=>$file['mime_type'], 'bytes'=>$file['byte_size']]);
    $metadata = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    if (!is_array($metadata)) {
        throw new InvalidArgumentException('Die Bilddatei ist nicht als aktives Medium bestätigt.');
    }
    return ['asset'=>$asset, 'file'=>$file, 'file_id'=>$fileId, 'metadata'=>$metadata];
}

function splitImageEditDimensions(string $bytes, string $mime): array
{
    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || ($info['mime'] ?? null) !== $mime || !splitEditableImageMime($mime)
        || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000
        || $info[0] * $info[1] > 20000000) {
        throw new InvalidArgumentException('Das Bild hat ein ungültiges oder zu großes Format.');
    }
    // Animated WebP/PNG must never silently become a single frame in an editing copy.
    $animated = $mime === 'image/webp' && strlen($bytes) > 20 && substr($bytes, 12, 4) === 'VP8X'
        && (ord($bytes[20]) & 0x02) !== 0;
    if ($mime === 'image/png') {
        $length = strlen($bytes);
        for ($offset = 8; $offset + 12 <= $length;) {
            $chunk = unpack('Nlength', substr($bytes, $offset, 4))['length'];
            if ($chunk > $length - $offset - 12) {
                throw new InvalidArgumentException('Die PNG-Datei enthält ungültige Bilddaten.');
            }
            $type = substr($bytes, $offset + 4, 4);
            if ($type === 'acTL') { $animated = true; break; }
            if ($type === 'IEND') { break; }
            $offset += $chunk + 12;
        }
    }
    if ($animated) {
        throw new InvalidArgumentException('Animierte Bilder werden nicht als Standbild bearbeitet.');
    }
    return [(int) $info[0], (int) $info[1]];
}

/** Conservative cap for simultaneous GD buffers; no PHP memory-limit changes. */
function splitImageEditMemoryCheck(int $pixels, int $inputBytes): void
{
    $limit = ini_get('memory_limit');
    if (is_string($limit) && preg_match('/\A([0-9]+)\s*([KMG]?)\z/iD', trim($limit), $parts) === 1) {
        $bytes = (float) $parts[1] * match (strtoupper($parts[2])) { 'K'=>1024, 'M'=>1048576, 'G'=>1073741824, default=>1 };
        if ($bytes > 0 && memory_get_usage(true) + $pixels * 12 + $inputBytes * 2 + 16777216 > $bytes) {
            throw new InvalidArgumentException('Das Bild ist für den verfügbaren Arbeitsspeicher zu groß. Bitte ein kleineres Original verwenden.');
        }
    }
}

function splitImageEditRender(string $bytes, string $mime, array $operations): array
{
    $operations = splitImageEditOperations($operations);
    if ($operations === splitImageEditDefaults()) {
        throw new InvalidArgumentException('Bitte mindestens eine Bildbearbeitung auswählen.');
    }
    [$width, $height] = splitImageEditDimensions($bytes, $mime);
    splitImageEditMemoryCheck($width * $height, strlen($bytes));
    if (!function_exists('imagecreatefromstring')) {
        throw new SplitMediaIntegrityException('Die Bildverarbeitung ist nicht verfügbar.');
    }
    $image = @imagecreatefromstring($bytes);
    if (!$image instanceof GdImage) {
        throw new InvalidArgumentException('Das Bild kann nicht sicher gelesen werden.');
    }
    $replace = static function (GdImage $old, GdImage|false $new): GdImage {
        if (!$new instanceof GdImage) {
            throw new SplitMediaIntegrityException('Der Bildschritt konnte nicht erstellt werden.');
        }
        imagedestroy($old);
        imagealphablending($new, false);
        imagesavealpha($new, true);
        return $new;
    };
    try {
        if (!imageistruecolor($image) && !imagepalettetotruecolor($image)) {
            throw new SplitMediaIntegrityException('Die Farbpalette konnte nicht sicher verarbeitet werden.');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $x = (int) floor($width * $operations['crop_left'] / 100);
        $y = (int) floor($height * $operations['crop_top'] / 100);
        $cropWidth = $width - $x - (int) floor($width * $operations['crop_right'] / 100);
        $cropHeight = $height - $y - (int) floor($height * $operations['crop_bottom'] / 100);
        if ($x !== 0 || $y !== 0 || $cropWidth !== $width || $cropHeight !== $height) {
            $image = $replace($image, @imagecrop($image, ['x'=>$x,'y'=>$y,'width'=>$cropWidth,'height'=>$cropHeight]));
        }
        if ($operations['rotate'] !== 0) {
            $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
            $image = $replace($image, @imagerotate($image, (float) -$operations['rotate'], $transparent));
        }
        if (($operations['brightness'] !== 0 && !imagefilter($image, IMG_FILTER_BRIGHTNESS, $operations['brightness']))
            || ($operations['contrast'] !== 0 && !imagefilter($image, IMG_FILTER_CONTRAST, -$operations['contrast']))) {
            throw new SplitMediaIntegrityException('Die Farbkorrektur ist fehlgeschlagen.');
        }
        $edge = $operations['max_edge'];
        if ($edge > 0 && max(imagesx($image), imagesy($image)) > $edge) {
            $scale = $edge / max(imagesx($image), imagesy($image));
            $targetWidth = max(1, (int) round(imagesx($image) * $scale));
            $targetHeight = max(1, (int) round(imagesy($image) * $scale));
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            if (!$target instanceof GdImage) {
                throw new SplitMediaIntegrityException('Die Bildgröße konnte nicht geändert werden.');
            }
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
            if (!imagecopyresampled($target, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, imagesx($image), imagesy($image))) {
                imagedestroy($target);
                throw new SplitMediaIntegrityException('Die Bildgröße konnte nicht geändert werden.');
            }
            $image = $replace($image, $target);
        }
        // PNG retains alpha and remains universally supported; photographic JPEG remains JPEG.
        $outputMime = $mime === 'image/jpeg' ? 'image/jpeg' : 'image/png';
        ob_start();
        try {
            $ok = $outputMime === 'image/jpeg' ? @imagejpeg($image, null, 92) : @imagepng($image, null, 6);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!$ok || !is_string($output) || $output === '' || strlen($output) > SPLIT_MEDIA_PREVIEW_LIMIT) {
            throw new InvalidArgumentException('Die neue Bilddatei ist zu groß oder nicht lesbar. Bitte eine kleinere Ausgabegröße wählen.');
        }
        return ['bytes'=>$output, 'mime_type'=>$outputMime, 'width'=>imagesx($image), 'height'=>imagesy($image)];
    } finally {
        imagedestroy($image);
    }
}

function splitSaveImageEdit(PDO $database, array $site, array $source, array $operations, string $actorId): string
{
    splitAssertAdminActor(splitCmsDatabase(), $site['site_id'], $actorId);
    $mediaId = $source['asset']['asset_key'];
    $file = $source['file'];
    $bytes = splitReadVerifiedMediaFile(splitRuntimeRoot(), $file);
    $render = splitImageEditRender($bytes, $file['mime_type'], $operations);
    unset($bytes);
    // The source is re-resolved by the authenticated endpoint and exact checksum is submitted with the form.
    $provenance = ['source_media_id'=>$mediaId, 'source_file_id'=>$source['file_id'], 'source_sha256'=>$file['sha256'],
        'operations'=>splitImageEditOperations($operations), 'source_attribution'=>array_intersect_key($source['metadata'],
            array_flip(['alt_text','creator','license']))];
    $name = preg_replace('~[\x00-\x1f\x7f/\\\\]+~u', ' ', (string) ($source['metadata']['title'] ?? '')) ?? '';
    $name = trim(mb_substr($name, 0, 180, 'UTF-8'));
    if ($name === '') {
        $name = 'Bild ' . substr($mediaId, 0, 8);
    }
    $name .= ' (digitale Bearbeitung).' . splitUploadMediaExtensions()[$render['mime_type']];
    return splitStoreMediaBytes($database, $site, $render['bytes'], $name, $actorId, $provenance);
}
