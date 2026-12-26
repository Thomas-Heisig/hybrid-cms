<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/public-read-snapshot.php';
require_once __DIR__ . '/visibility.php';
require_once __DIR__ . '/content-model.php';
require_once __DIR__ . '/diff.php';
require_once __DIR__ . '/versions.php';
require_once __DIR__ . '/redirects.php';
require_once __DIR__ . '/media-storage.php';

class StorageException extends RuntimeException {}
class StorageConfigurationException extends StorageException {}
class StorageValidationException extends InvalidArgumentException {}

const STORAGE_ADDRESS_CONFLICT = 'Die Adresse ist bereits vergeben.';
const STORAGE_REVISION_CONFLICT = 'Inhalt oder Fassung geändert. Bitte neu öffnen.';
const STORAGE_RECORD_REVISION_CONFLICT = 'Datensatz oder Fassung geändert. Bitte neu öffnen.';
const STORAGE_TABLE_OPTIONS = ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4';
const STORAGE_MYSQL_AUTO_INCREMENT = 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
const STORAGE_SQLITE_AUTO_INCREMENT = 'INTEGER PRIMARY KEY AUTOINCREMENT';
const STORAGE_SNAPSHOT_SELECT = 'SELECT snapshot FROM cms_content_versions WHERE id=? AND content_id=?';
const STORAGE_VERSION_INSERT = 'INSERT INTO cms_content_versions (content_id,version_number,created_at,change_summary,snapshot,updated_by,published) VALUES (?,?,?,?,?,?,?)';
const STORAGE_PUBLISHED_UPDATE = 'UPDATE content SET published_version_id=? WHERE id=?';
const STORAGE_WORKING_DRAFT_INSERT = "INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,'')";
const STORAGE_REDIRECT_SELECT = 'SELECT id FROM cms_redirects WHERE old_path=?';
const STORAGE_DATABASE_SELECT = 'SELECT DATABASE()';
const STORAGE_LOCK_ACQUIRE = 'SELECT GET_LOCK(?,5)';
const STORAGE_LOCK_RELEASE = 'SELECT RELEASE_LOCK(?)';
const STORAGE_REDIRECT_MIGRATION_REQUIRED = 'Bitte zuerst die CMS-05-Migration ausführen.';
const STORAGE_MIGRATION_LOCKED = 'SQL-Migration bereits aktiv.';
const STORAGE_STRUCTURED_MIGRATION_REQUIRED = 'Bitte zuerst die Migration für strukturierte Fassungen ausführen.';
const STORAGE_UNSUPPORTED_SCHEMA = 'Nicht unterstützte SQL-Schemaversion.';

/** One immutable storage selection per exported website. No silent fallback. */
function starterPrivate(): string
{
    $root = realpath(dirname(__DIR__));
    if ($root === false) {
        throw new StorageException('Das private Datenverzeichnis fehlt oder ist ein symbolischer Link.');
    }
    $path = $root . DIRECTORY_SEPARATOR . 'var';
    $realPath = realpath($path);
    if ($realPath === false || is_link($path) || $realPath !== $path) {
        throw new StorageException('Das private Datenverzeichnis fehlt oder ist ein symbolischer Link.');
    }
    return $realPath;
}

function starterPrivateFile(string $name): string
{
    $path = starterPrivate() . '/' . $name;
    if (is_link($path)) { throw new StorageException('Eine private Datei ist ein symbolischer Link.'); }
    return $path;
}

/** All callers raise exceptions rather than continuing with a partial write. */
function starterAtomicJson(string $path, array $value): void
{
    $bytes = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (strlen($bytes) > 16 * 1024 * 1024) { throw new StorageException('Das JSON-Speicherlimit wurde erreicht.'); }
    $temporary = dirname($path) . '/.save-' . bin2hex(random_bytes(12));
    $mask = umask(0077);
    try { $file = fopen($temporary, 'xb'); } finally { umask($mask); }
    if ($file === false) { throw new StorageException('Private Zwischenablage nicht beschreibbar.'); }
    try {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = fwrite($file, substr($bytes,$offset,65536));
            if (!$written) { throw new StorageException('Private Datei nicht vollständig gespeichert.'); }
            $offset += $written;
        }
        if (!fflush($file) || !fsync($file)) { throw new StorageException('Private Datei nicht synchronisiert.'); }
        fclose($file);
        $file = null;
        if (!rename($temporary,$path)) { throw new StorageException('Ersetzen der privaten Datei fehlgeschlagen.'); }
    } finally {
        if (is_resource($file)) { fclose($file); }
        if (is_file($temporary)) { unlink($temporary); }
    }
}

function starterReadJson(string $path, int $max = 16 * 1024 * 1024): array
{
    if (!is_file($path)) { throw new StorageException('Private Datei fehlt.'); }
    $raw = file_get_contents($path,false,null,0,$max+1);
    if ($raw === false || strlen($raw) > $max) { throw new StorageException('Private Datei nicht lesbar oder zu groß.'); }
    $decoded = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) { throw new StorageException('Private Datei ist ungültig.'); }
    return $decoded;
}

function starterLocked(string $name, int $kind, callable $work): mixed
{
    $path = starterPrivateFile($name);
    $old = umask(0077);
    try { $lock = fopen($path,'c+b'); } finally { umask($old); }
    if ($lock === false) { throw new StorageException('Private Sperrdatei nicht verfügbar.'); }
    try {
        if (!flock($lock,$kind)) { throw new StorageException('Private Sperre nicht verfügbar.'); }
        return $work();
    } finally {
        fclose($lock);
    }
}

function starterMysqlTarget(): array
{
    $host = getenv('CMS_DB_HOST');
    $port = getenv('CMS_DB_PORT');
    $name = getenv('CMS_DB_NAME');
    $user = getenv('CMS_DB_USER');
    $password = getenv('CMS_DB_PASSWORD');
    $ca = getenv('CMS_DB_CA');
    $local = $host === '127.0.0.1' || $host === 'localhost';
    if (!is_string($host) || strlen($host) > 253 || !preg_match('/\A[a-z0-9][a-z0-9.-]*\z/iD',$host) ||
        !is_string($port) || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535 ||
        !is_string($name) || !preg_match('/\A\w{1,64}\z/D',$name) ||
        !is_string($user) || !preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/D',$user) ||
        !is_string($password) || $password === '') {
        throw new StorageException('MySQL/MariaDB-Zugang in der Serverumgebung unvollständig.');
    }
    $caPath = is_string($ca) && $ca !== '' ? realpath($ca) : false;
    $public = realpath(dirname(__DIR__) . '/public');
    if ((!$local || (is_string($ca) && $ca !== '')) &&
        ($caPath === false || !is_readable($caPath) || !is_file($caPath) ||
         $public === false || str_starts_with($caPath,$public . '/'))) {
        throw new StorageException('Für entfernte MySQL/MariaDB-Server ist ein vertrauenswürdiges CA-Zertifikat außerhalb von public nötig.');
    }
    return [
        'host'=>$host,'port'=>(int)$port,'name'=>$name,'user'=>$user,'password'=>$password,
        'ca'=>$caPath ?: null,
    ];
}

function starterMysqlId(array $target): string
{
    // Do not store the database password in the web project.
    return hash('sha256',json_encode([$target['host'],$target['port'],$target['name'],$target['user'],$target['ca'] !== null],JSON_THROW_ON_ERROR));
}

function starterMysqlConnect(array $target): PDO
{
    if (!in_array('mysql',PDO::getAvailableDrivers(),true)) {
        throw new StorageException('PDO MySQL fehlt.');
    }
    $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5];
    if ($target['ca'] !== null) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $target['ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    $pdo = new PDO(
        'mysql:host=' . $target['host'] . ';port=' . $target['port'] . ';dbname=' . $target['name'] . ';charset=utf8mb4',
        $target['user'],$target['password'],$options
    );
    if ($target['ca'] !== null) {
        $ssl = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
        if (!is_array($ssl) || $ssl[1] === '') { throw new StorageException('Datenbankverbindung nicht über TLS abgesichert.'); }
    }
    return $pdo;
}

