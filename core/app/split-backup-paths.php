<?php
declare(strict_types=1);

function backupComparePath(string $path): string
{
    $path = rtrim($path, DIRECTORY_SEPARATOR);
    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
}

function backupContainsPath(string $parent, string $child): bool
{
    $parent = backupComparePath($parent);
    $child = backupComparePath($child);
    return $parent === $child || str_starts_with($child, $parent . DIRECTORY_SEPARATOR);
}

function backupCheckedPath(string $path): string
{
    clearstatcache(true, $path);
    $resolved = realpath($path);
    if (is_link($path) || $resolved === false || backupComparePath($resolved) !== backupComparePath($path)) {
        throw new RuntimeException('Ein Pfad ist nicht lesbar oder enthält eine Verknüpfung: ' . $path);
    }
    return $resolved;
}

function backupCheckLayout(string $root): void
{
    foreach (['public', 'core', 'content-data', 'private', 'private' . DIRECTORY_SEPARATOR . 'config',
        'private' . DIRECTORY_SEPARATOR . 'state'] as $directory) {
        $path = $root . DIRECTORY_SEPARATOR . $directory;
        backupCheckedPath($path);
        if (!is_dir($path)) {
            throw new RuntimeException('Ein erforderliches Instanzverzeichnis fehlt: ' . $directory);
        }
    }
    // A bootstrap grant is ephemeral authorization, not backup/restore content.
    $grant = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'owner-bootstrap.json';
    if (file_exists($grant) || is_link($grant)) {
        throw new RuntimeException('Die vorübergehende Eigentümer-Freigabe muss vor Sicherung/Wiederherstellung entfernt werden.');
    }
    $manifest = $root . DIRECTORY_SEPARATOR . 'release-manifest.json';
    backupCheckedPath($manifest);
    if (!is_file($manifest)) {
        throw new RuntimeException('Das Release-Manifest fehlt.');
    }
}
