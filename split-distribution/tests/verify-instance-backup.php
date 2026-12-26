<?php
declare(strict_types=1);

$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-backup-check-' . bin2hex(random_bytes(8));
$source = $fixture . DIRECTORY_SEPARATOR . 'instance';
$copy = $fixture . DIRECTORY_SEPARATOR . 'backup';
$script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
    . DIRECTORY_SEPARATOR . 'verify-instance-backup.php';
$create = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
    . DIRECTORY_SEPARATOR . 'create-instance-backup.php';
$hardlinksTested = false;
$symlinksTested = false;

function backupTestExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function backupTestCommand(string $script, array $arguments): array
{
    $process = proc_open([PHP_BINARY, $script, ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Das Sicherungswerkzeug konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

function backupTestRemove(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        backupTestRemove($entry->getPathname());
    }
    rmdir($path);
}

try {
    foreach ([$source, $copy] as $root) {
        foreach (['public', 'core', 'content-data', 'private/config', 'private/state', 'private/state/empty'] as $directory) {
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory);
            backupTestExpect(mkdir($path, 0700, true), 'Testverzeichnis konnte nicht erstellt werden.');
        }
        file_put_contents($root . DIRECTORY_SEPARATOR . 'release-manifest.json', '{}');
        file_put_contents($root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . 'content.sqlite', 'alpha');
        file_put_contents($root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . 'content.sqlite-wal', 'wal');
        file_put_contents($root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'config'
            . DIRECTORY_SEPARATOR . '.secret', 'test');
    }
    $args = [$source, $copy, '--confirm-stopped', '--confirm-encrypted-storage'];
    [$code, $stdout, $stderr] = backupTestCommand($script, $args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    backupTestExpect($code === 0 && $result['status'] === 'identical'
        && $result['counts'] === ['directories' => 8, 'files' => 4, 'bytes' => 14],
        'Identische Instanzen wurden nicht korrekt verglichen: ' . $stderr);
    $copyMarker = $copy . '.incomplete';
    file_put_contents($copyMarker, 'unvollständig');
    [$code, $stdout, $stderr] = backupTestCommand($script, $args);
    backupTestExpect($code !== 0 && $stdout === '' && str_contains($stderr, 'unvollständig'),
        'Eine als unvollständig gekennzeichnete Sicherung wurde beim Vergleich akzeptiert.');
    unlink($copyMarker);
    [$code] = backupTestCommand($script, [$source, $copy]);
    backupTestExpect($code === 2, 'Fehlende Bestätigung wurde akzeptiert.');
    [$code] = backupTestCommand($script, [$source, $source, '--confirm-stopped', '--confirm-encrypted-storage']);
    backupTestExpect($code !== 0, 'Dieselbe Instanz wurde als Sicherung akzeptiert.');
    [$code] = backupTestCommand($script, [$source, $source . DIRECTORY_SEPARATOR . 'private',
        '--confirm-stopped', '--confirm-encrypted-storage']);
    backupTestExpect($code !== 0, 'Ein verschachteltes Sicherungsziel wurde akzeptiert.');

    $new = $fixture . DIRECTORY_SEPARATOR . 'new backup';
    [$code] = backupTestCommand($create, [$source, $new]);
    backupTestExpect($code === 2 && !file_exists($new), 'Ohne Bestätigungen wurde eine Sicherung erstellt.');
    [$code] = backupTestCommand($create, [$source, $new, '--confirm-stopped', '--confirm-encrypted-storage']);
    backupTestExpect($code === 2 && !file_exists($new), 'Ohne Bestätigung des privaten Ziels wurde eine Sicherung erstellt.');
    $createFlags = ['--confirm-stopped', '--confirm-encrypted-storage', '--confirm-private-target'];
    [$code] = backupTestCommand($create, [$source, $source . DIRECTORY_SEPARATOR . 'nested-backup', ...$createFlags]);
    backupTestExpect($code !== 0 && !file_exists($source . DIRECTORY_SEPARATOR . 'nested-backup'),
        'Eine Sicherung wurde innerhalb der Instanz erstellt.');
    [$code] = backupTestCommand($create, [$source, $copy, ...$createFlags]);
    backupTestExpect($code !== 0 && file_get_contents($copy . DIRECTORY_SEPARATOR . 'release-manifest.json') === '{}',
        'Ein vorhandenes Sicherungsziel wurde überschrieben.');
    $marker = $new . '.incomplete';
    file_put_contents($marker, 'vorhanden');
    [$code] = backupTestCommand($create, [$source, $new, ...$createFlags]);
    backupTestExpect($code !== 0 && !file_exists($new) && file_get_contents($marker) === 'vorhanden',
        'Eine vorhandene Sicherungskennzeichnung wurde überschrieben.');
    unlink($marker);
    [$code, $stdout, $stderr] = backupTestCommand($create, [$source, $new, ...$createFlags]);
    backupTestExpect($code === 0, 'Die Sicherungserstellung ist fehlgeschlagen: ' . $stderr);
    $created = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    backupTestExpect($code === 0 && $created === [
        'status' => 'copied_and_compared', 'counts' => ['directories' => 8, 'files' => 4, 'bytes' => 14],
    ] && !file_exists($marker), 'Die neue Sicherung wurde nicht vollständig erstellt und verglichen: ' . $stderr);
    [$code] = backupTestCommand($script, [$source, $new, '--confirm-stopped', '--confirm-encrypted-storage']);
    backupTestExpect($code === 0, 'Die erstellte Sicherung besteht den unabhängigen Vergleich nicht.');
    [$code] = backupTestCommand($create, [$source, $new, ...$createFlags]);
    backupTestExpect($code !== 0, 'Die erstellte Sicherung konnte überschrieben werden.');
    file_put_contents($source . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'after-backup', 'new');
    backupTestExpect(!file_exists($new . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'after-backup'),
        'Die Sicherung ist keine unabhängige Kopie.');
    unlink($source . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'after-backup');

    $database = $copy . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state' . DIRECTORY_SEPARATOR . 'content.sqlite';
    file_put_contents($database, 'bravo');
    [$code] = backupTestCommand($script, $args);
    backupTestExpect($code !== 0, 'Ein abweichender Inhalt mit gleicher Größe wurde akzeptiert.');
    file_put_contents($database, 'alpha');
    $wal = $copy . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state' . DIRECTORY_SEPARATOR . 'content.sqlite-wal';
    unlink($wal);
    [$code] = backupTestCommand($script, $args);
    backupTestExpect($code !== 0, 'Eine fehlende WAL-Datei wurde akzeptiert.');
    file_put_contents($wal, 'wal');
    $extra = $copy . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'extra';
    file_put_contents($extra, 'extra');
    [$code] = backupTestCommand($script, $args);
    backupTestExpect($code !== 0, 'Eine zusätzliche Datei wurde akzeptiert.');
    unlink($extra);
    rmdir($copy . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state' . DIRECTORY_SEPARATOR . 'empty');
    [$code] = backupTestCommand($script, $args);
    backupTestExpect($code !== 0, 'Ein fehlendes leeres Verzeichnis wurde akzeptiert.');
    mkdir($copy . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state' . DIRECTORY_SEPARATOR . 'empty');
    unlink($database);
    $original = $source . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state' . DIRECTORY_SEPARATOR . 'content.sqlite';
    if (@link($original, $database)) {
        $hardlinksTested = true;
        [$code] = backupTestCommand($script, $args);
        backupTestExpect($code !== 0, 'Ein Hardlink auf die Quelldatei wurde als unabhängige Kopie akzeptiert.');
        unlink($database);
    }
    file_put_contents($database, 'alpha');
    $sourceLink = $source . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'link';
    $link = $copy . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'link';
    file_put_contents($sourceLink, 'alpha');
    if (@symlink($original, $link)) {
        $symlinksTested = true;
        [$code] = backupTestCommand($script, $args);
        backupTestExpect($code !== 0, 'Eine symbolische Verknüpfung wurde akzeptiert.');
        unlink($link);
    }
    unlink($sourceLink);
    if (@symlink($original, $sourceLink)) {
        $incomplete = $fixture . DIRECTORY_SEPARATOR . 'failed-backup';
        [$code] = backupTestCommand($create, [$source, $incomplete, ...$createFlags]);
        backupTestExpect($code !== 0 && is_dir($incomplete) && is_file($incomplete . '.incomplete'),
            'Eine abgebrochene Sicherung wurde nicht als unvollständig markiert.');
        unlink($sourceLink);
    }
    [$code] = backupTestCommand($script, $args);
    backupTestExpect($code === 0, 'Wiederhergestellte identische Testkopie wurde abgelehnt.');
    fwrite(STDOUT, "Sicherungsvergleichstests bestanden. Hardlink: "
        . ($hardlinksTested ? 'geprüft' : 'nicht verfügbar') . ', Symlink: '
        . ($symlinksTested ? 'geprüft' : 'nicht verfügbar') . ".\n");
} finally {
    if (is_dir($fixture)) {
        backupTestRemove($fixture);
    }
}
