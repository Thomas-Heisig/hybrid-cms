<?php
declare(strict_types=1);

namespace HybridCms\LocalImages;

/**
 * Only trusted deployment code may opt into additional already-public raster
 * directories. The fixed, optional adapter is never loaded from imported or
 * editor-controlled data. It supplies names, not paths or regex fragments.
 */
function sourcePattern(): string
{
    static $pattern;
    if (isset($pattern)) {
        return $pattern;
    }

    $directories = ['images'];
    $separator = DIRECTORY_SEPARATOR;
    $adapter = __DIR__ . $separator . 'site' . $separator . 'image-roots.php';
    if (is_file($adapter) && !is_link($adapter) && realpath($adapter) === $adapter) {
        $siteDirectories = require $adapter;
        if (is_array($siteDirectories) && array_is_list($siteDirectories) && count($siteDirectories) <= 8) {
            foreach ($siteDirectories as $directory) {
                if (is_string($directory) && preg_match('~\A[a-z0-9][a-z0-9-]{0,47}\z~D', $directory) === 1) {
                    $directories[] = preg_quote($directory, '~');
                }
            }
        }
    }

    $joined = implode('|', array_unique($directories));
    return $pattern = 'assets/(?:' . $joined . ')/[a-zA-Z0-9][a-zA-Z0-9_-]{0,100}\.(?:avif|gif|jpe?g|png|webp)';
}

function accepts(string $source): bool
{
    return preg_match('~\A' . sourcePattern() . '\z~D', $source) === 1;
}
