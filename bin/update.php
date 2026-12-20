<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../app/update.php';

if ($argc === 2 && $argv[1] === '--check') {
    $result = \HybridCms\Update\checkForUpdate();
} elseif ($argc === 2 && $argv[1] === '--apply') {
    $result = \HybridCms\Update\applyUpdate([]);
} elseif ($argc === 3 && $argv[1] === '--rollback') {
    $result = \HybridCms\Update\rollbackUpdate($argv[2]);
} else {
    fwrite(STDERR, "Aufruf: php bin/update.php --check | --apply | --rollback <backup-id>\n");
    exit(1);
}

if ($result['status'] !== 'success') {
    fwrite(STDERR, 'Update-Fehler: ' . $result['error'] . "\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Aktuell: %s\nReferenz: %s\nVerfügbar: %s\n%s\n",
    $result['current_commit'], $result['version'], $result['commit'], $result['summary']));
fwrite(STDOUT, $result['available'] ? "Ein neuer Stand ist verfügbar.\n" : "Kein neuer Stand verfügbar.\n");
