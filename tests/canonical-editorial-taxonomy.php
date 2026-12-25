<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-taxonomy.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalEditorialStore\TaxonomyFacade;
use HybridCms\CanonicalEditorialStore\DefaultTaxonomyPolicy;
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
final class SyntheticPolicy extends DefaultTaxonomyPolicy
{
    public function taxonomyRoles():array{return ['topic','category','collection'];}
    public function virtualContentRoles():array{return ['page','post','project'];}
    public function virtualRoutes():array{return [
        '/topics.php?bucket=free'=>['kind'=>'unassigned','title'=>'Free index'],
        '/topics.php?bucket=content'=>['kind'=>'all','title'=>'Content index'],
    ];}
    public function includeVirtual(string $kind,array $public,array $origin,array $publishedExtensions):bool
    {
        if(isset($publishedExtensions['private_draft_marker']))throw new LogicException('Working metadata reached policy.');
        return ($publishedExtensions['virtual_opt_out']??'')!=='1';
    }
}
final class ConflictingPolicy extends DefaultTaxonomyPolicy
{
    public function virtualRoutes():array{return ['/topics.php?archive=old-topic'=>['kind'=>'all','title'=>'Conflict']];}
}
function setIds(array $items):array{$ids=array_column($items,'id');sort($ids,SORT_NUMERIC);return $ids;}
foreach(['json','sqlite'] as $driver) {
    // Public native post has an explicit opt-out; its private working version is a separate pin.
    $source=$native;
    $source['versions'][0]['snapshot']['virtual_opt_out']='1';
    $source['versions'][1]['snapshot']['private_draft_marker']='never read in policy';
    $source['working_drafts'][0]['snapshot']['private_draft_marker']='never read in policy';
    $state=\HybridCms\CanonicalEditorialStore\initialState(plan($source));
    $state['legacy_routes'][]=['legacy_route'=>'/topics.php?archive=old-topic','record_id'=>2,'origin'=>['namespace'=>'fixture'],'visibility'=>'public'];
    $state['legacy_routes'][]=['legacy_route'=>'/topics.php?slug=reserved','record_id'=>2,'origin'=>['namespace'=>'fixture'],'visibility'=>'public'];
    $s=Store::restore($driver,$tmp.'/taxonomy-'.$driver.'.'.$driver,$state);
    $topic=2;
    $category=$s->saveDraft(null,0,role('category','category-one','Category',''),[],'editor');
    $content=$s->saveDraft(null,0,role('post','member','Member',''),[
        ['target_id'=>$topic,'relation'=>'belongsTo','detail'=>'primary'],
        ['target_id'=>$topic,'relation'=>'belongsTo','detail'=>'secondary'],
        ['target_id'=>$category,'relation'=>'belongsTo'],
    ],'editor');
    $unassigned=$s->saveDraft(null,0,role('page','free','Free',''),[['target_id'=>$topic,'relation'=>'references']],'editor');
    $collection=$s->saveDraft(null,0,role('collection','collection-one','Collection',''),[],'editor');
    $secret=$s->saveDraft(null,0,role('post','secret','Secret',''),[['target_id'=>$topic,'relation'=>'belongsTo']],'editor');
    $otherRoles=[];
    foreach(['service','reference','chapter','navigation'] as $role)$otherRoles[]=$s->saveDraft(null,0,role($role,'virtual-'.$role,$role,''),[],'editor');
    foreach([$category,$content,$unassigned,$collection,...$otherRoles] as $id)$s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    // Topic -> category is a hierarchy; category members include the child topic, not vice versa.
    $s->saveDraft($topic,$s->editor($topic)['record']['edit_version'],[],[['target_id'=>$category,'relation'=>'belongsTo']],'editor');
    $s->publish($topic,$s->editor($topic)['record']['edit_version'],'editor');
    $facade=new TaxonomyFacade($s);$v=$facade->view();
    check(setIds($v['taxonomy'])===setIds([['id'=>$topic],['id'=>$category]]),'two neutral taxonomy roles');
    check(setIds($v['members'][$topic])===[$content],'incoming membership deduplicated and private excluded');
    $expected=[$topic,$content];sort($expected);check(setIds($v['members'][$category])===$expected,'directional hierarchy');
    check(in_array($unassigned,setIds($v['virtual']['/topics.php?view=unassigned']['items']),true),'unassigned ignores non-taxonomy relation');
    check(!in_array($content,setIds($v['virtual']['/topics.php?view=unassigned']['items']),true),'assigned hidden from virtual');
    check(!in_array($secret,setIds($v['virtual']['/topics.php?view=all']['items']),true),'private never virtual');
    foreach($otherRoles as $id)check(in_array($id,setIds($v['virtual']['/topics.php?view=all']['items']),true),'neutral built-in published role present');
    $custom=new TaxonomyFacade($s,new SyntheticPolicy());$cv=$custom->view();
    check(in_array($collection,setIds($cv['taxonomy']),true),'optional policy adds existing role to taxonomy');
    check(!in_array(1,setIds($cv['virtual']['/topics.php?bucket=content']['items']),true),'policy excludes public opt-out without reading private draft');
    check($facade->resolve('/topics.php?archive=old-topic')['item']['id']===$topic,'legacy taxonomy alias');
    check($facade->resolve('/topics.php?slug=gleich')['item']['id']===$topic,'structured topic legacy address');
    check($facade->resolve('/index.php?inhalt='.$s->editor($category)['record']['canonical_slug'])['item']['id']===$category,'canonical category address');
    check($facade->resolve('/index.php?inhalt=free')===null,'ordinary content renderer remains');
    check($custom->resolve('/topics.php?bucket=free')['kind']==='virtual','pluggable virtual route');
    try{(new TaxonomyFacade($s,new ConflictingPolicy()))->resolve('/topics.php?archive=old-topic');throw new LogicException('virtual alias collision accepted');}
    catch(LogicException $e){check($e->getMessage()==='Virtual route conflicts with a canonical legacy alias or redirect.','exact alias conflict refusal');}
    $s->saveDraft($content,$s->editor($content)['record']['edit_version'],[],[],'editor');
    check(setIds($facade->view()['members'][$topic])===[$content],'working assignment invisible');
    $s->publish($content,$s->editor($content)['record']['edit_version'],'editor');
    check($facade->view()['members'][$topic]===[]&&in_array($content,setIds($facade->view()['virtual']['/topics.php?view=unassigned']['items']),true),'published removal changes same query');
    // An exact old alias pointing at a withdrawn topic must reserve its old address.
    $s->withdraw($topic,$s->editor($topic)['record']['edit_version'],'editor');
    check($facade->resolve('/topics.php?archive=old-topic')['kind']==='not_found'
        &&$facade->resolve('/topics.php?slug=reserved')['kind']==='not_found','withdrawn topic aliases do not fall through');
    $s->saveDraft($category,$s->editor($category)['record']['edit_version'],['role'=>'post'],null,'editor');
    check(in_array($category,setIds($facade->view()['taxonomy']),true),'draft role remains private');
    $s->publish($category,$s->editor($category)['record']['edit_version'],'editor');
    check(!in_array($category,setIds($facade->view()['taxonomy']),true),'published role changes shared taxonomy list');
    $copy=Store::restore($driver,$tmp.'/taxonomy-copy-'.$driver.'.'.$driver,$s->backup());
    check(same((new TaxonomyFacade($copy))->view(),$facade->view()),'single store restore exact');
    check(\HybridCms\CanonicalEditorialMigration\verifyRoundtrip($source,\HybridCms\CanonicalEditorialStore\migrationEvidence($s->backup())),'native source evidence retained');
    echo "PASS canonical taxonomy $driver: one public snapshot, roles/membership/virtual routes, alias collision, private pins, restore\n";
}
