<?php
declare(strict_types=1);
// Actual authenticated native and pinned preview responses in a disposable instance.
$project=dirname(__DIR__);
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms-unsaved-preview-'.bin2hex(random_bytes(6));
$state=$root.'/private/state';$config=$root.'/content-data/site-config';$private=$root.'/private/config';
$sessions=$root.'/sessions';$templates=$root.'/content-data/site-resources/templates';
foreach([$state,$config,$private,$sessions,$templates] as $dir)if(!mkdir($dir,0700,true))throw new RuntimeException('fixture directory missing');
$oldRoot=getenv('CMS_INSTANCE_ROOT');$oldPassword=getenv('CMS_BOOTSTRAP_PASSWORD');$server=null;$db=null;
function pvCheck(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function pvRequest(string $base,?array $fields=null,bool $authenticated=true):array{
    $headers=$authenticated?"Cookie: PHPSESSID=previewprotocoladmin\r\n":'';
    $options=['ignore_errors'=>true,'follow_location'=>0,'timeout'=>10,'header'=>$headers];
    if($fields!==null){
        $options['method']='POST';$options['header'].="Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content']=http_build_query($fields);
    }
    $body=file_get_contents($base.'preview-unsaved.php',false,stream_context_create(['http'=>$options]));
    pvCheck(is_string($body),'preview HTTP request failed');
    return [$body,implode("\n",$http_response_header??[])];
}
try{
    file_put_contents($config.'/site.json',json_encode(['schema_version'=>1,'site_id'=>'preview-fixture',
        'site_key'=>'preview-fixture','site_name'=>'Preview fixture','language'=>'de','public_base_url'=>'https://example.test/'],JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
    foreach([['initialize-split-databases.php',$root],['initialize-site.php'],['bootstrap-admin.php','preview-admin','Preview Admin']] as $arguments){
        $script=array_shift($arguments);
        $proc=proc_open([PHP_BINARY,$project.'/core/bin/'.$script,...$arguments],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        pvCheck(is_resource($proc),'fixture initialization failed');fclose($pipes[0]);$output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        pvCheck(proc_close($proc)===0,'fixture setup failed: '.$output);
    }
    $auth=new PDO('sqlite:'.$state.'/cms.sqlite');
    $owner=$auth->query("SELECT user_id,password_hash FROM cms_users WHERE login_name='preview-admin'")->fetch(PDO::FETCH_ASSOC);
    pvCheck(is_array($owner),'fixture owner missing');$auth=null;
    $token=bin2hex(random_bytes(32));ini_set('session.use_strict_mode','0');session_save_path($sessions);
    session_id('previewprotocoladmin');session_start();
    $_SESSION=['split_admin_user_id'=>$owner['user_id'],'split_password_version'=>hash('sha256',$owner['password_hash']),
        'split_last_activity'=>time(),'csrf'=>$token];session_write_close();
    $db=new PDO('sqlite:'.$state.'/content.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $native=str_repeat('a',32);$legacy=str_repeat('b',32);
    $insertItem=$db->prepare('INSERT INTO content_items(site_id,content_id,created_at) VALUES (?,?,?)');
    $insertVersion=$db->prepare('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,lifecycle,schema_version,created_at)
        VALUES (?,?,?,1,?,?,?,?,?,?,?,?,1,?)');
    foreach([[$native,str_repeat('c',32),'native','Original native'],[$legacy,str_repeat('d',32),'legacy',json_encode(['s0001'=>'Original legacy'],JSON_THROW_ON_ERROR)]] as [$id,$version,$slug,$body]){
        $insertItem->execute(['preview-fixture',$id,'2026-01-01T00:00:00Z']);
        $insertVersion->execute(['preview-fixture',$version,$id,'page','page','Original',$slug,'de','plain',json_encode($body,JSON_THROW_ON_ERROR),'draft','2026-01-01T00:00:00Z']);
    }
    $template='<!doctype html><html><head><title>{{HCMS_TITLE}}</title><meta name="description" content="{{HCMS_SUMMARY}}"></head><body><main><p>{{HCMS_s0001}}</p></main></body></html>';
    file_put_contents($templates.'/preview.html',$template);
    file_put_contents($private.'/trusted-presentation.json',json_encode(['schema'=>1,'site_id'=>'preview-fixture','pages'=>['legacy.html'=>[
        'file'=>'templates/preview.html','sha256'=>hash('sha256',$template),'content_id'=>$legacy,'slots'=>['s0001'=>'text']]],'assets'=>[]],JSON_THROW_ON_ERROR));
    $before=$db->query('SELECT * FROM content_versions ORDER BY version_id')->fetchAll(PDO::FETCH_ASSOC);
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);pvCheck(is_resource($socket),'fixture port unavailable');
    $port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$sessions,'-S','127.0.0.1:'.$port,'-t',$project.'/public'],
        [0=>['pipe','r'],1=>['file',$root.'/server.log','a'],2=>['file',$root.'/server.log','a']],$pipes);
    pvCheck(is_resource($server),'preview server unavailable');fclose($pipes[0]);$ready=false;
    for($i=0;$i<50;$i++) { $probe=@fsockopen('127.0.0.1',$port);if(is_resource($probe)){fclose($probe);$ready=true;break;}usleep(100000); }
    pvCheck($ready,'preview server not listening');$base='http://127.0.0.1:'.$port.'/';
    $fields=['csrf'=>$token,'content_id'=>$native,'version_no'=>'1','title'=>'Changed <title>','summary'=>'Preview','body'=>'Native current input','body_format'=>'plain'];
    [, $header]=pvRequest($base,$fields,false);pvCheck(str_contains($header,'303')&&stripos($header,'X-CMS-Preview:')===false,'guest preview marker');
    [, $header]=pvRequest($base,array_replace($fields,['csrf'=>'invalid']));pvCheck(str_contains($header,'403')&&stripos($header,'X-CMS-Preview:')===false,'invalid CSRF preview marker');
    [, $header]=pvRequest($base,null);pvCheck(str_contains($header,'405')&&stripos($header,'X-CMS-Preview:')===false,'GET preview marker');
    [$body,$header]=pvRequest($base,$fields);
    pvCheck(str_contains($header,'200')&&stripos($header,'X-CMS-Preview: unsaved-v1')!==false
        &&stripos($header,'Content-Type: text/html')!==false&&str_contains($body,'Native current input')
        &&str_contains($body,'Changed &lt;title&gt;'),'native preview protocol');
    $pinned=array_replace($fields,['content_id'=>$legacy,'body'=>json_encode(['s0001'=>'Legacy current input'],JSON_THROW_ON_ERROR)]);
    [$body,$header]=pvRequest($base,$pinned);
    pvCheck(str_contains($header,'200')&&stripos($header,'X-CMS-Preview: unsaved-v1')!==false
        &&stripos($header,'Content-Type: text/html')!==false&&str_contains($body,'Legacy current input')
        &&str_contains($body,'Geschützte Vorschau')&&!str_contains($body,'Ungespeicherte Vorschau:'),'pinned preview protocol');
    [, $header]=pvRequest($base,array_replace($pinned,['body'=>'Invalid pinned JSON']));
    pvCheck(str_contains($header,'400')&&stripos($header,'X-CMS-Preview:')===false,'invalid pinned preview marker');
    [, $header]=pvRequest($base,array_replace($fields,['release_check'=>'1']));
    pvCheck(str_contains($header,'200')&&stripos($header,'X-CMS-Preview:')===false,'release check is not preview HTML');
    pvCheck($db->query('SELECT * FROM content_versions ORDER BY version_id')->fetchAll(PDO::FETCH_ASSOC)===$before,'preview changed stored versions');
    echo "Unsaved preview protocol: native and pinned HTTP, authenticated marker, denied guests, invalid input and no storage changes passed.\n";
}finally{
    $db=null;
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    putenv($oldRoot===false?'CMS_INSTANCE_ROOT':'CMS_INSTANCE_ROOT='.$oldRoot);putenv($oldPassword===false?'CMS_BOOTSTRAP_PASSWORD':'CMS_BOOTSTRAP_PASSWORD='.$oldPassword);
    if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()&&!$entry->isLink()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);}
}
