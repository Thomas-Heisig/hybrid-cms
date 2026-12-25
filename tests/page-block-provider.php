<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/app/format.php';
require_once dirname(__DIR__).'/app/canonical-editorial-store.php';

use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\PageBlocks\PublicBlockProvider;
use HybridCms\PageBlocks\PublicBlockScope;
use function HybridCms\CanonicalEditorialMigration\plan;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;

function assertProvider(bool $ok, string $label): void
{
    if (!$ok) throw new LogicException($label);
}
function makeBlockContent(Store $store, string $slug, string $role, string $title, string $body,
    bool $publish = true, string $format='plain', ?array $workflow=null): int
{
    $id=$store->saveDraft(null,0,['slug'=>$slug,'role'=>$role,'title'=>$title,'body'=>$body,'format'=>$format],[],'owner',$workflow);
    if ($publish) $store->publish($id,$store->editor($id)['record']['edit_version'],'owner');
    return $id;
}
function renderProvider(Store $store, string $body, int $asOf, string $query=''): string
{
    $snapshot=$store->backup();
    $provider=PublicBlockProvider::fromCanonicalSnapshot($snapshot,$asOf);
    $html=PublicBlockScope::run($provider,fn()=>renderBody($body,'structured'),$query);
    assertProvider(sameSemantic($snapshot,$store->backup()),'Rendering mutated the source');
    return $html;
}

$tmp=$argv[1]??'';assertProvider(is_dir($tmp),'Isolated temp dir required');
$empty=['content'=>[],'versions'=>[],'working_drafts'=>[],'structured_content'=>[],'structured_versions'=>[],
    'structured_relations'=>[],'redirects'=>[]];
$plan=plan($empty);
$body=<<<'DOC'
:::block faq {"frage":"Built-in?","antwort":"Always available"}
:::block reusable {"id":"shared"}
:::block reusable {"id":"hidden"}
:::block reusable {"id":"not-a-block"}
:::block reusable {"id":"expired"}
:::block reusable {"id":"future"}
:::block reusable {"id":"../etc/passwd"}
:::block reusable {"id":"shared","callback":"system"}
:::block content-filter {"version":"1"}
:::block chronology-filter {"version":"1"}
:::block chronology-filter {"version":"2"}
:::block arbitrary-code {"path":"evil.php"}
DOC;
assertProvider(!str_contains(renderBody($body,'structured'),'cms-reusable-block'),'Capability was activated implicitly');
assertProvider(str_contains(renderBody($body,'structured'),'Built-in?'),'Built-in regression');
foreach (['json','sqlite'] as $driver) {
    $store=Store::fromPlan($driver,$tmp.'/blocks-'.$driver.'.'.$driver,$plan);
    $shared=makeBlockContent($store,'shared','reusable-block','Fragment title',"## Abschnitt\nPublic fragment <script>alert(1)</script>\n\n- One\n- Two\n\n:::block reusable {\"id\":\"shared\"}\n:::block content-filter {\"version\":\"1\"}\n![secret](media:2)",true,'structured');
    makeBlockContent($store,'hidden','reusable-block','SECRET HIDDEN TITLE','SECRET HIDDEN BODY',false);
    makeBlockContent($store,'not-a-block','post','Ordinary public post','NOT FRAGMENT');
    makeBlockContent($store,'expired','reusable-block','EXPIRED TITLE','EXPIRED BODY',true,'plain',['editorial_expires_at'=>'2001-01-01T00:00Z']);
    makeBlockContent($store,'future','reusable-block','FUTURE TITLE','FUTURE BODY',true,'plain',['editorial_publish_at'=>'2099-01-01T00:00Z']);
    makeBlockContent($store,'event','chronology','Chronology event <img>','Public event');
    makeBlockContent($store,'private-event','chronology','PRIVATE EVENT','Secret',false);
    $asOf=strtotime('2030-01-01T00:00:00Z');
    $html=renderProvider($store,$body,$asOf);
    assertProvider(str_contains($html,'Public fragment &lt;script&gt;alert(1)&lt;/script&gt;')
        &&str_contains($html,'<ul><li>One</li><li>Two</li></ul>'),'Escaped reusable format missing');
    assertProvider(str_contains($html,'Ordinary public post')&&str_contains($html,'Chronology event &lt;img&gt;'),'Published filters absent');
    assertProvider(substr_count($html,'cms-reusable-block cms-reusable-block--structured')===1
        &&substr_count($html,'cms-functional-block--content-filter')===1
        &&substr_count($html,'cms-functional-block--chronology-filter')===1,'Recursion or malformed block rendered');
    foreach (['<script>','<img>','SECRET','EXPIRED','FUTURE','PRIVATE EVENT','NOT FRAGMENT','media:2','Fragment title','evil.php','etc/passwd'] as $bad) {
        assertProvider(!str_contains($html,$bad),'Unexpected output: '.$bad);
    }
    $filtered=renderProvider($store,$body,$asOf,'Chronology event');
    assertProvider(str_contains($filtered,'Chronology event')&&!str_contains($filtered,'Ordinary public post'),'Explicit search filter failed');
    $store->saveDraft($shared,$store->editor($shared)['record']['edit_version'],['body'=>'NEW PRIVATE VERSION'],null,'editor');
    assertProvider(!str_contains(renderProvider($store,$body,$asOf),'NEW PRIVATE VERSION'),'Draft fragment appeared');
    $store->publish($shared,$store->editor($shared)['record']['edit_version'],'owner');
    assertProvider(str_contains(renderProvider($store,$body,$asOf),'NEW PRIVATE VERSION'),'Published revision not used');
    $store->withdraw($shared,$store->editor($shared)['record']['edit_version'],'owner');
    assertProvider(!str_contains(renderProvider($store,$body,$asOf),'NEW PRIVATE VERSION'),'Withdrawn fragment appeared');
    $state=$store->backup();
    $other=$driver==='json'?'sqlite':'json';
    $copy=Store::restore($other,$tmp.'/blocks-restored-'.$driver.'.'.$other,$state);
    assertProvider(sameSemantic($state,$copy->backup())&&renderProvider($copy,$body,$asOf)===renderProvider($store,$body,$asOf),'Cross-driver restore changed rendering');
    try {
        PublicBlockScope::run(PublicBlockProvider::fromCanonicalSnapshot($state,$asOf),static function() {
            throw new RuntimeException('fixture');
        });
    } catch (RuntimeException $expected) {
        assertProvider($expected->getMessage()==='fixture','Unexpected scope error');
    }
    assertProvider(PublicBlockScope::provider()===null&&PublicBlockScope::query()==='','Capability escaped render scope');
    echo "PASS public page-block provider $driver: real renderer, pinned revisions, typed references, filter, recursion, private/scheduled stop, backup\n";
}
