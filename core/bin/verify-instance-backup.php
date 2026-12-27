<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

if (count($argv) !== 5 || $argv[3] !== '--confirm-stopped' || $argv[4] !== '--confirm-encrypted-storage') {
    fwrite(STDERR, "Aufruf: php core/bin/verify-instance-backup.php <Instanz-Root> <Sicherungskopie> "
        . "--confirm-stopped --confirm-encrypted-storage\n");
    exit(2);
}

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-backup-compare.php';

try {
    $source = realpath($argv[1]);
    $copy = realpath($argv[2]);
    if ($source === false || $copy === false || is_link($argv[1]) || is_link($argv[2])
        || !is_dir($source) || !is_dir($copy) || backupContainsPath($source, $copy)
        || backupContainsPath($copy, $source)) {
        throw new InvalidArgumentException('Instanz und Sicherung müssen getrennte, vorhandene Verzeichnisse sein.');
    }
    if (file_exists($copy . '.incomplete') || is_link($copy . '.incomplete')) {
        throw new RuntimeException('Die Sicherung ist als unvollständig gekennzeichnet.');
    }
    backupCheckLayout($source);
    backupCheckLayout($copy);
    $counts = ['directories' => 0, 'files' => 0, 'bytes' => 0];
    backupCompareDirectory($source, $copy, $counts);
    echo json_encode(['status' => 'identical', 'counts' => $counts], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Sicherungsvergleich fehlgeschlagen: ' . $error->getMessage() . "\n");
    exit(1);
}
