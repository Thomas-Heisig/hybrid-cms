<?php
declare(strict_types=1);

namespace HybridCms\Update;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/atomic-core-patch.php';

/**
 * Offline, exact multi-file correction of existing approved program files.
 * Shares path, PHP validation, atomic replacement and the installation lock
 * with the single-file updater. No installation or database migration.
 */
final class AtomicProgramPackage extends AtomicCorePatch
{
    private const JOURNAL = 'core-package-rollback.json';
    private const MAX_JOURNAL = 4_000_000;
    private const MIN_FILES = 2;
    private const MAX_TOTAL_BYTES = 2_500_000;
    // v2 explicitly broadens only the multi-file correction of existing
    // presentation, search and editorial validation modules. No installer,
    // access controls, storage, backup, configuration, or entrypoint changes.
    protected const FILES = [
        ...parent::FILES,
        'app/accessibility.php',
        'app/classic-metadata.php',
        'app/chronology.php',
        'app/diff.php',
        'app/page-blocks.php',
        'app/research.php',
        'app/search.php',
    ];

    /** afterWrite is solely an internal fault-injection seam for isolated tests. */
    public function __construct(string $root, string $private, private ?\Closure $afterWrite = null)
    {
        parent::__construct($root, $private);
    }

    /**
     * The exact target tree must contain only modifications to allowed regular
     * files and one release descriptor; its SHA is verified by UpdateChecker.
     */
    public static function compatibleFiles(string $manifest, string $diff, string $base, string $driver): array
    {
        if (strlen($manifest) > 16384) {
            throw new RuntimeException('Die Paketfreigabe überschreitet das Limit.');
        }
        try {
            $value = json_decode($manifest, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Die Paketfreigabe ist ungültig.');
        }
        if (!is_array($value)
            || array_diff(array_keys($value), ['format','base','files','backends','data_migration','config_change'])
            || !in_array($value['format'] ?? null, ['hybrid-cms-core-package-v1','hybrid-cms-core-package-v2'], true)
            || ($value['base'] ?? null) !== $base
            || ($value['data_migration'] ?? null) !== false || ($value['config_change'] ?? null) !== false
            || !is_array($value['backends'] ?? null) || !array_is_list($value['backends'])
            || array_filter($value['backends'], static fn(mixed $v): bool => !in_array($v, ['json','sqlite','mysql'], true))
            || !in_array($driver, $value['backends'], true) || !is_array($value['files'] ?? null)
            || !array_is_list($value['files'])) {
            throw new RuntimeException('Das Paket ist für diesen Ausgangsstand und Datenspeicher nicht freigegeben.');
        }
        $allowed = $value['format'] === 'hybrid-cms-core-package-v1' ? parent::FILES : self::FILES;
        $approved = self::validateManifestFiles($value['files'], $allowed);
        self::assertExactDiff($diff, $approved);
        return $approved;
    }

    private static function validateManifestFiles(array $files, array $allowed = self::FILES): array
    {
        if (count($files) < self::MIN_FILES || count($files) > count($allowed)) {
            throw new RuntimeException('Das Paket enthält nicht die zulässige Anzahl Programmdateien.');
        }
        $approved = [];
        foreach ($files as $file) {
            if (!is_array($file) || array_diff(array_keys($file), ['path','before','after'])
                || !in_array($file['path'] ?? null, $allowed, true)
                || !self::validHash($file['before'] ?? null) || !self::validHash($file['after'] ?? null)
                || $file['before'] === $file['after'] || isset($approved[$file['path']])) {
                throw new RuntimeException('Das Paket enthält einen unbekannten Pfad oder ungültige Prüfsummen.');
            }
            $approved[$file['path']] = $file;
        }
        ksort($approved, SORT_STRING);
        return array_values($approved);
    }

    private static function assertExactDiff(string $diff, array $approved): void
    {
        $parts = explode("\0", $diff);
        if (array_pop($parts) !== '' || count($parts) !== 2 * (count($approved) + 1)) {
            throw new RuntimeException('Das Paket enthält zusätzliche oder fehlende Dateiänderungen.');
        }
        $entries = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            if (isset($entries[$parts[$i + 1]])) {
                throw new RuntimeException('Das Paket enthält doppelte Dateieinträge.');
            }
            $entries[$parts[$i + 1]] = $parts[$i];
        }
        if (!in_array($entries['core-program-package.json'] ?? null, ['A','M'], true)) {
            throw new RuntimeException('Die Paketfreigabe ist nicht Teil des Zielstands.');
        }
        foreach ($approved as $file) {
            if (($entries[$file['path']] ?? null) !== 'M') {
                throw new RuntimeException('Das Paket verändert nicht ausschließlich bestehende freigegebene Programmdateien.');
            }
        }
    }

