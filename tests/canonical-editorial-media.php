<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
require_once dirname(__DIR__).'/app/canonical-editorial-media.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalEditorialStore\JsonBackend;
use HybridCms\CanonicalEditorialStore\SqliteBackend;
use HybridCms\CanonicalEditorialMedia\Reader;
use function HybridCms\CanonicalEditorialMedia\attach;
use function HybridCms\CanonicalEditorialMedia\nativeMedia;
use function HybridCms\CanonicalEditorialMedia\nativeManifest;
use function HybridCms\CanonicalEditorialStore\initialState;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
function check(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);}
function rejects(callable $fn,string $label):void{
    $rejected=false;try{$fn();}catch(\Throwable){$rejected=true;}
    check($rejected,$label);
}
function mediaItem(int $id,string $mime,string $status,bool $deleted=false,int $version=1):array{
    $key=substr(hash('sha256','synthetic media '.$id),0,32);$ext=\HybridCms\Media\MEDIA_FILE_TYPES[$mime];
    $youtube=$mime==='video/youtube';$path=$youtube?'':'media/'.$key.'/original.'.$ext;
    $item=['id'=>$id,'storageKey'=>$key,'filename'=>'original.'.$ext,'originalName'=>'fixture.'.$ext,
        'mimeType'=>$mime,'altText'=>'Synthetic alt','creator'=>'Fixture creator','license'=>'Fixture license',
        'path'=>$path,'createdAt'=>'2026-01-01T00:00:00Z','updatedAt'=>'2026-01-01T00:00:00Z',
        'size'=>$youtube?0:100+$id,'status'=>$status,'version'=>$version,'deleted'=>$deleted,'variants'=>[],
        'title'=>'Fictional media '.$id,'description'=>'Fixture rights metadata','location'=>'private location fixture'];
    if($youtube)$item['youtubeId']='AbCdEf01234';
    if(str_starts_with($mime,'image/')){
        foreach(['thumbnail','medium','large'] as $name)$item['variants'][$name]=[
            'name'=>$name,'path'=>'media/'.$key.'/'.$name.'.'.$ext,'width'=>100,'height'=>80];
    }
    return $item;
}
function mediaVersion(int $id,array $item):array{return ['id'=>$id,'media_id'=>$item['id'],'version_number'=>$item['version'],
    'created_at'=>'2026-01-01T00:00:00Z','change_summary'=>'Fixture history','snapshot'=>$item];}
