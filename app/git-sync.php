<?php
declare(strict_types=1);

namespace HybridCms\GitSync;

require_once __DIR__ . '/backup-zip.php';

const FORMAT = 'hybrid-cms-git-sync-v1';
const DATA_KEYS = ['content','structured_content','structured_relations','versions','working_drafts',
    'redirects','structured_versions','media_state','plugin_state','calculator_state'];
const MAX_POINTER_BYTES = 16384;
const MAX_GENERATIONS = 4;

function demand(bool $condition, string $reason): void
{
    if (!$condition) { throw new \RuntimeException($reason); }
}

function validCommit(string $commit): bool
{
    return preg_match('/\A[a-f0-9]{40}\z/D', $commit) === 1;
}

function validHash(string $hash): bool
{
    return preg_match('/\A[a-f0-9]{64}\z/D', $hash) === 1;
}

/** Fail closed; do not allow unknown/private tables or arbitrary plugin configuration into Git. */
function assertEditorialScope(array $data): void
{
    demand(array_diff(array_keys($data),DATA_KEYS) === [], 'Der Snapshot enthält unbekannte, nicht freigegebene Datentabellen.');
    foreach ($data['plugin_state'] ?? [] as $entry) {
        $state = $entry['state'] ?? null;
        demand(is_array($state) && array_diff(array_keys($state),['schema','plugins']) === []
            && ($state['schema'] ?? null) === 1 && ($state['plugins'] ?? null) === [],
            'Konfigurierte Erweiterungen bleiben privat. Git-Abgleich ist nicht vollständig freigegeben.');
    }
}

function json(array $data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
}

function canonical(array $backup, array $files): string
{
    demand(($backup['scope'] ?? null) === \HybridCms\Backup\ZIP_BACKUP_FULL_SCOPE
        || (is_array($backup['scope'] ?? null) && count($backup['scope']) === count(\HybridCms\Backup\ZIP_BACKUP_FULL_SCOPE)
            && array_diff_key(\HybridCms\Backup\ZIP_BACKUP_FULL_SCOPE,$backup['scope']) === []
            && !in_array(false,$backup['scope'],true)
            && count(array_filter($backup['scope'], static fn($v)=>$v===true))===count(\HybridCms\Backup\ZIP_BACKUP_FULL_SCOPE)),
        'Keine vollständige native Sicherung.');
    demand(is_array($backup['settings'] ?? null) && array_keys($backup['settings'])===['site_name'],
        'Unbekannter Einstellungsumfang.');
    assertEditorialScope($backup['data']);
    $data = \HybridCms\Backup\canonicalBackupData($backup['data']);
    $sorted = [];
    foreach ($files as $file) {
        demand(is_array($file) && count($file)===3 && isset($file['path'],$file['size'],$file['sha256'])
            && is_string($file['path']) && \HybridCms\Media\mediaFilePathParts($file['path'])!==null
            && is_int($file['size']) && $file['size']>0 && is_string($file['sha256']) && validHash($file['sha256'])
            && !isset($sorted[$file['path']]), 'Ungültiges Medienmanifest.');
        $sorted[$file['path']]=[$file['size'],$file['sha256']];
    }
    ksort($sorted);
    return hash('sha256',json(['schema'=>$backup['schema_version'],'settings'=>$backup['settings'],'data'=>$data,'media'=>$sorted]));
}

function readZipManifest(string $archive): array
{
    $zip=new \ZipArchive();
    demand($zip->open($archive,\ZipArchive::RDONLY)===true,'ZIP-Verzeichnis nicht lesbar.');
    try {
        $raw=$zip->getFromName('manifest.json',\HybridCms\Backup\ZIP_BACKUP_MAX_MANIFEST_BYTES+1);
        demand(is_string($raw)&&strlen($raw)<=\HybridCms\Backup\ZIP_BACKUP_MAX_MANIFEST_BYTES,'ZIP-Verzeichnis ungültig.');
        $result=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        demand(is_array($result),'ZIP-Verzeichnis ungültig.');
        return $result;
    }finally{$zip->close();}
}

