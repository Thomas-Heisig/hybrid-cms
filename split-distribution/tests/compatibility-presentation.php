<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-compatibility-presentation.php';
function compatExpect(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function compatReject(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|SplitRuntimeException|JsonException){return;}throw new RuntimeException($label);}
$root=sys_get_temp_dir().'/cms-compatibility-'.bin2hex(random_bytes(6));
foreach(['/content-data/site-config','/content-data/site-resources/templates','/private/config'] as $folder)mkdir($root.$folder,0700,true);
putenv('CMS_INSTANCE_ROOT='.$root);
file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'fixture','site_key'=>'fixture','site_name'=>'Fixture','language'=>'de']));
$template='<!doctype html><html><head><title>{{HCMS_TITLE}}</title><meta name="description" content="{{HCMS_SUMMARY}}"></head><body><main><p>{{HCMS_s0001}}</p><a href="{{HCMS_s0002}}">Source</a></main></body></html>';
$record=['file'=>'templates/page.html','sha256'=>hash('sha256',$template),'content_id'=>str_repeat('a',32),'slots'=>['s0001'=>'text','s0002'=>'url']];
file_put_contents($root.'/content-data/site-resources/templates/page.html',$template);
file_put_contents($root.'/private/config/trusted-presentation.json',json_encode(['schema'=>1,'site_id'=>'fixture','pages'=>['index.html'=>$record],'assets'=>[]]));
try {
    $values=['s0001'=>'<script>alert(1)</script>','s0002'=>'https://example.invalid/?a=1&b=2'];
    $body=json_encode($values,JSON_THROW_ON_ERROR);
    compatExpect(splitCompatibilityRecord(str_repeat('a',32))===$record,'record binding');
    compatExpect(splitCompatibilitySlotValues($body,$record['slots'])===$values,'valid slot contract');
    $page=['title'=>'Headline','summary'=>'Summary', 'body_json'=>json_encode($body,JSON_THROW_ON_ERROR)];
    $html=splitCompatibilityRender($record,$page);
    compatExpect(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;')&&!str_contains($html,'<script>alert(1)</script>')&&str_contains($html,'?a=1&amp;b=2'),'escaped text and source URL');
    foreach(['javascript:alert(1)','https://user@example.invalid/path','https://example.invalid/a b'] as $invalid){$bad=$values;$bad['s0002']=$invalid;compatReject(fn()=>splitCompatibilitySlotValues(json_encode($bad),$record['slots']),'unsafe URL accepted');}
    compatReject(fn()=>splitCompatibilitySlotValues(json_encode(['s0001'=>'missing']),$record['slots']),'missing slot accepted');
    foreach(['<script>{{HCMS_s0001}}</script>','<style>{{HCMS_s0001}}</style>','<img alt="{{HCMS_s0001}}">','<!--{{HCMS_s0001}}-->','<a onclick="{{HCMS_s0001}}">X</a>','<a href="prefix{{HCMS_s0002}}">X</a>'] as $invalid)compatReject(fn()=>splitCompatibilityValidateTemplate($invalid,$record['slots']),'unsafe template context accepted');
    file_put_contents($root.'/content-data/site-resources/templates/page.html',$template.'tampered');
    compatReject(fn()=>splitCompatibilityRender($record,$page),'tampered template accepted');
    compatExpect(str_contains(splitCompatibilityEditorHtml(str_repeat('a',32)),'data-compatibility-editor')&&splitCompatibilityEditorHtml(str_repeat('b',32))==='','editor scoped to mapped content');
    echo "Compatibility presentation: operator pin, canonical fields, unsafe context and URL refusal, escaped output and scoped editor passed.\n";
}finally{
    // Remove only this self-created synthetic fixture.
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}
