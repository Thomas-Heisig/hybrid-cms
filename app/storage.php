<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/visibility.php';
require_once __DIR__ . '/content-model.php';
require_once __DIR__ . '/diff.php';
require_once __DIR__ . '/versions.php';
require_once __DIR__ . '/redirects.php';

/** One immutable storage selection per exported website. No silent fallback. */
function starter_private(): string
{
    $root = realpath(dirname(__DIR__));
    if ($root === false) {
        throw new RuntimeException('Das private Datenverzeichnis fehlt oder ist ein symbolischer Link.');
    }
    $path = $root . DIRECTORY_SEPARATOR . 'var';
    $realPath = realpath($path);
    if ($realPath === false || is_link($path) || $realPath !== $path) {
        throw new RuntimeException('Das private Datenverzeichnis fehlt oder ist ein symbolischer Link.');
    }
    return $realPath;
}

function starter_private_file(string $name): string
{
    $path = starter_private() . '/' . $name;
    if (is_link($path)) { throw new RuntimeException('Eine private Datei ist ein symbolischer Link.'); }
    return $path;
}

/** All callers raise exceptions rather than continuing with a partial write. */
function starter_atomic_json(string $path, array $value): void
{
    $bytes = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    if (strlen($bytes) > 16 * 1024 * 1024) { throw new RuntimeException('Das JSON-Speicherlimit wurde erreicht.'); }
    $temporary = dirname($path) . '/.save-' . bin2hex(random_bytes(12));
    $mask = umask(0077);
    try { $file = fopen($temporary, 'xb'); } finally { umask($mask); }
    if ($file === false) { throw new RuntimeException('Private Zwischenablage nicht beschreibbar.'); }
    try {
        $offset = 0;
        while ($offset < strlen($bytes)) {
            $written = fwrite($file, substr($bytes,$offset,65536));
            if (!$written) { throw new RuntimeException('Private Datei nicht vollständig gespeichert.'); }
            $offset += $written;
        }
        if (!fflush($file) || !fsync($file)) { throw new RuntimeException('Private Datei nicht synchronisiert.'); }
        fclose($file);
        $file = null;
        if (!rename($temporary,$path)) { throw new RuntimeException('Ersetzen der privaten Datei fehlgeschlagen.'); }
    } finally {
        if (is_resource($file)) { fclose($file); }
        if (is_file($temporary)) { unlink($temporary); }
    }
}

function starter_read_json(string $path, int $max = 16 * 1024 * 1024): array
{
    if (!is_file($path)) { throw new RuntimeException('Private Datei fehlt.'); }
    $raw = file_get_contents($path,false,null,0,$max+1);
    if ($raw === false || strlen($raw) > $max) { throw new RuntimeException('Private Datei nicht lesbar oder zu groß.'); }
    $decoded = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) { throw new RuntimeException('Private Datei ist ungültig.'); }
    return $decoded;
}

function starter_locked(string $name, int $kind, callable $work): mixed
{
    $path = starter_private_file($name);
    $old = umask(0077);
    try { $lock = fopen($path,'c+b'); } finally { umask($old); }
    if ($lock === false) { throw new RuntimeException('Private Sperrdatei nicht verfügbar.'); }
    try {
        if (!flock($lock,$kind)) { throw new RuntimeException('Private Sperre nicht verfügbar.'); }
        return $work();
    } finally {
        fclose($lock);
    }
}

function starter_mysql_target(): array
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
        !is_string($name) || !preg_match('/\A[a-zA-Z0-9_]{1,64}\z/D',$name) ||
        !is_string($user) || !preg_match('/\A[a-zA-Z0-9_.-]{1,64}\z/D',$user) ||
        !is_string($password) || $password === '') {
        throw new RuntimeException('MySQL/MariaDB-Zugang in der Serverumgebung unvollständig.');
    }
    $caPath = is_string($ca) && $ca !== '' ? realpath($ca) : false;
    $public = realpath(dirname(__DIR__) . '/public');
    if ((!$local || (is_string($ca) && $ca !== '')) &&
        ($caPath === false || !is_readable($caPath) || !is_file($caPath) ||
         $public === false || str_starts_with($caPath,$public . '/'))) {
        throw new RuntimeException('Für entfernte MySQL/MariaDB-Server ist ein vertrauenswürdiges CA-Zertifikat außerhalb von public nötig.');
    }
    return [
        'host'=>$host,'port'=>(int)$port,'name'=>$name,'user'=>$user,'password'=>$password,
        'ca'=>$caPath ?: null,
    ];
}

function starter_mysql_id(array $target): string
{
    // Do not store the database password in the web project.
    return hash('sha256',json_encode([$target['host'],$target['port'],$target['name'],$target['user'],$target['ca'] !== null],JSON_THROW_ON_ERROR));
}

function starter_mysql_connect(array $target): PDO
{
    if (!in_array('mysql',PDO::getAvailableDrivers(),true)) {
        throw new RuntimeException('PDO MySQL fehlt.');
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
        if (!is_array($ssl) || $ssl[1] === '') { throw new RuntimeException('Datenbankverbindung nicht über TLS abgesichert.'); }
    }
    return $pdo;
}

