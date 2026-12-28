<?php
declare(strict_types=1);

final class InitializeSplitDatabasesException extends RuntimeException
{
}

if (PHP_SAPI !== 'cli') {
    throw new InitializeSplitDatabasesException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$instanceRoot = $argv[1] ?? null;
if (!is_string($instanceRoot) || $instanceRoot === '') {
    fwrite(STDERR, "Aufruf: php bin/initialize-split-databases.php <Instanz-Root>\n");
    exit(2);
}

$root = realpath($instanceRoot);
if ($root === false || !is_dir($root)) {
    throw new RuntimeException('Das Instanz-Root-Verzeichnis ist ungültig.');
}

$stateDirectory = realpath($root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state');
if ($stateDirectory === false || !is_dir($stateDirectory)) {
    throw new RuntimeException('Das Verzeichnis private/state muss bereits vorhanden sein.');
}
$rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if (stripos($stateDirectory, $rootPrefix) !== 0) {
    throw new RuntimeException('private/state muss innerhalb des Instanz-Roots liegen.');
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
            if (!is_file($target)) {
                throw new RuntimeException($filename . ' ist kein reguläres Datenbankfile.');
            }
            $previousVersion = verifyAndUpgradeDatabase($target, $definition);
            if ($filename === 'content.sqlite') { ensureContentReadIndexes($target); }
            $message = $previousVersion === $definition['version']
                ? ' bereits mit Schema '
                : ' auf Schema ';
            fwrite(STDOUT, $filename . $message . $definition['version'] . " vorhanden.\n");
            continue;
        }

        initializeDatabase($target, $definition);
        if ($filename === 'content.sqlite') { ensureContentReadIndexes($target); }
        fwrite(STDOUT, $filename . " mit Schema " . $definition['version'] . " erstellt.\n");
    }
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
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
