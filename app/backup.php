<?php
declare(strict_types=1);

namespace HybridCms\Backup;

require_once __DIR__ . '/backup-integrity.php';
require_once __DIR__ . '/plugins.php';
require_once __DIR__ . '/media.php';
// Only the fixed, deployed site adapter is trusted; no backup-controlled code paths.
if (is_file(__DIR__ . '/site/backup-capabilities.php')) {
    require_once __DIR__ . '/site/backup-capabilities.php';
}

const SCHEMA_VERSION = 3;

class BackupValidationException extends \RuntimeException {}
class BackupTargetException extends \InvalidArgumentException {}
class BackupSwitchException extends \RuntimeException {}
class BackupFileException extends \RuntimeException {}

const MAX_STANDARD_CLI_IMPORT_BYTES = 32 * 1024 * 1024;
const MAX_CLI_IMPORT_BYTES = 256 * 1024 * 1024;

function cliImportLimit(): int
{
    return \HybridCms\Media\archiveBackupAllowed() ? MAX_CLI_IMPORT_BYTES : MAX_STANDARD_CLI_IMPORT_BYTES;
}

/** Limit the allocation overhead of a large JSON document before decoding it. */
function assertArchiveJsonSize(string $raw): void
{
    $length = strlen($raw);
    if ($length <= MAX_STANDARD_CLI_IMPORT_BYTES) {
        return;
    }
    $offset = 0;
    $structure = 0;
    $quoted = false;
    while ($offset < $length) {
        $offset += strcspn($raw, $quoted ? "\"\\" : '"{}[],:', $offset);
        if ($offset >= $length) {
            break;
        }
        $character = $raw[$offset++];
        if ($character === '"') {
            $quoted = !$quoted;
        } elseif ($quoted) {
            $offset++; // Skip an escaped byte.
        } elseif (++$structure > 1000000) {
            throw new BackupFileException('Die Struktur des Archiv-Backups ist zu groß.');
        }
    }
}

function addBackupProblem(array &$problems, string $message, string $fixHint): void
{
    $problems[] = [
        'severity' => 'error',
        'message' => $message,
        'fixHint' => $fixHint,
    ];
}

function normalizeBackupList(array $backup, string $key, string $missingMessage, string $fixHint, array &$problems): array
{
    $value = $backup['data'][$key] ?? null;
    if (is_array($value) && array_is_list($value)) {
        return $value;
    }
    addBackupProblem($problems, $missingMessage, $fixHint);
    return [];
}

function validateBackupHeader(array $backup, array &$problems): void
{
    if (!in_array($backup['schema_version'] ?? null, [1, 2, SCHEMA_VERSION], true)) {
        addBackupProblem($problems, 'Die Backup-Schema-Version wird nicht unterstützt.', 'Eine kompatible CMS-06-Version oder das unveränderte Originalformat verwenden.');
    }
    if (!is_string($backup['exported_at'] ?? null) || $backup['exported_at'] === '') {
        addBackupProblem($problems, 'Das Exportdatum fehlt.', 'Das Backup erneut aus einer CMS-Installation erzeugen.');
    }
    if (!in_array($backup['source_storage'] ?? null, ['json','sqlite','mysql'], true)) {
        addBackupProblem($problems, 'Der Quellspeicher ist nicht dokumentiert.', 'Das Backup erneut exportieren.');
    }
    $settings = $backup['settings'] ?? [];
    if (!is_array($settings) || array_diff(array_keys($settings), ['site_name']) !== []
        || array_intersect(['password','password_hash','database_password'], array_keys($backup)) !== []) {
        addBackupProblem($problems, 'Das Backup enthält unbekannte Einstellungen oder Zugangsdaten.', BACKUP_INVALID_RESTORE);
    }
    $name = $settings['site_name'] ?? null;
    if ($name !== null && (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120)) {
        addBackupProblem($problems, 'Der gesicherte Seitenname ist ungültig.', BACKUP_INVALID_RESTORE);
    }
}