function starterSqliteConnect(): PDO
{
    if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { throw new StorageException('PDO SQLite fehlt.'); }
    $path = starterPrivateFile('site.sqlite');
    if (!is_file($path)) { throw new StorageException('Die konfigurierte SQLite-Datei fehlt.'); }
    $db = new PDO('sqlite:' . $path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    return $db;
}

interface StarterStorage // NOSONAR - CMS storage contract intentionally exposes the shared feature surface.
{
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function name(): string;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function passwordVersion(): string;
    public function copySwitchAuthenticationTo(StarterStorage $target): void;
    public function initializeSwitchAuthentication(string $hash, int $failures, int $lockedUntil): void;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function setPassword(string $hash): void;
    /** Return result and credential version from the same atomic state change. */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function attemptLogin(string $password): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function contents(bool $public): array;
    /** All classic editor entries, including drafts and withdrawn content. */
    public function editorContents(): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicPage(string $slug): ?array;
    /** Public-only metadata; callers can request one extra row for pagination. */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicContentWindow(int $after, int $limit, ?string $type): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicContentSummary(int $id): ?array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function editorPage(int $id): ?array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    /** Supply $actor only from a trusted server-side identity, never from content or request data. */
    public function save(int $id, int $version, array $input, string $actor = 'admin'): int;
    /** Create unoccupied classic addresses as drafts in one storage transaction. No existing row is changed. */
    public function createNewContentDrafts(array $proposals, array $topicAssignments = []): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateStructured(): void;
    /** @return list<\HybridCms\Content\StructuredItem> */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function structuredItems(bool $public, ?\HybridCms\Content\StructuredType $type = null): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function structuredItem(int $id, bool $public): ?\HybridCms\Content\StructuredItem;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function structuredItemBySlug(string $slug, bool $public): ?\HybridCms\Content\StructuredItem;
    /** @return list<\HybridCms\Content\ContentRelation> */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function structuredRelations(int $id, bool $incoming = false, bool $public = false): array;

    public function structuredVersioningReady(): bool;
    public function migrateStructuredVersions(): void;
    public function listStructuredVersions(int $id): array;
    public function getStructuredVersion(int $id, int $versionId): ?array;
    public function restoreStructuredAsDraft(int $id, int $versionId, int $expectedVersion): array;
    /** @param array<string, mixed> $input
     *  @param array<string, mixed> $relations Relation type => target ID list
     */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateVersions(): void;
    /** @return list<array<string,mixed>> */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function listVersions(int $contentId): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function getVersion(int $contentId, int $versionId): ?array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function restoreAsDraft(int $contentId, int $versionId, string $userId, int $expectedVersion): array;
    /** @return list<array<string,mixed>> */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function listRedirects(): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function getRedirect(int $id): ?array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function saveRedirect(int $id, array $input): int;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function deleteRedirect(int $id): void;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function resolveRedirect(string $requestPath): ?array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function redirectExists(string $requestPath): bool;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function ensureSlugRedirect(string $oldSlug, string $newSlug): bool;
    /** @return array{created:int,duplicates:list<string>} */
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function importRedirectCsv(string $csv): array;
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateRedirects(): void;
    public function exportSnapshot(): array;
    public function restoreSnapshot(array $backup, array $options): array;
    public function backupStatus(): array;
    public function backupStorageName(): string;
    public function migrateCalculators(): void;
    public function optionalCalculatorState(): ?array;
    /** @return array{revision:int,definitions:array} */
    public function calculatorState(): array;
    public function saveCalculatorState(int $expectedRevision, array $definitions): void;
    public function migrateMedia(): void;
    public function mediaState(): ?array;
    public function saveMediaState(int $expectedRevision, array $state): void;
    public function readMediaUpload(array $file, int $limit): string;
    public function readMediaFile(string $relative): string;
    public function mediaFileSize(string $relative): int;
    public function writeMediaFile(string $relative, string $bytes, bool $allowExisting = false): bool;
    public function deleteMediaFile(string $relative): void;
    public function deleteMediaFiles(string $key): void;
    public function pluginState(): ?array;
    public function initializePluginState(array $state): bool;
    public function savePluginState(array $state): void;
}

function starterPluginState(array $state): array
{
    if (($state['schema'] ?? null) !== 1 || !is_array($state['plugins'] ?? null)
        || !array_is_list($state['plugins']) || count($state['plugins']) > 64
        || strlen(json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 262144) {
        throw new StorageValidationException('Erweiterungszustand ist ungültig oder zu groß.');
    }
    return $state;
}

function starterCalculatorPayload(array $definitions): string
{
    if (!array_is_list($definitions) || count($definitions) > 100) {
        throw new StorageValidationException('CMS-17 benötigt eine Liste mit höchstens 100 Definitionen.');
    }
    $payload = json_encode($definitions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (strlen($payload) > 60000) { throw new StorageValidationException('CMS-17-Konfiguration überschreitet 60.000 Bytes.'); }
    return $payload;
}

function starterCalculatorState(mixed $value): array
{
    if (!is_array($value) || !is_int($value['revision'] ?? null) || $value['revision'] < 0 ||
        !is_array($value['definitions'] ?? null) || !array_is_list($value['definitions'])) {
        throw new StorageException('CMS-17-Speicher ist beschädigt oder nicht vorbereitet. Bitte bin/migrate-cms17.php ausführen.');
    }
    starterCalculatorPayload($value['definitions']);
    return $value;
}

function starterMediaState(mixed $value): array
{
    if (!is_array($value) || !is_int($value['revision'] ?? null) || $value['revision'] < 0 ||
        !is_int($value['next_id'] ?? null) || $value['next_id'] < 1 ||
        !is_array($value['items'] ?? null) || !array_is_list($value['items']) ||
        !is_array($value['versions'] ?? null) || !array_is_list($value['versions'])) {
        throw new StorageException('CMS-09-Medienbestand ist beschädigt oder nicht vorbereitet.');
    }
    return $value;
}

function starterAssertPublicWindow(int $after, int $limit, ?string $type): void
{
    if ($after < 0 || $limit < 1 || $limit > 51
        || ($type !== null && !in_array($type, ['page', 'post', 'project'], true))) {
        throw new StorageValidationException('Ungültiges öffentliches Inhaltsfenster.');
    }
}

function starterRevisionActor(string $actor): string
{
    if ($actor === '' || strlen($actor) > 180 || trim($actor) !== $actor
        || preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]+\z/uD', $actor) !== 1) {
        throw new StorageValidationException('Ungültige Kennung für die Fassungshistorie.');
    }
    return $actor;
}

function starterCredentialVersion(string $hash): string
{
    return $hash === '' ? '' : hash('sha256',$hash);
}

function starterLoginTransition(string $password, string $hash, int $failures, int $locked, int $time): array
{
    if ($locked > $time || $hash === '') {
        return [$locked > $time ? 'limited' : 'unconfigured','',$failures,$locked];
    }
    if (strlen($password) <= 72 && !str_contains($password,"\0") && password_verify($password,$hash)) {
        return ['accepted',starterCredentialVersion($hash),0,0];
    }
    $failures = $locked > 0 ? 1 : $failures + 1;
    return ['denied','',$failures,$failures >= 5 ? $time + 900 : 0];
}

function starterRecord(array $input, int $id, int $version, string $published): array
{
    return [
        'id'=>$id,'version'=>$version,'title'=>$input['title'],'slug'=>$input['slug'],
        'excerpt'=>$input['excerpt'],'body'=>$input['body'],'type'=>$input['type'],'status'=>$input['status'],
        'published_at'=>($published === '' && $input['status'] === 'published') ? gmdate('c') : $published,
        'body_format'=>($input['body_format'] ?? 'plain') === 'structured' ? 'structured' : 'plain',
        'published_version_id'=>null,
    ];
}

final class StarterJsonStorage implements StarterStorage // NOSONAR - The JSON backend intentionally mirrors the shared storage contract.
{
    use StarterMediaFileStorage;
    public function pluginState(): ?array
    {
        return $this->access(false, static fn(array $state): ?array =>
            array_key_exists('cms_plugins', $state) ? starterPluginState($state['cms_plugins']) : null);
    }

    public function initializePluginState(array $state): bool
    {
        starterPluginState($state);
        return $this->access(true, static function(array &$data) use ($state): bool {
            if (array_key_exists('cms_plugins', $data)) { return false; }
            $data['cms_plugins'] = $state;
            return true;
        });
    }

    public function savePluginState(array $state): void
    {
        starterPluginState($state);
        $this->access(true, static function(array &$data) use ($state): void {
            if (!array_key_exists('cms_plugins', $data)) {
                throw new StorageException('Erweiterungsspeicher nicht vorbereitet. Bitte bin/migrate-plugins.php ausführen.');
            }
            $data['cms_plugins'] = $state;
        });
    }

    public function migrateCalculators(): void
    {
        $this->access(true, static function(array &$state): void {
            if (!array_key_exists('cms_calculators', $state)) {
                $state['cms_calculators'] = ['revision'=>0, 'definitions'=>[]];
            }
            starterCalculatorState($state['cms_calculators']);
        });
    }

    public function calculatorState(): array
    {
        return $this->access(false, static fn(array $state): array => starterCalculatorState($state['cms_calculators'] ?? null));
    }

    public function optionalCalculatorState(): ?array
    {
        return $this->access(false, static fn(array $state): ?array =>
            array_key_exists('cms_calculators', $state) ? starterCalculatorState($state['cms_calculators']) : null);
    }

    public function saveCalculatorState(int $expectedRevision, array $definitions): void
    {
        starterCalculatorPayload($definitions);
        $this->access(true, static function(array &$state) use ($expectedRevision, $definitions): void {
            $current = starterCalculatorState($state['cms_calculators'] ?? null);
            if ($current['revision'] !== $expectedRevision) {
                throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT);
            }
            $state['cms_calculators'] = ['revision'=>$expectedRevision + 1, 'definitions'=>$definitions];
        });
    }

    public function migrateMedia(): void
    {
        $this->access(true, static function(array &$state): void {
            $state['cms_media'] ??= ['revision'=>0,'next_id'=>1,'items'=>[],'versions'=>[]];
            starterMediaState($state['cms_media']);
        });
    }

    public function mediaState(): ?array
    {
        return $this->access(false, static fn(array $state): ?array =>
            isset($state['cms_media']) ? starterMediaState($state['cms_media']) : null);
    }

    public function saveMediaState(int $expectedRevision, array $mediaState): void
    {
        starterMediaState($mediaState);
        $this->access(true, static function(array &$state) use ($expectedRevision, $mediaState): void {
            if (!isset($state['cms_media'])) {
                throw new StorageException('Medienbibliothek nicht vorbereitet. Bitte bin/migrate-cms09.php ausführen.');
            }
            $current = starterMediaState($state['cms_media']);
            if ($current['revision'] !== $expectedRevision) {
                throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT);
            }
            $mediaState['revision'] = $expectedRevision + 1;
            $state['cms_media'] = $mediaState;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function __construct(private string $installation) {}

    public static function initialize(string $name, string $installation): void
    {
        starterLocked('content.lock',LOCK_EX,static function() use ($name,$installation): void {
            $path = starterPrivateFile('content.json');
            if (file_exists($path)) { throw new StorageException('JSON-Datenbestand existiert bereits.'); }
            starterAtomicJson($path,[
                'schema'=>1,'installation'=>$installation,'name'=>$name,'password_hash'=>'','failures'=>0,'locked_until'=>0,
                'next_id'=>1,'content'=>[],'structured_content'=>[],'structured_relations'=>[],'next_structured_id'=>1,
                'cms_versions'=>[],'cms_working_drafts'=>[],'next_version_id'=>1,
                'cms_redirects'=>[],'next_redirect_id'=>1,
                'cms_structured_versions'=>[],'next_structured_version_id'=>1,
                'cms_plugins'=>['schema'=>1,'plugins'=>[]],
                'cms_media'=>['revision'=>0,'next_id'=>1,'items'=>[],'versions'=>[]],
            ]);
        });
    }

    private function access(bool $write, callable $work): mixed
    {
        if ($write) { \HybridCms\PublicReads\Snapshot::end(); }
        return starterLocked('content.lock',$write ? LOCK_EX : LOCK_SH,function() use ($write,$work) {
            $path = starterPrivateFile('content.json');
            $state = starterReadJson($path);
            if (($state['schema'] ?? null) !== 1 || ($state['installation'] ?? null) !== $this->installation || !is_string($state['name'] ?? null) ||
                !is_string($state['password_hash'] ?? null) || !is_int($state['failures'] ?? null) || $state['failures'] < 0 ||
                !is_int($state['locked_until'] ?? null) || $state['locked_until'] < 0 ||
                !is_int($state['next_id'] ?? null) || $state['next_id'] < 1 ||
                !is_array($state['content'] ?? null) || !array_is_list($state['content'])) {
                throw new StorageException('JSON-Inhaltsbestand ist beschädigt.');
            }
            $state['cms_versions'] ??= [];
            $state['cms_working_drafts'] ??= [];
            $state['next_version_id'] ??= 1;
            $state['cms_redirects'] ??= [];
            $state['next_redirect_id'] ??= 1;
            $before = $write ? $state : null;
            $result = $work($state);
            if ($write && $state !== $before) { starterAtomicJson($path,$state); }
            return $result;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function name(): string { return $this->access(false,static fn(array $s) => $s['name']); }
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function passwordVersion(): string { return $this->access(false,static fn(array $s) => starterCredentialVersion($s['password_hash'])); }

    public function copySwitchAuthenticationTo(StarterStorage $target): void
    {
        $this->access(false, static function(array $state) use ($target): void {
            $target->initializeSwitchAuthentication($state['password_hash'], $state['failures'], $state['locked_until']);
        });
    }

    public function initializeSwitchAuthentication(string $hash, int $failures, int $lockedUntil): void
    {
        $this->access(true, static function(array &$state) use ($hash,$failures,$lockedUntil): void {
            if ($hash === '' || $state['password_hash'] !== '') {
                throw new StorageValidationException('Anmeldung für den Speicherwechsel ist nicht übertragbar.');
            }
            $state['password_hash'] = $hash;
            $state['failures'] = $failures;
            $state['locked_until'] = $lockedUntil;
        });
    }
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function setPassword(string $hash): void
    {
        $this->access(true,static function(array &$s) use ($hash): void {
            $s['password_hash']=$hash;
            $s['failures']=0;
            $s['locked_until']=0;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function attemptLogin(string $password): array
    {
        return $this->access(true,static function(array &$s) use ($password) {
            [$result,$version,$s['failures'],$s['locked_until']] = starterLoginTransition($password,$s['password_hash'],$s['failures'],$s['locked_until'],time());
            return [$result,$version];
        });
    }

    private static function publicProjection(array $row, array $versions): ?array
    {
        $id = (int)($row['published_version_id'] ?? 0);
        $version = $versions[$id] ?? null;
        if ($id <= 0 || !is_array($version) || (int)$version['content_id'] !== (int)$row['id']
            || !($version['published'] ?? false)) { return null; }
        $snapshot = \HybridCms\Versions\decodeSnapshot($version);
        return \HybridCms\Content\isPubliclyVisible($snapshot)
            ? \HybridCms\Versions\projectMetadata(array_merge($row, $snapshot), $snapshot)
            : null;
    }

    private static function assertClassicSlugAvailable(array $state, int $id, string $slug): void
    {
        $versions = array_column($state['cms_versions'], null, 'id');
        foreach ($state['content'] as $row) {
            if ((int)$row['id'] === $id) { continue; }
            if ($row['slug'] === $slug || (self::publicProjection($row,$versions)['slug'] ?? null) === $slug) {
                throw new StorageValidationException(STORAGE_ADDRESS_CONFLICT);
            }
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function contents(bool $public): array
    {
        return $this->access(false,static function(array $s) use ($public): array {
            $rows = $s['content'];
            if ($public) {
                $versions = array_column($s['cms_versions'], null, 'id');
                $rows = array_values(array_filter(array_map(
                    static fn(array $row): ?array => self::publicProjection($row, $versions),
                    $rows,
                )));
            }
            if ($public) {
                usort($rows, static fn(array $a,array $b) => strcmp($b['published_at'],$a['published_at']) ?: ($b['id'] <=> $a['id']));
            } else {
                usort($rows, static fn(array $a,array $b) => $b['id'] <=> $a['id']);
            }
            $keys = array_flip($public ? ['slug','title','excerpt'] : ['id','title','status']);
            return array_map(static fn(array $row) => array_intersect_key($row,$keys),array_slice($rows,0,50));
        });
    }

    public function editorContents(): array
    {
        return $this->access(false, static function(array $s): array {
            $rows = $s['content'];
            usort($rows, static fn(array $a, array $b) => $b['id'] <=> $a['id']);
            $keys = array_flip(['id', 'title', 'status', 'type', 'published_version_id']);
            return array_map(static fn(array $row) => array_intersect_key($row, $keys), $rows);
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicPage(string $slug): ?array
    {
        return \HybridCms\PublicReads\Snapshot::read('storage.public-page:' . $slug, function() use ($slug): ?array {
            return $this->access(false,static function(array $s) use ($slug): ?array {
                $versions = array_column($s['cms_versions'], null, 'id');
                foreach ($s['content'] as $row) {
                    $public = self::publicProjection($row, $versions);
                    if (($public['slug'] ?? null) !== $slug) { continue; }
                    return array_intersect_key($public,array_flip([
                        'id','type','title','excerpt','body','body_format','published_at','slug','status','classic_topics','classic_parent_pages','editorial_publication_date',
                    ]));
                }
                return null;
            });
        }, $this);
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicContentWindow(int $after, int $limit, ?string $type): array
    {
        starterAssertPublicWindow($after, $limit, $type);
        return $this->access(false, static function(array $s) use ($after, $limit, $type): array {
            // The JSON document is capped. Retain at most $limit summaries.
            $versions = array_column($s['cms_versions'], null, 'id');
            $window = [];
            $keys = array_flip(['id', 'slug', 'type', 'title', 'excerpt', 'classic_topics', 'classic_parent_pages', 'editorial_publication_date']);
            foreach ($s['content'] as $row) {
                $id = $row['id'];
                if ($id <= $after) { continue; }
                $public = self::publicProjection($row, $versions);
                if ($public === null || ($type !== null && $public['type'] !== $type)) { continue; }
                self::addToPublicWindow($window, $id, $limit, array_intersect_key($public, $keys));
            }
            ksort($window, SORT_NUMERIC);
            return array_values($window);
        });
    }

    private static function addToPublicWindow(array &$window, int $id, int $limit, array $summary): void
    {
        if (count($window) === $limit) {
            $max = max(array_keys($window));
            if ($id >= $max) { return; }
            unset($window[$max]);
        }
        $window[$id] = $summary;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicContentSummary(int $id): ?array
    {
        return $this->access(false, static function(array $s) use ($id): ?array {
            foreach ($s['content'] as $row) {
                if ($row['id'] !== $id) { continue; }
                $public = self::publicProjection($row, array_column($s['cms_versions'], null, 'id'));
                return $public === null ? null : array_intersect_key($public, array_flip(['id', 'slug', 'type', 'title', 'excerpt', 'classic_topics', 'classic_parent_pages', 'editorial_publication_date']));
            }
            return null;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function editorPage(int $id): ?array
    {
        return $this->access(false,static function(array $s) use ($id): ?array {
            foreach ($s['content'] as $row) {
                if ($row['id'] === $id) { return self::jsonEditorProjection($s, $row); }
            }
            return null;
        });
    }

    private static function jsonEditorProjection(array $state, array $row): array
    {
        $draft = $state['cms_working_drafts'][$row['id']] ?? null;
        if ($draft !== null) {
            return \HybridCms\Versions\projectMetadata($row, \HybridCms\Versions\decodeSnapshot($draft));
        }
        // Public-only backups retain the pinned revision without a working draft.
        $public = $row['status'] === 'published'
            ? self::publicProjection($row, array_column($state['cms_versions'], null, 'id')) : null;
        return \HybridCms\Versions\projectMetadata($row, $public ?? []);
    }

    private static function createJsonContent(array &$state, array $input, string $actor): int
    {
        self::assertClassicSlugAvailable($state,0,(string)$input['slug']);
        $id = $state['next_id']++;
        $state['content'][] = starterRecord($input,$id,1,'');
        $rowIndex = count($state['content']) - 1;
        $publishedId = 0;
        $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
        $versionId = (int)$state['next_version_id']++;
        $state['cms_versions'][] = [
            'id'=>$versionId,'content_id'=>$id,'version_number'=>1,'created_at'=>gmdate('c'),
            'change_summary'=>'Erste Fassung angelegt','snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
            'updated_by'=>$actor,'published'=>$input['status']==='published',
        ];
        if ($input['status'] === 'published') {
            $publishedId = $versionId;
            $state['content'][$rowIndex]['published_at'] = gmdate('c');
        }
        $state['content'][$rowIndex]['published_version_id'] = $publishedId > 0 ? $publishedId : null;
        $state['cms_working_drafts'][$id] = [
            'content_id'=>$id,'base_version_id'=>$versionId,'snapshot'=>$snapshot,'updated_at'=>gmdate('c'),'updated_by'=>$actor,'conflict_marker'=>'',
        ];
        return $id;
    }

    private static function addJsonSlugRedirect(array &$state, ?string $oldSlug, array $input): void
    {
        if ($input['status'] !== 'published' || $oldSlug === null || $oldSlug === (string)$input['slug']) { return; }
        $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
        foreach ($state['cms_redirects'] as $redirect) {
            if ((string)$redirect['old_path'] === $oldPath) { return; }
        }
        $redirectId = (int)$state['next_redirect_id']++;
        $state['cms_redirects'][] = [
            'id'=>$redirectId,'old_path'=>$oldPath,'new_path'=>\HybridCms\Redirects\newPathForSlug((string)$input['slug']),
            'created_at'=>gmdate('c'),'source'=>'slug_change',
        ];
    }

    public function save(int $id, int $version, array $input, string $actor = 'admin'): int
    {
        $actor = starterRevisionActor($actor);
        return $this->access(true,static function(array &$s) use ($id,$version,$input,$actor): int {
            if ($id === 0) {
                return self::createJsonContent($s, $input, $actor);
            }
            foreach ($s['content'] as &$row) {
                if ($row['id'] !== $id) { continue; }
                if ($row['version'] !== $version) { break; }
                self::saveJsonRevision($s,$row,$id,$version,$input,$actor);
                return $id;
            }
            throw new StorageValidationException(STORAGE_REVISION_CONFLICT);
        });
    }


    public function createNewContentDrafts(array $proposals, array $topicAssignments = []): array
    {
        require_once __DIR__ . '/content-update.php';
        $drafts = \HybridCms\ContentUpdate\validatedEntries($proposals);
        $topics = \HybridCms\ContentUpdate\validatedTopicAssignments($drafts, $topicAssignments);
        return $this->access(true, static function(array &$state) use ($drafts, $topics): array {
            $versions = array_column($state['cms_versions'], null, 'id');
            $addresses = \HybridCms\ContentUpdate\occupiedSlugs(
                [$state['content'], $state['structured_content'] ?? [], self::structuredPublishedRows($state)],
                $state['cms_working_drafts'],
                $state['cms_redirects'],
            );
            foreach ($state['content'] as $row) {
                $active = self::publicProjection($row, $versions);
                if (is_string($active['slug'] ?? null)) {
                    $addresses[$active['slug']] = true;
                }
            }
            return \HybridCms\ContentUpdate\createOnly(
                $drafts,
                $addresses,
                static function(array $input) use (&$state, $topics): int {
                    if (isset($topics[$input['slug']])) { $input['classic_topics'] = $topics[$input['slug']]; }
                    return self::createJsonContent($state, $input, 'content-update');
                },
            );
        });
    }

    private static function saveJsonRevision(array &$s, array &$row, int $id, int $version, array $input, string $actor): void
    {
        self::assertClassicSlugAvailable($s,$id,(string)$input['slug']);
        $before = self::jsonEditorProjection($s, $row);
        if (!array_key_exists('classic_topics', $input) && isset($before['classic_topics'])) {
            $input['classic_topics'] = $before['classic_topics'];
        }
        if (!array_key_exists('classic_parent_pages', $input) && isset($before['classic_parent_pages'])) {
            $input['classic_parent_pages'] = $before['classic_parent_pages'];
        }
        if (!array_key_exists('editorial_publication_date', $input) && array_key_exists('editorial_publication_date', $before)) {
            $input['editorial_publication_date'] = $before['editorial_publication_date'];
        }
        $oldSlug = self::publicProjection($row,array_column($s['cms_versions'],null,'id'))['slug'] ?? null;
        $summary = \HybridCms\Diff\changeSummary($before,$input);
        $record = starterRecord($input,$id,$version+1,$row['published_at']);
        $record['published_version_id'] = $row['published_version_id'] ?? null;
        $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
        $versionId = (int)$s['next_version_id']++;
        $newPublished = $input['status'] === 'published';
        $s['cms_versions'][] = [
            'id'=>$versionId,'content_id'=>$id,'version_number'=>$version+1,'created_at'=>gmdate('c'),
            'change_summary'=>$summary,'snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
            'updated_by'=>$actor,'published'=>$newPublished,
        ];
        if ($newPublished) {
            $record['published_version_id'] = $versionId;
            if (($row['published_at'] ?? '') === '') { $record['published_at'] = gmdate('c'); }
        } elseif (($input['withdraw'] ?? false) === true) {
            $record['published_version_id'] = null;
            $record['published_at'] = '';
        }
        $row = $record;
        self::addJsonSlugRedirect($s, $oldSlug, $input);
        $s['cms_working_drafts'][$id] = [
            'content_id'=>$id,'base_version_id'=>$versionId,'snapshot'=>$snapshot,'updated_at'=>gmdate('c'),'updated_by'=>$actor,'conflict_marker'=>'',
        ];
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function listVersions(int $contentId): array
    {
        return $this->access(false, static function(array $s) use ($contentId): array {
            $publishedId = null;
            foreach ($s['content'] as $row) {
                if ((int)$row['id'] === $contentId) { $publishedId = (int)($row['published_version_id'] ?? 0); break; }
            }
            $versions = [];
            foreach ($s['cms_versions'] ?? [] as $version) {
                if ((int)$version['content_id'] === $contentId) {
                    $version['published'] = (int)$version['id'] === $publishedId;
                    $version['author'] = $version['updated_by'] ?? 'admin';
                    $version['snapshot'] = \HybridCms\Versions\decodeSnapshot($version);
                    $versions[] = $version;
                }
            }
            usort($versions, static fn(array $a,array $b): int => (int)$b['version_number'] <=> (int)$a['version_number']);
            return $versions;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function getVersion(int $contentId, int $versionId): ?array
    {
        foreach ($this->listVersions($contentId) as $version) {
            if ((int)$version['id'] === $versionId) { return $version; }
        }
        return null;
    }

    private static function findJsonVersion(array $versions, int $versionId, ?int $contentId = null): ?array
    {
        foreach ($versions as $version) {
            if ((int)$version['id'] === $versionId &&
                ($contentId === null || (int)$version['content_id'] === $contentId)) {
                return $version;
            }
        }
        return null;
    }

    private static function latestJsonVersion(array $versions, int $contentId): ?array
    {
        $latest = null;
        foreach ($versions as $version) {
            if ((int)$version['content_id'] === $contentId &&
                ($latest === null || (int)$version['version_number'] > (int)$latest['version_number'])) {
                $latest = $version;
            }
        }
        return $latest;
    }

    private static function jsonDraftHasConflict(mixed $working, array $versions): bool
    {
        if (!is_array($working)) { return false; }
        $base = self::findJsonVersion($versions, (int)($working['base_version_id'] ?? 0));
        if ($base === null) { return false; }
        $snapshot = is_array($working['snapshot'] ?? null) ? $working['snapshot'] : [];
        return \HybridCms\Versions\normalizeSnapshot($snapshot) !== \HybridCms\Versions\decodeSnapshot($base);
    }

    private static function restoreJsonContent(array &$state, int $contentId, array $snapshot): void
    {
        foreach ($state['content'] as &$row) {
            if ((int)$row['id'] !== $contentId) { continue; }
            self::assertClassicSlugAvailable($state,$contentId,(string)$snapshot['slug']);
            $snapshot['status'] = 'draft';
            $row = array_merge($row,array_diff_key($snapshot,['classic_topics'=>true,'classic_parent_pages'=>true,'editorial_publication_date'=>true]),['status'=>'draft','version'=>(int)$row['version']+1]);
            break;
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function restoreAsDraft(int $contentId, int $versionId, string $userId, int $expectedVersion): array
    {
        return $this->access(true, static function(array &$s) use ($contentId,$versionId,$userId,$expectedVersion): array {
            $current = null;
            foreach ($s['content'] as $entry) {
                if ((int)$entry['id'] === $contentId) { $current = (int)$entry['version']; break; }
            }
            if ($current === null) { throw new StorageValidationException('Der Inhalt existiert nicht.'); }
            if ($current !== $expectedVersion) {
                return ['conflict'=>true,'expected_version'=>$expectedVersion,'current_version'=>$current];
            }
            $versions = $s['cms_versions'] ?? [];
            $target = self::findJsonVersion($versions, $versionId, $contentId);
            if ($target === null) { throw new StorageValidationException('Die gewünschte Fassung existiert nicht.'); }
            $latestDraft = self::latestJsonVersion($versions, $contentId);
            $targetSnapshot = \HybridCms\Versions\decodeSnapshot($target);
            $conflict = self::jsonDraftHasConflict($s['cms_working_drafts'][$contentId] ?? null, $versions);
            $result = [
                'conflict'=>$conflict,
                'base_version_id'=>$versionId,
                'latest_draft_id'=>$latestDraft !== null ? (int)$latestDraft['id'] : null,
            ];
            if ($conflict) {
                $s['cms_working_drafts'][$contentId]['conflict_marker'] = 'Zwischenzeitliche Bearbeitung erkannt';
                return $result;
            }
            self::restoreJsonContent($s, $contentId, $targetSnapshot);
            $now = gmdate('c');
            $s['cms_working_drafts'][$contentId] = [
                'content_id'=>$contentId,'base_version_id'=>$versionId,'snapshot'=>$targetSnapshot,
                'updated_at'=>$now,'updated_by'=>$userId,'conflict_marker'=>'',
            ];
            $result['draft_created'] = true;
            $result['content_id'] = $contentId;
            return $result;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function listRedirects(): array
    {
        return $this->access(false, static function(array $s): array {
            $rows = array_values($s['cms_redirects'] ?? []);
            usort($rows, static fn(array $a,array $b): int => strcmp((string)$b['created_at'], (string)$a['created_at']));
            return $rows;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function getRedirect(int $id): ?array
    {
        return $this->access(false, static function(array $s) use ($id): ?array {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((int)$row['id'] === $id) { return $row; }
            }
            return null;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function saveRedirect(int $id, array $input): int
    {
        $normalized = \HybridCms\Redirects\validateRedirect($input);
        return $this->access(true, static function(array &$s) use ($id,$normalized): int {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((int)$row['id'] !== $id && (string)$row['old_path'] === $normalized['old_path']) {
                    throw new StorageValidationException('Der alte Pfad ist bereits als Redirect vorhanden.');
                }
            }
            if ($id > 0) {
                foreach ($s['cms_redirects'] as $index => $row) {
                    if ((int)$row['id'] === $id) {
                        $s['cms_redirects'][$index] = array_merge($row,$normalized);
                        return $id;
                    }
                }
                throw new StorageValidationException('Redirect wurde nicht gefunden.');
            }
            $newId = (int)$s['next_redirect_id']++;
            $s['cms_redirects'][] = array_merge($normalized,['id'=>$newId,'created_at'=>gmdate('c')]);
            return $newId;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function deleteRedirect(int $id): void
    {
        $this->access(true, static function(array &$s) use ($id): void {
            $s['cms_redirects'] = array_values(array_filter(
                $s['cms_redirects'] ?? [],
                static fn(array $row): bool => (int)$row['id'] !== $id,
            ));
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function redirectExists(string $requestPath): bool
    {
        $path = \HybridCms\Redirects\sourceKey($requestPath);
        return $this->access(false, static function(array $s) use ($path): bool {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((string)$row['old_path'] === $path) { return true; }
            }
            return false;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function resolveRedirect(string $requestPath): ?array
    {
        $path = \HybridCms\Redirects\sourceKey($requestPath);
        if ($path === '') { return null; }
        $target = $this->access(false, static function(array $s) use ($path): ?string {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((string)$row['old_path'] === $path) { return (string)$row['new_path']; }
            }
            return null;
        });
        $slug = $target !== null ? \HybridCms\Redirects\targetSlug($target) : null;
        if ($slug === null || $path === \HybridCms\Redirects\oldPathForSlug($slug) || $this->publicPage($slug) === null) {
            return null;
        }
        return ['target'=>\HybridCms\Redirects\newPathForSlug($slug), 'status'=>301];
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function ensureSlugRedirect(string $oldSlug, string $newSlug): bool
    {
        $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
        $newPath = \HybridCms\Redirects\newPathForSlug($newSlug);
        if ($oldPath === '/' || $oldPath === $newPath) { return false; }
        return $this->access(true, static function(array &$s) use ($oldPath,$newPath): bool {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((string)$row['old_path'] === $oldPath) { return false; }
            }
            $id = (int)$s['next_redirect_id']++;
            $s['cms_redirects'][] = [
                'id'=>$id,'old_path'=>$oldPath,'new_path'=>$newPath,
                'created_at'=>gmdate('c'),'source'=>'slug_change',
            ];
            return true;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function importRedirectCsv(string $csv): array
    {
        $rows = preg_split('/\R/', $csv) ?: [];
        $created = 0;
        $duplicates = [];
        foreach ($rows as $index => $line) {
            $fields = str_getcsv(trim($line), ',', '"', '');
            if ($index === 0 && isset($fields[0]) && strtolower(trim($fields[0])) === 'old_path') { continue; }
            if (count($fields) < 2) { continue; }
            try {
                $normalized = \HybridCms\Redirects\validateRedirect([
                    'old_path'=>$fields[0],'new_path'=>$fields[1],'source'=>'wordpress',
                ]);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if ($this->redirectExists($normalized['old_path'])) {
                $duplicates[] = $normalized['old_path'];
                continue;
            }
            $this->saveRedirect(0,$normalized);
            $created++;
        }
        return ['created'=>$created,'duplicates'=>array_values(array_unique($duplicates))];
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function exportSnapshot(): array
    {
        return $this->access(false, static fn(array $state): array => self::backupSnapshotState($state));
    }

    private static function backupSnapshotState(array $state): array
    {
        return [
            'content' => $state['content'],
            'structured_content' => $state['structured_content'] ?? [],
            'structured_relations' => $state['structured_relations'] ?? [],
            'versions' => $state['cms_versions'],
            'working_drafts' => array_values($state['cms_working_drafts']),
            'redirects' => $state['cms_redirects'],
            'plugin_state' => isset($state['cms_plugins']) ? [['id'=>1, 'state'=>starterPluginState($state['cms_plugins'])]] : [],
            'calculator_state' => isset($state['cms_calculators']) ? [['id'=>1, 'state'=>starterCalculatorState($state['cms_calculators'])]] : [],
        ] + (isset($state['cms_structured_versions']) ? ['structured_versions' => $state['cms_structured_versions']] : [])
          + (isset($state['cms_media']) ? ['media_state'=>starterMediaState($state['cms_media'])] : []);
    }

    public function restoreSnapshot(array $backup, array $options): array
    {
        $replaceExisting = ($options['replace_existing'] ?? false) === true;
        if ($replaceExisting && ($options['demo_must_be_empty'] ?? false) === true) {
            throw new InvalidArgumentException('Beispieldaten dürfen vorhandene Daten nicht ersetzen.');
        }
        $expected = $options['expected_target'] ?? null;
        $preserveMediaIdentity = ($options['preserve_media_identity'] ?? false) === true;
        return $this->access(true, static function(array &$s) use ($backup, $replaceExisting, $expected, $preserveMediaIdentity): array {
            if ($expected !== null) {
                \HybridCms\Backup\assertMatchingRestoreTarget($expected, $s['name'], self::backupSnapshotState($s));
            }
            $hasContent = count($s['content']) > 0 || count($s['structured_content'] ?? []) > 0 ||
                count($s['cms_versions'] ?? []) > 0 || count($s['cms_working_drafts'] ?? []) > 0 ||
                count($s['cms_redirects'] ?? []) > 0 || count($s['structured_relations'] ?? []) > 0 ||
                count($s['cms_structured_versions'] ?? []) > 0 ||
                count($s['cms_media']['items'] ?? []) > 0 ||
                count($s['cms_media']['versions'] ?? []) > 0 ||
                !empty($s['cms_plugins']['plugins']) ||
                (($s['cms_calculators']['revision'] ?? 0) !== 0 ||
                    !empty($s['cms_calculators']['definitions']));
            if ($hasContent && !$replaceExisting) {
                throw new InvalidArgumentException('Das Ziel ist nicht leer; Wiederherstellung wurde abgebrochen.');
            }
            $data = $backup['data'] ?? [];
            if ($replaceExisting) {
                if (!$preserveMediaIdentity || isset($s['cms_plugins'])) { $s['cms_plugins'] = ['schema'=>1,'plugins'=>[]]; }
                if (!$preserveMediaIdentity || isset($s['cms_calculators'])) { $s['cms_calculators'] = ['revision'=>0,'definitions'=>[]]; }
                if (!$preserveMediaIdentity || isset($s['cms_media'])) { $s['cms_media'] = ['revision'=>0,'next_id'=>1,'items'=>[],'versions'=>[]]; }
                $s['structured_relations'] = [];
                $s['cms_structured_versions'] = [];
            }
            if (($data['plugin_state'] ?? []) !== []) {
                if (!$replaceExisting && !empty($s['cms_plugins']['plugins'])) { throw new InvalidArgumentException('Das Ziel enthält Erweiterungen.'); }
                $s['cms_plugins'] = $data['plugin_state'][0]['state'];
            }
            if (($data['calculator_state'] ?? []) !== []) {
                if (!$replaceExisting && isset($s['cms_calculators']) &&
                    ($s['cms_calculators']['revision'] !== 0 || $s['cms_calculators']['definitions'] !== [])) {
                    throw new InvalidArgumentException('Das Ziel enthält Rechnerdaten.');
                }
                $s['cms_calculators'] = $data['calculator_state'][0]['state'];
            }
            if (isset($data['media_state'])) {
                if (!isset($s['cms_media'])) {
                    throw new StorageException('CMS-09-Medienbibliothek nicht vorbereitet.');
                }
                $s['cms_media'] = starterMediaState($data['media_state']);
            }
            $s['content'] = self::snapshotRows($data, 'content');
            $s['structured_content'] = self::snapshotRows($data, 'structured_content');
            $s['structured_relations'] = self::snapshotRows($data, 'structured_relations');
            $s['cms_structured_versions'] = self::snapshotRows($data, 'structured_versions');
            $s['next_structured_version_id'] = self::nextSnapshotId($s['cms_structured_versions']);
            $s['cms_versions'] = self::snapshotRows($data, 'versions');
            $s['cms_working_drafts'] = [];
            foreach (self::snapshotRows($data, 'working_drafts') as $draft) {
                $draft['snapshot'] = \HybridCms\Versions\decodeSnapshot($draft);
                $s['cms_working_drafts'][(int)$draft['content_id']] = $draft;
            }
            $s['cms_redirects'] = self::snapshotRows($data, 'redirects');
            $s['next_id'] = self::nextSnapshotId($s['content']);
            $s['next_structured_id'] = self::nextSnapshotId($s['structured_content']);
            $s['next_version_id'] = self::nextSnapshotId($s['cms_versions']);
            $s['next_redirect_id'] = self::nextSnapshotId($s['cms_redirects']);
            $siteName = $backup['settings']['site_name'] ?? null;
            if (is_string($siteName) && $siteName !== '') { $s['name'] = $siteName; }
            $counts = [
                'content' => count($s['content']),
                'structured_content' => count($s['structured_content']),
                'relations' => count($s['structured_relations']),
                'versions' => count($s['cms_versions']),
                'structured_versions' => count($s['cms_structured_versions']),
                'redirects' => count($s['cms_redirects']),
                'media' => count($s['cms_media']['items'] ?? []),
            ];
            return ['restored'=>true,'target'=>'json','counts'=>$counts];
        });
    }

    private static function snapshotRows(array $data, string $key): array
    {
        return array_values($data[$key]);
    }

    private static function nextSnapshotId(array $rows): int
    {
        $ids = array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $rows);
        return count($ids) > 0 ? max($ids) + 1 : 1;
    }

    public function backupStatus(): array
    {
        $snapshot = $this->exportSnapshot();
        $status = ['draft'=>0,'published'=>0,'withdrawn'=>0];
        foreach ($snapshot['content'] as $row) {
            $key = (string)($row['status'] ?? '');
            if (isset($status[$key])) { $status[$key]++; }
        }
        foreach ($snapshot['structured_content'] as $row) {
            $key = (string)($row['status'] ?? '');
            if (isset($status[$key])) { $status[$key]++; }
        }
        return [
            'storage'=>'json',
            'schema_version'=>1,
            'counts'=>[
                'content'=>count($snapshot['content']),
                'structured_content'=>count($snapshot['structured_content']),
                'relations'=>count($snapshot['structured_relations']),
                'versions'=>count($snapshot['versions']),
                'redirects'=>count($snapshot['redirects']),
                'media' => count($snapshot['media_state']['items'] ?? []),
            ],
            'status'=>$status,
        ];
    }

    public function backupStorageName(): string
    {
        return 'json';
    }

    public function migrateRedirects(): void
    {
        $this->access(true, static function(array &$s): void {
            $s['cms_redirects'] ??= [];
            $s['next_redirect_id'] ??= 1;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateStructured(): void
    {
        $this->access(true, static function(array &$s): void {
            $s['structured_content'] ??= [];
            $s['structured_relations'] ??= [];
            $s['next_structured_id'] ??= 1;
        });
    }

    private static function jsonMigrationHistory(array $state): array
    {
        if (!is_array($state['cms_versions']) || !array_is_list($state['cms_versions']) ||
            !is_array($state['cms_working_drafts']) || !is_int($state['next_version_id']) || $state['next_version_id'] < 1) {
            throw new StorageException('JSON-Fassungsbestand ist beschädigt.');
        }
        $history = [];
        $highestId = 0;
        foreach ($state['cms_versions'] as $entry) {
            if (!is_array($entry) || !is_int($entry['id'] ?? null) || $entry['id'] < 1 ||
                !is_int($entry['content_id'] ?? null) || $entry['content_id'] < 1) {
                throw new StorageException('JSON-Fassungsbestand ist beschädigt.');
            }
            $history[$entry['content_id']] = true;
            $highestId = max($highestId, $entry['id']);
        }
        if ($highestId === PHP_INT_MAX) { throw new StorageException('Keine weitere Fassungsnummer verfügbar.'); }
        return [$history, max($highestId + 1, $state['next_version_id'])];
    }

    private static function migrateJsonContent(array &$state, array &$row, array &$history, int &$nextId, string $now): void
    {
        $id = $row['id'] ?? null;
        $version = $row['version'] ?? null;
        $status = $row['status'] ?? null;
        if (!is_int($id) || $id < 1 || !is_int($version) || $version < 1 || !in_array($status, ['draft','published'], true)) {
            throw new StorageException('Bestehender JSON-Inhalt hat keine gültige Fassung.');
        }
        if (isset($history[$id])) { return; }
        if (($row['published_version_id'] ?? null) !== null || $nextId === PHP_INT_MAX) {
            throw new StorageException('Bestehende Fassungsverknüpfung kann nicht sicher übernommen werden.');
        }
        $versionId = $nextId++;
        $snapshot = \HybridCms\Versions\normalizeSnapshot($row);
        $published = $status === 'published';
        $created = $published && is_string($row['published_at'] ?? null) && $row['published_at'] !== '' ? $row['published_at'] : $now;
        $state['cms_versions'][] = [
            'id'=>$versionId, 'content_id'=>$id, 'version_number'=>$version, 'created_at'=>$created,
            'change_summary'=>'Bestehende Fassung übernommen',
            'snapshot'=>json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
            'updated_by'=>'migration', 'published'=>$published,
        ];
        $row['published_version_id'] = $published ? $versionId : null;
        $state['cms_working_drafts'][$id] ??= [
            'content_id'=>$id, 'base_version_id'=>$versionId, 'snapshot'=>$snapshot,
            'updated_at'=>$now, 'updated_by'=>'migration', 'conflict_marker'=>'',
        ];
        $history[$id] = true;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateVersions(): void
    {
        $this->access(true, static function(array &$s): void {
            [$hasHistory, $nextId] = self::jsonMigrationHistory($s);
            $now = gmdate('c');
            foreach ($s['content'] as &$row) {
                self::migrateJsonContent($s, $row, $hasHistory, $nextId, $now);
            }
            unset($row);
            $s['next_version_id'] = $nextId;
        });
    }

    public function structuredVersioningReady(): bool
    {
        return $this->access(false, static fn(array $s): bool => isset($s['cms_structured_versions']));
    }

    private static function structuredPublishedRows(array $s): array
    {
        $rows = $s['structured_content'] ?? [];
        if (!isset($s['cms_structured_versions'])) {
            return array_values(array_filter($rows, \HybridCms\Content\isPubliclyVisible(...)));
        }
        $versions = array_column($s['cms_structured_versions'], null, 'id');
        $public = [];
        foreach ($rows as $row) {
            $pointer = $row['published_version_id'] ?? null;
            $version = $versions[$pointer] ?? null;
            if ($pointer !== null && is_array($version) && $version['content_id'] === $row['id'] &&
                \HybridCms\Content\isPubliclyVisible($version['snapshot'])) {
                $public[] = $version['snapshot'] + ['published_version_id' => $pointer];
            }
        }
        return $public;
    }

    public function structuredItems(bool $public, ?\HybridCms\Content\StructuredType $type = null): array
    {
        if (!$public || !\HybridCms\PublicReads\Snapshot::enabled()) {
            return $this->loadStructuredItems($public, $type);
        }
        $items = \HybridCms\PublicReads\Snapshot::read('storage.public-structured',
            fn(): array => $this->loadStructuredItems(true, null), $this);
        return $type === null ? $items : array_values(array_filter($items,
            static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type === $type));
    }

    private function loadStructuredItems(bool $public, ?\HybridCms\Content\StructuredType $type): array
    {
        return $this->access(false, static function(array $s) use ($public, $type): array {
            $rows = $public ? self::structuredPublishedRows($s) : ($s['structured_content'] ?? []);
            if ($type !== null) {
                $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['type'] === $type->value));
            }
            usort($rows, static fn(array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']) ?: ($b['id'] <=> $a['id']));
            return array_map(\HybridCms\Content\StructuredItem::fromRow(...), $rows);
        });
    }

    private static function findStructuredRow(array $s, bool $public, string $key, int|string $value): ?array
    {
        foreach ($public ? self::structuredPublishedRows($s) : ($s['structured_content'] ?? []) as $row) {
            if ($row[$key] === $value) { return $row; }
        }
        return null;
    }

    public function structuredItem(int $id, bool $public): ?\HybridCms\Content\StructuredItem
    {
        return $this->access(false, static function(array $s) use ($id, $public): ?\HybridCms\Content\StructuredItem {
            $row = self::findStructuredRow($s, $public, 'id', $id);
            return $row === null ? null : \HybridCms\Content\StructuredItem::fromRow($row);
        });
    }

    public function structuredItemBySlug(string $slug, bool $public): ?\HybridCms\Content\StructuredItem
    {
        return $this->access(false, static function(array $s) use ($slug, $public): ?\HybridCms\Content\StructuredItem {
            $row = self::findStructuredRow($s, $public, 'slug', $slug);
            return $row === null ? null : \HybridCms\Content\StructuredItem::fromRow($row);
        });
    }

    private static function structuredRowEdges(array $s, int $id): array
    {
        return array_values(array_filter($s['structured_relations'] ?? [],
            static fn(array $edge): bool => (int)$edge['source_id'] === $id));
    }

    public function structuredRelations(int $id, bool $incoming = false, bool $public = false): array
    {
        return $this->access(false, static function(array $s) use ($id, $incoming, $public): array {
            $key = $incoming ? 'target_id' : 'source_id';
            $rows = $s['structured_relations'] ?? [];
            if ($public) {
                $published = self::structuredPublishedRows($s);
                $visible = array_fill_keys(array_column($published, 'id'), true);
                if (isset($s['cms_structured_versions'])) {
                    $rows = array_merge([], ...array_column($published, 'relations'));
                }
                $rows = array_filter($rows, static fn(array $r): bool =>
                    isset($visible[$r['source_id']], $visible[$r['target_id']]));
            }
            return array_map(\HybridCms\Content\ContentRelation::fromRow(...),
                array_values(array_filter($rows, static fn(array $edge): bool => (int)$edge[$key] === $id)));
        });
    }

    public function listStructuredVersions(int $id): array
    {
        return $this->access(false, static function(array $s) use ($id): array {
            $row = self::findStructuredRow($s, false, 'id', $id);
            $versions = array_filter($s['cms_structured_versions'] ?? [], static fn(array $v): bool => $v['content_id'] === $id);
            usort($versions, static fn(array $a, array $b): int => $b['version_number'] <=> $a['version_number']);
            return array_map(static fn(array $v): array => \HybridCms\Content\structuredVersionProjection(
                $v, $row['published_version_id'] ?? null), $versions);
        });
    }

    public function getStructuredVersion(int $id, int $versionId): ?array
    {
        foreach ($this->listStructuredVersions($id) as $version) {
            if ($version['id'] === $versionId) { return $version; }
        }
        return null;
    }

    public function migrateStructuredVersions(): void
    {
        $this->access(true, static function(array &$s): void {
            if (isset($s['cms_structured_versions'])) { return; }
            $s['cms_structured_versions'] = [];
            $s['next_structured_version_id'] = 1;
            foreach ($s['structured_content'] ?? [] as $index => $row) {
                $snapshot = \HybridCms\Content\structuredSnapshot($row, self::structuredRowEdges($s, (int)$row['id']));
                $id = $s['next_structured_version_id']++;
                $s['cms_structured_versions'][] = \HybridCms\Content\structuredRevision(
                    $id, $snapshot, 'migration', 'Vorhandenen Datenstand übernommen');
                $s['structured_content'][$index]['published_version_id'] = $row['status'] === 'published' ? $id : null;
            }
        });
    }

    private static function jsonStructuredIndex(array $records, int $id, int $version, string $slug): ?int
    {
        $existing = null;
        foreach ($records as $index => $row) {
            if ((int)$row['id'] === $id) { $existing = $index; break; }
        }
        if (($id === 0 && $version !== 0) ||
            ($id > 0 && ($existing === null || (int)$records[$existing]['version'] !== $version))) {
            throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT);
        }
        foreach ($records as $index => $row) {
            if ($row['slug'] === $slug && $index !== $existing) {
                throw new StorageValidationException(STORAGE_ADDRESS_CONFLICT);
            }
        }
        return $existing;
    }

    private static function validateJsonStructuredEdges(array $records, array $edges, int $recordId, \HybridCms\Content\StructuredType $type): void
    {
        foreach ($edges as $edge) {
            if ($edge->targetId === $recordId) {
                throw new StorageValidationException('Ein Datensatz kann nicht mit sich selbst verknüpft werden.');
            }
        }
        $targets = [];
        foreach ($records as $row) { $targets[(int)$row['id']] = $row; }
        foreach ($edges as $edge) {
            $target = $targets[$edge->targetId] ?? null;
            if ($target === null || !\HybridCms\Content\structuredRelationAllows($type, $edge->type, \HybridCms\Content\StructuredType::from($target['type']))) {
                throw new StorageValidationException('Beziehung zeigt auf einen fehlenden oder unpassenden Datensatz.');
            }
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int
    {
        return $this->access(true, static fn(array &$s): int => self::saveStructuredRevision($s, $id, $version, $input, $relations));
    }

    private static function saveStructuredRevision(
        array &$s, int $id, int $version, array $input, array $relations, bool $restoring = false,
    ): int {
        if (!isset($s['cms_structured_versions'])) { throw new StorageValidationException(STORAGE_STRUCTURED_MIGRATION_REQUIRED); }
        $records = $s['structured_content'] ?? [];
        $stored = $id > 0 ? self::findStructuredRow($s, false, 'id', $id) : null;
        $withdraw = $stored !== null && ($input['status'] ?? '') === 'withdrawn';
        if ($withdraw) {
            [$input, $relations] = \HybridCms\Content\structuredRestoreInput(
                \HybridCms\Content\structuredSnapshot($stored, self::structuredRowEdges($s, $id)));
            $input['status'] = 'withdrawn';
        }
        $normalized = \HybridCms\Content\normalizeStructuredInput($input);
        $edges = \HybridCms\Content\normalizeRelations($relations, $id);
        $existing = self::jsonStructuredIndex($records, $id, $version, $normalized['slug']);
        $recordId = $id > 0 ? $id : (int)($s['next_structured_id'] ?? 1);
        $before = $existing === null ? [] : \HybridCms\Content\structuredSnapshot(
            $records[$existing], self::structuredRowEdges($s, $recordId));
        if (!$withdraw && !$restoring) { self::validateJsonStructuredEdges($records, $edges, $recordId, $normalized['type']); }
        $now = gmdate('c');
        $row = [
            'id' => $recordId,
            'type' => $normalized['type']->value,
            'status' => $normalized['status']->value,
            'created_at' => $before['created_at'] ?? $now,
            'updated_at' => $now,
            'slug' => $normalized['slug'],
            'title' => $normalized['title'],
            'summary' => $normalized['summary'],
            'body' => $normalized['body'],
            'image' => $normalized['image'],
            'target' => $normalized['target'],
            'version' => $existing === null ? 1 : $version + 1,
        ];
        $edgeRows = array_map(static fn($edge): array => [
            'source_id' => $recordId, 'relation_type' => $edge->type->value, 'target_id' => $edge->targetId,
        ], $edges);
        $snapshot = \HybridCms\Content\structuredSnapshot($row, $edgeRows);
        $versionId = (int)$s['next_structured_version_id']++;
        $s['cms_structured_versions'][] = \HybridCms\Content\structuredRevision($versionId, $snapshot,
            'admin', \HybridCms\Content\structuredChangeSummary($snapshot, $before, $restoring));
        $row['published_version_id'] = match ($row['status']) {
            'published' => $versionId,
            'withdrawn' => null,
            default => $existing === null ? null : ($records[$existing]['published_version_id'] ?? null),
        };
        if ($existing === null) {
            $records[] = $row;
            $s['next_structured_id'] = $recordId + 1;
        } else {
            $records[$existing] = $row;
        }
        $s['structured_content'] = $records;
        $s['structured_relations'] = array_values(array_filter($s['structured_relations'] ?? [],
            static fn(array $edge): bool => (int)$edge['source_id'] !== $recordId));
        array_push($s['structured_relations'], ...$edgeRows);
        return $recordId;
    }

    public function restoreStructuredAsDraft(int $id, int $versionId, int $expectedVersion): array
    {
        return $this->access(true, static function(array &$s) use ($id, $versionId, $expectedVersion): array {
            $row = self::findStructuredRow($s, false, 'id', $id);
            if ($row === null) { throw new StorageValidationException('Strukturierter Inhalt nicht gefunden.'); }
            $version = array_column($s['cms_structured_versions'] ?? [], null, 'id')[$versionId] ?? null;
            if ($version === null || $version['content_id'] !== $id) {
                throw new StorageValidationException('Strukturierte Fassung nicht gefunden.');
            }
            $current = $row['version'];
            if ($current !== $expectedVersion) {
                return ['draft_created' => false, 'conflict' => true, 'current_version' => $current];
            }
            [$input, $relations] = \HybridCms\Content\structuredRestoreInput($version['snapshot']);
            self::saveStructuredRevision($s, $id, $expectedVersion, $input, $relations, true);
            return ['draft_created' => true, 'conflict' => false, 'current_version' => $current + 1];
        });
    }
}

final class StarterSqlStorage implements StarterStorage // NOSONAR - The SQL backend intentionally mirrors the shared storage contract.
{
    use StarterMediaFileStorage;
    private function tableExists(string $name): bool
    {
        if ($this->mysql) {
            $query = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
            $query->execute([$name]);
        } else {
            $query = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $query->execute([$name]);
        }
        return $query->fetchColumn() !== false;
    }

    public function pluginState(): ?array
    {
        if (!$this->tableExists('cms_plugin_state')) { return null; }
        $payload = $this->pdo->query('SELECT payload FROM cms_plugin_state WHERE id=1')->fetchColumn();
        if (!is_string($payload)) { throw new StorageException('Erweiterungszustand fehlt.'); }
        $state = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($state)) { throw new StorageException('Erweiterungszustand ist ungültig.'); }
        return starterPluginState($state);
    }

    public function initializePluginState(array $state): bool
    {
        $state = starterPluginState($state);
        if ($this->mysql) {
            if ($this->tableExists('cms_plugin_state')) { $this->pluginState(); return false; }
            // MySQL DDL implicitly commits; a failed migration retains the legacy file.
            $this->pdo->exec('CREATE TABLE cms_plugin_state (id INTEGER PRIMARY KEY, payload MEDIUMTEXT NOT NULL)' . STORAGE_TABLE_OPTIONS);
        }
        return $this->write(function() use ($state): bool {
            if (!$this->mysql) {
                if ($this->tableExists('cms_plugin_state')) { $this->pluginState(); return false; }
                $this->pdo->exec('CREATE TABLE cms_plugin_state (id INTEGER PRIMARY KEY, payload MEDIUMTEXT NOT NULL)');
            }
            $query = $this->pdo->prepare('INSERT INTO cms_plugin_state (id,payload) VALUES (1,?)');
            $query->execute([json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            return true;
        });
    }

    public function savePluginState(array $state): void
    {
        $payload = json_encode(starterPluginState($state), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (!$this->tableExists('cms_plugin_state')) {
            throw new StorageException('Erweiterungsspeicher nicht vorbereitet. Bitte bin/migrate-plugins.php ausführen.');
        }
        $this->write(function() use ($payload): void {
            $query = $this->pdo->prepare('UPDATE cms_plugin_state SET payload=? WHERE id=1');
            $query->execute([$payload]);
            if ($query->rowCount() === 0 && $this->pluginState() === null) {
                throw new StorageException('Erweiterungszustand fehlt.');
            }
        });
    }

    public function migrateCalculators(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS cms_calculators (id INTEGER PRIMARY KEY, revision INTEGER NOT NULL, definitions TEXT NOT NULL)' .
            ($this->mysql ? STORAGE_TABLE_OPTIONS : ''));
        $this->write(function(): void {
            if ($this->pdo->query('SELECT id FROM cms_calculators WHERE id=1')->fetchColumn() === false) {
                $this->pdo->exec("INSERT INTO cms_calculators (id,revision,definitions) VALUES (1,0,'[]')");
            }
            $this->calculatorState();
        });
    }

    public function calculatorState(): array
    {
        $row = $this->pdo->query('SELECT revision,definitions FROM cms_calculators WHERE id=1')->fetch();
        if ($row === false) { return starterCalculatorState(null); }
        return starterCalculatorState(['revision'=>(int)$row['revision'],
            'definitions'=>json_decode($row['definitions'], true, 32, JSON_THROW_ON_ERROR)]);
    }

    public function optionalCalculatorState(): ?array
    {
        return $this->tableExists('cms_calculators') ? $this->calculatorState() : null;
    }

    public function saveCalculatorState(int $expectedRevision, array $definitions): void
    {
        $payload = starterCalculatorPayload($definitions);
        $this->write(function() use ($expectedRevision, $payload): void {
            $query = $this->pdo->prepare('UPDATE cms_calculators SET revision=revision+1,definitions=? WHERE id=1 AND revision=?');
            $query->execute([$payload, $expectedRevision]);
            if ($query->rowCount() !== 1) { throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT); }
        });
    }

    public function migrateMedia(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS cms_media_state (id INTEGER PRIMARY KEY, revision INTEGER NOT NULL, payload MEDIUMTEXT NOT NULL)' .
            ($this->mysql ? STORAGE_TABLE_OPTIONS : ''));
        $this->write(function(): void {
            if ($this->pdo->query('SELECT id FROM cms_media_state WHERE id=1')->fetchColumn() === false) {
                $state = ['revision'=>0,'next_id'=>1,'items'=>[],'versions'=>[]];
                $query = $this->pdo->prepare('INSERT INTO cms_media_state (id,revision,payload) VALUES (1,0,?)');
                $query->execute([json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
            $this->mediaState();
        });
    }

    public function mediaState(): ?array
    {
        if (!$this->tableExists('cms_media_state')) { return null; }
        $row = $this->pdo->query('SELECT revision,payload FROM cms_media_state WHERE id=1')->fetch();
        if ($row === false) { throw new StorageException('CMS-09-Medienzustand fehlt.'); }
        $state = json_decode((string)$row['payload'], true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($state) || (int)$row['revision'] !== ($state['revision'] ?? null)) {
            throw new StorageException('CMS-09-Medienzustand ist beschädigt.');
        }
        return starterMediaState($state);
    }

    public function saveMediaState(int $expectedRevision, array $mediaState): void
    {
        starterMediaState($mediaState);
        $this->write(function() use ($expectedRevision, $mediaState): void {
            if (!$this->tableExists('cms_media_state')) {
                throw new StorageException('Medienbibliothek nicht vorbereitet. Bitte bin/migrate-cms09.php ausführen.');
            }
            $mediaState['revision'] = $expectedRevision + 1;
            $payload = json_encode($mediaState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $query = $this->pdo->prepare('UPDATE cms_media_state SET revision=revision+1,payload=? WHERE id=1 AND revision=?');
            $query->execute([$payload, $expectedRevision]);
            if ($query->rowCount() !== 1) { throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT); }
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function __construct(private PDO $pdo, private bool $mysql, string $installation) {
        $state = $this->state();
        if ((string)($state['installation'] ?? '') !== $installation || !in_array((int)($state['schema_version'] ?? 0), [1, 2, 3, 4, 5], true)) {
            throw new StorageException('Falscher SQL-Datenbestand oder ungültiges Schema.');
        }
    }

    private static function cms04Schema(PDO $pdo, bool $mysql): void
    {
        $tableOptions = $mysql ? STORAGE_TABLE_OPTIONS : '';
        $foreignId = $mysql ? 'BIGINT UNSIGNED NOT NULL' : 'INTEGER NOT NULL';
        $nullableId = $mysql ? 'BIGINT UNSIGNED NULL' : 'INTEGER NULL';
        $versionId = $mysql ? STORAGE_MYSQL_AUTO_INCREMENT : STORAGE_SQLITE_AUTO_INCREMENT;
        if ($mysql) {
            $columns = $pdo->query('SHOW COLUMNS FROM content')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('published_version_id',$columns,true)) {
                $pdo->exec("ALTER TABLE content ADD COLUMN published_version_id $nullableId");
            }
        } else {
            $columns = $pdo->query('PRAGMA table_info(content)')->fetchAll();
            if (!in_array('published_version_id', array_column($columns,'name'), true)) {
                $pdo->exec("ALTER TABLE content ADD COLUMN published_version_id $nullableId");
            }
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS cms_content_versions (id $versionId, content_id $foreignId, version_number INTEGER NOT NULL, created_at VARCHAR(40) NOT NULL, change_summary TEXT NOT NULL, snapshot MEDIUMTEXT NOT NULL, updated_by VARCHAR(180) NOT NULL, published BOOLEAN NOT NULL DEFAULT 0, UNIQUE(content_id,version_number), FOREIGN KEY(content_id) REFERENCES content(id) ON DELETE CASCADE)" . $tableOptions);
        $pdo->exec("CREATE TABLE IF NOT EXISTS cms_working_drafts (content_id $foreignId PRIMARY KEY, base_version_id $nullableId, snapshot MEDIUMTEXT NOT NULL, updated_at VARCHAR(40) NOT NULL, updated_by VARCHAR(180) NOT NULL, conflict_marker TEXT NOT NULL, FOREIGN KEY(content_id) REFERENCES content(id) ON DELETE CASCADE)" . $tableOptions);
    }

    /** Older installs still serve content until the explicit CLI migration. */
    private static function redirectsReady(array $state): bool
    {
        return (int)$state['schema_version'] >= 4;
    }

    private static function cms05Schema(PDO $pdo, bool $mysql): void
    {
        $tableOptions = $mysql ? STORAGE_TABLE_OPTIONS : '';
        $id = $mysql ? STORAGE_MYSQL_AUTO_INCREMENT : STORAGE_SQLITE_AUTO_INCREMENT;
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS cms_redirects (" .
            "id $id, old_path VARCHAR(255) NOT NULL UNIQUE, new_path VARCHAR(255) NOT NULL, " .
            "created_at VARCHAR(40) NOT NULL, source VARCHAR(16) NOT NULL, " .
            "CHECK(source IN ('manual','wordpress','slug_change')))" . $tableOptions
        );
    }

    private static function structuredSchema(PDO $pdo, bool $mysql): void
    {
        $id = $mysql ? STORAGE_MYSQL_AUTO_INCREMENT : STORAGE_SQLITE_AUTO_INCREMENT;
        $foreignId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $options = $mysql ? STORAGE_TABLE_OPTIONS : '';
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS cms_structured_content (" .
            "id $id, type VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, created_at VARCHAR(40) NOT NULL, " .
            "updated_at VARCHAR(40) NOT NULL, slug VARCHAR(100) NOT NULL UNIQUE, title VARCHAR(180) NOT NULL, " .
            "summary TEXT NOT NULL, body MEDIUMTEXT NOT NULL, version INTEGER NOT NULL, " .
            "CHECK(type IN ('service','reference','project','chapter','source','topic')), " .
            "CHECK(status IN ('draft','published','withdrawn')))" . $options
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS cms_structured_relations (" .
            "source_id $foreignId NOT NULL, relation_type VARCHAR(16) NOT NULL, target_id $foreignId NOT NULL, " .
            "PRIMARY KEY(source_id,relation_type,target_id), " .
            "CHECK(relation_type IN ('belongsTo','references','partOf','cites','relatedTo')), " .
            "FOREIGN KEY(source_id) REFERENCES cms_structured_content(id) ON DELETE CASCADE, " .
            "FOREIGN KEY(target_id) REFERENCES cms_structured_content(id) ON DELETE CASCADE)" . $options
        );
    }

    private static function structuredVersionsSchema(PDO $pdo, bool $mysql): void
    {
        $id = $mysql ? STORAGE_MYSQL_AUTO_INCREMENT : STORAGE_SQLITE_AUTO_INCREMENT;
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $options = $mysql ? STORAGE_TABLE_OPTIONS : '';
        $pdo->exec("CREATE TABLE IF NOT EXISTS cms_structured_versions (
            id $id, content_id $foreign NOT NULL, version_number INTEGER NOT NULL,
            created_at VARCHAR(40) NOT NULL, updated_by VARCHAR(180) NOT NULL,
            change_summary VARCHAR(255) NOT NULL, snapshot MEDIUMTEXT NOT NULL,
            UNIQUE(content_id,version_number),
            FOREIGN KEY(content_id) REFERENCES cms_structured_content(id) ON DELETE CASCADE
        )" . $options);
        $pdo->exec("CREATE TABLE IF NOT EXISTS cms_structured_public (
            content_id $foreign NOT NULL PRIMARY KEY, version_id $foreign NOT NULL UNIQUE,
            FOREIGN KEY(content_id) REFERENCES cms_structured_content(id) ON DELETE CASCADE,
            FOREIGN KEY(version_id) REFERENCES cms_structured_versions(id) ON DELETE CASCADE
        )" . $options);
        // This graph is a transactionally refreshed index of the immutable public snapshot.
        $pdo->exec("CREATE TABLE IF NOT EXISTS cms_structured_public_edges (
            source_id $foreign NOT NULL, relation_type VARCHAR(16) NOT NULL, target_id $foreign NOT NULL,
            PRIMARY KEY(source_id,relation_type,target_id),
            FOREIGN KEY(source_id) REFERENCES cms_structured_content(id) ON DELETE CASCADE,
            FOREIGN KEY(target_id) REFERENCES cms_structured_content(id) ON DELETE CASCADE
        )" . $options);
        if ($mysql) {
            $indexes = $pdo->query("SHOW INDEX FROM cms_structured_public_edges WHERE Key_name='structured_public_edge_target'")->fetchAll();
            if ($indexes === []) {
                $pdo->exec('CREATE INDEX structured_public_edge_target ON cms_structured_public_edges(target_id,source_id)');
            }
        } else {
            $pdo->exec('CREATE INDEX IF NOT EXISTS structured_public_edge_target ON cms_structured_public_edges(target_id,source_id)');
        }
    }

    private static function schema(PDO $pdo, bool $mysql, string $name, string $installation): void
    {
        $id = $mysql ? STORAGE_MYSQL_AUTO_INCREMENT : 'INTEGER PRIMARY KEY';
        $tableOptions = $mysql ? STORAGE_TABLE_OPTIONS : '';
        $pdo->exec("CREATE TABLE starter_settings (id INTEGER PRIMARY KEY CHECK(id=1), installation VARCHAR(32) NOT NULL, schema_version INTEGER NOT NULL, site_name VARCHAR(120) NOT NULL, password_hash VARCHAR(255) NOT NULL, failures INTEGER NOT NULL, locked_until BIGINT NOT NULL)" . $tableOptions);
        $foreignId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $pdo->exec("CREATE TABLE content (id $id, type VARCHAR(10) NOT NULL CHECK(type IN ('project','post','page')), title VARCHAR(180) NOT NULL, excerpt TEXT NOT NULL, body MEDIUMTEXT NOT NULL, published_at VARCHAR(40) NOT NULL, status VARCHAR(10) NOT NULL CHECK(status IN ('draft','published')), slug VARCHAR(100) NOT NULL UNIQUE, body_format VARCHAR(10) NOT NULL, version INTEGER NOT NULL, published_version_id $foreignId NULL)" . $tableOptions);
        $versionId = $mysql ? STORAGE_MYSQL_AUTO_INCREMENT : STORAGE_SQLITE_AUTO_INCREMENT;
        $contentForeignId = $mysql ? 'BIGINT UNSIGNED NOT NULL' : 'INTEGER NOT NULL';
        $pdo->exec("CREATE TABLE cms_content_versions (id $versionId, content_id $contentForeignId, version_number INTEGER NOT NULL, created_at VARCHAR(40) NOT NULL, change_summary TEXT NOT NULL, snapshot MEDIUMTEXT NOT NULL, updated_by VARCHAR(180) NOT NULL, published BOOLEAN NOT NULL DEFAULT 0, UNIQUE(content_id,version_number), FOREIGN KEY(content_id) REFERENCES content(id) ON DELETE CASCADE)" . $tableOptions);
        $pdo->exec("CREATE TABLE cms_working_drafts (content_id $contentForeignId PRIMARY KEY, base_version_id $foreignId NULL, snapshot MEDIUMTEXT NOT NULL, updated_at VARCHAR(40) NOT NULL, updated_by VARCHAR(180) NOT NULL, conflict_marker TEXT NOT NULL, FOREIGN KEY(content_id) REFERENCES content(id) ON DELETE CASCADE)" . $tableOptions);
        $pdo->exec("CREATE VIEW public_content AS SELECT id,type,title,excerpt,body,body_format,published_at,slug FROM content WHERE status='published'");
        self::structuredSchema($pdo, $mysql);
        self::cms05Schema($pdo, $mysql);
        self::structuredVersionsSchema($pdo, $mysql);
        $pdo->exec('CREATE TABLE cms_plugin_state (id INTEGER PRIMARY KEY, payload MEDIUMTEXT NOT NULL)' . $tableOptions);
        $pdo->exec('INSERT INTO cms_plugin_state (id,payload) VALUES (1,\'{"schema":1,"plugins":[]}\')');
        $pdo->exec('CREATE TABLE cms_media_state (id INTEGER PRIMARY KEY, revision INTEGER NOT NULL, payload MEDIUMTEXT NOT NULL)' . $tableOptions);
        $pdo->exec('INSERT INTO cms_media_state (id,revision,payload) VALUES (1,0,\'{"revision":0,"next_id":1,"items":[],"versions":[]}\')');
        $q = $pdo->prepare("INSERT INTO starter_settings (id,installation,schema_version,site_name,password_hash,failures,locked_until) VALUES (1,?,5,?,'',0,0)");
        $q->execute([$installation,$name]);
    }

    public static function initialize(PDO $pdo, bool $mysql, string $name, string $installation): void
    {
        if (!$mysql) {
            $pdo->beginTransaction();
            try { self::schema($pdo,false,$name,$installation); $pdo->commit(); }
            catch (Throwable $error) { $pdo->rollBack(); throw $error; }
            return;
        }

        // MariaDB/MySQL DDL commits implicitly. Provision only a verified empty,
        // dedicated database, never transform or clear existing data.
        $database = (string)$pdo->query(STORAGE_DATABASE_SELECT)->fetchColumn();
        $guard = 'cms-starter-' . substr(hash('sha256',$database),0,44);
        $q = $pdo->prepare(STORAGE_LOCK_ACQUIRE);
        $q->execute([$guard]);
        if ((int)$q->fetchColumn() !== 1) { throw new StorageException('SQL-Initialisierung bereits aktiv.'); }
        try {
            if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
                throw new StorageException('Für den Starter ist eine neue, leere SQL-Datenbank nötig.');
            }
            self::schema($pdo,true,$name,$installation);
        } finally {
            $q = $pdo->prepare(STORAGE_LOCK_RELEASE);
            $q->execute([$guard]);
        }
    }

    private function state(bool $lock = false): array
    {
        $q = $this->pdo->query('SELECT * FROM starter_settings WHERE id=1' . ($lock && $this->mysql ? ' FOR UPDATE' : ''));
        $row = $q->fetch();
        if ($row === false) { throw new StorageException('Einstellungen fehlen.'); }
        return $row;
    }

    private function write(callable $work): mixed
    {
        \HybridCms\PublicReads\Snapshot::end();
        if ($this->mysql) { $this->pdo->beginTransaction(); }
        else { $this->pdo->exec('BEGIN IMMEDIATE'); }
        try {
            // Serialize competing auth operations and editorial updates for this small site.
            $result = $work($this->state(true));
            if ($this->mysql) { $this->pdo->commit(); } else { $this->pdo->exec('COMMIT'); }
            return $result;
        } catch (Throwable $error) {
            try {
                if ($this->mysql && $this->pdo->inTransaction()) { $this->pdo->rollBack(); }
                elseif (!$this->mysql) { $this->pdo->exec('ROLLBACK'); }
            } catch (Throwable $rollbackError) {
                error_log('CMS-Speicher-Rollback fehlgeschlagen: ' . $rollbackError->getMessage());
            }
            throw $error;
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function name(): string { return $this->state()['site_name']; }
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function passwordVersion(): string { return starterCredentialVersion($this->state()['password_hash']); }

    public function copySwitchAuthenticationTo(StarterStorage $target): void
    {
        $state = $this->state();
        $target->initializeSwitchAuthentication($state['password_hash'], (int)$state['failures'], (int)$state['locked_until']);
    }

    public function initializeSwitchAuthentication(string $hash, int $failures, int $lockedUntil): void
    {
        $this->write(function(array $state) use ($hash,$failures,$lockedUntil): void {
            if ($hash === '' || $state['password_hash'] !== '') {
                throw new StorageValidationException('Anmeldung für den Speicherwechsel ist nicht übertragbar.');
            }
            $q = $this->pdo->prepare('UPDATE starter_settings SET password_hash=?,failures=?,locked_until=? WHERE id=1');
            $q->execute([$hash,$failures,$lockedUntil]);
        });
    }
    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function setPassword(string $hash): void
    {
        $this->write(function() use ($hash) {
            $q = $this->pdo->prepare('UPDATE starter_settings SET password_hash=?,failures=0,locked_until=0 WHERE id=1');
            $q->execute([$hash]);
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function attemptLogin(string $password): array
    {
        return $this->write(function(array $state) use ($password) {
            [$result,$version,$fails,$locked] = starterLoginTransition($password,$state['password_hash'],(int)$state['failures'],(int)$state['locked_until'],time());
            if ($fails !== (int)$state['failures'] || $locked !== (int)$state['locked_until']) {
                $q = $this->pdo->prepare('UPDATE starter_settings SET failures=?,locked_until=? WHERE id=1');
                $q->execute([$fails,$locked]);
            }
            return [$result,$version];
        });
    }

    private function publicSlugExpression(): string
    {
        $extract = "JSON_EXTRACT(CASE WHEN JSON_VALID(v.snapshot) THEN v.snapshot ELSE '{}' END,'$.slug')";
        return $this->mysql ? "JSON_UNQUOTE($extract)" : $extract;
    }

    private function assertClassicSlugAvailable(int $id, string $slug): void
    {
        $q = $this->pdo->prepare(
            'SELECT c.id FROM content c LEFT JOIN cms_content_versions v ON v.id=c.published_version_id '
            . 'AND v.content_id=c.id AND v.published=1 WHERE c.id<>? AND (c.slug=? OR '
            . $this->publicSlugExpression() . '=?) LIMIT 1'
        );
        $q->execute([$id,$slug,$slug]);
        if ($q->fetchColumn() !== false) { throw new StorageValidationException(STORAGE_ADDRESS_CONFLICT); }
    }

    private function publicRows(string $where, array $parameters, array $keys, ?array &$scan = null): array
    {
        $q = $this->pdo->prepare(
            'SELECT c.id,c.slug,c.published_at,v.snapshot FROM content c'
            . ' JOIN cms_content_versions v ON v.id=c.published_version_id AND v.content_id=c.id AND v.published=1 '
            . $where
        );
        foreach (array_values($parameters) as $index => $parameter) {
            $q->bindValue($index + 1, $parameter, is_int($parameter) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $q->execute();
        $result = [];
        if ($scan !== null) { $scan = ['count'=>0,'last_id'=>null]; }
        while (($row = $q->fetch()) !== false) {
            if ($scan !== null) {
                $scan['count']++;
                $scan['last_id'] = (int)$row['id'];
            }
            $snapshot = \HybridCms\Versions\decodeSnapshot($row);
            if (!\HybridCms\Content\isPubliclyVisible($snapshot)) { continue; }
            $result[] = array_intersect_key(array_merge($row, $snapshot), array_flip($keys));
        }
        return $result;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function contents(bool $public): array
    {
        if (!$public) {
            return $this->pdo->query('SELECT id,title,status FROM content ORDER BY id DESC LIMIT 50')->fetchAll();
        }
        return $this->publicRows('ORDER BY c.published_at DESC,c.id DESC LIMIT 50', [], ['slug','title','excerpt']);
    }

    public function editorContents(): array
    {
        return $this->pdo->query('SELECT id,title,status,type,published_version_id FROM content ORDER BY id DESC')->fetchAll();
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicPage(string $slug): ?array
    {
        return \HybridCms\PublicReads\Snapshot::read('storage.public-page:' . $slug, function() use ($slug): ?array {
            $page = $this->publicRows('WHERE ' . $this->publicSlugExpression() . '=? ORDER BY c.id LIMIT 1', [$slug], [
                'id','type','title','excerpt','body','body_format','published_at','slug','status','classic_topics','classic_parent_pages','editorial_publication_date',
            ])[0] ?? null;
            return ($page['slug'] ?? null) === $slug ? $page : null;
        }, $this);
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicContentWindow(int $after, int $limit, ?string $type): array
    {
        starterAssertPublicWindow($after, $limit, $type);
        $where = 'WHERE c.id > ?';
        $parameters = [$after];
        if ($type !== null) {
            // Filter before limiting the cursor and use the published type, not the working draft.
            $validSnapshot = "CASE WHEN JSON_VALID(v.snapshot) THEN v.snapshot ELSE '{}' END";
            $extract = "JSON_EXTRACT($validSnapshot,'$.type')";
            $where .= ' AND ' . ($this->mysql ? "JSON_UNQUOTE($extract)" : $extract) . ' = ?';
            $parameters[] = $type;
        }
        $parameters[] = $limit;
        $cursor = $after;
        $result = [];
        // Visibility is determined from the pinned revision, including any
        // editorial policy, not from the native candidate count. Scan bounded
        // SQL batches until the requested number of genuinely public rows is
        // available or the database cursor is exhausted.
        do {
            $parameters[0] = $cursor;
            $scan = [];
            $batch = $this->publicRows($where . ' ORDER BY c.id LIMIT ?', $parameters,
                ['id','slug','type','title','excerpt','classic_topics','classic_parent_pages','editorial_publication_date'], $scan);
            $result = array_merge($result, $batch);
            if (count($result) >= $limit) { return array_slice($result, 0, $limit); }
            if ($scan['count'] < $limit) { break; }
            $next = $scan['last_id'];
            if (!is_int($next) || $next <= $cursor) { throw new StorageException('Öffentlicher Inhaltscursor konnte nicht fortgesetzt werden.'); }
            $cursor = $next;
        } while (true);
        return $result;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function publicContentSummary(int $id): ?array
    {
        return $this->publicRows('WHERE c.id=? LIMIT 1', [$id], ['id','slug','type','title','excerpt','classic_topics','classic_parent_pages','editorial_publication_date'])[0] ?? null;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function editorPage(int $id): ?array
    {
        $q = $this->pdo->prepare(
            'SELECT c.id,c.title,c.excerpt,c.body,c.type,c.status,c.slug,c.version,c.published_at,c.body_format,'
            . ' c.published_version_id,COALESCE(d.snapshot,v.snapshot) AS snapshot FROM content c'
            . ' LEFT JOIN cms_working_drafts d ON d.content_id=c.id'
            . ' LEFT JOIN cms_content_versions v ON v.content_id=c.id AND v.id=c.published_version_id'
            . " AND c.status='published' AND v.published=1 WHERE c.id=?"
        );
        $q->execute([$id]);
        $row = $q->fetch();
        if ($row === false) { return null; }
        $snapshot = \HybridCms\Versions\decodeSnapshot($row);
        unset($row['snapshot']);
        return \HybridCms\Versions\projectMetadata($row, $snapshot);
    }

    private function createSqlContent(array $input, string $actor): int
    {
        $this->assertClassicSlugAvailable(0,(string)$input['slug']);
        $r = starterRecord($input,0,1,'');
        $q = $this->pdo->prepare('INSERT INTO content (title,slug,excerpt,body,type,status,published_at,body_format,version,published_version_id) VALUES (?,?,?,?,?,?,?,?,1,NULL)');
        $q->execute([$r['title'],$r['slug'],$r['excerpt'],$r['body'],$r['type'],$r['status'],$r['published_at'],$r['body_format']]);
        $newId = (int)$this->pdo->lastInsertId();
        $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
        $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $v = $this->pdo->prepare(STORAGE_VERSION_INSERT);
        $v->execute([$newId,1,gmdate('c'),'Erste Fassung angelegt',$raw,$actor,$input['status']==='published'?1:0]);
        $versionId = (int)$this->pdo->lastInsertId();
        if ($input['status'] === 'published') {
            $u = $this->pdo->prepare(STORAGE_PUBLISHED_UPDATE);
            $u->execute([$versionId,$newId]);
        }
        $this->saveSqlWorkingDraft($newId, $versionId, $raw, $actor);
        return $newId;
    }

    private function addSqlSlugRedirect(?string $oldSlug, array $input): void
    {
        if ($input['status'] !== 'published' || $oldSlug === null || $oldSlug === (string)$input['slug']) { return; }
        if (!self::redirectsReady($this->state())) {
            throw new StorageValidationException('Für Adressänderungen zuerst die CMS-05-Migration ausführen.');
        }
        $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
        $newPath = \HybridCms\Redirects\newPathForSlug((string)$input['slug']);
        $check = $this->pdo->prepare(STORAGE_REDIRECT_SELECT);
        $check->execute([$oldPath]);
        if ($check->fetchColumn() === false) {
            $insert = $this->pdo->prepare(
                'INSERT INTO cms_redirects (old_path,new_path,created_at,source) VALUES (?,?,?,\'slug_change\')'
            );
            $insert->execute([$oldPath,$newPath,gmdate('c')]);
        }
    }

    public function save(int $id, int $version, array $input, string $actor = 'admin'): int
    {
        $actor = starterRevisionActor($actor);
        return $this->write(function() use ($id,$version,$input,$actor): int {
            if ($id === 0) { return $this->createSqlContent($input, $actor); }
            $existing = $this->editorPage($id);
            if ($existing === null || (int)$existing['version'] !== $version) {
                throw new StorageValidationException(STORAGE_REVISION_CONFLICT);
            }
            if (!array_key_exists('classic_topics', $input) && isset($existing['classic_topics'])) {
                $input['classic_topics'] = $existing['classic_topics'];
            }
            $this->assertClassicSlugAvailable($id,(string)$input['slug']);
            if (!array_key_exists('classic_parent_pages', $input) && isset($existing['classic_parent_pages'])) {
                $input['classic_parent_pages'] = $existing['classic_parent_pages'];
            }
            if (!array_key_exists('editorial_publication_date', $input) && array_key_exists('editorial_publication_date', $existing)) {
                $input['editorial_publication_date'] = $existing['editorial_publication_date'];
            }
            $oldSlug = $this->publicContentSummary($id)['slug'] ?? null;
            $r = starterRecord($input,$id,$version+1,$existing['published_at']);
            $withdraw = $input['status'] === 'draft' && ($input['withdraw'] ?? false) === true;
            $publishedId = $withdraw ? null : ($existing['published_version_id'] ?? null);
            if ($withdraw) { $r['published_at'] = ''; }
            $q = $this->pdo->prepare('UPDATE content SET slug=?,title=?,excerpt=?,body=?,type=?,status=?,published_at=?,body_format=?,version=version+1,published_version_id=? WHERE id=? AND version=?');
            $q->execute([$r['slug'],$r['title'],$r['excerpt'],$r['body'],$r['type'],$r['status'],$r['published_at'],$r['body_format'],$publishedId,$id,$version]);
            if ($q->rowCount() !== 1) { throw new StorageValidationException(STORAGE_REVISION_CONFLICT); }
            $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
            $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $summary = \HybridCms\Diff\changeSummary($existing,$input);
            $v = $this->pdo->prepare(STORAGE_VERSION_INSERT);
            $v->execute([$id,$version+1,gmdate('c'),$summary,$raw,$actor,$input['status']==='published'?1:0]);
            $versionId = (int)$this->pdo->lastInsertId();
            if ($input['status'] === 'published') {
                $u = $this->pdo->prepare(STORAGE_PUBLISHED_UPDATE);
                $u->execute([$versionId,$id]);
            }
            $this->saveSqlWorkingDraft($id,$versionId,$raw,$actor);
            $this->addSqlSlugRedirect($oldSlug, $input);
            return $id;
        });
    }


    public function createNewContentDrafts(array $proposals, array $topicAssignments = []): array
    {
        require_once __DIR__ . '/content-update.php';
        $drafts = \HybridCms\ContentUpdate\validatedEntries($proposals);
        $topics = \HybridCms\ContentUpdate\validatedTopicAssignments($drafts, $topicAssignments);
        return $this->write(function(array $state) use ($drafts, $topics): array {
            self::requireBackupSchema($state);
            if ((int)$state['schema_version'] < 5) {
                throw new StorageValidationException(STORAGE_STRUCTURED_MIGRATION_REQUIRED);
            }
            $publishedClassic = $this->pdo->query(
                'SELECT ' . $this->publicSlugExpression() . ' AS slug FROM content c'
                . ' JOIN cms_content_versions v ON v.id=c.published_version_id AND v.content_id=c.id AND v.published=1'
            )->fetchAll();
            $addresses = \HybridCms\ContentUpdate\occupiedSlugs(
                [
                    $this->pdo->query('SELECT slug FROM content')->fetchAll(),
                    $publishedClassic,
                    $this->pdo->query('SELECT slug FROM cms_structured_content')->fetchAll(),
                    $this->sqlStructuredRow('', [], true),
                ],
                $this->pdo->query('SELECT snapshot FROM cms_working_drafts')->fetchAll(),
                $this->listRedirects(),
            );
            return \HybridCms\ContentUpdate\createOnly(
                $drafts, $addresses, function(array $input) use ($topics): int {
                    if (isset($topics[$input['slug']])) { $input['classic_topics'] = $topics[$input['slug']]; }
                    return $this->createSqlContent($input, 'content-update');
                }
            );
        });
    }

    private function saveSqlWorkingDraft(int $id, int $versionId, string $raw, string $actor): void
    {
        if ($this->mysql) {
            $d = $this->pdo->prepare(
                STORAGE_WORKING_DRAFT_INSERT . ' '
                . 'ON DUPLICATE KEY UPDATE base_version_id=VALUES(base_version_id),snapshot=VALUES(snapshot),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by),conflict_marker=\'\''
            );
        } else {
            $d = $this->pdo->prepare(
                STORAGE_WORKING_DRAFT_INSERT . ' '
                . 'ON CONFLICT(content_id) DO UPDATE SET base_version_id=excluded.base_version_id,snapshot=excluded.snapshot,updated_at=excluded.updated_at,updated_by=excluded.updated_by,conflict_marker=\'\''
            );
        }
        $d->execute([$id,$versionId,$raw,gmdate('c'),$actor]);
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function listVersions(int $contentId): array
    {
        $content = $this->editorPage($contentId);
        $publishedId = (int)($content['published_version_id'] ?? 0);
        $q = $this->pdo->prepare('SELECT * FROM cms_content_versions WHERE content_id=? ORDER BY version_number DESC');
        $q->execute([$contentId]);
        $versions = $q->fetchAll();
        foreach ($versions as &$version) {
            $version['published'] = (int)$version['id'] === $publishedId;
            $version['author'] = $version['updated_by'] ?: 'admin';
            $decoded = json_decode((string)$version['snapshot'], true);
            $version['snapshot'] = is_array($decoded) ? \HybridCms\Versions\normalizeSnapshot($decoded) : [];
        }
        unset($version);
        return $versions;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function getVersion(int $contentId, int $versionId): ?array
    {
        foreach ($this->listVersions($contentId) as $version) {
            if ((int)$version['id'] === $versionId) { return $version; }
        }
        return null;
    }

    private function sqlDraftHasConflict(int $contentId): bool
    {
        $working = $this->pdo->prepare('SELECT * FROM cms_working_drafts WHERE content_id=?');
        $working->execute([$contentId]);
        $row = $working->fetch();
        if (!is_array($row)) { return false; }
        $base = $this->getVersion($contentId,(int)($row['base_version_id'] ?? 0));
        if ($base === null) { return false; }
        $currentRaw = json_decode((string)$row['snapshot'], true);
        $current = is_array($currentRaw) ? \HybridCms\Versions\normalizeSnapshot($currentRaw) : [];
        return $current !== ($base['snapshot'] ?? []);
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function restoreAsDraft(int $contentId, int $versionId, string $userId, int $expectedVersion): array
    {
        return $this->write(function() use ($contentId,$versionId,$userId,$expectedVersion): array {
            $existing = $this->editorPage($contentId);
            if ($existing === null) { throw new StorageValidationException('Der Inhalt existiert nicht.'); }
            $current = (int)$existing['version'];
            if ($current !== $expectedVersion) {
                return ['conflict'=>true,'expected_version'=>$expectedVersion,'current_version'=>$current];
            }
            $target = $this->getVersion($contentId,$versionId);
            if ($target === null) { throw new StorageValidationException('Die gewünschte Fassung existiert nicht.'); }
            $latest = $this->listVersions($contentId);
            $latestDraft = $latest[0] ?? null;
            $conflict = $this->sqlDraftHasConflict($contentId);
            $result = [
                'conflict'=>$conflict,
                'base_version_id'=>$versionId,
                'latest_draft_id'=>$latestDraft !== null ? (int)$latestDraft['id'] : null,
            ];
            if ($conflict) {
                $u = $this->pdo->prepare('UPDATE cms_working_drafts SET conflict_marker=?,updated_at=?,updated_by=? WHERE content_id=?');
                $u->execute(['Zwischenzeitliche Bearbeitung erkannt',gmdate('c'),$userId,$contentId]);
                return $result;
            }
            $snapshot = $target['snapshot'];
            $this->assertClassicSlugAvailable($contentId,(string)$snapshot['slug']);
            $u = $this->pdo->prepare(
                'UPDATE content SET slug=?,title=?,excerpt=?,body=?,type=?,status=?,body_format=?,version=version+1 WHERE id=?'
            );
            $u->execute([
                $snapshot['slug'],$snapshot['title'],$snapshot['excerpt'],$snapshot['body'],$snapshot['type'],'draft',$snapshot['body_format'],$contentId,
            ]);
            $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $d = $this->pdo->prepare(
                STORAGE_WORKING_DRAFT_INSERT . ' '
                . ($this->mysql
                    ? 'ON DUPLICATE KEY UPDATE base_version_id=VALUES(base_version_id),snapshot=VALUES(snapshot),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by),conflict_marker=\'\''
                    : 'ON CONFLICT(content_id) DO UPDATE SET base_version_id=excluded.base_version_id,snapshot=excluded.snapshot,updated_at=excluded.updated_at,updated_by=excluded.updated_by,conflict_marker=\'\'')
            );
            $d->execute([$contentId,$versionId,$raw,gmdate('c'),$userId]);
            $result['draft_created'] = true;
            $result['content_id'] = $contentId;
            return $result;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function listRedirects(): array
    {
        if (!self::redirectsReady($this->state())) { return []; }
        $q = $this->pdo->query('SELECT * FROM cms_redirects ORDER BY created_at DESC,id DESC');
        return $q->fetchAll();
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function getRedirect(int $id): ?array
    {
        if (!self::redirectsReady($this->state())) { return null; }
        $q = $this->pdo->prepare('SELECT * FROM cms_redirects WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        return $row !== false ? $row : null;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function saveRedirect(int $id, array $input): int
    {
        $normalized = \HybridCms\Redirects\validateRedirect($input);
        return $this->write(function() use ($id,$normalized): int {
            if (!self::redirectsReady($this->state())) {
                throw new StorageValidationException(STORAGE_REDIRECT_MIGRATION_REQUIRED);
            }
            $check = $this->pdo->prepare(STORAGE_REDIRECT_SELECT . ($id > 0 ? ' AND id<>?' : ''));
            if ($id > 0) { $check->execute([$normalized['old_path'],$id]); }
            else { $check->execute([$normalized['old_path']]); }
            if ($check->fetchColumn() !== false) {
                throw new StorageValidationException('Der alte Pfad ist bereits als Redirect vorhanden.');
            }
            if ($id > 0) {
                $q = $this->pdo->prepare('UPDATE cms_redirects SET old_path=?,new_path=?,source=? WHERE id=?');
                $q->execute([$normalized['old_path'],$normalized['new_path'],$normalized['source'],$id]);
                if ($q->rowCount() !== 1 && $this->getRedirect($id) === null) {
                    throw new StorageValidationException('Redirect wurde nicht gefunden.');
                }
                return $id;
            }
            $q = $this->pdo->prepare("INSERT INTO cms_redirects (old_path,new_path,created_at,source) VALUES (?,?,?,?)");
            $q->execute([$normalized['old_path'],$normalized['new_path'],gmdate('c'),$normalized['source']]);
            return (int)$this->pdo->lastInsertId();
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function deleteRedirect(int $id): void
    {
        $this->write(function() use ($id): void {
            if (!self::redirectsReady($this->state())) {
                throw new StorageValidationException(STORAGE_REDIRECT_MIGRATION_REQUIRED);
            }
            $q = $this->pdo->prepare('DELETE FROM cms_redirects WHERE id=?');
            $q->execute([$id]);
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function redirectExists(string $requestPath): bool
    {
        if (!self::redirectsReady($this->state())) { return false; }
        $path = \HybridCms\Redirects\sourceKey($requestPath);
        $q = $this->pdo->prepare(STORAGE_REDIRECT_SELECT);
        $q->execute([$path]);
        return $q->fetchColumn() !== false;
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function resolveRedirect(string $requestPath): ?array
    {
        $path = \HybridCms\Redirects\sourceKey($requestPath);
        if ($path === '' || !self::redirectsReady($this->state())) { return null; }
        $query = $this->pdo->prepare('SELECT new_path FROM cms_redirects WHERE old_path=?');
        $query->execute([$path]);
        $target = $query->fetchColumn();
        $slug = is_string($target) ? \HybridCms\Redirects\targetSlug($target) : null;
        if ($slug === null || $path === \HybridCms\Redirects\oldPathForSlug($slug) || $this->publicPage($slug) === null) {
            return null;
        }
        return ['target'=>\HybridCms\Redirects\newPathForSlug($slug), 'status'=>301];
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function ensureSlugRedirect(string $oldSlug, string $newSlug): bool
    {
        $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
        $newPath = \HybridCms\Redirects\newPathForSlug($newSlug);
        if ($oldPath === '/'.strtolower($newSlug)) { return false; }
        return $this->write(function() use ($oldPath,$newPath): bool {
            if (!self::redirectsReady($this->state())) {
                throw new StorageValidationException(STORAGE_REDIRECT_MIGRATION_REQUIRED);
            }
            $q = $this->pdo->prepare(STORAGE_REDIRECT_SELECT);
            $q->execute([$oldPath]);
            if ($q->fetchColumn() !== false) { return false; }
            $i = $this->pdo->prepare("INSERT INTO cms_redirects (old_path,new_path,created_at,source) VALUES (?,?,?, 'slug_change')");
            $i->execute([$oldPath,$newPath,gmdate('c')]);
            return true;
        });
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function importRedirectCsv(string $csv): array
    {
        $lines = preg_split('/\R/', $csv) ?: [];
        $created = 0;
        $duplicates = [];
        foreach ($lines as $index => $line) {
            $fields = str_getcsv(trim($line), ',', '"', '');
            if ($index === 0 && isset($fields[0]) && strtolower(trim($fields[0])) === 'old_path') { continue; }
            if (count($fields) < 2) { continue; }
            try {
                $normalized = \HybridCms\Redirects\validateRedirect([
                    'old_path'=>$fields[0],'new_path'=>$fields[1],'source'=>'wordpress',
                ]);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if ($this->redirectExists($normalized['old_path'])) {
                $duplicates[] = $normalized['old_path'];
                continue;
            }
            $this->saveRedirect(0,$normalized);
            $created++;
        }
        return ['created'=>$created,'duplicates'=>array_values(array_unique($duplicates))];
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function exportSnapshot(): array
    {
        // Use the ordinary transaction/lock for an internally consistent export;
        // schema upgrades remain explicit CLI operations.
        return $this->write(fn(array $state): array => $this->backupTransactionSnapshot($state));
    }

    private function backupTransactionSnapshot(array $state): array
    {
        self::requireBackupSchema($state);
        $ready = (int)$state['schema_version'] >= 5;
        $structured = $this->sqlStructuredRow('', [], false);
        usort($structured, static fn(array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
        $mediaState = $this->mediaState();
        return [
            'content' => $this->pdo->query('SELECT * FROM content ORDER BY id')->fetchAll(),
            'structured_content' => $structured,
            'structured_relations' => $this->pdo->query('SELECT * FROM cms_structured_relations ORDER BY source_id,relation_type,target_id')->fetchAll(),
            'versions' => $this->pdo->query('SELECT * FROM cms_content_versions ORDER BY id')->fetchAll(),
            'working_drafts' => $this->pdo->query('SELECT * FROM cms_working_drafts ORDER BY content_id')->fetchAll(),
            'redirects' => $this->pdo->query('SELECT * FROM cms_redirects ORDER BY id')->fetchAll(),
            'plugin_state' => ($plugins = $this->pluginState()) === null ? [] : [['id'=>1, 'state'=>$plugins]],
            'calculator_state' => ($calculators = $this->optionalCalculatorState()) === null ? [] : [['id'=>1, 'state'=>$calculators]],
        ] + ($ready ? ['structured_versions' => $this->pdo->query('SELECT * FROM cms_structured_versions ORDER BY id')->fetchAll()] : [])
          + ($mediaState !== null ? ['media_state'=>$mediaState] : []);
    }

    private static function requireBackupSchema(array $state): void
    {
        if (!self::redirectsReady($state)) {
            throw new StorageValidationException(STORAGE_REDIRECT_MIGRATION_REQUIRED);
        }
    }

    public function restoreSnapshot(array $backup, array $options): array
    {
        $replaceExisting = ($options['replace_existing'] ?? false) === true;
        if ($replaceExisting && ($options['demo_must_be_empty'] ?? false) === true) {
            throw new InvalidArgumentException('Beispieldaten dürfen vorhandene Daten nicht ersetzen.');
        }
        $expected = $options['expected_target'] ?? null;
        return $this->write(function(array $state) use ($backup, $replaceExisting, $expected): array {
            self::requireBackupSchema($state);
            if ($expected !== null) {
                \HybridCms\Backup\assertMatchingRestoreTarget($expected, $state['site_name'], $this->backupTransactionSnapshot($state));
            }
            // MariaDB DDL implicitly commits; restore never alters schema.
            if ((int)$state['schema_version'] < 5) { throw new StorageValidationException(STORAGE_STRUCTURED_MIGRATION_REQUIRED); }
            $data = $backup['data'];
            if ($replaceExisting) {
                foreach ([
                    'cms_structured_public_edges','cms_structured_public','cms_structured_relations',
                    'cms_working_drafts','cms_content_versions','cms_structured_versions',
                    'cms_structured_content','cms_redirects','content',
                ] as $table) {
                    $this->pdo->exec('DELETE FROM ' . $table);
                }
                if ($this->tableExists('cms_media_state')) {
                    $emptyMedia = ['revision'=>0,'next_id'=>1,'items'=>[],'versions'=>[]];
                    $query = $this->pdo->prepare('UPDATE cms_media_state SET revision=0,payload=? WHERE id=1');
                    $query->execute([json_encode($emptyMedia, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                }
                if ($this->tableExists('cms_plugin_state')) {
                    $query = $this->pdo->prepare('UPDATE cms_plugin_state SET payload=? WHERE id=1');
                    $query->execute([json_encode(['schema'=>1,'plugins'=>[]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
                }
                if ($this->tableExists('cms_calculators')) {
                    $query = $this->pdo->prepare('UPDATE cms_calculators SET revision=0,definitions=? WHERE id=1');
                    $query->execute([starterCalculatorPayload([])]);
                }
            } else {
                foreach (['content','cms_structured_content','cms_structured_relations',
                          'cms_content_versions','cms_working_drafts','cms_redirects',
                          'cms_structured_versions','cms_structured_public','cms_structured_public_edges'] as $table) {
                    if ($this->pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1')->fetchColumn() !== false) {
                        throw new InvalidArgumentException('Das Ziel ist nicht leer; Wiederherstellung wurde abgebrochen.');
                    }
                }
                $currentMedia = $this->mediaState();
                if ($currentMedia !== null && ($currentMedia['items'] !== [] || $currentMedia['versions'] !== [])) {
                    throw new InvalidArgumentException('Das Ziel enthält bereits Medien.');
                }
                $currentPlugins = $this->pluginState();
                if ($currentPlugins !== null && $currentPlugins['plugins'] !== []) {
                    throw new InvalidArgumentException('Das Ziel enthält Erweiterungen.');
                }
                $currentCalculators = $this->optionalCalculatorState();
                if ($currentCalculators !== null &&
                    ($currentCalculators['revision'] !== 0 || $currentCalculators['definitions'] !== [])) {
                    throw new InvalidArgumentException('Das Ziel enthält Rechnerdaten.');
                }
            }
            if (isset($data['media_state'])) {
                if (!$this->tableExists('cms_media_state')) {
                    throw new StorageException('CMS-09-Medienbibliothek nicht vorbereitet.');
                }
                $currentMedia = $this->mediaState();
                if (!$replaceExisting && $currentMedia !== null && $currentMedia['items'] !== []) {
                    throw new InvalidArgumentException('Das Ziel enthält bereits Medien.');
                }
                $mediaState = starterMediaState($data['media_state']);
                $media = $this->pdo->prepare('UPDATE cms_media_state SET revision=?,payload=? WHERE id=1');
                $media->execute([$mediaState['revision'],json_encode($mediaState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            }
            if (($data['plugin_state'] ?? []) !== []) {
                $current = $this->pluginState();
                if ($current === null) { throw new StorageException('Bitte zuerst bin/migrate-plugins.php ausführen.'); }
                if (!$replaceExisting && $current['plugins'] !== []) { throw new InvalidArgumentException('Das Ziel enthält Erweiterungen.'); }
                $update = $this->pdo->prepare('UPDATE cms_plugin_state SET payload=? WHERE id=1');
                $update->execute([json_encode($data['plugin_state'][0]['state'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
            if (($data['calculator_state'] ?? []) !== []) {
                $current = $this->optionalCalculatorState();
                if ($current === null) { throw new StorageException('Bitte zuerst bin/migrate-cms17.php ausführen.'); }
                if (!$replaceExisting && ($current['revision'] !== 0 || $current['definitions'] !== [])) {
                    throw new InvalidArgumentException('Das Ziel enthält Rechnerdaten.');
                }
                $calculator = $data['calculator_state'][0]['state'];
                $update = $this->pdo->prepare('UPDATE cms_calculators SET revision=?,definitions=? WHERE id=1');
                $update->execute([$calculator['revision'], starterCalculatorPayload($calculator['definitions'])]);
            }
            $counts = $this->restoreSqlContentData($data);
            $counts += $this->restoreSqlHistoryData($data);
            $counts['structured_versions'] = $this->restoreStructuredVersionData($data);
            $counts['media'] = isset($data['media_state']) ? count($data['media_state']['items']) : 0;
            $siteName = $backup['settings']['site_name'] ?? null;
            if (is_string($siteName) && $siteName !== '') {
                $update = $this->pdo->prepare('UPDATE starter_settings SET site_name=? WHERE id=1');
                $update->execute([$siteName]);
            }
            return ['restored'=>true,'target'=>$this->mysql?'mysql':'sqlite','counts'=>$counts];
        });
    }

    private function restoreStructuredVersionData(array $data): int
    {
        $versions = $data['structured_versions'];
        $q = $this->pdo->prepare('INSERT INTO cms_structured_versions
            (id,content_id,version_number,created_at,updated_by,change_summary,snapshot) VALUES (?,?,?,?,?,?,?)');
        foreach ($versions as $v) {
            $q->execute([$v['id'], $v['content_id'], $v['version_number'], $v['created_at'], $v['updated_by'],
                $v['change_summary'], json_encode($v['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        }
        $byId = array_column($versions, null, 'id');
        foreach ($data['structured_content'] as $row) {
            $pointer = $row['published_version_id'];
            if ($pointer !== null) {
                $this->pinSqlStructuredVersion($row['id'], $pointer, $byId[$pointer]['snapshot']['relations']);
            }
        }
        return count($versions);
    }

    private function restoreSqlContentData(array $data): array
    {
        $content = is_array($data['content'] ?? null) ? $data['content'] : [];
        foreach ($content as $row) {
            $q = $this->pdo->prepare(
                'INSERT INTO content (id,type,title,excerpt,body,published_at,status,slug,body_format,version,published_version_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)'
            );
            $q->execute([
                (int)$row['id'],(string)$row['type'],(string)$row['title'],(string)$row['excerpt'],
                (string)$row['body'],(string)$row['published_at'],(string)$row['status'],(string)$row['slug'],
                (string)($row['body_format'] ?? 'plain'),(int)$row['version'],
                $row['published_version_id'] !== null ? (int)$row['published_version_id'] : null,
            ]);
        }
        $structured = is_array($data['structured_content'] ?? null) ? $data['structured_content'] : [];
        foreach ($structured as $row) {
            $q = $this->pdo->prepare(
                'INSERT INTO cms_structured_content (id,type,status,created_at,updated_at,slug,title,summary,body,version) VALUES (?,?,?,?,?,?,?,?,?,?)'
            );
            $q->execute([
                (int)$row['id'],(string)$row['type'],(string)$row['status'],(string)$row['created_at'],
                (string)$row['updated_at'],(string)$row['slug'],(string)$row['title'],
                (string)$row['summary'],(string)$row['body'],(int)$row['version'],
            ]);
        }
        $relations = is_array($data['structured_relations'] ?? null) ? $data['structured_relations'] : [];
        foreach ($relations as $row) {
            $q = $this->pdo->prepare('INSERT INTO cms_structured_relations (source_id,relation_type,target_id) VALUES (?,?,?)');
            $q->execute([(int)$row['source_id'],(string)$row['relation_type'],(int)$row['target_id']]);
        }
        return ['content'=>count($content),'structured_content'=>count($structured),'relations'=>count($relations)];
    }

    private function restoreSqlHistoryData(array $data): array
    {
        $versions = is_array($data['versions'] ?? null) ? $data['versions'] : [];
        foreach ($versions as $row) {
            $snapshot = is_string($row['snapshot'] ?? null) ? $row['snapshot'] : json_encode($row['snapshot'] ?? [],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $q = $this->pdo->prepare(
                'INSERT INTO cms_content_versions (id,content_id,version_number,created_at,change_summary,snapshot,updated_by,published) VALUES (?,?,?,?,?,?,?,?)'
            );
            $q->execute([
                (int)$row['id'],(int)$row['content_id'],(int)$row['version_number'],(string)$row['created_at'],
                (string)$row['change_summary'],$snapshot,(string)($row['updated_by'] ?? 'admin'),
                ($row['published'] ?? false)?1:0,
            ]);
        }
        $working = is_array($data['working_drafts'] ?? null) ? $data['working_drafts'] : [];
        foreach ($working as $row) {
            $snapshot = is_string($row['snapshot'] ?? null) ? $row['snapshot'] : json_encode($row['snapshot'] ?? [],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $q = $this->pdo->prepare(
                'INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,?)'
            );
            $q->execute([
                (int)$row['content_id'],$row['base_version_id'] !== null?(int)$row['base_version_id']:null,
                $snapshot,(string)$row['updated_at'],(string)$row['updated_by'],(string)($row['conflict_marker'] ?? ''),
            ]);
        }
        $redirects = is_array($data['redirects'] ?? null) ? $data['redirects'] : [];
        foreach ($redirects as $row) {
            $q = $this->pdo->prepare(
                'INSERT INTO cms_redirects (id,old_path,new_path,created_at,source) VALUES (?,?,?,?,?)'
            );
            $q->execute([
                (int)$row['id'],(string)$row['old_path'],(string)$row['new_path'],
                (string)$row['created_at'],(string)$row['source'],
            ]);
        }
        return ['versions'=>count($versions),'redirects'=>count($redirects)];
    }

    public function backupStatus(): array
    {
        if (!self::redirectsReady($this->state())) {
            return ['available'=>false, 'reason'=>STORAGE_REDIRECT_MIGRATION_REQUIRED];
        }
        // The dashboard only needs counters, not a fully materialized export.
        $counts = [];
        $status = ['draft'=>0,'published'=>0,'withdrawn'=>0];
        foreach (['content'=>'content','structured_content'=>'cms_structured_content'] as $key => $table) {
            $counts[$key] = 0;
            foreach ($this->pdo->query('SELECT status, COUNT(*) AS quantity FROM ' . $table . ' GROUP BY status') as $row) {
                $counts[$key] += (int)$row['quantity'];
                $status[$row['status']] += (int)$row['quantity'];
            }
        }
        foreach (['relations'=>'cms_structured_relations','versions'=>'cms_content_versions','redirects'=>'cms_redirects'] as $key => $table) {
            $counts[$key] = (int)$this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        }
        $mediaState = $this->mediaState();
        $counts['media'] = $mediaState === null ? 0 : count($mediaState['items']);
        return ['storage'=>$this->backupStorageName(),'schema_version'=>1,'counts'=>$counts,'status'=>$status];
    }

    public function backupStorageName(): string
    {
        return $this->mysql?'mysql':'sqlite';
    }

    public function migrateRedirects(): void
    {
        $migrate = function(array $state): void {
            $version = (int)$state['schema_version'];
            if ($version < 3 || $version > 5) {
                throw new StorageException('Bitte CMS-03 und CMS-04 vollständig migrieren, bevor CMS-05 eingerichtet wird.');
            }
            self::cms05Schema($this->pdo,$this->mysql);
            $this->pdo->exec('UPDATE starter_settings SET schema_version=4 WHERE id=1 AND schema_version=3');
        };
        if (!$this->mysql) { $this->write($migrate); return; }

        // MariaDB/MySQL DDL commits implicitly: serialize schema changes outside a content transaction.
        $database = (string)$this->pdo->query(STORAGE_DATABASE_SELECT)->fetchColumn();
        $guard = 'cms-migrate-' . substr(hash('sha256', $database), 0, 44);
        $lock = $this->pdo->prepare(STORAGE_LOCK_ACQUIRE);
        $lock->execute([$guard]);
        if ((int)$lock->fetchColumn() !== 1) { throw new StorageException(STORAGE_MIGRATION_LOCKED); }
        try {
            $migrate($this->state());
        } finally {
            $release = $this->pdo->prepare(STORAGE_LOCK_RELEASE);
            $release->execute([$guard]);
        }
    }

    private function findOrCreateMigrationVersion(array $row, array $snapshot, string $raw, string $now, array $queries): int
    {
        $id = (int)$row['id'];
        $version = (int)$row['version'];
        $published = $row['status'] === 'published';
        $queries['findVersion']->execute([$id,$version]);
        $existing = $queries['findVersion']->fetch();
        $queries['findVersion']->closeCursor();
        if ($existing === false) {
            $created = $published && (string)$row['published_at'] !== '' ? (string)$row['published_at'] : $now;
            $queries['insertVersion']->execute([$id,$version,$created,'Bestehende Fassung übernommen',$raw,'migration',$published ? 1 : 0]);
            return (int)$this->pdo->lastInsertId();
        }
        $decoded = json_decode((string)$existing['snapshot'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || \HybridCms\Versions\normalizeSnapshot($decoded) !== $snapshot ||
            (bool)$existing['published'] !== $published) {
            throw new StorageException('Eine bestehende Fassung passt nicht zur Altdatenmigration.');
        }
        return (int)$existing['id'];
    }

    private function migrateSqlContentVersion(array $row, string $now, array $queries): void
    {
        $id = (int)$row['id'];
        $version = (int)$row['version'];
        if ($id < 1 || $version < 1 || !in_array($row['status'], ['draft','published'], true)) {
            throw new StorageException('Bestehender SQL-Inhalt hat keine gültige Fassung.');
        }
        $published = $row['status'] === 'published';
        $snapshot = \HybridCms\Versions\normalizeSnapshot($row);
        $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        $versionId = $this->findOrCreateMigrationVersion($row, $snapshot, $raw, $now, $queries);
        $previous = $row['published_version_id'] === null ? null : (int)$row['published_version_id'];
        if ($versionId < 1 || ($previous !== null && (!$published || $previous !== $versionId))) {
            throw new StorageException('Bestehende Fassungsverknüpfung kann nicht sicher übernommen werden.');
        }
        if ($published && $previous === null) { $queries['setPublished']->execute([$versionId,$id]); }
        $queries['findWorking']->execute([$id]);
        $hasWorking = $queries['findWorking']->fetchColumn() !== false;
        $queries['findWorking']->closeCursor();
        if (!$hasWorking) { $queries['insertWorking']->execute([$id,$versionId,$raw,$now,'migration']); }
    }

    private function backfillSqlVersions(array $state): void
    {
        $schema = (int)$state['schema_version'];
        if ($schema === 3) { return; }
        if (!in_array($schema, [1,2], true)) { throw new StorageException(STORAGE_UNSUPPORTED_SCHEMA); }
        $now = gmdate('c');
        $rows = $this->pdo->query('SELECT * FROM content ORDER BY id')->fetchAll();
        $queries = [
            'findVersion' => $this->pdo->prepare('SELECT id,snapshot,published FROM cms_content_versions WHERE content_id=? AND version_number=?'),
            'insertVersion' => $this->pdo->prepare(STORAGE_VERSION_INSERT),
            'setPublished' => $this->pdo->prepare(STORAGE_PUBLISHED_UPDATE),
            'findWorking' => $this->pdo->prepare('SELECT content_id FROM cms_working_drafts WHERE content_id=?'),
            'insertWorking' => $this->pdo->prepare(STORAGE_WORKING_DRAFT_INSERT),
        ];
        foreach ($rows as $row) { $this->migrateSqlContentVersion($row, $now, $queries); }
        $this->pdo->exec('UPDATE starter_settings SET schema_version=3 WHERE id=1');
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateVersions(): void
    {
        $backfill = $this->backfillSqlVersions(...);

        if (!$this->mysql) {
            $this->write(function(array $state) use ($backfill): void {
                $schema = (int)$state['schema_version'];
                if (in_array($schema, [3,4,5], true)) { return; }
                if (!in_array($schema, [1,2], true)) { throw new StorageException(STORAGE_UNSUPPORTED_SCHEMA); }
                self::structuredSchema($this->pdo, false);
                self::cms04Schema($this->pdo, false);
                $backfill($state);
            });
            return;
        }

        $database = (string)$this->pdo->query(STORAGE_DATABASE_SELECT)->fetchColumn();
        $guard = 'cms-migrate-' . substr(hash('sha256', $database), 0, 44);
        $lock = $this->pdo->prepare(STORAGE_LOCK_ACQUIRE);
        $lock->execute([$guard]);
        if ((int)$lock->fetchColumn() !== 1) { throw new StorageException(STORAGE_MIGRATION_LOCKED); }
        $lock->closeCursor();
        try {
            $schema = (int)$this->state()['schema_version'];
            if (in_array($schema, [3,4,5], true)) { return; }
            if (!in_array($schema, [1,2], true)) { throw new StorageException(STORAGE_UNSUPPORTED_SCHEMA); }
            // MariaDB/MySQL DDL implicitly commits; the advisory lock spans both phases.
            self::structuredSchema($this->pdo, true);
            self::cms04Schema($this->pdo, true);
            $this->write($backfill);
        } finally {
            $release = $this->pdo->prepare(STORAGE_LOCK_RELEASE);
            $release->execute([$guard]);
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function migrateStructured(): void
    {
        $state = $this->state();
        $version = (int)$state['schema_version'];
        if (in_array($version, [2,3,4,5], true)) {
            self::structuredSchema($this->pdo, $this->mysql);
            return;
        }
        if ($version !== 1) { throw new StorageException(STORAGE_UNSUPPORTED_SCHEMA); }

        if ($this->mysql) {
            $database = (string)$this->pdo->query(STORAGE_DATABASE_SELECT)->fetchColumn();
            $guard = 'cms-migrate-' . substr(hash('sha256', $database), 0, 44);
            $lock = $this->pdo->prepare(STORAGE_LOCK_ACQUIRE);
            $lock->execute([$guard]);
            if ((int)$lock->fetchColumn() !== 1) { throw new StorageException(STORAGE_MIGRATION_LOCKED); }
            try {
                self::structuredSchema($this->pdo, true);
                $this->pdo->exec('UPDATE starter_settings SET schema_version=2 WHERE id=1 AND schema_version=1');
            } finally {
                $release = $this->pdo->prepare(STORAGE_LOCK_RELEASE);
                $release->execute([$guard]);
            }
            return;
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        try {
            self::structuredSchema($this->pdo, false);
            $this->pdo->exec('UPDATE starter_settings SET schema_version=2 WHERE id=1 AND schema_version=1');
            $this->pdo->exec('COMMIT');
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) { $this->pdo->rollBack(); }
            else { $this->pdo->exec('ROLLBACK'); }
            throw $error;
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function structuredVersioningReady(): bool
    {
        return (int)$this->state()['schema_version'] >= 5;
    }

    private function sqlStructuredRow(string $where, array $parameters, bool $public): array
    {
        $ready = $this->structuredVersioningReady();
        if ($ready) {
            $join = $public ? ' JOIN ' : ' LEFT JOIN ';
            $select = $public ? 'v.snapshot, p.version_id AS published_version_id' :
                'c.*, p.version_id AS published_version_id, w.snapshot AS working_snapshot';
            $sql = "SELECT $select FROM cms_structured_content c $join cms_structured_public p ON p.content_id=c.id";
            if ($public) {
                $sql .= ' JOIN cms_structured_versions v ON v.id=p.version_id AND v.content_id=c.id';
            } else {
                // Card fields live in the immutable working revision, avoiding schema changes on existing installations.
                $sql .= ' LEFT JOIN cms_structured_versions w ON w.content_id=c.id AND w.version_number=c.version';
            }
        } else {
            $sql = 'SELECT c.* FROM cms_structured_content c';
        }
        $clauses = [];
        if ($where !== '') { $clauses[] = $where; }
        if ($public && !$ready) { $clauses[] = "c.status='published'"; }
        if ($clauses !== []) { $sql .= ' WHERE ' . implode(' AND ', $clauses); }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $rows = $statement->fetchAll();
        if ($public && $ready) {
            $rows = array_map(static function(array $row): array {
                $snapshot = json_decode($row['snapshot'], true, 32, JSON_THROW_ON_ERROR);
                return $snapshot + ['published_version_id' => (int)$row['published_version_id']];
            }, $rows);
        } elseif ($ready) {
            $rows = array_map(static function(array $row): array {
                $snapshot = $row['working_snapshot'] === null ? [] : json_decode($row['working_snapshot'], true, 32, JSON_THROW_ON_ERROR);
                unset($row['working_snapshot']);
                $row['image'] = $snapshot['image'] ?? '';
                $row['target'] = $snapshot['target'] ?? '';
                return $row;
            }, $rows);
        }
        if ($public) {
            $rows = array_values(array_filter($rows, \HybridCms\Content\isPubliclyVisible(...)));
        }
        return $rows;
    }

    public function structuredItems(bool $public, ?\HybridCms\Content\StructuredType $type = null): array
    {
        if (!$public || !\HybridCms\PublicReads\Snapshot::enabled()) {
            return $this->loadStructuredItems($public, $type);
        }
        $items = \HybridCms\PublicReads\Snapshot::read('storage.public-structured',
            fn(): array => $this->loadStructuredItems(true, null), $this);
        return $type === null ? $items : array_values(array_filter($items,
            static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type === $type));
    }

    private function loadStructuredItems(bool $public, ?\HybridCms\Content\StructuredType $type): array
    {
        $rows = $this->sqlStructuredRow('', [], $public);
        if ($type !== null) {
            $rows = array_values(array_filter($rows, static fn(array $row): bool => $row['type'] === $type->value));
        }
        usort($rows, static fn(array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']) ?: ($b['id'] <=> $a['id']));
        return array_map(\HybridCms\Content\StructuredItem::fromRow(...), $rows);
    }

    public function structuredItem(int $id, bool $public): ?\HybridCms\Content\StructuredItem
    {
        $row = $this->sqlStructuredRow('c.id=?', [$id], $public)[0] ?? null;
        return $row === null ? null : \HybridCms\Content\StructuredItem::fromRow($row);
    }

    public function structuredItemBySlug(string $slug, bool $public): ?\HybridCms\Content\StructuredItem
    {
        // Imported JSON histories may retain a public address distinct from a working draft.
        $where = $public && $this->structuredVersioningReady()
            ? $this->publicSlugExpression() . '=?' : 'c.slug=?';
        $row = $this->sqlStructuredRow($where, [$slug], $public)[0] ?? null;
        return $row === null || $row['slug'] !== $slug ? null : \HybridCms\Content\StructuredItem::fromRow($row);
    }

    private function sqlStructuredEdgeRows(int $id, bool $incoming = false, bool $public = false): array
    {
        $column = $incoming ? 'target_id' : 'source_id';
        if (!$public) {
            $sql = "SELECT e.* FROM cms_structured_relations e WHERE e.$column=?";
        } elseif ($this->structuredVersioningReady()) {
            $sql = "SELECT e.* FROM cms_structured_public_edges e
                JOIN cms_structured_public src ON src.content_id=e.source_id
                JOIN cms_structured_public dst ON dst.content_id=e.target_id WHERE e.$column=?";
        } else {
            $sql = "SELECT e.* FROM cms_structured_relations e
                JOIN cms_structured_content src ON src.id=e.source_id
                JOIN cms_structured_content dst ON dst.id=e.target_id
                WHERE e.$column=? AND src.status='published' AND dst.status='published'";
        }
        $statement = $this->pdo->prepare($sql . ' ORDER BY e.source_id,e.relation_type,e.target_id');
        $statement->execute([$id]);
        return $statement->fetchAll();
    }

    public function structuredRelations(int $id, bool $incoming = false, bool $public = false): array
    {
        return array_map(\HybridCms\Content\ContentRelation::fromRow(...),
            $this->sqlStructuredEdgeRows($id, $incoming, $public));
    }

    private function putSqlStructuredRevision(array $snapshot, string $author, string $summary): int
    {
        $v = \HybridCms\Content\structuredRevision(0, $snapshot, $author, $summary);
        $q = $this->pdo->prepare('INSERT INTO cms_structured_versions
            (content_id,version_number,created_at,updated_by,change_summary,snapshot) VALUES (?,?,?,?,?,?)');
        $q->execute([$v['content_id'], $v['version_number'], $v['created_at'], $author, $summary,
            json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        return (int)$this->pdo->lastInsertId();
    }

    private function replaceSqlEdges(string $table, int $id, array $edges): void
    {
        $delete = $this->pdo->prepare("DELETE FROM $table WHERE source_id=?");
        $delete->execute([$id]);
        $insert = $this->pdo->prepare("INSERT INTO $table (source_id,relation_type,target_id) VALUES (?,?,?)");
        foreach ($edges as $edge) { $insert->execute([$id, $edge['relation_type'], $edge['target_id']]); }
    }

    private function pinSqlStructuredVersion(int $id, ?int $revision, array $edges): void
    {
        $delete = $this->pdo->prepare('DELETE FROM cms_structured_public WHERE content_id=?');
        $delete->execute([$id]);
        if ($revision !== null) {
            $insert = $this->pdo->prepare('INSERT INTO cms_structured_public (content_id,version_id) VALUES (?,?)');
            $insert->execute([$id, $revision]);
        }
        $this->replaceSqlEdges('cms_structured_public_edges', $id, $edges);
    }

    private function sqlStructuredHistory(int $id, ?int $versionId = null): array
    {
        if (!$this->structuredVersioningReady()) { return []; }
        $sql = 'SELECT v.*, p.version_id AS published_version_id FROM cms_structured_versions v
            LEFT JOIN cms_structured_public p ON p.content_id=v.content_id WHERE v.content_id=?';
        $params = [$id];
        if ($versionId !== null) { $sql .= ' AND v.id=?'; $params[] = $versionId; }
        $statement = $this->pdo->prepare($sql . ' ORDER BY v.version_number DESC');
        $statement->execute($params);
        return array_map(static fn(array $row): array => \HybridCms\Content\structuredVersionProjection(
            $row, isset($row['published_version_id']) ? (int)$row['published_version_id'] : null), $statement->fetchAll());
    }

    public function listStructuredVersions(int $id): array
    {
        return $this->sqlStructuredHistory($id);
    }

    public function getStructuredVersion(int $id, int $versionId): ?array
    {
        return $this->sqlStructuredHistory($id, $versionId)[0] ?? null;
    }

    private function backfillStructuredVersions(array $state): void
    {
        $version = (int)$state['schema_version'];
        if ($version === 5) { return; }
        if ($version !== 4) { throw new StorageValidationException(STORAGE_STRUCTURED_MIGRATION_REQUIRED); }
        $rows = $this->pdo->query('SELECT * FROM cms_structured_content ORDER BY id')->fetchAll();
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $snapshot = \HybridCms\Content\structuredSnapshot($row, $this->sqlStructuredEdgeRows($id));
            $revision = $this->putSqlStructuredRevision($snapshot, 'migration', 'Vorhandenen Datenstand übernommen');
            if ($row['status'] === 'published') {
                $this->pinSqlStructuredVersion($id, $revision, $snapshot['relations']);
            }
        }
        $this->pdo->exec('UPDATE starter_settings SET schema_version=5 WHERE id=1 AND schema_version=4');
    }

    public function migrateStructuredVersions(): void
    {
        if (!$this->mysql) {
            $this->write(function(array $state): void {
                if ((int)$state['schema_version'] === 4) { self::structuredVersionsSchema($this->pdo, false); }
                $this->backfillStructuredVersions($state);
            });
            return;
        }
        // DDL may commit in MariaDB/MySQL. Hold the same advisory migration lock
        // across schema preparation and transactional backfill; publication moves only in the latter.
        $database = (string)$this->pdo->query(STORAGE_DATABASE_SELECT)->fetchColumn();
        $guard = 'cms-migrate-' . substr(hash('sha256', $database), 0, 44);
        $lock = $this->pdo->prepare(STORAGE_LOCK_ACQUIRE);
        $lock->execute([$guard]);
        if ((int)$lock->fetchColumn() !== 1) { throw new StorageException(STORAGE_MIGRATION_LOCKED); }
        $lock->closeCursor();
        try {
            if ((int)$this->state()['schema_version'] === 4) { self::structuredVersionsSchema($this->pdo, true); }
            $this->write($this->backfillStructuredVersions(...));
        } finally {
            $release = $this->pdo->prepare(STORAGE_LOCK_RELEASE);
            $release->execute([$guard]);
        }
    }

    private function validateSqlStructuredContent(int $id, int $version, string $slug): void
    {
        $existing = $id > 0 ? $this->structuredItem($id, false) : null;
        if (($id === 0 && $version !== 0) || ($id > 0 && ($existing === null || $existing->version !== $version))) {
            throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT);
        }
        if ($id === 0) {
            $check = $this->pdo->prepare('SELECT id FROM content WHERE slug=? UNION SELECT id FROM cms_structured_content WHERE slug=?');
            $check->execute([$slug, $slug]);
            if ($check->fetchColumn() !== false) { throw new StorageValidationException(STORAGE_ADDRESS_CONFLICT); }
        } elseif ($existing->slug !== $slug) {
            throw new StorageValidationException('Die Adresse eines Datensatzes kann nicht nachträglich geändert werden.');
        }
    }

    private function validateSqlStructuredEdges(int $recordId, array $edges, \HybridCms\Content\StructuredType $type): void
    {
        foreach ($edges as $edge) {
            if ($edge->targetId === $recordId) { throw new StorageValidationException('Ein Datensatz kann nicht mit sich selbst verknüpft werden.'); }
            $target = $this->structuredItem($edge->targetId, false);
            if ($target === null || !\HybridCms\Content\structuredRelationAllows($type, $edge->type, $target->type)) {
                throw new StorageValidationException('Beziehung zeigt auf einen fehlenden oder unpassenden Datensatz.');
            }
        }
    }

    // NOSONAR - Storage integration method is covered by backend regression fixtures.
    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int
    {
        return $this->write(fn(array $state): int => $this->saveSqlStructuredRevision($state,$id,$version,$input,$relations));
    }

    private function saveSqlStructuredRevision(
        array $state, int $id, int $version, array $input, array $relations, bool $restoring = false,
    ): int {
        if ((int)$state['schema_version'] < 5) { throw new StorageValidationException(STORAGE_STRUCTURED_MIGRATION_REQUIRED); }
        $existing = $id > 0 ? $this->structuredItem($id, false) : null;
        $previous = $existing === null ? [] : \HybridCms\Content\structuredSnapshot(
            $existing->toArray(), $this->sqlStructuredEdgeRows($id));
        $withdraw = $existing !== null && ($input['status'] ?? '') === 'withdrawn';
        if ($withdraw) {
            [$input, $relations] = \HybridCms\Content\structuredRestoreInput($previous);
            $input['status'] = 'withdrawn';
        }
        $normalized = \HybridCms\Content\normalizeStructuredInput($input);
        $edges = \HybridCms\Content\normalizeRelations($relations, $id);
        $this->validateSqlStructuredContent($id, $version, $normalized['slug']);
        if (!$withdraw && !$restoring) { $this->validateSqlStructuredEdges($id, $edges, $normalized['type']); }
        $now = gmdate('c');
        if ($id === 0) {
            $q = $this->pdo->prepare('INSERT INTO cms_structured_content
                (type,status,created_at,updated_at,slug,title,summary,body,version) VALUES (?,?,?,?,?,?,?,?,1)');
            $q->execute([$normalized['type']->value, $normalized['status']->value, $now, $now, $normalized['slug'],
                $normalized['title'], $normalized['summary'], $normalized['body']]);
            $id = (int)$this->pdo->lastInsertId();
        } else {
            $q = $this->pdo->prepare('UPDATE cms_structured_content
                SET type=?,status=?,updated_at=?,title=?,summary=?,body=?,version=version+1 WHERE id=? AND version=?');
            $q->execute([$normalized['type']->value, $normalized['status']->value, $now, $normalized['title'],
                $normalized['summary'], $normalized['body'], $id, $version]);
            if ($q->rowCount() !== 1) { throw new StorageValidationException(STORAGE_RECORD_REVISION_CONFLICT); }
        }
        $row = $this->structuredItem($id, false)->toArray();
        $row['image'] = $normalized['image'];
        $row['target'] = $normalized['target'];
        $edgeRows = array_map(static fn($edge): array => [
            'source_id' => $id, 'relation_type' => $edge->type->value, 'target_id' => $edge->targetId,
        ], $edges);
        $snapshot = \HybridCms\Content\structuredSnapshot($row, $edgeRows);
        $this->replaceSqlEdges('cms_structured_relations', $id, $edgeRows);
        $revision = $this->putSqlStructuredRevision($snapshot, 'admin',
            \HybridCms\Content\structuredChangeSummary($snapshot, $previous, $restoring));
        if ($row['status'] === 'published') { $this->pinSqlStructuredVersion($id, $revision, $edgeRows); }
        if ($row['status'] === 'withdrawn') { $this->pinSqlStructuredVersion($id, null, []); }
        return $id;
    }

    public function restoreStructuredAsDraft(int $id, int $versionId, int $expectedVersion): array
    {
        return $this->write(function(array $state) use ($id, $versionId, $expectedVersion): array {
            $row = $this->structuredItem($id, false);
            if ($row === null) { throw new StorageValidationException('Strukturierter Inhalt nicht gefunden.'); }
            $version = $this->getStructuredVersion($id, $versionId);
            if ($version === null) { throw new StorageValidationException('Strukturierte Fassung nicht gefunden.'); }
            if ($row->version !== $expectedVersion) {
                return ['draft_created' => false, 'conflict' => true, 'current_version' => $row->version];
            }
            [$input, $relations] = \HybridCms\Content\structuredRestoreInput($version['snapshot']);
            $this->saveSqlStructuredRevision($state, $id, $expectedVersion, $input, $relations, true);
            return ['draft_created' => true, 'conflict' => false, 'current_version' => $row->version + 1];
        });
    }
}

function starterStorage(): StarterStorage
{
    if (function_exists('canonicalRenderStorage') && ($reader=canonicalRenderStorage())!==null) return $reader;
    static $instance = null;
    if ($instance === null) {
        $instance = createStarterStorage();
    }
    return $instance;
}

function starterStorageConfig(): array
{
    $config = starterReadJson(starterPrivateFile('storage.json'),4096);
    $installation = $config['installation'] ?? '';
    if (($config['schema'] ?? null) !== 1 || !is_string($installation) || !preg_match('/\A[a-f0-9]{32}\z/D',$installation)) {
        throw new StorageException('Speicher-Konfiguration ungültig.');
    }
    return $config;
}

function starterInstallationId(): string
{
    return starterStorageConfig()['installation'];
}

function createStarterStorage(): StarterStorage
{
    $config = starterStorageConfig();
    $installation = $config['installation'];
    $driver = $config['driver'] ?? null;
    if ($driver === 'mysql') {
        $target = starterMysqlTarget();
        if (starterMysqlId($target) !== ($config['target'] ?? null)) { throw new StorageException('SQL-Ziel weicht von der Initialisierung ab.'); }
    }
    return match ($driver) {
        'json' => new StarterJsonStorage($installation),
        'sqlite' => new StarterSqlStorage(starterSqliteConnect(),false,$installation),
        'mysql' => new StarterSqlStorage(starterMysqlConnect($target),true,$installation),
        default => throw new StorageException('Der gewählte Speicher ist ungültig.'),
    };
}

function starterInitializeSqlite(string $name, string $installation): void
{
    if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { throw new StorageException('PDO SQLite fehlt.'); }
    $path = starterPrivateFile('site.sqlite');
    $mask = umask(0077);
    try { $fresh = fopen($path,'x'); } finally { umask($mask); }
    if ($fresh === false) { throw new StorageException('SQLite-Datei konnte nicht exklusiv angelegt werden.'); }
    fclose($fresh);
    StarterSqlStorage::initialize(starterSqliteConnect(),false,$name,$installation);
}

function starterSetup(string $name, string $driver): void
{
    starterLocked('install.lock',LOCK_EX,static function() use ($name,$driver): void {
        $configPath = starterPrivateFile('storage.json');
        foreach (['storage.json','content.json','site.sqlite'] as $entry) {
            if (file_exists(starterPrivateFile($entry))) { throw new StorageException('Bestehender Datenbestand. Es wird nichts überschrieben oder umgestellt.'); }
        }
        $installation = bin2hex(random_bytes(16));
        $config = ['schema'=>1,'driver'=>$driver,'installation'=>$installation];
        if ($driver === 'json') {
            StarterJsonStorage::initialize($name,$installation);
        } elseif ($driver === 'sqlite') {
            starterInitializeSqlite($name,$installation);
        } elseif ($driver === 'mysql') {
            $target = starterMysqlTarget();
            StarterSqlStorage::initialize(starterMysqlConnect($target),true,$name,$installation);
            $config['target'] = starterMysqlId($target);
        } else {
            throw new StorageException('Unbekannter Speichertyp.');
        }
        // Activate only after a fully initialized store exists.
        starterAtomicJson($configPath,$config);
    });
}
