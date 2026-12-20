<?php
declare(strict_types=1);

namespace HybridCms\Backup;

const SCHEMA_VERSION = 1;

class BackupValidationException extends \RuntimeException {}
class BackupTargetException extends \InvalidArgumentException {}
class BackupSwitchException extends \RuntimeException {}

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
    if (($backup['schema_version'] ?? null) !== SCHEMA_VERSION) {
        addBackupProblem($problems, 'Die Backup-Schema-Version wird nicht unterstützt.', 'Eine kompatible CMS-06-Version oder das unveränderte Originalformat verwenden.');
    }
    if (!is_string($backup['exported_at'] ?? null) || $backup['exported_at'] === '') {
        addBackupProblem($problems, 'Das Exportdatum fehlt.', 'Das Backup erneut aus einer CMS-Installation erzeugen.');
    }
    if (!isset($backup['source_storage']) || !is_string($backup['source_storage'])) {
        addBackupProblem($problems, 'Der Quellspeicher ist nicht dokumentiert.', 'Das Backup erneut exportieren.');
    }
    $settings = $backup['settings'] ?? [];
    $secretFound = isset($backup['password_hash']) || isset($backup['password']) || isset($backup['database_password'])
        || (is_array($settings) && (
            array_key_exists('password_hash', $settings)
            || array_key_exists('password', $settings)
            || array_key_exists('database_password', $settings)
        ));
    if ($secretFound) {
        addBackupProblem($problems, 'Das Backup enthält Zugangsdaten oder einen Passwort-Hash.', 'Das Backup verwerfen und einen neuen Export ohne Zugangsdaten erstellen.');
    }
}

function validateBackupContent(array $content, array &$problems, array &$statusCounts): array
{
    $ids = [];
    foreach ($content as $index => $row) {
        if (!is_array($row)) {
            addBackupProblem($problems, "Inhalt $index ist kein Datensatz.", 'Fehlerhafte Datensätze aus dem Backup entfernen.');
            continue;
        }
        $id = (int)($row['id'] ?? 0);
        $status = (string)($row['status'] ?? '');
        if ($id < 1 || (string)($row['title'] ?? '') === '' || (string)($row['slug'] ?? '') === '') {
            addBackupProblem($problems, "Inhalt $index hat eine fehlende ID, einen Titel oder eine Adresse.", 'Pflichtfelder im Quellspeicher ergänzen und erneut exportieren.');
        }
        if (isset($ids[$id])) {
            addBackupProblem($problems, "Die Inhalts-ID $id kommt mehrfach vor.", 'Inhaltsdaten erneut exportieren.');
        }
        $ids[$id] = true;
        if (!in_array($status, ['draft', 'published'], true)) {
            addBackupProblem($problems, "Ungültiger Status '$status' bei Inhalt $id.", 'Nur draft oder published verwenden.');
        } else {
            $statusCounts[$status]++;
        }
    }
    return $ids;
}

function validateBackupStructured(array $structured, array &$problems, array &$statusCounts): array
{
    $ids = [];
    foreach ($structured as $row) {
        if (!is_array($row)) {
            addBackupProblem($problems, 'Ein strukturierter Datensatz ist ungültig.', 'Datensatz wiederherstellen oder exportieren.');
            continue;
        }
        $id = (int)($row['id'] ?? 0);
        $status = (string)($row['status'] ?? '');
        if ($id < 1) {
            addBackupProblem($problems, 'Ein strukturierter Datensatz hat keine gültige ID.', 'Datensatz-ID ergänzen.');
        }
        $ids[$id] = true;
        if (!in_array($status, ['draft', 'published', 'withdrawn'], true)) {
            addBackupProblem($problems, "Ungültiger Status '$status' bei strukturiertem Datensatz $id.", 'Einen gültigen CMS-03-Status verwenden.');
        } else {
            $statusCounts[$status]++;
        }
    }
    return $ids;
}

function validateBackupRelations(array $relations, array $structuredIds, array &$problems): void
{
    foreach ($relations as $index => $relation) {
        if (!is_array($relation)) {
            addBackupProblem($problems, "Beziehung $index ist ungültig.", 'Beziehung entfernen oder korrigieren.');
            continue;
        }
        $source = (int)($relation['source_id'] ?? 0);
        $target = (int)($relation['target_id'] ?? 0);
        if (!isset($structuredIds[$source]) || !isset($structuredIds[$target])) {
            addBackupProblem($problems, "Beziehung $index verweist auf fehlende Datensätze.", 'Quellen- und Ziel-ID korrigieren.');
        }
    }
}

function validateBackupRedirects(array $redirects, array &$problems): void
{
    $oldPaths = [];
    foreach ($redirects as $index => $redirect) {
        if (!is_array($redirect)) {
            addBackupProblem($problems, "Redirect $index ist ungültig.", 'Redirect-Datensatz korrigieren.');
            continue;
        }
        $old = (string)($redirect['old_path'] ?? '');
        if ($old === '' || !str_starts_with($old, '/')) {
            addBackupProblem($problems, "Redirect $index hat keinen gültigen alten Pfad.", 'Alter Pfad muss mit / beginnen.');
        }
        if (isset($oldPaths[$old])) {
            addBackupProblem($problems, "Der alte Redirect-Pfad '$old' kommt mehrfach vor.", 'Duplikat entfernen.');
        }
        $oldPaths[$old] = true;
    }
}

