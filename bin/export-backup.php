<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';
require_once dirname(__DIR__) . '/app/backup.php';

try {
    $backup = \HybridCms\Backup\exportBackup(starter_storage());
    $output = $argv[1] ?? 'php://stdout';
    $json = json_encode($backup, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n";
    if ($output !== 'php://stdout' && file_exists($output)) {
        throw new RuntimeException('Ausgabedatei existiert bereits; sie wird nicht überschrieben.');
    }
    if (!file_put_contents($output, $json, LOCK_EX)) {
        throw new RuntimeException('Backup-Datei konnte nicht geschrieben werden.');
    }
    if ($output !== 'php://stdout') {
        fwrite(STDOUT, "Backup erstellt: {$output}\n");
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'CMS-06-Export fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
