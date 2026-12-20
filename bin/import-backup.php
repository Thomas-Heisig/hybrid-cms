<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/storage.php';
require_once dirname(__DIR__) . '/app/backup.php';

try {
    $path = $argv[1] ?? '';
    $confirmed = in_array('--confirm-empty-target', $argv, true);
    if ($path === '' || $path === '--confirm-empty-target' || !is_file($path) || !is_readable($path)) {
        throw new InvalidArgumentException('Aufruf: php bin/import-backup.php backup.json --confirm-empty-target');
    }
    if (!$confirmed) {
        throw new InvalidArgumentException('Wiederherstellung verweigert: --confirm-empty-target fehlt.');
    }
    $maximum = \HybridCms\Backup\cliImportLimit();
    $size = filesize($path);
    if (!is_int($size) || $size < 1 || $size > $maximum) {
        throw new \HybridCms\Backup\BackupFileException('Backup-Datei ist leer oder zu groß. Große Backups benötigen das Archivprofil und PHP memory_limit=1024M.');
    }
    $raw = file_get_contents($path, false, null, 0, $maximum + 1);
    if (!is_string($raw) || strlen($raw) !== $size) {
        throw new \HybridCms\Backup\BackupFileException('Backup-Datei ist unvollständig oder hat sich beim Lesen geändert.');
    }
    \HybridCms\Backup\assertArchiveJsonSize($raw);
    $backup = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    unset($raw);
    if (!is_array($backup)) {
        throw new \HybridCms\Backup\BackupFileException('Backup ist keine gültige JSON-Struktur.');
    }
    $result = \HybridCms\Backup\importBackup(starterStorage(), $backup, ['target_must_be_empty'=>true]);
    fwrite(STDOUT, 'Backup geprüft und wiederhergestellt: ' .
        $result['counts']['content'] . " Inhalte, " .
        $result['counts']['relations'] . " Beziehungen, " .
        $result['counts']['versions'] . " Fassungen.\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'CMS-06-Import fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
