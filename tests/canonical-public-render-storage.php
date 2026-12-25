<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/canonical-public-render-storage.php';
use HybridCms\CanonicalEditorialStore\Store;
use function HybridCms\CanonicalEditorialMigration\plan;
function expect(bool $ok,string $label):void{if(!$ok)throw new LogicException($label);}
$temp=$argv[1];$native=['content'=>[['id'=>1,'type'=>'post','title'=>'Fixture','slug'=>'identity-date','excerpt'=>'','body'=>'First body','body_format'=>'plain','status'=>'published','version'=>1,'published_at'=>'2001-02-03T00:00:00Z','published_version_id'=>1]],
    'versions'=>[['id'=>1,'content_id'=>1,'version_number'=>1,'created_at'=>'2020-05-06T00:00:00Z','published'=>true,
    'snapshot'=>['type'=>'post','title'=>'Fixture','slug'=>'identity-date','excerpt'=>'','body'=>'First body','body_format'=>'plain','status'=>'published']]],
    'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],'structured_relations'=>[],'redirects'=>[]];
foreach(['json','sqlite'] as $driver){
    $s=Store::fromPlan($driver,$temp.'/identity-date.'.$driver,plan($native));
    $r=new CanonicalPublicRenderStorage($s,'Date fixture');
    expect($r->publicPage('identity-date')['published_at']==='2001-02-03T00:00:00Z','original identity date preserved');
    $id=1;$s->saveDraft($id,$s->editor($id)['record']['edit_version'],['body'=>'Second body'],null,'editor');
    expect((new CanonicalPublicRenderStorage($s,'Date fixture'))->publicPage('identity-date')['body']==='First body','working draft not visible');
    $s->publish($id,$s->editor($id)['record']['edit_version'],'editor');
    $new=new CanonicalPublicRenderStorage($s,'Date fixture');
    expect($new->publicPage('identity-date')['published_at']==='2001-02-03T00:00:00Z','publication update preserves identity date');
    expect($new->publicPage('identity-date')['body']==='Second body','published revision visible');
    expect($r->publicPage('identity-date')['body']==='First body','request snapshot immutable');
    try{$new->save(1,1,[]);throw new LogicException('writer allowed');}catch(StorageException){}
    expect($new->mediaState()['items']===[],'media binaries not enabled');
    echo "PASS canonical render identity date and immutable read view $driver\n";
}
