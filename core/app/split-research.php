<?php
declare(strict_types=1);

require_once __DIR__ . '/split-runtime.php';

/** Private editorial notebook; never opened by a public content reader. */
function splitResearchDatabase(bool $create): ?PDO
{
    $state = splitRuntimeRoot() . '/private/state';
    $path = $state . '/editorial-research.sqlite';
    if (is_link($state) || !is_dir($state) || is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('Privater Recherchespeicher nicht verfügbar.');
    }
    if (!file_exists($path) && !$create) return null;
    $mask=umask(0077);
    try {
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    } finally {umask($mask);}
    if (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0077) !== 0) {
        throw new RuntimeException('Recherchespeicher ist nicht privat.');
    }
    $db->exec('PRAGMA busy_timeout=5000');
    $schema=(int)$db->query('PRAGMA user_version')->fetchColumn();
    if ($schema===0 && $create) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $schema=(int)$db->query('PRAGMA user_version')->fetchColumn();
            if($schema===0){
                if((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn()!==0)throw new RuntimeException('Ungültiger Recherchespeicher.');
                $db->exec('CREATE TABLE research_versions (site_id TEXT NOT NULL, content_id TEXT NOT NULL, revision INTEGER NOT NULL, notes TEXT NOT NULL, links TEXT NOT NULL, questions TEXT NOT NULL, author_id TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY(site_id,content_id,revision)); PRAGMA user_version=1');
                $schema=1;
            }
            $db->exec('COMMIT');
        }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    }
    if($schema!==1)throw new RuntimeException('Nicht unterstützte Recherchespeicher-Version.');
    return $db;
}

/** All access is site- and content-bound, by a current CMS editor/admin account. */
function splitResearchContent(array $user, string $id): ?array
{
    if (!in_array($user['role_key']??null,['admin','editor'],true) || preg_match('/\A[a-f0-9]{32}\z/D',$id)!==1) return null;
    $site=splitSiteInstance()['site_id'];splitAssertContentActor(splitCmsDatabase(),$site,$user['user_id']);
    $q=splitContentDatabase()->prepare('SELECT v.title FROM content_items i JOIN content_versions v ON v.site_id=i.site_id AND v.content_id=i.content_id WHERE i.site_id=? AND i.content_id=? AND i.deleted_at IS NULL ORDER BY v.version_no DESC LIMIT 1');
    $q->execute([$site,$id]);$row=$q->fetch();return is_array($row)?$row:null;
}

function splitResearchRead(?PDO $db,string $site,string $id): array
{
    $empty=['revision'=>0,'notes'=>'','links'=>'','questions'=>'','updated_at'=>null];
    if($db===null)return $empty;
    $q=$db->prepare('SELECT revision,notes,links,questions,updated_at FROM research_versions WHERE site_id=? AND content_id=? ORDER BY revision DESC LIMIT 1');
    $q->execute([$site,$id]);$row=$q->fetch();return is_array($row)?$row:$empty;
}

function splitResearchSave(array $user,string $id,int $expected,array $input): void
{
    if(splitResearchContent($user,$id)===null)throw new InvalidArgumentException('Inhalt nicht verfügbar.');
    foreach(['notes','links','questions'] as $field){
        if(!is_string($input[$field]??null)||strlen($input[$field])>100000||!mb_check_encoding($input[$field],'UTF-8')||str_contains($input[$field],"\0"))throw new InvalidArgumentException('Recherchetext fehlt oder ist zu groß.');
    }
    $site=splitSiteInstance()['site_id'];$db=splitResearchDatabase(true);
    $db->exec('BEGIN IMMEDIATE');
    try{
        $current=splitResearchRead($db,$site,$id);
        if((int)$current['revision']!==$expected)throw new InvalidArgumentException('Die Recherche wurde zwischenzeitlich geändert. Bitte neu laden.');
        if($current['notes']!==$input['notes'] || $current['links']!==$input['links'] || $current['questions']!==$input['questions']){
            $q=$db->prepare('INSERT INTO research_versions VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([$site,$id,$expected+1,$input['notes'],$input['links'],$input['questions'],$user['user_id'],gmdate('Y-m-d\TH:i:s\Z')]);
        }
        $db->exec('COMMIT');
    }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
}
