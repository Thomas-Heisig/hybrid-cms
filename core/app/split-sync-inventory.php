<?php
declare(strict_types=1);

require_once __DIR__.'/split-runtime.php';
require_once __DIR__.'/split-targeted-sync.php';
require_once __DIR__.'/split-public-delivery.php';
require_once __DIR__.'/split-media-catalog.php';

const SPLIT_INVENTORY_MAX_BYTES=8388608;
const SPLIT_INVENTORY_MAX_CONTENT=5000;
const SPLIT_INVENTORY_MAX_MEDIA=10000;
const SPLIT_INVENTORY_MAX_REDIRECTS=10000;
const SPLIT_INVENTORY_SCOPE='listed-public-v1';
const SPLIT_INVENTORY_PARTS=['text','structure','links','media','version'];
const SPLIT_INVENTORY_FILE_STATES=['catalog_only','verified','unchecked_budget','missing','size_mismatch','hash_mismatch','invalid_catalog','changed_during_check'];

/** Canonical semantic hashes: object keys sorted, rendered lists ordered.
 * No table records, private media paths or raw body/fields leave the instance. */
function splitInventoryCanonical(mixed $value): mixed
{
    if($value instanceof stdClass){
        $keys=get_object_vars($value);ksort($keys,SORT_STRING);$out=new stdClass;
        foreach($keys as $key=>$v)$out->$key=splitInventoryCanonical($v);
        return $out;
    }
    if(is_array($value)){
        if(!array_is_list($value))ksort($value,SORT_STRING);
        foreach($value as &$v)$v=splitInventoryCanonical($v);
        unset($v);
    }
    return $value;
}
function splitInventoryHash(mixed $value):string
{
    return hash('sha256',json_encode(splitInventoryCanonical($value),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION));
}
function splitInventoryPathSlug(mixed $slug):bool
{
    return is_string($slug)&&strlen($slug)<=255&&splitRedirectPublishedSlugIsSafe($slug);
}
function splitInventoryLabel(mixed $label):bool
{
    return is_string($label)&&strlen($label)<=720&&mb_check_encoding($label,'UTF-8')&&preg_match('/[\x00-\x1f\x7f]/',$label)===0;
}
function splitInventoryDisplayLabel(mixed $label):string
{
    if(!is_string($label)||!mb_check_encoding($label,'UTF-8'))return 'Unbeschriftet';
    return mb_strcut(preg_replace('/[\x00-\x1f\x7f]/',' ',$label)??'',0,720,'UTF-8');
}

/** Bounded, current listed identities only (never older listed revisions of
 * now-unlisted pages). Actual rows are hydrated by the public renderer. */
function splitInventoryListedIds(PDO $db,string $site,string $now):array
{
    $q=$db->prepare(<<<'SQL'
WITH current AS (
 SELECT v.content_id,v.metadata_json,
 ROW_NUMBER() OVER (PARTITION BY p.content_id ORDER BY COALESCE(p.published_at,p.scheduled_at) DESC,v.version_no DESC) AS position
 FROM content_publications p
 JOIN content_versions v ON v.site_id=p.site_id AND v.version_id=p.version_id AND v.content_id=p.content_id
 JOIN content_items i ON i.site_id=p.site_id AND i.content_id=p.content_id AND i.deleted_at IS NULL
 WHERE p.site_id=:site AND v.lifecycle='published'
 AND COALESCE(p.published_at,p.scheduled_at)<=:now AND (p.expires_at IS NULL OR p.expires_at>:now)
)
SELECT content_id FROM current WHERE position=1 AND COALESCE(json_type(metadata_json,'$.public_unlisted'),'')<>'true'
ORDER BY content_id LIMIT 5001
SQL);
    $q->execute(['site'=>$site,'now'=>$now]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);
    if(count($ids)>SPLIT_INVENTORY_MAX_CONTENT||count(array_filter($ids,'splitSyncId'))!==count($ids)){
        throw new InvalidArgumentException('Inhaltsbestand überschreitet das Prüflimit oder enthält ungültige Kennungen.');
    }
    return $ids;
}

