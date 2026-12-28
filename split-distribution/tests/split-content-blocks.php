<?php
declare(strict_types=1);
$project=dirname(__DIR__);$root=sys_get_temp_dir().'/cms-block-fixture-'.bin2hex(random_bytes(6));
function ok(bool $v,string $why):void{if(!$v)throw new RuntimeException($why);}
function command(array $cmd):void{$p=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$o=stream_get_contents($pipes[1]);$e=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);ok(proc_close($p)===0,$o.$e);}
function removeFixture(string $p):void{if(is_dir($p)&&!is_link($p)){foreach(new FilesystemIterator($p) as $x)removeFixture($x->getPathname());rmdir($p);}else unlink($p);}
mkdir($root.'/private/state',0700,true);mkdir($root.'/content-data/site-config',0700,true);
try{
 file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'block-test','site_key'=>'block-test','site_name'=>'Block Test','language'=>'de']));
 command([PHP_BINARY,$project.'/core/bin/initialize-split-databases.php',$root]);putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
 command([PHP_BINARY,$project.'/core/bin/initialize-site.php']);command([PHP_BINARY,$project.'/core/bin/bootstrap-admin.php','block-admin','Block Admin']);
 require $project.'/core/app/split-runtime.php';require $project.'/core/app/split-format.php';require $project.'/core/app/split-release-check.php';
 $actor=(string)splitCmsDatabase()->query('SELECT user_id FROM cms_users LIMIT 1')->fetchColumn();$db=splitContentDatabase();
 $first=splitCreateDraft('Alpha <script>','alpha','Summary <b>unsafe</b>','Body',$actor,'post');splitPublishDraft($first,$actor,1);
 $second=splitCreateDraft('Beta','beta','Summary Beta','Body',$actor,'post');splitPublishDraft($second,$actor,1);
 $unknown=splitCreateDraft('Private draft','private-draft','','Draft',$actor,'post');
 $hidden=splitCreateDraft('Unlisted secret','unlisted','Secret','Body',$actor,'post');splitPublishDraft($hidden,$actor,1);
 $db->prepare("UPDATE content_versions SET metadata_json=json_set(metadata_json,'$.public_unlisted',json('true')) WHERE content_id=? AND lifecycle='published'")->execute([$hidden]);
 $future=splitCreateDraft('Future secret','future','','Draft',$actor,'post');splitPublishDraft($future,$actor,1,gmdate('Y-m-d\TH:i:s\Z',time()+86400));
 $line=fn($n,$x)=>':::block '.$n.' '.json_encode($x,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
 $cta=$line('cta',['label'=>'Details <script>','content_id'=>$first]);
 $teaser=$line('teaser',['title'=>'Selected','ids'=>[$second,$hidden,$first,$unknown,$future]]);
 $dynamic=$line('content-list',['title'=>'Latest','type'=>'post','sort'=>'title_asc','limit'=>2]);
 $related=$line('related',['title'=>'Continue','ids'=>[$first]]);
 $html=splitRenderStructuredBody(implode("\n\n",[$cta,$teaser,$dynamic,$related]));
 ok(str_contains($html,'index.php?seite=alpha')&&str_contains($html,'Details &lt;script&gt;'),'CTA escaped');
 ok(!str_contains($html,'<script>')&&!str_contains($html,'<b>unsafe</b>'),'Escape title and summary');
 ok(!str_contains($html,'Private draft')&&!str_contains($html,'Unlisted secret')&&!str_contains($html,'Future secret'),'No draft, unlisted, scheduled leakage');
 ok(strpos($html,'Beta')<strpos($html,'Alpha &lt;script&gt;'),'Manual order preserved');
 ok(str_contains($html,'cms-content-block--related')&&str_contains($html,'cms-content-block--content-list'),'All block types rendered');
 foreach([
  ['cta',['label'=>'x','content_id'=>'javascript:alert(1)']],
  ['cta',['label'=>'x','content_id'=>str_repeat('0',32)]],
  ['teaser',['title'=>'x','ids'=>[$first,$first]]],
  ['content-list',['title'=>'x','type'=>'post','sort'=>'random','limit'=>1]],
  ['content-list',['title'=>'x','type'=>'post','sort'=>'title_asc','limit'=>13]],
  ['content-list',['title'=>'x','type'=>'post','sort'=>'title_asc','limit'=>'1']],
  ['related',['title'=>'x','ids'=>['https://tracker.test/']]],
 ] as [$name,$fields])ok(splitDocumentBlocks($line($name,$fields))[0]['kind']==='invalid-functional-block','Reject invalid typed schema');
 ok(splitDocumentBlocks(':::block future-block {"foo":"bar"}')[0]['kind']==='invalid-functional-block','Unknown remains non-executable');
 // Release must not permit intentionally unresolved references or an unbounded page of lists.
 $report=splitReleaseTextReport('Test','',json_encode($teaser),'structured');ok(count(array_filter($report->findings,fn($f)=>$f->severity===\HybridCms\Accessibility\Severity::error))>0,'Missing publication blocks release');
 $many=implode("\n\n",array_fill(0,9,$dynamic));$report=splitReleaseTextReport('Test','',json_encode($many),'structured');ok(count(array_filter($report->findings,fn($f)=>str_contains($f->message,'acht Abfrageblöcke')))>0,'Bounded dynamic queries');
 $valid=$line('teaser',['title'=>'Good','ids'=>[$first,$second]]);
 $report=splitReleaseTextReport('Test','',json_encode($valid),'structured');ok(count(array_filter($report->findings,fn($f)=>$f->severity===\HybridCms\Accessibility\Severity::error))===0,'Valid blocks publishable');
 // Existing public projection is authoritative: a restricted cover never becomes a card image.
 $mid=str_repeat('a',32);$fid=str_repeat('b',64);$vid=$db->query("SELECT version_id FROM content_versions WHERE content_id='$first' AND lifecycle='published'")->fetchColumn();
 $db->prepare('INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,checksum,title,alt_text,creator,license,rights_status,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['block-test',$mid,'media/'.$mid,'image','image/jpeg',str_repeat('c',64),'Cover','Cover alt','Creator','CC BY-SA 4.0','restricted','2026-12-28']);
 $db->prepare('INSERT INTO media_files(site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES(?,?,?,?,?,?,?,?)')->execute(['block-test',$fid,$mid,'original','media/'.$mid.'/original.jpg','image/jpeg',100,str_repeat('c',64)]);
 $db->prepare('INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,usage_role,sort_order,created_at) VALUES(?,?,?,?,?,?,?,?)')->execute(['block-test',str_repeat('d',32),$mid,$first,$vid,'cover',0,'2026-12-28']);
 ok(!str_contains(splitRenderStructuredBody($valid),$mid),'Restricted cover omitted');
 $db->prepare("UPDATE media_assets SET rights_status='approved' WHERE media_id=?")->execute([$mid]);
 $cover=splitRenderStructuredBody($valid);ok(str_contains($cover,'media.php?id='.$mid)&&str_contains($cover,'Cover alt')&&str_contains($cover,'Creator'),'Approved cover projected with credit and alt');
 $db->prepare("UPDATE media_assets SET rights_status='restricted' WHERE media_id=?")->execute([$mid]);
 ok(!str_contains(splitRenderStructuredBody($valid),$mid),'Revoked cover immediately omitted');
 // Explicit auto mode uses ordinary relation table and the current public projection only.
 $q=$db->prepare('INSERT INTO content_relations(site_id,relation_id,from_content_id,to_content_id,relation_type,sort_order,created_at) VALUES(?,?,?,?,?,?,?)');
 foreach([[$first,$second,'relatedTo'],[$first,$hidden,'relatedTo'],[$unknown,$first,'relatedTo'],[$second,$first,'references']] as $i=>$r)$q->execute(['block-test',hash('md5','rel-'.$i),$r[0],$r[1],$r[2],$i,'2026-12-28']);
 $auto=$line('related',['title'=>'Automatisch','mode'=>'auto','source_id'=>$first,'limit'=>6]);$autoHtml=splitRenderStructuredBody($auto);
 ok(str_contains($autoHtml,'Beta')&&!str_contains($autoHtml,'Unlisted')&&!str_contains($autoHtml,'Private draft'),'Auto relationships only listed and current');
 ok(splitRenderStructuredBody($line('related',['title'=>'No leak','mode'=>'auto','source_id'=>$hidden,'limit'=>6]))==='','Unlisted source relations hidden');
 // A gallery uses only this version's rights-approved media map, even with other known IDs.
 $other=str_repeat('e',32);$gallery=$line('gallery',['title'=>'Gallery <script>','ids'=>[$mid,$other]]);
 $db->prepare("UPDATE media_assets SET rights_status='approved' WHERE media_id=?")->execute([$mid]);
 $approved=splitPublishedMediaUsages($db,'block-test',$vid);
 $inline=splitInlineLegacyMedia($db,'block-test',json_encode($gallery),'structured',$approved);
 ok(array_keys($inline)===[$mid],'No unattached gallery image lookup');
 $galHtml=splitRenderStructuredBody($gallery,$inline);
 ok(str_contains($galHtml,'Gallery &lt;script&gt;')&&str_contains($galHtml,'Cover alt')&&str_contains($galHtml,'Creator')&&!str_contains($galHtml,$other),'Gallery escaped caption, credit, rights');
 $externalInline=$inline;$externalInline[$mid]['inline_url']='https://tracker.test/pixel.png';ok(splitRenderStructuredBody($gallery,$externalInline)==='','External gallery URLs blocked even in projection');
 ok(count(splitInlineGalleryItems(json_encode($gallery),'structured',$inline))===1,'Existing image overview sees gallery');
 $version=['title'=>'Gallery','summary'=>'','body_format'=>'structured','body_json'=>json_encode($gallery),'version_id'=>$vid];
 try{splitAssertReleaseText($version);throw new LogicException('Unattached gallery published');}catch(InvalidArgumentException $expected){}
 $version['body_json']=json_encode($line('gallery',['title'=>'Gallery','ids'=>[$mid]]));splitAssertReleaseText($version);
 $db->prepare("UPDATE media_assets SET rights_status='restricted' WHERE media_id=?")->execute([$mid]);
 $inline=splitInlineLegacyMedia($db,'block-test',json_encode($gallery),'structured',splitPublishedMediaUsages($db,'block-test',$vid));
 ok(splitRenderStructuredBody($gallery,$inline)==='','Gallery rights revocation immediate');
 try{splitAssertReleaseText($version);throw new LogicException('Restricted gallery published');}catch(InvalidArgumentException $expected){}
 ok(splitDocumentBlocks($line('gallery',['title'=>'X','ids'=>['https://tracker.test/a.jpg']]))[0]['kind']==='invalid-functional-block','No external gallery URLs');
 ok(splitDocumentBlocks($line('related',['title'=>'X','mode'=>'auto','source_id'=>$first,'limit'=>99]))[0]['kind']==='invalid-functional-block','Related limit bounded');
 // Existing publication revoked after authoring: fresh render must immediately exclude it.
 $db->prepare('UPDATE content_items SET deleted_at=? WHERE content_id=?')->execute([gmdate('c'),$first]);
 ok(!str_contains(splitRenderStructuredBody($cta),'alpha')&&!str_contains(splitRenderStructuredBody($valid),'Alpha'),'Withdrawn target never leaked');
 echo "Native content blocks: validation, listed publication projection, ordering, release gates, escaping and withdrawal passed.\n";
}finally{putenv('CMS_INSTANCE_ROOT');putenv('CMS_BOOTSTRAP_PASSWORD');if(PHP_OS_FAMILY!=='Windows')removeFixture($root);}