function validateBackupContent(array $content, array &$problems, array &$statusCounts): array
{
    $ids = [];
    $slugs = [];
    foreach ($content as $index => $row) {
        $id = is_array($row) ? backupId($row['id'] ?? null) : null;
        if ($id === null || !validClassicBackupFields($row) || backupId($row['version'] ?? null) === null
            || !backupFieldsAreStrings($row, ['excerpt','body','published_at'])
            || !array_key_exists('published_version_id', $row)
            || isset($ids[$id]) || isset($slugs[$row['slug']])) {
            addBackupProblem($problems, "Inhalt $index ist ungültig oder doppelt.", BACKUP_INVALID_RESTORE);
            continue;
        }
        $ids[$id] = $slugs[$row['slug']] = true;
        $statusCounts[$row['status']]++;
    }
    return $ids;
}

function validateBackupStructured(array $structured, array &$problems, array &$statusCounts): array
{
    $ids = [];
    $slugs = [];
    foreach ($structured as $index => $row) {
        $id = is_array($row) ? backupId($row['id'] ?? null) : null;
        if ($id === null || !backupFieldsAreStrings($row, ['title','slug','summary','body','created_at','updated_at'])
            || trim($row['title']) === '' || mb_strlen($row['title']) > 180
            || strlen($row['slug']) > 100 || preg_match('~\A[a-z0-9]+(?:-[a-z0-9]+)*\z~D', $row['slug']) !== 1
            || !in_array($row['type'] ?? null, ['service','reference','project','chapter','source','topic'], true)
            || !in_array($row['status'] ?? null, ['draft','published','withdrawn'], true)
            || backupId($row['version'] ?? null) === null || isset($ids[$id]) || isset($slugs[$row['slug']])) {
            addBackupProblem($problems, "Strukturierter Datensatz $index ist ungültig oder doppelt.", BACKUP_INVALID_RESTORE);
            continue;
        }
        $ids[$id] = $slugs[$row['slug']] = true;
        $statusCounts[$row['status']]++;
    }
    return $ids;
}

function validateBackupRelations(array $relations, array $structuredIds, array &$problems): void
{
    $keys = [];
    foreach ($relations as $index => $relation) {
        $source = is_array($relation) ? backupId($relation['source_id'] ?? null) : null;
        $target = is_array($relation) ? backupId($relation['target_id'] ?? null) : null;
        $type = is_array($relation) ? ($relation['relation_type'] ?? null) : null;
        if (!isset($structuredIds[$source], $structuredIds[$target])
            || !in_array($type, ['belongsTo','references','partOf','cites','relatedTo'], true)
            || isset($keys[$source][$type][$target])) {
            addBackupProblem($problems, "Beziehung $index ist ungültig oder verweist auf fehlende Datensätze.", BACKUP_INVALID_RESTORE);
            continue;
        }
        $keys[$source][$type][$target] = true;
    }
}

function validateBackupRedirects(array $redirects, array &$problems): void
{
    $oldPaths = [];
    $ids = [];
    foreach ($redirects as $index => $redirect) {
        $id = is_array($redirect) ? backupId($redirect['id'] ?? null) : null;
        try {
            if ($id === null || !backupFieldsAreStrings($redirect, ['old_path','new_path','created_at','source'])) {
                throw new BackupValidationException();
            }
            $canonical = \HybridCms\Redirects\validateRedirect($redirect);
            if ($canonical !== array_replace($canonical, array_intersect_key($redirect, $canonical))) {
                throw new BackupValidationException();
            }
            if (isset($oldPaths[$canonical['old_path']]) || isset($ids[$id])) {
                throw new BackupValidationException();
            }
            $oldPaths[$canonical['old_path']] = $ids[$id] = true;
        } catch (\InvalidArgumentException|BackupValidationException) {
            addBackupProblem($problems, "Redirect $index ist ungültig oder kommt mehrfach vor.", BACKUP_INVALID_RESTORE);
        }
    }
}

/**
 * The native backup format admits only these fixed datasets. A trusted site
 * adapter can validate the existing editorial_model format; it cannot extend
 * this allowlist or enable a legacy unified authority.
 */
