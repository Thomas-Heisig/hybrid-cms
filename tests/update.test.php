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

function updateCli(string $root, array $arguments): array
{
    $process = proc_open(array_merge([PHP_BINARY, $root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'update.php'], $arguments),
        [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) { throw new RuntimeException('CLI-Fixture konnte nicht gestartet werden.'); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-update-test-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700) || !mkdir($root . DIRECTORY_SEPARATOR . 'var', 0700)) {
    throw new RuntimeException('Die isolierte Testinstallation konnte nicht angelegt werden.');
}
$root = realpath($root);
$private = $root . DIRECTORY_SEPARATOR . 'var';
$configPath = $private . DIRECTORY_SEPARATOR . 'update.json';
$logPath = $private . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'update.log';
$app = $root . DIRECTORY_SEPARATOR . 'app';
$bin = $root . DIRECTORY_SEPARATOR . 'bin';

try {
    if (!mkdir($app, 0700) || !mkdir($bin, 0700)
        || !copy(__DIR__ . '/../app/update.php', $app . DIRECTORY_SEPARATOR . 'update.php')
        || !copy(__DIR__ . '/../bin/update.php', $bin . DIRECTORY_SEPARATOR . 'update.php')) {
        throw new RuntimeException('CLI-Fixture konnte nicht vorbereitet werden.');
    }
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
    [$status, , $error] = updateCli($root, ['--check']);
    assertUpdate($status === 1 && str_contains($error, 'nicht erlaubt') && !str_contains($error, 'SECRET'),
        'CLI muss fremde Quelle ohne Offenlegung ablehnen.');
    [$status, , $error] = updateCli($root, ['--apply']);
    assertUpdate($status === 1 && str_contains($error, 'nicht implementiert'), 'CLI darf Update nicht als Erfolg melden.');
    [$status, , $error] = updateCli($root, ['--rollback', 'test']);
    assertUpdate($status === 1 && str_contains($error, 'nicht implementiert'), 'CLI darf Rollback nicht als Erfolg melden.');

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
    $config['ref_name'] = 'v1';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    $tagCalls = [];
    $tagGit = static function (array $arguments, bool $remote) use (&$tagCalls, $current, $next): string {
        $tagCalls[] = [$arguments, $remote];
        if ($arguments[0] === 'ls-remote') {
            return str_repeat('c', 40) . "\trefs/tags/v1\n" . $next . "\trefs/tags/v1^{}\n";
        }
        if ($arguments[0] === 'rev-parse') { return $current . "\n"; }
        if (in_array('FETCH_HEAD^{commit}', $arguments, true)) { return $next . "\n"; }
        return '';
    };
    $tagChecker = new UpdateChecker($root, $tagGit);
    $tagResult = $tagChecker->check();
    assertUpdate($tagResult['status'] === 'success' && $tagResult['commit'] === $next,
        'Annotierter Tag muss auf den tatsächlichen Commit geprüft werden.');
    $fetchCalls = array_values(array_filter($tagCalls, static fn(array $call): bool => in_array('fetch', $call[0], true)));
    assertUpdate(count($fetchCalls) === 1 && in_array(REPOSITORY_URL, $fetchCalls[0][0], true)
        && end($fetchCalls[0][0]) === 'refs/tags/v1', 'Nur der konfigurierte Tag darf geladen werden.');
    $config['ref_type'] = 'release';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    assertUpdate($tagChecker->check()['status'] === 'success', 'Ein Release muss den konfigurierten Tag prüfen.');
    $mismatch = new UpdateChecker($root, static function (array $arguments, bool $remote) use ($tagGit): string {
        return in_array('FETCH_HEAD^{commit}', $arguments, true)
            ? str_repeat('d', 40) . "\n" : $tagGit($arguments, $remote);
    });
    assertUpdate($mismatch->check()['status'] === 'failed', 'Ein während der Prüfung geänderter Tag muss abgelehnt werden.');
    assertUpdate($checker->unavailable('apply')['status'] === 'failed', 'Nicht implementiertes Update darf keinen Erfolg melden.');
    assertUpdate($checker->unavailable('rollback')['status'] === 'failed', 'Nicht implementierter Rollback darf keinen Erfolg melden.');

    $log = file_get_contents($logPath);
    assertUpdate(is_string($log) && str_contains($log, '"operation":"check"')
        && str_contains($log, '"operation":"apply"') && str_contains($log, '"operation":"rollback"')
        && !str_contains($log, 'SECRET') && !str_contains($log, 'name:'),
        'Update-Log muss Ergebnisse ohne Zugangsdaten enthalten.');
    assertUpdate(count($checker->recentLog()) > 0 && count($checker->recentLog()) <= 10,
        'Die Redaktion muss die letzten Log-Einträge begrenzt anzeigen können.');
    echo "Update-Prüfung passed\n";
} finally {
    if (is_file($logPath)) { unlink($logPath); }
    if (is_dir(dirname($logPath))) { rmdir(dirname($logPath)); }
    if (is_file($configPath)) { unlink($configPath); }
    if (is_file($app . DIRECTORY_SEPARATOR . 'update.php')) { unlink($app . DIRECTORY_SEPARATOR . 'update.php'); }
    if (is_file($bin . DIRECTORY_SEPARATOR . 'update.php')) { unlink($bin . DIRECTORY_SEPARATOR . 'update.php'); }
    if (is_dir($app)) { rmdir($app); }
    if (is_dir($bin)) { rmdir($bin); }
    rmdir($private);
    rmdir($root);
}
