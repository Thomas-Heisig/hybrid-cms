<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-theme-compatibility-' . bin2hex(random_bytes(8));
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
    $legacy = ['accent'=>'#286348','background'=>'#eee9dc','font'=>'serif','reader_size_default'=>'125'];
    $atlas = ['cover_art'=>'original','topics_workshop'=>'on','topics_workshop_title'=>'Fixture workshop','topics_workshop_intro'=>'Fixture intro'];
    file_put_contents($root.'/content-data/site-config/theme-selection.json',json_encode([
        'schema_version'=>1,'site_id'=>'preview-test','theme_id'=>'nordlicht','previous_theme_id'=>'klar'
    ],JSON_THROW_ON_ERROR));
    file_put_contents($root.'/content-data/site-config/theme-settings.json',json_encode([
        'schema_version'=>1,'site_id'=>'preview-test','themes'=>['nordlicht'=>$legacy,'klar'=>['accent'=>'#112233'],'heimatatlas'=>$atlas]
    ],JSON_THROW_ON_ERROR));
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
    $valid = "h1 { color: #355577; font-size: 32px; }\n.atlas-card { border-color: #123; border-style: solid; border-width: 1px; border-radius: 8px; padding: 1rem; }";
    previewExpect(splitThemeCustomCssValid($valid), 'Valid restricted CSS rejected.');
    $compiled=splitThemeCustomCss('klar',$valid);
    previewExpect(str_contains($compiled,'body.split-public.starter.design-klar .starter-main h1{color:#355577;font-size:2rem;}')
        && str_contains($compiled,'body.split-public.starter.design-klar .starter-main .atlas-card{')
        && splitThemeCustomCss('klar','')==='', 'Canonical theme scoping/default failed.');
    $invalid=[
        'h1 { color: url(https://evil.example/x); }','@import "https://evil.example/x";',
        'h1 { color:#123!important; }','h1 { color: var(--secret); }','h1, body { color:#123; }',
        'body { color:#123; }','form input { color:#123; }','a[href] { color:#123; }',
        '.admin { color:#123; }','h1:hover { color:#123; }','h1 { display:none; }',
        '.public-card { position:fixed; }','.public-card { opacity:0; }','h1 { visibility:hidden; }',
        'h1 { font-size:0px; }','h1 { font-size:99rem; }','h1 { line-height:0; }',
        '.atlas-card { padding:-1rem; }','.atlas-card { padding:999px; }',
        '.atlas-card { background-image: url(x); }','h1 { color:#123; color:#456; }',
        'h1 { color:#123; } h1 { color:#456; }','h1 { color:#123; } trailing',
        "h1 { color:#123; }\n</style><script>1</script>","h1 { col\\6fr:#123; }",'h1 { color:#123; /* ignored */ }',
        'h1 { color:#123; }'.str_repeat(' ',2048),"h1 { color:#123; }\x00",'h1 { color:#123; } ä',
    ];
    foreach($invalid as $bad) previewExpect(!splitThemeCustomCssValid($bad)&&splitThemeCustomCss('klar',$bad)==='', 'Unsafe CSS accepted: '.substr($bad,0,90));
    [$guest,$headers]=previewRequest($base.'admin-theme.php?configure=klar');
    previewExpect(str_contains($headers,' 303 ')||str_contains($headers,' 302 '),'Unauthenticated CSS editor exposed.');
    [$html,$headers]=previewRequest($base.'admin-theme.php?configure=klar','previewtestadmin');
    previewExpect(str_contains($headers,' 200 ')&&str_contains($html,'name="values[custom_css]"')&&str_contains($html,'value="settings-preview"')&&str_contains($html,'Erlaubte Selektoren'),'Editor or preview action missing.');
    function submitCss(string $base,string $value,bool $enabled,bool $preview=true,?string $revisionOverride=null):array{
        [$form,$headers]=previewRequest($base.'admin-theme.php?configure=klar','previewtestadmin');
        previewExpect(preg_match('/name="csrf" value="([^"]+)"/',$form,$token)===1&&preg_match('/name="revision" value="([^"]+)"/',$form,$revision)===1,'Missing CSRF/revision.');
        $fields=['csrf'=>$token[1],'revision'=>$revisionOverride??$revision[1],'theme_id'=>'klar','action'=>$preview?'settings-preview':'settings','values'=>['custom_css'=>$value],'custom'=>$enabled?['custom_css'=>'1']:[]];
        $body=file_get_contents($base.'admin-theme.php',false,stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'method'=>'POST','header'=>"Cookie: PHPSESSID=previewtestadmin\r\nContent-Type: application/x-www-form-urlencoded",'content'=>http_build_query($fields)]]));
        return[(string)$body,implode("\n",$http_response_header??[])];
    }
    $oldRevision=splitThemeSettingsRevision(splitThemeSettings());
    [, $headers]=submitCss($base,$valid,true);
    previewExpect(str_contains($headers,' 303 ')&&str_contains($headers,'live_preview=klar')&&splitThemeSettings()['klar']['custom_css']===$valid&&splitThemeSelection()==='nordlicht','Save/preview activated another theme or lost override.');
    [$live,$headers]=previewRequest($base.'admin-theme.php?live_preview=klar','previewtestadmin');
    previewExpect(preg_match('/<iframe[^>]+src="([^"]+)"/',$live,$frame)===1,'Signed preview missing.');
    [$actual,$headers]=previewRequest($base.html_entity_decode($frame[1],ENT_QUOTES,'UTF-8'),'previewtestadmin');
    previewExpect(str_contains($actual,'design-klar')&&preg_match('/href="(theme\.php\?[^"]+)"/',$actual,$style)===1,'Signed preview CSS missing.');
    [$css,$headers]=previewRequest($base.html_entity_decode($style[1],ENT_QUOTES,'UTF-8'),'previewtestadmin');
    previewExpect(str_contains($css,$compiled)&&str_contains($headers,'text/css'),'Compiled override not present in actual preview.');
    [$css,$headers]=previewRequest($base.'theme.php');
    previewExpect(!str_contains($css,$compiled)&&str_contains($css,'design-nordlicht'),'Inactive CSS leaked to active alias.');
    [$bad,$headers]=submitCss($base,'h1 { color: url(x); }',true);
    previewExpect(str_contains($headers,' 400 ')&&str_contains($bad,'h1 { color: url(x); }')&&splitThemeSettings()['klar']['custom_css']===$valid,'Rejected CSS lost saved state or failed input.');
    [, $headers]=submitCss($base,'h1 { color: #654321; }',true,false,$oldRevision);
    previewExpect(str_contains($headers,' 400 ')&&splitThemeSettings()['klar']['custom_css']===$valid,'Stale revision accepted.');
    $process=proc_open(['node',$project.'/tests/fixtures/theme-custom-css.cjs',$base,'previewtestadmin',$root],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    previewExpect(is_resource($process),'Browser fixture could not start.');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);echo $out;if($err!=='')fwrite(STDERR,$err);previewExpect(proc_close($process)===0,'Computed CSS preview failed.');
    [, $headers]=submitCss($base,$valid,false,false);
    previewExpect(str_contains($headers,' 303 ')&&!isset(splitThemeSettings()['klar']['custom_css'])&&splitThemeSettings()['klar']['accent']==='#112233'&&splitThemeSelection()==='nordlicht','Reset changed other options or active theme.');
    echo "Restricted CSS grammar, injection protections, authenticated preview, stale revision, reset and persisted theme isolation OK.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}