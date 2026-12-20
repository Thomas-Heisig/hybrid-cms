<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/visibility.php';
require_once __DIR__ . '/content-model.php';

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
                static fn(array $row): bool => \HybridCms\Content\isPubliclyVisible($row),
            )) : $s['content'];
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
                if ($row['slug'] === $slug && \HybridCms\Content\isPubliclyVisible($row)) {
                    return array_intersect_key($row,array_flip([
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
                if (!\HybridCms\Content\isPubliclyVisible($row) ||
                    $row['id'] <= $after || ($type !== null && $row['type'] !== $type)) {
                    continue;
                }
                $id = $row['id'];
                if (count($window) === $limit) {
                    $max = max(array_keys($window));
                    if ($id >= $max) { continue; }
                    unset($window[$max]);
                }
                $window[$id] = array_intersect_key($row, $keys);
            }
            ksort($window, SORT_NUMERIC);
            return array_values($window);
        });
    }

    public function publicContentSummary(int $id): ?array
    {
        return $this->access(false, static function(array $s) use ($id): ?array {
            foreach ($s['content'] as $row) {
                if ($row['id'] === $id && \HybridCms\Content\isPubliclyVisible($row)) {
                    return array_intersect_key($row, array_flip(['id', 'slug', 'type', 'title', 'excerpt']));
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
                return $new;
            }
            foreach ($s['content'] as &$row) {
                if ($row['id'] !== $id) { continue; }
                if ($row['version'] !== $version || $row['slug'] !== $input['slug']) { break; }
                $row = starter_record($input,$id,$version+1,$row['published_at']);
                return $id;
            }
            throw new InvalidArgumentException('Inhalt oder Fassung geändert. Bitte neu öffnen.');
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
        if ((string)($state['installation'] ?? '') !== $installation || !in_array((int)($state['schema_version'] ?? 0), [1, 2], true)) {
            throw new RuntimeException('Falscher SQL-Datenbestand oder ungültiges Schema.');
        }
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
        $pdo->exec("CREATE TABLE content (id $id, type VARCHAR(10) NOT NULL CHECK(type IN ('project','post','page')), title VARCHAR(180) NOT NULL, excerpt TEXT NOT NULL, body MEDIUMTEXT NOT NULL, published_at VARCHAR(40) NOT NULL, status VARCHAR(10) NOT NULL CHECK(status IN ('draft','published')), slug VARCHAR(100) NOT NULL UNIQUE, body_format VARCHAR(10) NOT NULL, version INTEGER NOT NULL)" . $tableOptions);
        $pdo->exec("CREATE VIEW public_content AS SELECT id,type,title,excerpt,body,body_format,published_at,slug FROM content WHERE status='published'");
        self::structuredSchema($pdo, $mysql);
        $q = $pdo->prepare("INSERT INTO starter_settings (id,installation,schema_version,site_name,password_hash,failures,locked_until) VALUES (1,?,2,?,'',0,0)");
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
            "SELECT id,slug,title,excerpt,status FROM content WHERE status='published' ORDER BY published_at DESC,id DESC LIMIT 50"
        )->fetchAll();
        return array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['slug','title','excerpt'])),
            array_values(array_filter($rows, static fn(array $row): bool => \HybridCms\Content\isPubliclyVisible($row))),
        );
    }

    public function publicPage(string $slug): ?array
    {
        $q = $this->pdo->prepare("SELECT * FROM content WHERE slug=? AND status='published'");
        $q->execute([$slug]);
        $row = $q->fetch();
        // Preserve the exact slug contract despite case-insensitive server collation.
        if ($row === false || $row['slug'] !== $slug || !\HybridCms\Content\isPubliclyVisible($row)) {
            return null;
        }
        return array_intersect_key($row, array_flip([
            'id','type','title','excerpt','body','body_format','published_at','slug','status',
        ]));
    }

    public function publicContentWindow(int $after, int $limit, ?string $type): array
    {
        starter_assert_public_window($after, $limit, $type);
        $sql = "SELECT id,slug,type,title,excerpt,status FROM content WHERE status='published' AND id > ?"
            . ($type === null ? '' : ' AND type = ?') . ' ORDER BY id LIMIT ?';
        $statement = $this->pdo->prepare($sql);
        $statement->bindValue(1, $after, PDO::PARAM_INT);
        if ($type !== null) { $statement->bindValue(2, $type); }
        $statement->bindValue($type === null ? 2 : 3, $limit, PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        return array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['id','slug','type','title','excerpt'])),
            array_values(array_filter($rows, static fn(array $row): bool => \HybridCms\Content\isPubliclyVisible($row))),
        );
    }

    public function publicContentSummary(int $id): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT id,slug,type,title,excerpt,status FROM content WHERE id = ? AND status='published'"
        );
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch();
        return $row !== false && \HybridCms\Content\isPubliclyVisible($row)
            ? array_intersect_key($row, array_flip(['id','slug','type','title','excerpt']))
            : null;
    }

    public function editorPage(int $id): ?array
    {
        $q = $this->pdo->prepare('SELECT id,title,excerpt,body,type,status,slug,version,published_at,body_format FROM content WHERE id=?');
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
                $q = $this->pdo->prepare('INSERT INTO content (title,slug,excerpt,body,type,status,published_at,body_format,version) VALUES (?,?,?,?,?,?,?,?,1)');
                $q->execute([$r['title'],$r['slug'],$r['excerpt'],$r['body'],$r['type'],$r['status'],$r['published_at'],$r['body_format']]);
                return (int)$this->pdo->lastInsertId();
            }
            $existing = $this->editorPage($id);
            if ($existing === null || (int)$existing['version'] !== $version || $existing['slug'] !== $input['slug']) {
                throw new InvalidArgumentException('Inhalt oder Fassung geändert. Bitte neu öffnen.');
            }
            $r = starter_record($input,$id,$version+1,$existing['published_at']);
            $q = $this->pdo->prepare('UPDATE content SET title=?,excerpt=?,body=?,type=?,status=?,published_at=?,body_format=?,version=version+1 WHERE id=? AND version=?');
            $q->execute([$r['title'],$r['excerpt'],$r['body'],$r['type'],$r['status'],$r['published_at'],$r['body_format'],$id,$version]);
            if ($q->rowCount() !== 1) { throw new InvalidArgumentException('Inhalt oder Fassung geändert. Bitte neu öffnen.'); }
            return $id;
        });
    }

    public function migrateStructured(): void
    {
        $state = $this->state();
        $version = (int)$state['schema_version'];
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