function splitInventoryCorePin():array
{
    $release=splitDeliveryReadReleaseFile('release-manifest.json');
    $manifest=splitDeliveryReadReleaseFile('split-program-manifest.json');
    if($release===null||$manifest===null)return ['commit'=>null,'manifest_sha256'=>null];
    try{$r=json_decode($release,true,8,JSON_THROW_ON_ERROR);$m=json_decode($manifest,true,12,JSON_THROW_ON_ERROR);}
    catch(JsonException){return ['commit'=>null,'manifest_sha256'=>null];}
    $commit=$m['source_commit']??null;
    if(!is_string($commit)||preg_match('/\A[a-f0-9]{40}\z/D',$commit)!==1
        ||($m['format']??null)!=='hybrid-cms-split-program'||($r['coreSourceCommit']??null)!==$commit
        ||($r['coreSourceRepository']??null)!=='https://github.com/Thomas-Heisig/hybrid-cms'
        ||($m['schema_version']??null)!==5||($r['schemaVersion']??null)!==5){
        return ['commit'=>null,'manifest_sha256'=>null];
    }
    // Declared identity only; actual complete program integrity is a separate
    // release check and must never be inferred from these manifest hashes.
    return ['commit'=>$commit,'manifest_sha256'=>hash('sha256',$manifest)];
}

/** Actual hash in bounded chunks; first re-check public rights and confinement.
 * File bytes are never included in an inventory. If a budget or state changes,
 * never claim byte equality. */
function splitInventoryFileState(array $record,string $mediaId,bool $deep,int &$remaining,float $deadline):string
{
    $key=$record['storage_key']??null;$checksum=$record['checksum']??null;$size=$record['byte_size']??null;
    if(!is_string($key)||!preg_match('~\A(?:media|uploads)/'.preg_quote($mediaId,'~').'/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}\z~D',$key)
        ||!splitSyncHash($checksum)||!is_numeric($size)||((int)$size)<1){return 'invalid_catalog';}
    $size=(int)$size;
    try{$path=splitMediaFilePath(splitRuntimeRoot(),$key);}
    catch(RuntimeException){return 'missing';}
    clearstatcache(true,$path);$stat=@stat($path);
    if(!is_array($stat)||!is_file($path)||!is_readable($path))return 'missing';
    if($stat['size']!==$size)return 'size_mismatch';
    if(!$deep)return 'catalog_only';
    if($size>$remaining||microtime(true)>$deadline)return 'unchecked_budget';
    $stream=@fopen($path,'rb');if($stream===false)return 'missing';
    try{
        $before=fstat($stream);
        // Reconfirm the confined path after opening, before reading any bytes.
        // A replaced link must not expose another file even as a digest.
        try{$again=splitMediaFilePath(splitRuntimeRoot(),$key);}catch(RuntimeException){return 'changed_during_check';}
        clearstatcache(true,$again);$nowPath=@lstat($again);
        if(!is_array($nowPath)||$again!==$path||!is_array($before)||$nowPath['ino']!==$before['ino']||$nowPath['dev']!==$before['dev'])return 'changed_during_check';
        if(!is_array($before)||$before['size']!==$size||$before['mtime']!==$stat['mtime']
            ||$before['ino']!==$stat['ino']||$before['dev']!==$stat['dev'])return 'changed_during_check';
        $context=hash_init('sha256');$count=0;
        while($count<$size){
            if(microtime(true)>$deadline||$remaining<=0)return 'unchecked_budget';
            $bytes=fread($stream,min(1048576,$remaining,$size-$count));
            if($bytes===false)return 'changed_during_check';
            if($bytes==='')break;
            $length=strlen($bytes);$remaining-=$length;$count+=$length;
            if($count>$size)return 'changed_during_check';
            hash_update($context,$bytes);
        }
        $digest=hash_final($context);$after=fstat($stream);
        clearstatcache(true,$path);$afterPath=@stat($path);
        if($count!==$size||!is_array($after)||!is_array($afterPath)
            ||$afterPath['ino']!==$before['ino']||$afterPath['dev']!==$before['dev']
            ||$after['size']!==$size||$after['mtime']!==$before['mtime']||$afterPath['mtime']!==$before['mtime'])
            return 'changed_during_check';
        return hash_equals($checksum,$digest)?'verified':'hash_mismatch';
    }finally{fclose($stream);}
}