function starter_sqlite_connect(): PDO
{
    if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { throw new RuntimeException('PDO SQLite fehlt.'); }
    $path = starter_private_file('site.sqlite');
    if (!is_file($path)) { throw new RuntimeException('Die konfigurierte SQLite-Datei fehlt.'); }
    $db = new PDO('sqlite:' . $path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA busy_timeout = 5000');
    return $db;
}

interface StarterStorage
{
    public function name(): string;
    public function passwordVersion(): string;
    public function setPassword(string $hash): void;
    /** Return result and credential version from the same atomic state change. */
    public function attemptLogin(string $password): array;
    public function contents(bool $public): array;
    public function publicPage(string $slug): ?array;
    /** Public-only metadata; callers can request one extra row for pagination. */
    public function publicContentWindow(int $after, int $limit, ?string $type): array;
    public function publicContentSummary(int $id): ?array;
    public function editorPage(int $id): ?array;
    public function save(int $id, int $version, array $input): int;
    public function migrateStructured(): void;
    /** @return list<\HybridCms\Content\StructuredItem> */
    public function structuredItems(bool $public, ?\HybridCms\Content\StructuredType $type = null): array;
    public function structuredItem(int $id, bool $public): ?\HybridCms\Content\StructuredItem;
    public function structuredItemBySlug(string $slug, bool $public): ?\HybridCms\Content\StructuredItem;
    /** @return list<\HybridCms\Content\ContentRelation> */
    public function structuredRelations(int $id, bool $incoming = false): array;
    /** @param array<string, mixed> $input
     *  @param array<string, mixed> $relations Relation type => target ID list
     */
    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int;
    public function migrateVersions(): void;
    /** @return list<array<string,mixed>> */
    public function listVersions(int $contentId): array;
    public function getVersion(int $contentId, int $versionId): ?array;
    public function restoreAsDraft(int $contentId, int $versionId, string $userId): array;
    /** @return list<array<string,mixed>> */
    public function listRedirects(): array;
    public function getRedirect(int $id): ?array;
    public function saveRedirect(int $id, array $input): int;
    public function deleteRedirect(int $id): void;
    public function resolveRedirect(string $requestPath): ?array;
    public function redirectExists(string $requestPath): bool;
    public function ensureSlugRedirect(string $oldSlug, string $newSlug): bool;
    /** @return array{created:int,duplicates:list<string>} */
    public function importRedirectCsv(string $csv): array;
    public function migrateRedirects(): void;
    public function exportSnapshot(array $options): array;
    public function restoreSnapshot(array $backup, array $options): array;
    public function backupStatus(): array;
    public function backupStorageName(): string;
}

function starter_assert_public_window(int $after, int $limit, ?string $type): void
{
    if ($after < 0 || $limit < 1 || $limit > 51
        || ($type !== null && !in_array($type, ['page', 'post', 'project'], true))) {
        throw new InvalidArgumentException('Ungültiges öffentliches Inhaltsfenster.');
    }
}

function starter_credential_version(string $hash): string
{
    return $hash === '' ? '' : hash('sha256',$hash);
}

function starter_login_transition(string $password, string $hash, int $failures, int $locked, int $time): array
{
    if ($locked > $time) { return ['limited','',$failures,$locked]; }
    if ($hash === '') { return ['unconfigured','',$failures,$locked]; }
    if (strlen($password) <= 72 && !str_contains($password,"\0") && password_verify($password,$hash)) {
        return ['accepted',starter_credential_version($hash),0,0];
    }
    $failures = $locked > 0 ? 1 : $failures + 1;
    return ['denied','',$failures,$failures >= 5 ? $time + 900 : 0];
}

function starter_record(array $input, int $id, int $version, string $published): array
{
    return [
        'id'=>$id,'version'=>$version,'title'=>$input['title'],'slug'=>$input['slug'],
        'excerpt'=>$input['excerpt'],'body'=>$input['body'],'type'=>$input['type'],'status'=>$input['status'],
        'published_at'=>($published === '' && $input['status'] === 'published') ? gmdate('c') : $published,
        'body_format'=>($input['body_format'] ?? 'plain') === 'structured' ? 'structured' : 'plain',
        'published_version_id'=>null,
    ];
}

final class StarterJsonStorage implements StarterStorage
{
    public function __construct(private string $installation) {}

    public static function initialize(string $name, string $installation): void
    {
        starter_locked('content.lock',LOCK_EX,static function() use ($name,$installation): void {
            $path = starter_private_file('content.json');
            if (file_exists($path)) { throw new RuntimeException('JSON-Datenbestand existiert bereits.'); }
            starter_atomic_json($path,[
                'schema'=>1,'installation'=>$installation,'name'=>$name,'password_hash'=>'','failures'=>0,'locked_until'=>0,
                'next_id'=>1,'content'=>[],'structured_content'=>[],'structured_relations'=>[],'next_structured_id'=>1,
                'cms_versions'=>[],'cms_working_drafts'=>[],'next_version_id'=>1,
                'cms_redirects'=>[],'next_redirect_id'=>1,
            ]);
        });
    }

    private function access(bool $write, callable $work): mixed
    {
        return starter_locked('content.lock',$write ? LOCK_EX : LOCK_SH,function() use ($write,$work) {
            $path = starter_private_file('content.json');
            $state = starter_read_json($path);
            if (($state['schema'] ?? null) !== 1 || ($state['installation'] ?? null) !== $this->installation || !is_string($state['name'] ?? null) ||
                !is_string($state['password_hash'] ?? null) || !is_int($state['failures'] ?? null) || $state['failures'] < 0 ||
                !is_int($state['locked_until'] ?? null) || $state['locked_until'] < 0 ||
                !is_int($state['next_id'] ?? null) || $state['next_id'] < 1 ||
                !is_array($state['content'] ?? null) || !array_is_list($state['content'])) {
                throw new RuntimeException('JSON-Inhaltsbestand ist beschädigt.');
            }
            $state['cms_versions'] ??= [];
            $state['cms_working_drafts'] ??= [];
            $state['next_version_id'] ??= 1;
            $state['cms_redirects'] ??= [];
            $state['next_redirect_id'] ??= 1;
            $before = $write ? $state : null;
            $result = $work($state);
            if ($write && $state !== $before) { starter_atomic_json($path,$state); }
            return $result;
        });
    }

    public function name(): string { return $this->access(false,static fn(array $s) => $s['name']); }
    public function passwordVersion(): string { return $this->access(false,static fn(array $s) => starter_credential_version($s['password_hash'])); }
    public function setPassword(string $hash): void
    {
        $this->access(true,static function(array &$s) use ($hash): void {
            $s['password_hash']=$hash;
            $s['failures']=0;
            $s['locked_until']=0;
        });
    }

    public function attemptLogin(string $password): array
    {
        return $this->access(true,static function(array &$s) use ($password) {
            [$result,$version,$s['failures'],$s['locked_until']] = starter_login_transition($password,$s['password_hash'],$s['failures'],$s['locked_until'],time());
            return [$result,$version];
        });
    }

    public function contents(bool $public): array
    {
        return $this->access(false,static function(array $s) use ($public): array {
            $rows = $public ? array_values(array_filter(
                $s['content'],
                static fn(array $row): bool => (int)($row['published_version_id'] ?? 0) > 0,
            )) : $s['content'];
            if ($public) {
                $versions = array_column($s['cms_versions'] ?? [], null, 'id');
                $rows = array_map(static function(array $row) use ($versions): array {
                    $version = $versions[(int)$row['published_version_id']] ?? null;
                    $snapshot = $version !== null ? \HybridCms\Versions\decodeSnapshot($version) : [];
                    return array_merge($row, $snapshot, ['status'=>'published']);
                }, $rows);
            }
            usort($rows,$public
                ? static fn(array $a,array $b) => strcmp($b['published_at'],$a['published_at']) ?: ($b['id'] <=> $a['id'])
                : static fn(array $a,array $b) => $b['id'] <=> $a['id']);
            $keys = array_flip($public ? ['slug','title','excerpt'] : ['id','title','status']);
            return array_map(static fn(array $row) => array_intersect_key($row,$keys),array_slice($rows,0,50));
        });
    }

    public function publicPage(string $slug): ?array
    {
        return $this->access(false,static function(array $s) use ($slug): ?array {
            foreach ($s['content'] as $row) {
                $publishedId = (int)($row['published_version_id'] ?? 0);
                if ($row['slug'] === $slug && $publishedId > 0) {
                    $snapshot = null;
                    foreach ($s['cms_versions'] ?? [] as $version) {
                        if ((int)$version['id'] === $publishedId && (int)$version['content_id'] === (int)$row['id']) {
                            $snapshot = \HybridCms\Versions\decodeSnapshot($version);
                            break;
                        }
                    }
                    if ($snapshot === null) { continue; }
                    $public = array_merge($row, $snapshot, ['status'=>'published','published_version_id'=>$publishedId]);
                    return array_intersect_key($public,array_flip([
                        'id','type','title','excerpt','body','body_format','published_at','slug','status',
                    ]));
                }
            }
            return null;
        });
    }

    public function publicContentWindow(int $after, int $limit, ?string $type): array
    {
        starter_assert_public_window($after, $limit, $type);
        return $this->access(false, static function(array $s) use ($after, $limit, $type): array {
            // The backend already reads a capped JSON document. Retain at
            // most $limit summaries even if the source is not ID-ordered.
            $window = [];
            $keys = array_flip(['id', 'slug', 'type', 'title', 'excerpt']);
            foreach ($s['content'] as $row) {
                $publishedId = (int)($row['published_version_id'] ?? 0);
                if ($publishedId <= 0 || $row['id'] <= $after) { continue; }
                $snapshot = null;
                foreach ($s['cms_versions'] ?? [] as $version) {
                    if ((int)$version['id'] === $publishedId && (int)$version['content_id'] === (int)$row['id']) {
                        $snapshot = \HybridCms\Versions\decodeSnapshot($version);
                        break;
                    }
                }
                if ($snapshot === null) { continue; }
                $public = array_merge($row, $snapshot, ['status'=>'published']);
                if ($type !== null && $public['type'] !== $type) {
                    continue;
                }
                $id = $row['id'];
                if (count($window) === $limit) {
                    $max = max(array_keys($window));
                    if ($id >= $max) { continue; }
                    unset($window[$max]);
                }
                $window[$id] = array_intersect_key($public, $keys);
            }
            ksort($window, SORT_NUMERIC);
            return array_values($window);
        });
    }

    public function publicContentSummary(int $id): ?array
    {
        return $this->access(false, static function(array $s) use ($id): ?array {
            foreach ($s['content'] as $row) {
                $publishedId = (int)($row['published_version_id'] ?? 0);
                if ($row['id'] === $id && $publishedId > 0) {
                    foreach ($s['cms_versions'] ?? [] as $version) {
                        if ((int)$version['id'] === $publishedId && (int)$version['content_id'] === $id) {
                            $snapshot = \HybridCms\Versions\decodeSnapshot($version);
                            $public = array_merge($row, $snapshot, ['status'=>'published']);
                            return array_intersect_key($public, array_flip(['id', 'slug', 'type', 'title', 'excerpt']));
                        }
                    }
                }
            }
            return null;
        });
    }

    public function editorPage(int $id): ?array
    {
        return $this->access(false,static function(array $s) use ($id): ?array {
            foreach ($s['content'] as $row) { if ($row['id'] === $id) { return $row; } }
            return null;
        });
    }

    public function save(int $id, int $version, array $input): int
    {
        return $this->access(true,static function(array &$s) use ($id,$version,$input): int {
            if ($id === 0) {
                foreach ($s['content'] as $row) {
                    if ($row['slug'] === $input['slug']) { throw new InvalidArgumentException('Die Adresse ist bereits vergeben.'); }
                }
                $new = $s['next_id']++;
                $s['content'][] = starter_record($input,$new,1,'');
                $rowIndex = count($s['content']) - 1;
                $publishedId = 0;
                $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
                $versionId = (int)$s['next_version_id']++;
                $s['cms_versions'][] = [
                    'id'=>$versionId,'content_id'=>$new,'version_number'=>1,'created_at'=>gmdate('c'),
                    'change_summary'=>'Erste Fassung angelegt','snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                    'updated_by'=>'admin','published'=>$input['status']==='published',
                ];
                if ($input['status'] === 'published') {
                    $publishedId = $versionId;
                    $s['content'][$rowIndex]['published_at'] = gmdate('c');
                }
                $s['content'][$rowIndex]['published_version_id'] = $publishedId > 0 ? $publishedId : null;
                $s['cms_working_drafts'][$new] = [
                    'content_id'=>$new,'base_version_id'=>$versionId,'snapshot'=>$snapshot,'updated_at'=>gmdate('c'),'updated_by'=>'admin','conflict_marker'=>'',
                ];
                return $new;
            }
            foreach ($s['content'] as &$row) {
                if ($row['id'] !== $id) { continue; }
                if ($row['version'] !== $version) { break; }
                foreach ($s['content'] as $other) {
                    if ((int)$other['id'] !== $id && (string)$other['slug'] === (string)$input['slug']) {
                        throw new InvalidArgumentException('Die neue Adresse ist bereits von einem anderen Inhalt belegt.');
                    }
                }
                $before = $row;
                $oldSlug = (string)$row['slug'];
                $summary = \HybridCms\Diff\changeSummary($before,$input);
                $record = starter_record($input,$id,$version+1,$row['published_at']);
                $record['published_version_id'] = $row['published_version_id'] ?? null;
                $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
                $versionId = (int)$s['next_version_id']++;
                $newPublished = $input['status'] === 'published';
                $s['cms_versions'][] = [
                    'id'=>$versionId,'content_id'=>$id,'version_number'=>$version+1,'created_at'=>gmdate('c'),
                    'change_summary'=>$summary,'snapshot'=>json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
                    'updated_by'=>'admin','published'=>$newPublished,
                ];
                if ($newPublished) {
                    $record['published_version_id'] = $versionId;
                    if (($row['published_at'] ?? '') === '') { $record['published_at'] = gmdate('c'); }
                } elseif (($before['status'] ?? '') === 'published') {
                    $record['published_version_id'] = null;
                    $record['published_at'] = '';
                }
                $row = $record;
                if ($oldSlug !== (string)$input['slug']) {
                    $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
                    $newPath = \HybridCms\Redirects\newPathForSlug((string)$input['slug']);
                    $existingOld = false;
                    foreach ($s['cms_redirects'] as $redirect) {
                        if ((string)$redirect['old_path'] === $oldPath) { $existingOld = true; break; }
                    }
                    if (!$existingOld) {
                        $redirectId = (int)$s['next_redirect_id']++;
                        $s['cms_redirects'][] = [
                            'id'=>$redirectId,'old_path'=>$oldPath,'new_path'=>$newPath,
                            'created_at'=>gmdate('c'),'source'=>'slug_change',
                        ];
                    }
                }
                $s['cms_working_drafts'][$id] = [
                    'content_id'=>$id,'base_version_id'=>$versionId,'snapshot'=>$snapshot,'updated_at'=>gmdate('c'),'updated_by'=>'admin','conflict_marker'=>'',
                ];
                return $id;
            }
            throw new InvalidArgumentException('Inhalt oder Fassung geändert. Bitte neu öffnen.');
        });
    }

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

    public function getVersion(int $contentId, int $versionId): ?array
    {
        foreach ($this->listVersions($contentId) as $version) {
            if ((int)$version['id'] === $versionId) { return $version; }
        }
        return null;
    }

    public function restoreAsDraft(int $contentId, int $versionId, string $userId): array
    {
        return $this->access(true, static function(array &$s) use ($contentId,$versionId,$userId): array {
            $target = null;
            foreach ($s['cms_versions'] ?? [] as $version) {
                if ((int)$version['content_id'] === $contentId && (int)$version['id'] === $versionId) {
                    $target = $version;
                    break;
                }
            }
            if ($target === null) { throw new InvalidArgumentException('Die gewünschte Fassung existiert nicht.'); }
            $latestDraft = null;
            foreach ($s['cms_versions'] ?? [] as $version) {
                if ((int)$version['content_id'] === $contentId &&
                    ($latestDraft === null || (int)$version['version_number'] > (int)$latestDraft['version_number'])) {
                    $latestDraft = $version;
                }
            }
            $working = $s['cms_working_drafts'][$contentId] ?? null;
            $targetSnapshot = \HybridCms\Versions\decodeSnapshot($target);
            $conflict = false;
            if (is_array($working)) {
                $baseId = (int)($working['base_version_id'] ?? 0);
                $base = null;
                foreach ($s['cms_versions'] ?? [] as $version) {
                    if ((int)$version['id'] === $baseId) { $base = $version; break; }
                }
                $baseSnapshot = $base !== null ? \HybridCms\Versions\decodeSnapshot($base) : [];
                $currentSnapshot = \HybridCms\Versions\normalizeSnapshot(is_array($working['snapshot'] ?? null) ? $working['snapshot'] : []);
                $conflict = $base !== null && $currentSnapshot !== $baseSnapshot;
            }
            $result = [
                'conflict'=>$conflict,
                'base_version_id'=>$versionId,
                'latest_draft_id'=>$latestDraft !== null ? (int)$latestDraft['id'] : null,
            ];
            if ($conflict) {
                $s['cms_working_drafts'][$contentId]['conflict_marker'] = 'Zwischenzeitliche Bearbeitung erkannt';
                return $result;
            }
            foreach ($s['content'] as &$row) {
                if ((int)$row['id'] !== $contentId) { continue; }
                $restored = $targetSnapshot;
                $restored['status'] = 'draft';
                $row = array_merge($row,$restored,[
                    'status'=>'draft',
                    'version'=>(int)$row['version']+1,
                ]);
                break;
            }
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

    public function listRedirects(): array
    {
        return $this->access(false, static function(array $s): array {
            $rows = array_values($s['cms_redirects'] ?? []);
            usort($rows, static fn(array $a,array $b): int => strcmp((string)$b['created_at'], (string)$a['created_at']));
            return $rows;
        });
    }

    public function getRedirect(int $id): ?array
    {
        return $this->access(false, static function(array $s) use ($id): ?array {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((int)$row['id'] === $id) { return $row; }
            }
            return null;
        });
    }

    public function saveRedirect(int $id, array $input): int
    {
        $normalized = \HybridCms\Redirects\validateRedirect($input);
        return $this->access(true, static function(array &$s) use ($id,$normalized): int {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((int)$row['id'] !== $id && (string)$row['old_path'] === $normalized['old_path']) {
                    throw new InvalidArgumentException('Der alte Pfad ist bereits als Redirect vorhanden.');
                }
            }
            if ($id > 0) {
                foreach ($s['cms_redirects'] as $index => $row) {
                    if ((int)$row['id'] === $id) {
                        $s['cms_redirects'][$index] = array_merge($row,$normalized);
                        return $id;
                    }
                }
                throw new InvalidArgumentException('Redirect wurde nicht gefunden.');
            }
            $newId = (int)$s['next_redirect_id']++;
            $s['cms_redirects'][] = array_merge($normalized,['id'=>$newId,'created_at'=>gmdate('c')]);
            return $newId;
        });
    }

    public function deleteRedirect(int $id): void
    {
        $this->access(true, static function(array &$s) use ($id): void {
            $s['cms_redirects'] = array_values(array_filter(
                $s['cms_redirects'] ?? [],
                static fn(array $row): bool => (int)$row['id'] !== $id,
            ));
        });
    }

    public function redirectExists(string $requestPath): bool
    {
        $path = \HybridCms\Redirects\normalizePath($requestPath);
        return $this->access(false, static function(array $s) use ($path): bool {
            foreach ($s['cms_redirects'] ?? [] as $row) {
                if ((string)$row['old_path'] === $path) { return true; }
            }
            return false;
        });
    }

    public function resolveRedirect(string $requestPath): ?array
    {
        $path = \HybridCms\Redirects\normalizePath($requestPath);
        return $this->access(false, static function(array $s) use ($path): ?array {
            $visited = [];
            $current = $path;
            $redirect = null;
            for ($hop = 0; $hop < 2; $hop++) {
                if (isset($visited[$current])) { return null; }
                $visited[$current] = true;
                $redirect = null;
                foreach ($s['cms_redirects'] ?? [] as $row) {
                    if ((string)$row['old_path'] === $current) { $redirect = $row; break; }
                }
                if ($redirect === null) { return null; }
                $target = \HybridCms\Redirects\normalizePath((string)$redirect['new_path']);
                $isChain = false;
                foreach ($s['cms_redirects'] ?? [] as $row) {
                    if ((string)$row['old_path'] === $target) { $isChain = true; break; }
                }
                if ($isChain) { return null; }
                $slug = \HybridCms\Redirects\targetSlug($target);
                if ($slug === null) { return null; }
                foreach ($s['content'] as $row) {
                    if ((string)$row['slug'] !== $slug) { continue; }
                    $publishedId = (int)($row['published_version_id'] ?? 0);
                    $public = null;
                    if ($publishedId > 0) {
                        foreach ($s['cms_versions'] ?? [] as $version) {
                            if ((int)$version['id'] === $publishedId && (int)$version['content_id'] === (int)$row['id']) {
                                $public = array_merge($row,\HybridCms\Versions\decodeSnapshot($version),['status'=>'published']);
                                break;
                            }
                        }
                    } elseif (($row['status'] ?? '') === 'published') {
                        $public = $row;
                    }
                    if ($public !== null && \HybridCms\Content\isPubliclyVisible($public)) {
                        return ['target'=>$target,'status'=>301];
                    }
                    return null;
                }
                return null;
            }
            return null;
        });
    }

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

    public function importRedirectCsv(string $csv): array
    {
        $rows = preg_split('/\R/', $csv) ?: [];
        $created = 0;
        $duplicates = [];
        foreach ($rows as $index => $line) {
            $fields = str_getcsv(trim($line));
            if ($index === 0 && isset($fields[0]) && strtolower(trim($fields[0])) === 'old_path') { continue; }
            if (count($fields) < 2) { continue; }
            try {
                $normalized = \HybridCms\Redirects\validateRedirect([
                    'old_path'=>$fields[0],'new_path'=>$fields[1],'source'=>'wordpress',
                ]);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $exists = false;
            foreach ($this->listRedirects() as $row) {
                if ((string)$row['old_path'] === $normalized['old_path']) {
                    $exists = true;
                    $duplicates[] = $normalized['old_path'];
                    break;
                }
            }
            if (!$exists) {
                $this->saveRedirect(0,$normalized);
                $created++;
            }
        }
        return ['created'=>$created,'duplicates'=>array_values(array_unique($duplicates))];
    }

    public function exportSnapshot(array $options): array
    {
        return $this->access(false, static function(array $s) use ($options): array {
            $content = [];
            if (($options['contents'] ?? true)) {
                foreach ($s['content'] as $row) {
                    if (!($options['drafts'] ?? true) && ($row['status'] ?? '') !== 'published') {
                        continue;
                    }
                    $content[] = $row;
                }
            }
            $structured = ($options['relations'] ?? true) ? ($s['structured_content'] ?? []) : [];
            $relations = ($options['relations'] ?? true) ? ($s['structured_relations'] ?? []) : [];
            $versions = ($options['versions'] ?? true) ? ($s['cms_versions'] ?? []) : [];
            $working = ($options['drafts'] ?? true) ? ($s['cms_working_drafts'] ?? []) : [];
            $redirects = ($options['redirects'] ?? true) ? ($s['cms_redirects'] ?? []) : [];
            return [
                'content' => $content,
                'structured_content' => $structured,
                'structured_relations' => $relations,
                'versions' => $versions,
                'working_drafts' => $working,
                'redirects' => $redirects,
            ];
        });
    }

    public function restoreSnapshot(array $backup, array $options): array
    {
        return $this->access(true, static function(array &$s) use ($backup): array {
            $hasContent = count($s['content']) > 0 || count($s['structured_content'] ?? []) > 0 ||
                count($s['cms_versions'] ?? []) > 0 || count($s['cms_working_drafts'] ?? []) > 0 ||
                count($s['cms_redirects'] ?? []) > 0 || count($s['structured_relations'] ?? []) > 0;
            if ($hasContent) {
                throw new InvalidArgumentException('Das Ziel ist nicht leer; Wiederherstellung wurde abgebrochen.');
            }
            $data = $backup['data'] ?? [];
            $content = $data['content'] ?? [];
            $structured = $data['structured_content'] ?? [];
            $relations = $data['structured_relations'] ?? [];
            $versions = $data['versions'] ?? [];
            $working = $data['working_drafts'] ?? [];
            $redirects = $data['redirects'] ?? [];
            $s['content'] = is_array($content) ? array_values($content) : [];
            $s['structured_content'] = is_array($structured) ? array_values($structured) : [];
            $s['structured_relations'] = is_array($relations) ? array_values($relations) : [];
            $s['cms_versions'] = is_array($versions) ? array_values($versions) : [];
            $s['cms_working_drafts'] = is_array($working) ? $working : [];
            $s['cms_redirects'] = is_array($redirects) ? array_values($redirects) : [];
            $contentIds = array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $s['content']);
            $s['next_id'] = count($contentIds) > 0 ? max($contentIds) + 1 : 1;
            $structuredIds = array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $s['structured_content']);
            $s['next_structured_id'] = count($structuredIds) > 0 ? max($structuredIds) + 1 : 1;
            $versionIds = array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $s['cms_versions']);
            $s['next_version_id'] = count($versionIds) > 0 ? max($versionIds) + 1 : 1;
            $redirectIds = array_map(static fn(array $row): int => (int)($row['id'] ?? 0), $s['cms_redirects']);
            $s['next_redirect_id'] = count($redirectIds) > 0 ? max($redirectIds) + 1 : 1;
            $siteName = $backup['settings']['site_name'] ?? null;
            if (is_string($siteName) && $siteName !== '') { $s['name'] = $siteName; }
            $counts = [
                'content' => count($s['content']),
                'structured_content' => count($s['structured_content']),
                'relations' => count($s['structured_relations']),
                'versions' => count($s['cms_versions']),
                'redirects' => count($s['cms_redirects']),
            ];
            return ['restored'=>true,'target'=>'json','counts'=>$counts];
        });
    }

    public function backupStatus(): array
    {
        $snapshot = $this->exportSnapshot(['contents'=>true,'drafts'=>true,'versions'=>true,'relations'=>true,'redirects'=>true,'settings'=>true]);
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

    public function migrateStructured(): void
    {
        $this->access(true, static function(array &$s): void {
            $s['structured_content'] ??= [];
            $s['structured_relations'] ??= [];
            $s['next_structured_id'] ??= 1;
        });
    }

    public function migrateVersions(): void
    {
        $this->access(true, static function(array &$s): void {
            $s['cms_versions'] ??= [];
            $s['cms_working_drafts'] ??= [];
            $s['next_version_id'] ??= 1;
        });
    }

    public function structuredItems(bool $public, ?\HybridCms\Content\StructuredType $type = null): array
    {
        return $this->access(false, static function(array $s) use ($public, $type): array {
            $rows = array_values(array_filter(
                $s['structured_content'] ?? [],
                static fn(array $row): bool =>
                    (!$public || \HybridCms\Content\isPubliclyVisible($row)) &&
                    ($type === null || ($row['type'] ?? null) === $type->value),
            ));
            usort($rows, static fn(array $a, array $b): int => strcmp($b['updated_at'], $a['updated_at']) ?: ($b['id'] <=> $a['id']));
            return array_map(\HybridCms\Content\StructuredItem::fromRow(...), $rows);
        });
    }

    public function structuredItem(int $id, bool $public): ?\HybridCms\Content\StructuredItem
    {
        return $this->access(false, static function(array $s) use ($id, $public): ?\HybridCms\Content\StructuredItem {
            foreach ($s['structured_content'] ?? [] as $row) {
                if ((int)$row['id'] === $id && (!$public || \HybridCms\Content\isPubliclyVisible($row))) {
                    return \HybridCms\Content\StructuredItem::fromRow($row);
                }
            }
            return null;
        });
    }

    public function structuredItemBySlug(string $slug, bool $public): ?\HybridCms\Content\StructuredItem
    {
        return $this->access(false, static function(array $s) use ($slug, $public): ?\HybridCms\Content\StructuredItem {
            foreach ($s['structured_content'] ?? [] as $row) {
                if ($row['slug'] === $slug && (!$public || \HybridCms\Content\isPubliclyVisible($row))) {
                    return \HybridCms\Content\StructuredItem::fromRow($row);
                }
            }
            return null;
        });
    }

    public function structuredRelations(int $id, bool $incoming = false): array
    {
        return $this->access(false, static function(array $s) use ($id, $incoming): array {
            $rows = [];
            foreach ($s['structured_relations'] ?? [] as $row) {
                if ((int)$row[$incoming ? 'target_id' : 'source_id'] === $id) {
                    $rows[] = \HybridCms\Content\ContentRelation::fromRow($row);
                }
            }
            return $rows;
        });
    }

    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int
    {
        $normalized = \HybridCms\Content\normalizeStructuredInput($input);
        $edges = \HybridCms\Content\normalizeRelations($relations, $id);
        return $this->access(true, static function(array &$s) use ($id, $version, $normalized, $edges): int {
            $records = $s['structured_content'] ?? [];
            $existing = null;
            foreach ($records as $index => $row) {
                if ((int)$row['id'] === $id) { $existing = $index; break; }
            }
            if (($id === 0 && $version !== 0) ||
                ($id > 0 && ($existing === null || (int)$records[$existing]['version'] !== $version))) {
                throw new InvalidArgumentException('Datensatz oder Fassung geändert. Bitte neu öffnen.');
            }
            foreach ($records as $index => $row) {
                if ($row['slug'] === $normalized['slug'] && $index !== $existing) {
                    throw new InvalidArgumentException('Die Adresse ist bereits vergeben.');
                }
            }
            $recordId = $id > 0 ? $id : (int)($s['next_structured_id'] ?? 1);
            foreach ($edges as $edge) {
                if ($edge->targetId === $recordId) {
                    throw new InvalidArgumentException('Ein Datensatz kann nicht mit sich selbst verknüpft werden.');
                }
            }
            $targets = [];
            foreach ($records as $row) { $targets[(int)$row['id']] = $row; }
            foreach ($edges as $edge) {
                $target = $targets[$edge->targetId] ?? null;
                if ($target === null || !\HybridCms\Content\structuredRelationAllows($normalized['type'], $edge->type, \HybridCms\Content\StructuredType::from($target['type']))) {
                    throw new InvalidArgumentException('Beziehung zeigt auf einen fehlenden oder unpassenden Datensatz.');
                }
            }
            $now = gmdate('c');
            $row = [
                'id' => $recordId,
                'type' => $normalized['type']->value,
                'status' => $normalized['status']->value,
                'created_at' => $existing === null ? $now : $records[$existing]['created_at'],
                'updated_at' => $now,
                'slug' => $normalized['slug'],
                'title' => $normalized['title'],
                'summary' => $normalized['summary'],
                'body' => $normalized['body'],
                'version' => $existing === null ? 1 : $version + 1,
            ];
            if ($existing === null) {
                $records[] = $row;
                $s['next_structured_id'] = $recordId + 1;
            } else {
                $records[$existing] = $row;
            }
            $s['structured_content'] = $records;
            $remaining = array_values(array_filter(
                $s['structured_relations'] ?? [],
                static fn(array $edge): bool => (int)$edge['source_id'] !== $recordId,
            ));
            foreach ($edges as $edge) {
                $remaining[] = ['source_id' => $recordId, 'relation_type' => $edge->type->value, 'target_id' => $edge->targetId];
            }
            $s['structured_relations'] = $remaining;
            return $recordId;
        });
    }
}

final class StarterSqlStorage implements StarterStorage
{
    public function __construct(private PDO $pdo, private bool $mysql, string $installation) {
        $state = $this->state();
        if ((string)($state['installation'] ?? '') !== $installation || !in_array((int)($state['schema_version'] ?? 0), [1, 2, 3, 4], true)) {
            throw new RuntimeException('Falscher SQL-Datenbestand oder ungültiges Schema.');
        }
    }

    private static function cms04Schema(PDO $pdo, bool $mysql): void
    {
        $tableOptions = $mysql ? ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4' : '';
        $foreignId = $mysql ? 'BIGINT UNSIGNED NOT NULL' : 'INTEGER NOT NULL';
        $nullableId = $mysql ? 'BIGINT UNSIGNED NULL' : 'INTEGER NULL';
        $versionId = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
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

    private static function cms05Schema(PDO $pdo, bool $mysql): void
    {
        $tableOptions = $mysql ? ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4' : '';
        $id = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS cms_redirects (" .
            "id $id, old_path VARCHAR(255) NOT NULL UNIQUE, new_path VARCHAR(255) NOT NULL, " .
            "created_at VARCHAR(40) NOT NULL, source VARCHAR(16) NOT NULL, " .
            "CHECK(source IN ('manual','wordpress','slug_change')))" . $tableOptions
        );
    }

    private static function structuredSchema(PDO $pdo, bool $mysql): void
    {
        $id = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreignId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4' : '';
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

    private static function schema(PDO $pdo, bool $mysql, string $name, string $installation): void
    {
        $id = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY';
        $tableOptions = $mysql ? ' ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4' : '';
        $pdo->exec("CREATE TABLE starter_settings (id INTEGER PRIMARY KEY CHECK(id=1), installation VARCHAR(32) NOT NULL, schema_version INTEGER NOT NULL, site_name VARCHAR(120) NOT NULL, password_hash VARCHAR(255) NOT NULL, failures INTEGER NOT NULL, locked_until BIGINT NOT NULL)" . $tableOptions);
        $foreignId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $pdo->exec("CREATE TABLE content (id $id, type VARCHAR(10) NOT NULL CHECK(type IN ('project','post','page')), title VARCHAR(180) NOT NULL, excerpt TEXT NOT NULL, body MEDIUMTEXT NOT NULL, published_at VARCHAR(40) NOT NULL, status VARCHAR(10) NOT NULL CHECK(status IN ('draft','published')), slug VARCHAR(100) NOT NULL UNIQUE, body_format VARCHAR(10) NOT NULL, version INTEGER NOT NULL, published_version_id $foreignId NULL)" . $tableOptions);
        $versionId = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $contentForeignId = $mysql ? 'BIGINT UNSIGNED NOT NULL' : 'INTEGER NOT NULL';
        $pdo->exec("CREATE TABLE cms_content_versions (id $versionId, content_id $contentForeignId, version_number INTEGER NOT NULL, created_at VARCHAR(40) NOT NULL, change_summary TEXT NOT NULL, snapshot MEDIUMTEXT NOT NULL, updated_by VARCHAR(180) NOT NULL, published BOOLEAN NOT NULL DEFAULT 0, UNIQUE(content_id,version_number), FOREIGN KEY(content_id) REFERENCES content(id) ON DELETE CASCADE)" . $tableOptions);
        $pdo->exec("CREATE TABLE cms_working_drafts (content_id $contentForeignId PRIMARY KEY, base_version_id $foreignId NULL, snapshot MEDIUMTEXT NOT NULL, updated_at VARCHAR(40) NOT NULL, updated_by VARCHAR(180) NOT NULL, conflict_marker TEXT NOT NULL, FOREIGN KEY(content_id) REFERENCES content(id) ON DELETE CASCADE)" . $tableOptions);
        $pdo->exec("CREATE VIEW public_content AS SELECT id,type,title,excerpt,body,body_format,published_at,slug FROM content WHERE status='published'");
        self::structuredSchema($pdo, $mysql);
        self::cms05Schema($pdo, $mysql);
        $q = $pdo->prepare("INSERT INTO starter_settings (id,installation,schema_version,site_name,password_hash,failures,locked_until) VALUES (1,?,4,?,'',0,0)");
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
        $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $guard = 'cms-starter-' . substr(hash('sha256',$database),0,44);
        $q = $pdo->prepare('SELECT GET_LOCK(?,5)');
        $q->execute([$guard]);
        if ((int)$q->fetchColumn() !== 1) { throw new RuntimeException('SQL-Initialisierung bereits aktiv.'); }
        try {
            if ($pdo->query('SHOW FULL TABLES')->fetch() !== false) {
                throw new RuntimeException('Für den Starter ist eine neue, leere SQL-Datenbank nötig.');
            }
            self::schema($pdo,true,$name,$installation);
        } finally {
            $q = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $q->execute([$guard]);
        }
    }

    private function state(bool $lock = false): array
    {
        $q = $this->pdo->query('SELECT * FROM starter_settings WHERE id=1' . ($lock && $this->mysql ? ' FOR UPDATE' : ''));
        $row = $q->fetch();
        if ($row === false) { throw new RuntimeException('Einstellungen fehlen.'); }
        return $row;
    }

    private function write(callable $work): mixed
    {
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
            } catch (Throwable) {}
            throw $error;
        }
    }

    public function name(): string { return $this->state()['site_name']; }
    public function passwordVersion(): string { return starter_credential_version($this->state()['password_hash']); }
    public function setPassword(string $hash): void
    {
        $this->write(function(array $state) use ($hash) {
            $q = $this->pdo->prepare('UPDATE starter_settings SET password_hash=?,failures=0,locked_until=0 WHERE id=1');
            $q->execute([$hash]);
        });
    }

    public function attemptLogin(string $password): array
    {
        return $this->write(function(array $state) use ($password) {
            [$result,$version,$fails,$locked] = starter_login_transition($password,$state['password_hash'],(int)$state['failures'],(int)$state['locked_until'],time());
            if ($fails !== (int)$state['failures'] || $locked !== (int)$state['locked_until']) {
                $q = $this->pdo->prepare('UPDATE starter_settings SET failures=?,locked_until=? WHERE id=1');
                $q->execute([$fails,$locked]);
            }
            return [$result,$version];
        });
    }

    public function contents(bool $public): array
    {
        if (!$public) {
            return $this->pdo->query('SELECT id,title,status FROM content ORDER BY id DESC LIMIT 50')->fetchAll();
        }
        $rows = $this->pdo->query(
            "SELECT id,slug,title,excerpt,status,published_at,published_version_id FROM content WHERE published_version_id IS NOT NULL ORDER BY published_at DESC,id DESC LIMIT 50"
        )->fetchAll();
        $output = [];
        foreach ($rows as $row) {
            $q = $this->pdo->prepare('SELECT snapshot FROM cms_content_versions WHERE id=? AND content_id=?');
            $q->execute([(int)$row['published_version_id'], (int)$row['id']]);
            $raw = $q->fetchColumn();
            if (!is_string($raw)) { continue; }
            $snapshot = json_decode($raw, true);
            if (!is_array($snapshot)) { continue; }
            $output[] = array_intersect_key(array_merge($row, $snapshot, ['status'=>'published']), array_flip(['slug','title','excerpt']));
        }
        return $output;
    }

    public function publicPage(string $slug): ?array
    {
        $q = $this->pdo->prepare("SELECT * FROM content WHERE slug=? AND published_version_id IS NOT NULL");
        $q->execute([$slug]);
        $row = $q->fetch();
        if ($row === false || $row['slug'] !== $slug) {
            return null;
        }
        $v = $this->pdo->prepare('SELECT snapshot FROM cms_content_versions WHERE id=? AND content_id=?');
        $v->execute([(int)$row['published_version_id'], (int)$row['id']]);
        $raw = $v->fetchColumn();
        if (!is_string($raw)) { return null; }
        $snapshot = json_decode($raw, true);
        if (!is_array($snapshot)) { return null; }
        $public = array_merge($row, $snapshot, ['status'=>'published']);
        if (!\HybridCms\Content\isPubliclyVisible($public)) { return null; }
        return array_intersect_key($public, array_flip([
            'id','type','title','excerpt','body','body_format','published_at','slug','status',
        ]));
    }

    public function publicContentWindow(int $after, int $limit, ?string $type): array
    {
        starter_assert_public_window($after, $limit, $type);
        $sql = "SELECT id,slug,type,title,excerpt,status,published_at,published_version_id FROM content WHERE published_version_id IS NOT NULL AND id > ?"
            . ' ORDER BY id LIMIT ?';
        $statement = $this->pdo->prepare($sql);
        $statement->bindValue(1, $after, PDO::PARAM_INT);
        $statement->bindValue(2, $limit, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        $output = [];
        foreach ($rows as $row) {
            $v = $this->pdo->prepare('SELECT snapshot FROM cms_content_versions WHERE id=? AND content_id=?');
            $v->execute([(int)$row['published_version_id'], (int)$row['id']]);
            $raw = $v->fetchColumn();
            if (!is_string($raw)) { continue; }
            $snapshot = json_decode($raw, true);
            if (!is_array($snapshot)) { continue; }
            $public = array_merge($row, $snapshot, ['status'=>'published']);
            if ($type !== null && $public['type'] !== $type) { continue; }
            $output[] = array_intersect_key($public, array_flip(['id','slug','type','title','excerpt']));
        }
        return $output;
    }

    public function publicContentSummary(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT id,slug,type,title,excerpt,status,published_at,published_version_id FROM content WHERE id = ? AND published_version_id IS NOT NULL"
        );
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch();
        if ($row === false) { return null; }
        $v = $this->pdo->prepare('SELECT snapshot FROM cms_content_versions WHERE id=? AND content_id=?');
        $v->execute([(int)$row['published_version_id'], (int)$row['id']]);
        $raw = $v->fetchColumn();
        if (!is_string($raw)) { return null; }
        $snapshot = json_decode($raw, true);
        if (!is_array($snapshot)) { return null; }
        $public = array_merge($row, $snapshot, ['status'=>'published']);
        return \HybridCms\Content\isPubliclyVisible($public)
            ? array_intersect_key($public, array_flip(['id','slug','type','title','excerpt']))
            : null;
    }

    public function editorPage(int $id): ?array
    {
        $q = $this->pdo->prepare('SELECT id,title,excerpt,body,type,status,slug,version,published_at,body_format,published_version_id FROM content WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        return $row !== false ? $row : null;
    }

    public function save(int $id, int $version, array $input): int
    {
        return $this->write(function(array $state) use ($id,$version,$input): int {
            if ($id === 0) {
                $check = $this->pdo->prepare('SELECT id FROM content WHERE slug=?');
                $check->execute([$input['slug']]);
                if ($check->fetchColumn() !== false) { throw new InvalidArgumentException('Die Adresse ist bereits vergeben.'); }
                $r = starter_record($input,0,1,'');
                $q = $this->pdo->prepare('INSERT INTO content (title,slug,excerpt,body,type,status,published_at,body_format,version,published_version_id) VALUES (?,?,?,?,?,?,?,?,1,NULL)');
                $q->execute([$r['title'],$r['slug'],$r['excerpt'],$r['body'],$r['type'],$r['status'],$r['published_at'],$r['body_format']]);
                $newId = (int)$this->pdo->lastInsertId();
                $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
                $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                $v = $this->pdo->prepare('INSERT INTO cms_content_versions (content_id,version_number,created_at,change_summary,snapshot,updated_by,published) VALUES (?,?,?,?,?,?,?)');
                $v->execute([$newId,1,gmdate('c'),'Erste Fassung angelegt',$raw,'admin',$input['status']==='published'?1:0]);
                $versionId = (int)$this->pdo->lastInsertId();
                if ($input['status'] === 'published') {
                    $u = $this->pdo->prepare('UPDATE content SET published_version_id=? WHERE id=?');
                    $u->execute([$versionId,$newId]);
                }
                $d = $this->pdo->prepare('INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,\'\')');
                $d->execute([$newId,$versionId,$raw,gmdate('c'),'admin']);
                return $newId;
            }
            $existing = $this->editorPage($id);
            if ($existing === null || (int)$existing['version'] !== $version) {
                throw new InvalidArgumentException('Inhalt oder Fassung geändert. Bitte neu öffnen.');
            }
            $slugCheck = $this->pdo->prepare('SELECT id FROM content WHERE slug=? AND id<>?');
            $slugCheck->execute([$input['slug'],$id]);
            if ($slugCheck->fetchColumn() !== false) {
                throw new InvalidArgumentException('Die neue Adresse ist bereits von einem anderen Inhalt belegt.');
            }
            $oldSlug = (string)$existing['slug'];
            $r = starter_record($input,$id,$version+1,$existing['published_at']);
            $publishedId = $input['status'] === 'published'
                ? null
                : (($existing['status'] === 'published') ? null : ($existing['published_version_id'] ?? null));
            $q = $this->pdo->prepare('UPDATE content SET slug=?,title=?,excerpt=?,body=?,type=?,status=?,published_at=?,body_format=?,version=version+1,published_version_id=? WHERE id=? AND version=?');
            $q->execute([$r['slug'],$r['title'],$r['excerpt'],$r['body'],$r['type'],$r['status'],$r['published_at'],$r['body_format'],$publishedId,$id,$version]);
            if ($q->rowCount() !== 1) { throw new InvalidArgumentException('Inhalt oder Fassung geändert. Bitte neu öffnen.'); }
            $snapshot = \HybridCms\Versions\normalizeSnapshot($input);
            $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $summary = \HybridCms\Diff\changeSummary($existing,$input);
            $v = $this->pdo->prepare('INSERT INTO cms_content_versions (content_id,version_number,created_at,change_summary,snapshot,updated_by,published) VALUES (?,?,?,?,?,?,?)');
            $v->execute([$id,$version+1,gmdate('c'),$summary,$raw,'admin',$input['status']==='published'?1:0]);
            $versionId = (int)$this->pdo->lastInsertId();
            if ($input['status'] === 'published') {
                $u = $this->pdo->prepare('UPDATE content SET published_version_id=? WHERE id=?');
                $u->execute([$versionId,$id]);
            } elseif ($existing['status'] === 'published') {
                $u = $this->pdo->prepare('UPDATE content SET published_version_id=NULL WHERE id=?');
                $u->execute([$id]);
            }
            if ($this->mysql) {
                $d = $this->pdo->prepare(
                    'INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,\'\') '
                    . 'ON DUPLICATE KEY UPDATE base_version_id=VALUES(base_version_id),snapshot=VALUES(snapshot),updated_at=VALUES(updated_at),updated_by=VALUES(updated_by),conflict_marker=\'\''
                );
            } else {
                $d = $this->pdo->prepare(
                    'INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,\'\') '
                    . 'ON CONFLICT(content_id) DO UPDATE SET base_version_id=excluded.base_version_id,snapshot=excluded.snapshot,updated_at=excluded.updated_at,updated_by=excluded.updated_by,conflict_marker=\'\''
                );
            }
            $d->execute([$id,$versionId,$raw,gmdate('c'),'admin']);
            if ($oldSlug !== (string)$input['slug']) {
                $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
                $newPath = \HybridCms\Redirects\newPathForSlug((string)$input['slug']);
                $check = $this->pdo->prepare('SELECT id FROM cms_redirects WHERE old_path=?');
                $check->execute([$oldPath]);
                if ($check->fetchColumn() === false) {
                    $insert = $this->pdo->prepare(
                        'INSERT INTO cms_redirects (old_path,new_path,created_at,source) VALUES (?,?,?,\'slug_change\')'
                    );
                    $insert->execute([$oldPath,$newPath,gmdate('c')]);
                }
            }
            return $id;
        });
    }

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

    public function getVersion(int $contentId, int $versionId): ?array
    {
        foreach ($this->listVersions($contentId) as $version) {
            if ((int)$version['id'] === $versionId) { return $version; }
        }
        return null;
    }

    public function restoreAsDraft(int $contentId, int $versionId, string $userId): array
    {
        return $this->write(function(array $state) use ($contentId,$versionId,$userId): array {
            $target = $this->getVersion($contentId,$versionId);
            if ($target === null) { throw new InvalidArgumentException('Die gewünschte Fassung existiert nicht.'); }
            $latest = $this->listVersions($contentId);
            $latestDraft = $latest[0] ?? null;
            $working = $this->pdo->prepare('SELECT * FROM cms_working_drafts WHERE content_id=?');
            $working->execute([$contentId]);
            $workingRow = $working->fetch();
            $conflict = false;
            if (is_array($workingRow)) {
                $baseId = (int)($workingRow['base_version_id'] ?? 0);
                $base = $this->getVersion($contentId,$baseId);
                $currentRaw = json_decode((string)$workingRow['snapshot'], true);
                $current = is_array($currentRaw) ? \HybridCms\Versions\normalizeSnapshot($currentRaw) : [];
                $baseSnapshot = $base['snapshot'] ?? [];
                $conflict = $base !== null && $current !== $baseSnapshot;
            }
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
            $snapshot['status'] = 'draft';
            $existing = $this->editorPage($contentId);
            if ($existing === null) { throw new InvalidArgumentException('Der Inhalt existiert nicht.'); }
            $u = $this->pdo->prepare(
                'UPDATE content SET title=?,excerpt=?,body=?,type=?,status=?,body_format=?,version=version+1 WHERE id=?'
            );
            $u->execute([
                $snapshot['title'],$snapshot['excerpt'],$snapshot['body'],$snapshot['type'],'draft',$snapshot['body_format'],$contentId,
            ]);
            $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $d = $this->pdo->prepare(
                'INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,\'\') '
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

    public function listRedirects(): array
    {
        $q = $this->pdo->query('SELECT * FROM cms_redirects ORDER BY created_at DESC,id DESC');
        return $q->fetchAll();
    }

    public function getRedirect(int $id): ?array
    {
        $q = $this->pdo->prepare('SELECT * FROM cms_redirects WHERE id=?');
        $q->execute([$id]);
        $row = $q->fetch();
        return $row !== false ? $row : null;
    }

    public function saveRedirect(int $id, array $input): int
    {
        $normalized = \HybridCms\Redirects\validateRedirect($input);
        return $this->write(function(array $state) use ($id,$normalized): int {
            $check = $this->pdo->prepare('SELECT id FROM cms_redirects WHERE old_path=?' . ($id > 0 ? ' AND id<>?' : ''));
            if ($id > 0) { $check->execute([$normalized['old_path'],$id]); }
            else { $check->execute([$normalized['old_path']]); }
            if ($check->fetchColumn() !== false) {
                throw new InvalidArgumentException('Der alte Pfad ist bereits als Redirect vorhanden.');
            }
            if ($id > 0) {
                $q = $this->pdo->prepare('UPDATE cms_redirects SET old_path=?,new_path=?,source=? WHERE id=?');
                $q->execute([$normalized['old_path'],$normalized['new_path'],$normalized['source'],$id]);
                if ($q->rowCount() !== 1) { throw new InvalidArgumentException('Redirect wurde nicht gefunden.'); }
                return $id;
            }
            $q = $this->pdo->prepare("INSERT INTO cms_redirects (old_path,new_path,created_at,source) VALUES (?,?,?,?)");
            $q->execute([$normalized['old_path'],$normalized['new_path'],gmdate('c'),$normalized['source']]);
            return (int)$this->pdo->lastInsertId();
        });
    }

    public function deleteRedirect(int $id): void
    {
        $this->write(function(array $state) use ($id): void {
            $q = $this->pdo->prepare('DELETE FROM cms_redirects WHERE id=?');
            $q->execute([$id]);
        });
    }

    public function redirectExists(string $requestPath): bool
    {
        $path = \HybridCms\Redirects\normalizePath($requestPath);
        $q = $this->pdo->prepare('SELECT id FROM cms_redirects WHERE old_path=?');
        $q->execute([$path]);
        return $q->fetchColumn() !== false;
    }

    public function resolveRedirect(string $requestPath): ?array
    {
        $current = \HybridCms\Redirects\normalizePath($requestPath);
        $visited = [];
        for ($hop = 0; $hop < 2; $hop++) {
            if (isset($visited[$current])) { return null; }
            $visited[$current] = true;
            $q = $this->pdo->prepare('SELECT * FROM cms_redirects WHERE old_path=?');
            $q->execute([$current]);
            $redirect = $q->fetch();
            if ($redirect === false) { return null; }
            $target = \HybridCms\Redirects\normalizePath((string)$redirect['new_path']);
            $chain = $this->pdo->prepare('SELECT id FROM cms_redirects WHERE old_path=?');
            $chain->execute([$target]);
            if ($chain->fetchColumn() !== false) { return null; }
            $slug = \HybridCms\Redirects\targetSlug($target);
            if ($slug === null) { return null; }
            $p = $this->pdo->prepare("SELECT id,slug,status,published_version_id FROM content WHERE slug=?");
            $p->execute([$slug]);
            $row = $p->fetch();
            if ($row === false) { return null; }
            $public = null;
            $publishedId = (int)$row['published_version_id'];
            if ($publishedId > 0) {
                $v = $this->pdo->prepare('SELECT snapshot FROM cms_content_versions WHERE id=? AND content_id=?');
                $v->execute([$publishedId,(int)$row['id']]);
                $raw = $v->fetchColumn();
                if (is_string($raw)) {
                    $snapshot = json_decode($raw,true);
                    if (is_array($snapshot)) {
                        $public = array_merge($row,$snapshot,['status'=>'published']);
                    }
                }
            } elseif ((string)$row['status'] === 'published') {
                $public = $row;
            }
            if ($public !== null && \HybridCms\Content\isPubliclyVisible($public)) {
                return ['target'=>$target,'status'=>301];
            }
            return null;
        }
        return null;
    }

    public function ensureSlugRedirect(string $oldSlug, string $newSlug): bool
    {
        $oldPath = \HybridCms\Redirects\oldPathForSlug($oldSlug);
        $newPath = \HybridCms\Redirects\newPathForSlug($newSlug);
        if ($oldPath === '/'.strtolower($newSlug)) { return false; }
        return $this->write(function(array $state) use ($oldPath,$newPath): bool {
            $q = $this->pdo->prepare('SELECT id FROM cms_redirects WHERE old_path=?');
            $q->execute([$oldPath]);
            if ($q->fetchColumn() !== false) { return false; }
            $i = $this->pdo->prepare("INSERT INTO cms_redirects (old_path,new_path,created_at,source) VALUES (?,?,?, 'slug_change')");
            $i->execute([$oldPath,$newPath,gmdate('c')]);
            return true;
        });
    }

    public function importRedirectCsv(string $csv): array
    {
        $lines = preg_split('/\R/', $csv) ?: [];
        $created = 0;
        $duplicates = [];
        foreach ($lines as $index => $line) {
            $fields = str_getcsv(trim($line));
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

    public function exportSnapshot(array $options): array
    {
        self::cms04Schema($this->pdo,$this->mysql);
        self::cms05Schema($this->pdo,$this->mysql);
        self::structuredSchema($this->pdo,$this->mysql);
        $content = [];
        if (($options['contents'] ?? true)) {
            $sql = 'SELECT id,type,title,excerpt,body,published_at,status,slug,body_format,version,published_version_id FROM content';
            if (!($options['drafts'] ?? true)) { $sql .= " WHERE status='published'"; }
            $content = $this->pdo->query($sql)->fetchAll();
        }
        return [
            'content'=>$content,
            'structured_content'=>($options['relations'] ?? true)?$this->pdo->query('SELECT * FROM cms_structured_content')->fetchAll():[],
            'structured_relations'=>($options['relations'] ?? true)?$this->pdo->query('SELECT * FROM cms_structured_relations')->fetchAll():[],
            'versions'=>($options['versions'] ?? true)?$this->pdo->query('SELECT * FROM cms_content_versions')->fetchAll():[],
            'working_drafts'=>($options['drafts'] ?? true)?$this->pdo->query('SELECT * FROM cms_working_drafts')->fetchAll():[],
            'redirects'=>($options['redirects'] ?? true)?$this->pdo->query('SELECT * FROM cms_redirects')->fetchAll():[],
        ];
    }

    public function restoreSnapshot(array $backup, array $options): array
    {
        $data = $backup['data'] ?? [];
        return $this->write(function(array $state) use ($data): array {
            self::cms04Schema($this->pdo,$this->mysql);
            self::cms05Schema($this->pdo,$this->mysql);
            self::structuredSchema($this->pdo,$this->mysql);
            $counts = [
                'content'=>$this->pdo->query('SELECT COUNT(*) FROM content')->fetchColumn(),
                'structured_content'=>$this->pdo->query('SELECT COUNT(*) FROM cms_structured_content')->fetchColumn(),
                'relations'=>$this->pdo->query('SELECT COUNT(*) FROM cms_structured_relations')->fetchColumn(),
                'versions'=>$this->pdo->query('SELECT COUNT(*) FROM cms_content_versions')->fetchColumn(),
                'working_drafts'=>$this->pdo->query('SELECT COUNT(*) FROM cms_working_drafts')->fetchColumn(),
                'redirects'=>$this->pdo->query('SELECT COUNT(*) FROM cms_redirects')->fetchColumn(),
            ];
            foreach ($counts as $tableCount) {
                if ((int)$tableCount !== 0) {
                    throw new InvalidArgumentException('Das Ziel ist nicht leer; Wiederherstellung wurde abgebrochen.');
                }
            }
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
            $counts = [
                'content'=>count($content),
                'structured_content'=>count($structured),
                'relations'=>count($relations),
                'versions'=>count($versions),
                'redirects'=>count($redirects),
            ];
            return ['restored'=>true,'target'=>$this->mysql?'mysql':'sqlite','counts'=>$counts];
        });
    }

    public function backupStatus(): array
    {
        $snapshot = $this->exportSnapshot(['contents'=>true,'drafts'=>true,'versions'=>true,'relations'=>true,'redirects'=>true,'settings'=>true]);
        $status = ['draft'=>0,'published'=>0,'withdrawn'=>0];
        foreach ($snapshot['content'] as $row) {
            $key=(string)$row['status']; if(isset($status[$key])){$status[$key]++;}
        }
        foreach ($snapshot['structured_content'] as $row) {
            $key=(string)$row['status']; if(isset($status[$key])){$status[$key]++;}
        }
        return [
            'storage'=>$this->mysql?'mysql':'sqlite',
            'schema_version'=>1,
            'counts'=>[
                'content'=>count($snapshot['content']),
                'structured_content'=>count($snapshot['structured_content']),
                'relations'=>count($snapshot['structured_relations']),
                'versions'=>count($snapshot['versions']),
                'redirects'=>count($snapshot['redirects']),
            ],
            'status'=>$status,
        ];
    }

    public function backupStorageName(): string
    {
        return $this->mysql?'mysql':'sqlite';
    }

    public function migrateRedirects(): void
    {
        $this->write(function(array $state): void {
            self::cms05Schema($this->pdo,$this->mysql);
            $this->pdo->exec('UPDATE starter_settings SET schema_version=4 WHERE id=1');
        });
    }

    public function migrateVersions(): void
    {
        $this->write(function(array $state): void {
            self::cms04Schema($this->pdo,$this->mysql);
            $rows = $this->pdo->query('SELECT * FROM content')->fetchAll();
            foreach ($rows as $row) {
                $check = $this->pdo->prepare('SELECT id FROM cms_content_versions WHERE content_id=?');
                $check->execute([(int)$row['id']]);
                if ($check->fetch() !== false) { continue; }
                $snapshot = \HybridCms\Versions\normalizeSnapshot($row);
                $raw = json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                $v = $this->pdo->prepare(
                    'INSERT INTO cms_content_versions (content_id,version_number,created_at,change_summary,snapshot,updated_by,published) VALUES (?,?,?,?,?,?,?)'
                );
                $v->execute([
                    (int)$row['id'], (int)$row['version'], (string)($row['published_at'] ?: gmdate('c')),
                    'Bestehende Fassung übernommen', $raw, 'migration',
                    $row['status']==='published'?1:0,
                ]);
                $versionId = (int)$this->pdo->lastInsertId();
                if ($row['status'] === 'published') {
                    $u = $this->pdo->prepare('UPDATE content SET published_version_id=? WHERE id=?');
                    $u->execute([$versionId,(int)$row['id']]);
                }
                $d = $this->pdo->prepare(
                    'INSERT INTO cms_working_drafts (content_id,base_version_id,snapshot,updated_at,updated_by,conflict_marker) VALUES (?,?,?,?,?,\'\') '
                    . ($this->mysql
                        ? 'ON DUPLICATE KEY UPDATE base_version_id=VALUES(base_version_id)'
                        : 'ON CONFLICT(content_id) DO UPDATE SET base_version_id=excluded.base_version_id')
                );
                $d->execute([(int)$row['id'],$versionId,$raw,gmdate('c'),'migration']);
            }
            $this->pdo->exec('UPDATE starter_settings SET schema_version=3 WHERE id=1');
        });
    }

    public function migrateStructured(): void
    {
        $state = $this->state();
        $version = (int)$state['schema_version'];
        if ($version === 3) {
            self::structuredSchema($this->pdo, $this->mysql);
            return;
        }
        if ($version === 2) {
            self::structuredSchema($this->pdo, $this->mysql);
            return;
        }
        if ($version !== 1) { throw new RuntimeException('Nicht unterstützte SQL-Schemaversion.'); }

        if ($this->mysql) {
            $database = (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
            $guard = 'cms-migrate-' . substr(hash('sha256', $database), 0, 44);
            $lock = $this->pdo->prepare('SELECT GET_LOCK(?,5)');
            $lock->execute([$guard]);
            if ((int)$lock->fetchColumn() !== 1) { throw new RuntimeException('SQL-Migration bereits aktiv.'); }
            try {
                self::structuredSchema($this->pdo, true);
                $this->pdo->exec('UPDATE starter_settings SET schema_version=2 WHERE id=1 AND schema_version=1');
            } finally {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(?)');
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

    public function structuredItems(bool $public, ?\HybridCms\Content\StructuredType $type = null): array
    {
        $sql = 'SELECT * FROM cms_structured_content' . ($public ? " WHERE status='published'" : '')
            . ($type === null ? '' : (($public ? ' AND' : ' WHERE') . ' type=?'))
            . ' ORDER BY updated_at DESC,id DESC';
        $statement = $this->pdo->prepare($sql);
        if ($type !== null) { $statement->execute([$type->value]); } else { $statement->execute(); }
        $rows = $statement->fetchAll();
        return array_map(\HybridCms\Content\StructuredItem::fromRow(...), array_values(array_filter(
            $rows,
            static fn(array $row): bool => !$public || \HybridCms\Content\isPubliclyVisible($row),
        )));
    }

    public function structuredItem(int $id, bool $public): ?\HybridCms\Content\StructuredItem
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM cms_structured_content WHERE id=?' . ($public ? " AND status='published'" : '')
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row !== false && (!$public || \HybridCms\Content\isPubliclyVisible($row))
            ? \HybridCms\Content\StructuredItem::fromRow($row)
            : null;
    }

    public function structuredItemBySlug(string $slug, bool $public): ?\HybridCms\Content\StructuredItem
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM cms_structured_content WHERE slug=?' . ($public ? " AND status='published'" : '')
        );
        $statement->execute([$slug]);
        $row = $statement->fetch();
        return $row !== false && $row['slug'] === $slug && (!$public || \HybridCms\Content\isPubliclyVisible($row))
            ? \HybridCms\Content\StructuredItem::fromRow($row)
            : null;
    }

    public function structuredRelations(int $id, bool $incoming = false): array
    {
        $column = $incoming ? 'target_id' : 'source_id';
        $statement = $this->pdo->prepare("SELECT source_id,relation_type,target_id FROM cms_structured_relations WHERE $column=? ORDER BY relation_type,target_id");
        $statement->execute([$id]);
        return array_map(\HybridCms\Content\ContentRelation::fromRow(...), $statement->fetchAll());
    }

    public function saveStructuredItem(int $id, int $version, array $input, array $relations): int
    {
        $normalized = \HybridCms\Content\normalizeStructuredInput($input);
        $edges = \HybridCms\Content\normalizeRelations($relations, $id);
        return $this->write(function(array $state) use ($id, $version, $normalized, $edges): int {
            $existing = $id > 0 ? $this->structuredItem($id, false) : null;
            if (($id === 0 && $version !== 0) || ($id > 0 && ($existing === null || $existing->version !== $version))) {
                throw new InvalidArgumentException('Datensatz oder Fassung geändert. Bitte neu öffnen.');
            }
            $recordId = $id;
            if ($recordId === 0) {
                $check = $this->pdo->prepare('SELECT id FROM content WHERE slug=? UNION SELECT id FROM cms_structured_content WHERE slug=?');
                $check->execute([$normalized['slug'], $normalized['slug']]);
                if ($check->fetchColumn() !== false) { throw new InvalidArgumentException('Die Adresse ist bereits vergeben.'); }
            } else {
                if ($existing->slug !== $normalized['slug']) { throw new InvalidArgumentException('Die Adresse eines Datensatzes kann nicht nachträglich geändert werden.'); }
            }
            foreach ($edges as $edge) {
                if ($edge->targetId === $recordId) { throw new InvalidArgumentException('Ein Datensatz kann nicht mit sich selbst verknüpft werden.'); }
                $target = $this->structuredItem($edge->targetId, false);
                if ($target === null || !\HybridCms\Content\structuredRelationAllows($normalized['type'], $edge->type, $target->type)) {
                    throw new InvalidArgumentException('Beziehung zeigt auf einen fehlenden oder unpassenden Datensatz.');
                }
            }
            $now = gmdate('c');
            if ($id === 0) {
                $statement = $this->pdo->prepare(
                    'INSERT INTO cms_structured_content (type,status,created_at,updated_at,slug,title,summary,body,version) VALUES (?,?,?,?,?,?,?,?,1)'
                );
                $statement->execute([
                    $normalized['type']->value, $normalized['status']->value, $now, $now, $normalized['slug'],
                    $normalized['title'], $normalized['summary'], $normalized['body'],
                ]);
                $recordId = (int)$this->pdo->lastInsertId();
            } else {
                $statement = $this->pdo->prepare(
                    'UPDATE cms_structured_content SET type=?,status=?,updated_at=?,title=?,summary=?,body=?,version=version+1 WHERE id=? AND version=?'
                );
                $statement->execute([
                    $normalized['type']->value, $normalized['status']->value, $now, $normalized['title'],
                    $normalized['summary'], $normalized['body'], $id, $version,
                ]);
                if ($statement->rowCount() !== 1) { throw new InvalidArgumentException('Datensatz oder Fassung geändert. Bitte neu öffnen.'); }
            }
            $delete = $this->pdo->prepare('DELETE FROM cms_structured_relations WHERE source_id=?');
            $delete->execute([$recordId]);
            $insert = $this->pdo->prepare('INSERT INTO cms_structured_relations (source_id,relation_type,target_id) VALUES (?,?,?)');
            foreach ($edges as $edge) { $insert->execute([$recordId, $edge->type->value, $edge->targetId]); }
            return $recordId;
        });
    }
}

function starter_storage(): StarterStorage
{
    static $instance = null;
    if ($instance !== null) { return $instance; }
    $config = starter_read_json(starter_private_file('storage.json'),4096);
    $installation = $config['installation'] ?? '';
    if (($config['schema'] ?? null) !== 1 || !is_string($installation) || !preg_match('/\A[a-f0-9]{32}\z/D',$installation)) {
        throw new RuntimeException('Speicher-Konfiguration ungültig.');
    }
    $driver = $config['driver'] ?? null;
    if ($driver === 'json') { return $instance = new StarterJsonStorage($installation); }
    if ($driver === 'sqlite') { return $instance = new StarterSqlStorage(starter_sqlite_connect(),false,$installation); }
    if ($driver === 'mysql') {
        $target = starter_mysql_target();
        if (starter_mysql_id($target) !== ($config['target'] ?? null)) { throw new RuntimeException('SQL-Ziel weicht von der Initialisierung ab.'); }
        return $instance = new StarterSqlStorage(starter_mysql_connect($target),true,$installation);
    }
    throw new RuntimeException('Der gewählte Speicher ist ungültig.');
}

function starter_setup(string $name, string $driver): void
{
    starter_locked('install.lock',LOCK_EX,static function() use ($name,$driver): void {
        $configPath = starter_private_file('storage.json');
        foreach (['storage.json','content.json','site.sqlite'] as $entry) {
            if (file_exists(starter_private_file($entry))) { throw new RuntimeException('Bestehender Datenbestand. Es wird nichts überschrieben oder umgestellt.'); }
        }
        $installation = bin2hex(random_bytes(16));
        $config = ['schema'=>1,'driver'=>$driver,'installation'=>$installation];
        if ($driver === 'json') {
            StarterJsonStorage::initialize($name,$installation);
        } elseif ($driver === 'sqlite') {
            if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) { throw new RuntimeException('PDO SQLite fehlt.'); }
            $path = starter_private_file('site.sqlite');
            $mask = umask(0077);
            try { $fresh = fopen($path,'x'); } finally { umask($mask); }
            if ($fresh === false) { throw new RuntimeException('SQLite-Datei konnte nicht exklusiv angelegt werden.'); }
            fclose($fresh);
            StarterSqlStorage::initialize(starter_sqlite_connect(),false,$name,$installation);
        } elseif ($driver === 'mysql') {
            $target = starter_mysql_target();
            StarterSqlStorage::initialize(starter_mysql_connect($target),true,$name,$installation);
            $config['target'] = starter_mysql_id($target);
        } else {
            throw new RuntimeException('Unbekannter Speichertyp.');
        }
        // Activate only after a fully initialized store exists.
        starter_atomic_json($configPath,$config);
    });
}
