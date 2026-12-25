<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-public-render-storage.php';
use HybridCms\CanonicalEditorialStore\Store;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
function expect(bool $bool,string $label):void{if(!$bool)throw new LogicException($label);}
function denied(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException){return;}throw new LogicException($label);}
function version(Store $s,int $id):int{return $s->editor($id)['record']['edit_version'];}
function article(Store $s,string $slug,bool $publish):int{
    $id=$s->saveDraft(null,0,['role'=>'post','title'=>'Fictional page','slug'=>$slug,'body'=>'Fictional article','format'=>'plain'],[],'owner');
    if($publish)$s->publish($id,version($s,$id),'owner');return $id;
}
function comment(Store $s,string $slug,int $parent,int $archiveId,array $extra=[]):int{
    $meta=array_replace(['archive_id'=>$archiveId,'datetime'=>'2001-02-03T03:04:00','display_date'=>'3.2.2001 um 3:04 Uhr','kind'=>'comment'],$extra);
    return $s->saveDraft(null,0,['role'=>'comment','slug'=>$slug,'title'=>'Fictional author','body'=>'Fictional comment <script>escaped in renderer</script>',
        'format'=>'plain','attributes'=>['comment'=>$meta,'archive_provenance'=>['source'=>'PRIVATE-NOT-PUBLIC']]], [['target_id'=>$parent,'relation'=>'commentsOn']],'owner');
}
$empty=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]];$temp=$argv[1];
foreach(['json','sqlite'] as $driver){
    $s=Store::fromPlan($driver,$temp.'/comments.'.$driver,plan($empty));
    $parent=article($s,'public-parent',true);$private=article($s,'private-parent',false);
    $a=comment($s,'historical-comment-1',$parent,1);
    expect($s->publicComments($parent)===[],'working comment must not be public');
    $s->publish($a,version($s,$a),'owner');
    $view=$s->publicComments($parent);expect(count($view)===1,'published comment scoped to article');
    $display=$view[0]['display'];expect(array_keys($display)===['id','kind','author','datetime','display_date','text'],'comment public whitelist');
    expect(!str_contains(json_encode($view),'PRIVATE-NOT-PUBLIC'),'private provenance omitted');
    expect($s->publicBySlug('historical-comment-1')===null&&count($s->publicIndex()['records'])===1,'no standalone public comment route');
    $ping=comment($s,'historical-pingback-2',$parent,2,['kind'=>'pingback','source_slug'=>'public-parent']);
    $s->publish($ping,version($s,$ping),'owner');expect($s->publicComments($parent)[1]['display']['kind']==='pingback','distinct pingback kind');
    $reader=new CanonicalPublicRenderStorage($s,'Fixture');
    expect(count($reader->publicArchiveComments('public-parent'))===2&&$reader->publicArchiveComments('private-parent')===[],'actual renderer scoped view');
    $wrong=comment($s,'not-approved-parent',$private,3);
    denied(fn()=>$s->publish($wrong,version($s,$wrong),'owner'),'private parent publication must fail');
    $invalid=comment($s,'invalid-source',$parent,4,['source_slug'=>'https://invalid.example']);
    denied(fn()=>$s->publish($invalid,version($s,$invalid),'owner'),'invalid source address denied');
    $leak=comment($s,'invalid-private-field',$parent,5,['email'=>'must-not-appear@example.invalid']);
    denied(fn()=>$s->publish($leak,version($s,$leak),'owner'),'private metadata outside whitelist denied');
    $duplicate=comment($s,'duplicate-id',$parent,1);
    denied(fn()=>$s->publish($duplicate,version($s,$duplicate),'owner'),'duplicate archival identity denied');
    denied(fn()=>$s->saveDraft($a,version($s,$a),['role'=>'post'],null,'owner'),'no role conversion to standalone public page');
    $s->saveDraft($a,version($s,$a),['body'=>'Private correction'],null,'owner');
    expect(!str_contains(json_encode($s->publicComments($parent)),'Private correction'),'working correction stays private');
    $s->publish($a,version($s,$a),'owner');
    expect($s->publicComments($parent)[0]['display']['text']==='Private correction','published correction visible');
    $s->withdraw($parent,version($s,$parent),'owner');
    expect($s->publicComments($parent)===[]&&$s->editor($a)!==null,'withdrawn parent hides retained comments');
    $s->publish($parent,version($s,$parent),'owner');
    expect(count($s->publicComments($parent))===2,'republished parent restores approved pins');
    // The parent and its comments cross a scheduled UTC boundary together in one request snapshot.
    $boundary='2099-01-01T00:00:00Z';$instant=strtotime($boundary);
    $s->saveDraft($parent,version($s,$parent),['body'=>'Scheduled article'],null,'owner',['editorial_publish_at'=>$boundary,'editorial_expires_at'=>'']);
    $s->publish($parent,version($s,$parent),'owner');
    $before=new CanonicalPublicRenderStorage($s,'Fixture',$instant-1);
    $at=new CanonicalPublicRenderStorage($s,'Fixture',$instant);
    expect($before->publicPage('public-parent')===null&&$before->publicArchiveComments('public-parent')===[],'one instant before: parent and comments hidden');
    expect($at->publicPage('public-parent')!==null&&count($at->publicArchiveComments('public-parent'))===2,'one instant at boundary: parent and comments visible');
    $s->withdraw($parent,version($s,$parent),'owner');
    expect($at->publicPage('public-parent')!==null&&count($at->publicArchiveComments('public-parent'))===2,'already acquired public snapshot remains consistent');

    $other=$driver==='json'?'sqlite':'json';$copy=Store::restore($other,$temp.'/copy-'.$driver.'.'.$other,$s->backup());
    expect(sameSemantic($copy->backup(),$s->backup())&&sameSemantic($copy->publicComments($parent),$s->publicComments($parent)),'cross-driver comment proof');
    echo "PASS canonical historical comment facet $driver: publish, whitelist, parent, draft, role, duplicates, pingback, restore\n";
}
