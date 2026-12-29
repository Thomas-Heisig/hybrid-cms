<?php
declare(strict_types=1);

require_once __DIR__ . '/split-runtime.php';
require_once __DIR__ . '/split-initialize.php';
require_once __DIR__ . '/split-owner-bootstrap.php';

const SPLIT_WEB_SETUP_GRANT = 'web-setup.json';
const SPLIT_WEB_SETUP_LEDGER = 'web-setup-attempts.json';
const SPLIT_WEB_SETUP_JOURNAL = 'web-setup-journal.json';
const SPLIT_WEB_SETUP_COMPLETE = 'web-setup-complete.json';
const SPLIT_WEB_SETUP_LOCK = '.web-setup.lock';
const SPLIT_WEB_SETUP_MAX_SECONDS = 7200;
const SPLIT_WEB_SETUP_LEASE_SECONDS = 900;
const SPLIT_WEB_SETUP_MAX_ATTEMPTS = 12;

/** Physical public root, not a configurable or client-supplied install path. */
function splitWebSetupSamePath(string $actual, string $expected): bool
{
    return PHP_OS_FAMILY === 'Windows' ? strcasecmp(str_replace('\\','/',$actual), str_replace('\\','/',$expected)) === 0 : $actual === $expected;
}

function splitWebSetupRegularDirectory(string $path): bool
{
    clearstatcache(true, $path);
    $actual = realpath($path);
    return $actual !== false && !is_link($path) && is_dir($path) && splitWebSetupSamePath($actual,$path);
}

function splitWebSetupRegularFile(string $path, bool $private = false): bool
{
    clearstatcache(true,$path);
    $actual=realpath($path);
    if ($actual===false || is_link($path) || !is_file($path) || !is_readable($path)
        || !splitWebSetupSamePath($actual,$path)) return false;
    return !$private || PHP_OS_FAMILY==='Windows' || (($mode=fileperms($path))!==false && ($mode & 0077)===0);
}

function splitWebSetupExists(string $path): bool
{
    clearstatcache(true,$path);
    return file_exists($path) || is_link($path);
}

