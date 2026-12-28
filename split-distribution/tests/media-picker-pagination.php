<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-media-picker-' . bin2hex(random_bytes(8));
$server = null;
$oldRoot = getenv('CMS_INSTANCE_ROOT');
$oldPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
function pickerExpect(bool $ok, string $reason): void { if (!$ok) { throw new RuntimeException($reason); } }
function pickerRemove(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) { pickerRemove($entry->getPathname()); }
        rmdir($path);
    } else { unlink($path); }
}
function pickerRequest(string $url, string $session = '', ?array $post = null): array {
    $headers = $session === '' ? '' : 'Cookie: PHPSESSID=' . $session;
    $options = ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'header' => $headers];
    if ($post !== null) {
        $options['method'] = 'POST';
        $options['content'] = http_build_query($post);
        $options['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
    }
    $body = file_get_contents($url, false, stream_context_create(['http' => $options]));
    return [(string) $body, implode("\n", $http_response_header ?? [])];
}
try {
    foreach (['/content-data/site-config', '/private/state', '/sessions'] as $directory) {
        pickerExpect(mkdir($root . $directory, 0700, true), 'Test directory could not be created.');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'picker-test', 'site_key' => 'picker-test',
        'site_name' => 'Picker Fixture', 'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT=' . $root);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . bin2hex(random_bytes(24)));
    foreach ([['initialize-split-databases.php', $root], ['initialize-site.php'],
        ['bootstrap-admin.php', 'picker-admin', 'Picker Admin']] as $arguments) {
        $command = array_shift($arguments);
        $proc = proc_open([PHP_BINARY, $project . '/core/bin/' . $command, ...$arguments],
            [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        pickerExpect(is_resource($proc), 'Could not initialize test.');
        fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        pickerExpect(proc_close($proc) === 0, $output);
    }
    require_once $project . '/core/app/split-runtime.php';
    require_once $project . '/core/app/split-media-picker.php';
    $cms = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $user = $cms->query("SELECT user_id,password_hash FROM cms_users WHERE login_name='picker-admin'")->fetch(PDO::FETCH_ASSOC);
    pickerExpect(is_array($user), 'Admin fixture missing.');
    $cms = null;
    $db = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stamp = '2024-01-01T10:00:00Z';
    $contentId = str_repeat('a',32);
    $db->prepare('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)')
        ->execute(['picker-test',$contentId,$stamp,$user['user_id']]);
    $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute(['picker-test',$contentId,$contentId,1,'post','default','Existing article','existing-article','de','plain','"Original text"','{}','draft',1,$user['user_id'],$stamp]);
    $asset = $db->prepare('INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,title,rights_status,created_at,status,deleted) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $file = $db->prepare('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)');
    $db->beginTransaction();
    for ($i=1; $i<=1621; $i++) {
        $id = sprintf('%032x',$i);
        $title = sprintf('Medium %04d',$i);
        if ($i === 1621) { $title .= ' Spezial %_ Ende'; }
        $asset->execute(['picker-test',$id,'asset-'.$i,'image','image/png',$title,'unverified',$stamp,'active',0]);
        $file->execute(['picker-test',sprintf('%032x',$i+10000),$id,'original','file-'.$i.'.png','image/png',1,'test']);
    }
    $disabled = str_repeat('b',32);
    $asset->execute(['picker-test',$disabled,'disabled','image','image/png','Disabled secret','unverified',$stamp,'trashed',1]);
    $file->execute(['picker-test',str_repeat('c',32),$disabled,'original','disabled.png','image/png',1,'test']);
    $db->commit();
    $last = sprintf('%032x',1621); $first = sprintf('%032x',1);
    $result = splitMediaPickerPage($db,'picker-test','',1,[$last],$last);
    pickerExpect($result['total']===1621 && $result['pages']===33 && count($result['rows'])===51
        && $result['rows'][0]['media_id']===$last, 'Selected media beyond page was dropped.');
    $search = splitMediaPickerPage($db,'picker-test','%_',1,[$first],$last);
    pickerExpect($search['total']===1 && count($search['rows'])===2 && $search['rows'][1]['media_id']===$last,
        'Literal wildcard search, cover or selected IDs failed.');
    pickerExpect(splitMediaPickerPage($db,'other-site','',1)['total']===0, 'Cross-site media leaked.');
    $db->prepare('INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute(['picker-test',str_repeat('d',32),$last,$contentId,$contentId,null,'cover',0,$stamp]);
    $asset=$file=null;
    $db=null;
    session_save_path($root . '/sessions');
    ini_set('session.use_strict_mode','0');
    session_id('pickertestadmin'); session_start();
    $_SESSION=['split_admin_user_id'=>$user['user_id'],'split_password_version'=>hash('sha256',$user['password_hash']),
        'split_last_activity'=>time(),'csrf'=>'picker-csrf-token'];
    session_write_close();
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
    pickerExpect(is_resource($socket),'No test port.');
    $port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1); fclose($socket);
    $server=proc_open([PHP_BINARY,'-d','session.save_path='.$root.'/sessions','-S','127.0.0.1:'.$port,'-t',$project.'/public'],
        [0=>['pipe','r'],1=>['file',$root.'/server.log','a'],2=>['file',$root.'/server.log','a']],$pipes);
    pickerExpect(is_resource($server),'Test server failed.'); fclose($pipes[0]);
    for($i=0;$i<50;$i++){ $probe=@fsockopen('127.0.0.1',$port,$errno,$error,.1); if(is_resource($probe)){fclose($probe);break;} usleep(100000); }
    $base='http://127.0.0.1:'.$port.'/'; $edit=$base.'admin.php?bearbeiten='.$contentId;
    [$html,$headers]=pickerRequest($edit,'pickertestadmin');
    pickerExpect(str_contains($headers,' 200 ') && str_contains($html,'1621 Treffer')
        && str_contains($html,'value="'.$last.'" selected') && !str_contains($html,'Medium 1500'),
        'Initial editor does not preserve old selection or pages.');
    $post=['csrf'=>'picker-csrf-token','action'=>'save-draft','content_id'=>$contentId,'version_no'=>'1',
        'title'=>'Unsaved title','slug'=>'existing-article','summary'=>'Unsaved summary','body'=>'Unsaved body',
        'body_format'=>'plain','media_ids'=>[$last,$first],'cover_media_id'=>$last,'media_search'=>'Medium 1500','media_browse'=>'1'];
    [$html,$headers]=pickerRequest($edit,'pickertestadmin',$post);
    pickerExpect(str_contains($headers,' 200 ') && str_contains($html,'1 Treffer') && str_contains($html,'Medium 1500')
        && str_contains($html,'value="'.$last.'" selected') && str_contains($html,'value="'.$first.'" selected')
        && str_contains($html,'Unsaved title') && str_contains($html,'Unsaved body') && str_contains($html,'data-thumb='),
        'No-JS browse loses form content, selection or real search result.');
    $post['media_search']=''; $post['media_browse']='33';
    [$html,$headers]=pickerRequest($edit,'pickertestadmin',$post);
    pickerExpect(str_contains($html,'Seite 33 von 33') && str_contains($html,'Medium 1620')
        && str_contains($html,'value="'.$first.'" selected'), 'Last page or previous-page selection lost.');
    unset($post['media_browse']); $post['title']=''; // actual save must fail and retain the selection
    [$html,$headers]=pickerRequest($edit,'pickertestadmin',$post);
    pickerExpect(str_contains($html,'value="'.$last.'" selected') && str_contains($html,'value="'.$first.'" selected'),
        'Failed save lost out-of-page selection.');
    $new=['csrf'=>'picker-csrf-token','action'=>'create-draft','title'=>'New unsaved title','slug'=>'new-title',
        'summary'=>'New summary','body'=>'New unsaved body','role_key'=>'post','body_format'=>'structured','media_ids'=>[$last],
        'cover_media_id'=>$last,'event_date'=>'2025','media_search'=>'Medium 1500','media_browse'=>'1'];
    [$html,$headers]=pickerRequest($base.'admin.php','pickertestadmin',$new);
    pickerExpect(str_contains($html,'New unsaved title') && str_contains($html,'New unsaved body')
        && str_contains($html,'value="'.$last.'" selected') && str_contains($html,'Medium 1500'),
        'New draft browse loses unsaved fields or selection.');
    [$html,$headers]=pickerRequest($edit);
    pickerExpect(str_contains($headers,' 303 '),'Anonymous catalogue accessible.');
    $db=new PDO('sqlite:'.$root.'/private/state/content.sqlite');
    pickerExpect((int)$db->query('SELECT COUNT(*) FROM content_versions')->fetchColumn()===1
        && (int)$db->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn()===1,
        'Read-only browse created a draft or changed existing usage.');
    $db=null;
    echo "Media picker pagination: 1621 entries, cross-site isolation, retained edit/create selections, no mutation OK.\n";
} finally {
    $db=null; $asset=$file=null;
    if (is_resource($server)) {proc_terminate($server);proc_close($server);}
    foreach(['CMS_INSTANCE_ROOT'=>$oldRoot,'CMS_BOOTSTRAP_PASSWORD'=>$oldPassword] as $key=>$value){putenv($value===false?$key:$key.'='.$value);}
    if(is_dir($root)){pickerRemove($root);}
}