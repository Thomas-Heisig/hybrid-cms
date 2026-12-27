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
