<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';
require_once dirname(__DIR__) . '/app/backup.php';

try {
    $backup = \HybridCms\Backup\exportBackup(starterStorage());
    $output = $argv[1] ?? null;
    $json = json_encode($backup, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n";
    if ($output === null || $output === 'php://stdout') {
        writeBackupBytes(STDOUT, $json);
    } else {
        $mask = umask(0077);
        try {
            $file = fopen($output, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new \HybridCms\Backup\BackupFileException('Backup-Datei nicht neu anlegbar; vorhandene Dateien werden nicht überschrieben.');
        }
        $complete = false;
        try {
            writeBackupBytes($file, $json);
            $complete = fflush($file) && fsync($file);
            if (!$complete) {
                throw new \HybridCms\Backup\BackupFileException('Backup-Datei konnte nicht synchronisiert werden.');
            }
        } finally {
            fclose($file);
            if (!$complete) {
                unlink($output);
            }
        }
        fwrite(STDOUT, "Backup erstellt: {$output}\n");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'CMS-06-Export fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}

/** @param resource $output */
function writeBackupBytes($output, string $json): void
{
    $length = strlen($json);
    for ($offset = 0; $offset < $length; $offset += $written) {
        $written = fwrite($output, substr($json, $offset, 65536));
        if (!$written) {
            throw new \HybridCms\Backup\BackupFileException('Backup-Datei konnte nicht vollständig geschrieben werden.');
        }
    }
}
