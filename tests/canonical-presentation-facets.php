<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
require_once dirname(__DIR__).'/app/canonical-editorial-presentation.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalPresentation\PresentationReader;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
function must(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);}
function rejects(callable $fn):void{$rejected=false;try{$fn();}catch(Throwable){$rejected=true;}must($rejected,'expected rejection');}
function layout(array $e):?array{return $e['working']['payload']['fields']['attributes']['presentation']??null;}
function reader(Store $s):PresentationReader{return new PresentationReader($s->backup(),time(),[]);}
$tmp=$argv[1]??'';must(is_dir($tmp),'fixture directory');
$native=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]];
foreach([1=>'public-page',2=>'private-page',3=>'conflict-page'] as $id=>$slug){
    $status=$id===2?'draft':'published';$row=['type'=>'page','slug'=>$slug,'title'=>'Original '.$id,'excerpt'=>'Summary','body'=>'Original body '.$id,'body_format'=>'plain','status'=>$status];
    if($id===3)$row['layout']='legacy-conflict';
    $native['content'][]=['id'=>$id,'version'=>1,'published_version_id'=>$status==='published'?$id:null]+$row;
    $native['versions'][]=['id'=>$id,'content_id'=>$id,'version_number'=>1,'published'=>$status==='published','snapshot'=>$row];
}
$one=['type'=>'article','intro'=>'Original layout introduction','search'=>true,'letters'=>false];
$two=['type'=>'gallery','abbreviations'=>true,'home_gallery_interval'=>15];
$changed=['type'=>'article','intro'=>'New layout introduction','search'=>false,'letters'=>true];
foreach(['json','sqlite'] as $driver){
    $s=Store::fromPlan($driver,$tmp.'/layout-'.$driver.'.'.$driver,plan($native));
    // A real private working body and unrelated relation must stay independent.
    $token=$s->editor(1)['record']['edit_version'];
    $s->saveDraft(1,$token,['body'=>'PRIVATE fixture narrative','attributes'=>['other'=>'preserved']], [['target_id'=>5,'relation'=>'relatedTo']],'fixture owner');
    $before=$s->backup();$a=$s->editor(1);$b=$s->editor(3);
    $batch=[['id'=>1,'expected'=>$a['record']['edit_version'],'facet'=>$one],['id'=>3,'expected'=>$b['record']['edit_version'],'facet'=>$two]];
    rejects(fn()=>$s->migrateLayoutFacets([...$batch,['id'=>5,'expected'=>$s->editor(5)['record']['edit_version'],'facet'=>$one]],'fixture migration'));
    must(sameSemantic($before,$s->backup()),'conflicting batch must leave all rows unchanged');
    rejects(fn()=>$s->migrateLayoutFacets([$batch[0],$batch[0]],'fixture migration'));
    rejects(fn()=>$s->migrateLayoutFacets([['id'=>1,'expected'=>0,'facet'=>$one]],'fixture migration'));
    must(sameSemantic($before,$s->backup()),'stale or duplicate batch changed store');
    must($s->migrateLayoutFacets($batch,'fixture migration')===2,'layout batch migration');
    $after=$s->backup();$pub=$s->editor(1)['published']['payload']['fields'];$work=$s->editor(1)['working']['payload']['fields'];
    must($pub['body']==='Original body 1'&&$pub['status']==='published'&&$work['body']==='PRIVATE fixture narrative'
        &&$work['status']==='draft'&&$work['attributes']['other']==='preserved','metadata migration altered narrative/status');
    must(sameSemantic(reader($s)->publicLayout('public-page'),$one)&&reader($s)->publicLayout('private-page')===null
        &&sameSemantic(layout($s->editor(3)),$two),'published/private layout separation');
    must(count($s->editor(1)['relations'])===1&&$s->editor(1)['relations'][0]['target_id']===5,'working relation preserved');
    foreach($before['versions'] as $v)must(sameSemantic(array_column($after['versions'],null,'id')[$v['id']],$v),'source version altered');
    $again=[];foreach($batch as $c)$again[]=['id'=>$c['id'],'expected'=>$s->editor($c['id'])['record']['edit_version'],'facet'=>$c['facet']];
    must($s->migrateLayoutFacets($again,'fixture migration')===0&&sameSemantic($after,$s->backup()),'idempotent import wrote');
    $token=$s->editor(1)['record']['edit_version'];must($s->saveLayoutDraft(1,$token,$changed,'fixture owner'),'layout draft saved');
    must(sameSemantic(reader($s)->publicLayout('public-page'),$one)&&sameSemantic(layout($s->editor(1)),$changed),'draft layout leaked');
    $draftState=$s->backup();rejects(fn()=>$s->publishLayoutDraft(1,$token,'fixture owner'));
    must(sameSemantic($draftState,$s->backup()),'stale publish altered state');
    must($s->publishLayoutDraft(1,$s->editor(1)['record']['edit_version'],'fixture owner'),'layout-only publish');
    must(sameSemantic(reader($s)->publicLayout('public-page'),$changed)&&$s->publicBySlug('public-page')['fields']['body']==='Original body 1'
        &&$s->editor(1)['working']['payload']['fields']['body']==='PRIVATE fixture narrative','layout publish leaked private narrative');
    $final=$s->backup();must(!$s->publishLayoutDraft(1,$s->editor(1)['record']['edit_version'],'fixture owner')&&sameSemantic($final,$s->backup()),'repeat publish changed state');
    rejects(fn()=>$s->saveDraft(1,$s->editor(1)['record']['edit_version'],['layout'=>'inconsistent'],null,'fixture owner'));
    rejects(fn()=>$s->saveLayoutDraft(1,$s->editor(1)['record']['edit_version'],['type'=>'article','search'=>'yes'],'fixture owner'));
    must(sameSemantic($final,$s->backup()),'invalid layout changed state');
    $other=$driver==='json'?'sqlite':'json';$copy=Store::restore($other,$tmp.'/layout-copy-'.$driver.'.'.$other,$final);
    must(sameSemantic($copy->backup(),$final)&&sameSemantic(reader($copy)->publicLayout('public-page'),$changed),'layout restore differs');
    echo "PASS canonical persisted layout $driver: optimistic atomic import, published/working separation, conflicts, no-op and cross restore\n";
}
