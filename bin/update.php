<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../app/update.php';

if ($argc === 2 && $argv[1] === '--check') {
    $result = \HybridCms\Update\checkForUpdate();
} elseif ($argc === 2 && $argv[1] === '--plan') {
    $result = \HybridCms\Update\planUpdate();
} elseif ($argc === 3 && $argv[1] === '--apply') {
    $result = \HybridCms\Update\applyPlannedUpdate($argv[2]);
} elseif ($argc === 2 && $argv[1] === '--apply') {
    // Explicit invocation remains compatible with existing operator scripts.
    $result = \HybridCms\Update\applyUpdate();
} elseif ($argc === 3 && $argv[1] === '--rollback') {
    $result = \HybridCms\Update\rollbackUpdate($argv[2]);
} elseif ($argc === 2 && $argv[1] === '--status') {
    try {
        $state = (new \HybridCms\Update\UpdateChecker(dirname(__DIR__)))->patchStatus();
        if (($state['state'] ?? null) === 'package-active') {
            fwrite(STDOUT, "Mehrdatei-Programmkorrektur aktiv; Status und Rücknahme mit php bin/program-package.php --status prüfen.\n");
            exit(0);
        }
        fwrite(STDOUT, $state === null ? "Keine Programmkorrektur ausgewählt.\n" :
            sprintf("Programmkorrektur: %s (%s), Rücknahme-ID: %s\n", $state['commit'], $state['state'], $state['id']));
        exit(0);
    } catch (RuntimeException $problem) {
        fwrite(STDERR, "Update-Fehler: " . $problem->getMessage() . "\n");
        exit(1);
    }
} else {
    fwrite(STDERR, "Aufruf: php bin/update.php --check | --plan | --apply [plan-fingerprint] | --status | --rollback <backup-id>\n");
    exit(1);
}

if ($result['status'] !== 'success') {
    fwrite(STDERR, 'Update-Fehler: ' . $result['error'] . "\n");
    exit(1);
}
if (isset($result['fingerprint'])) {
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    exit(0);
}
if (isset($result['backup_id'])) {
    fwrite(STDOUT, sprintf("%s\nRücknahme-ID: %s\n", $result['summary'], $result['backup_id']));
    exit(0);
}
fwrite(STDOUT, sprintf("Aktuell: %s\nReferenz: %s\nVerfügbar: %s\n%s\n",
    $result['current_commit'], $result['version'], $result['commit'], $result['summary']));
fwrite(STDOUT, $result['available'] ? "Ein neuer Stand ist verfügbar.\n" : "Kein neuer Stand verfügbar.\n");
