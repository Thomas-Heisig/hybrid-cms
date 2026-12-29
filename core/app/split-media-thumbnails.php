<?php
declare(strict_types=1);

function splitMediaThumbnail(string $bytes): string
{
    $size = @getimagesizefromstring($bytes);
    if (!is_array($size) || $size[0] < 1 || $size[1] < 1
        || $size[0] > 12000 || $size[1] > 12000 || $size[0] > intdiv(20000000, $size[1])) {
        throw new InvalidArgumentException('Für dieses Bild ist keine kleine Vorschau verfügbar.');
    }
    $source = @imagecreatefromstring($bytes);
    if ($source === false) {
        throw new SplitMediaIntegrityException('Die Mediendatei kann nicht als Bild gelesen werden.');
    }
    $scale = min(1.0, 320 / $size[0], 240 / $size[1]);
    $width = max(1, (int) round($size[0] * $scale));
    $height = max(1, (int) round($size[1] * $scale));
    $thumbnail = imagecreatetruecolor($width, $height);
    if ($thumbnail === false) {
        imagedestroy($source);
        throw new RuntimeException('Die Medienvorschau konnte nicht erzeugt werden.');
    }
    imagealphablending($thumbnail, false);
    imagesavealpha($thumbnail, true);
    $transparent = imagecolorallocatealpha($thumbnail, 0, 0, 0, 127);
    imagefill($thumbnail, 0, 0, $transparent);
    try {
        if (!imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1])) {
            throw new RuntimeException('Die Medienvorschau konnte nicht verkleinert werden.');
        }
        ob_start();
        try {
            if (!imagepng($thumbnail)) {
                throw new RuntimeException('Die Medienvorschau konnte nicht kodiert werden.');
            }
            $result = ob_get_contents();
            if (!is_string($result)) {
                throw new RuntimeException('Die Medienvorschau konnte nicht gelesen werden.');
            }
            return $result;
        } finally {
            ob_end_clean();
        }
    } finally {
        imagedestroy($thumbnail);
        imagedestroy($source);
    }
}

/** Only an explicitly supported WebP thumbnail is negotiated; wildcards keep the established format. */
function splitPublicThumbWantsWebp(mixed $accept): bool
{
    if (!is_string($accept) || strlen($accept) > 8192) {
        return false;
    }
    $accepted = false;
    foreach (explode(',', $accept) as $range) {
        $parts = array_map('trim', explode(';', $range));
        if (strtolower(array_shift($parts) ?? '') !== 'image/webp') {
            continue;
        }
        $quality = 1.0;
        $qualitySeen = false;
        foreach ($parts as $parameter) {
            if (preg_match('/\Aq\s*=/iD', $parameter) !== 1) {
                continue;
            }
            if ($qualitySeen || preg_match('/\Aq\s*=\s*(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)\z/iD', $parameter, $match) !== 1) {
                $quality = 0.0;
                break;
            }
            $qualitySeen = true;
            $quality = (float) $match[1];
        }
        // If a client explicitly excludes this representation, do not send it.
        if ($quality <= 0.0) {
            return false;
        }
        $accepted = true;
    }
    return $accepted;
}

/** Administrator/server-controlled quality only, never an arbitrary request parameter. */
function splitPublicThumbWebpQuality(): int
{
    $configured = getenv('CMS_PUBLIC_THUMB_WEBP_QUALITY');
    return is_string($configured) && preg_match('/\A[0-9]{2}\z/D', $configured) === 1
        && (int) $configured >= 60 && (int) $configured <= 95 ? (int) $configured : 82;
}

/** Re-encode verified thumbnail pixels, never return or modify the private source bytes. */
function splitEncodePublicThumbWebp(GdImage $image): ?string
{
    if (!function_exists('imagewebp')) {
        return null;
    }
    ob_start();
    try {
        if (!@imagewebp($image, null, splitPublicThumbWebpQuality())) {
            return null;
        }
        $bytes = ob_get_contents();
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        return is_array($info) && ($info['mime'] ?? null) === 'image/webp' ? $bytes : null;
    } catch (Throwable) {
        return null; // An encoder not available for this host/image is a format fallback, not an outage.
    } finally {
        ob_end_clean();
    }
}
