<?php
declare(strict_types=1);
// Synthetic isolated capacity boundary. No production media, account or filesystem.
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-media-upload.php';
require_once dirname(__DIR__).'/core/app/split-pinned-media.php';
require_once dirname(__DIR__).'/core/app/split-media-picker.php';
function capExpect(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function capReject(callable $run,string $why):void{
    try{$run();}catch(InvalidArgumentException|SplitMediaIntegrityException|JsonException|PDOException){return;}
    throw new RuntimeException($why);
}
function capPng(int $i):string{
    $im=imagecreatetruecolor(2,2);
    imagefill($im,0,0,imagecolorallocate($im,($i>>8)&255,$i&255,($i>>4)&255));
    ob_start();imagepng($im);$bytes=ob_get_clean();imagedestroy($im);return $bytes;
}
if(($argv[1]??'')==='--worker'){
    $site=splitSiteInstance();$db=splitContentDatabase();$actor=splitCmsDatabase()->query("SELECT user_id FROM cms_users WHERE login_name='capacity-admin'")->fetchColumn();
    try{echo splitStoreMediaBytes($db,$site,capPng(8001),'Concurrent fixture.png',$actor)."\n";exit(0);}
    catch(InvalidArgumentException $error){if(!str_contains($error->getMessage(),'Kapazitätsgrenze'))throw $error;echo "capacity refused\n";exit(2);}
}
if(($argv[1]??'')==='--pinned-positive'){
    $dry=splitPinnedMediaRun('--dry-run');capExpect($dry['inserted']===0&&$dry['media'][0]['status']==='new-unverified','Pinned preflight failed below capacity');
    $applied=splitPinnedMediaRun('--apply');capExpect($applied['inserted']===1&&is_file($applied['backup']['path'])&&hash_file('sha256',$applied['backup']['path'])===$applied['backup']['sha256'],'Pinned apply/backup failed below capacity');
    echo json_encode(['id'=>$applied['media'][0]['id'],'backup_hash'=>$applied['backup']['sha256']],JSON_THROW_ON_ERROR)."\n";exit(0);
}
$project=dirname(__DIR__);$root=sys_get_temp_dir().'/cms-media-capacity-'.bin2hex(random_bytes(6));
$oldRoot=getenv('CMS_INSTANCE_ROOT');$oldPassword=getenv('CMS_BOOTSTRAP_PASSWORD');$workers=[];
try{
    foreach(['/content-data/site-config','/private/state','/private/config'] as $path)capExpect(mkdir($root.$path,0700,true),'Fixture directory');
    file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'capacity-fixture','site_key'=>'capacity-fixture','site_name'=>'Capacity Fixture','language'=>'de'],JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_BOOTSTRAP_PASSWORD=synthetic-fixture-only-password');
    foreach([['initialize-split-databases.php',$root],['initialize-site.php','--fresh-media-catalog'],['bootstrap-admin.php','capacity-admin','Fixture Admin']] as $arguments){
        $script=array_shift($arguments);$process=proc_open([PHP_BINARY,$project.'/core/bin/'.$script,...$arguments],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        capExpect(is_resource($process),'Init process');fclose($pipes[0]);$message=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);capExpect(proc_close($process)===0,$message);
    }
    $site=splitSiteInstance();$db=splitContentDatabase();$cms=splitCmsDatabase();
    $actor=$cms->query("SELECT user_id FROM cms_users WHERE login_name='capacity-admin'")->fetchColumn();
    $dir=$root.'/content-data/content/cms/uploads';mkdir($dir,0700);
    $make=static function(int $i)use($dir,$site,$db):array{
        $id=sprintf('%032x',$i);$name=sprintf('Mineral fixture %05d.png',$i);$bytes=capPng($i);
        $asset=['asset_key'=>$id,'origin'=>'upload','legacy_media_id'=>null,'deleted'=>false,
            'legacy_record'=>['title'=>$name,'originalName'=>$name,'createdAt'=>'2024-01-01T10:00:00Z','description'=>'Synthetic metadata'],
            'files'=>[['path'=>'uploads/'.$id.'/original.png','mime_type'=>'image/png','byte_size'=>strlen($bytes),'sha256'=>hash('sha256',$bytes)]]];
        mkdir($dir.'/'.$id,0700);file_put_contents($dir.'/'.$id.'/original.png',$bytes);
        file_put_contents($dir.'/'.$id.'/asset.json',json_encode(['format'=>'hybrid-cms-upload','schema_version'=>1,'site_id'=>$site['site_id'],'asset'=>$asset],JSON_THROW_ON_ERROR));
        splitInsertUploadedMedia($db,$site['site_id'],$asset);return $asset;
    };
    $approved=$make(1);$restricted=$make(2);
    // Real native private metadata workflow followed by separate rights decisions.
    $reviewProof=[];
    foreach([[$approved,'approved','public'],[$restricted,'restricted','private']] as [$asset,$rights,$suffix]){
        $id=$asset['asset_key'];$before=splitMediaMetadataDatabaseRow($db,$site['site_id'],$id);
        $source='https://example.test/fixture-source-'.$suffix;
        splitSaveMediaMetadata($db,$site['site_id'],$id,splitMediaMetadataRevision($before),
            ['title'=>'Fixture '.$suffix,'alt_text'=>'Fixture alt','creator'=>'Synthetic creator','license'=>'Synthetic proof',
             'source_url'=>$source,'description'=>'Protected fixture description '.$suffix],$actor);
        capExpect(splitMediaMetadataDatabaseRow($db,$site['site_id'],$id)['rights_status']==='unverified','Metadata implicitly approved');
        splitSaveMediaReview($db,$site['site_id'],$asset,$rights,'unverified',$actor);
        $reviewPath=splitMediaReviewPath($id);
        $reviewProof[$id]=['path'=>$reviewPath,'hash'=>hash_file('sha256',$reviewPath),'rights'=>$rights,'source'=>$source,'description'=>'Protected fixture description '.$suffix];
    }
    // Genuine below-capacity pinned apply still works with its exact backup and no rights grant.
    mkdir($root.'/content-data/site-resources',0700);
    $pinnedManifest=static function(array $ids)use($root,$site):void{
        $pins=[];$facts=[];
        foreach($ids as $i){$name='pinned-'.$i.'.png';$bytes=capPng($i);file_put_contents($root.'/content-data/site-resources/'.$name,$bytes);
            $pins[$name]=['file'=>$name,'sha256'=>hash('sha256',$bytes)];
            $facts[$name]=['title'=>'Synthetic pinned image','mime'=>'image/png','alt'=>null,'creator'=>null,'note'=>'Fixture rights unverified','source_url'=>'https://example.test/'.$name];}
        file_put_contents($root.'/private/config/trusted-presentation.json',json_encode(['schema'=>1,'site_id'=>$site['site_id'],'pages'=>[],'assets'=>$pins,'pinned_media'=>$facts],JSON_THROW_ON_ERROR));
    };
    $pinnedManifest([9000]);
    $process=proc_open([PHP_BINARY,__FILE__,'--pinned-positive'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    capExpect(is_resource($process),'Pinned fixture process');fclose($pipes[0]);$result=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);capExpect(proc_close($process)===0,$errors);
    $pinnedResult=json_decode($result,true,16,JSON_THROW_ON_ERROR);$pinnedRow=splitMediaMetadataDatabaseRow($db,$site['site_id'],$pinnedResult['id']);
    capExpect($pinnedRow['rights_status']==='unverified'&&$pinnedRow['source_url']==='https://example.test/pinned-9000.png','Pinned source or rights changed');
    $backups=glob($root.'/private/backups/pinned-media-*');capExpect(count($backups)===1,'Pinned backup missing');
    $pinnedBackup=$backups[0].'/content.sqlite';capExpect(hash_file('sha256',$pinnedBackup)===$pinnedResult['backup_hash'],'Pinned backup inconsistent');
    // A DB insertion error must roll back and retain the existing pending recovery evidence.
    $db->exec("CREATE TRIGGER fixture_upload_abort BEFORE INSERT ON media_assets WHEN NEW.title='Rollback fixture.png' BEGIN SELECT RAISE(ABORT,'synthetic rollback'); END");
    capReject(fn()=>splitStoreMediaBytes($db,$site,capPng(7000),'Rollback fixture.png',$actor),'Injected upload failure accepted');
    $db->exec('DROP TRIGGER fixture_upload_abort');
    capExpect(splitPendingMediaUploadCount($root)===1&&(int)$db->query('SELECT COUNT(*) FROM media_assets')->fetchColumn()===3,'Rollback or pending recovery semantics changed');
    // Count only validated identities; legitimate DB-only rows still consume capacity.
    $db->beginTransaction();for($i=3;$i<=4997;$i++)$make($i);
    $insert=$db->prepare("INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,checksum,title,rights_status,created_at,status,deleted,metadata_json) VALUES(?,?,?,?,?,?,?,'unverified','2024-01-01T10:00:00Z','active',0,'{}')");
    $dbOnly=str_repeat('e',32);$insert->execute([$site['site_id'],$dbOnly,$dbOnly,'image','image/png',str_repeat('a',64),'Unmaterialized native row']);
    $foreign=str_repeat('f',32);$insert->execute(['foreign-site',$foreign,$foreign,'image','image/png',str_repeat('b',64),'Foreign site fixture']);$db->commit();
    capExpect(splitMediaCapacityCount($root,$site)===4998&&splitMediaCapacityCount($root,$site,$db)===4999,'Filesystem/DB union or site isolation failed');
    $picker=splitMediaPickerPage($db,$site['site_id'],'Mineral fixture',100);
    capExpect($picker['total']===4995&&$picker['page_count']===45,'Native paginated picker lost entries');
    $catalog=$root.'/content-data/content/cms/media-catalog.json';$original=file_get_contents($catalog);
    $legacy=json_decode($original,true,32,JSON_THROW_ON_ERROR);
    $legacy['assets']=[['asset_key'=>$approved['asset_key'],'legacy_media_id'=>'1','deleted'=>false,'legacy_record'=>[],'files'=>[]]];
    file_put_contents($catalog,json_encode($legacy,JSON_THROW_ON_ERROR));
    capReject(fn()=>splitMediaCapacityCount($root,$site,$db),'Duplicate cross-origin ID accepted');file_put_contents($catalog,$original);
    $wrong=$dir.'/invalid-entry';mkdir($wrong,0700);
    capReject(fn()=>splitMediaCapacityCount($root,$site,$db),'Invalid directory accepted');rmdir($wrong);
    $record=$dir.'/'.sprintf('%032x',4997).'/asset.json';$recordOriginal=file_get_contents($record);
    file_put_contents($record,'{invalid');capReject(fn()=>splitMediaCapacityCount($root,$site,$db),'Corrupt metadata accepted');file_put_contents($record,$recordOriginal);
    $foreignRecord=json_decode($recordOriginal,true,32,JSON_THROW_ON_ERROR);$foreignRecord['site_id']='foreign-site';
    file_put_contents($record,json_encode($foreignRecord,JSON_THROW_ON_ERROR));capReject(fn()=>splitMediaCapacityCount($root,$site,$db),'Foreign upload metadata accepted');file_put_contents($record,$recordOriginal);
    foreach([0,-1,SPLIT_MEDIA_ASSET_LIMIT+1,2] as $bad)capReject(fn()=>splitAssertMediaCapacity($root,$site,$db,$bad),'Impossible admission accepted');
    // Explicit pinned media batch must obey the same cap, before backup or file writes.
    $pinnedManifest([9001,9002]);
    foreach(['--dry-run','--apply'] as $mode)capReject(fn()=>splitPinnedMediaRun($mode),'Pinned batch bypassed combined capacity');
    capExpect(glob($root.'/private/backups/pinned-media-*')===$backups&&hash_file('sha256',$pinnedBackup)===$pinnedResult['backup_hash'],'Rejected pinned batch changed backup');
    $requestedBefore=(int)$cms->query("SELECT COUNT(*) FROM cms_audit_events WHERE action='media.upload.requested'")->fetchColumn();
    $completedBefore=(int)$cms->query("SELECT COUNT(*) FROM cms_audit_events WHERE action='media.upload.completed'")->fetchColumn();
    // Two actual separate writer processes compete for the last remaining slot.
    for($i=0;$i<2;$i++){
        $process=proc_open([PHP_BINARY,__FILE__,'--worker'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        capExpect(is_resource($process),'Concurrent process');fclose($pipes[0]);$workers[]=[$process,$pipes];
    }
    $statuses=[];$outputs=[];
    foreach($workers as [$process,$pipes]){$outputs[]=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$statuses[]=proc_close($process);}
    $workers=[];sort($statuses);
    capExpect($statuses===[0,2],'Concurrent capacity reservation failed: '.json_encode($outputs));
    capExpect(splitMediaCapacityCount($root,$site,$db)===SPLIT_MEDIA_ASSET_LIMIT,'Last slot not counted');
    capExpect(splitPendingMediaUploadCount($root)===1,'Rejected capacity created pending files');
    capExpect((int)$cms->query("SELECT COUNT(*) FROM cms_audit_events WHERE action='media.upload.requested'")->fetchColumn()===$requestedBefore+1
        &&(int)$cms->query("SELECT COUNT(*) FROM cms_audit_events WHERE action='media.upload.completed'")->fetchColumn()===$completedBefore+1,'Rejected capacity created audit request');
    $newStatus=$db->query("SELECT rights_status FROM media_assets WHERE title='Concurrent fixture.png'")->fetchColumn();
    capExpect($newStatus==='unverified','New upload became public');
    foreach($reviewProof as $id=>$proof){
        $row=splitMediaMetadataDatabaseRow($db,$site['site_id'],$id);
        capExpect($row['rights_status']===$proof['rights']&&$row['source_url']===$proof['source']
            &&splitMediaEditorialDescription($row)===$proof['description']&&hash_file('sha256',$proof['path'])===$proof['hash'],
            'Existing approved/restricted rights or private source proof changed');
    }
    capReject(fn()=>splitStoreMediaBytes($db,$site,capPng(8002),'Full fixture.png',$actor),'Full capacity accepted new upload');
    capExpect($db->query('PRAGMA integrity_check')->fetchColumn()==='ok'&&$db->query('PRAGMA foreign_key_check')->fetch()===false,'Media integrity lost');
    echo "Media capacity: streamed validated union, DB-only/foreign/duplicate/corruption guards, existing review/source unchanged, pinned cap, real competing writers, rollback and pending recovery passed.\n";
}finally{
    foreach($workers as [$process,$pipes]){if(is_resource($process)){proc_terminate($process);proc_close($process);}}
    putenv($oldRoot===false?'CMS_INSTANCE_ROOT':'CMS_INSTANCE_ROOT='.$oldRoot);putenv($oldPassword===false?'CMS_BOOTSTRAP_PASSWORD':'CMS_BOOTSTRAP_PASSWORD='.$oldPassword);
    if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()&&!$entry->isLink()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);}
}
