<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-legacy-list-' . bin2hex(random_bytes(8));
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
        'site_name' => 'Legacy List Fixture', 'language' => 'de',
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
    require_once $project . '/core/app/split-legacy-drafts.php';
    $item = $db->prepare('INSERT INTO content_items (site_id,content_id,created_at,created_by,deleted_at) VALUES (?,?,?,?,?)');
    $version = $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $draft = $db->prepare('INSERT INTO content_working_drafts (site_id,draft_id,legacy_namespace,legacy_source_id,content_id,base_version_id,snapshot_json,updated_at,conflict_marker,resolution_status) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $cases = [
        ['pending-review','draft','none',null,'Pending'],
        ['merge-review','draft','merge',null,'Manual'],
        ['recovered','published','merge',null,'Taken'],
        ['merge-resolved','published','merge',null,'Resolved'],
        ['recovered','archived','merge',null,'Archived'],
        ['recovered','published','none',null,'Unproven'],
        ['recovered','published','wrong-base',null,'WrongBase'],
        ['recovered','draft','recovery',null,'RecoveredDraft'],
        ['unexpected','draft','none',null,'Unknown'],
        ['recovered','published','merge',$stamp,'Deleted'],
        ['merge-resolved','published','wrong-id',null,'WrongDraft'],
        ['recovered','published','merge',null,'OtherSite'],
    ];
    $ids = [];
    foreach ($cases as $n=>[$status,$lifecycle,$proof,$deleted,$title]) {
        $siteId=$title==='OtherSite'?'other-site':'preview-test';
        $cid=sprintf('%032x',$n+100);$baseId=sprintf('%032x',$n+1000);$proofId=sprintf('%032x',$n+2000);
        $latestId=sprintf('%032x',$n+3000);$draftId=sprintf('%032x',$n+4000);$ids[$title]=$draftId;
        $item->execute([$siteId,$cid,$stamp,$user['user_id'],$deleted]);
        $version->execute([$siteId,$baseId,$cid,1,'post','default',$title,'item-'.$n,'de','plain','"Basis"','{}','draft',1,$user['user_id'],$stamp]);
        $proofMeta = ['draft_id'=>$proof==='wrong-id'?str_repeat('f',32):$draftId,
            'base_version_id'=>$proof==='wrong-base'?str_repeat('e',32):$baseId];
        if (in_array($proof,['merge','wrong-base','wrong-id'],true)) {
            $version->execute([$siteId,$proofId,$cid,2,'post','default',$title,'item-'.$n,'de','plain','"Altstand"',
                json_encode(['legacy_merge_source'=>$proofMeta],JSON_THROW_ON_ERROR),'archived',1,$user['user_id'],$stamp]);
        }
        $latestMeta = $proof==='recovery'?['legacy_working_draft_recovery'=>$proofMeta]:new stdClass();
        $version->execute([$siteId,$latestId,$cid,3,'post','default',$title,'item-'.$n,'de','plain','"Aktuell"',
            json_encode($latestMeta,JSON_THROW_ON_ERROR),$lifecycle,1,$user['user_id'],$stamp]);
        $draft->execute([$siteId,$draftId,'classic',(string)$n,$cid,$baseId,
            json_encode(['title'=>$title,'body'=>'Snapshot ' . $title],JSON_THROW_ON_ERROR),$stamp,null,$status]);
    }
    $item=$version=$draft=null;
    $before=$db->query("SELECT draft_id,resolution_status,snapshot_json FROM content_working_drafts ORDER BY site_id,draft_id")->fetchAll(PDO::FETCH_ASSOC);
    $open=splitListLegacyDrafts($db,'preview-test','','open',1);
    previewExpect($open['total']===6 && $open['counts']===['open'=>6,'recovered'=>3,'archive'=>2,'all'=>11],'Incorrect disjoint verified categories.');
    $names=array_column($open['items'],'title');
    foreach(['Pending','Manual','Unproven','WrongBase','Unknown','WrongDraft'] as $name){
        previewExpect(in_array($name,$names,true),'Uncertain or open record hidden: '.$name);
    }
    previewExpect(splitListLegacyDrafts($db,'preview-test','','recovered',1)['total']===3
        && splitListLegacyDrafts($db,'preview-test','','archive',1)['total']===2
        && splitListLegacyDrafts($db,'other-site','','open',1)['total']===0
        && splitListLegacyDrafts($db,'other-site','','all',1)['total']===1,'Status or site filter incorrect.');
    previewExpect(splitListLegacyDrafts($db,'preview-test','Snapshot Taken','all',1)['total']===1
        && splitListLegacyDrafts($db,'preview-test','%_','all',1)['total']===0
        && splitListLegacyDrafts($db,'preview-test','','merge-review',1)['total']===1,
        'Literal search or legacy fine filter incorrect.');
    previewExpect(splitLegacyDraftDetail($db,'preview-test',$ids['OtherSite'])===null,'Other site detail leaked.');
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
    $url=$base.'admin-legacy-drafts.php';
    [$html,$headers]=previewRequest($url,'previewtestadmin');
    previewExpect(str_contains($headers,' 200 ') && str_contains($html,'Offen / zu prüfen (6)')
        && str_contains($html,'Übernommen (3)') && str_contains($html,'Archiv (2)') && str_contains($html,'Alle (11)')
        && str_contains($html,'<option value="open" selected>') && str_contains($html,'6 Arbeitsentwürfe')
        && str_contains($html,'Unproven') && !str_contains($html,'>Taken</strong>')
        && !str_contains($html,'>Archived</strong>'),'Default UI does not show exclusively unresolved records.');
    [$html,$headers]=previewRequest($url.'?status=recovered','previewtestadmin');
    previewExpect(str_contains($html,'3 Arbeitsentwürfe') && str_contains($html,'Taken')
        && str_contains($html,'Resolved') && str_contains($html,'RecoveredDraft')
        && !str_contains($html,'>Archived</strong>') && !str_contains($html,'>Unproven</strong>'),'Recovered filter incorrect.');
    [$html,$headers]=previewRequest($url.'?status=archive','previewtestadmin');
    previewExpect(str_contains($html,'2 Arbeitsentwürfe') && str_contains($html,'Archived') && str_contains($html,'Deleted')
        && !str_contains($html,'>Taken</strong>'),'Archive filter incorrect.');
    [$html,$headers]=previewRequest($url.'?status=all','previewtestadmin');
    previewExpect(str_contains($html,'11 Arbeitsentwürfe') && !str_contains($html,'OtherSite'),'All filter or site boundary incorrect.');
    [$html,$headers]=previewRequest($url.'?entwurf='.$ids['Taken'],'previewtestadmin');
    previewExpect(str_contains($html,'Snapshot Taken') && str_contains($html,'Die Übernahme ist')
        && !str_contains($html,'Als neuen Entwurf übernehmen'),'Resolved snapshot disappeared or offered duplicate recovery.');
    [$html,$headers]=previewRequest($url.'?entwurf='.$ids['Unproven'],'previewtestadmin');
    previewExpect(str_contains($html,'belegt keine vollständige Übernahme'),'Uncertain recovery explanation missing.');
    [$html,$headers]=previewRequest($url.'?status=invalid','previewtestadmin');
    previewExpect(str_contains($headers,' 400 '),'Invalid filter accepted.');
    [$html,$headers]=previewRequest($url);
    previewExpect(str_contains($headers,' 303 '),'Anonymous access to snapshots allowed.');
    $db=new PDO('sqlite:'.$root.'/private/state/content.sqlite');
    $after=$db->query("SELECT draft_id,resolution_status,snapshot_json FROM content_working_drafts ORDER BY site_id,draft_id")->fetchAll(PDO::FETCH_ASSOC);
    previewExpect($after===$before,'A read-only list changed a snapshot or status.');
    $db=null;
    echo "Legacy drafts: default unresolved, verified recovery/archive, exact provenance, site isolation, details and no mutation OK.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}