<?php
declare(strict_types=1);

/** Optional, isolated site-local queue. No arbitrary commands, URLs or user-supplied payloads. */
const SPLIT_JOB_LIMIT = 500;
const SPLIT_JOB_MAX_ATTEMPTS = 3;
const SPLIT_JOB_LEASE_SECONDS = 180;

function splitJobKinds(): array
{
    return [
        'runtime-capabilities'=>'PHP-Laufzeit und Erweiterungen prüfen',
        'program-integrity'=>'Lokales Programmanifest prüfen (Dateihashes)',
        'database-health'=>'SQLite-Schema und Datenbankintegrität prüfen (Größenlimit)',
    ];
}
function splitJobCodes(): array
{
    return [
        'ok'=>'Prüfung erfolgreich', 'runtime-missing'=>'Erforderliche PHP-Funktionen fehlen',
        'manifest-missing'=>'Lokales Programmanifest fehlt', 'manifest-invalid'=>'Programmanifest ist ungültig',
        'manifest-pin'=>'Programmanifest und Release-Pin stimmen nicht überein',
        'program-mismatch'=>'Eine im Manifest enthaltene Programmdatei fehlt oder weicht ab',
        'program-limit'=>'Programmpaket überschreitet das Prüflimit',
        'database-missing'=>'Datenbank fehlt oder lässt sich nicht lesend öffnen',
        'database-schema'=>'Datenbankschema stimmt nicht überein', 'database-integrity'=>'SQLite meldet einen Integritätsfehler',
        'database-limit'=>'Datenbank überschreitet das Größenlimit der Hintergrundprüfung',
        'deadline'=>'Zeitbudget überschritten', 'job-error'=>'Prüfung fehlgeschlagen (keine vertraulichen Fehlerdetails protokolliert)',
        'lease-expired'=>'Worker unterbrochen oder Lease abgelaufen; erneuter Versuch erforderlich',
        'cancelled'=>'Auftrag vor seiner Ausführung abgebrochen',
    ];
}
function splitJobId(string $id): string
{
    if (preg_match('/\A[a-f0-9]{32}\z/D',$id)!==1) throw new InvalidArgumentException('Ungültiger Auftrag.');
    return $id;
}
function splitJobEqualPath(string $a,string $b): bool { return PHP_OS_FAMILY==='Windows' ? strcasecmp($a,$b)===0 : $a===$b; }
function splitJobStateDirectory(): string
{
    $root = splitRuntimeRoot();
    $private = $root . DIRECTORY_SEPARATOR . 'private';
    $state = $private . DIRECTORY_SEPARATOR . 'state';
    $path = realpath($state);
    if ($path===false || !is_dir($path) || is_link($state) || is_link($private) || !splitJobEqualPath($state,$path)) {
        throw new RuntimeException('Privates Auftragsverzeichnis nicht verfügbar.');
    }
    return $path;
}
function splitJobDatabaseFile(string $state,string $name): string
{
    if (!in_array($name,['background-jobs.sqlite','cms.sqlite','content.sqlite'],true)) throw new LogicException('Unbekannte Auftragsdatenbank.');
    $path = $state . DIRECTORY_SEPARATOR . $name;
    foreach (['','-journal','-wal','-shm'] as $suffix) {
        $candidate = $path . $suffix;
        clearstatcache(true,$candidate);
        if (is_link($candidate) || (file_exists($candidate) && (!is_file($candidate)
                || !splitJobEqualPath((string) realpath($candidate),$candidate)
                || (int)(lstat($candidate)['nlink'] ?? 0)>1))) {
            throw new RuntimeException('Unsicherer Auftragsdatenbankpfad.');
        }
    }
    return $path;
}
function splitJobTransaction(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try { $value=$work(); $db->exec('COMMIT'); return $value; }
    catch (Throwable $error) { $db->exec('ROLLBACK'); throw $error; }
}
function splitJobsDatabase(bool $create = false,bool $readOnly = false): ?PDO
{
    if ($create && $readOnly) throw new LogicException('Lesende Einrichtung unzulässig.');
    $siteId = splitSiteConfig()['site_id'];
    $file = splitJobDatabaseFile(splitJobStateDirectory(),'background-jobs.sqlite');
    if (!is_file($file) && !$create) return null;
    if (PHP_OS_FAMILY!=='Windows' && is_file($file) && ((int)fileperms($file)&0077)!==0) throw new RuntimeException('Auftragsdatenbank ist nicht privat geschützt.');
    $oldMask = umask(0077);
    try {
        $flags = $readOnly ? PDO::SQLITE_OPEN_READONLY : (PDO::SQLITE_OPEN_READWRITE | ($create ? PDO::SQLITE_OPEN_CREATE : 0));
        $db = new PDO('sqlite:' . $file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::SQLITE_ATTR_OPEN_FLAGS=>$flags]);
        $db->exec('PRAGMA foreign_keys=ON'); $db->exec('PRAGMA busy_timeout=1000');
        if (!$readOnly && $create) splitJobTransaction($db,static function()use($db,$siteId):void {
            $version = (int)$db->query('PRAGMA user_version')->fetchColumn();
            if ($version!==0) return;
            if ((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn()!==0) throw new RuntimeException('Unbekannte Auftragsdatenbank.');
            $db->exec(<<<'SQL'
CREATE TABLE queue_settings (singleton INTEGER PRIMARY KEY CHECK(singleton=1), site_id TEXT NOT NULL, enabled INTEGER NOT NULL CHECK(enabled IN (0,1)), last_worker_at INTEGER);
CREATE TABLE jobs (job_id TEXT PRIMARY KEY, site_id TEXT NOT NULL, kind TEXT NOT NULL CHECK(kind IN ('runtime-capabilities','program-integrity','database-health')),
    status TEXT NOT NULL CHECK(status IN ('queued','running','succeeded','failed','cancelled')),
    attempt INTEGER NOT NULL CHECK(attempt BETWEEN 0 AND 3), created_at INTEGER NOT NULL, queued_at INTEGER NOT NULL, updated_at INTEGER NOT NULL,
    actor_id TEXT NOT NULL, lease_token TEXT, lease_until INTEGER, result_code TEXT, result_json TEXT,
    CHECK((status='running' AND lease_token IS NOT NULL AND lease_until IS NOT NULL) OR (status<>'running' AND lease_token IS NULL AND lease_until IS NULL)));
CREATE UNIQUE INDEX one_running_job_per_site ON jobs(site_id) WHERE status='running';
CREATE UNIQUE INDEX one_active_job_per_kind ON jobs(site_id,kind) WHERE status IN ('queued','running');
CREATE INDEX queue_jobs_status ON jobs(site_id,status,queued_at,job_id);
CREATE TABLE job_attempts (job_id TEXT NOT NULL REFERENCES jobs(job_id), attempt INTEGER NOT NULL, status TEXT NOT NULL CHECK(status IN ('running','succeeded','failed')),
    started_at INTEGER NOT NULL, ended_at INTEGER, result_code TEXT, result_json TEXT, PRIMARY KEY(job_id,attempt));
PRAGMA user_version=1;
SQL);
            $db->prepare('INSERT INTO queue_settings(singleton,site_id,enabled) VALUES(1,?,0)')->execute([$siteId]);
        });
        if ((int)$db->query('PRAGMA user_version')->fetchColumn()!==1 || $db->query('SELECT site_id FROM queue_settings WHERE singleton=1')->fetchColumn()!==$siteId) {
            throw new RuntimeException('Auftragsdatenbank gehört nicht zur Instanz oder hat ein anderes Schema.');
        }
        if ($readOnly) $db->exec('PRAGMA query_only=ON');
        return $db;
    } finally { umask($oldMask); }
}
function splitJobEnabled(PDO $db): bool { return (int)$db->query('SELECT enabled FROM queue_settings WHERE singleton=1')->fetchColumn()===1; }
function splitJobAdmin(string $actor): string
{
    $siteId=splitSiteConfig()['site_id'];splitAssertAdminActor(splitCmsDatabase(),$siteId,$actor);return $siteId;
}
function splitJobAudit(string $site,string $actor,string $action,string $object,array $details=[]): void
{
    splitRecordAudit(splitCmsDatabase(),$site,$actor,'site.background_job_' . $action,'background_job',$object,$details,gmdate('Y-m-d\TH:i:s\Z'));
}
function splitJobsEnable(bool $enabled,string $actor): void
{
    $site=splitJobAdmin($actor);$db=splitJobsDatabase($enabled);
    if ($db===null) return;
    $changed=splitJobTransaction($db,static function()use($db,$enabled):bool {
        if (splitJobEnabled($db)===$enabled) return false;
        $db->prepare('UPDATE queue_settings SET enabled=? WHERE singleton=1')->execute([$enabled?1:0]);return true;
    });
    if ($changed) splitJobAudit($site,$actor,$enabled?'enabled':'disabled',$site);
}
/** Caller holds a write transaction. Expired claims are terminal until an admin explicitly retries. */
function splitJobsExpire(PDO $db,string $site,int $now): void
{
    $query=$db->prepare("SELECT job_id,attempt FROM jobs WHERE site_id=? AND status='running' AND lease_until<=?");$query->execute([$site,$now]);
    foreach ($query->fetchAll() as $row) {
        $db->prepare("UPDATE job_attempts SET status='failed',ended_at=?,result_code='lease-expired',result_json='{}' WHERE job_id=? AND attempt=? AND status='running'")
            ->execute([$now,$row['job_id'],$row['attempt']]);
        $db->prepare("UPDATE jobs SET status='failed',updated_at=?,lease_token=NULL,lease_until=NULL,result_code='lease-expired',result_json='{}' WHERE site_id=? AND job_id=? AND status='running'")
            ->execute([$now,$site,$row['job_id']]);
    }
}
function splitJobsRequireEnabled(PDO $db): void
{
    if (!splitJobEnabled($db)) throw new InvalidArgumentException('Hintergrundaufträge sind pausiert.');
}
function splitJobsEnqueue(string $kind,string $actor): string
{
    $site=splitJobAdmin($actor);
    if (!isset(splitJobKinds()[$kind])) throw new InvalidArgumentException('Nicht zugelassener Auftragstyp.');
    $db=splitJobsDatabase();if ($db===null) throw new InvalidArgumentException('Auftragswarteschlange zuerst aktivieren.');
    $id=bin2hex(random_bytes(16));$now=time();
    splitJobTransaction($db,static function()use($db,$site,$kind,$actor,$id,$now):void {
        splitJobsRequireEnabled($db);splitJobsExpire($db,$site,$now);
        $q=$db->prepare('SELECT COUNT(*) FROM jobs WHERE site_id=?');$q->execute([$site]);
        if ((int)$q->fetchColumn()>=SPLIT_JOB_LIMIT) throw new InvalidArgumentException('Auftragsverlauf voll. Abgeschlossene Aufträge archivieren und gezielt bereinigen.');
        $q=$db->prepare("SELECT 1 FROM jobs WHERE site_id=? AND kind=? AND status IN ('queued','running')");$q->execute([$site,$kind]);
        if ($q->fetchColumn()!==false) throw new InvalidArgumentException('Eine Prüfung dieses Typs ist bereits eingeplant oder läuft.');
        $db->prepare("INSERT INTO jobs(job_id,site_id,kind,status,attempt,created_at,queued_at,updated_at,actor_id) VALUES(?,?,?,'queued',0,?,?,?,?)")
            ->execute([$id,$site,$kind,$now,$now,$now,$actor]);
    });
    splitJobAudit($site,$actor,'queued',$id,['kind'=>$kind]);return $id;
}
/** Admin can restart failed/expired jobs at most twice; queued duplicates are refused. */
function splitJobsRetry(string $id,int $expectedAttempt,string $actor): void
{
    $site=splitJobAdmin($actor);splitJobId($id);
    $db=splitJobsDatabase();if ($db===null) throw new InvalidArgumentException('Auftragswarteschlange nicht verfügbar.');
    $now=time();
    splitJobTransaction($db,static function()use($db,$site,$id,$expectedAttempt,$actor,$now):void {
        splitJobsRequireEnabled($db);splitJobsExpire($db,$site,$now);
        $q=$db->prepare('SELECT kind,status,attempt FROM jobs WHERE site_id=? AND job_id=?');$q->execute([$site,$id]);$row=$q->fetch();
        if (!is_array($row) || $row['status']!=='failed' || (int)$row['attempt']!==$expectedAttempt || $expectedAttempt<1 || $expectedAttempt>=SPLIT_JOB_MAX_ATTEMPTS) {
            throw new InvalidArgumentException('Auftrag geändert, nicht wiederholbar oder Versuchslimit erreicht.');
        }
        $q=$db->prepare("SELECT 1 FROM jobs WHERE site_id=? AND kind=? AND status IN ('queued','running')");$q->execute([$site,$row['kind']]);
        if ($q->fetchColumn()!==false) throw new InvalidArgumentException('Eine Prüfung dieses Typs ist bereits aktiv.');
        $db->prepare("UPDATE jobs SET status='queued',queued_at=?,updated_at=?,actor_id=?,result_code=NULL,result_json=NULL WHERE site_id=? AND job_id=?")
            ->execute([$now,$now,$actor,$site,$id]);
    });
    splitJobAudit($site,$actor,'retried',$id,['previous_attempt'=>$expectedAttempt]);
}
function splitJobsCancel(string $id,int $expectedAttempt,string $actor): void
{
    $site=splitJobAdmin($actor);splitJobId($id);$db=splitJobsDatabase();if ($db===null) throw new InvalidArgumentException('Auftragswarteschlange nicht verfügbar.');
    $query=$db->prepare("UPDATE jobs SET status='cancelled',updated_at=?,result_code='cancelled',result_json='{}' WHERE site_id=? AND job_id=? AND status='queued' AND attempt=?");
    $query->execute([time(),$site,$id,$expectedAttempt]);
    if ($query->rowCount()!==1) throw new InvalidArgumentException('Nur unveränderte wartende Aufträge können abgebrochen werden.');
    splitJobAudit($site,$actor,'cancelled',$id);
}
/** A local operator command, never a web endpoint. One running claim per site. */
function splitJobsClaim(PDO $db,string $site,int $now): ?array
{
    return splitJobTransaction($db,static function()use($db,$site,$now):?array {
        if (!splitJobEnabled($db)) return null;
        $db->prepare('UPDATE queue_settings SET last_worker_at=? WHERE singleton=1')->execute([$now]);
        splitJobsExpire($db,$site,$now);
        $q=$db->prepare("SELECT 1 FROM jobs WHERE site_id=? AND status='running'");$q->execute([$site]);if($q->fetchColumn()!==false)return null;
        $q=$db->prepare("SELECT job_id,kind,attempt FROM jobs WHERE site_id=? AND status='queued' AND attempt<? ORDER BY queued_at,job_id LIMIT 1");
        $q->execute([$site,SPLIT_JOB_MAX_ATTEMPTS]);$job=$q->fetch();if(!is_array($job))return null;
        $attempt=(int)$job['attempt']+1;$token=bin2hex(random_bytes(32));$until=$now+SPLIT_JOB_LEASE_SECONDS;
        $db->prepare("UPDATE jobs SET status='running',attempt=?,updated_at=?,lease_token=?,lease_until=? WHERE site_id=? AND job_id=?")
            ->execute([$attempt,$now,$token,$until,$site,$job['job_id']]);
        $db->prepare("INSERT INTO job_attempts(job_id,attempt,status,started_at) VALUES(?,?,'running',?)")->execute([$job['job_id'],$attempt,$now]);
        return ['job_id'=>$job['job_id'],'kind'=>$job['kind'],'attempt'=>$attempt,'lease_token'=>$token,'lease_until'=>$until];
    });
}
function splitJobResult(bool $ok,string $code,array $metrics=[]): array
{
    $numeric=['php_version_id','extensions_present','extensions_required','program_files','program_bytes','mismatches','cms_schema','content_schema','cms_bytes','content_bytes'];
    $booleans=['cms_integrity','content_integrity'];
    if (!isset(splitJobCodes()[$code]) || $ok!==($code==='ok')) throw new LogicException('Ungültiges Prüfresultat.');
    foreach ($metrics as $key=>$value) {
        if ((!in_array($key,$numeric,true) || !is_int($value) || $value<0) && (!in_array($key,$booleans,true) || !is_bool($value))) throw new LogicException('Nicht zugelassener Ergebniswert.');
    }
    return ['ok'=>$ok,'code'=>$code,'metrics'=>$metrics];
}
/** Fencing token and attempt must still belong to the unexpired current claim. */
function splitJobsFinish(PDO $db,string $site,array $job,array $result,int $now): bool
{
    $result=splitJobResult($result['ok'],$result['code'],$result['metrics']);
    return splitJobTransaction($db,static function()use($db,$site,$job,$result,$now):bool {
        splitJobsExpire($db,$site,$now);
        $status=$result['ok']?'succeeded':'failed';$json=json_encode($result['metrics'],JSON_THROW_ON_ERROR);
        $q=$db->prepare("UPDATE jobs SET status=?,updated_at=?,lease_token=NULL,lease_until=NULL,result_code=?,result_json=? WHERE site_id=? AND job_id=? AND status='running' AND attempt=? AND lease_token=? AND lease_until>?");
        $q->execute([$status,$now,$result['code'],$json,$site,$job['job_id'],$job['attempt'],$job['lease_token'],$now]);
        if ($q->rowCount()!==1) return false;
        $db->prepare('UPDATE job_attempts SET status=?,ended_at=?,result_code=?,result_json=? WHERE job_id=? AND attempt=? AND status=\'running\'')
            ->execute([$status,$now,$result['code'],$json,$job['job_id'],$job['attempt']]);return true;
    });
}
/** Explicit cleanup only of one terminal job; preserve active and recent history by default. */
function splitJobsRemoveTerminal(string $id,int $expectedAttempt,string $actor):void
{
    $site=splitJobAdmin($actor);splitJobId($id);$db=splitJobsDatabase();if($db===null)throw new InvalidArgumentException('Auftragswarteschlange nicht verfügbar.');
    splitJobTransaction($db,static function()use($db,$site,$id,$expectedAttempt):void{
        $q=$db->prepare("SELECT 1 FROM jobs WHERE site_id=? AND job_id=? AND attempt=? AND status IN ('succeeded','failed','cancelled')");$q->execute([$site,$id,$expectedAttempt]);
        if($q->fetchColumn()===false)throw new InvalidArgumentException('Nur unveränderte abgeschlossene Aufträge können bereinigt werden.');
        $db->prepare('DELETE FROM job_attempts WHERE job_id=?')->execute([$id]);$db->prepare('DELETE FROM jobs WHERE site_id=? AND job_id=?')->execute([$site,$id]);
    });splitJobAudit($site,$actor,'removed',$id,['attempt'=>$expectedAttempt]);
}
function splitJobsOverview(?PDO $db,string $site,int $now,int $page=1): array
{
    if ($page<1 || $page>10) throw new InvalidArgumentException('Ungültige Auftragsseite.');
    if ($db===null) return ['configured'=>false,'enabled'=>false,'last_worker_at'=>null,'counts'=>[],'items'=>[],'page'=>1,'pages'=>1];
    $settings=$db->query('SELECT enabled,last_worker_at FROM queue_settings WHERE singleton=1')->fetch();
    $statusSql="CASE WHEN status='running' AND lease_until<=:now THEN 'interrupted' ELSE status END";
    $q=$db->prepare('SELECT ' . $statusSql . ' AS current_status,COUNT(*) AS amount FROM jobs WHERE site_id=:site GROUP BY current_status');
    $q->execute(['now'=>$now,'site'=>$site]);$counts=[];foreach($q->fetchAll() as $row)$counts[$row['current_status']]=(int)$row['amount'];
    $q=$db->prepare('SELECT job_id,kind,' . $statusSql . ' AS status,attempt,created_at,queued_at,updated_at,lease_until,result_code,result_json FROM jobs WHERE site_id=:site '
        . "ORDER BY CASE WHEN status IN ('queued','running') THEN 0 ELSE 1 END,updated_at DESC,job_id DESC LIMIT 50 OFFSET " . (($page-1)*50));
    $q->execute(['now'=>$now,'site'=>$site]);$items=$q->fetchAll();$attempts=[];
    if($items!==[]){
        $ids=array_column($items,'job_id');$placeholders=implode(',',array_fill(0,count($ids),'?'));
        $q=$db->prepare('SELECT a.job_id,a.attempt,a.status,a.started_at,a.ended_at,a.result_code,a.result_json FROM job_attempts a JOIN jobs j ON j.job_id=a.job_id WHERE j.site_id=? AND a.job_id IN (' . $placeholders . ') ORDER BY a.attempt DESC');
        $q->execute([$site,...$ids]);foreach($q->fetchAll() as $row)$attempts[$row['job_id']][]=$row;
    }
    foreach($items as &$row)$row['attempts']=$attempts[$row['job_id']]??[];unset($row);
    return ['configured'=>true,'enabled'=>(bool)$settings['enabled'],'last_worker_at'=>$settings['last_worker_at'],'counts'=>$counts,'items'=>$items,'page'=>$page,'pages'=>max(1,(int)ceil(array_sum($counts)/50))];
}