function archiveFingerprint(string $archive): array
{
    demand(is_file($archive)&&!is_link($archive),'Sicherung fehlt oder ist verlinkt.');
    $staged=\HybridCms\Backup\stageZipBackup($archive);
    try {
        $backup=$staged['backup'];
        $manifest=readZipManifest($archive);
        $fingerprint=canonical($backup,$manifest['files']);
        return ['fingerprint'=>$fingerprint,'archive_sha256'=>hash_file('sha256',$archive),
            'archive_size'=>filesize($archive),'media_count'=>$manifest['file_count'],'media_bytes'=>$manifest['total_bytes']];
    }finally{\HybridCms\Backup\removeZipStageDirectory($staged['stage_directory']);}
}

/** An unpacked native package is accepted only with every referenced exact file verified. */
function exactPath(string $expected): bool
{
    $actual=realpath($expected);
    return is_string($actual)&&str_replace('\\','/',$actual)===str_replace('\\','/',$expected);
}

function nativeFileInventory(string $root,array $expected): void
{
    $allowed=['backup.json'=>true,'manifest.json'=>true]+$expected;
    $directories=[];
    foreach(array_keys($allowed) as $path){
        $parent=dirname($path);
        while($parent!=='.'){$directories[$parent]=true;$parent=dirname($parent);}
    }
    $seen=[];
    $base=str_replace('\\','/',$root).'/';
    $iterator=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),\RecursiveIteratorIterator::SELF_FIRST);
    foreach($iterator as $entry){
        demand(!$entry->isLink(),'Native Sicherung enthält einen symbolischen Link.');
        $relative=substr(str_replace('\\','/',$entry->getPathname()),strlen($base));
        if($entry->isDir()){demand(isset($directories[$relative]),'Nicht freigegebener Ordner im nativen Datenpaket.');continue;}
        demand($entry->isFile(),'Native Sicherung enthält eine unerwartete Datei.');
        demand(isset($allowed[$relative])&&!isset($seen[$relative]),'Nicht freigegebene Datei im nativen Datenpaket.');
        $seen[$relative]=true;
    }
    demand(count($seen)===count($allowed),'Natives Paket ist unvollständig.');
}
function nativeFingerprint(string $directory): array
{
    $root=realpath($directory);
    demand(is_string($root)&&is_dir($root)&&!is_link($directory),'Natives Verzeichnis fehlt.');
    foreach(['backup.json','manifest.json'] as $name){
        demand(is_file($root.'/'.$name)&&!is_link($root.'/'.$name),'Natives Verzeichnis unvollständig.');
    }
    $backup=\starterReadJson($root.'/backup.json',\HybridCms\Backup\ZIP_BACKUP_MAX_BACKUP_JSON_BYTES);
    $manifest=\starterReadJson($root.'/manifest.json',\HybridCms\Backup\ZIP_BACKUP_MAX_MANIFEST_BYTES);
    \HybridCms\Backup\assertValidBackup($backup,true);
    demand(($manifest['format']??null)===\HybridCms\Backup\ZIP_BACKUP_FORMAT
        && ($manifest['version']??null)===\HybridCms\Backup\ZIP_BACKUP_VERSION
        && count($manifest)===5&&array_diff(array_keys($manifest),['format','version','file_count','total_bytes','files'])===[]
        && is_array($manifest['files']??null)&&array_is_list($manifest['files'])
        && ($manifest['file_count']??null)===count($manifest['files'])
        && count($manifest['files'])<=\HybridCms\Backup\ZIP_BACKUP_MAX_ENTRIES-2,
        'Natives Medienmanifest unvollständig.');
    $expected=[];
    $items=isset($backup['data']['media_state'])?\HybridCms\Media\normalizeState($backup['data']['media_state'])['items']:[];
    foreach($items as $item){
        if($item['deleted'])continue;
        foreach(\HybridCms\Media\itemFilePaths($item) as $path){$expected[$path]=true;}
    }
    nativeFileInventory($root,$expected);
    $sum=0;
    $fingerprint=canonical($backup,$manifest['files']);
    foreach($manifest['files'] as $file){
        $relative=$file['path'];
        $path=$root.'/'.$relative;
        demand(isset($expected[$relative]) && is_file($path) && !is_link($path)
            && exactPath($path) && filesize($path)===$file['size']
            && hash_equals($file['sha256'],hash_file('sha256',$path)?:''),
            'Natives Medienmanifest oder Datei stimmt nicht überein.');
        unset($expected[$relative]);
        $sum+=$file['size'];
        demand($sum<=\HybridCms\Backup\zipBackupTotalLimit(),'Natives Paket zu groß.');
    }
    demand($expected===[]&&$sum===($manifest['total_bytes']??null),'Native Sicherung unvollständig.');
    return ['fingerprint'=>$fingerprint,'media_count'=>$manifest['file_count'],'media_bytes'=>$sum];
}