const BACKUP_NATIVE_DATASETS = [
    'content','structured_content','structured_relations','versions','working_drafts',
    'redirects','structured_versions','plugin_state','calculator_state','media_state','media_files',
    'editorial_model','unified_content','unified_migration',
];

function validateBackupDatasets(array $backup, array &$problems): void
{
    $data = $backup['data'] ?? null;
    if (!is_array($data)) { return; }
    if (array_diff(array_keys($data), BACKUP_NATIVE_DATASETS) !== []) {
        addBackupProblem($problems, 'Die Sicherung enthält unbekannte Datensätze.', BACKUP_INVALID_RESTORE);
    }
    $editorial = backupEditorialObjectKeys($data);
    if (array_intersect($editorial, ['unified_content','unified_migration']) !== []) {
        addBackupProblem($problems, 'Die Sicherung enthält einen früheren Unified-Datenstand; eine automatische Wiederherstellung ist nicht sicher.',
            'Unverändertes Original erhalten und eine geprüfte Offline-Datenmigration durchführen.');
    }
    if (!in_array('editorial_model', $editorial, true)) { return; }
    try {
        $supported = function_exists('\HybridCms\Site\BackupCapabilities\validateEditorialModel')
            && \HybridCms\Site\BackupCapabilities\validateEditorialModel($data['editorial_model']);
    } catch (\Throwable) { $supported = false; }
    if (!$supported) {
        addBackupProblem($problems, 'Dieses CMS unterstützt die redaktionellen Zusatzdaten der Quellinstallation nicht oder die Daten sind ungültig.',
            'Eine vollständige Wiederherstellung mit dem kompatiblen Quell-CMS oder der geprüften Datenmigration durchführen.');
    }
}

function assertBackupTargetCapabilities(\StarterStorage $store, array $data): void
{
    if (function_exists('\HybridCms\Site\BackupCapabilities\assertRestoreTarget')) {
        \HybridCms\Site\BackupCapabilities\assertRestoreTarget($store, $data);
    } elseif (backupEditorialObjectKeys($data) !== []) {
        throw new BackupTargetException('Die Zielinstallation unterstützt die redaktionellen Zusatzdaten nicht.');
    }
}