function validateBackup(array $backup): array
{
    $problems = [];
    validateBackupHeader($backup, $problems);
    $content = normalizeBackupList($backup, 'content', 'Die Inhaltsliste fehlt oder ist ungültig.', 'Ein neues konsistentes Backup erzeugen.', $problems);
    $structured = normalizeBackupList($backup, 'structured_content', 'Die Liste strukturierter Inhalte fehlt.', 'Ein neues Backup erzeugen.', $problems);
    $relations = normalizeBackupList($backup, 'structured_relations', 'Die Beziehungsliste fehlt.', 'Beziehungen erneut exportieren.', $problems);
    $versions = normalizeBackupList($backup, 'versions', 'Die Fassungsliste fehlt.', 'Ein Backup mit Fassungen oder der Option CMS-04 erzeugen.', $problems);
    $redirects = normalizeBackupList($backup, 'redirects', 'Die Redirect-Liste fehlt.', 'Ein neues Backup erzeugen.', $problems);
    $statusCounts = ['draft' => 0, 'published' => 0, 'withdrawn' => 0];
    validateBackupContent($content, $problems, $statusCounts);
    $structuredIds = validateBackupStructured($structured, $problems, $statusCounts);
    validateBackupRelations($relations, $structuredIds, $problems);
    validateBackupRedirects($redirects, $problems);
    $counts = [
        'content' => count($content),
        'structured_content' => count($structured),
        'relations' => count($relations),
        'versions' => count($versions),
        'redirects' => count($redirects),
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
    $snapshot = $store->exportSnapshot($normalized);
    $backup = [
        'schema_version' => SCHEMA_VERSION,
        'exported_at' => gmdate('c'),
        'source_storage' => $store->name() !== '' ? $store->name() : 'unknown',
        'scope' => $normalized,
        'settings' => $normalized['settings'] ? ['site_name' => $store->name()] : ['site_name' => null],
        'data' => $snapshot,
    ];
    if (isset($backup['settings']['password_hash'])) {
        unset($backup['settings']['password_hash']);
    }
    $backup['source_storage'] = $store->backupStorageName();
    $backup['counts'] = validateBackup($backup)['counts'];
    return $backup;
}

function importBackup(\StarterStorage $store, array $backup, array $options = []): array
{
    $validation = validateBackup($backup);
    if (!$validation['valid']) {
        throw new BackupValidationException('Backup-Prüfung fehlgeschlagen: ' . implode(' ', array_column($validation['problems'], 'message')));
    }
    if (($options['target_must_be_empty'] ?? true) !== true) {
        throw new BackupTargetException('Die Wiederherstellung benötigt eine bestätigte neue oder leere Zielinstanz.');
    }
    return $store->restoreSnapshot($backup, $options);
}

function switchStorage(string $target): array
{
    if (!in_array($target, ['json', 'sqlite', 'mysql'], true)) {
        throw new BackupTargetException('Ungültiges Zielsystem.');
    }
    $source = \starter_storage();
    $backup = exportBackup($source);
    $validation = validateBackup($backup);
    if (!$validation['valid']) {
        throw new BackupValidationException('Speicherwechsel abgebrochen; Exportprüfung meldet Lücken.');
    }
    $installation = bin2hex(random_bytes(16));
    $name = $source->name();
    $targetStore = null;
    $targetConfig = ['schema'=>1,'driver'=>$target,'installation'=>$installation];
    if ($target === 'json') {
        $path = \starter_private_file('content.json');
        if (file_exists($path)) { throw new BackupTargetException('JSON-Ziel ist nicht leer.'); }
        \StarterJsonStorage::initialize($name,$installation);
        $targetStore = new \StarterJsonStorage($installation);
    } elseif ($target === 'sqlite') {
        $path = \starter_private_file('site.sqlite');
        if (file_exists($path)) { throw new BackupTargetException('SQLite-Ziel ist nicht leer.'); }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) { throw new BackupSwitchException('PDO SQLite fehlt.'); }
        $mask = umask(0077);
        try { $fresh = fopen($path,'x'); } finally { umask($mask); }
        if ($fresh === false) { throw new BackupSwitchException('SQLite-Ziel konnte nicht angelegt werden.'); }
        fclose($fresh);
        \StarterSqlStorage::initialize(\starter_sqlite_connect(),false,$name,$installation);
        $targetStore = new \StarterSqlStorage(\starter_sqlite_connect(),false,$installation);
    } else {
        $targetSql = \starter_mysql_target();
        $pdo = \starter_mysql_connect($targetSql);
        if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
            throw new BackupTargetException('MariaDB-Ziel ist nicht leer.');
        }
        \StarterSqlStorage::initialize($pdo,true,$name,$installation);
        $targetStore = new \StarterSqlStorage($pdo,true,$installation);
        $targetConfig['target'] = \starter_mysql_id($targetSql);
    }
    $result = importBackup($targetStore,$backup,['target_must_be_empty'=>true]);
    $configPath = \starter_private_file('storage.json');
    \starter_atomic_json($configPath,$targetConfig);
    return [
        'switched'=>true,
        'source'=>$source->backupStorageName(),
        'target'=>$target,
        'counts'=>$result['counts'],
    ];
}
