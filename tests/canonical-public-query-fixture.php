<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__).'/app/starter.php';
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
use HybridCms\CanonicalEditorialStore\Store;
use function HybridCms\CanonicalEditorialMigration\plan;
$mode=$argv[1]??'';$file=$argv[2]??'';
$s=starterStorage();
if($s->editorContents()!==[]||$s->structuredItems(false)!==[]||$s->listRedirects()!==[])throw new LogicException('Empty fixture required');
if($mode==='native'){
    if(!$s->structuredVersioningReady())$s->migrateStructuredVersions();
    $body=['slug'=>'fixture-page','title'=>'Fixture public page','excerpt'=>'Public excerpt','body'=>'Fixture public narrative','body_format'=>'plain','type'=>'page','status'=>'published'];
    $id=$s->save(0,1,$body);
    $row=$s->editorPage($id);
    $s->save($id,$row['version'],array_replace($body,['status'=>'draft','body'=>'PRIVATE DISPOSABLE DRAFT MARKER']));
    $s->save(0,1,array_replace($body,['slug'=>'fixture-private','title'=>'PRIVATE DISPOSABLE DRAFT MARKER','status'=>'draft']));
    $topic=$s->saveStructuredItem(0,0,['type'=>'topic','slug'=>'fixture-topic','title'=>'Fixture public topic','summary'=>'Public topic','body'=>'Fixture public topic','status'=>'published'],[]);
    $s->saveStructuredItem(0,0,['type'=>'chapter','slug'=>'fixture-chapter','title'=>'Fixture public chapter','summary'=>'Public chapter','body'=>'Fixture public chapter','status'=>'published'],['belongsTo'=>[$topic]]);
    $s->saveStructuredItem(0,0,['type'=>'chapter','slug'=>'fixture-hidden','title'=>'PRIVATE DISPOSABLE DRAFT MARKER','summary'=>'','body'=>'Fixture hidden','status'=>'draft'],[]);
    $snapshot=$s->exportSnapshot();
    $keys=['content','versions','working_drafts','structured_content','structured_versions','structured_relations','redirects'];
    file_put_contents($file,json_encode(array_intersect_key($snapshot,array_fill_keys($keys,true)),JSON_THROW_ON_ERROR),LOCK_EX);
}elseif($mode==='canonical'){
    if(getenv('CMS_CANONICAL_ISOLATED_TEST')!=='1')exit(1);
    $data=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
    $config=starterReadJson(starterPrivateFile('storage.json'),4096);
    $driver=$config['driver'];if(!in_array($driver,['json','sqlite'],true))throw new LogicException('Fixture driver invalid');
    $dir=starterPrivate().'/canonical-isolated';if(!mkdir($dir,0700))throw new LogicException('Fixture exists');
    Store::fromPlan($driver,$dir.'/editorial.'.$driver,plan($data));
    starterAtomicJson($dir.'/test.json',['kind'=>'canonical-editorial-http-fixture-v1','driver'=>$driver,'installation'=>$config['installation']]);
}else throw new LogicException('Unknown fixture mode');