function splitInventoryBuild(bool $deep=false,int $budget=268435456,int $seconds=20):array
{
    if($budget<1||$budget>8589934592||$seconds<1||$seconds>300)throw new InvalidArgumentException('Ungültiges Prüfbudget.');
    $db=splitContentDatabase();$site=splitSiteConfig()['site_id'];$now=gmdate('Y-m-d\TH:i:s\Z');
    $deadline=microtime(true)+$seconds;$remaining=$budget;
    $content=[];$media=[];$redirects=[];$slugCounts=[];$relations=[];
    $db->beginTransaction();
    try{
        $ids=splitInventoryListedIds($db,$site,$now);
        $listed=array_fill_keys($ids,true);
        // Translation links are an explicitly public relation type. No private
        // relation labels or unpublished endpoint IDs enter the fingerprint.
        $q=$db->prepare("SELECT from_content_id,to_content_id FROM content_relations WHERE site_id=:site AND relation_type='translation-public' ORDER BY from_content_id,to_content_id LIMIT 20001");
        $q->execute(['site'=>$site]);$linked=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($linked)>20000)throw new InvalidArgumentException('Übersetzungsrelationales Prüflimit überschritten.');
        foreach($linked as $rel){
            if(isset($listed[$rel['from_content_id']],$listed[$rel['to_content_id']])){
                $relations[$rel['from_content_id']][]=$rel['to_content_id'];
                $relations[$rel['to_content_id']][]=$rel['from_content_id'];
            }
        }
        foreach(array_chunk($ids,48) as $chunk){
            $pages=splitPublishedPages(contentIds:$chunk);
            if(count($pages)!==count($chunk))throw new InvalidArgumentException('Öffentlicher Bestand hat sich während der Prüfung geändert. Erneut prüfen.');
            foreach($pages as $page){
                $id=$page['content_id'];
                if(!isset($listed[$id])||isset($content[$id])){
                    throw new InvalidArgumentException('Öffentliche Identität oder Adresse ist ungültig. Bitte Website-Diagnose prüfen.');
                }
                $validSlug=splitInventoryPathSlug($page['slug']);
                if($validSlug)$slugCounts[$page['slug']]=($slugCounts[$page['slug']]??0)+1;
                $uses=[];
                foreach(['public_media','public_attachments'] as $group){
                    foreach($page[$group] as $entry){
                        $mid=$entry['media_id'];$fid=$entry['file_id'];
                        if(!splitSyncId($mid)||!splitSyncHash($fid))throw new InvalidArgumentException('Ungültige öffentliche Mediendatei.');
                        $k=$mid.':'.$fid;
                        if(!isset($media[$k])){
                            $record=splitPublicMediaRecord($db,$site,$mid,$fid);
                            if($record===null)throw new InvalidArgumentException('Medienrechte oder Veröffentlichungen haben sich während der Prüfung geändert.');
                            $title=splitInventoryDisplayLabel($record['title']??'');
                            $catalog=[];foreach(['mime_type','byte_size','checksum','title','alt_text','creator','license'] as $field)$catalog[$field]=$record[$field]??null;
                            $catalog['byte_size']=(int)$catalog['byte_size'];
                            $fileState=splitInventoryFileState($record,$mid,$deep,$remaining,$deadline);
                            $media[$k]=['media_id'=>$mid,'file_id'=>$fid,'title'=>$title,'catalog_sha256'=>splitInventoryHash($catalog),'file_state'=>$fileState];
                            if(count($media)>SPLIT_INVENTORY_MAX_MEDIA)throw new InvalidArgumentException('Öffentliche Medienzahl überschreitet das Prüflimit.');
                        }
                        $uses[]=['group'=>$group,'media_id'=>$mid,'file_id'=>$fid,'usage_role'=>$entry['usage_role'],'block_id'=>$entry['block_id']??null];
                    }
                }
                $translations=array_values(array_unique($relations[$id]??[]));sort($translations,SORT_STRING);
                $text=[];foreach(['title','slug','role_key','summary','language','body_format','route'] as $key)$text[$key]=$page[$key];
                $text['body']=json_decode($page['body_json'],false,64,JSON_THROW_ON_ERROR);
                $structure=['public_fields'=>$page['public_fields'],'event_date'=>$page['event_date'],
                    'chronology_details'=>$page['chronology_details'],'page_layout'=>$page['page_layout']];
                $publicTopics=array_values(array_filter($page['topic_ids'],static fn($topic):bool=>isset($listed[$topic])));
                $links=['topic_ids'=>$publicTopics,'parent_article'=>$page['parent_article']??null,
                    'verified_evidence'=>$page['public_evidence'],'translations'=>$translations];
                $parts=['text'=>splitInventoryHash($text),'structure'=>splitInventoryHash($structure),'links'=>splitInventoryHash($links),
                    'media'=>splitInventoryHash($uses),'version'=>splitInventoryHash(['id'=>$page['version_id'],
                        'no'=>(int)$page['version_no'],'published_at'=>$page['published_at'],'modified_at'=>$page['modified_at']])];
                $content[$id]=['id'=>$id,'title'=>splitInventoryDisplayLabel($page['title']),'slug'=>$validSlug?$page['slug']:'','route_state'=>$validSlug?'valid':'invalid','parts'=>$parts];
            }
        }
        if(count($content)!==count($ids))throw new InvalidArgumentException('Öffentlicher Bestand unvollständig. Erneut prüfen.');
        foreach($content as &$row)if($row['route_state']==='valid'&&$slugCounts[$row['slug']]!==1)$row['route_state']='ambiguous';
        unset($row);
        $q=$db->prepare('SELECT * FROM content_redirects WHERE site_id=:site ORDER BY redirect_id LIMIT 10001');
        $q->execute(['site'=>$site]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>SPLIT_INVENTORY_MAX_REDIRECTS)throw new InvalidArgumentException('Weiterleitungsbestand überschreitet das Prüflimit.');
        $sources=[];
        foreach($rows as $row){
            if($row['resolution_status']!=='resolved')continue;
            try{$key=splitRedirectSource($row['old_path']);$sources[$key]=($sources[$key]??0)+1;}
            catch(InvalidArgumentException){}
        }
        foreach($rows as $row){
            $id=$row['redirect_id'];if(!splitSyncId($id))throw new InvalidArgumentException('Ungültige Weiterleitungskennung.');
            $state='invalid';$source=null;
            try{$source=splitRedirectSource($row['old_path']);}catch(InvalidArgumentException){}
            if($source!==null&&splitSyncRedirectStateValid($row['resolution_status'],$row['target_content_id'])){
                if($row['resolution_status']==='unresolved')$state='unresolved';
                elseif(($sources[$source]??0)>1)$state='ambiguous';
                elseif(!isset($content[$row['target_content_id']]))$state='target_unlisted_or_missing';
                elseif($content[$row['target_content_id']]['route_state']!=='valid')$state='ambiguous';
                else $state='resolved';
            }
            $redirects[$id]=['id'=>$id,'identity_sha256'=>splitSyncRedirectIdentity($row),
                'assignment_sha256'=>splitInventoryHash(['status'=>$row['resolution_status'],'target'=>$row['target_content_id']]),'state'=>$state];
        }
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    ksort($content);ksort($media);ksort($redirects);
    $snapshot=['format'=>'hybrid-public-inventory','schema_version'=>1,'scope'=>SPLIT_INVENTORY_SCOPE,
        'site_id'=>$site,'captured_at'=>$now,'mode'=>$deep?'deep':'catalog',
        'core'=>splitInventoryCorePin(),'content'=>array_values($content),'media'=>array_values($media),'redirects'=>array_values($redirects)];
    $snapshot['sha256']=splitInventoryHash($snapshot);
    if(strlen(splitSyncJson($snapshot))>SPLIT_INVENTORY_MAX_BYTES)throw new InvalidArgumentException('Prüfinventar überschreitet das Paketlimit.');
    return $snapshot;
}

