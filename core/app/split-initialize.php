<?php
declare(strict_types=1);

/** Shared, local SQLite initialization. Web setup uses an isolated, empty candidate directory. */
function splitInitializeDatabaseDirectory(string $stateDirectory, bool $allowExisting): array
{
    $messages = [];
    if (!is_dir($stateDirectory) || is_link($stateDirectory) || realpath($stateDirectory) !== $stateDirectory) {
        throw new RuntimeException('Das Laufzeitverzeichnis ist nicht verfügbar.');
    }
    $schemas = [
        'cms.sqlite' => [
            'version' => 1,
            'migrations' => [
                1 => __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'cms-v1.sql',
            ],
            'tables' => [
                'cms_instance',
                'cms_users',
                'cms_roles',
                'cms_user_roles',
                'cms_sync_runs',
                'cms_audit_events',
            ],
        ],
        'content.sqlite' => [
            'version' => 5,
            'migrations' => [
                1 => __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v1.sql',
                2 => __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v2.sql',
                3 => __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v3.sql',
                4 => __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v4.sql',
                5 => __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v5.sql',
            ],
            'foreign_keys_off' => [3, 4, 5],
            'tables' => [
                'content_items',
                'content_versions',
                'content_publications',
                'content_relations',
                'content_field_definitions',
                'content_field_values',
                'media_assets',
                'evidence_links',
                'editorial_tasks',
                'media_asset_sources',
                'media_files',
                'media_asset_versions',
                'content_media_usages',
                'content_working_drafts',
                'content_redirects',
                'legacy_import_records',
                'legacy_import_runs',
            ],
        ],
    ];

    foreach ($schemas as $definition) {
        foreach ($definition['migrations'] as $schemaFile) {
            if (!is_file($schemaFile) || !is_readable($schemaFile)) {
                throw new RuntimeException('Ein benötigtes Schema ist nicht lesbar.');
            }
        }
    }

    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('Der PDO-SQLite-Treiber ist nicht verfügbar.');
    }

    $lockPath = $stateDirectory . DIRECTORY_SEPARATOR . '.split-databases.lock';
    if (is_link($lockPath)) throw new RuntimeException('Die Datenbanksperre darf keine Verknüpfung sein.');
    $lock = fopen($lockPath, 'c+b');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Die Datenbankinitialisierung konnte nicht gesperrt werden.');
    }

    try {
        foreach ($schemas as $filename => $definition) {
            $target = $stateDirectory . DIRECTORY_SEPARATOR . $filename;
            if (is_link($target)) {
                throw new RuntimeException($filename . ' darf kein symbolischer Link sein.');
            }

            if (file_exists($target)) {
                if (!$allowExisting) throw new RuntimeException('Eine erstmalige Installation darf vorhandene Datenbanken nicht ersetzen.');
                if (!is_file($target)) {
                    throw new RuntimeException($filename . ' ist kein reguläres Datenbankfile.');
                }
                $previousVersion = verifyAndUpgradeDatabase($target, $definition);
                if ($filename === 'content.sqlite') { ensureContentReadIndexes($target); }
                $message = $previousVersion === $definition['version']
                    ? ' bereits mit Schema '
                    : ' auf Schema ';
                $messages[] = $filename . $message . $definition['version'] . " vorhanden.\n";
                continue;
            }

            initializeDatabase($target, $definition);
            if ($filename === 'content.sqlite') { ensureContentReadIndexes($target); }
            $messages[] = $filename . " mit Schema " . $definition['version'] . " erstellt.\n";
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $messages;
}

function ensureContentReadIndexes(string $target): void
{
    $database = new PDO('sqlite:' . $target, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $database->exec('PRAGMA busy_timeout = 5000');
    $sql = file_get_contents(__DIR__ . '/../database/schema/content-performance.sql');
    if ($sql === false) { throw new RuntimeException('Die Leistungsindizes sind nicht lesbar.'); }
    $database->beginTransaction();
    try {
        $database->exec($sql);
        $database->commit();
    } catch (Throwable $error) {
        $database->rollBack();
        throw $error;
    }
}

function initializeDatabase(string $target, array $definition): void
{
    $temporary = $target . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $handle = fopen($temporary, 'x+b');
    if ($handle === false) {
        throw new RuntimeException('Eine temporäre SQLite-Datei konnte nicht exklusiv angelegt werden.');
    }
    fclose($handle);

    $database = null;
    try {
        if (PHP_OS_FAMILY !== 'Windows' && !chmod($temporary, 0600)) {
            throw new RuntimeException('Die Berechtigungen der SQLite-Datei konnten nicht eingeschränkt werden.');
        }

        $database = new PDO('sqlite:' . $temporary, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $database->exec('PRAGMA foreign_keys = ON');
        $database->exec('PRAGMA busy_timeout = 5000');
        foreach ($definition['migrations'] as $version => $schemaFile) {
            applyMigration(
                $database,
                $version,
                $schemaFile,
                in_array($version, $definition['foreign_keys_off'] ?? [], true)
            );
        }
        verifyDatabaseConnection($database, $definition['tables'], $definition['version']);
        $database = null;

        if (file_exists($target) || !rename($temporary, $target)) {
            throw new RuntimeException('Die SQLite-Datei konnte nicht sicher aktiviert werden.');
        }
    } finally {
        $database = null;
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function verifyAndUpgradeDatabase(string $path, array $definition): int
{
    $database = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $database->exec('PRAGMA foreign_keys = ON');
    $currentVersion = (int) $database->query('PRAGMA user_version')->fetchColumn();
    if ($currentVersion < 1 || $currentVersion > $definition['version']) {
        throw new RuntimeException('Eine vorhandene SQLite-Datei hat eine unbekannte Schema-Version.');
    }

    foreach ($definition['migrations'] as $version => $schemaFile) {
        if ($version > $currentVersion) {
            applyMigration(
                $database,
                $version,
                $schemaFile,
                in_array($version, $definition['foreign_keys_off'] ?? [], true)
            );
        }
    }
    verifyDatabaseConnection($database, $definition['tables'], $definition['version']);
    return $currentVersion;
}

function applyMigration(PDO $database, int $version, string $schemaFile, bool $disableForeignKeys = false): void
{
    $sql = file_get_contents($schemaFile);
    if ($sql === false) {
        throw new RuntimeException('Das Datenbankschema konnte nicht gelesen werden.');
    }
    if ($disableForeignKeys) {
        $database->exec('PRAGMA foreign_keys = OFF');
    }
    try {
        $database->beginTransaction();
        try {
            $database->exec($sql);
            $database->exec('PRAGMA user_version = ' . $version);
            $database->commit();
        } catch (Throwable $exception) {
            if ($database->inTransaction()) {
                $database->rollBack();
            }
            throw $exception;
        }
    } finally {
        if ($disableForeignKeys) {
            $database->exec('PRAGMA foreign_keys = ON');
        }
    }
}

function verifyDatabaseConnection(PDO $database, array $expectedTables, int $expectedVersion): void
{
    if ((int) $database->query('PRAGMA user_version')->fetchColumn() !== $expectedVersion) {
        throw new RuntimeException('Eine vorhandene SQLite-Datei hat eine unbekannte Schema-Version.');
    }

    $actualTables = $database->query(
        "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
    )->fetchAll(PDO::FETCH_COLUMN);
    sort($expectedTables);
    if ($actualTables !== $expectedTables) {
        throw new RuntimeException('Die SQLite-Datei enthält nicht die erwarteten Tabellen für Schema '
            . $expectedVersion . '.');
    }

    if ($database->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
        throw new RuntimeException('Die SQLite-Datei hat die Integritätsprüfung nicht bestanden.');
    }
    if ($database->query('PRAGMA foreign_key_check')->fetch() !== false) {
        throw new RuntimeException('Die SQLite-Datei enthält ungültige Fremdschlüssel.');
    }
}

/** Initialize the existing neutral site and role schema, against an explicitly supplied PDO. */
function splitInitializeSiteRecord(PDO $cms, array $site): void
{
    $cms->beginTransaction();
    try {
        $select = $cms->prepare('SELECT site_key, site_name, core_schema_version, data_schema_version '
            . 'FROM cms_instance WHERE site_id = :site_id');
        $select->execute(['site_id' => $site['site_id']]);
        $instance = $select->fetch();
        if ($instance === false) {
            $insert = $cms->prepare(
                'INSERT INTO cms_instance '
                . '(site_id, site_key, site_name, core_version, core_schema_version, data_schema_version, sync_status) '
                . 'VALUES (:site_id, :site_key, :site_name, :core_version, 1, 5, :sync_status)'
            );
            $insert->execute([
                'site_id' => $site['site_id'],
                'site_key' => $site['site_key'],
                'site_name' => $site['site_name'],
                'core_version' => 'local-development',
                'sync_status' => 'idle',
            ]);
        } elseif ($instance['site_key'] !== $site['site_key']
            || $instance['site_name'] !== $site['site_name']
            || (int) $instance['core_schema_version'] !== 1
            || !in_array((int) $instance['data_schema_version'], [4, 5], true)) {
            throw new RuntimeException('Vorhandene Instanzdaten stimmen nicht mit site.json oder Schema 5 überein.');
        } elseif ((int) $instance['data_schema_version'] === 4) {
            $upgrade = $cms->prepare(
                'UPDATE cms_instance SET data_schema_version = 5 '
                . 'WHERE site_id = :site_id AND data_schema_version = 4'
            );
            $upgrade->execute(['site_id' => $site['site_id']]);
        }

        $role = $cms->prepare(
            'INSERT INTO cms_roles (site_id, role_key, name, description) '
            . 'VALUES (:site_id, :role_key, :name, :description) '
            . 'ON CONFLICT (site_id, role_key) DO NOTHING'
        );
        foreach ([
            ['admin', 'Administration', 'Vollständiger Zugriff auf die Website-Redaktion.'],
            ['editor', 'Redaktion', 'Inhalte erstellen und veröffentlichen.'],
            ['reviewer', 'Prüfung', 'Lesender Prüfzugang zu Inhalten und Fassungen.'],
        ] as [$key, $name, $description]) {
            $role->execute([
                'site_id' => $site['site_id'],
                'role_key' => $key,
                'name' => $name,
                'description' => $description,
            ]);
        }
        $cms->commit();
    } catch (Throwable $exception) {
        if ($cms->inTransaction()) {
            $cms->rollBack();
        }
        throw $exception;
    }
}