function privateDirectory(string $path): void
{
    if(!is_dir($path)){ $old=umask(0077);try{$ok=mkdir($path,0700);}finally{umask($old);}
        demand($ok,'Privates Exportverzeichnis nicht anlegbar.');}
    demand(!is_link($path)&&exactPath($path),'Unsicheres privates Exportverzeichnis.');
    if(DIRECTORY_SEPARATOR==='/'){demand((fileperms($path)&0077)===0,'Exportverzeichnis ist nicht ausreichend privat.');}
}

function syncDirectory(): string
{
    $root=\starterPrivate();
    $public=realpath(dirname(__DIR__).'/public');
    demand(is_string($public)&&$root!==$public&&!str_starts_with(str_replace('\\','/',$root),str_replace('\\','/',$public).'/'),
        'Exportverzeichnis liegt nicht außerhalb des Webroots.');
    $directory=$root.'/git-sync-outbox';
    privateDirectory($directory);
    return $directory;
}

/** Capture once via the transactional native storage API and validate all bytes before publishing a pointer. */
function generationNames(string $directory): array
{
    $entries=scandir($directory);
    demand(is_array($entries),'Privates Exportverzeichnis nicht lesbar.');
    return array_values(array_filter($entries,static fn(string $name):bool=>preg_match('/\A[a-f0-9]{32}\z/D',$name)===1));
}

