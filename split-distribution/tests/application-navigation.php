<?php
declare(strict_types=1);

// A fresh materialized runtime (program identity included), never a real site's app or account data.
$project=dirname(__DIR__);$root=sys_get_temp_dir().'/cms-app-navigation-'.bin2hex(random_bytes(6));
$config=$root.'/content-data/site-config';$private=$root.'/private/config';$state=$root.'/private/state';$sessions=$root.'/sessions';
$oldRoot=getenv('CMS_INSTANCE_ROOT');$oldPassword=getenv('CMS_BOOTSTRAP_PASSWORD');$server=null;
function appExpect(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
function appJson(string $path,array $value,bool $private=false):void{file_put_contents($path,json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));if($private)chmod($path,0600);}
function appCopy(string $source,string $target):void{
    mkdir($target,0700,true);foreach(new FilesystemIterator($source) as $entry){appExpect(!$entry->isLink(),'Fixture symlink');$path=$target.'/'.$entry->getFilename();if($entry->isDir())appCopy($entry->getPathname(),$path);else copy($entry->getPathname(),$path);}
}
function appHttp(string $base,string $route,string $session=''):array{
    $body=file_get_contents($base.$route,false,stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>15,'header'=>$session===''?'':'Cookie: PHPSESSID='.$session]]));
    return [(string)$body,implode("\n",$http_response_header??[])];
}
function appPage(string $base,string $route,string $session=''):string{[$body,$headers]=appHttp($base,$route,$session);appExpect(str_contains($headers,' 200 '),'HTTP route failed: '.$route.' '.$headers);return $body;}
try{
    foreach([$config,$private,$state,$sessions] as $dir)appExpect(mkdir($dir,0700,true),'Fixture directory.');
    appCopy($project.'/core',$root.'/core');appCopy($project.'/public',$root.'/public');
    foreach(['release-manifest.json','split-program-manifest.json'] as $name)appExpect(copy($project.'/'.$name,$root.'/'.$name),'Required program pin missing.');
    appJson($config.'/site.json',['schema_version'=>1,'site_id'=>'app-fixture','site_key'=>'app-fixture','site_name'=>'Application Fixture','language'=>'de','public_base_url'=>'https://fixture.example/']);
    putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
    foreach([['initialize-split-databases.php',$root],['initialize-site.php'],['bootstrap-admin.php','app-admin','Fixture Admin']] as $arguments){$script=array_shift($arguments);$proc=proc_open([PHP_BINARY,$root.'/core/bin/'.$script,...$arguments],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);appExpect(is_resource($proc),'Init unable.');fclose($pipes[0]);$output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);appExpect(proc_close($proc)===0,$output);}
    require_once $root.'/core/app/split-runtime.php';require_once $root.'/core/app/split-application-navigation.php';require_once $root.'/core/app/split-website-elements.php';require_once $root.'/core/app/split-contact.php';require_once $root.'/core/app/split-workshop-inbox.php';require_once $root.'/core/app/split-public-html-cache.php';
    appExpect(splitCmsVersionIdentity()!==null,'Exact managed program identity required.');
    $owner=splitCmsDatabase()->query("SELECT user_id,password_hash FROM cms_users WHERE login_name='app-admin'")->fetch(PDO::FETCH_ASSOC);
    $wrapper='<?php require_once dirname(__DIR__)."/core/app/split-runtime.php"; $site=splitSiteInstance();splitHtmlStart($site,"Fixture Application");echo "<h1>Fixture Application</h1>";splitHtmlEnd();';
    foreach(['fixture-library','fixture-tools','fixture-private'] as $name)file_put_contents($root.'/public/'.$name.'.php',$wrapper);
    $projectRows=[];$catalog=[];$stamp='2024-01-01T10:00:00Z';
    foreach([['demo','public','verified',true],['private-app','separate-auth','verified',true],['unlisted','public','verified',false],['pending','public','pending',true]] as [$id,$access,$status,$listed]){
        mkdir($root.'/public/projekte/'.$id,0700,true);
        $body=$access==='separate-auth'?'<?php http_response_code(401);echo "Separate application login";':'<?php echo "Public fixture project";';
        file_put_contents($root.'/public/projekte/'.$id.'/index.php',$body);$sha=hash('sha256',$body);
        $projectRows[]=['id'=>$id,'source_type'=>'local-package','package_kind'=>'directory','package_id'=>$id,'approved_sha256'=>$sha,'deployed_sha256'=>$status==='verified'?$sha:null,'launch_url'=>'/projekte/'.$id.'/','access'=>$access,'status'=>$status,'verified_at'=>$status==='verified'?$stamp:null];
        $catalog[$id]=['title'=>'Project '.$id,'summary'=>'Fixture','category'=>'Demo','listed'=>$listed];
    }
    $projectRows[]=['id'=>'external','source_type'=>'external','approved_host'=>'external.example','launch_url'=>'https://external.example/project/','access'=>'public','status'=>'verified','verified_at'=>$stamp];$catalog['external']=['title'=>'External','summary'=>'Fixture','category'=>'Demo','listed'=>true];
    appJson($private.'/project-deployments.json',['schema_version'=>1,'site_id'=>'app-fixture','projects'=>$projectRows],true);
    appJson($state.'/project-catalog.json',['schema_version'=>1,'site_id'=>'app-fixture','entries'=>$catalog],true);
    $adapter=static fn(string $id,string $label,string $route,bool $public=true,array $labels=[]):array=>['key'=>$id,'label'=>$label,'labels'=>$labels,'kind'=>'adapter','public'=>$public,'route'=>$route,'sha256'=>hash_file('sha256',$root.'/public'.$route)];
    $entries=[$adapter('library','Fachbibliothek','/fixture-library.php',true,['en'=>'Library']),$adapter('tools','Werkzeuge','/fixture-tools.php'),$adapter('hidden-adapter','Private adapter','/fixture-private.php',false),$adapter('managed','Managed core','/contact.php')];
    foreach(['demo','private-app','unlisted','pending','external'] as $id)$entries[]=['key'=>$id,'label'=>'Project '.$id,'kind'=>'project','public'=>true,'project_id'=>$id];
    $registry=['schema_version'=>1,'site_id'=>'app-fixture','applications'=>$entries];$registryPath=$private.'/application-routes.json';appJson($registryPath,$registry,true);
    $targets=splitApplicationPublicTargets();appExpect(array_keys($targets)===['app:demo','app:library','app:tools'],'Incorrect public app target boundary.');
    appExpect($targets['app:library']['href']==='/fixture-library.php'&&$targets['app:demo']['href']==='/projekte/demo/','Wrong local app href.');
    $elements=splitWebsiteElementsDefaults();$elements['enabled']=true;$elements['navigation']=[['label'=>'Startseite','target'=>'route:home'],['label'=>'Fachbibliothek','target'=>'app:library'],['label'=>'My custom tool','target'=>'app:tools','parent'=>'app:library'],['label'=>'Public Demo','target'=>'app:demo']];$elements['footer_links']=[['label'=>'Fachbibliothek','target'=>'app:library']];
    splitSaveWebsiteElements($elements,splitWebsiteElementsRevision(splitWebsiteElements()),$owner['user_id']);
    foreach(['app:private-app','app:unlisted','app:pending','app:external','app:managed','app:missing','app:hidden-adapter','/fixture-library.php','https://foreign.example/','app:../library'] as $bad){$modified=$elements;$modified['navigation'][]=['label'=>'Forbidden app','target'=>$bad];try{splitSaveWebsiteElements($modified,splitWebsiteElementsRevision($elements),$owner['user_id']);throw new RuntimeException('Invalid app activated: '.$bad);}catch(InvalidArgumentException){}}
    $modified=$elements;$modified['home_cards'][]=['label'=>'App card','target'=>'app:library','media_id'=>''];try{splitWebsiteElementsValidate($modified);throw new RuntimeException('App cards must not duplicate content.');}catch(InvalidArgumentException){}
    appJson($config.'/localization.json',['schema_version'=>1,'site_id'=>'app-fixture','enabled_locales'=>['de','en'],'default_locale'=>'de','content_mode'=>'default','ui_mode'=>'content']);
    session_save_path($sessions);ini_set('session.use_strict_mode','0');session_id('appfixtureadmin');session_start();$_SESSION=['split_admin_user_id'=>$owner['user_id'],'split_password_version'=>hash('sha256',$owner['password_hash']),'split_last_activity'=>time()];session_write_close();
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);appExpect(is_resource($socket),'No port.');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$sessions,'-S','127.0.0.1:'.$port,'-t',$root.'/public'],[0=>['pipe','r'],1=>['file',$root.'/server.log','a'],2=>['file',$root.'/server.log','a']],$pipes);appExpect(is_resource($server),'No server.');fclose($pipes[0]);$base='http://127.0.0.1:'.$port.'/';for($i=0;$i<50;$i++){$probe=@fsockopen('127.0.0.1',$port);if(is_resource($probe)){fclose($probe);break;}usleep(100000);}
    foreach([null,'klar','heimatatlas'] as $theme){if($theme!==null)appJson($config.'/theme-selection.json',['schema_version'=>3,'site_id'=>'app-fixture','theme_id'=>$theme]);$body=appPage($base,'index.php');appExpect(str_contains($body,'href="/fixture-library.php"')&&str_contains($body,'href="/fixture-tools.php"')&&str_contains($body,'href="/projekte/demo/"')&&!str_contains($body,'/projekte/private-app/')&&!str_contains($body,'/fixture-private.php'),'Theme nav missing or leaked.');}
    $english=appPage($base,'index.php?sprache=en');appExpect(str_contains($english,'>Library</a>')&&str_contains($english,'>My custom tool</a>')&&!str_contains($english,'/fixture-library.php?sprache='),'App translations or fixed route changed.');
    $active=appPage($base,'fixture-library.php');appExpect(str_contains($active,'href="/fixture-library.php" aria-current="page"'),'Active app entry not marked.');
    appExpect(str_contains(appPage($base,'projekte/demo/'),'Public fixture project'),'Public app inaccessible.');[$body,$headers]=appHttp($base,'projekte/private-app/');appExpect(str_contains($headers,' 401 ')&&str_contains($body,'Separate application login'),'Separate app authentication bypassed.');
    $admin=appPage($base,'admin-website.php','appfixtureadmin');appExpect(str_contains($admin,'value="app:library" selected')&&str_contains($admin,'Anwendung · Fachbibliothek')&&!str_contains($admin,'value="app:private-app"')&&!str_contains($admin,'value="app:managed"'),'Admin selector not correctly scoped.');
    $themeAdmin=appPage($base,'admin-theme.php','appfixtureadmin');appExpect(preg_match('/href="(index\.php\?theme_preview=klar[^\"]+)"/',$themeAdmin,$match)===1,'Real theme preview missing.');
    $preview=appPage($base,html_entity_decode($match[1],ENT_QUOTES,'UTF-8'),'appfixtureadmin');appExpect(str_contains($preview,'href="/fixture-library.php"')&&!str_contains($preview,'/fixture-library.php?'),'Preview token leaked to app link.');
    // Actual public reading cache must not serve stale app links after revocation or wrapper tamper.
    $reading=splitCreateDraft('Reading fixture','fixture-reading','','Public reading body',$owner['user_id'],'page');splitPublishDraft($reading,$owner['user_id'],1);
    appJson($config.'/public-delivery.json',['schema_version'=>1,'site_id'=>'app-fixture','mode'=>'hybrid','html_cache'=>['enabled'=>true,'ttl_seconds'=>300]]);
    appPage($base,'index.php?seite=fixture-reading&sprache=de');[$cached,$cacheHeader]=appHttp($base,'index.php?seite=fixture-reading&sprache=de');
    appExpect(str_contains($cacheHeader,'X-Hybrid-HTML-Cache: HIT')&&str_contains($cached,'href="/fixture-library.php"'),'Verified application link not cached in actual reading page.');
    // Runtime registry/package revocation and file tampering invalidate cache dependency and omit only the unavailable links.
    $fingerprint=splitPublicHtmlCacheFingerprint('app-fixture');file_put_contents($root.'/public/fixture-library.php',$wrapper."\n// Changed fixture bytes");
    appExpect(!isset(splitApplicationPublicTargets()['app:library'])&&isset(splitApplicationPublicTargets()['app:tools'])&&$fingerprint!==splitPublicHtmlCacheFingerprint('app-fixture'),'Tampered wrapper did not invalidate target/cache.');
    $body=appPage($base,'index.php');appExpect(!str_contains($body,'href="/fixture-library.php"')&&str_contains($body,'href="/fixture-tools.php"'),'Tampered parent still linked or valid child lost.');
    [$cached,$cacheHeader]=appHttp($base,'index.php?seite=fixture-reading&sprache=de');appExpect(!str_contains($cached,'href="/fixture-library.php"')&&!str_contains($cacheHeader,'X-Hybrid-HTML-Cache: HIT'),'Actual cache served stale withdrawn app link.');
    file_put_contents($root.'/public/fixture-library.php',$wrapper);
    if(PHP_OS_FAMILY!=='Windows'&&function_exists('symlink')){rename($root.'/public/fixture-library.php',$root.'/public/fixture-library.backup');symlink($root.'/public/fixture-library.backup',$root.'/public/fixture-library.php');appExpect(!isset(splitApplicationPublicTargets()['app:library']),'Symlinked wrapper accepted.');unlink($root.'/public/fixture-library.php');rename($root.'/public/fixture-library.backup',$root.'/public/fixture-library.php');}
    $catalog['demo']['listed']=false;appJson($state.'/project-catalog.json',['schema_version'=>1,'site_id'=>'app-fixture','entries'=>$catalog],true);$body=appPage($base,'index.php');appExpect(!str_contains($body,'href="/projekte/demo/"'),'Unlisted app remained linked.');
    foreach([['site_id'=>'foreign-fixture'],['applications'=>[...$entries,['key'=>'bad','label'=>'Bad','kind'=>'adapter','public'=>true,'route'=>'/../admin.php','sha256'=>str_repeat('a',64)]]],['applications'=>[...$entries,['key'=>'bad','label'=>'Bad','kind'=>'adapter','public'=>true,'route'=>'/admin.php','sha256'=>hash_file('sha256',$root.'/public/admin.php')]]],['applications'=>[...$entries,$entries[0]]]] as $change){appJson($registryPath,array_replace($registry,$change),true);$body=appPage($base,'index.php');appExpect(!str_contains($body,'href="/fixture-library.php"')&&str_contains($body,'Startseite'),'Malformed/foreign/duplicate/sensitive registry was not fail closed.');}
    appJson($registryPath,$registry,true);if(PHP_OS_FAMILY!=='Windows'){chmod($registryPath,0644);appExpect(splitApplicationPublicTargets()===[],'Unprotected operator registry accepted.');chmod($registryPath,0600);}
    $stored=splitWebsiteElements();appExpect($stored===$elements,'Revocation/tamper changed stored navigation.');
    echo "Application navigation: native/Klar/Heimatatlas, real preview, localized custom labels, active route, verified app projects and admin selector; invalid/private/tampered entries suppressed, unchanged navigation/auth and cache invalidation passed.\n";
}finally{
    if(is_resource($server)){proc_terminate($server);proc_close($server);}putenv($oldRoot===false?'CMS_INSTANCE_ROOT':'CMS_INSTANCE_ROOT='.$oldRoot);putenv($oldPassword===false?'CMS_BOOTSTRAP_PASSWORD':'CMS_BOOTSTRAP_PASSWORD='.$oldPassword);
    if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()&&!$entry->isLink()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);}
}
