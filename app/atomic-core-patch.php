<?php
declare(strict_types=1);

namespace HybridCms\Update;

use RuntimeException;
use Throwable;

/**
 * One atomic file replacement, not a deployment engine.
 * This module and its entry points are deliberately outside the patch scope.
 */
class AtomicCorePatch
{
    protected const FILES = [
        'app/calculator.php',
        'app/format.php',
        'app/relations.php',
        'app/redirects.php',
        'app/verification.php',
    ];
    protected const MAX_BYTES = 524288;
    private const JOURNAL = 'core-patch-rollback.json';
    protected const LOCK = 'core-patch.lock';

    public function __construct(protected string $root, protected string $private)
    {
        if (DIRECTORY_SEPARATOR !== '/' || realpath($root) !== $root ||
            is_link($private) || realpath($private) !== $root . '/var') {
            throw new RuntimeException('Dieses Programmupdate benötigt einen lokalen POSIX-Quell-Checkout mit privatem var/.');
        }
    }

    /** Verify a candidate without creating a rollback journal or replacing any file. */
    public function plan(callable $candidate): array
    {
        return $this->locked(function () use ($candidate): array {
            $data = $this->prepare($candidate);
            return $this->describe($data);
        });
    }

    /** @param callable():array $candidate Resolves only after acquiring the installation lock. */
    public function apply(callable $candidate, ?string $expectedPlan = null): array
    {
        return $this->locked(function () use ($candidate, $expectedPlan): array {
            $data = $this->prepare($candidate);
            $plan = $this->describe($data);
            if ($expectedPlan !== null && !hash_equals($plan['fingerprint'], $expectedPlan)) {
                throw new RuntimeException('Die Programmkorrektur ist gegenüber dem bestätigten Plan verändert. Bitte erneut prüfen.');
            }
            $old = $data['old'];
            $mode = $data['mode'];
            $record = [
                'id' => bin2hex(random_bytes(16)), 'previous_commit' => $data['base'],
                'target_commit' => $data['target'], 'path' => $data['path'], 'mode' => $mode,
                'old' => base64_encode($old), 'before' => hash('sha256', $old),
                'after' => hash('sha256', $data['new']),
            ];
            $this->atomic($this->private . '/' . self::JOURNAL,
                json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", 0600);
            try {
                $this->replaceProgram($record, $old, $data['new']);
            } catch (Throwable $failure) {
                if ($this->observed($record) === 'patched') {
                    try {
                        $this->restoreRecord($record);
                    } catch (Throwable) {
                        throw new RuntimeException('Programmdatei geändert; automatische Rücknahme nicht bestätigt. CLI-Rücknahme oder Prüfung erforderlich.');
                    }
                }
                throw $failure;
            }
            return $record;
        });
    }

    private function prepare(callable $candidate): array
    {
        $this->assertNoProgramPackage();
        $this->assertOriginalSinglePatch();
        foreach (['update.json','storage.json'] as $name) {
            $state = $this->private . '/' . $name;
            if (is_link($state) || file_exists($state)) {
                $this->requireOwnedRegular($state);
            }
        }
        $data = $candidate();
        $path = $this->path($data['path']);
        $old = $this->read($path);
        if ($old !== $data['old'] || $old === $data['new']) {
            throw new RuntimeException('Die lokale Programmdatei weicht vom freigegebenen Ausgangsstand ab.');
        }
        $data['mode'] = $this->mode($path);
        $data['owner'] = fileowner($path);
        $data['group'] = filegroup($path);
        $this->validatePhp($old);
        $this->validatePhp($data['new']);
        return $data;
    }

    // Caller holds the common installation-program lock. Do not mix two rollback journals.
    protected function assertOriginalSinglePatch(): void
    {
        $previous = $this->journal();
        if ($previous !== null && $this->observed($previous) !== 'original') {
            throw new RuntimeException('Eine aktive oder abweichende Korrektur muss zuerst zurückgenommen oder manuell geprüft werden.');
        }
    }

    private function assertNoProgramPackage(): void
    {
        $path = $this->private . '/core-package-rollback.json';
        if (is_link($path) || file_exists($path)) {
            throw new RuntimeException('Zuerst das Mehrdatei-Programmupdate mit dessen Rücknahme-ID abschließen.');
        }
    }

    private function describe(array $data): array
    {
        $plan = [
            'base'=>$data['base'], 'commit'=>$data['target'], 'path'=>$data['path'],
            'before'=>hash('sha256', $data['old']), 'after'=>hash('sha256', $data['new']),
            'driver'=>$data['driver'], 'size_before'=>strlen($data['old']), 'size_after'=>strlen($data['new']),
            'mode'=>$data['mode'],
        ];
        // Bind to this installation, reference and file attributes but never disclose them.
        $plan['fingerprint'] = hash('sha256', json_encode([
            $plan, $this->root, $data['installation'], $data['reference'], $data['owner'], $data['group'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $plan;
    }

    public function rollback(string $id): array
    {
        return $this->locked(function () use ($id): array {
            $this->assertNoProgramPackage();
            $record = $this->journal();
            if (!self::isId($id) || $record === null || !hash_equals($record['id'], $id)) {
                throw new RuntimeException('Keine passende Rücknahmesicherung vorhanden.');
            }
            $this->restoreRecord($record);
            return $record;
        });
    }

    public function status(): ?array
    {
        // Do not invite a single-file rollback while a multi-file transaction
        // is active. Its protected journal is only interpreted by its CLI.
        $package = $this->private . '/core-package-rollback.json';
        if (is_link($package) || file_exists($package)) {
            return ['state'=>'package-active', 'path'=>'Mehrdatei-Programmkorrektur (CLI)'];
        }
        $journal = $this->private . '/' . self::JOURNAL;
        if (!is_link($journal) && !file_exists($journal)) {
            return null;
        }
        return $this->locked(function (): ?array {
            $record = $this->journal();
            if ($record === null) {
                return null;
            }
            return [
                'id' => $record['id'], 'path' => $record['path'], 'state' => $this->observed($record),
                'commit' => $record['target_commit'],
            ];
        });
    }

    /** A release can modify one existing code file and the compatibility descriptor only. */
    public static function compatiblePath(string $manifest, string $diff, string $base, string $driver): string
    {
        try {
            $value = json_decode($manifest, true, 6, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Die Kompatibilitätsfreigabe des Programmstands ist ungültig.');
        }
        if (!is_array($value)
            || array_diff(array_keys($value), ['format','base','path','backends','data_migration','config_change'])
            || ($value['format'] ?? null) !== 'hybrid-cms-core-file-v1'
            || ($value['base'] ?? null) !== $base
            || ($value['data_migration'] ?? null) !== false || ($value['config_change'] ?? null) !== false
            || !is_array($value['backends'] ?? null) || !array_is_list($value['backends'])
            || array_filter($value['backends'], static fn(mixed $v): bool => !in_array($v, ['json','sqlite','mysql'], true))
            || !in_array($driver, $value['backends'], true)
            || !in_array($value['path'] ?? null, self::FILES, true)) {
            throw new RuntimeException('Der Zielstand ist für diesen Ausgangsstand und Datenspeicher nicht freigegeben.');
        }
        $parts = explode("\0", $diff);
        if (array_pop($parts) !== '' || count($parts) !== 4) {
            throw new RuntimeException('Der Zielstand ist kein einzelner Programmdatei-Patch.');
        }
        $entries = [$parts[1] => $parts[0], $parts[3] => $parts[2]];
        if (($entries[$value['path']] ?? null) !== 'M' ||
            !in_array($entries['core-update.json'] ?? null, ['A','M'], true)) {
            throw new RuntimeException('Der Zielstand enthält nicht freigegebene Dateiänderungen.');
        }
        return $value['path'];
    }

    private function restoreRecord(array $record): void
    {
        $state = $this->observed($record);
        if ($state === 'original') {
            return;
        }
        if ($state !== 'patched') {
            throw new RuntimeException('Die Programmdatei wurde seit dem Update geändert. Nichts wurde überschrieben.');
        }
        $path = $this->path($record['path']);
        $this->replaceProgram($record, $this->read($path), base64_decode($record['old'], true));
    }

    protected function replaceProgram(array $record, string $expected, string $bytes): void
    {
        $path = $this->path($record['path']);
        if ($this->read($path) !== $expected || $this->mode($path) !== $record['mode']) {
            throw new RuntimeException('Die Programmdatei wurde während des Updates geändert.');
        }
        $notifyOpcode = filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL)
            && (PHP_SAPI !== 'cli' || filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL));
        if ($notifyOpcode && (!function_exists('opcache_invalidate') || !@opcache_invalidate($path, true))) {
            throw new RuntimeException('PHP-Codecache kann nicht zuverlässig aktualisiert werden.');
        }
        $this->atomic($path, $bytes, $record['mode'], function (string $temp) use ($path, $expected, $record): void {
            if ($this->path($record['path']) !== $path || $this->mode($path) !== $record['mode']
                || $this->read($path) !== $expected
                || fileowner($path) !== fileowner($temp) || filegroup($path) !== filegroup($temp)) {
                throw new RuntimeException('Die Programmdatei oder ihr Eigentümer konnte nicht unverändert übernommen werden.');
            }
        });
        if (($notifyOpcode && !@opcache_invalidate($path, true)) || $this->read($path) !== $bytes
            || $this->mode($path) !== $record['mode']) {
            throw new RuntimeException('Der neue Programmstand konnte nicht sicher zurückgelesen werden.');
        }
    }

    protected function observed(array $record): string
    {
        $path = $this->path($record['path']);
        $hash = hash('sha256', $this->read($path));
        if ($this->mode($path) !== $record['mode']) {
            return 'abweichend';
        }
        return match ($hash) {
            $record['before'] => 'original', $record['after'] => 'patched', default => 'abweichend',
        };
    }

    private function journal(): ?array
    {
        $path = $this->private . '/' . self::JOURNAL;
        if (is_link($path)) {
            throw new RuntimeException('Die Rücknahmesicherung ist nicht sicher.');
        }
        if (!file_exists($path)) {
            return null;
        }
        $this->requireOwnedRegular($path, true);
        try {
            $value = json_decode($this->read($path, self::MAX_BYTES * 2), true, 6, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Die Rücknahmesicherung ist ungültig.');
        }
        if (!is_array($value) || !self::isId($value['id'] ?? null)
            || !in_array($value['path'] ?? null, self::FILES, true)
            || !is_int($value['mode'] ?? null) || $value['mode'] < 0 || $value['mode'] > 0777
            || !is_string($value['old'] ?? null)
            || $this->hashText($value['before'] ?? null) === false
            || $this->hashText($value['after'] ?? null) === false
            || !is_string($value['target_commit'] ?? null)
            || !preg_match('/\A[0-9a-f]{40}\z/D', $value['target_commit'])) {
            throw new RuntimeException('Die Rücknahmesicherung ist ungültig.');
        }
        $old = base64_decode($value['old'], true);
        if ($old === false || strlen($old) > self::MAX_BYTES || hash('sha256', $old) !== $value['before']) {
            throw new RuntimeException('Die Rücknahmesicherung hat nicht die erwartete Prüfsumme.');
        }
        $this->validatePhp($old);
        return $value;
    }

    private static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{32}\z/D', $id) === 1;
    }

    private function hashText(mixed $text): bool
    {
        return is_string($text) && preg_match('/\A[0-9a-f]{64}\z/D', $text) === 1;
    }

    protected function validatePhp(string $bytes): void
    {
        if (!str_starts_with($bytes, '<?php') || strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Die Programmdatei hat kein erlaubtes Format.');
        }
        try {
            token_get_all($bytes, TOKEN_PARSE);
        } catch (\ParseError) {
            throw new RuntimeException('Die Programmdatei passt nicht zur PHP-Syntax dieser Installation.');
        }
    }

    protected function path(string $relative): string
    {
        $path = $this->root . '/' . $relative;
        if (!in_array($relative, static::FILES, true) || is_link($path) || realpath($path) !== $path || !is_file($path)) {
            throw new RuntimeException('Die lokale Programmdatei fehlt oder liegt nicht am erlaubten Ort.');
        }
        $this->requireTrustedDirectory(dirname($path), true);
        $this->requireOwnedRegular($path);
        return $path;
    }

    /**
     * Local privilege boundary for program changes. Never elevate via a
     * lower-privileged writer's rollback journal. Same-UID processes and root
     * remain trusted; these checks do not isolate processes sharing an account.
     */
    protected function effectiveOwner(): int
    {
        foreach (['posix_getuid','posix_geteuid','posix_getgid','posix_getegid','posix_getgroups'] as $name) {
            if (!function_exists($name)) {
                throw new RuntimeException('Programmkorrekturen benötigen prüfbare POSIX-Benutzerrechte.');
            }
        }
        $uid = posix_geteuid();
        $groups = posix_getgroups();
        if ($uid === 0 || $uid !== posix_getuid() || posix_getegid() === 0
            || posix_getegid() !== posix_getgid() || !is_array($groups) || in_array(0, $groups, true)) {
            throw new RuntimeException('Programmkorrekturen dürfen nicht mit Root- oder erhöhten Rechten laufen.');
        }
        return $uid;
    }

    protected function requireTrustedDirectory(string $path, bool $installationOwned): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $uid = $this->effectiveOwner();
        if ($stat === false || is_link($path) || realpath($path) !== $path
            || ($stat['mode'] & 0170000) !== 0040000
            || ($installationOwned ? $stat['uid'] !== $uid : !in_array($stat['uid'], [0,$uid], true))) {
            throw new RuntimeException('Update-Verzeichnis gehört nicht zu einem vertrauenswürdigen Benutzer.');
        }
        // A system-owned sticky ancestor such as /tmp cannot have another
        // user's owned child entry removed; the actual site/var must be private.
        $stickySystemAncestor = !$installationOwned && $stat['uid'] === 0 && ($stat['mode'] & 01000) !== 0;
        if (($stat['mode'] & 0022) !== 0 && !$stickySystemAncestor) {
            throw new RuntimeException('Update-Verzeichnis ist durch andere Benutzer beschreibbar.');
        }
    }

    public function assertOperationTrust(): void
    {
        $this->requireTrustedInstallation();
    }

    public function assertLogTrust(): void
    {
        $directory = $this->private . '/log';
        if (is_link($directory) || file_exists($directory)) {
            $this->requireTrustedDirectory($directory, true);
            $path = $directory . '/update.log';
            if (is_link($path) || file_exists($path)) {
                $this->requireOwnedRegular($path, true);
            }
        }
    }

    private function requireTrustedInstallation(): void
    {
        $this->requireTrustedDirectory($this->root, true);
        $this->requireTrustedDirectory($this->private, true);
        $parent = dirname($this->root);
        while (true) {
            $this->requireTrustedDirectory($parent, false);
            if ($parent === '/') {
                break;
            }
            $parent = dirname($parent);
        }
    }

    protected function requireOwnedRegular(string $path, bool $privateFile = false): void
    {
        $mode = $this->mode($path);
        $stat = @lstat($path);
        if ($stat === false || $stat['uid'] !== $this->effectiveOwner()
            || ($privateFile ? $mode !== 0600 : ($mode & 0022) !== 0)) {
            throw new RuntimeException('Update-Datei hat nicht den erwarteten Eigentümer oder sichere Dateirechte.');
        }
    }

    protected function mode(string $path): int
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000
            || ($stat['mode'] & 07000) !== 0 || $stat['nlink'] !== 1) {
            throw new RuntimeException('Die Programmdatei hat keine unterstützten Dateiattribute.');
        }
        return $stat['mode'] & 0777;
    }

    protected function read(string $path, int $limit = self::MAX_BYTES): string
    {
        clearstatcache(true, $path);
        $bytes = !is_link($path) && is_file($path)
            ? @file_get_contents($path, false, null, 0, $limit + 1) : false;
        if ($bytes === false || strlen($bytes) > $limit) {
            throw new RuntimeException('Eine Update-Datei ist nicht lesbar oder überschreitet das Limit.');
        }
        return $bytes;
    }

    protected function atomic(string $path, string $bytes, int $mode, ?callable $verify = null): void
    {
        $parent = dirname($path);
        $directory = @fopen($parent, 'r');
        if ($directory === false || !@fsync($directory)) {
            if (is_resource($directory)) { fclose($directory); }
            throw new RuntimeException('Dieses Dateisystem kann Update-Verzeichniseinträge nicht zuverlässig sichern.');
        }
        $temp = $parent . '/.core-patch-' . bin2hex(random_bytes(12));
        $old = umask(0077);
        try {
            $handle = @fopen($temp, 'xb');
        } finally {
            umask($old);
        }
        if ($handle === false) {
            fclose($directory);
            throw new RuntimeException('Die sichere Update-Zwischenablage konnte nicht erstellt werden.');
        }
        try {
            try {
                if (fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)
                    || !@chmod($temp, $mode) || !@fsync($handle)) {
                    throw new RuntimeException('Die Update-Zwischenablage konnte nicht vollständig geschrieben werden.');
                }
            } finally {
                fclose($handle);
            }
            if ($verify !== null) {
                $verify($temp);
            }
            if (!@rename($temp, $path)) {
                throw new RuntimeException('Der atomare Dateiaustausch ist nicht möglich.');
            }
            if (!@fsync($directory)) {
                throw new RuntimeException('Der atomare Dateiaustausch konnte nicht dauerhaft bestätigt werden.');
            }
        } finally {
            fclose($directory);
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    protected function locked(callable $work): mixed
    {
        $this->requireTrustedInstallation();
        $path = $this->private . '/' . self::LOCK;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Die Update-Sperrdatei ist nicht sicher.');
        }
        if (file_exists($path)) {
            $this->requireOwnedRegular($path, true);
        }
        $old = umask(0077);
        try {
            $handle = @fopen($path, 'c');
        } finally {
            umask($old);
        }
        if ($handle === false) {
            throw new RuntimeException('Die Update-Sperre ist nicht verfügbar.');
        }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Ein Update oder eine Rücknahme läuft bereits.');
            }
            $this->requireOwnedRegular($path, true);
            $opened = fstat($handle);
            $named = @lstat($path);
            if ($opened === false || $named === false || $opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev']) {
                throw new RuntimeException('Die Update-Sperrdatei wurde ausgetauscht.');
            }
            return $work();
        } finally {
            fclose($handle);
        }
    }
}
