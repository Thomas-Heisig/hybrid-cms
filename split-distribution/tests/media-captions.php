<?php
declare(strict_types=1);

$project = is_dir(dirname(__DIR__).'/core/app')?dirname(__DIR__):dirname(__DIR__,2);
if (($argv[1] ?? '') !== '--child') {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-caption-test-' . bin2hex(random_bytes(8));
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $root],
        [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Layout test process could not start.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $status = proc_close($process);
    $path = realpath($root);
    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-caption-test-';
    if ($path !== false && stripos($path, $prefix) === 0) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
    if ($status !== 0) {
        throw new RuntimeException($stdout . $stderr);
    }
    echo $stdout;
    exit(0);
}
$root = $argv[2] ?? '';
$prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-caption-test-';
if (preg_match('/\A' . preg_quote($prefix, '/') . '[a-f0-9]{16}\z/D', $root) !== 1 || file_exists($root)) {
    throw new RuntimeException('Invalid fixture root.');
}
$state = $root . '/private/state';
$config = $root . '/content-data/site-config';
mkdir($state, 0700, true);
mkdir($config, 0700, true);
file_put_contents($config . '/site.json', json_encode(['schema_version'=>1,'site_id'=>'layout-test',
    'site_key'=>'layout-test','site_name'=>'Layout Test','language'=>'de'], JSON_THROW_ON_ERROR));