function manifest(array $items):array{
    $files=[];$bytes=0;
    foreach($items as $item)if(!$item['deleted'])foreach(\HybridCms\Media\itemFilePaths($item) as $path){
        $size=$path===$item['path']?$item['size']:55;
        // Only synthetic declared digest strings. No binary file is generated or read.
        $files[]=['path'=>$path,'size'=>$size,'sha256'=>hash('sha256','fixture manifest '.$path)];$bytes+=$size;
    }
    return ['format'=>'hybrid-cms-complete-backup','version'=>1,'file_count'=>count($files),'total_bytes'=>$bytes,'files'=>$files];
}
$tmp=$argv[1]??'';check(is_dir($tmp),'Isolated fixture directory required');
$native=['content'=>[['id'=>1,'type'=>'post','slug'=>'article','title'=>'Article','excerpt'=>'','body'=>'Fixture','body_format'=>'plain','status'=>'published','version'=>1,'published_version_id'=>1]],
    'versions'=>[['id'=>1,'content_id'=>1,'version_number'=>1,'published'=>true,'snapshot'=>['type'=>'post','slug'=>'article','title'=>'Article','excerpt'=>'','body'=>'Fixture','body_format'=>'plain','status'=>'published','image'=>'media:7']]],
    'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]];
$plan=plan($native);$base=initialState($plan);
$approved=mediaItem(7,'image/jpeg','published',false,2);$sourcePath='media/'.$approved['storageKey'].'/source-'.str_repeat('a',64).'.jpg';
$approved['sourceFiles']=[['name'=>'private original scan.jpg','mimeType'=>'image/jpeg','width'=>1200,'height'=>900,'path'=>$sourcePath]];
$prior=$approved;$prior['version']=1;$prior['status']='draft';$prior['creator']=\HybridCms\Media\ARCHIVE_REVIEW_REQUIRED;
$draft=mediaItem(12,'application/pdf','draft');
$unresolved=mediaItem(18,'image/png','published');$unresolved['license']=\HybridCms\Media\ARCHIVE_REVIEW_REQUIRED;
$withdrawn=mediaItem(22,'application/pdf','draft',false,2);$older=$withdrawn;$older['version']=1;$older['status']='published';
$deleted=mediaItem(31,'image/webp','published',true,2);$oldDeleted=$deleted;$oldDeleted['version']=1;$oldDeleted['deleted']=false;
$youtube=mediaItem(44,'video/youtube','published');
$scheduled=mediaItem(50,'application/pdf','published');$scheduled['editorial_publish_at']='2099-01-01T00:00:00Z';
$expired=mediaItem(51,'application/pdf','published');$expired['editorial_expires_at']='2000-01-01T00:00:00Z';
$audioMetadata=mediaItem(58,'audio/mpeg','draft'); // metadata only, no audio bytes.
$ambiguous=mediaItem(59,'application/pdf','published');$ambiguous['editorial_publish_at']='2026-01-01';
$review=mediaItem(60,'application/pdf','published');$review['editorial_lifecycle']='review';
$trashed=mediaItem(61,'application/pdf','published');$trashed['editorial_trashed']='1';
$validWindow=mediaItem(62,'application/pdf','published');$validWindow['editorial_publish_at']='2000-01-01T00:00:00Z';$validWindow['editorial_expires_at']='2099-01-01T00:00:00Z';
$items=[$approved,$draft,$unresolved,$withdrawn,$deleted,$youtube,$scheduled,$expired,$audioMetadata,$ambiguous,$review,$trashed,$validWindow];
$versions=[mediaVersion(2,$prior),mediaVersion(5,$approved),mediaVersion(7,$draft),mediaVersion(9,$unresolved),
    mediaVersion(12,$older),mediaVersion(14,$withdrawn),mediaVersion(17,$oldDeleted),mediaVersion(20,$deleted),
    mediaVersion(22,$youtube),mediaVersion(24,$scheduled),mediaVersion(26,$expired),mediaVersion(29,$audioMetadata),mediaVersion(30,$ambiguous),mediaVersion(31,$review),mediaVersion(32,$trashed),mediaVersion(33,$validWindow)];
$nativeMedia=['schema'=>1,'revision'=>42,'next_id'=>70,'next_version_id'=>40,'items'=>$items,'versions'=>$versions];
$manifest=manifest($items);
$state=attach($base,$nativeMedia,$manifest);
check(sameSemantic(nativeMedia($state),$nativeMedia)&&sameSemantic(nativeManifest($state),$manifest),'exact native media evidence');
check(array_column($state['media_records'],'id')===array_column($items,'id'),'stable native IDs');
check($state['media_records'][0]['current_version_id']===5,'current identity is a version pointer');
check(!isset($state['media_records'][0]['item'],$state['media_records'][0]['snapshot']),'no duplicate editable media metadata');
$wrong=$manifest;array_pop($wrong['files']);$wrong['file_count']--;
rejects(fn()=>attach($base,$nativeMedia,$wrong),'missing active file rejected');
$wrong=$manifest;$wrong['files'][0]['sha256']='invalid';rejects(fn()=>attach($base,$nativeMedia,$wrong),'invalid digest rejected');
$wrong=$manifest;$wrong['files'][0]['size']++;$wrong['total_bytes']++;rejects(fn()=>attach($base,$nativeMedia,$wrong),'original size mismatch rejected');
$wrong=$manifest;$deletedPath=$deleted['path'];$wrong['files'][]=['path'=>$deletedPath,'size'=>10,'sha256'=>str_repeat('a',64)];$wrong['file_count']++;$wrong['total_bytes']+=10;
rejects(fn()=>attach($base,$nativeMedia,$wrong),'deleted file must not be added as active');
$wrong=$state;$wrong['media_records'][0]['current_version_id']=7;
rejects(fn()=>Store::restore('json',$tmp.'/bad-pointer.json',$wrong),'foreign media pointer refused');
$wrong=$state;$wrong['media_files'][0]['media_id']=12;
rejects(fn()=>Store::restore('json',$tmp.'/bad-owner.json',$wrong),'wrong file owner refused');
$wrong=$state;unset($wrong['media_versions']);
rejects(fn()=>Store::restore('json',$tmp.'/partial.json',$wrong),'partial boundary refused');
$wrong=$nativeMedia;$wrong['items'][0]['license']='not the pinned history';
rejects(fn()=>attach($base,$wrong,$manifest),'current item must equal native revision');
foreach(['json','sqlite'] as $driver){
    $path=$tmp.'/media-'.$driver.'.'.$driver;$s=Store::restore($driver,$path,$state);$reader=new Reader($s);
    $public=array_column($reader->publicIndex(),null,'id');
    $nativeExpected=array_values(array_filter($items,\HybridCms\Media\publiclyAvailable(...)));
    $expected=array_values(array_filter($items,fn(array $item):bool=>\HybridCms\CanonicalEditorialMedia\publicEligible($item,time())));
    check(array_keys($public)===array_column($expected,'id')&&array_diff(array_keys($public),array_column($nativeExpected,'id'))===[],'native media gate never widened');
    foreach([12,18,22,31,50,51,58,59,60,61] as $private)check($reader->publicMetadata($private)===null,'non-public media hidden');
    // Native H baseline may admit historical workflow metadata; the shared schema
    // restricts canonical publication without changing the existing pin or source metadata.
    foreach([$scheduled,$expired,$ambiguous,$review,$trashed,$validWindow] as $dated){
        check(sameSemantic($reader->editor($dated['id'])['item'],$dated),'workflow metadata exact');
    }
    check($reader->publicMetadata(62)!==null,'valid publication interval visible');
    $image=$reader->publicMetadata(7);check(array_column($image['file_candidates'],'name')===['original','thumbnail','medium','large'],'only public file candidate names');
    check(!isset($image['path'],$image['storageKey'],$image['sourceFiles'],$image['sha256'],$image['location']),'public metadata excludes private source/paths/hashes');
    check($reader->publicMetadata(44)['file_candidates']===[],'external video metadata has no native binary');
    $private=$reader->editor(31);check($private['item']['deleted']&&count($private['history'])===2&&$private['declared_files']===[],'deleted media history retained without active files');
    check(count($reader->editor(7)['declared_files'])===5,'source variant metadata retained privately');
    check($reader->evidence()['historical_paths_without_active_hash']===4,'historical removed file references not invented');
    // Ordinary content editing in the same store may not mutate the frozen media section.
    $id=$s->saveDraft(null,0,['role'=>'page','slug'=>'new-page','title'=>'Page','body'=>'Fixture','image'=>'media:7'],[],'editor');
    $s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    check($s->publicBySlug('new-page')['fields']['image']==='media:7','content references stable native media ID');
    check(sameSemantic(nativeMedia($s->backup()),$nativeMedia)&&sameSemantic(nativeManifest($s->backup()),$manifest),'content transaction preserves media boundary');
    // The same media-aware backend must support the merged editorial workflow.
    $publishedToken=$s->editor($id)['record']['edit_version'];
    $s->saveDraft($id,$publishedToken,['title'=>'Scheduled revision'],null,'editor',[
        'editorial_publish_at'=>'2099-01-01T00:00:00Z','editorial_expires_at'=>'2099-12-31T23:59:59Z']);
    check($s->publicBySlug('new-page')['fields']['title']==='Page','private scheduled draft does not change public pin');
    rejects(fn()=>$s->publish($id,$publishedToken,'editor'),'stale publish conflicts in media-aware store');
    $s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    check($s->publicBySlug('new-page')===null,'scheduled published revision hidden');
    $token=$s->editor($id)['record']['edit_version'];
    rejects(fn()=>$s->saveDraft($id,$token,['title'=>'Invalid workflow'],null,'editor',['editorial_publish_at'=>'2099-01-01']),'invalid schedule rejected atomically');
    check($s->editor($id)['record']['edit_version']===$token,'invalid schedule does not change revision token');
    $s->saveDraft($id,$token,['title'=>'Current revision'],null,'editor',[
        'editorial_publish_at'=>'2000-01-01T00:00:00Z','editorial_expires_at'=>'2099-12-31T23:59:59Z']);
    $s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    check($s->publicBySlug('new-page')['fields']['title']==='Current revision','valid active window published');
    $withdrawToken=$s->editor($id)['record']['edit_version'];
    $s->withdraw($id,$withdrawToken,'editor');
    check($s->publicBySlug('new-page')===null,'withdrawn content absent without changing media rights');
    check(sameSemantic($reader->publicIndex(),array_values($public)),'all media visibility unchanged after content workflow');
    check(sameSemantic(nativeMedia($s->backup()),$nativeMedia)&&sameSemantic(nativeManifest($s->backup()),$manifest),'workflow transactions preserve all media evidence');
    // Simulate an illicit internal write; both backends refuse and roll back.
    $backend=$driver==='json'?new JsonBackend($path,false):new SqliteBackend($path,false);
    rejects(fn()=>$backend->change(function(array &$value):void{$value['media_versions'][0]['snapshot']['license']='tampered';}),'media history cannot be changed');
    rejects(fn()=>$backend->change(function(array &$value):void{$value['media_files'][0]['sha256']=str_repeat('b',64); }),'declared byte hash cannot be changed');
    $after=$s->backup();check(sameSemantic(nativeMedia($after),$nativeMedia)&&sameSemantic(nativeManifest($after),$manifest),'boundary rollback exact');
    $opposite=$driver==='json'?'sqlite':'json';$copy=Store::restore($opposite,$tmp.'/media-copy-'.$driver.'.'.$opposite,$after);
    check(sameSemantic($copy->backup(),$after)&&sameSemantic((new Reader($copy))->publicIndex(),$reader->publicIndex()),'cross-driver media backup restore exact');
    check(sameSemantic(Store::open($driver,$path)->backup(),$after),'reopen exact');
    if($driver==='sqlite'){
        $db=new PDO('sqlite:'.$path);$db->exec("UPDATE canonical_media_files SET sha256='".str_repeat('f',64)."' WHERE id=".$db->quote($manifest['files'][0]['path']));
        rejects(fn()=>Store::open('sqlite',$path),'SQLite file index tampering denied');
    }
    // Existing old stores without a media boundary retain their original schema and behavior.
    $old=Store::restore($driver,$tmp.'/old-'.$driver.'.'.$driver,$base);
    check(sameSemantic($old->backup(),$base),'old schema compatible');
    rejects(fn()=>(new Reader($old))->publicIndex(),'no silent media fallback');
    echo "PASS canonical media $driver: native IDs, immutable histories, rights, metadata-only manifest, cross-driver restore and tamper gates\n";
}
