<?php
declare(strict_types=1);
$project=dirname(__DIR__);$root=sys_get_temp_dir().'/cms-audited-tools-'.bin2hex(random_bytes(6));
function expect(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
foreach(['/content-data/site-config','/content-data/site-resources/templates','/content-data/site-resources/assets','/private/config'] as $folder)mkdir($root.$folder,0700,true);
file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'fixture','site_key'=>'fixture','site_name'=>'Fixture','language'=>'de']));
$template='<!doctype html><html><head><title>{{HCMS_TITLE}}</title></head><body><main><section id="calc"><form><input id="value"></form></section><section id="other">Not a calculator</section></main><script src="tool.js" defer></script></body></html>';$script='/* reviewed fixture */';
file_put_contents($root.'/content-data/site-resources/templates/page.html',$template);file_put_contents($root.'/content-data/site-resources/assets/tool.js',$script);
$manifest=['schema'=>1,'site_id'=>'fixture','pages'=>['index.html'=>['file'=>'templates/page.html','sha256'=>hash('sha256',$template),'content_id'=>str_repeat('a',32),'slots'=>[]]],'assets'=>['tool.js'=>['file'=>'assets/tool.js','sha256'=>hash('sha256',$script)]],'audited_tools'=>['test-tool'=>['title'=>'Fixture tool','description'=>'Reviewed fixture','page'=>'index.html','anchor'=>'calc','kind'=>'calculator','scripts'=>['tool.js']]]];
putenv('CMS_INSTANCE_ROOT='.$root);
function probe(string $project,string $root,array $manifest,bool $expected):void{
    file_put_contents($root.'/private/config/trusted-presentation.json',json_encode($manifest,JSON_THROW_ON_ERROR));
    $code='require '.var_export($project.'/core/app/split-runtime.php',true).';require_once '.var_export($project.'/core/app/split-calculator-tools.php',true).';try{$items=splitAuditedCalculatorCatalog();echo json_encode($items,JSON_THROW_ON_ERROR);}catch(SplitRuntimeException $error){echo "rejected";}';
    $proc=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);expect(proc_close($proc)===0&&$errors==='',$output.$errors);
    expect($expected?str_contains($output,'index.html#calc'):$output==='rejected','unexpected audited tool validation: '.$output);
}
try{probe($project,$root,$manifest,true);foreach([['page','https://invalid.example/tool'],['anchor','missing'],['anchor','other'],['scripts',['unregistered.js']],['scripts',['../tool.js']]] as [$key,$value]){$bad=$manifest;$bad['audited_tools']['test-tool'][$key]=$value;probe($project,$root,$bad,false);}file_put_contents($root.'/content-data/site-resources/assets/tool.js','tampered');probe($project,$root,$manifest,false);echo "Audited calculator tools: trusted route/anchor, actual form, pinned script and tamper refusal passed.\n";
}finally{foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);}
