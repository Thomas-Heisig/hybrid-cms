<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
require_once dirname(__DIR__).'/app/canonical-editorial-presentation.php';
require_once dirname(__DIR__).'/app/canonical-public-render-storage.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalEditorialStore\JsonBackend;
use HybridCms\CanonicalEditorialStore\SqliteBackend;
use HybridCms\CanonicalPresentation\PresentationReader;
use HybridCms\CanonicalSitePresentation\OwnerAccess;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
use function HybridCms\CanonicalEditorialStore\initialState;
use function HybridCms\CanonicalSitePresentation\attach;
use function HybridCms\CanonicalSitePresentation\published;
function must(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);}
function rejects(callable $fn):void{$rejected=false;try{$fn();}catch(Throwable){$rejected=true;}must($rejected,'expected settings rejection');}
$tmp=$argv[1]??'';must(is_dir($tmp),'fixture directory');
$native=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]];
foreach([1=>'public-page',2=>'private-page'] as $id=>$slug){
    $status=$id===1?'published':'draft';$row=['type'=>'page','slug'=>$slug,'title'=>'Original '.$id,'excerpt'=>'Summary','body'=>'Original body '.$id,'body_format'=>'plain','status'=>$status];
    $native['content'][]=['id'=>$id,'version'=>1,'published_version_id'=>$status==='published'?$id:null]+$row;
    $native['versions'][]=['id'=>$id,'content_id'=>$id,'version_number'=>1,'published'=>$status==='published','snapshot'=>$row];
}
$base=initialState(plan($native));
$registry=['about'=>['href'=>'about.php','available'=>true,'access'=>'public'],'disabled'=>['href'=>'disabled.php','available'=>false,'access'=>'public']];
$website=['schema'=>1,'route_pages'=>[],'navigation'=>['primary'=>[['target'=>'page:public-page','label'=>'Article'],['target'=>'route:about','label'=>'About'],['target'=>'page:private-page','label'=>'Hidden']], 'modern_extra'=>[]],
    'footer'=>['note'=>'Fixture note','links'=>[['target'=>'route:about','label'=>'About'],['target'=>'route:disabled','label'=>'Unavailable']]],
    'home'=>['main_sections'=>[['target'=>'page:public-page','label'=>'Article','image_media_id'=>null]],'archive_sections'=>[],'discovery'=>[], 'copy'=>['title'=>'Fixture'], 'hero_slides'=>[]]];