    public function plan(callable $candidate): array
    {
        return $this->locked(function () use ($candidate): array {
            return $this->packageDescription($this->preparePackage($candidate));
        });
    }

    public function apply(callable $candidate, ?string $expectedPlan = null): array
    {
        if (!self::validHash($expectedPlan)) {
            throw new RuntimeException('Zuerst den vollständigen Paketplan prüfen und ausdrücklich bestätigen.');
        }
        return $this->locked(function () use ($candidate, $expectedPlan): array {
            $data = $this->preparePackage($candidate);
            $plan = $this->packageDescription($data);
            if (!hash_equals($plan['fingerprint'], $expectedPlan)) {
                throw new RuntimeException('Der Paketplan ist veraltet. Keine Datei wurde verändert.');
            }
            $record = $this->makeJournal($data);
            $payload = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
            if (strlen($payload) > self::MAX_JOURNAL) {
                throw new RuntimeException('Die Paket-Rücknahmesicherung überschreitet ihr Lesegrenzenlimit.');
            }
            $this->atomic($this->private . '/' . self::JOURNAL, $payload, 0600);
            try {
                foreach ($data['files'] as $index => $file) {
                    $this->requireState($record['files'][$index], 'original');
                    $this->replaceProgram($record['files'][$index], $file['old'], $file['new']);
                    if ($this->afterWrite !== null) {
                        ($this->afterWrite)($index);
                    }
                }
                $this->requirePackageState($record, 'patched');
            } catch (Throwable $failure) {
                try {
                    $this->restorePackage($record);
                } catch (Throwable) {
                    throw new RuntimeException('Paketinstallation unterbrochen; automatische Rücknahme nicht bestätigt. Paketstatus prüfen und Rücknahme ausführen.');
                }
                throw $failure;
            }
            return $this->publicRecord($record);
        });
    }

    /** Validation and complete preflight happen before creating the durable rollback journal. */
    private function preparePackage(callable $candidate): array
    {
        $this->assertOriginalSinglePatch();
        if ($this->packageJournal() !== null) {
            throw new RuntimeException('Zuerst das vorherige Paket mit seiner Rücknahme-ID abschließen.');
        }
        $this->requireOwnedRegular($this->private . '/update.json');
        $data = $candidate();
        if (!is_array($data) || !self::validCommit($data['base'] ?? null) || !self::validCommit($data['target'] ?? null)
            || $data['base'] === $data['target'] || !is_string($data['reference'] ?? null)
            || !in_array($data['driver'] ?? null, ['json','sqlite','mysql'], true)
            || !self::validId($data['installation'] ?? null)
            || !is_array($data['files'] ?? null) || !array_is_list($data['files'])) {
            throw new RuntimeException('Die Paketdaten sind ungültig.');
        }
        if (!hash_equals($this->installation(), $data['installation'])) {
            throw new RuntimeException('Das Paket stammt aus einer anderen Installation.');
        }
        $approved = self::validateManifestFiles(array_map(static fn(array $entry): array => [
            'path'=>$entry['path'] ?? null, 'before'=>$entry['before'] ?? null, 'after'=>$entry['after'] ?? null,
        ], $data['files']));
        $byPath = array_column($data['files'], null, 'path');
        $data['files'] = [];
        foreach ($approved as $entry) {
            $data['files'][] = $this->prepareFile($byPath[$entry['path']], $entry);
        }
        $this->assertAggregateSize($data['files']);
        return $data;
    }

    /** Keep the worst-case base64 journal within its durable readback limit. */
    private function assertAggregateSize(array $files): void
    {
        $before = 0;
        $after = 0;
        foreach ($files as $file) {
            $before += strlen($file['old']);
            $after += strlen($file['new']);
        }
        if ($before > self::MAX_TOTAL_BYTES || $after > self::MAX_TOTAL_BYTES) {
            throw new RuntimeException('Das Paket überschreitet die Gesamtgröße der sicheren Rücknahmesicherung.');
        }
    }

    private function prepareFile(array $file, array $approved): array
    {
        $path = $this->path($approved['path']);
        if (!is_string($file['old'] ?? null) || !is_string($file['new'] ?? null)
            || strlen($file['old']) > self::MAX_BYTES || strlen($file['new']) > self::MAX_BYTES
            || !hash_equals($approved['before'], hash('sha256', $file['old']))
            || !hash_equals($approved['after'], hash('sha256', $file['new']))
            || $this->read($path) !== $file['old']) {
            throw new RuntimeException('Eine Programmdatei weicht von der freigegebenen Grundlage oder ihren Prüfsummen ab.');
        }
        $this->validatePhp($file['old']);
        $this->validatePhp($file['new']);
        $mode = $this->mode($path);
        $owner = fileowner($path);
        $group = filegroup($path);
        if (!is_int($owner) || !is_int($group)) {
            throw new RuntimeException('Dateieigentümer oder Dateigruppe konnte nicht geprüft werden.');
        }
        return $approved + ['old'=>$file['old'], 'new'=>$file['new'], 'mode'=>$mode, 'owner'=>$owner, 'group'=>$group];
    }

