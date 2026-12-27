<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-backup-paths.php';

function backupFileFingerprint(string $path): array
{
    clearstatcache(true, $path);
    $stat = stat($path);
    if ($stat === false || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Eine Datei ist nicht lesbar: ' . $path);
    }
    $hash = hash_file('sha256', $path);
    clearstatcache(true, $path);
    $after = stat($path);
    if ($hash === false || $after === false
        || $stat['size'] !== $after['size'] || $stat['mtime'] !== $after['mtime']
        || $stat['ctime'] !== $after['ctime'] || $stat['ino'] !== $after['ino']
        || $stat['dev'] !== $after['dev']) {
        throw new RuntimeException('Eine Datei wurde während der Prüfung verändert oder ist nicht lesbar: ' . $path);
    }
    return ['hash' => $hash, 'size' => $stat['size'], 'dev' => $stat['dev'], 'ino' => $stat['ino']];
}

function backupCompareDirectory(string $source, string $copy, array &$counts): void
{
    backupCheckedPath($source);
    backupCheckedPath($copy);
    if (!is_dir($source) || !is_dir($copy) || !is_readable($source) || !is_readable($copy)) {
        throw new RuntimeException('Ein Verzeichnis ist nicht lesbar oder hat einen anderen Typ: ' . $source);
    }
    $sourceEntries = scandir($source);
    $copyEntries = scandir($copy);
    if ($sourceEntries === false || $copyEntries === false || $sourceEntries !== $copyEntries) {
        throw new RuntimeException('Verzeichniseinträge stimmen nicht überein: ' . $source);
    }
    $counts['directories']++;
    foreach ($sourceEntries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $sourcePath = $source . DIRECTORY_SEPARATOR . $entry;
        $copyPath = $copy . DIRECTORY_SEPARATOR . $entry;
        backupCheckedPath($sourcePath);
        backupCheckedPath($copyPath);
        if (is_dir($sourcePath)) {
            backupCompareDirectory($sourcePath, $copyPath, $counts);
            continue;
        }
        if (!is_file($sourcePath) || !is_file($copyPath)) {
            throw new RuntimeException('Nicht unterstützter oder unterschiedlicher Dateityp: ' . $sourcePath);
        }
        $original = backupFileFingerprint($sourcePath);
        $replica = backupFileFingerprint($copyPath);
        if (($original['ino'] !== 0 && $original['dev'] === $replica['dev'] && $original['ino'] === $replica['ino'])
            || $original['size'] !== $replica['size'] || !hash_equals($original['hash'], $replica['hash'])) {
            throw new RuntimeException('Die Sicherungsdatei ist nicht unabhängig oder stimmt nicht überein: ' . $sourcePath);
        }
        $counts['files']++;
        $counts['bytes'] += $original['size'];
    }
}
