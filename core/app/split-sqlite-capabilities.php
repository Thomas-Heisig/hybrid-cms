<?php
declare(strict_types=1);

// Native Split schema migrations and SQL readers need more than the PDO extension.
const SPLIT_SQLITE_MINIMUM = '3.26.0';

/** Probe the SQLite library actually used by this PHP SAPI, not the sqlite3
 * shell or a different installed PHP. All SQL is on a new in-memory database. */
function splitSqliteCapabilities(): array
{
    static $result = null;
    if ($result !== null) return $result;
    $result = splitSqliteEmptyCapabilities(class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true));
    if (!$result['available']) return $result;
    try {
        $database = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        return $result = splitSqliteProbeMemory($database);
    } catch (Throwable) { return $result; }
}

function splitSqliteEmptyCapabilities(bool $available): array
{
    return ['available'=>$available,'version'=>null,'minimum'=>SPLIT_SQLITE_MINIMUM,
        'version_ready'=>false,'json'=>false,'upsert'=>false,'window'=>false,'foreign_keys'=>false,'ready'=>false];
}

/** Internal feature probe; refuse every disk-backed or attached database
 * before issuing a test write. Production always supplies a fresh memory DB. */
function splitSqliteProbeMemory(PDO $database): array
{
    $result = splitSqliteEmptyCapabilities(true);
    try {
        if ($database->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') return $result;
        $attached = $database->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
        if (count($attached) !== 1 || ($attached[0]['name'] ?? null) !== 'main' || ($attached[0]['file'] ?? null) !== '') return $result;
        $version = $database->query('SELECT sqlite_version()')->fetchColumn();
        if (is_string($version) && preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+(?:\.[0-9]+)?\z/D', $version) === 1) {
            $result['version'] = $version;
            $result['version_ready'] = version_compare($version, SPLIT_SQLITE_MINIMUM, '>=');
        }
        try {
            $row = $database->query(<<<'SQL'
SELECT json_type('{"public_unlisted":true}', '$.public_unlisted'),
       json_type('{}', '$.public_unlisted'),
       json_extract('{"name":"test"}', '$.name'),
       json_valid('not-json')
SQL)->fetch(PDO::FETCH_NUM);
            $result['json'] = is_array($row) && $row[0] === 'true' && $row[1] === null
                && $row[2] === 'test' && (int)$row[3] === 0;
        } catch (Throwable) { /* Required capability unavailable. */ }
        try {
            $database->exec('CREATE TABLE probe_upsert (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
            $database->exec("INSERT INTO probe_upsert VALUES (1,'original')");
            $database->exec("INSERT INTO probe_upsert VALUES (1,'wrong') ON CONFLICT(id) DO NOTHING");
            if ($database->query('SELECT label FROM probe_upsert WHERE id=1')->fetchColumn() === 'original') {
                $database->exec("INSERT INTO probe_upsert VALUES (1,'updated') ON CONFLICT(id) DO UPDATE SET label=excluded.label");
                $result['upsert'] = $database->query('SELECT label FROM probe_upsert WHERE id=1')->fetchColumn() === 'updated';
            }
        } catch (Throwable) {}
        try {
            $result['window'] = (int)$database->query('SELECT ROW_NUMBER() OVER (ORDER BY id) FROM probe_upsert')->fetchColumn() === 1;
        } catch (Throwable) {}
        try {
            $database->exec('PRAGMA foreign_keys = ON');
            $database->exec('CREATE TABLE probe_parent (id INTEGER PRIMARY KEY)');
            $database->exec('CREATE TABLE probe_child (parent_id INTEGER REFERENCES probe_parent(id))');
            $database->exec('INSERT INTO probe_parent VALUES (1)');
            $database->exec('INSERT INTO probe_child VALUES (1)');
            if ((int)$database->query('PRAGMA foreign_keys')->fetchColumn() === 1) {
                try { $database->exec('INSERT INTO probe_child VALUES (2)'); }
                catch (PDOException $error) { $result['foreign_keys'] = (string)$error->getCode() === '23000'; }
            }
        } catch (Throwable) {}
    } catch (Throwable) { /* No diagnostic leaks SQL paths, messages or data. */ }
    $result['ready'] = $result['version_ready'] && $result['json'] && $result['upsert'] && $result['window'] && $result['foreign_keys'];
    return $result;
}

/** Must be checked before opening initializer transactions or writing schema files. */
function splitAssertSqliteRuntime(): void
{
    $status = splitSqliteCapabilities();
    if (!$status['ready']) throw new RuntimeException('Diese PHP-Laufzeit benötigt PDO SQLite '
        . SPLIT_SQLITE_MINIMUM . ' oder neuer mit JSON-, UPSERT-, Fenster- und Fremdschlüsselfunktionen. '
        . 'Tatsächlich: ' . ($status['version'] ?? 'nicht verfügbar')
        . '. Bitte PHP/SQLite beim Hosting prüfen; CLI und Web-PHP können verschieden sein.');
}

/** Known host interpreter filenames only; never execute a discovered binary.
 * Their existence does not establish a version, SAPI selection or compatibility. */
function splitSqliteInterpreterCandidates(): array
{
    if (PHP_OS_FAMILY === 'Windows') return [];
    $paths = ['/usr/bin/php','/usr/local/bin/php'];
    foreach (['8.3','8.4','8.5'] as $version) {
        $paths[] = '/opt/plesk/php/' . $version . '/bin/php';
        $paths[] = '/opt/plesk/php/tuxcare-php-' . $version . '/bin/php';
    }
    return array_values(array_filter($paths, static fn(string $path): bool => @is_file($path) && @is_executable($path)));
}
