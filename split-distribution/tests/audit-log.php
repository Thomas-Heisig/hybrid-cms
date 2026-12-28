<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-audit-log.php';
function auditExpect(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function auditReject(callable $fn,string $why):void{try{$fn();}catch(InvalidArgumentException){return;}throw new RuntimeException($why);}
function auditRemove(string $path):void{if(is_dir($path)&&!is_link($path)){foreach(new FilesystemIterator($path) as $entry)auditRemove($entry->getPathname());rmdir($path);}else unlink($path);}
$root=sys_get_temp_dir().'/audit-log-fixture-'.bin2hex(random_bytes(6));mkdir($root,0700);$dbPath=$root.'/cms.sqlite';
try{
    $db=new PDO('sqlite:'.$dbPath,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE cms_users(site_id TEXT,user_id TEXT,display_name TEXT,PRIMARY KEY(site_id,user_id));CREATE TABLE cms_audit_events(event_id TEXT PRIMARY KEY,site_id TEXT,actor_id TEXT,action TEXT,object_type TEXT,object_id TEXT,created_at TEXT,details_json TEXT);CREATE INDEX cms_audit_events_site_created ON cms_audit_events(site_id,created_at)');
    $db->exec("INSERT INTO cms_users VALUES ('site','alice','Alice'),('site','bob','Bob'),('foreign','alice','Foreign Alice')");
    $insert=$db->prepare('INSERT INTO cms_audit_events VALUES(?,?,?,?,?,?,?,?)');
    for($i=0;$i<52;$i++)$insert->execute([sprintf('needle%03d',$i),'site','alice',$i===51?'auditneedleAB':'auditneedle_%','fixture',(string)$i,'2020-01-01T10:00:00Z','{}']);
    $events=[['content.published','alice','2026-12-28T08:00:00Z'],['media.rights.review','bob','2026-12-28T09:00:00Z'],['theme.changed','alice','2026-12-28T10:00:00Z'],['mail.send_requested','bob','2026-12-28T11:00:00Z'],['auth.login_verified','alice','2026-12-28T12:00:00Z'],['plugin.changed',null,'2026-12-28T13:00:00Z'],['unknown.future',null,'2026-12-28T14:00:00Z'],['content.updated','alice','2026-12-29T00:00:00Z']];
    foreach($events as $idx=>[$action,$actor,$date])$insert->execute(['event'.$idx,'site',$actor,$action,'content','example',$date,json_encode(['message'=>'<script>FixtureScript</script>','nested'=>['access_token'=>'DO_NOT_SHOW_SECRET'],'normal'=>'visible-note'])]);
    $insert->execute(['foreign-event','foreign','alice','content.published','content','foreign','2030-01-01T00:00:00Z','{"text":"FOREIGN ONLY"}']);
    $insert=null;$before=hash_file('sha256',$dbPath);
    $filters=splitAuditFilters([]);$list=splitAuditList($db,'site',$filters);
    auditExpect($filters['size']===25&&$list['total']===60&&$list['pages']===3&&count($list['items'])===25&&$list['items'][0]['event_id']==='event7','Smaller default page, site isolation and order');
    $page2=splitAuditList($db,'site',splitAuditFilters(['page'=>'2']));$allIds=array_merge(array_column($list['items'],'event_id'),array_column($page2['items'],'event_id'),array_column(splitAuditList($db,'site',splitAuditFilters(['page'=>'3']))['items'],'event_id'));
    auditExpect(count(array_unique($allIds))===60&&count($allIds)===60,'Deterministic stable pages without duplicates');
    auditExpect(splitAuditList($db,'site',splitAuditFilters(['page'=>'4']))['out_of_range'],'Out-of-range recognized');
    $counts=splitAuditFacetCounts($db,'site',$filters);auditExpect(array_sum($counts)===60&&$counts['editorial']===2&&$counts['media']===1&&$counts['other']===53,'Category boundaries and fallback');
    $f=splitAuditFilters(['category'=>'editorial','actor'=>'alice','from'=>'2026-12-28','to'=>'2026-12-28','sort'=>'oldest','size'=>'10']);$r=splitAuditList($db,'site',$f);auditExpect($r['total']===1&&$r['items'][0]['event_id']==='event0','Combined category/actor/date and inclusive day');
    $system=splitAuditList($db,'site',splitAuditFilters(['actor'=>'@system']));auditExpect($system['total']===2,'System actors');
    $old=splitAuditList($db,'site',splitAuditFilters(['sort'=>'oldest','action'=>'auditneedle_%','size'=>'50']));auditExpect($old['items'][0]['event_id']==='needle000'&&$old['pages']===2,'Exact action and oldest aggregation');
    $needle=splitAuditFilters(['q'=>'auditneedle_%','size'=>'50']);$res=splitAuditList($db,'site',$needle);$opts=splitAuditOptions($db,'site',$needle);
    auditExpect($res['total']===51&&count($res['items'])===50&&array_column($opts['actions'],'action')===['auditneedle_%'],'Literal percent/underscore and relevant action facets');
    $details=splitAuditDetail($db,'site','event0');auditExpect($details['category']==='editorial'&&splitAuditDetail($db,'site','foreign-event')===null,'Detail site scope');
    $text=splitAuditDetailsText($details['details_json']);auditExpect(str_contains($text,'<script>FixtureScript</script>')&&str_contains($text,'[geschützt]')&&!str_contains($text,'DO_NOT_SHOW_SECRET'),'Credential redaction and details');
    auditExpect(str_contains(splitAuditDetailsText('{"password":"rawsecret"',true),'länger')&&!str_contains(splitAuditDetailsText('{"password":"rawsecret"',true),'rawsecret'),'Oversized malformed detail not exposed');
    foreach([['page'=>'0'],['size'=>'1000'],['category'=>'foreign'],['from'=>'2026-02-31'],['from'=>'2026-12-29','to'=>'2026-12-28'],['q'=>['bad']],['sort'=>'random'],['q'=>"x\r\n"]]as $bad)auditReject(fn()=>splitAuditFilters($bad),'Invalid parameter accepted');
    $href=splitAuditHref($f,['page'=>2]);auditExpect(str_contains($href,'category=editorial')&&str_contains($href,'actor=alice')&&str_contains($href,'from=2026-12-28')&&str_contains($href,'page=2'),'All filters retained in pagination');
    $db=null;auditExpect(hash_file('sha256',$dbPath)===$before,'Audit data changed by query');
    // Actual endpoint rendering and authorization, synthetic runtime identities only.
    $web=$root.'/web';mkdir($web.'/public',0700,true);mkdir($web.'/core/app',0700,true);$project=dirname(__DIR__);
    copy($project.'/public/admin-audit.php',$web.'/public/admin-audit.php');copy($project.'/core/app/split-audit-log.php',$web.'/core/app/split-audit-log.php');
    file_put_contents($web.'/core/app/split-runtime.php','<?php function splitSecurityHeaders($admin){} function splitSiteInstance(){return ["site_id"=>"site"];} function splitCurrentUser(){return getenv("ROLE")==="none"?null:["role_key"=>getenv("ROLE")];} function splitCmsDatabase(){return new PDO("sqlite:".getenv("AUDIT_FIXTURE"));} function redirect($url){http_response_code(303);echo $url;exit;} function splitHtmlStart($site,$title,$admin){} function splitHtmlEnd($extra,$admin){} function h($value){return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,"UTF-8");} function splitHttpError($e){http_response_code(500);echo "fixture error ".$e->getMessage();}');
    $runner=$web.'/run.php';file_put_contents($runner,'<?php putenv("ROLE=".$argv[1]);putenv("AUDIT_FIXTURE=".$argv[2]);$_SERVER=["REQUEST_METHOD"=>$argv[3]];parse_str($argv[4],$_GET);register_shutdown_function(static function(){echo "\nSTATUS=".(http_response_code()?:200);});require __DIR__."/public/admin-audit.php";');
    $run=static function(string $role,string $method,string $query)use($runner,$dbPath):string{$proc=proc_open([PHP_BINARY,$runner,$role,$dbPath,$method,$query],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);auditExpect(proc_close($proc)===0,'Endpoint fixture: '.$err);return $out;};
    auditExpect(str_contains($run('none','GET',''),'STATUS=303'),'Anonymous audit exposed');auditExpect(str_contains($run('editor','GET',''),'STATUS=403'),'Editor audit exposed');auditExpect(str_contains($run('admin','POST',''),'STATUS=405'),'Audit accepts write POST');
    $html=$run('admin','GET','');auditExpect(str_contains($html,'STATUS=200')&&substr_count($html,'class="admin-compact-item"')===25&&str_contains($html,'Ereigniskategorien')&&str_contains($html,'Ereignisdetails öffnen')&&str_contains($html,'name="size"'),'Rendered compact list/filter/detail links');
    $html=$run('admin','GET','event=event0');auditExpect(str_contains($html,'STATUS=200')&&str_contains($html,'Ereignisdetails')&&str_contains($html,'&lt;script&gt;FixtureScript&lt;/script&gt;')&&!str_contains($html,'<script>FixtureScript</script>')&&!str_contains($html,'DO_NOT_SHOW_SECRET'),'Safe detail rendering');
    auditExpect(str_contains($run('admin','GET','event=foreign-event'),'STATUS=404')&&str_contains($run('admin','GET','page=0'),'STATUS=400'),'Foreign detail/invalid filter authorization');
    auditExpect(hash_file('sha256',$dbPath)===$before,'Audit endpoint changed records');echo "Audit categories, filters, pagination, rendering and site/admin boundaries passed.\n";
}finally{$db=null;if(is_dir($root))auditRemove($root);}
