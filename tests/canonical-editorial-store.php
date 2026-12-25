<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
use HybridCms\CanonicalEditorialStore\Store;
use function HybridCms\CanonicalEditorialMigration\plan;
function check(bool $valid,string $label):void {if(!$valid)throw new LogicException($label);}
function same(array $a,array $b):bool {return \HybridCms\CanonicalEditorialMigration\sameSemantic($a,$b);}
function role(string $role,string $slug,string $title,string $body):array {return compact('role','slug','title','body')+['format'=>'plain'];}
$tmp=$argv[1]??'';check(is_dir($tmp),'Isolated temp dir required');
$native=['content'=>[['id'=>1,'type'=>'page','slug'=>'gleich','title'=>'A','excerpt'=>'Kurzer Text','body'=>'A live','body_format'=>'plain','status'=>'published','version'=>2,'published_version_id'=>1]],
'versions'=>[
    ['id'=>1,'content_id'=>1,'version_number'=>1,'published'=>true,'snapshot'=>['type'=>'page','slug'=>'gleich','title'=>'A','excerpt'=>'','body'=>'A live','body_format'=>'plain','status'=>'published']],
    ['id'=>2,'content_id'=>1,'version_number'=>2,'published'=>false,'snapshot'=>['type'=>'page','slug'=>'draft-a','title'=>'A Entwurf','excerpt'=>'','body'=>'A secret','body_format'=>'plain','status'=>'draft']]],
'working_drafts'=>[['content_id'=>1,'base_version_id'=>1,'snapshot'=>['type'=>'page','slug'=>'draft-a','title'=>'A Entwurf','excerpt'=>'','body'=>'A secret','body_format'=>'plain','status'=>'draft']]],
'structured_content'=>[['id'=>1,'type'=>'topic','slug'=>'gleich','title'=>'B','summary'=>'','body'=>'B live','status'=>'published','version'=>1,'published_version_id'=>1]],
'structured_versions'=>[['id'=>1,'content_id'=>1,'version_number'=>1,'snapshot'=>['id'=>1,'type'=>'topic','slug'=>'gleich','title'=>'B','summary'=>'','body'=>'B live','status'=>'published','relations'=>[]]]],
'structured_relations'=>[],'redirects'=>[['id'=>1,'old_path'=>'/frueher','new_path'=>'/index.php?seite=gleich','status'=>301]]];
$p=plan($native);check($p['native_roundtrip_verified']&&$p['issues']===[],'native plan');
$extended=$native;$extended['content'][]=['id'=>9,'type'=>'post','slug'=>'zusatz','title'=>'Zusatz','excerpt'=>'','body'=>'C','body_format'=>'plain','status'=>'published','version'=>1,'published_version_id'=>9];
$extended['versions'][]=['id'=>9,'content_id'=>9,'version_number'=>1,'published'=>true,'snapshot'=>['type'=>'post','slug'=>'zusatz','title'=>'Zusatz','excerpt'=>'','body'=>'C','body_format'=>'plain','status'=>'published']];
foreach(['content','versions','structured_content','structured_versions'] as $k)$extended[$k]=array_reverse($extended[$k]);
$expanded=plan($extended);$a=array_column($p['records'],'canonical_slug','id');$b=array_column($expanded['records'],'canonical_slug','id');
foreach($a as $id=>$slug)check(($b[$id]??null)===$slug,'extra native classic row and source reorder preserve stable existing IDs and addresses');
foreach(['json','sqlite'] as $driver) {
    $file=$tmp.'/editorial-'.$driver.'.'.($driver==='json'?'json':'sqlite');$s=Store::fromPlan($driver,$file,$p);
    $a=$s->publicByLegacyRoute('/index.php?seite=gleich');$b=$s->publicByLegacyRoute('/structured.php?slug=gleich');
    check($a!==null&&$b!==null&&$a['id']!==$b['id']&&$a['fields']['body']==='A live'&&$b['fields']['body']==='B live','legacy aliases');
    check($s->publicByLegacyRoute('/frueher')['id']===$a['id'],'native redirect resolves same public identity');
    check($s->publicBySlug('draft-a')===null,'private draft hidden');$before=$s->backup();$edit=$s->editor($a['id']);$old=$edit['record']['edit_version'];
    $facet=['latitude'=>53.0,'longitude'=>8.5,'kind'=>'locality-name-point','source'=>'Synthetic source for test','source_url'=>'https://example.org/places','license'=>'CC BY 4.0','verified'=>true];
    $s->publishPlaceFacet($a['id'],$old,$facet,'editor');
    check(count($s->backup()['records'])===count($before['records'])&&$s->publicByLegacyRoute('/index.php?seite=gleich')['fields']['body']==='A live','place facet same identity and public body');
    check($s->editor($a['id'])['working']['payload']['fields']['body']==='A secret'&&count($s->publicPlaces())===1,'place facet preserves private working narrative');
    $old=$s->editor($a['id'])['record']['edit_version'];
    $s->saveDraft($a['id'],$old,role('page','neue-adresse','A neue','new secret'),[['target_id'=>$b['id'],'relation'=>'belongsTo']],'editor');
    check($s->publicByLegacyRoute('/index.php?seite=gleich')['fields']['body']==='A live','draft leaves public pin');
    check($s->publicBySlug('neue-adresse')===null,'unpublished rename hidden');
    try {$s->publish($a['id'],$old,'editor');throw new LogicException('Stale edit accepted');}catch(RuntimeException $e) { check(str_contains($e->getMessage(),'conflict'),'conflict rejected'); }
    $s->publish($a['id'],$s->editor($a['id'])['record']['edit_version'],'editor');
    check($s->publicBySlug('neue-adresse')['fields']['body']==='new secret'&&$s->publicByLegacyRoute('/index.php?seite=gleich')['id']===$a['id'],'publish + legacy address');
    check($s->publicByLegacyRoute('/frueher')['id']===$a['id'],'native redirect survives canonical rename');
    check(count($s->publicRelations($a['id']))===1,'public relation from published version');
    $category=$s->saveDraft(null,0,role('category','kategorie','Kategorie',''),[],'editor');
    $place=$s->saveDraft(null,0,role('place','ort','Ort',''),[['target_id'=>$category,'relation'=>'belongsTo']],'editor');
    $menu=$s->saveDraft(null,0,role('navigation','menue','Menü',''),[['target_id'=>$place,'relation'=>'linksTo']],'editor');
    foreach([$category,$place,$menu] as $id) $s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    check($s->publicBySlug('ort')['fields']['role']==='place'&&count($s->publicRelations($place))===1,'all roles same CRUD and relation');
    try {$s->saveDraft($category,$s->editor($category)['record']['edit_version'],[],[['target_id'=>$place,'relation'=>'belongsTo']],'editor'); throw new LogicException('Hierarchy cycle accepted');}
    catch(InvalidArgumentException $e){}
    $s->saveDraft($place,$s->editor($place)['record']['edit_version'],['attributes'=>['place'=>$facet]],null,'editor');
    check(($s->publicBySlug('ort')['place']??null)===null,'place draft not public');
    $s->publish($place,$s->editor($place)['record']['edit_version'],'editor');
    check(count($s->publicRelations($place))===1&&count($s->publicPlaces())===2,'facet uses same publish and unchanged relationships');
    $s->withdraw($place,$s->editor($place)['record']['edit_version'],'editor');
    check($s->publicBySlug('ort')===null&&$s->publicRelations($menu)===[],'withdrawal hides related public targets');
    $new=$s->saveDraft(null,0,role('source','quelle','Quelle','Quelle'),[],'editor');
    check($new>max($category,$place,$menu),'allocator monotonic');
    $after=$s->backup();$oldV=array_column($before['versions'],null,'id');$newV=array_column($after['versions'],null,'id');
    foreach($oldV as $id=>$v)check(same($newV[$id],$v),'source version immutable');
    check(\HybridCms\CanonicalEditorialMigration\verifyRoundtrip($native,\HybridCms\CanonicalEditorialStore\migrationEvidence($after)),'original migration data still reconstructible');
    $opposite=$driver==='json'?'sqlite':'json';$copy=Store::restore($opposite,$tmp.'/restore-'.$driver.'.'.$opposite,$after);
    check(same($copy->backup(),$after),'cross-driver full backup/restore exact');
    check(same(Store::open($driver,$file)->backup(),$after),'reopen exact');
    try {Store::restore($driver,$file,$after);throw new LogicException('Existing target overwritten');}catch(InvalidArgumentException $e){}
    echo "PASS canonical authoritative prototype contract $driver; draft/public/withdraw/aliases/roles/relations/concurrency/roundtrip\n";
}
if(isset($argv[2])){
    $backup=json_decode(file_get_contents($argv[2]),true,64,JSON_THROW_ON_ERROR);$native=$backup['data']??$backup;
    $p=plan($native);check($p['issues']===[]&&$p['native_roundtrip_verified'],'real source plan');
    $s=Store::fromPlan('sqlite',$tmp.'/full.sqlite',$p);$state=$s->backup();
    check(\HybridCms\CanonicalEditorialMigration\verifyRoundtrip($native,\HybridCms\CanonicalEditorialStore\migrationEvidence($state)),'full source exact');
    $copy=Store::restore('json',$tmp.'/full-restore.json',$state);check(same($copy->backup(),$state),'full SQLite -> JSON exact restore');
    echo json_encode(['full_records'=>count($state['records']),'full_revisions'=>count($state['versions']),
        'legacy_routes'=>count($state['legacy_routes']),'redirects'=>count($state['legacy_redirects']),
        'source_roundtrip'=>true,'fresh_restore_exact'=>true,'cutover_allowed'=>false],JSON_THROW_ON_ERROR),"\n";
}
