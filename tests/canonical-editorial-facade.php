<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-facade.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalEditorialStore\EditorialFacade;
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
foreach(['json','sqlite'] as $driver) {
    $s=Store::fromPlan($driver,$tmp.'/facade-'.$driver.'.'.$driver,$p);$api=new EditorialFacade($s);
    $a=$api->legacyEditor('classic',1);$b=$api->legacyEditor('structured',1);
    check($a['record']['id']!==$b['record']['id']&&count($api->editorList())===2,'namespaced origins one list');
    $id=$a['record']['id'];$other=$b['record']['id'];$old=$api->publicRoute('/index.php?seite=gleich');
    check($api->publicRoute('/structured.php?slug=gleich')['id']===$other,'old namespaced route');
    check($api->publicRoute('/frueher')['id']===$id,'old redirect');
    check($api->publicRoute('/index.php?inhalt='.$old['fields']['slug'])['id']===$id,'canonical detail route');
    $api->saveLegacy('classic',1,$a['record']['edit_version'],['title'=>'Neuer Entwurf','excerpt'=>'Kurz','body'=>'Privat','type'=>'category'],null,'editor');
    check(count($api->editorList('category'))===1&&count($api->publicList('category'))===0,'draft role never reaches public category overview');
    check($api->publicRoute('/index.php?seite=gleich')['fields']['body']==='A live','classic save leaves old public pin');
    check($api->publicRoute('/structured.php?slug=gleich')['fields']['body']==='B live','does not change colliding structured identity');
    $session=$api->editor($id);check($session['working']['payload']['fields']['summary']==='Kurz'&&count($session['history'])>=2,'common editor history');
    $api->publish($id,$session['record']['edit_version'],'editor');
    check(count($api->publicList('category'))===1,'public facet follows published version');
    try {$api->saveLegacy('classic',1,$a['record']['edit_version'],['title'=>'Stale'],null,'editor');throw new LogicException('stale accepted');}
    catch(RuntimeException $e){}
    try {$api->saveLegacy('structured',1,$b['record']['edit_version'],['status'=>'published'],null,'editor');throw new LogicException('hidden publication');}
    catch(InvalidArgumentException $e){}
    $api->saveLegacy('structured',1,$b['record']['edit_version'],['summary'=>'Neu','body'=>'B Entwurf'],null,'editor');
    check($api->publicRoute('/structured.php?slug=gleich')['fields']['body']==='B live','structured working save isolated');
    $place=$api->save(null,0,role('place','ort-zwei','Ort','Ortsgeschichte'),[['target_id'=>$id,'relation'=>'belongsTo']],'editor');
    $nav=$api->save(null,0,role('navigation','navigation','Navigation','Menü'),[['target_id'=>$place,'relation'=>'linksTo']],'editor');
    $overview=$api->save(null,0,role('collection','uebersicht','Übersicht','Sammlung'),[['target_id'=>$place,'relation'=>'linksTo']],'editor');
    foreach([$nav,$overview] as $entry)$api->publish($entry,$api->editor($entry)['record']['edit_version'],'editor');
    check($api->publicList('place',$id,'belongsTo')===[]&&$api->publicList(null,$nav,'linksTo')===[],'unpublished place cannot leak via navigation');
    $api->publish($place,$api->editor($place)['record']['edit_version'],'editor');
    check($api->publicList('place',$id,'belongsTo')[0]['id']===$place,'category listing derives from published relationship');
    check(count($api->publicList(null,$place,'linksTo'))===2,'reverse links from menu and overview');
    $api->save($place,$api->editor($place)['record']['edit_version'],[],[],'editor');
    check(count($api->publicList('place',$id,'belongsTo'))===1,'working relation removal cannot change public listing');
    $api->publish($place,$api->editor($place)['record']['edit_version'],'editor');
    check($api->publicList('place',$id,'belongsTo')===[],'published relation removal updates same query');
    $api->withdraw($place,$api->editor($place)['record']['edit_version'],'editor');
    check($api->publicList(null,$place,'linksTo')===[]&&$api->publicRoute('/index.php?inhalt=ort-zwei')===null,'withdrawal hides detail/menu relations');
    // Missing facts are advisory, tied to the same working revision, not a second store.
    $gap=$api->save(null,0,role('chapter','probe-kapitel','Fiktives Kapitel',''),null,'editor');
    $gapVersion=$api->editor($gap)['record']['edit_version'];$before=$s->backup();
    $find=array_values(array_filter($api->qualityQueue(),fn(array $row):bool=>$row['id']===$gap));
    check(count($find)===1&&$find[0]['edit_version']===$gapVersion&&$find[0]['tasks']===['missing_summary','missing_body','missing_chapter_parent'],'advisory gaps on one working identity');
    check(same($before,$s->backup()),'quality queue never writes');
    $api->publish($gap,$gapVersion,'editor');
    check($api->publicRoute('/index.php?inhalt=probe-kapitel')['id']===$gap,'missing facts do not stop publication');
    check(!isset($api->publicRoute('/index.php?inhalt=probe-kapitel')['tasks']),'private tasks not public');
    $work=$api->save(null,0,role('page','probe-werk','Fiktives Werk','Werktext'),null,'editor');
    $api->save($gap,$api->editor($gap)['record']['edit_version'],['summary'=>'Zusammenfassung','body'=>'Text'],[['target_id'=>$work,'relation'=>'partOf']],'editor');
    check(array_filter($api->qualityQueue(),fn(array $row):bool=>$row['id']===$gap)===[],'correcting fields clears derived tasks');
    check($api->publicRoute('/index.php?inhalt=probe-kapitel')['fields']['body']==='','working remediation does not publish');
    check(\HybridCms\CanonicalEditorialMigration\verifyRoundtrip($native,\HybridCms\CanonicalEditorialStore\migrationEvidence($s->backup())),'legacy archive retained exactly');
    $restored=Store::restore($driver,$tmp.'/facade-restored-'.$driver.'.'.$driver,$s->backup());
    check(same((new EditorialFacade($restored))->publicList(),$api->publicList()),'backup/restore public list exact');
    echo "PASS shared facade $driver: one editor, old route identity, role-based index and public relations, revision conflict, restore\n";
}
if(isset($argv[2])){
    $backup=json_decode(file_get_contents($argv[2]),true,64,JSON_THROW_ON_ERROR);$native=$backup['data']??$backup;
    $s=Store::fromPlan('sqlite',$tmp.'/facade-full.sqlite',plan($native));$api=new EditorialFacade($s);
    $index=$api->editorList();$public=$api->publicList();check(count($index)===675,'pinned full source editorial count');
    $a=$api->legacyEditor('classic',286);$b=$api->legacyEditor('structured',233);$id=$a['record']['id'];$other=$b['record']['id'];
    $oldA=$api->publicRoute('/index.php?seite=familie-alexander-ganderkesee');
    $oldB=$api->publicRoute('/structured.php?slug=familie-alexander-ganderkesee');
    check($oldA['id']===$id&&$oldB['id']===$other&&$id!==$other,'exact real collision alternatives retain namespaced routes');
    $api->saveLegacy('classic',286,$a['record']['edit_version'],['title'=>'Isolierter Prüftitel'],null,'fixture');
    check($api->publicRoute('/index.php?seite=familie-alexander-ganderkesee')===$oldA,'real draft does not publish');
    check($api->publicRoute('/structured.php?slug=familie-alexander-ganderkesee')===$oldB,'other real alternative unchanged');
    // No real title/body emitted, no real data written back. On this isolated copy only:
    $api->saveLegacy('structured',233,$b['record']['edit_version'],['title'=>'Weitere isolierte Fassung'],null,'fixture');
    check($api->publicRoute('/structured.php?slug=familie-alexander-ganderkesee')===$oldB,'structured draft isolated');
    check(count($api->editorList())===675&&count($api->publicList())===count($public),'no shadow record');
    check(\HybridCms\CanonicalEditorialMigration\verifyRoundtrip($native,\HybridCms\CanonicalEditorialStore\migrationEvidence($s->backup())),'full native history reconstructs after both compatibility writes');
    echo json_encode(['editor_records'=>count($index),'public_records'=>count($public),'legacy_collision_separate'=>true,'old_routes_preserved'=>true,'same_store_writes'=>true,'source_roundtrip'=>true,'cutover_allowed'=>false],JSON_THROW_ON_ERROR),"\n";
}
