<?php
declare(strict_types=1);

namespace HybridCms\UpdateCli;

use HybridCms\Update\UpdateChecker;

function report(array $result): int
{
    if ($result['status'] !== 'success') {
        fwrite(STDERR, 'Update-Fehler: ' . $result['error'] . "\n");
        return 1;
    }
    if (isset($result['fingerprint'])) {
        fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        return 0;
    }
    if (isset($result['backup_id'])) {
        fwrite(STDOUT, sprintf("%s\nRücknahme-ID: %s\n", $result['summary'], $result['backup_id']));
        return 0;
    }
    fwrite(STDOUT, sprintf("Aktuell: %s\nReferenz: %s\nVerfügbar: %s\n%s\n",
        $result['current_commit'], $result['version'], $result['commit'], $result['summary']));
    fwrite(STDOUT, $result['available'] ? "Ein neuer Stand ist verfügbar.\n" : "Kein neuer Stand verfügbar.\n");
    return 0;
}

function status(): int
{
    try {
        $state = (new UpdateChecker(dirname(__DIR__)))->patchStatus();
        if (($state['state'] ?? null) === 'package-active') {
            fwrite(STDOUT, "Mehrdatei-Programmkorrektur aktiv; Status und Rücknahme mit php bin/program-package.php --status prüfen.\n");
            return 0;
        }
        fwrite(STDOUT, $state === null ? "Keine Programmkorrektur ausgewählt.\n" :
            sprintf("Programmkorrektur: %s (%s), Rücknahme-ID: %s\n", $state['commit'], $state['state'], $state['id']));
        return 0;
    } catch (\RuntimeException $problem) {
        fwrite(STDERR, 'Update-Fehler: ' . $problem->getMessage() . "\n");
        return 1;
    }
}

// These handlers use only the already verified, fixed upstream implementation.
return [
    'help' => "Aufruf: php bin/update.php --check | --plan | --apply [plan-fingerprint] | --status | --rollback <backup-id>\n",
    'commands' => [
        '--check' => static function (): int {
            require_once __DIR__ . '/update.php';
            return report(\HybridCms\Update\checkForUpdate());
        },
        '--plan' => static function (): int {
            require_once __DIR__ . '/update.php';
            return report(\HybridCms\Update\planUpdate());
        },
        '--apply' => static function (array $operands): int {
            require_once __DIR__ . '/update.php';
            // Explicit invocation remains compatible with existing operator scripts.
            return report($operands === [] ? \HybridCms\Update\applyUpdate() : \HybridCms\Update\applyPlannedUpdate($operands[0]));
        },
        '--status' => static function (): int {
            require_once __DIR__ . '/update.php';
            return status();
        },
        '--rollback' => static function (array $operands): int {
            require_once __DIR__ . '/update.php';
            return report(\HybridCms\Update\rollbackUpdate($operands[0]));
        },
    ],
];
