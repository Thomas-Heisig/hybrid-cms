<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-public-search-display-' . bin2hex(random_bytes(8));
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
    foreach (['/content-data/site-config', '/content-data/site-assets', '/private/state', '/sessions'] as $directory) {
        previewExpect(mkdir($root . $directory, 0700, true), 'Test directory could not be created.');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'preview-test', 'site_key' => 'preview-test',
        'site_name' => 'Public Search Fixture', 'language' => 'de',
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
            ->execute(['preview-test',$id,$id,1,'post','default',($status === 'published' ? 'Fixture A cover' : 'Fixture private'),$slug,'de','plain','"Actual published text"','{}',$status,1,$user['user_id'],$stamp]);
        if ($status === 'published') {
            $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')
                ->execute(['preview-test',$id,$id,$stamp,'/' . $slug]);
        }
    }
    $asset = $db->prepare('INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,title,alt_text,creator,license,rights_status,created_at,status,deleted) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $file = $db->prepare('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)');
    $usage = $db->prepare('INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)');
    $cover = str_repeat('c',32); $inline = str_repeat('b',32); $restricted = str_repeat('d',32);
    $coverFile = str_repeat('e',64);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0y0AAAAASUVORK5CYII=', true);
    foreach ([[$inline,str_repeat('f',64),'approved','inline'],[$cover,$coverFile,'approved','cover'],
        [$restricted,str_repeat('a',64),'restricted','cover']] as $i => [$mid,$fid,$rights,$role]) {
        $asset->execute(['preview-test',$mid,'media/'.$mid,'image','image/png','Search picture '.$i,'Picture '.$i,'Photo author','CC BY 4.0',$rights,$stamp,'active',0]);
        $file->execute(['preview-test',$fid,$mid,'original','media/'.$mid.'/image.png','image/png',strlen($png),hash('sha256',$png)]);
        $usage->execute(['preview-test',sprintf('%032x',$i+1000),$mid,str_repeat('1',32),str_repeat('1',32),null,$role,$i,$stamp]);
        mkdir($root.'/content-data/content/cms/native/media/'.$mid,0700,true);
        file_put_contents($root.'/content-data/content/cms/native/media/'.$mid.'/image.png',$png);
    }
    $asset=$file=$usage=null;
    for ($i=1;$i<=26;$i++) {
        $id=sprintf('%032x',$i+10000);$slug='fixture-page-'.$i;
        $db->prepare('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)')->execute(['preview-test',$id,$stamp,$user['user_id']]);
        $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(['preview-test',$id,$id,1,'post','default','Fixture B '.sprintf('%02d',$i),$slug,'de','structured',json_encode("## Heading\n\n**A short introduction** without a real photograph."),'{}','published',1,$user['user_id'],$stamp]);
        $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')->execute(['preview-test',$id,$id,$stamp,'/'.$slug]);
    }
    file_put_contents($root.'/content-data/site-assets/placeholder.png',$png);
    file_put_contents($root.'/content-data/site-config/theme-selection.json',json_encode([
        'schema_version'=>1,'site_id'=>'preview-test','theme_id'=>'heimatatlas'
    ],JSON_THROW_ON_ERROR));
    file_put_contents($root.'/content-data/site-config/theme-settings.json',json_encode([
        'schema_version'=>1,'site_id'=>'preview-test','themes'=>['heimatatlas'=>[
            'reader_controls'=>'off','reader_size_default'=>'125','reader_contrast_default'=>'high','placeholder_1'=>'siteasset:placeholder.png',
        ]]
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
    $search = $base . 'suche.php?q=Fixture&typ=post';
    [$html,$headers]=previewRequest($search);
    previewExpect(str_contains($headers,' 200 ') && str_contains($headers,'noindex, follow')
        && str_contains($html,'public-search-results--karten') && str_contains($html,'27 Treffer')
        && str_contains($html,'media.php?id='.$cover.'&amp;file='.$coverFile.'&amp;thumb=640')
        && str_contains($html,'<picture class="responsive-public-image">')
        && str_contains($html,'srcset="media.php?id='.$cover.'&amp;file='.$coverFile.'&amp;thumb=320"')
        && !str_contains($html,'media.php?id='.$inline) && !str_contains($html,'media.php?id='.$restricted)
        && !str_contains($html,'Fixture private') && str_contains($html,'theme-asset.php?name=placeholder.png')
        && str_contains($html,'A short introduction without a real photograph.')
        && str_contains($html,'Quelle →') && str_contains($html,'atlas-credit-divider'),
        'Card results, real approved cover, placeholder, intro or source credit are wrong.');
    previewExpect(str_contains($html,'ansicht=liste&amp;page=1') && str_contains($html,'ansicht=karten&amp;page=2')
        && str_contains($html,'q=Fixture&amp;typ=post'),'View and pagination did not preserve the search.');
    previewExpect(preg_match('/<header[^>]*>.*reader-preferences--header.*<\/header>/s',$html)===1
        && str_contains($html,'data-reader-size="125"') && str_contains($html,'data-reader-contrast="high"')
        && str_contains($html,'data-reader-visible="off"'),'Theme reader defaults and header visibility markup missing.');
    [$list,$headers]=previewRequest($search.'&ansicht=liste&page=2');
    previewExpect(str_contains($headers,' 200 ') && str_contains($list,'public-search-results--liste')
        && !str_contains($list,'public-search-placeholder') && !str_contains($list,'thumb=640')
        && str_contains($list,'ansicht=karten&amp;page=2') && str_contains($list,'ansicht=liste&amp;page=1'),
        'Compact listing, page/view retention or non-image list failed.');
    [, $headers]=previewRequest($search.'&ansicht=invalid');
    previewExpect(str_contains($headers,' 400 '),'Invalid presentation accepted.');
    [$admin,$headers]=previewRequest($base.'admin-theme.php?configure=heimatatlas','previewtestadmin');
    previewExpect(str_contains($headers,' 200 ') && str_contains($admin,'name="values[reader_controls]"')
        && str_contains($admin,'name="values[reader_size_default]"')
        && str_contains($admin,'<option value="125" selected>') && str_contains($admin,'name="values[reader_contrast_default]"'),
        'Reader settings unavailable or not selected in theme admin.');
    echo "Public search cards and list, approved cover and placeholder, preserved pagination and configurable reader header OK.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}