    private function packageDescription(array $data): array
    {
        $files = array_map(static fn(array $entry): array => [
            'path'=>$entry['path'], 'before'=>$entry['before'], 'after'=>$entry['after'],
            'size_before'=>strlen($entry['old']), 'size_after'=>strlen($entry['new']), 'mode'=>$entry['mode'],
        ], $data['files']);
        $plan = ['base'=>$data['base'], 'commit'=>$data['target'], 'driver'=>$data['driver'], 'files'=>$files];
        $attributes = array_map(static fn(array $entry): array => [$entry['owner'], $entry['group']], $data['files']);
        $plan['fingerprint'] = hash('sha256', json_encode([
            $plan, $this->root, $data['installation'], $data['reference'], $attributes,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        return $plan;
    }

    private function makeJournal(array $data): array
    {
        return [
            'schema'=>1, 'id'=>bin2hex(random_bytes(16)), 'previous_commit'=>$data['base'],
            'target_commit'=>$data['target'], 'installation'=>$data['installation'],
            'files'=>array_map(static fn(array $entry): array => [
                'path'=>$entry['path'], 'before'=>$entry['before'], 'after'=>$entry['after'], 'mode'=>$entry['mode'],
                'owner'=>$entry['owner'], 'group'=>$entry['group'], 'old'=>base64_encode($entry['old']),
            ], $data['files']),
        ];
    }

    private function publicRecord(array $record): array
    {
        return [
            'id'=>$record['id'], 'target_commit'=>$record['target_commit'],
            'paths'=>array_column($record['files'], 'path'),
        ];
    }

    public function rollback(string $id): array
    {
        return $this->locked(function () use ($id): array {
            $record = $this->packageJournal();
            if (!self::validId($id) || $record === null || !hash_equals($record['id'], $id)) {
                throw new RuntimeException('Keine passende Paket-Rücknahmesicherung vorhanden.');
            }
            $this->restorePackage($record);
            return $this->publicRecord($record);
        });
    }

    /** Never partially roll back when a file contains an unknown third-party edit. */
    private function restorePackage(array $record): void
    {
        $this->assertJournalInstallation($record);
        foreach ($record['files'] as $entry) {
            if (!in_array($this->fileState($entry), ['original','patched'], true)) {
                throw new RuntimeException('Eine Programmdatei weicht vom Journal ab. Keine Wiederherstellung begonnen.');
            }
        }
        foreach (array_reverse($record['files']) as $entry) {
            if ($this->fileState($entry) === 'patched') {
                $path = $this->path($entry['path']);
                $previous = base64_decode($entry['old'], true);
                $current = $this->read($path);
                if (!hash_equals($entry['after'], hash('sha256', $current))) {
                    throw new RuntimeException('Eine Programmdatei wurde während der Rücknahme verändert.');
                }
                $this->replaceProgram($entry, $current, $previous);
            } else {
                $this->requireState($entry, 'original');
            }
        }
        $this->requirePackageState($record, 'original');
        // A crash before this deletion leaves an idempotent, completely restored journal.
        $this->removeJournal();
    }

    private function removeJournal(): void
    {
        $directory = @fopen($this->private, 'r');
        if ($directory === false) {
            throw new RuntimeException('Das abgeschlossene Journal konnte nicht bestätigt werden.');
        }
        try {
            if (!@fsync($directory) || !@unlink($this->private . '/' . self::JOURNAL) || !@fsync($directory)) {
                throw new RuntimeException('Die Rücknahme wurde nicht dauerhaft bestätigt; Paketstatus prüfen.');
            }
        } finally {
            fclose($directory);
        }
    }

    public function status(): ?array
    {
        return $this->locked(function (): ?array {
            $record = $this->packageJournal();
            if ($record === null) {
                return null;
            }
            $this->assertJournalInstallation($record);
            $states = [];
            foreach ($record['files'] as $entry) {
                $states[$entry['path']] = $this->fileState($entry);
            }
            $different = array_unique(array_values($states));
            return [
                'id'=>$record['id'], 'commit'=>$record['target_commit'],
                'state'=>in_array('abweichend', $different, true) ? 'abweichend'
                    : (count($different) === 1 ? reset($different) : 'unterbrochen'),
                'files'=>$states,
            ];
        });
    }

    private function requirePackageState(array $record, string $expected): void
    {
        foreach ($record['files'] as $entry) {
            $this->requireState($entry, $expected);
        }
    }

    private function requireState(array $entry, string $expected): void
    {
        if ($this->fileState($entry) !== $expected) {
            throw new RuntimeException('Eine Programmdatei hat sich gegenüber dem erwarteten Zustand verändert.');
        }
    }

    private function fileState(array $entry): string
    {
        try {
            $path = $this->path($entry['path']);
            $state = $this->observed($entry);
            return fileowner($path) === $entry['owner'] && filegroup($path) === $entry['group']
                ? $state : 'abweichend';
        } catch (RuntimeException) {
            return 'abweichend';
        }
    }

    private function packageJournal(): ?array
    {
        $path = $this->private . '/' . self::JOURNAL;
        if (is_link($path)) {
            throw new RuntimeException('Die Paket-Rücknahmesicherung ist nicht sicher.');
        }
        if (!file_exists($path)) {
            return null;
        }
        $this->requireOwnedRegular($path, true);
        try {
            $record = json_decode($this->read($path, self::MAX_JOURNAL), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Die Paket-Rücknahmesicherung ist ungültig.');
        }
        if (!is_array($record) || ($record['schema'] ?? null) !== 1
            || !self::validId($record['id'] ?? null) || !self::validId($record['installation'] ?? null)
            || !self::validCommit($record['previous_commit'] ?? null) || !self::validCommit($record['target_commit'] ?? null)
            || !is_array($record['files'] ?? null) || !array_is_list($record['files'])) {
            throw new RuntimeException('Die Paket-Rücknahmesicherung ist ungültig.');
        }
        $seen = [];
        foreach ($record['files'] as $entry) {
            $this->validateJournalFile($entry);
            if (isset($seen[$entry['path']])) {
                throw new RuntimeException('Die Paket-Rücknahmesicherung enthält doppelte Dateien.');
            }
            $seen[$entry['path']] = true;
        }
        if (count($seen) < self::MIN_FILES || count($seen) > count(self::FILES)) {
            throw new RuntimeException('Die Paket-Rücknahmesicherung enthält nicht die erlaubte Dateianzahl.');
        }
        return $record;
    }

    private function validateJournalFile(mixed $entry): void
    {
        if (!is_array($entry) || !in_array($entry['path'] ?? null, self::FILES, true)
            || !self::validHash($entry['before'] ?? null) || !self::validHash($entry['after'] ?? null)
            || $entry['before'] === $entry['after']
            || !is_int($entry['mode'] ?? null) || $entry['mode'] < 0 || $entry['mode'] > 0777
            || !is_int($entry['owner'] ?? null) || $entry['owner'] !== $this->effectiveOwner()
            || !is_int($entry['group'] ?? null)
            || !is_string($entry['old'] ?? null)) {
            throw new RuntimeException('Die Paket-Rücknahmesicherung enthält ungültige Dateidaten.');
        }
        $old = base64_decode($entry['old'], true);
        if ($old === false || strlen($old) > self::MAX_BYTES || !hash_equals($entry['before'], hash('sha256', $old))) {
            throw new RuntimeException('Die originale Programmdatei hat nicht die erwartete Prüfsumme.');
        }
        $this->validatePhp($old);
    }

    private function installation(): string
    {
        $path = $this->private . '/storage.json';
        $this->requireOwnedRegular($path);
        $raw = $this->read($path, 4096);
        try {
            $descriptor = json_decode($raw, true, 6, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('Installationskennung nicht verfügbar.');
        }
        if (!is_array($descriptor) || ($descriptor['schema'] ?? null) !== 1
            || !self::validId($descriptor['installation'] ?? null)) {
            throw new RuntimeException('Installationskennung nicht verfügbar.');
        }
        return $descriptor['installation'];
    }

    private function assertJournalInstallation(array $record): void
    {
        if (!hash_equals($record['installation'], $this->installation())) {
            throw new RuntimeException('Paket-Rücknahmesicherung gehört nicht zu dieser Installation.');
        }
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{32}\z/D', $id) === 1;
    }

    private static function validHash(mixed $hash): bool
    {
        return is_string($hash) && preg_match('/\A[0-9a-f]{64}\z/D', $hash) === 1;
    }

    private static function validCommit(mixed $hash): bool
    {
        return is_string($hash) && preg_match('/\A[0-9a-f]{40}\z/D', $hash) === 1;
    }
}