function splitInventoryDecode(string $bytes):array
{
    if(strlen($bytes)<1||strlen($bytes)>SPLIT_INVENTORY_MAX_BYTES)throw new InvalidArgumentException('Inventar fehlt oder ist größer als 8 MiB.');
    try{$doc=json_decode($bytes,true,20,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('Ungültiges Inventar-JSON.');}
    if(!is_array($doc)||!splitSyncExact($doc,['format','schema_version','scope','site_id','captured_at','mode','core','content','media','redirects','sha256'])
      ||$doc['format']!=='hybrid-public-inventory'||$doc['schema_version']!==1||$doc['scope']!==SPLIT_INVENTORY_SCOPE
      ||$doc['site_id']!==splitSiteConfig()['site_id']||!in_array($doc['mode'],['catalog','deep'],true)
      ||!is_string($doc['captured_at'])||preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D',$doc['captured_at'])!==1
      ||!splitSyncHash($doc['sha256']))throw new InvalidArgumentException('Inventarformat, Website oder Prüfumfang stimmt nicht.');
    $core=$doc['core'];
    if(!is_array($core)||!splitSyncExact($core,['commit','manifest_sha256'])
      ||!(($core['commit']===null&&$core['manifest_sha256']===null)
        ||(is_string($core['commit'])&&preg_match('/\A[a-f0-9]{40}\z/D',$core['commit'])===1&&splitSyncHash($core['manifest_sha256'])))){
        throw new InvalidArgumentException('Ungültige Core-Angabe des Inventars.');
    }
    foreach(['content'=>SPLIT_INVENTORY_MAX_CONTENT,'media'=>SPLIT_INVENTORY_MAX_MEDIA,'redirects'=>SPLIT_INVENTORY_MAX_REDIRECTS] as $group=>$limit){
        if(!is_array($doc[$group])||!array_is_list($doc[$group])||count($doc[$group])>$limit)throw new InvalidArgumentException('Inventargruppe ungültig oder zu groß.');
        $seen=[];
        foreach($doc[$group] as $row){
            if(!is_array($row))throw new InvalidArgumentException('Ungültige Inventarzeile.');
            if($group==='content'){
                if(!splitSyncExact($row,['id','title','slug','route_state','parts'])||!splitSyncId($row['id'])||!splitInventoryLabel($row['title'])
                    ||!in_array($row['route_state'],['valid','ambiguous','invalid'],true)
                    ||($row['route_state']==='invalid'?$row['slug']!=='':!splitInventoryPathSlug($row['slug']))
                    ||!is_array($row['parts'])||!splitSyncExact($row['parts'],SPLIT_INVENTORY_PARTS))throw new InvalidArgumentException('Ungültige Inhaltsdaten.');
                foreach($row['parts'] as $hash)if(!splitSyncHash($hash))throw new InvalidArgumentException('Ungültiger Inhaltsfingerabdruck.');
                $key=$row['id'];
            }elseif($group==='media'){
                if(!splitSyncExact($row,['media_id','file_id','title','catalog_sha256','file_state'])||!splitSyncId($row['media_id'])||!splitSyncHash($row['file_id'])
                    ||!splitInventoryLabel($row['title'])||!splitSyncHash($row['catalog_sha256'])||!in_array($row['file_state'],SPLIT_INVENTORY_FILE_STATES,true)
                    ||($row['file_state']==='verified'&&$doc['mode']!=='deep'))throw new InvalidArgumentException('Ungültige Mediendaten.');
                $key=$row['media_id'].':'.$row['file_id'];
            }else{
                if(!splitSyncExact($row,['id','identity_sha256','assignment_sha256','state'])||!splitSyncId($row['id'])
                    ||!splitSyncHash($row['identity_sha256'])||!splitSyncHash($row['assignment_sha256'])
                    ||!in_array($row['state'],['invalid','unresolved','ambiguous','target_unlisted_or_missing','resolved'],true))throw new InvalidArgumentException('Ungültige Weiterleitungsdaten.');
                $key=$row['id'];
            }
            if(isset($seen[$key]))throw new InvalidArgumentException('Doppelte Inventaridentität.');
            $seen[$key]=true;
        }
    }
    $expected=$doc['sha256'];unset($doc['sha256']);
    if(!hash_equals($expected,splitInventoryHash($doc)))throw new InvalidArgumentException('Inventar-Prüfsumme stimmt nicht.');
    return $doc+['sha256'=>$expected];
}

function splitInventoryCompare(array $local,array $other):array
{
    $result=['local'=>$local['captured_at'],'other'=>$other['captured_at'],'core_local'=>$local['core'],'core_other'=>$other['core'],'groups'=>[]];
    foreach(['content','media','redirects'] as $group){
        $map=static function(array $rows)use($group):array{
            $result=[];foreach($rows as $row)$result[$group==='media'?$row['media_id'].':'.$row['file_id']:$row['id']]=$row;return $result;
        };
        $a=$map($local[$group]);$b=$map($other[$group]);$keys=array_unique([...array_keys($a),...array_keys($b)]);sort($keys,SORT_STRING);
        $counts=['equal'=>0,'version_only'=>0,'different'=>0,'only_local'=>0,'only_other'=>0,'unverified'=>0,'needs_check'=>0];$details=[];
        foreach($keys as $key){
            $left=$a[$key]??null;$right=$b[$key]??null;$differences=[];
            if($left===null)$status='only_other';
            elseif($right===null)$status='only_local';
            elseif($group==='content'){
                foreach(SPLIT_INVENTORY_PARTS as $field)if($left['parts'][$field]!==$right['parts'][$field])$differences[]=$field;
                if($left['route_state']!==$right['route_state'])$differences[]='route_state';
                $status=$differences===[]?($left['route_state']==='valid'?'equal':'needs_check'):($differences===['version']&&$left['route_state']==='valid'?'version_only':'different');
            }elseif($group==='media'){
                if($left['catalog_sha256']!==$right['catalog_sha256']){$status='different';$differences[]='catalog';}
                elseif(!in_array($left['file_state'],['verified','catalog_only','unchecked_budget'],true)||!in_array($right['file_state'],['verified','catalog_only','unchecked_budget'],true))$status='needs_check';
                elseif($left['file_state']==='verified'&&$right['file_state']==='verified')$status='equal';
                else $status='unverified';
            }else{
                foreach(['identity_sha256','assignment_sha256','state'] as $field)if($left[$field]!==$right[$field])$differences[]=$field;
                $status=$differences!==[]?'different':($left['state']==='resolved'?'equal':'needs_check');
            }
            $counts[$status]++;
            if($status!=='equal')$details[]=['key'=>$key,'status'=>$status,'differences'=>$differences,'local'=>$left,'other'=>$right];
        }
        $result['groups'][$group]=['counts'=>$counts,'details'=>$details];
    }
    return $result;
}
