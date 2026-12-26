<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('CMS_CANONICAL_ISOLATED_TEST')!=='1')exit(1);
require_once dirname(__DIR__).'/app/starter.php';
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
require_once dirname(__DIR__).'/app/canonical-editorial-pictures.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalEditorialMedia\VerifiedPictures;
use function HybridCms\CanonicalEditorialMedia\attach;
use function HybridCms\CanonicalEditorialStore\initialState;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
function check(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);}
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
$image=imagecreatetruecolor(100,80);
imagefilledrectangle($image,0,0,99,79,imagecolorallocate($image,55,115,180));
ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
check(is_string($png)&&strlen($png)>0,'Synthetic image');
$chunk='tEXt'.'Comment'.chr(0).'PRIVATE-SYNTHETIC-METADATA';
$png=substr($png,0,33).pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk)).substr($png,33);
check(getimagesizefromstring($png)['mime']==='image/png','Valid source fixture with metadata');
$native=starterStorage();
check($native->editorContents()===[]&&$native->structuredItems(false)===[]&&$native->listRedirects()===[],'empty native fixture');
$config=starterReadJson(starterPrivateFile('storage.json'),4096);$driver=$config['driver'];
$directory=starterPrivate().'/canonical-isolated';check(mkdir($directory,0700),'isolated directory');
$body="## Picture heading\n\n![Synthetic alt](media:7)\n\n![Private picture](media:8)\n\n![Corrupt picture](media:9)\n\nVisible fixture text.";
$row=['type'=>'post','title'=>'Verified picture article','slug'=>'picture-fixture','excerpt'=>'Fixture','body'=>$body,'body_format'=>'structured','status'=>'published'];
$base=initialState(plan(['content'=>[['id'=>1,'version'=>1,'published_version_id'=>1]+$row],
    'versions'=>[['id'=>1,'content_id'=>1,'version_number'=>1,'published'=>true,'snapshot'=>$row]],
    'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]]));
$items=[];
foreach([7,8,9,10] as $id){
    $item=mediaItem($id,'image/png',$id===8?'draft':'published',false,$id===7?2:1);
    $item['size']=strlen($png);
    if($id===10)$item['license']=\HybridCms\Media\ARCHIVE_REVIEW_REQUIRED;
    $items[]=$item;
}
$prior=$items[0];$prior['version']=1;$prior['status']='draft';
$versions=[mediaVersion(1,$prior)];
foreach($items as $item)$versions[]=mediaVersion(count($versions)+1,$item);
$nativeMedia=['schema'=>1,'revision'=>42,'next_id'=>20,'next_version_id'=>20,'items'=>$items,'versions'=>$versions];
$manifest=['format'=>'hybrid-cms-complete-backup','version'=>1,'file_count'=>0,'total_bytes'=>0,'files'=>[]];
$root=$directory.'/pictures';mkdir($root,0700);
foreach($items as $item)foreach(\HybridCms\Media\itemFilePaths($item) as $path){
    $full=$root.'/'.$path;if(!is_dir(dirname($full)))mkdir(dirname($full),0700,true);
    file_put_contents($full,$item['id']===9&&$path===$item['variants']['medium']['path']?substr_replace($png,chr(ord($png[45])^1),45,1):$png);
    $manifest['files'][]=['path'=>$path,'size'=>strlen($png),'sha256'=>hash('sha256',$png)];
    $manifest['total_bytes']+=strlen($png);$manifest['file_count']++;
}
$state=attach($base,$nativeMedia,$manifest);
Store::restore($driver,$directory.'/editorial.'.$driver,$state);
starterAtomicJson($directory.'/test.json',['kind'=>'canonical-editorial-http-fixture-v1','driver'=>$driver,'installation'=>$config['installation']]);