function exportSnapshot(\StarterStorage $store, string $baselineCommit, string $baselineHash, string $programCommit, bool $requireBaselineMatch=false): array
{
    demand(validCommit($baselineCommit)&&validHash($baselineHash)&&validCommit($programCommit),'Gemeinsame Baseline und Programmcommit erforderlich.');
    return \starterLocked('git-sync-outbox.lock',LOCK_EX,static function()use($store,$baselineCommit,$baselineHash,$programCommit,$requireBaselineMatch):array{
        $before=\HybridCms\Backup\canonicalBackupData($store->exportSnapshot());
        assertEditorialScope($before);
        $directory=syncDirectory();
        demand(count(generationNames($directory))<MAX_GENERATIONS,'Zu viele offene Exportgenerationen. Zuerst eine bestätigte alte Generation prüfen und entfernen.');
        $archive=\HybridCms\Backup\createZipBackup($store);
        try{
            $result=archiveFingerprint($archive);
            demand(!$requireBaselineMatch||hash_equals($baselineHash,$result['fingerprint']),'Aktuelle Daten stimmen nicht mit der angegebenen Baseline überein.');
            $after=\HybridCms\Backup\canonicalBackupData($store->exportSnapshot());
            assertEditorialScope($after);
            demand($before===$after,'Redaktion wurde während des Exports verändert. Bitte wiederholen.');
            $manifest=readZipManifest($archive);
            // The archive was validated, now verify it against the current exact transactional source state.
            $expected=['schema_version'=>isset($after['media_state'])?\HybridCms\Backup\SCHEMA_VERSION:(isset($after['structured_versions'])?2:1),
                'scope'=>\HybridCms\Backup\ZIP_BACKUP_FULL_SCOPE,'settings'=>['site_name'=>$store->name()],'data'=>$after];
            demand(hash_equals($result['fingerprint'],canonical($expected,$manifest['files'])),'Export entspricht nicht dem Quellenstand.');
            foreach($manifest['files'] as $file){
                $bytes=$store->readMediaFile($file['path']);
                demand(strlen($bytes)===$file['size']&&hash_equals($file['sha256'],hash('sha256',$bytes)),
                    'Medien wurden während des Exports geändert. Bitte wiederholen.');
                unset($bytes);
            }
            demand($after===\HybridCms\Backup\canonicalBackupData($store->exportSnapshot()),
                'Redaktion wurde während der Medienprüfung verändert.');
            $generation=bin2hex(random_bytes(16));
            $stage=$directory.'/.staging-'.$generation;
            privateDirectory($stage);
            $published=false;
            try{
                demand(chmod($archive,0600)&&rename($archive,$stage.'/native.zip'),'Sicherung nicht privat ablegbar.');
                $manifest= ['format'=>FORMAT,'generation'=>$generation,'created_at'=>gmdate('c'),
                    'baseline_commit'=>$baselineCommit,'baseline_fingerprint'=>$baselineHash,'declared_program_commit'=>$programCommit]+$result;
                \starterAtomicJson($stage.'/manifest.json',$manifest);
                $final=$directory.'/'.$generation;
                demand(!file_exists($final)&&rename($stage,$final),'Exportgeneration nicht veröffentlichbar.');
                $published=true;
                \starterAtomicJson($directory.'/current.json',['format'=>FORMAT,'generation'=>$generation,
                    'manifest_sha256'=>hash_file('sha256',$final.'/manifest.json')]);
                return $manifest;
            }finally{
                if(!$published&&is_dir($stage)){
                    foreach(['native.zip','manifest.json']as $name){if(is_file($stage.'/'.$name))unlink($stage.'/'.$name);}
                    rmdir($stage);
                }
            }
        }finally{if(is_file($archive))unlink($archive);}
    });
}

function comparisonPlan(array $manifest,string $baselineCommit,string $baselineHash,string $gitCommit,string $gitHash): array
{
    demand(validCommit($baselineCommit)&&validCommit($gitCommit)&&validHash($baselineHash)&&validHash($gitHash)
        &&($manifest['format']??null)===FORMAT&&($manifest['baseline_commit']??null)===$baselineCommit
        &&($manifest['baseline_fingerprint']??null)===$baselineHash&&isset($manifest['fingerprint'])
        &&is_string($manifest['fingerprint'])&&validHash($manifest['fingerprint']),'Gemeinsame Baseline nicht bestätigt.');
    $live=$manifest['fingerprint'];
    $status=match(true){
        $live===$gitHash=>'identical',
        $gitHash===$baselineHash=>'online_changed_review',
        $live===$baselineHash=>'git_changed_only',
        default=>'conflict',
    };
    return ['status'=>$status,'base_commit'=>$baselineCommit,'git_commit'=>$gitCommit,'base_fingerprint'=>$baselineHash,
        'git_fingerprint'=>$gitHash,'online_fingerprint'=>$live,'automatically_apply'=>false,
        'review_required'=>$status==='online_changed_review'||$status==='conflict'];
}

/** Verify an actual archive, not solely a claimed digest in the remote manifest. */
function verifiedPlan(string $archive,array $manifest,string $baselineCommit,string $baselineHash,string $gitCommit,string $gitHash): array
{
    $actual=archiveFingerprint($archive);
    foreach($actual as $key=>$value){demand(($manifest[$key]??null)===$value,'Exportmanifest passt nicht zum vollständigen Archiv.');}
    return comparisonPlan($manifest,$baselineCommit,$baselineHash,$gitCommit,$gitHash);
}
