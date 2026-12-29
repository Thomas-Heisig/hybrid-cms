<?php
declare(strict_types=1);
require_once __DIR__.'/split-compatibility-presentation.php';
require_once __DIR__.'/split-media-upload.php';

/** The private, operator-pinned manifest is the only source of eligible assets.
 *  No request may supply file paths, URLs, media IDs, rights or metadata.
 */
function splitPinnedMediaConfig():array {
    $manifest=splitCompatibilityManifest();
    if($manifest===null||!array_key_exists('pinned_media',$manifest))return [];
    $config=$manifest['pinned_media'];
    if(!is_array($config)||$config===[]||count($config)>8)throw new SplitRuntimeException('Ungültiger Medien-Pin.');
    foreach($config as $source=>$fact){
        if(!is_string($source)||preg_match('~\A(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|gif|webp|pdf)\z~Di',$source)!==1
            ||!isset($manifest['assets'][$source])||!is_array($fact)
            ||array_diff(array_keys($fact),['title','mime','alt','creator','note','source_url'])!==[]
            ||array_diff(['title','mime','alt','creator','note','source_url'],array_keys($fact))!==[]
            ||!in_array($fact['mime'],['image/jpeg','image/png','image/gif','image/webp','application/pdf'],true))
            throw new SplitRuntimeException('Ungültige gepinnte Medienressource.');
        foreach(['title'=>250,'alt'=>250,'creator'=>250,'note'=>500,'source_url'=>1000] as $key=>$limit){
            $value=$fact[$key];if($value===null&&in_array($key,['alt','creator'],true))continue;
            if(!is_string($value)||trim($value)===''||!mb_check_encoding($value,'UTF-8')||mb_strlen($value)>$limit||preg_match('/[\x00-\x1f\x7f]/',$value))throw new SplitRuntimeException('Ungültige Medien-Metadaten.');
        }
        $parts=parse_url($fact['source_url']);
        if(!is_array($parts)||($parts['scheme']??null)!=='https'||!is_string($parts['host']??null)||preg_match('/\A[a-z0-9.-]+\z/Di',$parts['host'])!==1
            ||($parts['path']??null)!=='/'.$source||isset($parts['user'])||isset($parts['pass'])||isset($parts['port'])||isset($parts['query'])||isset($parts['fragment']))
            throw new SplitRuntimeException('Ungültiger Originalquellen-Nachweis.');
    }
    return $config;
}
function splitPinnedMediaRevision(array $config,array $plan):string {
    return hash('sha256',json_encode([$config,splitPinnedMediaPublicReport($plan)],JSON_THROW_ON_ERROR));
}
function splitPinnedMediaPlan(string $root,PDO $db,array $site,array $config):array {
    $manifest=splitCompatibilityManifest();if(($manifest['site_id']??null)!==$site['site_id'])throw new SplitRuntimeException('Medien-Pin gilt nicht für diese Website.');
    $total=0;$seen=[];
    $parent=splitMediaPath($root,'content-data/content/cms').'/uploads';
    if(is_link($parent))throw new SplitRuntimeException('Verlinktes Upload-Verzeichnis.');
    if(file_exists($parent))$parent=splitMediaPath($root,'content-data/content/cms/uploads');
    $result=[];$query=$db->prepare('SELECT media_id,checksum,deleted,status FROM media_assets WHERE site_id=:site AND (media_id=:id OR checksum=:sha) ORDER BY media_id');
    $paths=$db->prepare('SELECT storage_key,checksum,byte_size FROM media_files WHERE site_id=:site AND media_id=:id AND checksum=:sha');
    foreach($config as $source=>$fact){
        $pin=$manifest['assets'][$source]??null;if(!is_array($pin))throw new RuntimeException('Erwartete Betreiber-Ressource fehlt: '.$source);
        $bytes=splitCompatibilityResource($pin,min(SPLIT_MEDIA_PREVIEW_LIMIT,24*1024*1024-$total));$total+=strlen($bytes);$sha=hash('sha256',$bytes);$mime=splitValidateUploadedMedia($bytes);
        if($total>24*1024*1024||isset($seen[$sha]))throw new SplitRuntimeException('Medien-Pin überschreitet das Limit oder enthält doppelte Dateien.');$seen[$sha]=true;
        if($mime!==$fact['mime'])throw new RuntimeException('Unerwarteter Dateityp: '.$source);
        $id=substr(hash('sha256',$site['site_id'].':operator-pinned-media:'.$source.':'.$sha),0,32);$query->execute(['site'=>$site['site_id'],'id'=>$id,'sha'=>$sha]);$existing=$query->fetchAll(PDO::FETCH_ASSOC);$query->closeCursor();
        if(count($existing)>1)throw new RuntimeException('Mehrfache bestehende Medien mit gleicher Prüfsumme; manuelle Klärung erforderlich.');
        $ext=splitUploadMediaExtensions()[$mime];$storage='uploads/'.$id.'/original.'.$ext;
        if($existing!==[]){
            $row=$existing[0];if($row['checksum']!==$sha||$row['deleted']||$row['status']!=='active')throw new RuntimeException('Vorhandener Mediendatensatz kollidiert oder ist gelöscht.');
            $paths->execute(['site'=>$site['site_id'],'id'=>$row['media_id'],'sha'=>$sha]);$matching=$paths->fetchAll(PDO::FETCH_ASSOC);$paths->closeCursor();
            if(count($matching)!==1||((int)$matching[0]['byte_size'])!==strlen($bytes))throw new RuntimeException('Bestehender Medienbezug ist nicht eindeutig.');
            $existingFile=splitMediaFilePath($root,$matching[0]['storage_key']);if(!hash_equals($sha,(string)hash_file('sha256',$existingFile)))throw new RuntimeException('Bestehende Datei weicht von der Prüfsumme ab.');
            $result[]=['source'=>$source,'id'=>$row['media_id'],'expected_id'=>$id,'sha256'=>$sha,'status'=>'already-present'];continue;
        }
        foreach([$parent.'/'.$id,$parent.'/.pending-'.$id] as $path)if(file_exists($path)||is_link($path))throw new RuntimeException('Vorhandene Mediendatei ohne passenden Datensatz; keine Überschreibung.');
        $created=gmdate('Y-m-d\TH:i:s\Z');$url=$fact['source_url'];
        $asset=['asset_key'=>$id,'origin'=>'upload','legacy_media_id'=>null,'deleted'=>false,'legacy_record'=>['title'=>$fact['title'],'originalName'=>basename($source),'createdAt'=>$created,'originalSourceUrl'=>$url,'originalSourcePath'=>$source,'originalSha256'=>$sha,'rightsNote'=>$fact['note'],'knownCreator'=>$fact['creator']],'files'=>[['path'=>$storage,'mime_type'=>$mime,'byte_size'=>strlen($bytes),'sha256'=>$sha]]];
        splitValidateMediaAsset($asset);$result[]=['source'=>$source,'id'=>$id,'expected_id'=>$id,'sha256'=>$sha,'status'=>'new-unverified','asset'=>$asset,'bytes'=>$bytes,'fact'=>$fact,'url'=>$url];
    }
    return $result;
}
function splitPinnedMediaBackup(string $root,PDO $db,string $siteId):array {
    $source=splitMediaPath($root,'private/state/content.sqlite');if(!is_file($source)||is_link($source))throw new RuntimeException('Inhaltsdatenbank nicht eindeutig.');
    // BEGIN IMMEDIATE is held by the caller. A nonempty WAL cannot be represented by an exact single-file copy.
    clearstatcache(true,$source.'-wal');if(is_file($source.'-wal')&&filesize($source.'-wal')>0)throw new RuntimeException('Aktiver SQLite-WAL; zuerst Betreiber-Sicherung/Checkpoint in Wartung durchführen.');
    $parent=$root.'/private/backups';if(!file_exists($parent)&&!mkdir($parent,0700))throw new RuntimeException('Sicherungsverzeichnis fehlt.');$parent=splitMediaPath($root,'private/backups');
    $folder=$parent.'/pinned-media-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));if(!mkdir($folder,0700))throw new RuntimeException('Sicherung kann nicht angelegt werden.');
    $target=$folder.'/content.sqlite';$sha=hash_file('sha256',$source);if(!is_string($sha)||!copy($source,$target)||!hash_equals($sha,(string)hash_file('sha256',$target))||!hash_equals($sha,(string)hash_file('sha256',$source)))throw new RuntimeException('Exakte Inhaltskopie konnte nicht bestätigt werden.');
    $check=new PDO('sqlite:'.$target);if($check->query('PRAGMA integrity_check')->fetchColumn()!=='ok'||$check->query('PRAGMA foreign_key_check')->fetch()!==false)throw new RuntimeException('Sicherung ist nicht konsistent.');$check=null;
    if(!hash_equals($sha,(string)hash_file('sha256',$target)))throw new RuntimeException('Prüfung hat Sicherungsbytes verändert.');
    splitWriteNewMediaFile($folder.'/manifest.json',json_encode(['content_sha256'=>$sha,'site_id'=>$siteId,'reason'=>'additive pinned media migration'],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    return ['path'=>$target,'sha256'=>$sha];
}
function splitPinnedMediaPublicReport(array $plan):array{return array_map(static fn(array $x):array=>array_intersect_key($x,array_fill_keys(['source','id','expected_id','sha256','status'],true)),$plan);}
/** The same checked routine serves the CLI and the authenticated admin page. */
function splitPinnedMediaRun(string $mode,?string $actorId=null,?string $expected=null):array {
if(!in_array($mode,['--dry-run','--apply'],true)||($actorId===null&&PHP_SAPI!=='cli'))throw new InvalidArgumentException('Ungültiger Medienimport.');
$root=splitRuntimeRoot();$site=splitSiteInstance();$db=splitContentDatabase();$config=splitPinnedMediaConfig();
if($config===[])throw new InvalidArgumentException('Keine Betreiber-Medien für diese Website hinterlegt.');
$cms=null;
if($actorId!==null){$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site['site_id'],$actorId);if($mode==='--apply'&&(!is_string($expected)||preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1))throw new InvalidArgumentException('Bitte zuerst die Übernahme prüfen.');}
$mask=umask(0077);$transaction=false;$created=[];
try{
    $plan=splitPinnedMediaPlan($root,$db,$site,$config);$new=array_values(array_filter($plan,static fn(array $x):bool=>$x['status']==='new-unverified'));
    if($mode==='--dry-run'){
        if($new!==[])splitAssertMediaCapacity($root,$site,$db,count($new));
        return ['mode'=>$mode,'media'=>splitPinnedMediaPublicReport($plan),'revision'=>splitPinnedMediaRevision($config,$plan),'inserted'=>0];
    }
    if($expected!==null&&!hash_equals($expected,splitPinnedMediaRevision($config,$plan)))throw new InvalidArgumentException('Medienbestand wurde verändert. Bitte erneut prüfen.');
    if($new===[])return ['mode'=>$mode,'media'=>splitPinnedMediaPublicReport($plan),'inserted'=>0];
    unset($plan,$new); // Avoid retaining the first byte payload while re-reading under lock.
    $db->exec('BEGIN IMMEDIATE');$transaction=true;
    // Re-check all facts and duplicates under the write lock; no concurrent overwrite.
    $plan=splitPinnedMediaPlan($root,$db,$site,$config);$new=array_values(array_filter($plan,static fn(array $x):bool=>$x['status']==='new-unverified'));
    if($expected!==null&&!hash_equals($expected,splitPinnedMediaRevision($config,$plan)))throw new InvalidArgumentException('Medienbestand wurde verändert. Bitte erneut prüfen.');
    if($new===[]){$db->exec('COMMIT');$transaction=false;return ['mode'=>$mode,'media'=>splitPinnedMediaPublicReport($plan),'inserted'=>0];}
    splitAssertMediaCapacity($root,$site,$db,count($new));
    $backup=splitPinnedMediaBackup($root,$db,$site['site_id']);
    if($cms!==null)splitRecordAudit($cms,$site['site_id'],$actorId,'media.pinned-import.requested','media_import',substr(splitPinnedMediaRevision($config,$plan),0,32),['count'=>count($new),'backup_sha256'=>$backup['sha256']],gmdate('Y-m-d\TH:i:s\Z'));
    $parent=splitMediaPath($root,'content-data/content/cms').'/uploads';if(!file_exists($parent)&&!mkdir($parent,0700))throw new RuntimeException('Upload-Verzeichnis kann nicht angelegt werden.');$parent=splitMediaPath($root,'content-data/content/cms/uploads');
    $metadata=$db->prepare("UPDATE media_assets SET source_url=:url,alt_text=:alt,creator=:creator WHERE site_id=:site AND media_id=:id AND rights_status='unverified'");
    $sourceRow=$db->prepare('INSERT INTO media_asset_sources(site_id,media_id,source_system,legacy_id,source_path) VALUES(:site,:id,:system,:legacy,:path)');
    foreach($new as $item){
        $asset=$item['asset'];$id=$item['id'];$file=$asset['files'][0];$pending=$parent.'/.pending-'.$id;$target=$parent.'/'.$id;
        if(file_exists($target)||is_link($target)||!mkdir($pending,0700))throw new RuntimeException('Medienziel ist nicht frei.');
        $created[$id]=['path'=>$pending,'file'=>basename($file['path'])];
        splitWriteNewMediaFile($pending.'/'.basename($file['path']),$item['bytes']);
        splitWriteNewMediaFile($pending.'/asset.json',json_encode(['format'=>'hybrid-cms-upload','schema_version'=>1,'site_id'=>$site['site_id'],'asset'=>$asset],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
        splitInsertUploadedMedia($db,$site['site_id'],$asset);
        $metadata->execute(['url'=>$item['url'],'alt'=>$item['fact']['alt'],'creator'=>$item['fact']['creator'],'site'=>$site['site_id'],'id'=>$id]);
        $sourceRow->execute(['site'=>$site['site_id'],'id'=>$id,'system'=>'operator-pinned-presentation','legacy'=>$item['source'],'path'=>$item['source']]);
        if(!rename($pending,$target))throw new RuntimeException('Medienziel kann nicht aktiviert werden.');$created[$id]['path']=$target;
        $actual=splitUploadedMediaAsset($root,$site['site_id'],$id);if(!hash_equals($item['sha256'],(string)hash_file('sha256',splitMediaFilePath($root,$actual['files'][0]['path']))))throw new RuntimeException('Migrierte Datei weicht ab.');
    }
    if($db->query('PRAGMA foreign_key_check')->fetch()!==false||$db->query('PRAGMA quick_check')->fetchColumn()!=='ok')throw new RuntimeException('Medienmigration würde Datenintegrität verletzen.');
    $db->exec('COMMIT');$transaction=false;
    $report=['mode'=>$mode,'media'=>splitPinnedMediaPublicReport($plan),'inserted'=>count($new),'backup'=>$backup];
    if($cms!==null){try{splitRecordAudit($cms,$site['site_id'],$actorId,'media.pinned-import.completed','media_import',substr(splitPinnedMediaRevision($config,$plan),0,32),['count'=>count($new),'backup_sha256'=>$backup['sha256']],gmdate('Y-m-d\TH:i:s\Z'));}catch(Throwable $auditError){error_log('Abschluss-Audit für Medienimport fehlgeschlagen.');$report['audit_warning']=true;}}
    return $report;
}catch(Throwable $error){
    $rolledBack=false;if($transaction){try{$db->exec('ROLLBACK');$rolledBack=true;}catch(Throwable){}}
    // Remove only filenames created by this invocation in validated same-site upload subdirectories.
    foreach($rolledBack?$created:[] as $id=>$row){$path=$row['path'];if(!is_link($path)&&is_dir($path)&&in_array(basename($path),[$id,'.pending-'.$id],true)){
        foreach([$row['file'],'asset.json'] as $name){$f=$path.'/'.$name;if(is_file($f)&&!is_link($f))unlink($f);}rmdir($path);
    }}
    throw $error;
}finally{umask($mask);}

}
