<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/update.php';

use HybridCms\Update\UpdateChecker;
use const HybridCms\Update\REPOSITORY_URL;

function assertUpdate(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException($message);
    }
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-update-test-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700) || !mkdir($root . DIRECTORY_SEPARATOR . 'var', 0700)) {
    throw new RuntimeException('Die isolierte Testinstallation konnte nicht angelegt werden.');
}
$root = realpath($root);
$private = $root . DIRECTORY_SEPARATOR . 'var';
$configPath = $private . DIRECTORY_SEPARATOR . 'update.json';
$logPath = $private . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'update.log';

try {
    $current = str_repeat('a', 40);
    $next = str_repeat('b', 40);
    $calls = [];
    $git = static function (array $arguments, bool $remote) use (&$calls, $current, $next): string {
        $calls[] = [$arguments, $remote];
        return $remote ? $next . "\trefs/heads/main\n" : $current . "\n";
    };
    $checker = new UpdateChecker($root, $git);
    $config = ['repository_url'=>REPOSITORY_URL, 'ref_type'=>'branch', 'ref_name'=>'main'];
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    $result = $checker->check();
    assertUpdate($result['status'] === 'success' && $result['available'] && $result['commit'] === $next,
        'Update-Prüfung erkennt den verfügbaren Commit nicht.');
    assertUpdate($calls[1] === [['ls-remote', '--exit-code', REPOSITORY_URL, 'refs/heads/main', 'refs/heads/main^{}'], true],
        'Die Prüfung muss ausschließlich die konfigurierte Quelle und Referenz abfragen.');

    $calls = [];
    $config['repository_url'] = 'https://name:SECRET@example.invalid/repository.git';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    $result = $checker->check();
    assertUpdate($result['status'] === 'failed' && $calls === [], 'Fremde Repository-Adresse wurde nicht abgelehnt.');

    $config['repository_url'] = REPOSITORY_URL;
    $config['ref_name'] = '../other';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    assertUpdate($checker->check()['status'] === 'failed' && $calls === [], 'Ungültige Referenz wurde nicht abgelehnt.');

    $config['ref_name'] = 'main';
    $config['auto_check'] = null;
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    assertUpdate($checker->check()['status'] === 'failed', 'Ungültiges auto_check wurde angenommen.');

    unset($config['auto_check']);
    $config['ref_type'] = 'tag';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    assertUpdate($checker->check()['status'] === 'failed', 'Nicht implementierte Tag-Prüfung darf keinen Erfolg melden.');
    assertUpdate($checker->unavailable('apply')['status'] === 'failed', 'Nicht implementiertes Update darf keinen Erfolg melden.');
    assertUpdate($checker->unavailable('rollback')['status'] === 'failed', 'Nicht implementierter Rollback darf keinen Erfolg melden.');

    $log = file_get_contents($logPath);
    assertUpdate(is_string($log) && str_contains($log, '"operation":"check"')
        && str_contains($log, '"operation":"apply"') && str_contains($log, '"operation":"rollback"')
        && !str_contains($log, 'SECRET') && !str_contains($log, 'name:'),
        'Update-Log muss Ergebnisse ohne Zugangsdaten enthalten.');
    echo "Update-Prüfung passed\n";
} finally {
    if (is_file($logPath)) { unlink($logPath); }
    if (is_dir(dirname($logPath))) { rmdir(dirname($logPath)); }
    if (is_file($configPath)) { unlink($configPath); }
    rmdir($private);
    rmdir($root);
}
