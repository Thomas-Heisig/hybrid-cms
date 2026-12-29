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

/** Temporary setup authorization and staged credentials are never portable. */
function backupEphemeralSetupPath(string $relative): bool
{
    $relative=strtolower(str_replace('\\','/',$relative));
    return preg_match('~^(?:private/config|private/state|content-data/site-config)/\\.web-setup-(?:probe-|ledger-|stage-)[^/]*(?:/|$)~D',$relative)===1
        || in_array($relative,['private/config/owner-bootstrap.json','private/config/web-setup.json',
            'private/config/web-setup-attempts.json','private/config/web-setup-journal.json'],true);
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
    foreach (new FilesystemIterator($root . '/private/config',FilesystemIterator::SKIP_DOTS) as $entry) {
        if (backupEphemeralSetupPath('private/config/'.$entry->getFilename())) {
            throw new RuntimeException('Die vorübergehende Eigentümer-/Einrichtungsfreigabe muss vor Sicherung/Wiederherstellung beendet werden.');
        }
    }
    foreach (['private/state','content-data/site-config'] as $directory) {
        $absolute=$root.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$directory);
        if (is_link($absolute)) throw new RuntimeException('Ein Instanzverzeichnis enthält eine Verknüpfung.');
        if (!is_dir($absolute)) continue;
        backupCheckedPath($absolute);
        foreach (new FilesystemIterator($absolute,FilesystemIterator::SKIP_DOTS) as $entry) {
            if (backupEphemeralSetupPath($directory.'/'.$entry->getFilename())) {
                throw new RuntimeException('Eine vorübergehende Einrichtung muss vor Sicherung/Wiederherstellung beendet werden.');
            }
        }
    }
    $manifest = $root . DIRECTORY_SEPARATOR . 'release-manifest.json';
    backupCheckedPath($manifest);
    if (!is_file($manifest)) {
        throw new RuntimeException('Das Release-Manifest fehlt.');
    }
}
