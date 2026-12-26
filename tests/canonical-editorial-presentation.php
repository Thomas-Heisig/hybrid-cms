<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-editorial-presentation.php';
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalPresentation\PresentationReader;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;
function guard(bool $ok,string $label):void {if(!$ok)throw new LogicException($label);}
$tmp=$argv[1]??'';guard(is_dir($tmp),'Isolated temp target required');
$data=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],
    'structured_relations'=>[],'redirects'=>[]];
foreach([1=>['public','published'],2=>['private','draft'],3=>['article','published']] as $id=>[$slug,$status]){
    $snapshot=['type'=>$id===3?'post':'page','slug'=>$slug,'title'=>'fixture '.$slug,'excerpt'=>'','body'=>'fixture body','body_format'=>'plain','status'=>$status];
    $data['content'][]=['id'=>$id,'version'=>1,'published_version_id'=>$status==='published'?$id:null]+$snapshot;
    $data['versions'][]=['id'=>$id,'content_id'=>$id,'version_number'=>1,'published'=>$status==='published','snapshot'=>$snapshot];
}
$topic=['id'=>1,'type'=>'topic','slug'=>'public','title'=>'same address topic','summary'=>'','body'=>'fixture topic','status'=>'published'];
$data['structured_content'][]=$topic+['version'=>1,'published_version_id'=>1];
$data['structured_versions'][]=['id'=>1,'content_id'=>1,'version_number'=>1,'snapshot'=>$topic+['relations'=>[]]];
$routes=['home'=>['href'=>'index.php','available'=>true,'access'=>'public'],
    'disabled'=>['href'=>'contact.php','available'=>false,'access'=>'public'],
    'editor'=>['href'=>'admin.php','available'=>true,'access'=>'authentication_link']];
$rows=[['target'=>'page:public','label'=>'Public','image_media_id'=>10],['target'=>'page:private','label'=>'Private marker'],
    ['target'=>'page:missing','label'=>'Missing'],['target'=>'route:home','label'=>'Start'],
    ['target'=>'route:disabled','label'=>'Disabled'],['target'=>'route:editor','label'=>'Login'],
    ['target'=>'external:https://example.invalid/path?x=1#anchor','label'=>'External']];
foreach(['json','sqlite'] as $driver){
    $store=Store::fromPlan($driver,$tmp.'/presentation-'.$driver.'.'.$driver,plan($data));
    $state=$store->backup();$reader=new PresentationReader($state,time(),$routes);
    $links=$reader->entries('navigation.primary',$rows);
    guard($links[0]['target']['canonical_id']===1&&$links[0]['target']['native_id']===1,'wrong same-slug identity');
    guard($links[1]['target']['status']==='unpublished'&&$links[2]['target']['status']==='unresolved','hidden or missing identity lost');
    $public=PresentationReader::links($links);
    guard(array_column($public,'href')===['index.php?seite=public','index.php','admin.php','https://example.invalid/path?x=1#anchor']
        &&$public[2]['access']==='authentication_link'&&!str_contains(json_encode($public,JSON_THROW_ON_ERROR),'Private marker')
        &&!array_key_exists('image_media_id',$public[0]),'publication/access scope leaked');
    $reordered=PresentationReader::reorder($links,array_reverse(array_column($links,'entry_id')));
    guard(array_column(PresentationReader::links($reordered),'href')===array_reverse(array_column($public,'href')),'order permutation failed');
    guard(sameSemantic($state,$store->backup()),'presentation plan mutated source');
    foreach([
        fn()=>$reader->entries('navigation.primary',[$rows[0],$rows[0]]),
        fn()=>$reader->target('external:javascript:alert(1)'),
        fn()=>PresentationReader::reorder($links,array_fill(0,count($links),'duplicate')),
        fn()=>PresentationReader::reorder($links,array_fill(0,count($links),[])),
    ] as $invalid){
        try{$invalid();throw new LogicException('Invalid presentation input accepted');}catch(InvalidArgumentException){}
    }
    $layout=['type'=>'artikel','intro'=>'fixture intro','search'=>false,'letters'=>false,'abbreviations'=>false];
    guard($reader->layout('article',$layout)['classification']==='needs_facet'
        &&$reader->layout('missing',$layout)['classification']==='unresolved'
        &&$reader->layout('private',$layout)['identity']['status']==='unpublished','layout identity lost');
    $article=$store->editorByOrigin('classic',3);$id=$article['record']['id'];
    $store->saveDraft($id,$article['record']['edit_version'],['layout'=>'portfolio'],null,'isolated fixture');
    $new=new PresentationReader($store->backup(),time(),$routes);
    guard($new->layout('article',$layout)['classification']==='conflict','conflicting working layout ignored');
    $page=$store->editorByOrigin('classic',1);
    $store->withdraw($page['record']['id'],$page['record']['edit_version'],'isolated fixture');
    $new=new PresentationReader($store->backup(),time(),$routes);
    guard(count(PresentationReader::links($new->entries('navigation.primary',$rows)))===3,'withdrawn link still visible');
    echo "PASS canonical presentation $driver: exact identity, private link denial, route ACL metadata, source order, layout conflict, no persistence\n";
}
