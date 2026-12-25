<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/app/canonical-editorial-store.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\EditorialWorkflowSchema\WorkflowSchemaException;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
use function HybridCms\CanonicalEditorialMigration\verifyRoundtrip;
use function HybridCms\CanonicalEditorialStore\migrationEvidence;
use function HybridCms\CanonicalEditorialStore\rawWorkflow;

function checkWorkflow(bool $ok,string $label):void { if (!$ok) throw new LogicException($label); }
function workflowRejected(callable $fn,Store $store):void {
    $before=$store->backup();
    try { $fn(); throw new LogicException('Invalid workflow write accepted'); }
    catch (InvalidArgumentException $expected) {}
    checkWorkflow(sameSemantic($before,$store->backup()),'Rejected command changed isolated storage');
}
$tmp=$argv[1]??'';checkWorkflow(is_dir($tmp),'Isolated temp dir required');

$native=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],
    'structured_relations'=>[],'redirects'=>[['id'=>1,'old_path'=>'/old-visible','new_path'=>'/index.php?seite=visible','status'=>301]]];
$examples=[
    'visible'=>['editorial_publish_at'=>'2000-01-01T00:00Z','editorial_expires_at'=>'2099-01-01T00:00Z',
        'editorial_lifecycle'=>'approved','editorial_custom_fields'=>['_show_in_main_menu'=>'1']],
    'bad-date'=>['editorial_publish_at'=>'2027-01-01'],
    'unknown-definition'=>['editorial_custom_type'=>'unregistered','editorial_custom_fields'=>['caption'=>'retain exact private value']],
    'bad-trash'=>['editorial_trashed'=>1],
    'expired'=>['editorial_expires_at'=>'2000-01-01T00:00Z'],
];
$id=0;
foreach($examples as $slug=>$workflow) {
    ++$id;
    $snapshot=['type'=>'page','slug'=>$slug,'title'=>'Title '.$slug,'excerpt'=>'','body'=>'Body '.$slug,
        'body_format'=>'plain','status'=>'published','classic_topics'=>['primary'=>'topic-1','secondary'=>[]]]+$workflow;
    $native['content'][]=['id'=>$id,'version'=>1,'published_version_id'=>$id]+$snapshot;
    $native['versions'][]=['id'=>$id,'content_id'=>$id,'version_number'=>1,'published'=>true,'snapshot'=>$snapshot];
    if($slug==='visible') {
        // Exactly identical mapped fields, only working workflow metadata differs.
        $draft=array_replace($snapshot,['editorial_publish_at'=>'2098-01-01T00:00Z']);
        $native['working_drafts'][]=['content_id'=>$id,'base_version_id'=>$id,'snapshot'=>$draft];
    }
}
$topic=['id'=>1,'type'=>'topic','slug'=>'topic','title'=>'Topic','summary'=>'','body'=>'Topic body','status'=>'published'];
$native['structured_content'][]=$topic+['version'=>1,'published_version_id'=>1];
$native['structured_versions'][]=['id'=>1,'content_id'=>1,'version_number'=>1,'snapshot'=>$topic+['relations'=>[]]];
$plan=plan($native);
checkWorkflow($plan['native_roundtrip_verified']&&$plan['issues']===[],'Legacy migration plan lost source');
foreach(['json','sqlite'] as $driver) {
    $file=$tmp.'/workflow-'.$driver.'.'.$driver;$s=Store::fromPlan($driver,$file,$plan);
    $first=$s->backup();$pub=$s->publicBySlug('visible');checkWorkflow($pub!==null,'Valid legacy workflow hidden');
    $id=$pub['id'];$session=$s->editor($id);$working=$session['working'];
    checkWorkflow($working['id']!==$session['published']['id']&&rawWorkflow($working['payload'])['editorial_publish_at']==='2098-01-01T00:00Z',
        'Working-only workflow lost when mapped fields matched');
    checkWorkflow($s->publicByLegacyRoute('/old-visible')['id']===$id,'Valid redirect blocked');
    checkWorkflow(count($s->publicIndex()['relations'])===1,'Hidden records leaked through relations');
    foreach(['bad-date','unknown-definition','bad-trash','expired'] as $slug) {
        checkWorkflow($s->publicBySlug($slug)===null&&$s->publicByLegacyRoute('/index.php?seite='.$slug)===null,'Quarantined public route exposed');
    }
    checkWorkflow(!str_contains(json_encode($s->publicIndex(),JSON_THROW_ON_ERROR),'retain exact private value'),
        'Raw custom fields exposed through public projection');
    $bad=$s->editorByOrigin('classic',2);$badId=$bad['record']['id'];
    $badRaw=rawWorkflow($bad['working']['payload']);
    $s->saveDraft($badId,$bad['record']['edit_version'],['body'=>'Private revised narrative'],null,'editor');
    $bad=$s->editor($badId);
    checkWorkflow(rawWorkflow($bad['working']['payload'])===$badRaw,'Unrelated private draft lost invalid legacy source');
    workflowRejected(fn()=>$s->publish($badId,$bad['record']['edit_version'],'editor'),$s);
    $s->saveDraft($badId,$bad['record']['edit_version'],[],null,'editor',['editorial_publish_at'=>'']);
    checkWorkflow($s->publicBySlug('bad-date')===null,'Draft repair altered pinned public version');
    $s->publish($badId,$s->editor($badId)['record']['edit_version'],'editor');
    checkWorkflow($s->publicBySlug('bad-date')['fields']['body']==='Private revised narrative','Explicit repaired publish failed');
    $unknown=$s->editorByOrigin('classic',3);$unknownId=$unknown['record']['id'];
    workflowRejected(fn()=>$s->publish($unknownId,$unknown['record']['edit_version'],'editor'),$s);
    $expected=$session['record']['edit_version'];
    workflowRejected(fn()=>$s->saveDraft($id,$expected,[],null,'editor',['editorial_publish_at'=>'2099-02-31T12:00Z']),$s);
    workflowRejected(fn()=>$s->saveDraft($id,$expected,[],null,'editor',['editorial_custom_type'=>'unknown']),$s);
    workflowRejected(fn()=>$s->saveDraft($id,$expected,[],null,'editor',['private_key'=>'not workflow']),$s);
    workflowRejected(fn()=>$s->saveDraft($id,$expected,['attributes'=>['editorial_trashed'=>'1']],null,'editor'),$s);
    // Future working metadata must leave the currently visible pin untouched; only explicit publish changes it.
    $s->saveDraft($id,$expected,['title'=>'Scheduled title'],null,'editor',['editorial_publish_at'=>'2098-01-01T00:00Z']);
    checkWorkflow($s->publicBySlug('visible')['fields']['title']==='Title visible','Draft affected public pin');
    $s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    $state=$s->backup();
    checkWorkflow($s->publicBySlug('visible')===null&&$s->publicByLegacyRoute('/old-visible')===null,'Future pin exposed');
    $begin=\HybridCms\EditorialWorkflowSchema\epochSeconds('2098-01-01T00:00Z');
    $end=\HybridCms\EditorialWorkflowSchema\epochSeconds('2099-01-01T00:00Z');
    checkWorkflow(Store::publicSlugFromSnapshot($state,'visible',$begin-1)===null
        &&Store::publicSlugFromSnapshot($state,'visible',$begin)['fields']['title']==='Scheduled title'
        &&Store::publicSlugFromSnapshot($state,'visible',$end)===null,'Schedule boundary violated');
    checkWorkflow(count(Store::projectPublicSnapshot($state,$begin)['relations'])>
        count(Store::projectPublicSnapshot($state,$end)['relations']),'Relations did not follow one schedule clock');
    $before=$s->backup();$s->withdraw($id,$s->editor($id)['record']['edit_version'],'editor');
    checkWorkflow(Store::publicSlugFromSnapshot($s->backup(),'visible',$begin)===null,'Withdrawn pin reappeared at future instant');
    $after=$s->backup();
    checkWorkflow(verifyRoundtrip($native,migrationEvidence($after)),'Original source history changed');
    $oldVersions=array_column($first['versions'],null,'id');$newVersions=array_column($after['versions'],null,'id');
    foreach($oldVersions as $versionId=>$version)checkWorkflow(sameSemantic($newVersions[$versionId],$version),'Historical raw revision overwritten');
    $opposite=$driver==='json'?'sqlite':'json';$copy=Store::restore($opposite,$tmp.'/workflow-copy-'.$driver.'.'.$opposite,$after);
    checkWorkflow(sameSemantic($copy->backup(),$after)&&$copy->publicBySlug('unknown-definition')===null,'Cross-backend restore changed quarantine or history');
    checkWorkflow(sameSemantic(Store::open($driver,$file)->backup(),$after),'Reopened canonical state changed');
    echo "PASS canonical workflow $driver: raw legacy metadata; working/pinned versions; failed writes; quarantine; schedule; relations; cross restore\n";
}
