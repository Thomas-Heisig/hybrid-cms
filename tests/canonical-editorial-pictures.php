<?php
declare(strict_types=1);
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
$tmp=$argv[1]??'';check(is_dir($tmp)&&realpath($tmp)===$tmp,'Isolated fixture directory required');
$image=imagecreatetruecolor(100,80);
imagefilledrectangle($image,0,0,99,79,imagecolorallocate($image,55,115,180));
ob_start();imagepng($image);$png=ob_get_clean();imagedestroy($image);
check(is_string($png)&&strlen($png)>0,'Synthetic image');
$chunk='tEXt'.'Comment'.chr(0).'PRIVATE-SYNTHETIC-METADATA';
$png=substr($png,0,33).pack('N',strlen($chunk)-4).$chunk.pack('N',crc32($chunk)).substr($png,33);
check(getimagesizefromstring($png)['mime']==='image/png','Valid source fixture with metadata');
$base=initialState(plan(['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],
    'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]]));
$items=[];
foreach([7,8,9,10,11,12,13,14] as $id){
    $item=mediaItem($id,'image/png',$id===8?'draft':'published',$id===10,$id===7?2:1);
    $item['size']=strlen($png);
    if($id===9)$item['license']=\HybridCms\Media\ARCHIVE_REVIEW_REQUIRED;
    if($id===11)$item['editorial_publish_at']='2099-01-01T00:00:00Z';
    if($id===12)$item['editorial_expires_at']='2000-01-01T00:00:00Z';
    if($id===13)$item['editorial_lifecycle']='review';
    if($id===14)$item['editorial_publish_at']='2026-01-01';
    if($id===7)$item['sourceFiles']=[['name'=>'private synthetic scan.png','mimeType'=>'image/png',
        'width'=>100,'height'=>80,'path'=>'media/'.$item['storageKey'].'/source-'.str_repeat('a',64).'.png']];
    $items[]=$item;
}
$prior=$items[0];$prior['version']=1;$prior['status']='draft';
$versions=[mediaVersion(1,$prior)];
foreach($items as $item)$versions[]=mediaVersion(count($versions)+1,$item);
$nativeMedia=['schema'=>1,'revision'=>42,'next_id'=>20,'next_version_id'=>20,'items'=>$items,'versions'=>$versions];
$manifest=['format'=>'hybrid-cms-complete-backup','version'=>1,'file_count'=>0,'total_bytes'=>0,'files'=>[]];
$root=$tmp.'/private-picture-fixture';mkdir($root,0700);
foreach($items as $item){
    if($item['deleted'])continue;
    foreach(\HybridCms\Media\itemFilePaths($item) as $path){
        $full=$root.'/'.$path;if(!is_dir(dirname($full)))mkdir(dirname($full),0700,true);
        file_put_contents($full,$png);
        $manifest['files'][]=['path'=>$path,'size'=>strlen($png),'sha256'=>hash('sha256',$png)];
        $manifest['total_bytes']+=strlen($png);$manifest['file_count']++;
    }
}
$state=attach($base,$nativeMedia,$manifest);
foreach(['json','sqlite'] as $driver){
    $s=Store::restore($driver,$tmp.'/picture-'.$driver.'.'.$driver,$state);
    $reader=new VerifiedPictures($s,$root,strtotime('2026-12-01T00:00:00Z'));
    foreach(['original','thumbnail','medium','large'] as $variant){
        $picture=$reader->picture(7,$variant);
        check(is_array($picture)&&$picture['id']===7&&$picture['version']===2&&$picture['variant']===$variant&&
            $picture['mimeType']==='image/png'&&$picture['creator']===$items[0]['creator']&&$picture['license']===$items[0]['license'],
            'Exact authorized current pointer and credit');
        check(getimagesizefromstring($picture['bytes'])['mime']==='image/png'&&
            !str_contains($picture['bytes'],'PRIVATE-SYNTHETIC-METADATA')&&!isset($picture['path'],$picture['storageKey']),
            'Only sanitized valid image returned');
    }
    foreach([0,8,9,10,11,12,13,14,999] as $id)check($reader->picture($id,'original')===null,'Non-public image refused');
    foreach(['../original','source-'.str_repeat('a',64).'.png','ORIGINAL',''] as $variant)
        check($reader->picture(7,$variant)===null,'Unreviewed variant refused');
    $path=$root.'/'.$items[0]['variants']['medium']['path'];
    file_put_contents($path,substr_replace($png,chr(ord($png[45])^1),45,1));
    check($reader->picture(7,'medium')===null,'Same-size corruption rejected');
    file_put_contents($path,$png.'extra');check($reader->picture(7,'medium')===null,'Wrong size rejected');
    unlink($path);check($reader->picture(7,'medium')===null,'Missing variant rejected');
    $other=$root.'/untrusted.png';file_put_contents($other,$png);symlink($other,$path);
    check($reader->picture(7,'medium')===null,'Even matching symlink rejected');unlink($path);
    link($other,$path);check($reader->picture(7,'medium')===null,'Hardlink rejected');unlink($path);unlink($other);
    file_put_contents($path,$png);
    check($reader->picture(7,'medium')!==null,'Exact restored file verified anew');
    $dir=dirname($path);rename($dir,$dir.'-real');symlink($dir.'-real',$dir);
    check($reader->picture(7,'medium')===null,'Directory symlink rejected');unlink($dir);rename($dir.'-real',$dir);
    check(sameSemantic($s->backup(),$state),'Picture checking never writes canonical metadata');
    echo "PASS canonical verified pictures $driver: current version, rights, manifest size/hash, path, sanitized metadata and negative gates\n";
}