foreach (['cms' => 1, 'content' => 5] as $name => $count) {
    $db = new PDO('sqlite:' . $state . '/' . $name . '.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    for ($i=1; $i<=$count; $i++) {
        $db->exec(file_get_contents($project . '/core/database/schema/' . $name . '-v' . $i . '.sql'));
    }
    $db->exec('PRAGMA user_version=' . $count);
    $db=null;
}
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once $project . '/core/app/split-runtime.php';
require_once $project . '/core/app/split-content-history.php';
function layoutExpect(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function rejectLayout(callable $action, string $message): void
{
    try { $action(); } catch (InvalidArgumentException $expected) {return;}
    throw new RuntimeException($message);
}
function layoutInput(string $type, string $intro, bool $flags): array
{
    return ['type'=>$type,'intro'=>$intro,'search'=>$flags?'1':'0',
        'letters'=>$flags?'1':'0','abbreviations'=>$flags?'1':'0'];
}
function layoutJSON(mixed $value): string {return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
$site='layout-test';
$cms=splitCmsDatabase();
$cms->exec("INSERT INTO cms_instance(site_id,site_key,site_name,core_version,core_schema_version,data_schema_version) VALUES ('layout-test','layout-test','Layout Test','test',1,5)");
$cms->exec("INSERT INTO cms_roles(site_id,role_key,name) VALUES ('layout-test','editor','Editor'),('layout-test','reviewer','Reviewer'),('layout-test','admin','Admin')");
$editor=str_repeat('a',32);$reviewer=str_repeat('b',32);$admin=str_repeat('d',32);
foreach ([$editor=>'editor',$reviewer=>'reviewer',$admin=>'admin'] as $actor=>$role) {
    $cms->prepare("INSERT INTO cms_users(site_id,user_id,login_name,display_name,password_hash,status,created_at,updated_at) VALUES (?,?,?,?,?,'active','2020','2020')")
        ->execute([$site,$actor,$role,$role,password_hash('fixture',PASSWORD_DEFAULT)]);
    $cms->prepare("INSERT INTO cms_user_roles(site_id,user_id,role_key,granted_at) VALUES (?,?,?,'2020')")
        ->execute([$site,$actor,$role]);
}
$db=splitContentDatabase();
require_once $project.'/core/app/split-media-captions.php';
require_once $project.'/core/app/split-atlas-editorial.php';
$vtt="WEBVTT\r\n\r\n1\r\n00:00.000 --> 00:01.000\r\n[Sprecher] Beispieltext.\r\n\r\n00:01.000 --> 00:02.500\r\n[Geräusch]";
$parsed=splitParseVtt($vtt);layoutExpect(count($parsed['cues'])===2&&$parsed['cues'][1]['end']===2500&&str_starts_with($parsed['vtt'],"WEBVTT\n\n00:00:00.000"),'WebVTT Normalisierung falsch.');
foreach(["WEBVTT\n\nSTYLE\n::cue {color:red}","WEBVTT\n\n00:03.000 --> 00:01.000\nReversed","WEBVTT\n\n00:00.000 --> 00:01.000 line:0\nText","WEBVTT\n\n00:00.000 --> 00:01.000\n<script>alert(1)</script>","WEBVTT\n\n00:00.000 --> 00:01.000\n".str_repeat('x',131073)]as$bad)rejectLayout(fn()=>splitParseVtt($bad),'Unsafe WebVTT accepted.');
$id=splitCreateDraft('Video','video-beispiel','','Text',$editor,'post');
$media=str_repeat('c',32);$file=str_repeat('e',64);$now=gmdate('Y-m-d\TH:i:s\Z');
$db->prepare("INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,checksum,title,rights_status,created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([$site,$media,'fixture/video','video','video/mp4',str_repeat('f',64),'Testfilm','approved',$now]);
$db->prepare("INSERT INTO media_files(site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([$site,$file,$media,'original','fixture/video/original.mp4','video/mp4',100,str_repeat('f',64)]);
$version=$db->query("SELECT version_id FROM content_versions WHERE content_id=".$db->quote($id)." AND version_no=1")->fetchColumn();
$db->prepare("INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([$site,str_repeat('1',32),$media,$id,$version,'abschnitt-1','inline',1,$now]);
splitPublishDraft($id,$editor,1);
$page=splitPublishedPages('video-beispiel')[0];layoutExpect(count($page['public_attachments'])===1,'Approved media fixture missing.');
$track=['media_id'=>$media,'file_id'=>$file,'kind'=>'captions','language'=>'de','label'=>'Beispiel <clip>','source'=>'Eigener geprüfter Text','vtt'=>$vtt,'rights_confirmed'=>true];$trackId=splitCaptionId($track);
rejectLayout(fn()=>splitSaveCaptionDraft($id,2,$track,null,$editor),'Nonadmin accepted.');
rejectLayout(fn()=>splitSaveCaptionDraft($id,1,$track,null,$admin),'Stale revision accepted.');
$unapproved=$track;$unapproved['rights_confirmed']=false;rejectLayout(fn()=>splitSaveCaptionDraft($id,2,$unapproved,null,$admin),'Track rights not confirmed.');
$wrong=$track;$wrong['file_id']=str_repeat('a',64);rejectLayout(fn()=>splitSaveCaptionDraft($id,2,$wrong,null,$admin),'Foreign file accepted.');
layoutExpect(splitSaveCaptionDraft($id,2,$track,null,$admin)===3,'Caption draft not saved.');
layoutExpect(splitCaptionPublicTracks($db,$site,splitPublishedPages('video-beispiel')[0])===[],'Unpublished text exposed.');
splitPublishDraft($id,$editor,3);$page=splitPublishedPages('video-beispiel')[0];$tracks=splitCaptionPublicTracks($db,$site,$page);
layoutExpect(isset($tracks[$trackId])&&$tracks[$trackId]['vtt']===$parsed['vtt'],'Published caption missing.');
// Real HTTP endpoint, using an isolated loopback-only server; the distribution must be materialized (as in CI).
$doc=dirname(__DIR__).'/public';$server=null;
if(is_file(dirname(__DIR__).'/core/app/split-runtime.php')&&is_file($doc.'/captions.php')){
    $socket=stream_socket_server('tcp://127.0.0.1:0',$err,$message);if($socket===false)throw new RuntimeException('Cannot reserve fixture port.');$address=stream_socket_get_name($socket,false);fclose($socket);
    $server=proc_open([PHP_BINARY,'-S',$address,'-t',$doc],[0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes);
    if(!is_resource($server))throw new RuntimeException('Cannot launch HTTP fixture.');fclose($pipes[0]);
    $base='http://'.$address.'/';$ready=false;
    for($i=0;$i<100;$i++){if(($test=@stream_socket_client('tcp://'.$address,$err,$message,0.1))!==false){fclose($test);$ready=true;break;}usleep(30000);}
    layoutExpect($ready,'HTTP fixture unavailable.');
    $httpFetch=static function(string $url,string $method='GET'):array{$body=file_get_contents($url,false,stream_context_create(['http'=>['ignore_errors'=>true,'method'=>$method,'timeout'=>10,'follow_location'=>0]]));return [(string)$body,implode("\n",$http_response_header??[])];};
    $endpoint=$base.splitCaptionTrackUrl('video-beispiel',$trackId);
    try{
        [$body,$headers]=$httpFetch($endpoint);layoutExpect($body===$parsed['vtt']&&str_contains($headers,'200 OK')&&stripos($headers,'Content-Type: text/vtt')!==false&&stripos($headers,'Cache-Control: no-store')!==false,'Native VTT HTTP output incorrect: '.$headers);
        [$body,$headers]=$httpFetch($endpoint,'HEAD');layoutExpect($body===''&&str_contains($headers,'200 OK'),'HEAD broken.');
        [$body,$headers]=$httpFetch($endpoint,'POST');layoutExpect(str_contains($headers,'405'),'POST accepted.');
        [$body,$headers]=$httpFetch($base.splitCaptionTrackUrl('video-beispiel',$trackId,true));layoutExpect(str_contains($headers,'200 OK')&&str_contains($body,'[Sprecher] Beispieltext.')&&!str_contains($body,'<clip>')&&str_contains($body,'Eigener geprüfter Text'),'Text alternative HTTP output unsafe.');
        $db->prepare('UPDATE media_assets SET rights_status=\'restricted\' WHERE media_id=?')->execute([$media]);
        [$body,$headers]=$httpFetch($endpoint);layoutExpect(str_contains($headers,'404')&&!str_contains($body,'Beispieltext'),'Revoked media still served caption.');
        $db->prepare('UPDATE media_assets SET rights_status=\'approved\' WHERE media_id=?')->execute([$media]);
        [$body,$headers]=$httpFetch(str_replace('video-beispiel','other-content',$endpoint));layoutExpect(str_contains($headers,'404'),'Unrelated content exposed track.');
    }finally{proc_terminate($server);proc_close($server);}
}else{echo "HTTP endpoint fixture skipped: materialize split distribution for HTTP checks.\n";}
foreach([true,false] as $atlas){$html=implode('',array_merge(...array_values(splitAtlasAttachmentGroups($page['public_attachments'],$atlas,$page['slug'],$tracks))));layoutExpect(str_contains($html,'<track kind="captions"')&&str_contains($html,'captions.php?seite=video-beispiel&amp;track=')&&str_contains($html,'format=text')&&!str_contains($html,'<clip>'),'Native player and text link incorrect.');}
layoutExpect(splitCaptionTracksForAttachments($tracks,[['media_id'=>$media,'file_id'=>str_repeat('0',64),'mime_type'=>'video/mp4']])===[],'Wrong file exposed.');
$db->prepare('UPDATE media_assets SET rights_status=\'restricted\' WHERE media_id=?')->execute([$media]);
layoutExpect(splitCaptionPublicTracks($db,$site,splitPublishedPages('video-beispiel')[0])===[],'Rights withdrawal did not block track.');
$db->prepare('UPDATE media_assets SET rights_status=\'approved\' WHERE media_id=?')->execute([$media]);
layoutExpect(splitSaveCaptionDraft($id,4,null,$trackId,$admin)===5,'Removal draft missing.');
layoutExpect(isset(splitCaptionPublicTracks($db,$site,splitPublishedPages('video-beispiel')[0])[$trackId]),'Draft removal prematurely changed publication.');
splitPublishDraft($id,$editor,5);
layoutExpect(splitCaptionPublicTracks($db,$site,splitPublishedPages('video-beispiel')[0])===[],'Published removal not applied.');
layoutExpect($db->query('PRAGMA integrity_check')->fetchColumn()==='ok'&&$db->query('PRAGMA foreign_key_check')->fetch()===false,'Database integrity failed.');
echo "WebVTT parser, editorial rights+version checks, native tracks, actual publication/removal and media rights withdrawal passed.\n";