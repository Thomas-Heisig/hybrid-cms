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
function previewRequest(string $url, string $session = '', string $method = 'GET'): array {
    $body = file_get_contents($url, false, stream_context_create(['http' => [
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'method' => $method,
        'header' => $session === '' ? '' : 'Cookie: PHPSESSID=' . $session,
    ]]));
    return [(string) $body, implode("\n", $http_response_header ?? [])];
}
try {
    foreach (['/content-data/site-config', '/private/state', '/sessions'] as $directory) {
        previewExpect(mkdir($root . $directory, 0700, true), 'Test directory could not be created.');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'preview-test', 'site_key' => 'preview-test',
        'site_name' => 'Theme Compatibility Fixture', 'language' => 'de',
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
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-S', '127.0.0.1:' . $port,
        '-t', $project . '/public'], [0 => ['pipe','r'], 1 => ['file',$root . '/stdout.log','a'],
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
    echo "Redirect admin categories, status counts, pagination, literal search, auth, target selection and retained edit state OK.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}