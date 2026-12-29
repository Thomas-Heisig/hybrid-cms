<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-compatibility-presentation.php';
require_once dirname(__DIR__).'/core/app/split-pinned-media.php';
function compatExpect(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function compatReject(callable $fn,string $label):void{try{$fn();}catch(InvalidArgumentException|SplitRuntimeException|JsonException){return;}throw new RuntimeException($label);}
$root=sys_get_temp_dir().'/cms-compatibility-'.bin2hex(random_bytes(6));
foreach(['/content-data/site-config','/content-data/site-resources/templates','/private/config'] as $folder)mkdir($root.$folder,0700,true);
putenv('CMS_INSTANCE_ROOT='.$root);
file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'fixture','site_key'=>'fixture','site_name'=>'Fixture','language'=>'de','public_base_url'=>'https://example.test/']));
$template='<!doctype html><html><head><title>{{HCMS_TITLE}}</title><meta name="description" content="{{HCMS_SUMMARY}}"></head><body><main><p>{{HCMS_s0001}}</p><a href="{{HCMS_s0002}}">Source</a></main></body></html>';
$record=['file'=>'templates/page.html','sha256'=>hash('sha256',$template),'content_id'=>str_repeat('a',32),'slots'=>['s0001'=>'text','s0002'=>'url']];
file_put_contents($root.'/content-data/site-resources/templates/page.html',$template);
file_put_contents($root.'/private/config/trusted-presentation.json',json_encode(['schema'=>1,'site_id'=>'fixture','pages'=>['index.html'=>$record],'assets'=>[]]));
try {
    $sample=splitCompatibilityDocument('<html><body><main><section id="main-hero"><h1>Original</h1><a class="button" href="#unchanged">First</a></section><a class="button" href="#other">Second</a><section class="discovery">Discover</section></main></body></html>');
    $main=$sample->getElementsByTagName('main')->item(0);
    $targets=['hero_title'=>['attribute'=>'tag','value'=>'h1','tag'=>'h1','within'=>'main-hero'],'hero_button'=>['attribute'=>'class','value'=>'button','tag'=>'a','within'=>'main-hero'],'discover'=>['attribute'=>'class','value'=>'discovery','tag'=>'section']];
    splitCompatibilityApplyHomeDesign($main,$targets,['hero_title'=>'<script>safe</script>','hero_button'=>'Changed','discover'=>'off'],[]);
    $output=$sample->saveHTML();
    compatExpect(str_contains($output,'&lt;script&gt;safe&lt;/script&gt;')&&!str_contains($output,'<script>safe</script>')&&str_contains($output,'href="#unchanged">Changed</a>')&&str_contains($output,'href="#other">Second</a>')&&str_contains($output,'hidden'),'Mapped presentation text, scoped target and hide');
    compatExpect(splitPinnedMediaConfig()===[],'No implicit media import without explicit operator pin');
    $values=['s0001'=>'<script>alert(1)</script>','s0002'=>'https://example.invalid/?a=1&b=2'];
    $body=json_encode($values,JSON_THROW_ON_ERROR);
    compatExpect(splitCompatibilityRecord(str_repeat('a',32))===$record,'record binding');
    compatExpect(splitCompatibilitySlotValues($body,$record['slots'])===$values,'valid slot contract');
    $page=['title'=>'Headline','summary'=>'Summary', 'body_json'=>json_encode($body,JSON_THROW_ON_ERROR)];
    $html=splitCompatibilityRender($record,$page);
    compatExpect(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;')&&!str_contains($html,'<script>alert(1)</script>')&&str_contains($html,'?a=1&amp;b=2'),'escaped text and source URL');
    // Default pinned public rendering must keep the original body byte-for-byte, and
    // canonical targets come from the manifest, not arbitrary request hosts or queries.
    $_SERVER['HTTP_HOST']='attacker.invalid';$_SERVER['REQUEST_URI']='/index.php?theme_preview=secret';
    $projected=splitCompatibilityRenderPage(splitSiteConfig(),$record,$page);
    $dom=splitCompatibilityDocument($projected);$xp=new DOMXPath($dom);
    compatExpect($xp->query('//head/link[@rel="canonical"]')->length===1
        &&$xp->query('//head/link[@rel="canonical"]')->item(0)->getAttribute('href')==='https://example.test/'
        &&substr($projected,strpos($projected,'<body>'))===substr($html,strpos($html,'<body>'))
        &&!str_contains($projected,'attacker.invalid')&&!str_contains($projected,'theme_preview=secret'),'canonical home and body preservation');
    $detail=splitCompatibilityCanonicalUrl(['pages'=>['detail.html'=>$record]],$record);
    compatExpect($detail==='https://example.test/detail.html','canonical detail route from manifest');
    $duplicates=str_replace('</head>','<link rel="canonical" href="https://old.invalid/"><link rel="CANONICAL" href="https://duplicate.invalid/"></head>',$html);
    $single=splitCompatibilityCanonicalHtml($duplicates,$detail);
    $xp=new DOMXPath(splitCompatibilityDocument($single));
    compatExpect($xp->query('//head/link[@rel="canonical"]')->length===1&&!str_contains($single,'old.invalid')&&!str_contains($single,'duplicate.invalid'),'replace historical duplicate canonical tags');
    $preview=splitCompatibilityRenderPage(splitSiteConfig(),$record,$page,'Private preview',['id'=>'fixture','query'=>'theme_preview=fixture&signature=synthetic']);
    $xp=new DOMXPath(splitCompatibilityDocument($preview));
    compatExpect($xp->query('//head/link[@rel="canonical"]')->length===0
        &&$xp->query('//head/meta[@name="robots"]')->item(0)->getAttribute('content')==='noindex, nofollow'
        &&str_contains($preview,'Private preview'),'private preview has no canonical and is noindex');
    foreach(['javascript:alert(1)','https://user@example.invalid/path','https://example.invalid/a b'] as $invalid){$bad=$values;$bad['s0002']=$invalid;compatReject(fn()=>splitCompatibilitySlotValues(json_encode($bad),$record['slots']),'unsafe URL accepted');}
    compatReject(fn()=>splitCompatibilitySlotValues(json_encode(['s0001'=>'missing']),$record['slots']),'missing slot accepted');
    foreach(['<script>{{HCMS_s0001}}</script>','<style>{{HCMS_s0001}}</style>','<img alt="{{HCMS_s0001}}">','<!--{{HCMS_s0001}}-->','<a onclick="{{HCMS_s0001}}">X</a>','<a href="prefix{{HCMS_s0002}}">X</a>'] as $invalid)compatReject(fn()=>splitCompatibilityValidateTemplate($invalid,$record['slots']),'unsafe template context accepted');
    file_put_contents($root.'/content-data/site-resources/templates/page.html',$template.'tampered');
    compatReject(fn()=>splitCompatibilityRender($record,$page),'tampered template accepted');
    compatExpect(str_contains(splitCompatibilityEditorHtml(str_repeat('a',32)),'data-compatibility-editor')&&splitCompatibilityEditorHtml(str_repeat('b',32))==='','editor scoped to mapped content');
    $document=splitCompatibilityDocument('<!doctype html><html><body><main><h1>Fixture</h1><h2>Section title</h2><p>Existing text</p><form><input id="calculator" value="10"></form><a href="https://example.invalid/">Actual source</a><a href="index.html#section">Local</a><a href="https://example.invalid/index.html">External</a></main></body></html>');
    $main=$document->getElementsByTagName('main')->item(0);
    splitCompatibilityLayout($main,['type'=>'uebersicht','intro'=>'<script>Unsafe</script>','search'=>false,'letters'=>false,'abbreviations'=>false]);
    $out=(string)$document->saveHTML();
    compatExpect(str_contains($out,'data-content-layout="uebersicht"')&&str_contains($out,'href="#compat-heading-1"')&&str_contains($out,'&lt;script&gt;Unsafe&lt;/script&gt;')&&str_contains($out,'id="calculator"')&&str_contains($out,'Existing text'),'overview keeps safe content and controls');
    splitCompatibilityPreviewLinks($document,['pages'=>['index.html'=>$record]],['query'=>'theme_preview=fixture&signature=synthetic']);
    $out=(string)$document->saveHTML();
    compatExpect(str_contains($out,'index.html?theme_preview=fixture&amp;signature=synthetic#section')&&str_contains($out,'href="https://example.invalid/index.html"'),'preview signature limited to mapped local routes');
    $document=splitCompatibilityDocument('<!doctype html><html><body><main><h2>References</h2><a href="https://example.invalid/source">Example source</a></main></body></html>');
    splitCompatibilityLayout($document->getElementsByTagName('main')->item(0),['type'=>'bibliografie','intro'=>'','search'=>true,'letters'=>true,'abbreviations'=>true]);
    $out=(string)$document->saveHTML();
    compatExpect(str_contains($out,'data-content-bibliography')&&str_contains($out,'data-bibliography-entry')&&str_contains($out,'data-bibliography-search')&&str_contains($out,'Example source'),'bibliography based on genuine source links');
    $metadata=splitCompatibilitySectionsMetadata('{}',$record,2,['order'=>['1','0'],'sections'=>[['title'=>'New section','text'=>'New text <script>unsafe</script>','after'=>'0']]]);
    $values=splitCompatibilitySectionsValues($record,2,$metadata);
    compatExpect($values['order']===[1,0]&&$values['sections'][0]['title']==='New section','sections preserve intentional order');
    $document=splitCompatibilityDocument('<!doctype html><html><body><main><section id="one"><p>Original one</p></section><section id="two"><form><input id="calculator" value="10"></form></section></main></body></html>');
    $main=$document->getElementsByTagName('main')->item(0);splitCompatibilityApplySections($main,splitCompatibilityMainGroups($main),$values);$out=(string)$document->saveHTML();
    compatExpect(strpos($out,'id="two"')<strpos($out,'id="one"')&&strpos($out,'id="one"')<strpos($out,'New section')&&str_contains($out,'id="calculator"')&&!str_contains($out,'<script>unsafe</script>'),'reorder preserves originals and escapes inserted content');
    compatReject(fn()=>splitCompatibilitySectionsMetadata('{}',$record,2,['order'=>['0','0'],'sections'=>[]]),'duplicate order accepted');
    compatReject(fn()=>splitCompatibilitySectionsMetadata('{}',$record,2,['order'=>['0','1'],'sections'=>[['title'=>'x','text'=>':::block faq {"frage":"x","antwort":"y"}','after'=>'0']]]),'unsupported extension block accepted');
    echo "Compatibility presentation: operator pin, canonical fields, unsafe context and URL refusal, escaped output and scoped editor passed.\n";
}finally{
    // Remove only this self-created synthetic fixture.
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);
}