function validateBackup(array $backup, bool $externalMediaFiles = false): array
{
    $problems = [];
    validateBackupHeader($backup, $problems);
    validateFullOnlyEditorialScope($backup, $problems);
    validateBackupDatasets($backup, $problems);
    $content = normalizeBackupList($backup, 'content', 'Die Inhaltsliste fehlt oder ist ungültig.', 'Ein neues konsistentes Backup erzeugen.', $problems);
    $structured = normalizeBackupList($backup, 'structured_content', 'Die Liste strukturierter Inhalte fehlt.', 'Ein neues Backup erzeugen.', $problems);
    $relations = normalizeBackupList($backup, 'structured_relations', 'Die Beziehungsliste fehlt.', 'Beziehungen erneut exportieren.', $problems);
    $versions = normalizeBackupList($backup, 'versions', 'Die Fassungsliste fehlt.', 'Ein Backup mit Fassungen oder der Option CMS-04 erzeugen.', $problems);
    $redirects = normalizeBackupList($backup, 'redirects', 'Die Redirect-Liste fehlt.', 'Ein neues Backup erzeugen.', $problems);
    $drafts = $backup['data']['working_drafts'] ?? null;
    // The original JSON writer stored these rows in a map keyed by content ID.
    if (!is_array($drafts)) {
        addBackupProblem($problems, 'Die Liste der Arbeitsentwürfe fehlt.', BACKUP_INVALID_RESTORE);
        $drafts = [];
    }
    $statusCounts = ['draft' => 0, 'published' => 0, 'withdrawn' => 0];
    $contentIds = validateBackupContent($content, $problems, $statusCounts);
    validateBackupHistory($content, $contentIds, $versions, $drafts, $problems);
    $structuredIds = validateBackupStructured($structured, $problems, $statusCounts);
    validateBackupRelations($relations, $structuredIds, $problems);
    $structuredVersions = [];
    if (in_array($backup['schema_version'] ?? null, [2, SCHEMA_VERSION], true)) {
        $structuredVersions = normalizeBackupList($backup, 'structured_versions',
            'Liste der strukturierten Fassungen fehlt.', BACKUP_INVALID_RESTORE, $problems);
        // Skip dependent validation if an earlier primitive already failed.
        if ($problems === []) { validateStructuredRevisions($structured, $relations, $structuredVersions, $problems); }
    } elseif (array_key_exists('structured_versions', is_array($backup['data'] ?? null) ? $backup['data'] : [])) {
        addBackupProblem($problems, 'Versionsliste in einem alten Backup ist nicht zulässig.', BACKUP_INVALID_RESTORE);
    }
    validateBackupRedirects($redirects, $problems);
    $mediaState = $backup['data']['media_state'] ?? null;
    $mediaFiles = $backup['data']['media_files'] ?? null;
    if (($backup['schema_version'] ?? null) === SCHEMA_VERSION) {
        try {
            if (!is_array($mediaState) || ($externalMediaFiles
                ? array_key_exists('media_files', $backup['data'] ?? [])
                : (!is_array($mediaFiles) || !array_is_list($mediaFiles)))) {
                throw new \InvalidArgumentException();
            }
            \HybridCms\Media\normalizeState($mediaState);
            if (!$externalMediaFiles) {
                \HybridCms\Media\validateFileBundle($mediaState, $mediaFiles);
            }
        } catch (\Throwable) {
            addBackupProblem($problems, 'CMS-09-Mediendaten oder externe Dateien sind ungültig.', BACKUP_INVALID_RESTORE);
        }
    } elseif ($mediaState !== null || $mediaFiles !== null) {
        addBackupProblem($problems, 'CMS-09-Medien in einem älteren Backupformat sind nicht zulässig.', BACKUP_INVALID_RESTORE);
    }
    foreach (['plugin_state', 'calculator_state'] as $key) {
        if (!array_key_exists($key, $backup['data'] ?? [])) { continue; }
        $rows = $backup['data'][$key];
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 1) {
            addBackupProblem($problems, 'Zusätzlicher Zustand ist ungültig.', BACKUP_INVALID_RESTORE);
            continue;
        }
        foreach ($rows as $row) {
            try {
                if (!is_array($row) || ($row['id'] ?? null) !== 1 || !is_array($row['state'] ?? null)
                    || array_diff(array_keys($row), ['id','state']) !== []) {
                    throw new \InvalidArgumentException();
                }
                if ($key === 'plugin_state') {
                    $checked = \HybridCms\Plugins\validateState($row['state']);
                    $problemsFound = $checked['problems'];
                    unset($checked['problems']);
                    if ($problemsFound !== [] || $checked != $row['state']) { throw new \InvalidArgumentException(); }
                } else {
                    if (array_diff(array_keys($row['state']), ['revision','definitions']) !== []) { throw new \InvalidArgumentException(); }
                    \starterCalculatorState($row['state']);
                }
            } catch (\InvalidArgumentException|\StorageException|\JsonException) {
                addBackupProblem($problems, 'Zusätzlicher Zustand ist ungültig.', BACKUP_INVALID_RESTORE);
            }
        }
    }
    $counts = [
        'content' => count($content),
        'structured_content' => count($structured),
        'relations' => count($relations),
        'versions' => count($versions),
        'working_drafts' => count($drafts),
        'structured_versions' => count($structuredVersions),
        'redirects' => count($redirects),
        'media' => is_array($mediaState) ? count($mediaState['items'] ?? []) : 0,
        'status' => $statusCounts,
    ];
    $hasErrors = array_filter($problems, static fn(array $problem): bool => $problem['severity'] === 'error');
    return ['valid' => $hasErrors === [], 'problems' => $problems, 'counts' => $counts];
}