function splitWebSetupRoot(): ?array
{
    $root=realpath(dirname(__DIR__,2));
    if ($root===false || !splitWebSetupRegularDirectory($root)) return null;
    $paths=['root'=>$root,'public'=>$root.'/public','core'=>$root.'/core','private'=>$root.'/private',
        'config'=>$root.'/private/config','state'=>$root.'/private/state',
        'content'=>$root.'/content-data','site'=>$root.'/content-data/site-config'];
    foreach($paths as $path) if(!splitWebSetupRegularDirectory($path)) return null;
    $doc=$_SERVER['DOCUMENT_ROOT']??null;$script=$_SERVER['SCRIPT_FILENAME']??null;
    $configured=getenv('CMS_INSTANCE_ROOT');
    if(!is_string($doc)||!is_string($script)||!splitWebSetupRegularDirectory(rtrim($doc,'/\\'))
        || !splitWebSetupSamePath((string)realpath($doc),(string)realpath($paths['public']))
        || !splitWebSetupRegularFile($paths['public'].'/setup.php')
        || !splitWebSetupRegularFile($script)
        || !splitWebSetupSamePath($script,$paths['public'].'/setup.php')
        || (is_string($configured)&&$configured!==''&&!splitWebSetupSamePath((string)realpath($configured),$root))) return null;
    // Refuse a public filesystem link that could bypass the sibling layout.
    $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($paths['public'],FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach($entries as $entry) {
        if($entry->isLink()||(!$entry->isDir()&&!$entry->isFile())
            || !splitWebSetupSamePath((string)$entry->getRealPath(),$entry->getPathname())) return null;
    }
    if(PHP_OS_FAMILY!=='Windows') foreach(['private','config','state','site'] as $name){
        $mode=fileperms($paths[$name]);
        if($mode===false||($mode&0022)!==0)return null;
    }
    return $paths;
}

function splitWebSetupHostValid(mixed $host): bool
{
    return is_string($host)&&strlen($host)<=253
        && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D',$host)===1
        && filter_var($host,FILTER_VALIDATE_IP)===false;
}

function splitWebSetupReadJson(string $path, int $max = 8192): ?array
{
    if(!splitWebSetupRegularFile($path,true))return null;
    $bytes=@file_get_contents($path,false,null,0,$max+1);
    if(!is_string($bytes)||strlen($bytes)>$max)return null;
    try{$data=json_decode($bytes,true,12,JSON_THROW_ON_ERROR);return is_array($data)?$data:null;}
    catch(JsonException){return null;}
}

function splitWebSetupGrant(array $paths, int $now): ?array
{
    $cfg=splitWebSetupReadJson($paths['config'].'/'.SPLIT_WEB_SETUP_GRANT,2048);
    $keys=['schema','host','site_id','provision_id','token_sha256','issued_at','expires_at'];
    if($cfg===null||count($cfg)!==count($keys)||array_diff($keys,array_keys($cfg))!==[]
        ||$cfg['schema']!==1||!splitWebSetupHostValid($cfg['host'])
        ||!is_string($cfg['site_id'])||preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D',$cfg['site_id'])!==1
        ||!is_string($cfg['provision_id'])||preg_match('/\A[a-f0-9]{32}\z/D',$cfg['provision_id'])!==1
        ||!is_string($cfg['token_sha256'])||preg_match('/\A[a-f0-9]{64}\z/D',$cfg['token_sha256'])!==1
        ||!is_int($cfg['issued_at'])||!is_int($cfg['expires_at'])||$cfg['issued_at']<0||$cfg['issued_at']>$now
        ||$cfg['expires_at']<=$now||$cfg['expires_at']<=$cfg['issued_at']
        ||$cfg['expires_at']-$cfg['issued_at']>SPLIT_WEB_SETUP_MAX_SECONDS)return null;
    // Server TLS only. No proxy/client forwarding headers or loopback exception.
    if(!splitOwnerBootstrapHttps()||($_SERVER['HTTP_HOST']??null)!==$cfg['host']
        ||($_SERVER['SERVER_NAME']??null)!==$cfg['host'])return null;
    return $cfg;
}

function splitWebSetupAllowedEntries(string $directory, array $files, array $directories=[]): bool
{
    foreach(new FilesystemIterator($directory,FilesystemIterator::SKIP_DOTS) as $entry){
        $name=$entry->getFilename();$path=$entry->getPathname();
        if(in_array($name,$files,true)&&splitWebSetupRegularFile($path))continue;
        if(in_array($name,$directories,true)&&splitWebSetupRegularDirectory($path))continue;
        return false;
    }
    return true;
}

function splitWebSetupStage(array $paths,array $grant): string
{
    return $paths['config'].'/.web-setup-stage-'.$grant['provision_id'];
}

/** Fixed paths, site configuration last; no caller or journal can choose a target. */
function splitWebSetupTargets(): array
{
    return ['private/state/cms.sqlite'=>'state/cms.sqlite','private/state/content.sqlite'=>'state/content.sqlite',
        'content-data/content/cms/media-catalog.json'=>'media-catalog.json',
        'content-data/site-config/theme-selection.json'=>'theme-selection.json',
        'content-data/site-config/site.json'=>'site.json'];
}

function splitWebSetupFileDigest(string $path): string
{
    if(!splitWebSetupRegularFile($path,true)||filesize($path)>64*1024*1024)
        throw new RuntimeException('Vorbereitete Datei nicht verfügbar.');
    $digest=hash_file('sha256',$path);
    if(!is_string($digest))throw new RuntimeException('Vorbereitete Datei nicht lesbar.');
    return $digest;
}

function splitWebSetupOwnLink(string $source,string $target): bool
{
    if(!splitWebSetupRegularFile($source,true)||!splitWebSetupRegularFile($target,true))return false;
    $a=stat($source);$b=stat($target);
    // On systems without reliable inode identity the capability probe fails
    // closed; an equal hash alone is not proof of ownership of an existing file.
    return is_array($a)&&is_array($b)&&$a['ino']!==0&&$a['ino']===$b['ino']
        &&$a['dev']===$b['dev']&&$a['nlink']>=2&&$b['nlink']>=2;
}

function splitWebSetupJournal(array $paths,array $grant): ?array
{
    $path=$paths['config'].'/'.SPLIT_WEB_SETUP_JOURNAL;
    if(!splitWebSetupExists($path))return null;
    $j=splitWebSetupReadJson($path);$targets=splitWebSetupTargets();$stage=splitWebSetupStage($paths,$grant);
    if($j===null||count($j)!==3||($j['schema']??null)!==1||($j['provision_id']??null)!==$grant['provision_id']
        ||!is_array($j['files']??null)||array_keys($j['files'])!==array_keys($targets)
        ||!splitWebSetupRegularDirectory($stage)||!splitWebSetupRegularDirectory($stage.'/state'))
        throw new RuntimeException('Vorbereitungsjournal ungültig.');
    foreach($targets as $target=>$relative){
        $source=$stage.'/'.$relative;$actual=$paths['root'].'/'.$target;
        if(!is_string($j['files'][$target])||preg_match('/\A[a-f0-9]{64}\z/D',$j['files'][$target])!==1
            ||!hash_equals($j['files'][$target],splitWebSetupFileDigest($source))
            ||(splitWebSetupExists($actual)&&(!splitWebSetupOwnLink($source,$actual)
                ||!hash_equals($j['files'][$target],splitWebSetupFileDigest($actual)))))
            throw new RuntimeException('Vorbereitung oder vorhandene Zieldatei wurde geändert.');
    }
    return $j;
}

/** The address is fixed. Before a journal exists no media folder is allowed;
 * during publication/recovery only the reserved empty directories and the
 * journal-verified owned catalog may exist. Never accept old media content. */
function splitWebSetupMediaLayout(array $paths,bool $journaled): bool
{
    $content=$paths['content'].'/content';$cms=$content.'/cms';
    if(!splitWebSetupExists($content))return true;
    if(!$journaled||!splitWebSetupRegularDirectory($content)
        ||!splitWebSetupAllowedEntries($content,[],['cms']))return false;
    if(PHP_OS_FAMILY!=='Windows'&&(($mode=fileperms($content))===false||($mode&0022)!==0))return false;
    if(!splitWebSetupExists($cms))return true;
    if(!splitWebSetupRegularDirectory($cms)
        ||!splitWebSetupAllowedEntries($cms,['media-catalog.json']))return false;
    // The catalog itself, if present, was verified as an owned hardlink by
    // splitWebSetupJournal(), not merely a matching filename.
    return PHP_OS_FAMILY==='Windows'||(($mode=fileperms($cms))!==false&&($mode&0022)===0);
}

function splitWebSetupPrepareMediaDirectories(array $paths): void
{
    $content=$paths['content'].'/content';$cms=$content.'/cms';
    if(!splitWebSetupMediaLayout($paths,true))throw new RuntimeException('Vorhandener Medienbestand wird nicht ersetzt.');
    foreach([$content,$cms] as $directory){
        if(!splitWebSetupExists($directory)&&!@mkdir($directory,0700))
            throw new RuntimeException('Neues privates Medienverzeichnis konnte nicht erstellt werden.');
        if(!splitWebSetupRegularDirectory($directory))throw new RuntimeException('Medienpfad wurde geändert.');
    }
    if(!splitWebSetupMediaLayout($paths,true))throw new RuntimeException('Medienpfad wurde geändert.');
}

/** Never offer a setup/reset path for existing content, configuration or accounts. */
function splitWebSetupInspect(array $paths,array $grant): ?array
{
    if(splitWebSetupExists($paths['site'].'/site.json')
        ||splitWebSetupExists($paths['config'].'/'.SPLIT_WEB_SETUP_COMPLETE))return null;
    try{$journal=splitWebSetupJournal($paths,$grant);}catch(Throwable){return null;}
    $protection=['.htaccess','.gitkeep'];
    $stageName=basename(splitWebSetupStage($paths,$grant));
    if(!splitWebSetupAllowedEntries($paths['private'],$protection,['config','state'])
        ||!splitWebSetupAllowedEntries($paths['content'],$protection,$journal===null?['site-config']:['site-config','content'])
        ||!splitWebSetupMediaLayout($paths,$journal!==null)
        ||!splitWebSetupAllowedEntries($paths['config'],array_merge($protection,
            [SPLIT_WEB_SETUP_GRANT,SPLIT_WEB_SETUP_LEDGER,SPLIT_WEB_SETUP_LOCK,SPLIT_WEB_SETUP_JOURNAL]),
            $journal===null?[]:[$stageName])
        ||!splitWebSetupAllowedEntries($paths['state'],array_merge($protection,['.split-databases.lock'],
            $journal===null?[]:['cms.sqlite','content.sqlite']))
        ||!splitWebSetupAllowedEntries($paths['site'],array_merge($protection,$journal===null?[]:['theme-selection.json'])))return null;
    return ['journal'=>$journal];
}

function splitWebSetupCapabilities(array $paths): array
{
    $sqlite = splitSqliteCapabilities();
    return ['PHP 8.3 oder neuer'=>PHP_VERSION_ID>=80300,'SQLite (PDO) mindestens '.SPLIT_SQLITE_MINIMUM=>$sqlite['available']&&$sqlite['version_ready'],
        'SQLite JSON (Publikationsschutz)'=>$sqlite['json'],'SQLite UPSERT (Einrichtung und Redaktion)'=>$sqlite['upsert'],
        'SQLite Fensterfunktionen und Fremdschlüssel'=>$sqlite['window']&&$sqlite['foreign_keys'],
        'UTF-8 und Sitzungen'=>extension_loaded('mbstring')&&extension_loaded('session'),
        'Dateisystem und Sperren'=>function_exists('link')&&function_exists('flock')&&function_exists('hash_file')
             &&is_writable($paths['config'])&&is_writable($paths['state'])&&is_writable($paths['site'])];
}

/** No shells, external requests or credentials; verify exclusive linking and
 * identity across both target directories before preparing any account. */
function splitWebSetupProbe(array $paths): void
{
    $name='.web-setup-probe-'.bin2hex(random_bytes(12));
    $source=$paths['config'].'/'.$name;$links=[$paths['state'].'/'.$name,$paths['site'].'/'.$name];
    $made=[];
    try{
        splitWebSetupWriteExclusive($source,'hybrid-setup-probe');$made[]=$source;
        foreach($links as $link){
            if(!@link($source,$link))throw new RuntimeException('Dateisystem-Probe fehlgeschlagen.');
            $made[]=$link;
            if(!splitWebSetupOwnLink($source,$link))throw new RuntimeException('Dateisystem-Identität nicht bestätigt.');
        }
    }finally{
        foreach(array_reverse($made) as $file)if(splitWebSetupRegularFile($file,true))@unlink($file);
    }
}

function splitWebSetupWriteExclusive(string $path,string $bytes): void
{
    $mask=umask(0077);
    try{
        $f=@fopen($path,'xb');if($f===false)throw new RuntimeException('Datei ist bereits vorhanden oder nicht schreibbar.');
        try{
            if(fwrite($f,$bytes)!==strlen($bytes)||!fflush($f))throw new RuntimeException('Datei konnte nicht vollständig geschrieben werden.');
            if(function_exists('fsync')&&!fsync($f))throw new RuntimeException('Datei konnte nicht dauerhaft gespeichert werden.');
        }finally{fclose($f);}
        if(PHP_OS_FAMILY!=='Windows'&&!chmod($path,0600))throw new RuntimeException('Dateischutz konnte nicht gesetzt werden.');
    }finally{umask($mask);}
}

function splitWebSetupJson(array $value): string
{
    return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
}

function splitWebSetupLedger(array $paths,array $grant): array
{
    $path=$paths['config'].'/'.SPLIT_WEB_SETUP_LEDGER;
    if(!splitWebSetupExists($path))return ['schema'=>1,'provision_id'=>$grant['provision_id'],'attempts'=>0,'lease_sha256'=>null,'lease_expires'=>0];
    $l=splitWebSetupReadJson($path,2048);
    if($l===null||count($l)!==5||($l['schema']??null)!==1||($l['provision_id']??null)!==$grant['provision_id']
        ||!is_int($l['attempts']??null)||$l['attempts']<0||$l['attempts']>SPLIT_WEB_SETUP_MAX_ATTEMPTS
        ||!array_key_exists('lease_sha256',$l)||($l['lease_sha256']!==null&&(!is_string($l['lease_sha256'])
            ||preg_match('/\A[a-f0-9]{64}\z/D',$l['lease_sha256'])!==1))
        ||!is_int($l['lease_expires']??null)||$l['lease_expires']<0||$l['lease_expires']>$grant['expires_at'])
        throw new RuntimeException('Einrichtungsfreigabe nicht verfügbar.');
    return $l;
}

function splitWebSetupStoreLedger(array $paths,array $ledger): void
{
    $target=$paths['config'].'/'.SPLIT_WEB_SETUP_LEDGER;
    if(splitWebSetupExists($target)&&!splitWebSetupRegularFile($target,true))
        throw new RuntimeException('Einrichtungsfreigabe wurde geändert.');
    $temporary=$paths['config'].'/.web-setup-ledger-'.bin2hex(random_bytes(12)).'.tmp';
    try{splitWebSetupWriteExclusive($temporary,splitWebSetupJson($ledger));
        if(!@rename($temporary,$target))throw new RuntimeException('Einrichtungsfreigabe konnte nicht gespeichert werden.');
    }finally{if(splitWebSetupRegularFile($temporary,true))@unlink($temporary);}
}

function splitWebSetupLock(string $path,callable $work): mixed
{
    if(splitWebSetupExists($path)&&!splitWebSetupRegularFile($path,true))throw new RuntimeException('Einrichtungssperre nicht verfügbar.');
    $mask=umask(0077);
    try{$f=@fopen($path,'c+b');}finally{umask($mask);}
    if($f===false)throw new RuntimeException('Einrichtungssperre nicht verfügbar.');
    try{
        if(!splitWebSetupRegularFile($path,true)||!flock($f,LOCK_EX|LOCK_NB))
            throw new RuntimeException('Eine Einrichtung läuft bereits.');
        return $work();
    }finally{flock($f,LOCK_UN);fclose($f);}
}

function splitWebSetupLeaseValid(array $paths,array $grant,mixed $lease): bool
{
    if(!is_string($lease)||preg_match('/\A[a-f0-9]{64}\z/D',$lease)!==1)return false;
    $ledger=splitWebSetupLedger($paths,$grant);
    return $ledger['lease_expires']>time()&&is_string($ledger['lease_sha256'])
        &&hash_equals($ledger['lease_sha256'],hash('sha256',$lease));
}

/** Rate-limited across sessions, not merely a cookie or IP address. */
function splitWebSetupAuthorize(array $paths,array $grant,string $key): array
{
    return splitWebSetupLock($paths['config'].'/'.SPLIT_WEB_SETUP_LOCK,static function()use($paths,$grant,$key):array{
        $current=splitWebSetupGrant($paths,time());
        if($current!==$grant||splitWebSetupInspect($paths,$grant)===null)return ['status'=>'unavailable'];
        $ledger=splitWebSetupLedger($paths,$grant);
        if($ledger['attempts']>=SPLIT_WEB_SETUP_MAX_ATTEMPTS)return ['status'=>'limited'];
        $ledger['attempts']++;
        if(preg_match('/\A[a-f0-9]{64}\z/D',$key)!==1||!hash_equals($grant['token_sha256'],hash('sha256',$key))){
            splitWebSetupStoreLedger($paths,$ledger);return ['status'=>'denied'];
        }
        // A live lease belongs to one browser. An expired, unfinished lease may
        // be reclaimed with the still-valid grant; installation itself is once.
        if($ledger['lease_expires']>time()&&$ledger['lease_sha256']!==null){
            splitWebSetupStoreLedger($paths,$ledger);return ['status'=>'busy'];
        }
        $lease=bin2hex(random_bytes(32));$ledger['lease_sha256']=hash('sha256',$lease);
        $ledger['lease_expires']=min(time()+SPLIT_WEB_SETUP_LEASE_SECONDS,$grant['expires_at']);
        splitWebSetupStoreLedger($paths,$ledger);
        return ['status'=>'authorized','lease'=>$lease];
    });
}

/** Only the reserved candidate filenames are removed; unknown entries never
 * trigger recursive deletion. A hard crash before journal creation is inert. */
function splitWebSetupCleanupStage(string $stage): void
{
    if(!splitWebSetupRegularDirectory($stage))return;
    foreach(['state/cms.sqlite','state/content.sqlite','state/.split-databases.lock','media-catalog.json','theme-selection.json','site.json'] as $name){
        $file=$stage.'/'.$name;if(splitWebSetupRegularFile($file,true))@unlink($file);
    }
    if(splitWebSetupRegularDirectory($stage.'/state'))@rmdir($stage.'/state');
    @rmdir($stage);
}

function splitWebSetupFields(array $grant,array $input): array
{
    foreach(['site_id','site_name','language','theme_id','login_name','display_name','password','confirmation'] as $field)
        if(!is_string($input[$field]??null))throw new InvalidArgumentException('Eingaben prüfen.');
    if($input['site_id']!==$grant['site_id']||trim($input['site_name'])===''||strlen($input['site_name'])>120
        ||!mb_check_encoding($input['site_name'],'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$input['site_name'])
        ||!in_array($input['language'],['de','en'],true)
        ||!isset(splitSelectableThemeCatalog()[$input['theme_id']])
        ||!splitOwnerAccountFieldsValid($input['login_name'],$input['display_name'],$input['password'],$input['confirmation']))
        throw new InvalidArgumentException('Website, Theme, Login und Kennwort prüfen.');
    return ['schema_version'=>1,'site_id'=>$grant['site_id'],'site_key'=>$grant['site_id'],
        'site_name'=>trim($input['site_name']),'language'=>$input['language'],'public_base_url'=>'https://'.$grant['host'].'/'];
}

function splitWebSetupPrepare(array $paths,array $grant,array $input): array
{
    $site=splitWebSetupFields($grant,$input);$stage=splitWebSetupStage($paths,$grant);$made=false;
    try{
        if(!@mkdir($stage,0700))throw new RuntimeException('Neue private Vorbereitung nicht verfügbar.');
        $made=true;
        if(!mkdir($stage.'/state',0700))throw new RuntimeException('Private Vorbereitung konnte nicht angelegt werden.');
        $mask=umask(0077);
        try{splitInitializeDatabaseDirectory((string)realpath($stage.'/state'),false);}finally{umask($mask);}
        $cms=new PDO('sqlite:'.$stage.'/state/cms.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $cms->exec('PRAGMA foreign_keys=ON');splitInitializeSiteRecord($cms,$site);
        $now=gmdate('Y-m-d\TH:i:s\Z');$cms->exec('BEGIN IMMEDIATE');
        try{
            $actor=splitOwnerInsertFirstAdmin($cms,$site['site_id'],$input['login_name'],$input['display_name'],$input['password'],$now);
            splitRecordAudit($cms,$site['site_id'],$actor,'auth.web_setup_complete','user',$actor,[],$now);
            $cms->exec('COMMIT');
        }catch(Throwable $error){try{$cms->exec('ROLLBACK');}catch(Throwable){}throw $error;}
        $cms=null;
        splitWebSetupWriteExclusive($stage.'/media-catalog.json',splitFreshMediaCatalogBytes($site));
        splitWebSetupWriteExclusive($stage.'/site.json',splitWebSetupJson($site));
        splitWebSetupWriteExclusive($stage.'/theme-selection.json',splitThemeStateJson(['theme_id'=>$input['theme_id'],
            'previous_theme_id'=>null,'activated_at'=>$now,'actor_id'=>$actor,'pending_change'=>null],$site['site_id']));
        $files=[];foreach(splitWebSetupTargets() as $target=>$relative)$files[$target]=splitWebSetupFileDigest($stage.'/'.$relative);
        $journal=['schema'=>1,'provision_id'=>$grant['provision_id'],'files'=>$files];
        splitWebSetupWriteExclusive($paths['config'].'/'.SPLIT_WEB_SETUP_JOURNAL,splitWebSetupJson($journal));
        return $journal;
    }catch(Throwable $error){
        // Never erase a stage once any durable publication journal exists.
        if($made&&!splitWebSetupExists($paths['config'].'/'.SPLIT_WEB_SETUP_JOURNAL))splitWebSetupCleanupStage($stage);
        throw $error;
    }
}

/** Exclusive hardlink publication; site.json last is the ordinary runtime's readiness gate. */
function splitWebSetupPublish(array $paths,array $grant,array $journal): void
{
    $stage=splitWebSetupStage($paths,$grant);
    foreach(splitWebSetupTargets() as $target=>$relative){
        $source=$stage.'/'.$relative;$destination=$paths['root'].'/'.$target;
        if($relative==='media-catalog.json')splitWebSetupPrepareMediaDirectories($paths);
        if(!hash_equals($journal['files'][$target],splitWebSetupFileDigest($source)))throw new RuntimeException('Vorbereitung geändert.');
        if(!splitWebSetupExists($destination)&&!@link($source,$destination))throw new RuntimeException('Zieldatei konnte nicht sicher angelegt werden.');
        if(!splitWebSetupOwnLink($source,$destination)||!hash_equals($journal['files'][$target],splitWebSetupFileDigest($destination)))
            throw new RuntimeException('Vorhandene Zieldatei wird nicht ersetzt.');
    }
}

function splitWebSetupFinish(array $paths,array $grant,string $lease,array $input,bool $resume): string
{
    return splitWebSetupLock($paths['config'].'/'.SPLIT_WEB_SETUP_LOCK,static function()use($paths,$grant,$lease,$input,$resume):string{
        if(splitWebSetupGrant($paths,time())!==$grant||!splitWebSetupLeaseValid($paths,$grant,$lease)
            ||splitWebSetupInspect($paths,$grant)===null)return 'unavailable';
        // Same lock as the trusted CLI schema initializer; no competing writer
        // can create initial databases unseen during publication.
        return splitWebSetupLock($paths['state'].'/.split-databases.lock',static function()use($paths,$grant,$input,$resume):string{
            $state=splitWebSetupInspect($paths,$grant);
            if($state===null||splitWebSetupGrant($paths,time())!==$grant)return 'unavailable';
            if(in_array(false,splitWebSetupCapabilities($paths),true))throw new RuntimeException('Der Host erfüllt die Voraussetzungen nicht.');
            splitWebSetupProbe($paths);
            $journal=$state['journal'];
            if(($journal!==null)!==$resume)return 'resume_required';
            $journal??=splitWebSetupPrepare($paths,$grant,$input);
            // Once publication starts, the durable, verified journal permits a
            // retry of owned links only. The site configuration is last.
            splitWebSetupPublish($paths,$grant,$journal);
            // The site is now fully installed. Even if cleanup is interrupted,
            // site.json/accounts make this route unavailable forever.
            $config=$paths['config'];
            try{
                splitWebSetupWriteExclusive($config.'/'.SPLIT_WEB_SETUP_COMPLETE,splitWebSetupJson([
                    'schema'=>1,'site_id'=>$grant['site_id'],'provision_id'=>$grant['provision_id'],'completed_at'=>time()]));
                if(splitWebSetupReadJson($config.'/'.SPLIT_WEB_SETUP_GRANT,2048)===$grant)@unlink($config.'/'.SPLIT_WEB_SETUP_GRANT);
                foreach([SPLIT_WEB_SETUP_LEDGER,SPLIT_WEB_SETUP_JOURNAL] as $name)
                    if(splitWebSetupRegularFile($config.'/'.$name,true))@unlink($config.'/'.$name);
                splitWebSetupCleanupStage(splitWebSetupStage($paths,$grant));
            }catch(Throwable){error_log('Web setup installed; private temporary cleanup requires operator attention.');}
            return 'created';
        });
    });
}

