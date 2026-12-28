<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-design-history.php';

function splitSiteConfigFile(string $filename): string
{
    if (preg_match('/\A[a-z0-9][a-z0-9-]*\.json\z/D', $filename) !== 1) {
        throw new LogicException('Ungültiger Name für eine Website-Konfiguration.');
    }
    $root = splitRuntimeRoot();
    $directory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
    $resolved = realpath($directory);
    $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $inside = $resolved !== false && (PHP_OS_FAMILY === 'Windows'
        ? strncasecmp($resolved, $prefix, strlen($prefix)) === 0
        : strncmp($resolved, $prefix, strlen($prefix)) === 0);
    if ($resolved === false || !is_dir($resolved) || is_link($directory) || !$inside) {
        throw new SplitRuntimeException('Das Website-Konfigurationsverzeichnis ist nicht verfügbar.');
    }
    return $resolved . DIRECTORY_SEPARATOR . $filename;
}

function splitAtomicSiteConfigUpdate(
    string $path,
    string $lockName,
    callable $makeJson,
    callable $afterCommit
): void {
    if (preg_match('/\A[a-z][a-z0-9-]*\z/D', $lockName) !== 1) {
        throw new LogicException('Ungültiger Name für die Konfigurationssperre.');
    }
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    if (is_link($state) || !is_dir($state)) {
        throw new SplitRuntimeException('Das Laufzeitverzeichnis ist nicht verfügbar.');
    }
    $lockPath = $state . DIRECTORY_SEPARATOR . '.' . $lockName . '.lock';
    if (is_link($lockPath)) {
        throw new SplitRuntimeException('Die Konfigurationssperrdatei darf kein symbolischer Link sein.');
    }
    $lock = fopen($lockPath, 'c+b');
    if ($lock === false) {
        throw new SplitRuntimeException('Die Konfigurationssperrdatei konnte nicht geöffnet werden.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new SplitRuntimeException('Die Website-Konfiguration konnte nicht gesperrt werden.');
        }
        try {
            $json = $makeJson();
            if ($json === null) {
                return;
            }
            if (!is_string($json)) {
                throw new LogicException('Die Website-Konfiguration muss als JSON vorliegen.');
            }
            splitDesignHistoryArchive($path, $lockName);
            $temporary = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
            $handle = fopen($temporary, 'x+b');
            if ($handle === false) {
                throw new SplitRuntimeException('Eine temporäre Website-Konfiguration konnte nicht angelegt werden.');
            }
            try {
                if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
                    throw new SplitRuntimeException('Die Website-Konfiguration konnte nicht vollständig gespeichert werden.');
                }
                fclose($handle);
                $handle = null;
                if (is_link($path) || !rename($temporary, $path)) {
                    throw new SplitRuntimeException('Die Website-Konfiguration konnte nicht aktiviert werden.');
                }
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                if (is_file($temporary)) {
                    unlink($temporary);
                }
            }
            $afterCommit();
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        fclose($lock);
    }
}