function exportBackup(\StarterStorage $store, array $options = []): array
{
    $normalized = [
        'contents' => (bool)($options['contents'] ?? true),
        'drafts' => (bool)($options['drafts'] ?? true),
        'versions' => (bool)($options['versions'] ?? true),
        'relations' => (bool)($options['relations'] ?? true),
        'redirects' => (bool)($options['redirects'] ?? true),
        'settings' => (bool)($options['settings'] ?? true),
    ];
    $snapshot = $store->exportSnapshot();
    if (isset($snapshot['media_state'])) {
        $snapshot['media_files'] = \HybridCms\Media\exportFiles($store, $snapshot['media_state']);
    }
    if (!in_array(false, $normalized, true) && ($snapshot['plugin_state'] ?? []) === []
        && is_file(\HybridCms\Plugins\stateFile())) {
        throw new BackupValidationException('Bitte vor der vollständigen Sicherung bin/migrate-plugins.php ausführen.');
    }
    $backup = [
        'schema_version' => isset($snapshot['media_state']) ? SCHEMA_VERSION : (isset($snapshot['structured_versions']) ? 2 : 1),
        'exported_at' => gmdate('c'),
        'source_storage' => $store->backupStorageName(),
        'scope' => $normalized,
        'settings' => $normalized['settings'] ? ['site_name' => $store->name()] : ['site_name' => null],
        'data' => $snapshot,
    ];
    // Validate the unfiltered source as complete before applying the caller's
    // scope; then validate the selected data separately (including privacy).
    assertValidBackup(array_replace($backup, [
        'scope'=>array_fill_keys(array_keys($normalized), true),
        'settings'=>['site_name'=>$store->name()],
    ]));
    $backup['data'] = selectBackupData(canonicalBackupData($snapshot), $normalized);
    $backup['counts'] = assertValidBackup($backup)['counts'];
    return $backup;
}

function assertValidBackup(array $backup, bool $externalMediaFiles = false): array
{
    $validation = validateBackup($backup, $externalMediaFiles);
    if (!$validation['valid']) {
        throw new BackupValidationException('Backup-Prüfung fehlgeschlagen: ' . implode(' ', array_column($validation['problems'], 'message')));
    }
    return $validation;
}

