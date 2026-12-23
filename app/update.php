<?php
declare(strict_types=1);

namespace HybridCms\Update;

require_once __DIR__ . '/atomic-core-patch.php';

const REPOSITORY_URL = 'https://github.com/Thomas-Heisig/hybrid-cms.git';

/**
 * The transport can be replaced by an isolated test fixture. Public entry
 * points always use the fixed HTTPS transport.
 */
final class UpdateChecker
{
    private \Closure $git;
    private string $private;

    public function __construct(private string $root, ?callable $git = null)
    {
        $this->private = $root . DIRECTORY_SEPARATOR . 'var';
        $this->git = $git !== null ? \Closure::fromCallable($git) : $this->runGit(...);
    }

    private function privateDirectory(): string
    {
        $root = realpath($this->root);
        $private = realpath($this->private);
        if ($root === false || $private === false || is_link($this->private)
            || $private !== $root . DIRECTORY_SEPARATOR . 'var') {
            throw new \RuntimeException('Das private Datenverzeichnis fehlt oder ist nicht sicher.');
        }
        return $private;
    }

    public function configuration(): array
    {
        $path = $this->privateDirectory() . DIRECTORY_SEPARATOR . 'update.json';
        if (is_link($path) || !is_file($path)) {
            throw new \RuntimeException('Die private Update-Konfiguration fehlt oder ist nicht sicher.');
        }
        $raw = file_get_contents($path, false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) {
            throw new \RuntimeException('Die Update-Konfiguration kann nicht gelesen werden.');
        }
        try {
            $config = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Die Update-Konfiguration ist kein gültiges JSON.');
        }
        if (!is_array($config) || array_is_list($config)) {
            throw new \RuntimeException('Die Update-Konfiguration muss ein JSON-Objekt sein.');
        }
        if (array_diff(array_keys($config), ['repository_url', 'ref_type', 'ref_name', 'auto_check', 'check_interval', 'rollback_dir', 'approved_commit'])) {
            throw new \RuntimeException('Die Update-Konfiguration enthält unbekannte Felder.');
        }
        if (($config['repository_url'] ?? null) !== REPOSITORY_URL) {
            throw new \RuntimeException('Die Repository-Adresse fehlt oder ist nicht erlaubt.');
        }
        if (!in_array($config['ref_type'] ?? null, ['branch', 'tag', 'release'], true)) {
            throw new \RuntimeException('Der Referenztyp muss branch, tag oder release sein.');
        }
        $name = $config['ref_name'] ?? null;
        if (!is_string($name) || strlen($name) > 200
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*(?:\/[A-Za-z0-9][A-Za-z0-9._-]*)*\z/D', $name)
            || str_contains($name, '..') || str_ends_with($name, '.')
            || preg_match('/(?:\A|\/)[^\/]*\.lock(?:\/|\z)/iD', $name)) {
            throw new \RuntimeException('Der Name der Update-Referenz fehlt oder ist ungültig.');
        }
        if (array_key_exists('auto_check', $config) && !is_bool($config['auto_check'])) {
            throw new \RuntimeException('auto_check muss ein boolescher Wert sein.');
        }
        if (($config['auto_check'] ?? false) === true) {
            throw new \RuntimeException('Automatische Prüfungen sind noch nicht verfügbar; auto_check muss false sein.');
        }
        if (array_key_exists('check_interval', $config) && (!is_int($config['check_interval']) || $config['check_interval'] < 1)) {
            throw new \RuntimeException('check_interval muss eine positive ganze Zahl sein.');
        }
        if (array_key_exists('rollback_dir', $config) && (!is_string($config['rollback_dir']) || $config['rollback_dir'] === '')) {
            throw new \RuntimeException('rollback_dir muss ein nicht leerer Text sein.');
        }
        $approval = $config['approved_commit'] ?? null;
        if (array_key_exists('approved_commit', $config)
            && (!is_string($approval) || !preg_match('/\A[0-9a-f]{40}\z/D', $approval))) {
            throw new \RuntimeException('Der freigegebene Zielcommit ist ungültig.');
        }
        return $config;
    }

