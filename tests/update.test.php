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

function updateCli(string $root, array $arguments, array $phpOptions = []): array
{
    $process = proc_open(array_merge([PHP_BINARY], $phpOptions,
        [$root . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'update.php'], $arguments),
        [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['pipe', 'w']], $pipes, $root);
    if (!is_resource($process)) { throw new RuntimeException('CLI-Fixture konnte nicht gestartet werden.'); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

function fixtureGit(string $root, array $arguments): string
{
    $env = [];
    foreach (['PATH', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP'] as $name) {
        $value = getenv($name);
        if (is_string($value)) { $env[$name] = $value; }
    }
    $env += ['GIT_CONFIG_NOSYSTEM'=>'1', 'GIT_CONFIG_GLOBAL'=>PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null',
        'GIT_TERMINAL_PROMPT'=>'0'];
    $process = proc_open(array_merge(['git', '-c', 'protocol.file.allow=always'], $arguments),
        [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['pipe', 'w']], $pipes, $root, $env);
    if (!is_resource($process)) { throw new RuntimeException('Fixture-Git konnte nicht gestartet werden.'); }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) { throw new RuntimeException('Fixture-Git fehlgeschlagen: ' . $stderr); }
    return $stdout;
}

function removeFixtureDirectory(string $path): void
{
    if (!is_dir($path)) { return; }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            if (!rmdir($file->getPathname())) { throw new RuntimeException('Fixture-Verzeichnis nicht entfernbar.'); }
        } else {
            if (!$file->isLink() && $file->isFile() && !chmod($file->getPathname(), 0600)) {
                throw new RuntimeException('Fixture-Datei nicht entfernbar.');
            }
            if (!unlink($file->getPathname())) { throw new RuntimeException('Fixture-Datei nicht entfernbar.'); }
        }
    }
    if (!rmdir($path)) { throw new RuntimeException('Fixture-Verzeichnis nicht entfernbar.'); }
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
$source = $root . DIRECTORY_SEPARATOR . 'fixture-source';

try {
    if (!mkdir($app, 0700) || !mkdir($bin, 0700)
        || !copy(__DIR__ . '/../app/update.php', $app . DIRECTORY_SEPARATOR . 'update.php')
        || !copy(__DIR__ . '/../app/update-cli.php', $app . DIRECTORY_SEPARATOR . 'update-cli.php')
        || !copy(__DIR__ . '/../app/atomic-core-patch.php', $app . DIRECTORY_SEPARATOR . 'atomic-core-patch.php')
        || !copy(__DIR__ . '/../bin/update.php', $bin . DIRECTORY_SEPARATOR . 'update.php')) {
        throw new RuntimeException('CLI-Fixture konnte nicht vorbereitet werden.');
    }
    $current = str_repeat('a', 40);
    $next = str_repeat('b', 40);
    $pinnedCalls = [];
    $pinnedGit = static function (array $arguments, bool $remote) use (&$pinnedCalls, $next): string {
        $pinnedCalls[] = [$arguments, $remote];
        assertUpdate($remote && $arguments === ['ls-remote', '--exit-code', REPOSITORY_URL, 'refs/heads/main', 'refs/heads/main^{}'],
            'Ein gepinnter Kernstand darf nur den festgelegten Remote-Branch lesen.');
        // Unrelated refs must not displace the exact main branch.
        return $next . "\trefs/heads/main\n" . str_repeat('c', 40) . "\trefs/heads/another\n";
    };
    $pinned = new UpdateChecker($root, $pinnedGit);
    assertUpdate(!file_exists($configPath) && !file_exists($root . DIRECTORY_SEPARATOR . '.git'),
        'Die gepinnte Prüfung wird ohne Update-Konfiguration und Git-Checkout getestet.');
    $oldBaseline = $pinned->checkPinnedUpstream($current);
    assertUpdate($oldBaseline['status'] === 'success' && $oldBaseline['available'] === true
        && $oldBaseline['current_commit'] === $current && $oldBaseline['commit'] === $next
        && $oldBaseline['version'] === 'main' && count($pinnedCalls) === 1,
        'Exakte Remote-Referenz und gepinnter Ausgangsstand wurden nicht verglichen.');
    $currentBaseline = $pinned->checkPinnedUpstream($next);
    assertUpdate($currentBaseline['status'] === 'success' && $currentBaseline['available'] === false
        && $currentBaseline['current_commit'] === $next && count($pinnedCalls) === 2,
        'Ein tatsächlich gleicher Stand darf kein Update melden.');
    $longBaseline = str_repeat('a', 64);
    assertUpdate(($pinned->checkPinnedUpstream($longBaseline)['current_commit'] ?? null) === $longBaseline,
        'Eine 64-stellige kleingeschriebene Hex-Kennung muss zulässig sein.');
    $beforeInvalid = count($pinnedCalls);
    foreach (['', str_repeat('a', 39), str_repeat('a', 65), str_repeat('A', 40), $current . "\n",
              'invalid-baseline-secret-marker'] as $invalidBaseline) {
        $failure = $pinned->checkPinnedUpstream($invalidBaseline);
        assertUpdate($failure['status'] === 'failed' && count($pinnedCalls) === $beforeInvalid,
            'Ungültige Kennungen dürfen keine Git-Prozesse starten.');
    }
    $pinnedLog = implode("\n", $pinned->recentLog());
    assertUpdate(str_contains($pinnedLog, '"status":"success"') && str_contains($pinnedLog, '"status":"failed"')
        && !str_contains($pinnedLog, 'invalid-baseline-secret-marker'),
        'Die gepinnte Prüfung muss Ergebnisse protokollieren, ohne ungültige Eingaben zu speichern.');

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
    [$status, , $error] = updateCli($root, ['--check'], ['-d', 'disable_functions=proc_open']);
    assertUpdate($status === 1 && str_contains($error, 'Git-Prozesse'),
        'Deaktivierte Prozessfunktionen müssen einen klaren Fehler liefern.');
    $networkError = new UpdateChecker($root, static function (array $arguments, bool $remote) use ($current): string {
        if ($remote) { throw new RuntimeException('Die Repository-Abfrage ist fehlgeschlagen.'); }
        return $current . "\n";
    });
    assertUpdate($networkError->check()['status'] === 'failed', 'Netzwerkfehler dürfen nicht verschwiegen werden.');

    $calls = [];
    $config['repository_url'] = 'https://name:SECRET@example.invalid/repository.git';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    $result = $checker->check();
    assertUpdate($result['status'] === 'failed' && $calls === [], 'Fremde Repository-Adresse wurde nicht abgelehnt.');
    [$status, , $error] = updateCli($root, ['--check']);
    assertUpdate($status === 1 && str_contains($error, 'nicht erlaubt') && !str_contains($error, 'SECRET'),
        'CLI muss fremde Quelle ohne Offenlegung ablehnen.');
    [$status, , $error] = updateCli($root, ['--apply']);
    assertUpdate($status === 1 && !str_contains($error, 'SECRET'), 'CLI darf Update nicht als Erfolg melden.');
    [$status, , $error] = updateCli($root, ['--rollback', 'test']);
    assertUpdate($status === 1 && !str_contains($error, 'SECRET'), 'CLI darf Rollback nicht als Erfolg melden.');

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

    fixtureGit($root, ['init', '-q', $root]);
    fixtureGit($root, ['-C', $root, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'commit', '-q', '--allow-empty', '-m', 'local']);
    fixtureGit($root, ['init', '-q', $source]);
    fixtureGit($root, ['-C', $source, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'commit', '-q', '--allow-empty', '-m', 'remote']);
    fixtureGit($root, ['-C', $source, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'tag', '-a', 'v1', '-m', 'fixture']);
    $fixtureTransport = static function (array $arguments, bool $remote) use ($root, $source): string {
        foreach ($arguments as &$argument) {
            if ($argument === REPOSITORY_URL) { $argument = $source; }
        }
        unset($argument);
        return fixtureGit($root, $arguments);
    };
    $realGitChecker = new UpdateChecker($root, $fixtureTransport);
    $expectedCommit = trim(fixtureGit($root, ['-C', $source, 'rev-parse', 'HEAD']));
    $result = $realGitChecker->check();
    assertUpdate($result['status'] === 'success' && $result['commit'] === $expectedCommit,
        'Annotierter Tag konnte mit echtem Git nicht aufgelöst werden.');
    $tree = trim(fixtureGit($root, ['-C', $source, 'rev-parse', 'HEAD^{tree}']));
    fixtureGit($root, ['-C', $source, 'tag', 'not-a-commit', $tree]);
    $config['ref_name'] = 'not-a-commit';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
    assertUpdate($realGitChecker->check()['status'] === 'failed', 'Ein Tag auf ein Nicht-Commit muss abgelehnt werden.');


    $log = file_get_contents($logPath);
    assertUpdate(is_string($log) && str_contains($log, '"operation":"check"')
        && str_contains($log, '"operation":"apply"') && str_contains($log, '"operation":"rollback"')
        && !str_contains($log, 'SECRET') && !str_contains($log, 'name:'),
        'Update-Log muss Ergebnisse ohne Zugangsdaten enthalten.');
    assertUpdate(count($checker->recentLog()) > 0 && count($checker->recentLog()) <= 10,
        'Die Redaktion muss die letzten Log-Einträge begrenzt anzeigen können.');

    if (DIRECTORY_SEPARATOR === '/') {
        $patchRoot = $root . '/verified-installation';
        mkdir($patchRoot . '/var', 0700, true);
        mkdir($source . '/app');
        mkdir($source . '/config');
        $original = "<?php\nfunction fixtureVersion(): int { return 1; }\n";
        $updated = "<?php\nfunction fixtureVersion(): int { return 2; }\n";
        file_put_contents($source . '/app/format.php', $original);
        file_put_contents($source . '/config/test.txt', 'local-config-baseline');
        $commit = static function (string $message) use ($root, $source): string {
            fixtureGit($root, ['-C', $source, 'add', '.']);
            fixtureGit($root, ['-C', $source, '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
                'commit', '-q', '-m', $message]);
            return trim(fixtureGit($root, ['-C', $source, 'rev-parse', 'HEAD']));
        };
        $base = $commit('compatible baseline');
        fixtureGit($root, ['-C', $patchRoot, 'init', '-q']);
        fixtureGit($root, ['-C', $patchRoot, 'fetch', '-q', $source, $base]);
        fixtureGit($root, ['-C', $patchRoot, 'reset', '-q', '--hard', 'FETCH_HEAD']);
        chmod($patchRoot . '/app/format.php', 0640);
        $storage = $patchRoot . '/var/storage.json';
        $privateData = $patchRoot . '/var/content.json';
        $credentials = $patchRoot . '/var/credentials.private';
        file_put_contents($storage, '{"schema":1,"installation":"aaaaaaaabbbbbbbbccccccccdddddddd","driver":"json"}');
        file_put_contents($privateData, 'untouched-site-content');
        file_put_contents($credentials, 'private-untouched-credential');
        file_put_contents($source . '/core-update.json', json_encode([
            'format'=>'hybrid-cms-core-file-v1', 'base'=>$base, 'path'=>'app/format.php',
            'backends'=>['json'], 'data_migration'=>false, 'config_change'=>false,
        ], JSON_THROW_ON_ERROR));
        file_put_contents($source . '/app/format.php', $updated);
        $candidate = $commit('approved isolated program patch');
        $branch = trim(fixtureGit($root, ['-C', $source, 'branch', '--show-current']));
        $programConfig = [
            'repository_url'=>REPOSITORY_URL, 'ref_type'=>'branch', 'ref_name'=>$branch,
            'approved_commit'=>$candidate,
        ];
        $updateJson = $patchRoot . '/var/update.json';
        file_put_contents($updateJson, json_encode($programConfig, JSON_THROW_ON_ERROR));
        $patchTransport = static function (array $arguments, bool $remote) use ($patchRoot, $source): string {
            foreach ($arguments as &$argument) {
                if ($argument === REPOSITORY_URL) { $argument = $source; }
            }
            unset($argument);
            return fixtureGit($patchRoot, $arguments);
        };
        $runner = new UpdateChecker($patchRoot, $patchTransport);
        assertUpdate($runner->check()['commit'] === $candidate, 'Ausgewählte offizielle Referenz muss gefunden werden.');
        $oldConfig = file_get_contents($updateJson);
        $plan = $runner->plan();
        assertUpdate($plan['status'] === 'success' && $plan['commit'] === $candidate
            && $plan['before'] === hash('sha256', $original) && $plan['after'] === hash('sha256', $updated)
            && $plan['driver'] === 'json' && $plan['path'] === 'app/format.php'
            && !file_exists($patchRoot . '/var/core-patch-rollback.json')
            && file_get_contents($patchRoot . '/app/format.php') === $original,
            'Nur-Prüfen muss den exakten Plan liefern ohne einen Austausch oder eine Rücknahmesicherung.');
        assertUpdate(!str_contains(json_encode($plan, JSON_THROW_ON_ERROR), 'private-untouched-credential')
            && !str_contains(json_encode($plan, JSON_THROW_ON_ERROR), 'aaaaaaaabbbbbbbbccccccccdddddddd'),
            'Plan darf Zugangsdaten und Installationskennung nicht ausgeben.');
        assertUpdate($runner->apply(str_repeat('0',64))['status'] === 'failed'
            && file_get_contents($patchRoot . '/app/format.php') === $original
            && !file_exists($patchRoot . '/var/core-patch-rollback.json'),
            'Abweichender Plan darf keine Programmdatei ändern oder Sicherung anlegen.');
        $storageBefore = file_get_contents($storage);
        file_put_contents($storage, str_replace('aaaaaaaabbbbbbbbccccccccdddddddd', str_repeat('1', 32), $storageBefore));
        assertUpdate($runner->apply($plan['fingerprint'])['status'] === 'failed'
            && file_get_contents($patchRoot . '/app/format.php') === $original,
            'Plan einer anderen Installation muss abgelehnt werden.');
        file_put_contents($storage, $storageBefore);
        assertUpdate($runner->plan()['fingerprint'] === $plan['fingerprint'], 'Unveränderter Plan muss reproduzierbar sein.');
        $applied = $runner->apply($plan['fingerprint']);
        assertUpdate($applied['status'] === 'success' && file_get_contents($patchRoot . '/app/format.php') === $updated,
            'Freigegebener echter Git-Patch muss installiert werden: ' . ($applied['error'] ?? ''));
        assertUpdate($runner->patchStatus()['state'] === 'patched' && (fileperms($patchRoot . '/app/format.php') & 0777) === 0640,
            'Programmstand und Modus müssen erhalten beziehungsweise genau gemeldet werden.');
        assertUpdate($runner->apply()['status'] === 'failed', 'Eine aktive Korrektur darf nicht erneut installiert werden.');
        assertUpdate($runner->rollback(str_repeat('1', 32))['status'] === 'failed', 'Falsche Rücknahme-ID muss abgelehnt werden.');
        $localProgram = $patchRoot . '/app/format.php';
        file_put_contents($localProgram, '<?php // Eigenänderung');
        assertUpdate($runner->rollback($applied['backup_id'])['status'] === 'failed'
            && file_get_contents($localProgram) === '<?php // Eigenänderung', 'Neue Eigenänderung muss unverändert bleiben.');
        file_put_contents($localProgram, $updated);
        assertUpdate($runner->rollback($applied['backup_id'])['status'] === 'success'
            && file_get_contents($localProgram) === $original
            && $runner->patchStatus()['state'] === 'original', 'Rücknahme muss die exakten Ausgangsbytes wiederherstellen.');
        assertUpdate(file_get_contents($privateData) === 'untouched-site-content'
            && file_get_contents($storage) === '{"schema":1,"installation":"aaaaaaaabbbbbbbbccccccccdddddddd","driver":"json"}'
            && file_get_contents($credentials) === 'private-untouched-credential'
            && file_get_contents($updateJson) === $oldConfig
            && file_get_contents($patchRoot . '/config/test.txt') === 'local-config-baseline',
            'Inhalte, Zugangsdaten und Konfiguration dürfen nicht verändert werden.');

        file_put_contents($source . '/config/test.txt', 'would modify config');
        $multi = $commit('must reject extra config changes');
        assertUpdate($runner->plan()['status'] === 'failed' && $runner->apply($plan['fingerprint'])['status'] === 'failed', 'Abgewanderte Referenz darf nicht installiert werden.');
        $programConfig['approved_commit'] = $multi;
        file_put_contents($updateJson, json_encode($programConfig, JSON_THROW_ON_ERROR));
        assertUpdate($runner->apply()['status'] === 'failed' && file_get_contents($localProgram) === $original
            && file_get_contents($patchRoot . '/config/test.txt') === 'local-config-baseline',
            'Zusätzliche Konfigurationsdateien müssen auch beim freigegebenen SHA zum Abbruch führen.');
        removeFixtureDirectory($patchRoot);
    }

    echo "Update-Prüfung passed\n";
} finally {
    removeFixtureDirectory($root . '/verified-installation');
    removeFixtureDirectory($source);
    removeFixtureDirectory($root . DIRECTORY_SEPARATOR . '.git');
    if (is_file($logPath)) { unlink($logPath); }
    if (is_dir(dirname($logPath))) { rmdir(dirname($logPath)); }
    if (is_file($configPath)) { unlink($configPath); }
    if (is_file($app . DIRECTORY_SEPARATOR . 'atomic-core-patch.php')) { unlink($app . DIRECTORY_SEPARATOR . 'atomic-core-patch.php'); }
    if (is_file($app . DIRECTORY_SEPARATOR . 'update.php')) { unlink($app . DIRECTORY_SEPARATOR . 'update.php'); }
    if (is_file($bin . DIRECTORY_SEPARATOR . 'update.php')) { unlink($bin . DIRECTORY_SEPARATOR . 'update.php'); }
    if (is_dir($app)) { rmdir($app); }
    if (is_dir($bin)) { rmdir($bin); }
    removeFixtureDirectory($private);
    rmdir($root);
}