function restoreTargetFingerprint(string $siteName, array $metadata): string
{
    return hash('sha256', json_encode([$siteName, canonicalBackupData($metadata)],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function assertMatchingRestoreTarget(string $expected, string $siteName, array $metadata): void
{
    if (!hash_equals($expected, restoreTargetFingerprint($siteName, $metadata))) {
        throw new \StorageValidationException('Der vorhandene Datenstand wurde seit der Vorher-Sicherung geändert. Bitte erneut prüfen.');
    }
}

function importBackup(\StarterStorage $store, array $backup, array $options = []): array
{
    $replaceExisting = ($options['replace_existing'] ?? false) === true;
    $preserveMediaIdentity = ($options['preserve_media_identity'] ?? false) === true;
    $externalMediaDirectory = $options['external_media_directory'] ?? null;
    if ($externalMediaDirectory !== null &&
        (!is_string($externalMediaDirectory) || $externalMediaDirectory === '')) {
        throw new BackupFileException('Das externe Medienverzeichnis ist ungültig.');
    }
    $externalMediaFiles = is_string($externalMediaDirectory);
    if ($preserveMediaIdentity && (!$replaceExisting || !$externalMediaFiles ||
        !is_string($options['expected_target'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D',$options['expected_target']))) {
        throw new BackupTargetException('Identitätserhaltende Übernahme benötigt ein geprüftes vollständiges ZIP und einen erwarteten Zielstand.');
    }
    if ($replaceExisting && (!$externalMediaFiles || ($options['demo_must_be_empty'] ?? false) === true)) {
        throw new BackupTargetException('Nur eine geprüfte CMS-Vollsicherung darf vorhandene Daten ersetzen.');
    }
    assertValidBackup($backup, $externalMediaFiles);
    if (!$replaceExisting && ($options['target_must_be_empty'] ?? true) !== true) {
        throw new BackupTargetException('Die Wiederherstellung benötigt eine bestätigte neue oder leere Zielinstanz.');
    }
    assertBackupTargetCapabilities($store, $backup['data']);
    // Unknown or unsupported datasets have already failed validation. Never silently drop them.
    $backup['data'] = canonicalBackupData($backup['data']);
    if ($backup['schema_version'] === 1) {
        $backup['data'] = hydrateLegacyStructuredBackup($backup['data']);
        $backup['schema_version'] = 2;
    }
    $previousMediaState = $replaceExisting ? $store->mediaState() : null;
    if (isset($options['expected_target']) &&
        ((isset($backup['data']['media_state']) && $previousMediaState === null) ||
            (($backup['data']['calculator_state'] ?? []) !== [] && $store->optionalCalculatorState() === null))) {
        throw new BackupTargetException('Bitte die notwendigen Speicher-Migrationen vor dem Ersetzen ausführen.');
    }
    if ($preserveMediaIdentity) {
        $current = $store->exportSnapshot();
        foreach (['plugin_state','calculator_state','media_state'] as $optional) {
            if ((!empty($current[$optional])) !== (!empty($backup['data'][$optional]))) {
                throw new BackupTargetException('Optionale Speicher müssen vor der identitätserhaltenden Übernahme separat übereinstimmen.');
            }
        }
    }
    $sourceMediaKeys = $replaceExisting && !$preserveMediaIdentity ? rekeyBackupMedia($backup['data']) : [];
    assertValidBackup($backup, $externalMediaFiles);
    if (($backup['data']['calculator_state'] ?? []) !== [] && $store->optionalCalculatorState() === null) {
        $store->migrateCalculators();
    }
    $createdMediaFiles = [];
    if (isset($backup['data']['media_state'])) {
        if ($store->mediaState() === null) { $store->migrateMedia(); }
        if ($externalMediaFiles) {
            $createdMediaFiles = \HybridCms\Media\restoreFilesFromDirectory(
                $store,
                $backup['data']['media_state'],
                $externalMediaDirectory,
                $sourceMediaKeys,
                $preserveMediaIdentity,
            );
        } else {
            $createdMediaFiles = \HybridCms\Media\restoreFiles(
                $store,
                $backup['data']['media_state'],
                $backup['data']['media_files'],
            );
        }
    }
    try {
        $result = $store->restoreSnapshot($backup, $options);
    } catch (\Throwable $error) {
        \HybridCms\Media\removeCreatedFiles($store, $createdMediaFiles);
        throw $error;
    }
    if ($replaceExisting && !$preserveMediaIdentity && $previousMediaState !== null) {
        $cleanupWarnings = \HybridCms\Media\removeStateFiles($store, $previousMediaState);
        if ($cleanupWarnings !== []) { $result['cleanup_warnings'] = $cleanupWarnings; }
    }
    if ($preserveMediaIdentity) { $result['retained_previous_media'] = true; }
    return $result;
}

function rekeyBackupMedia(array &$data): array
{
    if (!isset($data['media_state'])) { return []; }
    if (($data['media_state']['items'] ?? []) === [] && ($data['media_state']['versions'] ?? []) === []) {
        return [];
    }
    $state = \HybridCms\Media\normalizeState($data['media_state']);
    $sourceToTarget = [];
    $targetToSource = [];
    $itemKeys = [];
    foreach ($state['items'] as &$item) {
        $sourceKey = $item['storageKey'];
        $targetKey = bin2hex(random_bytes(16));
        while (isset($targetToSource[$targetKey])) { $targetKey = bin2hex(random_bytes(16)); }
        $sourceToTarget[$sourceKey] = $targetKey;
        $targetToSource[$targetKey] = $sourceKey;
        $itemKeys[$item['id']] = $targetKey;
        $item = rekeyMediaItem($item, $targetKey);
    }
    unset($item);
    foreach ($state['versions'] as &$version) {
        $targetKey = $itemKeys[$version['media_id']] ?? null;
        if (is_string($targetKey)) {
            $version['snapshot'] = rekeyMediaItem($version['snapshot'], $targetKey);
        }
    }
    unset($version);
    $data['media_state'] = $state;
    if (isset($data['media_files'])) {
        foreach ($data['media_files'] as &$entry) {
            $entry['storage_key'] = $sourceToTarget[$entry['storage_key']] ?? $entry['storage_key'];
        }
        unset($entry);
    }
    return $targetToSource;
}

function rekeyMediaItem(array $item, string $storageKey): array
{
    $item['storageKey'] = $storageKey;
    if ($item['path'] !== '') {
        $item['path'] = 'media/' . $storageKey . '/' . basename($item['path']);
    }
    foreach ($item['variants'] as &$variant) {
        $variant['path'] = 'media/' . $storageKey . '/' . basename($variant['path']);
    }
    unset($variant);
    if (isset($item['sourceFiles'])) {
        foreach ($item['sourceFiles'] as &$source) {
            $source['path'] = 'media/' . $storageKey . '/' . basename($source['path']);
        }
        unset($source);
    }
    return $item;
}

function switchStorage(string $target): array
{
    if (!in_array($target, ['json', 'sqlite', 'mysql'], true)) {
        throw new BackupTargetException('Ungültiges Zielsystem.');
    }
    return \starterLocked('install.lock', LOCK_EX, static fn(): array => switchLockedStorage($target));
}

function switchLockedStorage(string $target): array
{
    $source = \starterStorage();
    if ($source->backupStorageName() === $target) {
        throw new BackupTargetException('Der gewählte Speicher ist bereits aktiv.');
    }
    if ($source->passwordVersion() === '') {
        throw new BackupSwitchException('Zuerst die Administrator-Anmeldung der Quellinstallation einrichten.');
    }
    if (!$source->structuredVersioningReady()) {
        throw new BackupSwitchException(\STORAGE_STRUCTURED_MIGRATION_REQUIRED);
    }
    if ($source->pluginState() === null) {
        throw new BackupSwitchException('Bitte vor dem Speicherwechsel bin/migrate-plugins.php ausführen.');
    }
    $backup = exportBackup($source);
    $installation = bin2hex(random_bytes(16));
    $name = $source->name();
    $targetStore = null;
    $targetConfig = ['schema'=>1,'driver'=>$target,'installation'=>$installation];
    if ($target === 'json') {
        $path = \starterPrivateFile('content.json');
        if (file_exists($path)) { throw new BackupTargetException('JSON-Ziel ist nicht leer.'); }
        \StarterJsonStorage::initialize($name,$installation);
        $targetStore = new \StarterJsonStorage($installation);
    } elseif ($target === 'sqlite') {
        $path = \starterPrivateFile('site.sqlite');
        if (file_exists($path)) { throw new BackupTargetException('SQLite-Ziel ist nicht leer.'); }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) { throw new BackupSwitchException('PDO SQLite fehlt.'); }
        \starterInitializeSqlite($name,$installation);
        $targetStore = new \StarterSqlStorage(\starterSqliteConnect(),false,$installation);
    } else {
        $targetSql = \starterMysqlTarget();
        $pdo = \starterMysqlConnect($targetSql);
        if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
            throw new BackupTargetException('MariaDB-Ziel ist nicht leer.');
        }
        \StarterSqlStorage::initialize($pdo,true,$name,$installation);
        $targetStore = new \StarterSqlStorage($pdo,true,$installation);
        $targetConfig['target'] = \starterMysqlId($targetSql);
    }
    $result = importBackup($targetStore,$backup,['target_must_be_empty'=>true]);
    $restored = exportBackup($targetStore);
    $latest = exportBackup($source);
    if ($restored['data'] !== $backup['data'] || $restored['settings'] !== $backup['settings']
        || $latest['data'] !== $backup['data'] || $latest['settings'] !== $backup['settings']) {
        throw new BackupSwitchException('Quell- und Zielbestand stimmen nicht exakt überein; die Quelle bleibt aktiv.');
    }
    // A same-site move transfers authentication internally, never via an export.
    $source->copySwitchAuthenticationTo($targetStore);
    if (!hash_equals($source->passwordVersion(), $targetStore->passwordVersion())) {
        throw new BackupSwitchException('Administrator-Anmeldung stimmt nach dem Wechsel nicht überein.');
    }
    $configPath = \starterPrivateFile('storage.json');
    \starterAtomicJson($configPath,$targetConfig);
    return [
        'switched'=>true,
        'source'=>$source->backupStorageName(),
        'target'=>$target,
        'counts'=>$result['counts'],
    ];
}
