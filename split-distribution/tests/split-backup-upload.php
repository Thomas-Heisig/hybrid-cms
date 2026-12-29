<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-backup-upload.php';
$root=sys_get_temp_dir().'/split-backup-upload-test-'.bin2hex(random_bytes(8));
function expect(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function reject(callable $fn,string $m):void{try{$fn();}catch(Throwable){return;}throw new RuntimeException($m);}
function removeFixture(string $p):void{if(is_link($p)||!is_dir($p)){unlink($p);return;}foreach(new FilesystemIterator($p)as $e)removeFixture($e->getPathname());rmdir($p);}
function cmd(array $args):array{$p=proc_open([PHP_BINARY,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$o=stream_get_contents($pipes[1]);$e=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return[proc_close($p),$o,$e];}
function input(string $s){$f=fopen('php://temp','w+b');fwrite($f,$s);rewind($f);return $f;}
$site=['site_id'=>'fixture','site_key'=>'fixture'];$key=str_repeat('a',64);$owner='fixture:admin';$flags=['--confirm-stopped','--confirm-encrypted-storage','--confirm-private-target'];
try{
    // Fast regression for 64-bit resume offsets independent of the optional full large transfer.
    $offsetDir=$root.'/large-offset';mkdir($offsetDir,0700,true);$largeOffset=1073741824+123;
    $h=fopen($offsetDir.'/backup.part','xb');expect(ftruncate($h,$largeOffset),'Large sparse fixture creation');fclose($h);
    splitBackupUploadSave($offsetDir,['owner'=>$owner,'key'=>$key,'size'=>$largeOffset+4,'offset'=>$largeOffset,'sealed'=>false]);
    $chunk=input('test');$largeResult=splitBackupUploadAppend($offsetDir,$owner,$key,$largeOffset,4,hash('sha256','test'),$chunk);fclose($chunk);
    expect($largeResult['complete']&&$largeResult['offset']===$largeOffset+4,'Resume offset above one GiB');
    splitBackupUploadCancel($offsetDir,$owner,$key);
    $source=$root.'/source';foreach(['public','core','content-data/site-config','private/config','private/state']as $d)mkdir($source.'/'.$d,0700,true);
    file_put_contents($source.'/release-manifest.json','{"schemaVersion":5}');file_put_contents($source.'/content-data/site-config/site.json',json_encode($site));
    foreach(['content','cms']as $db){$pdo=new PDO('sqlite:'.$source.'/private/state/'.$db.'.sqlite');$pdo->exec('CREATE TABLE fixture(value TEXT);INSERT INTO fixture VALUES (\'data\')');$pdo=null;}
    file_put_contents($source.'/private/config/test-secret','fixture-only');file_put_contents($source.'/public/index.php','<?php echo "fixture";');file_put_contents($source.'/core/fixture.php','<?php');
    $size=in_array('--large',$argv,true)?1073741824+1048576:2097152;
    $file=fopen($source.'/content-data/media.bin','x+b');ftruncate($file,$size);fseek($file,$size-1);fwrite($file,'X');fclose($file);
    $project=dirname(__DIR__);$zipPath=$root.'/fixture.zip';[$code,$out,$err]=cmd([$project.'/core/bin/pack-instance-backup.php',$source,$zipPath,...$flags]);expect($code===0,'Pack: '.$err);
    $archiveBytes=filesize($zipPath);expect($archiveBytes>$size,'Actual archive size');
    $host=$root.'/host';foreach(['public','core','content-data/site-config','private/config','private/state']as $d)mkdir($host.'/'.$d,0700,true);
    copy($source.'/release-manifest.json',$host.'/release-manifest.json');copy($source.'/content-data/site-config/site.json',$host.'/content-data/site-config/site.json');
    $dir=splitBackupUploadDir($host);$start=splitBackupUploadStart($dir,$owner,$key,$archiveBytes);expect($start['offset']===0,'Start');
    reject(fn()=>splitBackupUploadStart($dir,'other',$key,$archiveBytes),'Owner bypass');
    reject(fn()=>splitBackupUploadAppend($dir,$owner,$key,0,4,str_repeat('0',64),input('abcd')),'Invalid SHA accepted');
    expect(filesize($dir.'/backup.part')===0,'Bad chunk leaked bytes');
    reject(fn()=>splitBackupUploadAppend($dir,$owner,$key,0,5,hash('sha256','abcd'),input('abcd')),'Truncated chunk accepted');
    reject(fn()=>splitBackupUploadAppend($dir,$owner,$key,5,4,hash('sha256','abcd'),input('abcd')),'Future offset accepted');
    $startMemory=memory_get_usage(true);$sourceStream=fopen($zipPath,'rb');$offset=0;
    while(!feof($sourceStream)){$bytes=fread($sourceStream,SPLIT_BACKUP_CHUNK);if($bytes==='')break;$chunk=input($bytes);$state=splitBackupUploadAppend($dir,$owner,$key,$offset,strlen($bytes),hash('sha256',$bytes),$chunk);fclose($chunk);$offset+=strlen($bytes);expect($state['offset']===$offset,'Offset mismatch');if($offset===SPLIT_BACKUP_CHUNK){$retry=splitBackupUploadStart($dir,$owner,$key,$archiveBytes);expect($retry['offset']===$offset,'Interrupted resume');$chunk=input($bytes);$retry=splitBackupUploadAppend($dir,$owner,$key,0,strlen($bytes),hash('sha256',$bytes),$chunk);fclose($chunk);expect($retry['offset']===$offset,'Duplicate request changed authoritative offset');}}
    fclose($sourceStream);$state=splitBackupUploadSeal($dir,$owner,$key,$site);expect($state['sealed']&&$state['offset']===$archiveBytes,'Seal');
    expect(hash_file('sha256',$zipPath)===hash_file('sha256',$dir.'/received.zip'),'Uploaded hash differs');
    expect(memory_get_peak_usage(true)-$startMemory<33554432,'Unbounded PHP memory use');
    $unpacked=$root.'/unpacked';[$code,$out,$err]=cmd([$project.'/core/bin/unpack-instance-backup.php',$host,$dir.'/received.zip',$unpacked,...$flags]);expect($code===0,'Unpack: '.$err);
    expect(hash_file('sha256',$source.'/content-data/media.bin')===hash_file('sha256',$unpacked.'/content-data/media.bin')&&file_get_contents($unpacked.'/private/config/test-secret')==='fixture-only','Restored file hash/protection');
    $bad=$root.'/bad.zip';
    $makeSmallArchive=static function(string $bad,array $site,callable $extra):void{$z=new ZipArchive();$z->open($bad,ZipArchive::CREATE|ZipArchive::OVERWRITE);
        foreach(['release-manifest.json'=>'{"schemaVersion":5}','content-data/site-config/site.json'=>json_encode($site),'private/state/cms.sqlite'=>'fixture','private/state/content.sqlite'=>'fixture'] as $name=>$value)$z->addFromString($name,$value);
        $extra($z);$z->close();};
    $makeSmallArchive($bad,$site,static fn($z)=>$z->addFromString('public/valid','x'));
    expect(splitBackupZipInspect($bad,$site)['expanded_bytes']>0,'Baseline attack fixture invalid');
    foreach(['../escape','public/../../escape','public\\evil','private/backups/received.zip','private/BACKUPS/received.zip','public/CON','public/evil:alternate'] as $name){
        $makeSmallArchive($bad,$site,static fn($z)=>$z->addFromString($name,'x'));
        reject(fn()=>splitBackupZipInspect($bad,$site),'Traversal accepted: '.$name);}
    foreach(['private/config/owner-bootstrap.json','private/config/web-setup.json',
        'private/config/web-setup-attempts.json','private/config/web-setup-journal.json',
        'private/config/.web-setup-stage-fixture/state/cms.sqlite','private/state/.web-setup-probe-fixture',
        'content-data/site-config/.web-setup-probe-fixture'] as $name){
        $makeSmallArchive($bad,$site,static fn($z)=>$z->addFromString($name,'fixture-only'));
        reject(fn()=>splitBackupZipInspect($bad,$site),'Ephemeral setup authorization accepted: '.$name);}
    $makeSmallArchive($bad,$site,static function($z){$z->addFromString('public/bomb',str_repeat('A',2097152));$z->setCompressionName('public/bomb',ZipArchive::CM_DEFLATE,9);});
    reject(fn()=>splitBackupZipInspect($bad,$site),'ZIP bomb accepted');
    $makeSmallArchive($bad,$site,static function($z){$z->addFromString('public/Link','../../escape');$index=$z->locateName('public/Link');$z->setExternalAttributesIndex($index,ZipArchive::OPSYS_UNIX,0120777<<16);});
    reject(fn()=>splitBackupZipInspect($bad,$site),'ZIP symlink accepted');
    $makeSmallArchive($bad,$site,static function($z){$z->addFromString('public/File','x');$z->addFromString('public/file','x');});
    reject(fn()=>splitBackupZipInspect($bad,$site),'Case collision accepted');
    reject(fn()=>splitBackupZipInspect($zipPath,['site_id'=>'foreign','site_key'=>'foreign']),'Wrong tenant accepted');
    // Endpoint authorization and CSRF guards are tested against stub identity only; no real user records.
    $http=$root.'/http';mkdir($http.'/public',0700,true);mkdir($http.'/core/app',0700,true);
    copy($project.'/public/admin-backup-upload.php',$http.'/public/admin-backup-upload.php');copy($project.'/core/app/split-backup-upload.php',$http.'/core/app/split-backup-upload.php');
    copy($project.'/core/app/split-backup-paths.php',$http.'/core/app/split-backup-paths.php');
    file_put_contents($http.'/core/app/split-runtime.php', '<?php function splitSecurityHeaders($admin){} function splitSiteInstance(){return ["site_id"=>"fixture"];} function splitCurrentUser(){return getenv("FIXTURE_ROLE")==="none"?null:["role_key"=>getenv("FIXTURE_ROLE"),"user_id"=>"fixture"]; } function csrfToken(){return "correct";} function splitRuntimeRoot(){return getenv("FIXTURE_ROOT");}');
    $guard=$http.'/guard.php';file_put_contents($guard,'<?php putenv("FIXTURE_ROLE=".$argv[1]); putenv("FIXTURE_ROOT=".$argv[3]); $_SERVER=["REQUEST_METHOD"=>"POST","HTTP_X_BACKUP_ACTION"=>"status","HTTP_X_CSRF_TOKEN"=>$argv[2]]; require __DIR__."/public/admin-backup-upload.php";');
    foreach([['none','correct'],['editor','correct'],['admin','incorrect']] as [$role,$token]){[$code,$out]=cmd([$guard,$role,$token,$http]);$response=json_decode($out,true,8,JSON_THROW_ON_ERROR);expect(isset($response['error'])&&!is_dir($http.'/private/backups'),'Unauthorized endpoint wrote state');}
    mkdir($http.'/private',0700);[$code,$out]=cmd([$guard,'admin','correct',$http]);$response=json_decode($out,true,8,JSON_THROW_ON_ERROR);expect($response['active']===false&&is_dir($http.'/private/backups/reception'),'Authorized endpoint not functional');
    echo json_encode(['status'=>'passed','archive_bytes'=>$archiveBytes,'peak_php_bytes'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";
}finally{if(is_dir($root))removeFixture($root);}
