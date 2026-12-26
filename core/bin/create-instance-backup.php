<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}
if (count($argv) !== 6 || $argv[3] !== '--confirm-stopped'
    || $argv[4] !== '--confirm-encrypted-storage' || $argv[5] !== '--confirm-private-target') {
    fwrite(STDERR, "Aufruf: php core/bin/create-instance-backup.php <Instanz-Root> <neues-Sicherungsverzeichnis> "
        . "--confirm-stopped --confirm-encrypted-storage --confirm-private-target\n");
    exit(2);
}
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-backup-compare.php';

function backupCopyDirectory(string $source, string $target): void
{
    backupCheckedPath($source);
    backupCheckedPath($target);
    if (!is_dir($source) || !is_readable($source) || !is_dir($target)) {
        throw new RuntimeException('Ein Sicherungsverzeichnis ist nicht verfügbar: ' . $source);
    }
    $entries = scandir($source);
    if ($entries === false) {
        throw new RuntimeException('Ein Quellverzeichnis ist nicht lesbar: ' . $source);
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $from = $source . DIRECTORY_SEPARATOR . $entry;
        $to = $target . DIRECTORY_SEPARATOR . $entry;
        backupCheckedPath($from);
        if (is_dir($from)) {
            if (!mkdir($to, 0700)) {
                throw new RuntimeException('Ein Sicherungsverzeichnis konnte nicht erstellt werden: ' . $to);
            }
            backupCopyDirectory($from, $to);
            continue;
        }
        if (!is_file($from) || !is_readable($from)) {
            throw new RuntimeException('Eine Quelldatei ist nicht lesbar oder wird nicht unterstützt: ' . $from);
        }
        $input = fopen($from, 'rb');
        if ($input === false) {
            throw new RuntimeException('Eine Quelldatei konnte nicht geöffnet werden: ' . $from);
        }
        try {
            $output = fopen($to, 'xb');
            if ($output === false) {
                throw new RuntimeException('Eine Sicherungsdatei konnte nicht neu erstellt werden: ' . $to);
            }
            try {
                if (stream_copy_to_stream($input, $output) === false || !fflush($output)) {
                    throw new RuntimeException('Eine Sicherungsdatei konnte nicht vollständig geschrieben werden: ' . $to);
                }
            } finally {
                if (!fclose($output)) {
                    throw new RuntimeException('Eine Sicherungsdatei konnte nicht abgeschlossen werden: ' . $to);
                }
            }
        } finally {
            fclose($input);
        }
    }
}

$marker = null;
$markerCreated = false;
$oldMask = umask(0077);
try {
    $source = realpath($argv[1]);
    $parent = realpath(dirname($argv[2]));
    $name = basename($argv[2]);
    if ($source === false || !is_dir($source) || is_link($argv[1])
        || $parent === false || !is_dir($parent) || is_link(dirname($argv[2]))
        || $name === '' || $name === '.' || $name === '..') {
        throw new InvalidArgumentException('Instanz oder übergeordnetes Sicherungsverzeichnis ist ungültig.');
    }
    $target = $parent . DIRECTORY_SEPARATOR . $name;
    if (backupContainsPath($source, $target) || backupContainsPath($target, $source)
        || file_exists($target) || is_link($target)) {
        throw new InvalidArgumentException('Das neue Sicherungsverzeichnis muss außerhalb der Instanz liegen und darf nicht existieren.');
    }
    backupCheckLayout($source);
    $marker = $target . '.incomplete';
    $markerFile = fopen($marker, 'x');
    if ($markerFile === false) {
        throw new RuntimeException('Die Kennzeichnung für eine unvollständige Sicherung konnte nicht erstellt werden.');
    }
    $markerCreated = true;
    try {
        $message = "Unvollständige Sicherung. Erst nach erfolgreichem Werkzeugabschluss verwenden.\n";
        if (fwrite($markerFile, $message) !== strlen($message) || !fflush($markerFile)) {
            throw new RuntimeException('Die Sicherungskennzeichnung konnte nicht geschrieben werden.');
        }
    } finally {
        if (!fclose($markerFile)) {
            throw new RuntimeException('Die Sicherungskennzeichnung konnte nicht abgeschlossen werden.');
        }
    }
    if (!mkdir($target, 0700)) {
        throw new RuntimeException('Das neue Sicherungsverzeichnis konnte nicht erstellt werden.');
    }
    backupCopyDirectory($source, $target);
    backupCheckLayout($target);
    $counts = ['directories' => 0, 'files' => 0, 'bytes' => 0];
    backupCompareDirectory($source, $target, $counts);
    if (!unlink($marker)) {
        throw new RuntimeException('Die Sicherungskennzeichnung konnte nicht entfernt werden.');
    }
    $marker = null;
    echo json_encode(['status' => 'copied_and_compared', 'counts' => $counts],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Sicherung fehlgeschlagen: ' . $error->getMessage() . "\n");
    if ($markerCreated && $marker !== null && is_file($marker)) {
        fwrite(STDERR, 'Die Sicherung ist unvollständig; Kennzeichnung und gegebenenfalls Zielverzeichnis bleiben bestehen: '
            . $marker . "\n");
    }
    exit(1);
} finally {
    umask($oldMask);
}
