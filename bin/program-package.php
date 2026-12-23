<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../app/update.php';

use HybridCms\Update\UpdateChecker;

$checker = new UpdateChecker(dirname(__DIR__));
try {
    if ($argc === 2 && $argv[1] === '--plan') {
        $result = $checker->planPackage();
    } elseif ($argc === 4 && $argv[1] === '--apply' && $argv[3] === '--maintenance-confirmed') {
        $result = $checker->applyPackage($argv[2]);
    } elseif ($argc === 4 && $argv[1] === '--rollback' && $argv[3] === '--maintenance-confirmed') {
        $result = $checker->rollbackPackage($argv[2]);
    } elseif ($argc === 2 && $argv[1] === '--status') {
        $result = ['status'=>'success', 'package'=>$checker->packageStatus()];
    } else {
        $result = ['status'=>'failed', 'error'=>'Aufruf: --plan | --status | --apply PLAN --maintenance-confirmed | --rollback ID --maintenance-confirmed'];
    }
} catch (RuntimeException $error) {
    $result = ['status'=>'failed', 'error'=>$error->getMessage()];
} catch (Throwable) {
    $result = ['status'=>'failed', 'error'=>'Paketstatus konnte nicht sicher ermittelt werden.'];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
exit(($result['status'] ?? '') === 'success' ? 0 : 1);
