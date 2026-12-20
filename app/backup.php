<?php
declare(strict_types=1);

namespace HybridCms\Backup;

const SCHEMA_VERSION = 1;

function validateBackup(array $backup): array
{
    $problems = [];
    $add = static function(string $severity, string $message, string $fixHint) use (&$problems): void {
        $problems[] = ['severity' => $severity, 'message' => $message, 'fixHint' => $fixHint];
    };
    if (($backup['schema_version'] ?? null) !== SCHEMA_VERSION) {
        $add('error', 'Die Backup-Schema-Version wird nicht unterstützt.', 'Eine kompatible CMS-06-Version oder das unveränderte Originalformat verwenden.');
    }
    if (!is_string($backup['exported_at'] ?? null) || $backup['exported_at'] === '') {
        $add('error', 'Das Exportdatum fehlt.', 'Das Backup erneut aus einer CMS-Installation erzeugen.');
    }
    if (!isset($backup['source_storage']) || !is_string($backup['source_storage'])) {
        $add('error', 'Der Quellspeicher ist nicht dokumentiert.', 'Das Backup erneut exportieren.');
    }
    if (isset($backup['password_hash']) || isset($backup['password']) || isset($backup['database_password']) ||
        (isset($backup['settings']) && (array_key_exists('password_hash', $backup['settings']) || array_key_exists('password', $backup['settings'])))) {
        $add('error', 'Das Backup enthält Zugangsdaten oder einen Passwort-Hash.', 'Das Backup verwerfen und einen neuen Export ohne Zugangsdaten erstellen.');
    }
    $content = $backup['data']['content'] ?? null;
    $structured = $backup['data']['structured_content'] ?? [];
    $relations = $backup['data']['structured_relations'] ?? [];
    $versions = $backup['data']['versions'] ?? [];
    $redirects = $backup['data']['redirects'] ?? [];
    if (!is_array($content) || !array_is_list($content)) {
        $add('error', 'Die Inhaltsliste fehlt oder ist ungültig.', 'Ein neues konsistentes Backup erzeugen.');
        $content = [];
    }
    $contentIds = [];
    $statusCounts = ['draft' => 0, 'published' => 0, 'withdrawn' => 0];
    foreach ($content as $index => $row) {
        if (!is_array($row)) {
            $add('error', "Inhalt $index ist kein Datensatz.", 'Fehlerhafte Datensätze aus dem Backup entfernen.');
            continue;
        }
        $id = (int)($row['id'] ?? 0);
        $slug = (string)($row['slug'] ?? '');
        $title = (string)($row['title'] ?? '');
        $status = (string)($row['status'] ?? '');
        if ($id < 1 || $title === '' || $slug === '') {
            $add('error', "Inhalt $index hat eine fehlende ID, einen Titel oder eine Adresse.", 'Pflichtfelder im Quellspeicher ergänzen und erneut exportieren.');
        }
        if (isset($contentIds[$id])) {
            $add('error', "Die Inhalts-ID $id kommt mehrfach vor.", 'Inhaltsdaten erneut exportieren.');
        }
        $contentIds[$id] = true;
        if (!in_array($status, ['draft', 'published'], true)) {
            $add('error', "Ungültiger Status '$status' bei Inhalt $id.", 'Nur draft oder published verwenden.');
        } else {
            $statusCounts[$status]++;
        }
    }
    $structuredIds = [];
    if (!is_array($structured) || !array_is_list($structured)) {
        $add('error', 'Die Liste strukturierter Inhalte fehlt.', 'Ein neues Backup erzeugen.');
        $structured = [];
    }
    foreach ($structured as $row) {
        if (!is_array($row)) {
            $add('error', 'Ein strukturierter Datensatz ist ungültig.', 'Datensatz wiederherstellen oder exportieren.');
            continue;
        }
        $id = (int)($row['id'] ?? 0);
        $status = (string)($row['status'] ?? '');
        if ($id < 1) {
            $add('error', 'Ein strukturierter Datensatz hat keine gültige ID.', 'Datensatz-ID ergänzen.');
        }
        $structuredIds[$id] = true;
        if (!in_array($status, ['draft', 'published', 'withdrawn'], true)) {
            $add('error', "Ungültiger Status '$status' bei strukturiertem Datensatz $id.", 'Einen gültigen CMS-03-Status verwenden.');
        } else {
            $statusCounts[$status]++;
        }
    }
    if (!is_array($relations) || !array_is_list($relations)) {
        $add('error', 'Die Beziehungsliste fehlt.', 'Beziehungen erneut exportieren.');
        $relations = [];
    }
    foreach ($relations as $index => $relation) {
        if (!is_array($relation)) {
            $add('error', "Beziehung $index ist ungültig.", 'Beziehung entfernen oder korrigieren.');
            continue;
        }
        $source = (int)($relation['source_id'] ?? 0);
        $target = (int)($relation['target_id'] ?? 0);
        if (!isset($structuredIds[$source]) || !isset($structuredIds[$target])) {
            $add('error', "Beziehung $index verweist auf fehlende Datensätze.", 'Quellen- und Ziel-ID korrigieren.');
        }
    }
    if (!is_array($versions) || !array_is_list($versions)) {
        $add('error', 'Die Fassungsliste fehlt.', 'Ein Backup mit Fassungen oder der Option CMS-04 erzeugen.');
        $versions = [];
    }
    if (!is_array($redirects) || !array_is_list($redirects)) {
        $add('error', 'Die Redirect-Liste fehlt.', 'Ein neues Backup erzeugen.');
        $redirects = [];
    }
    $oldPaths = [];
    foreach ($redirects as $index => $redirect) {
        if (!is_array($redirect)) {
            $add('error', "Redirect $index ist ungültig.", 'Redirect-Datensatz korrigieren.');
            continue;
        }
        $old = (string)($redirect['old_path'] ?? '');
        if ($old === '' || !str_starts_with($old, '/')) {
            $add('error', "Redirect $index hat keinen gültigen alten Pfad.", 'Alter Pfad muss mit / beginnen.');
        }
        if (isset($oldPaths[$old])) {
            $add('error', "Der alte Redirect-Pfad '$old' kommt mehrfach vor.", 'Duplikat entfernen.');
        }
        $oldPaths[$old] = true;
    }
    $counts = [
        'content' => count($content),
        'structured_content' => count($structured),
        'relations' => count($relations),
        'versions' => count($versions),
        'redirects' => count($redirects),
        'status' => $statusCounts,
    ];
    return [
        'valid' => !array_filter($problems, static fn(array $problem): bool => $problem['severity'] === 'error'),
        'problems' => $problems,
        'counts' => $counts,
    ];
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
        throw new \RuntimeException('Backup-Prüfung fehlgeschlagen: ' . implode(' ', array_column($validation['problems'], 'message')));
    }
    if (($options['target_must_be_empty'] ?? true) !== true) {
        throw new \InvalidArgumentException('Die Wiederherstellung benötigt eine bestätigte neue oder leere Zielinstanz.');
    }
    return $store->restoreSnapshot($backup, $options);
}

