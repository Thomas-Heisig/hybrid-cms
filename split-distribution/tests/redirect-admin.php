<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-redirect-admin-' . bin2hex(random_bytes(8));
$server = null;
$oldRoot = getenv('CMS_INSTANCE_ROOT');
$oldPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
function previewExpect(bool $ok, string $reason): void {
    if (!$ok) { throw new RuntimeException($reason); }
}
function previewRemove(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) { previewRemove($entry->getPathname()); }
        rmdir($path);
    } else { unlink($path); }
}
function previewRequest(string $url, string $session = '', string $method = 'GET', string $extraHeaders = ''): array {
    $body = file_get_contents($url, false, stream_context_create(['http' => [
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'method' => $method,
        'header' => ($session === '' ? '' : 'Cookie: PHPSESSID=' . $session . "\r\n") . $extraHeaders,
    ]]));
    return [(string) $body, implode("\n", $http_response_header ?? [])];
}
try {
    foreach (['/content-data/site-config', '/private/state', '/sessions'] as $directory) {
        previewExpect(mkdir($root . $directory, 0700, true), 'Test directory could not be created.');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'preview-test', 'site_key' => 'preview-test',
        'site_name' => 'Theme Compatibility Fixture', 'language' => 'de', 'public_base_url' => 'https://canonical.test/subdir/',
    ], JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT=' . $root);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . bin2hex(random_bytes(24)));
    foreach ([['initialize-split-databases.php', $root], ['initialize-site.php'],
        ['bootstrap-admin.php', 'preview-admin', 'Preview Admin']] as $arguments) {
        $command = array_shift($arguments);
        $proc = proc_open([PHP_BINARY, $project . '/core/bin/' . $command, ...$arguments],
            [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        previewExpect(is_resource($proc), 'Could not initialize test.');
        fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        previewExpect(proc_close($proc) === 0, $output);
    }
    require_once $project . '/core/app/split-runtime.php';
    $cms = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $user = $cms->query("SELECT user_id,password_hash FROM cms_users WHERE login_name='preview-admin'")->fetch(PDO::FETCH_ASSOC);
    previewExpect(is_array($user), 'Admin fixture missing.');
    $cms = null;
    $db = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stamp = '2024-01-01T10:00:00Z';
    foreach (['published', 'draft'] as $i => $status) {
        $id = str_repeat((string) ($i + 1), 32);
        $slug = 'preview-' . $status;
        $db->prepare('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)')
            ->execute(['preview-test',$id,$stamp,$user['user_id']]);
        $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['preview-test',$id,$id,1,'post','default','Fixture ' . $status,$slug,'de','plain','"Actual published text"','{}',$status,1,$user['user_id'],$stamp]);
        if ($status === 'published') {
            $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')
                ->execute(['preview-test',$id,$id,$stamp,'/' . $slug]);
        }
    }
    $insert=$db->prepare('INSERT INTO content_redirects (site_id,redirect_id,legacy_namespace,legacy_source_id,old_path,new_path,source,created_at,target_content_id,resolution_status) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $publishedId=str_repeat('1',32);$draftId=str_repeat('2',32);
    for($i=0;$i<63;$i++){
        $id=substr(hash('sha256','redirect-'.$i),0,32);$kind=$i<55?'classic':($i<61?'tag':'unknown-category');
        $target=$i===61?$draftId:($i===62?null:$publishedId);$status=$target===null?'unresolved':'resolved';
        $insert->execute(['preview-test',$id,$kind,'source-'.$i,sprintf('/old-%03d',$i),'/imported-'.$i,'fixture',$stamp,$target,$status]);
    }
    $insert=null;
    require_once $project.'/core/app/split-redirect-admin.php';
    $filtered=splitRedirectAdminRows($db,'preview-test','all','all','',1,25,'Fixture published');
    previewExpect($filtered['total']===63&&$filtered['pages']===3&&count($filtered['rows'])===25&&$filtered['counts']===['public'=>61,'inactive'=>1,'unresolved'=>1,'other'=>0],'Incorrect counts/page size');
    previewExpect($filtered['kinds']===['classic'=>55,'tag'=>6,'unknown-category'=>2]&&isset($filtered['targets'][$publishedId]),'Missing actual category/target');
    $third=splitRedirectAdminRows($db,'preview-test','all','all','',999,25);
    previewExpect($third['page']===3&&count($third['rows'])===13,'Out-of-range page not safely bounded');
    $cat=splitRedirectAdminRows($db,'preview-test','tag','public','',1,50);
    previewExpect($cat['total']===6&&count($cat['rows'])===6,'Category/status filter wrong');
    $literal=splitRedirectAdminRows($db,'preview-test','all','all','%',1,25);
    previewExpect($literal['total']===0,'Literal LIKE search treated wildcard as arbitrary text');
    $literal=splitRedirectAdminRows($db,'preview-test','all','all','_',1,25);
    previewExpect($literal['total']===0,'Literal underscore treated as wildcard');
    $target=splitRedirectAdminRows($db,'preview-test','all','all','Fixture published',1,25);
    previewExpect($target['total']===61,'Target title not searchable');
    $foreign=splitRedirectAdminRows($db,'foreign-site','all','all','',1,25);
    previewExpect($foreign['total']===0&&$foreign['targets']===[],'Cross-site data leaked');
    $db = null;
    session_save_path($root . '/sessions');
    ini_set('session.use_strict_mode', '0');
    session_id('previewtestadmin');
    session_start();
    $_SESSION = ['split_admin_user_id' => $user['user_id'],
        'split_password_version' => hash('sha256', $user['password_hash']), 'split_last_activity' => time()];
    session_write_close();
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    previewExpect(is_resource($socket), 'No test port.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    // Mirror the production .htaccess fallback in the PHP development server.
    $router = $root . '/test-router.php';
    file_put_contents($router, '<?php $base=' . var_export($project . '/public', true) . '; $path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); if($path!=="/" && is_file($base.$path))return false; $_SERVER["SCRIPT_NAME"]="/index.php"; require $base."/index.php";');
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-S', '127.0.0.1:' . $port,
        '-t', $project . '/public', $router], [0 => ['pipe','r'], 1 => ['file',$root . '/stdout.log','a'],
        2 => ['file',$root . '/stderr.log','a']], $pipes);
    previewExpect(is_resource($server), 'Could not start test server.');
    fclose($pipes[0]);
    $base = 'http://127.0.0.1:' . $port . '/';
    for ($i = 0; $i < 50; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, .1);
        if (is_resource($probe)) { fclose($probe); break; }
        usleep(100000);
    }
    [$guest,$headers]=previewRequest($base.'admin-redirects.php');
    previewExpect(str_contains($headers,' 303 ')||str_contains($headers,' 302 '),'Unauthenticated admin listing exposed');
    [$html,$headers]=previewRequest($base.'admin-redirects.php?art=classic&status=public&seite=2&anzahl=25','previewtestadmin');
    previewExpect(str_contains($headers,' 200 ')&&substr_count($html,'data-redirect-id=')===25&&str_contains($html,'55 Treffer')&&str_contains($html,'admin-redirects.css'),'Filtered HTTP list not rendering');
    [$html,$headers]=previewRequest($base.'admin-redirects.php?art=tag&status=inactive','previewtestadmin');
    previewExpect(str_contains($headers,' 200 ')&&str_contains($html,'Keine Adressen gefunden')&&!str_contains($html,'data-redirect-id='),'Empty state not rendering correctly');
    [$html,$headers]=previewRequest($base.'admin-redirects.php?art=unknown-category&status=unresolved','previewtestadmin');
    previewExpect(str_contains($headers,' 200 ')&&substr_count($html,'data-redirect-id=')===1&&preg_match('/name="csrf" value="([^"]+)"/',$html,$token)===1,'Missing open redirect form or CSRF token');
    $editId=substr(hash('sha256','redirect-62'),0,32);
    $fields=['csrf'=>$token[1],'redirect_id'=>$editId,'target_id'=>$publishedId,'expected_status'=>'unresolved','expected_target'=>'','art'=>'unknown-category','status'=>'unresolved','seite'=>1,'anzahl'=>25,'suche'=>'old-062','zielsuche'=>'Fixture'];
    $submit=static function(array $fields)use($base):array {
      $body=file_get_contents($base.'admin-redirects.php',false,stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'method'=>'POST','header'=>"Cookie: PHPSESSID=previewtestadmin\r\nContent-Type: application/x-www-form-urlencoded",'content'=>http_build_query($fields)]]));return[(string)$body,implode("\n",$http_response_header??[])];
    };
    [, $headers]=$submit($fields);
    previewExpect(str_contains($headers,' 303 ')&&str_contains($headers,'art=unknown-category')&&str_contains($headers,'suche=old-062')&&str_contains($headers,'zielsuche=Fixture'),'Save failed or filter context lost');
    $db=new PDO('sqlite:'.$root.'/private/state/content.sqlite');
    previewExpect((int)$db->query('SELECT COUNT(*) FROM content_redirects')->fetchColumn()===63&&$db->query("SELECT target_content_id FROM content_redirects WHERE redirect_id='$editId'")->fetchColumn()===$publishedId,'Mapping save deleted history or failed');
    [$body,$headers]=$submit($fields);
    previewExpect(str_contains($headers,' 400 '),'Stale optimistic edit was accepted');
    $db=null;
    require_once $project . '/core/app/split-redirects.php';
    require_once $project . '/core/app/split-link-audit.php';
    $db = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $unlistedId = str_repeat('3', 32); $homeId = str_repeat('4', 32);
    foreach ([[$unlistedId, 'hidden', '{"public_unlisted":true}', '"Hidden text"'], [$homeId, 'home-pinned', '{}', json_encode(json_encode(['s0001'=>'Pinned home body'], JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR)]] as [$id, $slug, $metadata, $body]) {
        $db->prepare('INSERT INTO content_items(site_id,content_id,created_at,created_by) VALUES (?,?,?,?)')->execute(['preview-test',$id,$stamp,$user['user_id']]);
        $db->prepare('INSERT INTO content_versions(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['preview-test',$id,$id,1,'page','default',$slug,$slug,'de','plain',$body,$metadata,'published',1,$user['user_id'],$stamp]);
        $db->prepare('INSERT INTO content_publications(site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')->execute(['preview-test',$id,$id,$stamp,'/'.$slug]);
    }
    $aliasRecord = static function (string $old, ?string $target, string $site='preview-test') use ($db,$stamp): void {
        $id=substr(hash('sha256','alias-fixture-'.$old.$site),0,32);
        $db->prepare('INSERT INTO content_redirects(site_id,redirect_id,legacy_namespace,legacy_source_id,old_path,new_path,source,created_at,target_content_id,resolution_status) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$site,$id,'legacy-query',$id,$old,'https://untrusted.invalid/ignored','fixture',$stamp,$target,$target===null?'unresolved':'resolved']);
    };
    foreach(['/index.php?id=123','/index.php?view=themen&thema=handwerk','/bibliothek.php?kapitel=materialkunde','/?p=42','/?page_id=43'] as $old) $aliasRecord($old,$publishedId);
    $aliasRecord('/index.php?id=124',$draftId); $aliasRecord('/index.php?id=125',$unlistedId);
    $aliasRecord('/index.php?id=126',null); $aliasRecord('/index.php?id=127',$publishedId,'foreign-site');
    $aliasRecord('//evil.invalid/index.php?id=128',$publishedId);
    $aliasRecord('/index.php?view=themen&thema=ambiguous',$publishedId);
    $aliasRecord('/index.php?thema=ambiguous&view=themen',$draftId);
    foreach (['/index.php?thema=handwerk&view=themen','/index.php?id=123&unknown=1'] as $candidate) {
        $aliasRecord($candidate,null);
        $candidateId=substr(hash('sha256','alias-fixture-'.$candidate.'preview-test'),0,32);
        try {
            splitSetRedirectTarget($candidateId,$publishedId,'unresolved',null,$user['user_id']);
            throw new RuntimeException('Invalid or conflicting query alias was enabled in redirect admin.');
        } catch (InvalidArgumentException) {}
        $saved=$db->prepare('SELECT resolution_status,target_content_id FROM content_redirects WHERE site_id=? AND redirect_id=?');
        $saved->execute(['preview-test',$candidateId]);$record=$saved->fetch(PDO::FETCH_ASSOC);
        previewExpect($record['resolution_status']==='unresolved' && $record['target_content_id']===null,'Rejected alias edit changed existing record.');
    }
    // Native canonical routes are not eligible even with an erroneous imported identical path.
    $aliasRecord('/index.php?seite=preview-published',$draftId);
    previewExpect(splitRedirectSource('/index.php?view=themen&thema=handwerk') === splitRedirectSource('/index.php?thema=handwerk&view=themen'), 'Unique parameter order must normalize to the same identity.');
    foreach (['/index.php?id=123&id=123','/index.php?id[]=123','/index.php?seite=preview-published','/index.php?ansicht=alle','/index.php?id=123&sprache=de','/index.php?%69d=123','//evil.invalid/index.php?id=123','https://evil.invalid/index.php?id=123','/index.php?view=suche&suche=Text'] as $invalid) {
        previewExpect(splitRedirectQueryAliasSource($invalid)===null, 'Invalid or native query accepted as alias: '.$invalid);
    }
    foreach (['index.php?id=123','index.php?view=themen&thema=handwerk','index.php?thema=handwerk&view=themen','bibliothek.php?kapitel=materialkunde','?p=42','?page_id=43'] as $old) {
        [, $headers]=previewRequest($base.$old, '', 'GET', "Host: attacker.invalid\r\nX-Forwarded-Host: evil.invalid\r\n");
        previewExpect(str_contains($headers,' 302 ') && str_contains($headers,'Location: https://canonical.test/subdir/index.php?seite=preview-published') && str_contains($headers,'Cache-Control: no-store') && !str_contains($headers,'untrusted.invalid'),'Query alias/canonical target failed: '.$old);
    }
    [, $headers]=previewRequest($base.'index.php?id=123','','HEAD');
    previewExpect(str_contains($headers,' 302 '),'HEAD alias failed');
    foreach (['index.php?id=124','index.php?id=125','index.php?id=126','index.php?id=127','index.php?id=128','index.php?id=123&unknown=1','index.php?id=123&id=123','index.php?id[]=123','index.php?thema=ambiguous&view=themen','index.php?%69d=123'] as $old) {
        [$body,$headers]=previewRequest($base.$old);
        previewExpect(!str_contains($headers,'Location:') && !str_contains($body,'Hidden text') && !str_contains($body,'Fixture draft'), 'Private, unknown or ambiguous alias resolved: '.$old);
    }
    [, $headers]=previewRequest($base.'index.php?id=123','','POST');
    previewExpect(!str_contains($headers,'Location:'),'POST request must not be redirected by legacy query alias.');
    [$body,$headers]=previewRequest($base.'index.php?seite=preview-published');
    previewExpect(str_contains($headers,' 200 ') && str_contains($body,'Actual published text'),'Native published route was shadowed.');
    [$body,$headers]=previewRequest($base.'index.php?ansicht=beitraege');
    previewExpect(str_contains($headers,' 200 ') && str_contains($body,'Fixture published'),'Native overview was shadowed.');
    // Gandrikesarde-like theme remains native; its existing old paths are unchanged.
    file_put_contents($root.'/content-data/site-config/theme-selection.json',json_encode(['schema_version'=>3,'site_id'=>'preview-test','theme_id'=>'heimatatlas']));
    [$body,$headers]=previewRequest($base.'index.php?seite=preview-published');
    previewExpect(str_contains($headers,' 200 ') && str_contains($body,'design-heimatatlas'),'Native heritage theme was shadowed.');
    // Pinned legacy home (as on an existing migration) still renders normally; only exact
    // registered query alias takes precedence, whereas unknown queries retain old fallback.
    unlink($root.'/content-data/site-config/theme-selection.json');
    if (!is_dir($root.'/private/config')) mkdir($root.'/private/config',0700,true);
    if (!is_dir($root.'/content-data/site-resources/templates')) mkdir($root.'/content-data/site-resources/templates',0700,true);
    $template='<!doctype html><html><head><title>{{HCMS_TITLE}}</title></head><body><main><p>{{HCMS_s0001}}</p></main></body></html>';
    file_put_contents($root.'/content-data/site-resources/templates/home.html',$template);
    file_put_contents($root.'/private/config/trusted-presentation.json',json_encode(['schema'=>1,'site_id'=>'preview-test','pages'=>['index.html'=>['file'=>'templates/home.html','sha256'=>hash('sha256',$template),'content_id'=>$homeId,'slots'=>['s0001'=>'text']]],'assets'=>[]]));
    [$body,$headers]=previewRequest($base.'index.php');
    previewExpect(str_contains($headers,' 200 ') && str_contains($body,'Pinned home body'),'Pinned compatibility home changed.');
    [$body,$headers]=previewRequest($base.'index.php?id=129');
    previewExpect(str_contains($headers,' 200 ') && str_contains($body,'Pinned home body'),'Unregistered query shadowed pinned home.');
    [, $headers]=previewRequest($base.'index.php?id=123');
    previewExpect(str_contains($headers,' 302 ')&&str_contains($headers,'Location: https://canonical.test/subdir/index.php?seite=preview-published'),'Exact alias did not take priority over compatibility homepage.');
    // Site-owned opt-in generic legacy views never override explicit content aliases.
    [, $headers]=previewRequest($base.'index.php?view=suche');
    previewExpect(!str_contains($headers,'Location:'),'Legacy overview aliases enabled without opt-in.');
    $viewRegistry=$root.'/private/config/legacy-view-routes.json';
    $viewData=['schema_version'=>1,'site_id'=>'preview-test','views'=>['themen','beitraege','seiten','galerie','suche']];
    file_put_contents($viewRegistry,json_encode($viewData,JSON_THROW_ON_ERROR)); chmod($viewRegistry,0600);
    $expectedViews=['themen'=>'index.php?ansicht=themen','beitraege'=>'index.php?ansicht=beitraege','seiten'=>'index.php?ansicht=alle','galerie'=>'bilderbibliothek.php','suche'=>'suche.php'];
    foreach($expectedViews as $old=>$new){
        [, $headers]=previewRequest($base.'index.php?view='.$old,'','GET',"Host: attacker.invalid\r\n");
        previewExpect(str_contains($headers,' 302 ') && str_contains($headers,'Location: https://canonical.test/subdir/'.$new)
            && str_contains($headers,'Cache-Control: no-store'),'Registered legacy overview failed: '.$old);
    }
    foreach(['suche','galerie'] as $old){
        [, $headers]=previewRequest($base.'index.php?suche=Gr%C3%BCn+%26+Stein&view='.$old);
        previewExpect(str_contains($headers,'Location: https://canonical.test/subdir/'.$expectedViews[$old].'?q=Gr%C3%BCn%20%26%20Stein'),'Legacy search query encoding failed.');
    }
    foreach(['view=themen&suche=a','view=suche&suche=%00','view=suche&suche=%ZZ','view=suche&suche=%FF',
        'view=suche&suche='.str_repeat('a',129),'view=suche&view=suche','view=suche&suche=x&suche=y',
        'view=suche&q=private','view=suche&seite=hidden','view[]=suche','view=unregistered',
        'view=themen&thema=missing'] as $query){
        [, $headers]=previewRequest($base.'index.php?'.$query);
        previewExpect(!str_contains($headers,'Location:'),'Invalid legacy overview input redirected: '.$query);
    }
    [, $headers]=previewRequest($base.'index.php?view=suche','','POST');
    previewExpect(!str_contains($headers,'Location:'),'Legacy overview POST redirected.');
    $aliasRecord('/index.php?view=themen',$publishedId);
    [, $headers]=previewRequest($base.'index.php?view=themen');
    previewExpect(str_contains($headers,'Location: https://canonical.test/subdir/index.php?seite=preview-published'),'Explicit published alias lost precedence.');
    $aliasRecord('/index.php?view=seiten',$draftId);
    $aliasRecord('/index.php?view=galerie',$unlistedId);
    $aliasRecord('/index.php?view=beitraege',null);
    foreach(['seiten','galerie','beitraege'] as $old){
        [, $headers]=previewRequest($base.'index.php?view='.$old);
        previewExpect(!str_contains($headers,'Location:'),'Private/unresolved explicit alias fell through to overview.');
    }
    foreach([['site_id'=>'foreign-site'],['views'=>['suche','suche']],['views'=>['suche','admin']],['views'=>['suche','https://evil.invalid']]] as $change){
        file_put_contents($viewRegistry,json_encode(array_replace($viewData,$change),JSON_THROW_ON_ERROR));
        [, $headers]=previewRequest($base.'index.php?view=suche');
        previewExpect(!str_contains($headers,'Location:'),'Invalid/foreign view registry enabled.');
    }
    file_put_contents($viewRegistry,json_encode($viewData,JSON_THROW_ON_ERROR));
    if(PHP_OS_FAMILY!=='Windows'){chmod($viewRegistry,0644);[, $headers]=previewRequest($base.'index.php?view=suche');previewExpect(!str_contains($headers,'Location:'),'Unprotected view registry accepted.');chmod($viewRegistry,0600);}
    $report = splitAuditPublicLinks();
    previewExpect($report['complete'] && $report['broken'] > 0, 'Invalid stored aliases must be reported, not crash link audit.');
    $db = null;
    echo "Redirect admin: categories, pagination, literal search, authentication and retained edit state; exact local query aliases, native/pinned routes, canonical host, conflict and private-content prevention passed.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}