$reader=new PresentationReader($base,time(),$registry);$entries=[];
foreach(\HybridCms\CanonicalSitePresentation\GROUPS as $group=>[$section,$field])$entries[$group]=$reader->entries($group,$website[$section][$field]);
$state=attach($base,'Original site',$website,$entries,'2026-01-01T00:00:00Z');
$withoutBindings=$website;unset($withoutBindings['route_pages']);
$absent=attach($base,'Original site',$withoutBindings,$entries,'2026-01-01T00:00:00Z');
must(sameSemantic(published($absent)['website'],$withoutBindings)&&!array_key_exists('route_pages',published($absent)['website']),'default route binding absence not preserved');
$owner=OwnerAccess::fromVerifiedSession(true,'owner','fixture owner');
rejects(fn()=>OwnerAccess::fromVerifiedSession(false,'owner','not signed in'));
rejects(fn()=>OwnerAccess::fromVerifiedSession(true,'editor','ordinary editor'));
must(count(PresentationReader::links($entries['navigation.primary']))===2&&count(PresentationReader::links($entries['footer.links']))===1,'hidden/unavailable link gate');
foreach(['json','sqlite'] as $driver){
    $absentCopy=Store::restore($driver,$tmp.'/settings-absent-'.$driver.'.'.$driver,$absent);
    must(sameSemantic($absentCopy->backup(),$absent)&&!array_key_exists('route_pages',published($absentCopy->backup())['website']),'absent default binding restore');
    $path=$tmp.'/settings-'.$driver.'.'.$driver;$s=Store::restore($driver,$path,$state);
    $before=$s->backup();$settings=$s->sitePresentationEditor($owner);must($settings['working_id']===1&&$settings['published_id']===1,'initial settings pins');
    must(sameSemantic(published($before),['site_name'=>'Original site','website'=>$website]),'exact source website');
    $adapter=new CanonicalPublicRenderStorage($s,'Native fixture name',time(),null,true);
    must($adapter->name()==='Original site'&&sameSemantic($adapter->publicWebsiteSettings(),$website),'canonical published site identity');
    must((new CanonicalPublicRenderStorage($s,'Native fixture name'))->publicWebsiteSettings()===null,'settings implicitly active');
    rejects(fn()=>$s->sitePresentationEditor(null));
    rejects(fn()=>$s->saveSitePresentationDraft(1,[],null,null));
    rejects(fn()=>$s->saveDraft(1,$s->editor(1)['record']['edit_version'],['site_presentation'=>[]],null,'ordinary editor'));
    $ids=array_column($settings['versions'][0]['value']['groups']['navigation.primary'],'entry_id');
    $order=[$ids[1],$ids[0],$ids[2]];
    rejects(fn()=>$s->saveSitePresentationDraft(0,['navigation.primary'=>$order],null,$owner));
    rejects(fn()=>$s->saveSitePresentationDraft(1,['navigation.primary'=>[$ids[0],$ids[0],$ids[2]]],null,$owner));
    rejects(fn()=>$s->saveSitePresentationDraft(1,['navigation.primary'=>['unknown',$ids[0],$ids[2]]],null,$owner));
    must(sameSemantic($s->backup(),$before),'unauthorized/stale/invalid settings request changed state');
    must($s->saveSitePresentationDraft(1,['navigation.primary'=>$order],'Working site',$owner),'settings draft');
    $draft=$s->backup();must(sameSemantic(published($draft),published($before)),'working settings leaked');
    $working=$s->sitePresentationEditor($owner);must($working['working_id']===2&&$working['published_id']===1,'separate settings pointers');
    rejects(fn()=>$s->publishSitePresentation(1,$owner));must(sameSemantic($s->backup(),$draft),'stale settings publish changed state');
    must($s->publishSitePresentation(2,$owner),'settings publish');
    $after=$s->backup();$pub=published($after);
    must($pub['site_name']==='Working site'&&$pub['website']['navigation']['primary']===[$website['navigation']['primary'][1],$website['navigation']['primary'][0],$website['navigation']['primary'][2]],'published settings order or name');
    $newReader=new CanonicalPublicRenderStorage($s,'Native fixture name',time(),null,true);
    must($newReader->name()==='Working site'&&sameSemantic($newReader->publicWebsiteSettings(),$pub['website'])&&$adapter->name()==='Original site','request snapshot changed or published settings missing');
    $a=$before;$b=$after;unset($a['site_presentation'],$b['site_presentation'],$a['generation'],$b['generation']);
    must(sameSemantic($a,$b),'settings mutated content or other metadata');
    must(!$s->publishSitePresentation(3,$owner)&&!$s->saveSitePresentationDraft(3,['navigation.primary'=>$order],'Working site',$owner)&&sameSemantic($after,$s->backup()),'settings no-op wrote');
    $backend=$driver==='json'?new JsonBackend($path,false):new SqliteBackend($path,false);
    rejects(fn()=>$backend->change(function(array &$v):void{$v['site_presentation']['versions'][0]['value']['site_name']='forged';}));
    rejects(fn()=>$backend->change(function(array &$v):void{unset($v['site_presentation']);}));
    must(sameSemantic($after,$s->backup()),'settings history mutation succeeded');
    $wrong=$after;$wrong['site_presentation']['published_id']=1;rejects(fn()=>Store::restore($driver,$tmp.'/bad-settings-'.$driver.'.'.$driver,$wrong));
    $other=$driver==='json'?'sqlite':'json';$copy=Store::restore($other,$tmp.'/settings-copy-'.$driver.'.'.$other,$after);
    must(sameSemantic($copy->backup(),$after)&&sameSemantic(published($copy->backup()),$pub),'site settings restore differs');
    echo "PASS canonical site settings $driver: owner-only boundary, stable order, draft/public isolation, immutable history, no-op, restore\n";
}