function switchStorage(string $target): array
{
    if (!in_array($target, ['json', 'sqlite', 'mysql'], true)) {
        throw new \InvalidArgumentException('Ungültiges Zielsystem.');
    }
    $source = \starter_storage();
    $backup = exportBackup($source);
    $validation = validateBackup($backup);
    if (!$validation['valid']) {
        throw new \RuntimeException('Speicherwechsel abgebrochen; Exportprüfung meldet Lücken.');
    }
    $installation = bin2hex(random_bytes(16));
    $name = $source->name();
    $targetStore = null;
    $targetConfig = ['schema'=>1,'driver'=>$target,'installation'=>$installation];
    if ($target === 'json') {
        $path = \starter_private_file('content.json');
        if (file_exists($path)) { throw new \RuntimeException('JSON-Ziel ist nicht leer.'); }
        \StarterJsonStorage::initialize($name,$installation);
        $targetStore = new \StarterJsonStorage($installation);
    } elseif ($target === 'sqlite') {
        $path = \starter_private_file('site.sqlite');
        if (file_exists($path)) { throw new \RuntimeException('SQLite-Ziel ist nicht leer.'); }
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) { throw new \RuntimeException('PDO SQLite fehlt.'); }
        $mask = umask(0077);
        try { $fresh = fopen($path,'x'); } finally { umask($mask); }
        if ($fresh === false) { throw new \RuntimeException('SQLite-Ziel konnte nicht angelegt werden.'); }
        fclose($fresh);
        \StarterSqlStorage::initialize(\starter_sqlite_connect(),false,$name,$installation);
        $targetStore = new \StarterSqlStorage(\starter_sqlite_connect(),false,$installation);
    } else {
        $targetSql = \starter_mysql_target();
        $pdo = \starter_mysql_connect($targetSql);
        if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
            throw new \RuntimeException('MariaDB-Ziel ist nicht leer.');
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