    private function log(string $operation, string $status, string $message, ?string $commit = null): void
    {
        $private = $this->privateDirectory();
        $directory = $private . DIRECTORY_SEPARATOR . 'log';
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0700))
            || realpath($directory) !== $directory) {
            throw new \RuntimeException('Das private Update-Logverzeichnis ist nicht verfügbar.');
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'update.log';
        if (is_link($path)) {
            throw new \RuntimeException('Die Update-Logdatei ist nicht sicher.');
        }
        $entry = ['time' => gmdate('c'), 'operation' => $operation, 'status' => $status, 'message' => $message];
        if ($commit !== null) { $entry['commit'] = $commit; }
        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $old = umask(0077);
        try { $written = file_put_contents($path, $line, FILE_APPEND | LOCK_EX); } finally { umask($old); }
        if ($written !== strlen($line)) {
            throw new \RuntimeException('Das Update-Log konnte nicht geschrieben werden.');
        }
    }

    public function localCommit(): string
    {
        $current = trim(($this->git)(['rev-parse', '--verify', 'HEAD'], false));
        if (!preg_match('/\A[0-9a-f]{40,64}\z/D', $current)) {
            throw new \RuntimeException('Der lokale Git-Stand konnte nicht bestimmt werden.');
        }
        return $current;
    }

    /** @return list<string> */
    public function recentLog(): array
    {
        $directory = $this->privateDirectory() . DIRECTORY_SEPARATOR . 'log';
        $path = $directory . DIRECTORY_SEPARATOR . 'update.log';
        if (is_link($directory) || is_link($path)) {
            throw new \RuntimeException('Die Update-Logdatei ist nicht sicher.');
        }
        if (!file_exists($path)) { return []; }
        $size = filesize($path);
        if ($size === false) {
            throw new \RuntimeException('Die Update-Logdatei kann nicht gelesen werden.');
        }
        $offset = max(0, $size - 65536);
        $data = file_get_contents($path, false, null, $offset, 65536);
        if (!is_string($data)) {
            throw new \RuntimeException('Die Update-Logdatei kann nicht gelesen werden.');
        }
        if ($offset > 0) {
            $newline = strpos($data, "\n");
            if ($newline === false) {
                throw new \RuntimeException('Die Update-Logdatei enthält einen zu langen Eintrag.');
            }
            $data = substr($data, $newline + 1);
        }
        $lines = array_values(array_filter(explode("\n", $data), static fn(string $line): bool => $line !== ''));
        return array_reverse(array_slice($lines, -10));
    }

    private function verifyTagCommit(string $ref, string $expected): string
    {
        $directory = $this->privateDirectory() . DIRECTORY_SEPARATOR . '.update-check-' . bin2hex(random_bytes(12));
        $old = umask(0077);
        try { $created = mkdir($directory, 0700); } finally { umask($old); }
        if (!$created) {
            throw new \RuntimeException('Die private Update-Zwischenablage konnte nicht erstellt werden.');
        }
        try {
            ($this->git)(['init', '--bare', '--template=', $directory], false);
            ($this->git)([
                '-C', $directory, 'fetch', '--no-tags', '--no-recurse-submodules', '--depth=1',
                REPOSITORY_URL, $ref,
            ], true);
            $commit = trim(($this->git)(['-C', $directory, 'rev-parse', '--verify', 'FETCH_HEAD^{commit}'], false));
            if (!preg_match('/\A[0-9a-f]{40,64}\z/D', $commit) || $commit !== $expected) {
                throw new \RuntimeException('Der Tag verweist nicht auf den geprüften Commit oder wurde inzwischen geändert.');
            }
            return $commit;
        } finally {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $path = $item->getPathname();
                if ($item->isDir() && !$item->isLink()) {
                    if (!rmdir($path)) { throw new \RuntimeException('Die Update-Zwischenablage konnte nicht entfernt werden.'); }
                } else {
                    if (!$item->isLink() && $item->isFile() && !chmod($path, 0600)) {
                        throw new \RuntimeException('Die Update-Zwischenablage konnte nicht entfernt werden.');
                    }
                    if (!unlink($path)) {
                        throw new \RuntimeException('Die Update-Zwischenablage konnte nicht entfernt werden.');
                    }
                }
            }
            if (!rmdir($directory)) {
                throw new \RuntimeException('Die Update-Zwischenablage konnte nicht entfernt werden.');
            }
        }
    }

    /** @return array{status:string,current_commit?:string,commit?:string,version?:string,available?:bool,summary?:string,error?:string} */
    public function check(): array
    {
        return $this->runCheck(function (): array {
            $config = $this->configuration();
            return $this->checkReference($this->localCommit(), $config['ref_type'], $config['ref_name']);
        });
    }

    /**
     * Compare a project's pinned CMS core against the fixed public upstream.
     * This is a read-only check, not a check of the project's own repository.
     *
     * @return array{status:string,current_commit?:string,commit?:string,version?:string,available?:bool,summary?:string,error?:string}
     */
    public function checkPinnedUpstream(string $baseline): array
    {
        return $this->runCheck(function () use ($baseline): array {
            if (!preg_match('/\A[0-9a-f]{40,64}\z/D', $baseline)) {
                throw new \RuntimeException('Der festgelegte Hybrid-CMS-Programmstand fehlt oder ist ungültig.');
            }
            return $this->checkReference($baseline, 'branch', 'main');
        });
    }

    private function checkReference(string $current, string $kind, string $name): array
    {
        $ref = ($kind === 'branch' ? 'refs/heads/' : 'refs/tags/') . $name;
        $output = ($this->git)([
            'ls-remote', '--exit-code', REPOSITORY_URL, $ref, $ref . '^{}',
        ], true);
        $refs = [];
        foreach (explode("\n", trim($output)) as $line) {
            if (preg_match('/\A([0-9a-f]{40,64})\t([^\r\n]+)\z/D', $line, $match)) {
                $refs[$match[2]] = $match[1];
            }
        }
        $commit = $kind === 'branch' ? ($refs[$ref] ?? null) : ($refs[$ref . '^{}'] ?? $refs[$ref] ?? null);
        if ($commit === null) {
            throw new \RuntimeException('Die konfigurierte Referenz wurde im Repository nicht gefunden.');
        }
        if ($kind !== 'branch') {
            $commit = $this->verifyTagCommit($ref, $commit);
        }

        return [
            'status' => 'success', 'current_commit' => $current, 'commit' => $commit,
            'version' => $name, 'available' => $current !== $commit,
            'summary' => 'Eine Änderungszusammenfassung ist bei dieser Prüfung nicht verfügbar.',
        ];
    }

    private function runCheck(callable $compare): array
    {
        try {
            $result = $compare();
            $this->log('check', 'success', $result['available'] ? 'Neuer Stand verfügbar.' : 'Kein neuer Stand.', $result['commit']);
            return $result;
        } catch (\RuntimeException $error) {
            try {
                $this->log('check', 'failed', $error->getMessage());
            } catch (\RuntimeException $loggingError) {
                return ['status' => 'failed', 'error' => $error->getMessage() . ' ' . $loggingError->getMessage()];
            }
            return ['status' => 'failed', 'error' => $error->getMessage()];
        }
    }

    public function patchStatus(): ?array
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            return null;
        }
        return $this->patcher()->status();
    }

    private function patcher(): AtomicCorePatch
    {
        return new AtomicCorePatch((string)realpath($this->root), $this->privateDirectory());
    }

    public function plan(): array
    {
        try {
            $patcher = $this->patcher();
            $patcher->assertOperationTrust();
            $patcher->assertLogTrust();
        } catch (\RuntimeException $error) {
            return ['status'=>'failed','error'=>$error->getMessage()];
        }
        try {
            $this->log('plan', 'started', 'Programmkorrektur wird nur geprüft.');
            $plan = $patcher->plan(fn(): array => $this->approvedCandidate($this->configuration()));
            $this->log('plan', 'success', 'Kompatible Programmkorrektur geprüft.', $plan['commit']);
            return ['status'=>'success'] + $plan;
        } catch (\Throwable $error) {
            $message = $error instanceof \RuntimeException ? $error->getMessage() : 'Der Update-Plan konnte nicht geprüft werden.';
            try { $this->log('plan', 'failed', $message); } catch (\Throwable) { $message .= ' Update-Protokoll nicht verfügbar.'; }
            return ['status'=>'failed', 'error'=>$message];
        }
    }

    public function apply(?string $expectedPlan = null): array
    {
        return $this->performPatch('apply', function () use ($expectedPlan): array {
            return $this->patcher()->apply(fn(): array => $this->approvedCandidate($this->configuration()), $expectedPlan);
        });
    }

    public function rollback(string $id): array
    {
        return $this->performPatch('rollback', fn(): array => $this->patcher()->rollback($id));
    }

    private function performPatch(string $operation, callable $work): array
    {
        try {
            $patcher = $this->patcher();
            $patcher->assertOperationTrust();
            $patcher->assertLogTrust();
        } catch (\RuntimeException $error) {
            return ['status'=>'failed','error'=>$error->getMessage()];
        }
        try {
            // Refuse to start when the operation cannot be logged.
            $this->log($operation, 'started', 'Programmdatei-Vorgang begonnen.');
            $record = $work();
        } catch (\Throwable $error) {
            $message = $error instanceof \RuntimeException
                ? $error->getMessage() : 'Der Vorgang konnte nicht sicher abgeschlossen werden.';
            try {
                $this->log($operation, 'failed', $message);
            } catch (\Throwable) {
                $message .= ' Das private Update-Protokoll ist nicht verfügbar.';
            }
            return ['status' => 'failed', 'error' => $message];
        }
        $summary = $operation === 'apply' ? 'Freigegebene Programmdatei aktualisiert.' : 'Vorherige Programmdatei wiederhergestellt.';
        try {
            $this->log($operation, 'success', $summary, $record['target_commit']);
        } catch (\Throwable) {
            $summary .= ' Abschlussprotokoll nicht verfügbar; Dateiprüfung und Rücknahmesicherung liegen vor.';
        }
        return ['status' => 'success', 'summary' => $summary, 'backup_id' => $record['id'],
            'commit' => $record['target_commit'], 'path' => $record['path']];
    }

    private function approvedCandidate(array $config, bool $package = false): array
    {
        $pin = $config['approved_commit'] ?? null;
        if ($pin === null) {
            throw new \RuntimeException('Kein Zielcommit ist lokal ausdrücklich freigegeben.');
        }
        $base = $this->localCommit();
        // Runtime overrides in the source checkout are not eligible for the neutral core release.
        $dirty = ($this->git)(['status', '--porcelain=v1', '-z', '--untracked-files=all', '--',
            'app', 'bin', 'config', 'public'], false);
        if ($dirty !== '') {
            throw new \RuntimeException('Lokale Programm- oder Konfigurationsabweichungen: kein automatisches Überschreiben.');
        }
        $backendPath = $this->privateDirectory() . '/storage.json';
        $raw = !is_link($backendPath) && is_file($backendPath) ? @file_get_contents($backendPath, false, null, 0, 4097) : false;
        $backend = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true, 6) : null;
        if (!is_array($backend) || ($backend['schema'] ?? null) !== 1
            || !is_string($backend['installation'] ?? null)
            || !preg_match('/\A[0-9a-f]{32}\z/D', $backend['installation'])
            || !in_array($backend['driver'] ?? null, ['json','sqlite','mysql'], true)) {
            throw new \RuntimeException('Der aktive Datenspeicher ist nicht eindeutig festgestellt.');
        }

        $resolved = $this->checkReference($base, $config['ref_type'], $config['ref_name']);
        if (!$resolved['available'] || !hash_equals($pin, $resolved['commit'])) {
            throw new \RuntimeException('Die konfigurierte Repository-Referenz zeigt nicht auf den freigegebenen Zielcommit.');
        }
        $ref = ($config['ref_type'] === 'branch' ? 'refs/heads/' : 'refs/tags/') . $config['ref_name'];
        $directory = $this->privateDirectory() . '/.core-check-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700)) {
            throw new \RuntimeException('Die private Update-Zwischenablage konnte nicht erstellt werden.');
        }
        try {
            ($this->git)(['init', '--bare', '--template=', $directory], false);
            $fetch = ['-C', $directory, 'fetch', '--no-tags', '--no-recurse-submodules', '--depth=1', REPOSITORY_URL];
            $verified = ['-C', $directory, 'rev-parse', '--verify', 'FETCH_HEAD^{commit}'];
            ($this->git)([...$fetch, $base], true);
            if (trim(($this->git)($verified, false)) !== $base) {
                throw new \RuntimeException('Der Ausgangsstand stammt nicht aus der erlaubten offiziellen Quelle.');
            }
            ($this->git)([...$fetch, $ref], true);
            if (trim(($this->git)($verified, false)) !== $pin) {
                throw new \RuntimeException('Der freigegebene Zielcommit hat sich während des Abrufs geändert.');
            }
            $diff = ($this->git)(['-C',$directory,'diff-tree','--no-commit-id','--name-status',
                '-r','-z','--no-renames',$base,$pin], false);
            $candidate = [
                'base'=>$base, 'target'=>$pin, 'driver'=>$backend['driver'],
                'installation'=>$backend['installation'], 'reference'=>$ref,
            ];
            if ($package) {
                $this->assertRegularFetchedBlob($directory, $pin, 'core-program-package.json');
                $manifest = ($this->git)(['-C',$directory,'show',$pin . ':core-program-package.json'], false);
                $approved = AtomicProgramPackage::compatibleFiles($manifest, $diff, $base, $backend['driver']);
                $files = [];
                foreach ($approved as $file) {
                    $files[] = $file + $this->programFileSnapshots($directory, $base, $pin, $file['path']);
                }
                return $candidate + ['files'=>$files];
            }
            $manifest = ($this->git)(['-C',$directory,'show',$pin . ':core-update.json'], false);
            if (strlen($manifest) > 16384) {
                throw new \RuntimeException('Die Kompatibilitätsfreigabe überschreitet das Limit.');
            }
            $path = AtomicCorePatch::compatiblePath($manifest, $diff, $base, $backend['driver']);
            return $candidate + ['path'=>$path] + $this->programFileSnapshots($directory, $base, $pin, $path);
        } finally {
            $this->removePrivateTemporaryRepository($directory);
        }
    }

    /** Read regular blobs only; a path never becomes a checkout, executable or symlink. */
    private function programFileSnapshots(string $directory, string $base, string $pin, string $path): array
    {
        foreach ([$base, $pin] as $revision) {
            $this->assertRegularFetchedBlob($directory, $revision, $path);
        }
        return [
            'old'=>($this->git)(['-C',$directory,'show',$base . ':' . $path], false),
            'new'=>($this->git)(['-C',$directory,'show',$pin . ':' . $path], false),
        ];
    }

    private function assertRegularFetchedBlob(string $directory, string $revision, string $path): void
    {
        $tree = ($this->git)(['-C',$directory,'ls-tree',$revision,'--',$path], false);
        if (!preg_match('/\A100644 blob [0-9a-f]{40,64}\t' . preg_quote($path, '/') . '\n\z/D', $tree)) {
            throw new \RuntimeException('Die Datei ist kein erlaubter regulärer Git-Dateieintrag.');
        }
    }

    private function packagePatcher(): AtomicProgramPackage
    {
        require_once __DIR__ . '/atomic-program-package.php';
        return new AtomicProgramPackage((string)realpath($this->root), $this->privateDirectory());
    }

    /** CLI only, while the site is stopped. The browser single-file workflow remains separate. */
    public function planPackage(): array
    {
        return $this->packageOperation('package-plan', function (): array {
            return $this->packagePatcher()->plan(fn(): array => $this->approvedCandidate($this->configuration(), true));
        });
    }

    public function applyPackage(string $expectedPlan): array
    {
        return $this->packageOperation('package-apply', function () use ($expectedPlan): array {
            return $this->packagePatcher()->apply(fn(): array => $this->approvedCandidate($this->configuration(), true), $expectedPlan);
        });
    }

    public function rollbackPackage(string $id): array
    {
        // Recovery never requires a repository connection or current update.json.
        return $this->packageOperation('package-rollback', fn(): array => $this->packagePatcher()->rollback($id));
    }

    public function packageStatus(): ?array
    {
        return $this->packagePatcher()->status();
    }

    private function packageOperation(string $operation, callable $work): array
    {
        if (PHP_SAPI !== 'cli' && $operation !== 'package-plan') {
            return ['status'=>'failed','error'=>'Mehrdatei-Programmupdates sind nur in der Offline-Kommandozeile verfügbar.'];
        }
        try {
            $patcher = $this->packagePatcher();
            $patcher->assertOperationTrust();
        } catch (\RuntimeException $error) {
            return ['status'=>'failed','error'=>$error->getMessage()];
        }
        try {
            // Applying requires a working log; emergency rollback must not depend on it.
            try {
                $patcher->assertLogTrust();
                $this->log($operation, 'started', 'Mehrdatei-Programmupdate: Vorgang begonnen.');
            } catch (\Throwable $problem) {
                if ($operation !== 'package-rollback') {
                    throw $problem;
                }
            }
            $result = $work();
        } catch (\Throwable $error) {
            $message = $error instanceof \RuntimeException ? $error->getMessage() : 'Der Paketvorgang konnte nicht sicher abgeschlossen werden.';
            try {
                $patcher->assertLogTrust();
                $this->log($operation, 'failed', $message);
            } catch (\Throwable) {
                $message .= ' Update-Protokoll nicht verfügbar.';
            }
            return ['status'=>'failed','error'=>$message];
        }
        $warning = null;
        try {
            $patcher->assertLogTrust();
            $this->log($operation, 'success', 'Mehrdatei-Programmupdate: Prüfsummen bestätigt.',
                $result['commit'] ?? $result['target_commit']);
        } catch (\Throwable) {
            $warning = 'Abschlussprotokoll nicht verfügbar; geprüfter Dateizustand bleibt gültig.';
        }
        return ['status'=>'success'] + $result + ($warning === null ? [] : ['warning'=>$warning]);
    }

    private function removePrivateTemporaryRepository(string $directory): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) {
            $path = $item->getPathname();
            $ok = $item->isDir() && !$item->isLink() ? @rmdir($path) : @unlink($path);
            if (!$ok) {
                throw new \RuntimeException('Eine private Update-Zwischenablage konnte nicht entfernt werden.');
            }
        }
        if (!@rmdir($directory)) {
            throw new \RuntimeException('Die private Update-Zwischenablage konnte nicht entfernt werden.');
        }
    }

    private function runGit(array $arguments, bool $remote): string
    {
        $private = $this->privateDirectory();
        if (!function_exists('proc_open') || !function_exists('proc_get_status')
            || !function_exists('proc_terminate') || !function_exists('proc_close')) {
            throw new \RuntimeException('Git-Prozesse sind in dieser PHP-Installation nicht verfügbar.');
        }
        if ($remote && (file_exists($private . DIRECTORY_SEPARATOR . '.git') || is_link($private . DIRECTORY_SEPARATOR . '.git'))) {
            throw new \RuntimeException('Der isolierte Git-Aufruf kann nicht sicher gestartet werden.');
        }
        $stdout = tempnam($private, '.update-out-');
        $stderr = tempnam($private, '.update-err-');
        if ($stdout === false || $stderr === false) {
            if (is_string($stdout)) { unlink($stdout); }
            if (is_string($stderr)) { unlink($stderr); }
            throw new \RuntimeException('Die private Git-Zwischenablage konnte nicht erstellt werden.');
        }
        $env = [];
        foreach (['PATH', 'SystemRoot', 'WINDIR', 'TEMP', 'TMP'] as $name) {
            $value = getenv($name);
            if (is_string($value)) { $env[$name] = $value; }
        }
        $env += [
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null',
            'GIT_TERMINAL_PROMPT' => '0',
            'GCM_INTERACTIVE' => 'Never',
        ];
        if ($remote) { $env['GIT_CEILING_DIRECTORIES'] = $this->root; }
        $command = array_merge([
            'git', '-c', 'core.fsmonitor=false', '-c', 'credential.helper=', '-c', 'http.followRedirects=false',
            '-c', 'http.lowSpeedLimit=100', '-c', 'http.lowSpeedTime=15',
            '-c', 'protocol.allow=never', '-c', 'protocol.https.allow=always',
        ], $arguments);
        try {
            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
                $pipes, $remote ? $private : $this->root, $env);
            if (!is_resource($process)) {
                throw new \RuntimeException('Git konnte nicht gestartet werden.');
            }
            fclose($pipes[0]);
            $deadline = microtime(true) + 45;
            do {
                $status = proc_get_status($process);
                if (!$status['running']) { break; }
                if (microtime(true) >= $deadline) {
                    proc_terminate($process);
                    proc_close($process);
                    throw new \RuntimeException('Die Git-Abfrage hat das Zeitlimit überschritten.');
                }
                usleep(100000);
            } while (true);
            proc_close($process);
            if ($status['exitcode'] !== 0) {
                throw new \RuntimeException($remote
                    ? 'Die Repository-Abfrage ist fehlgeschlagen oder die Referenz fehlt.'
                    : 'Der lokale Git-Stand konnte nicht bestimmt werden.');
            }
            $output = file_get_contents($stdout, false, null, 0, 1048577);
            if (!is_string($output) || strlen($output) > 1048576) {
                throw new \RuntimeException('Die Git-Antwort konnte nicht gelesen werden.');
            }
            return $output;
        } finally {
            unlink($stdout);
            unlink($stderr);
        }
    }
}

function checkForUpdate(): array
{
    return (new UpdateChecker(dirname(__DIR__)))->check();
}

function planUpdate(): array
{
    return (new UpdateChecker(dirname(__DIR__)))->plan();
}

function applyUpdate(?string $expectedPlan = null): array
{
    return (new UpdateChecker(dirname(__DIR__)))->apply($expectedPlan);
}

function applyPlannedUpdate(mixed $expectedPlan): array
{
    if (!is_string($expectedPlan) || !preg_match('/\A[0-9a-f]{64}\z/D', $expectedPlan)) {
        return ['status'=>'failed', 'error'=>'Bitte zuerst den Update-Plan prüfen und bestätigen.'];
    }
    return applyUpdate($expectedPlan);
}

function rollbackUpdate(string $backupId): array
{
    return (new UpdateChecker(dirname(__DIR__)))->rollback($backupId);
}
