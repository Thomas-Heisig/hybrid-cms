<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli'||getenv('CMS_CANONICAL_ISOLATED_TEST')!=='1') exit(1);
require_once dirname(__DIR__).'/app/starter.php';
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
use HybridCms\CanonicalEditorialStore\Store;
use function HybridCms\CanonicalEditorialMigration\plan;
$native=starterStorage();
if($native->editorContents()!==[]||$native->structuredItems(false)!==[]||$native->listRedirects()!==[]) throw new LogicException('Native fixture must be empty.');
$config=starterReadJson(starterPrivateFile('storage.json'),4096);
$driver=$config['driver'];if(!in_array($driver,['json','sqlite'],true)) throw new LogicException('Fixture driver invalid.');
$directory=starterPrivate().DIRECTORY_SEPARATOR.'canonical-isolated';
if (!mkdir($directory,0700)) throw new LogicException('Fixture directory exists.');
// Fictional pair with the same old slug, two genuinely distinct texts.
$data=['content'=>[['id'=>1,'type'=>'post','title'=>'Alter Beitrag','slug'=>'gleich','excerpt'=>'Kurz','body'=>'Publik A','body_format'=>'plain','status'=>'published','version'=>1,'published_version_id'=>1]],
'versions'=>[['id'=>1,'content_id'=>1,'version_number'=>1,'published'=>true,'snapshot'=>['type'=>'post','title'=>'Alter Beitrag','slug'=>'gleich','excerpt'=>'Kurz','body'=>'Publik A','body_format'=>'plain','status'=>'published']]],
'working_drafts'=>[],'structured_content'=>[['id'=>1,'type'=>'topic','title'=>'Altes Thema','slug'=>'gleich','summary'=>'Kurz','body'=>'Publik B','status'=>'published','version'=>1,'published_version_id'=>1]],
'structured_versions'=>[['id'=>1,'content_id'=>1,'version_number'=>1,'snapshot'=>['id'=>1,'type'=>'topic','title'=>'Altes Thema','slug'=>'gleich','summary'=>'Kurz','body'=>'Publik B','status'=>'published','relations'=>[]]]],
'structured_relations'=>[],'redirects'=>[]];
$plan=plan($data);
Store::fromPlan($driver,$directory.'/editorial.'.$driver,$plan);
starterAtomicJson($directory.'/test.json',['kind'=>'canonical-editorial-http-fixture-v1','driver'=>$driver,'installation'=>$config['installation']]);
