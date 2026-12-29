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
    $catalog=splitThemeCatalog();
    previewExpect(count(splitSelectableThemeCatalog())===7 && isset($catalog['nordlicht'])
        && $catalog['nordlicht']['stylesheet']===$catalog['klar']['stylesheet']
        && $catalog['nordlicht']['alias_of']==='klar' && splitThemeSelection()==='nordlicht',
        'Compatibility alias must preserve old selected/theme IDs and share a single stylesheet.');
    [$html,$headers]=previewRequest($base.'index.php');
    previewExpect(str_contains($headers,' 200 ') && str_contains($html,'design-nordlicht')
        && str_contains($html,'data-reader-size="125"'),'Legacy active theme/settings were lost.');
    [$css,$headers]=previewRequest($base.'theme.php');
    previewExpect(str_contains($css,'--pub-primary: #286348') && str_contains($css,'--klar-header:#193a31'),
        'Legacy color override and Nordlicht palette not preserved.');
    [$admin,$headers]=previewRequest($base.'admin-theme.php','previewtestadmin');
    previewExpect(str_contains($headers,' 200 ') && str_contains($admin,'Klar · Nordlicht (Bestand)')
        && !str_contains($admin,'admin-theme.php?live_preview=nordlicht#live-preview')
        && str_contains($admin,'live_preview=steinwerk') && str_contains($admin,'live_preview=www1991') && str_contains($admin,'live_preview=webkirmes'),
        'Catalog does not distinguish legacy alias and selectable themes.');
    foreach ($catalog as $id=>$theme) {
        [$form,$headers]=previewRequest($base.'admin-theme.php?configure='.$id,'previewtestadmin');
        previewExpect(str_contains($headers,' 200 '),'Cannot configure '.$id);
        foreach (array_keys($theme['config_schema']) as $field) {
            previewExpect(substr_count($form,'name="values['.$field.']"')===1,'Missing or duplicate expert option '.$id.'/'.$field);
        }
    }
    function submitThemeTest(string $base, string $config, array $fields): array {
        [$form,$headers]=previewRequest($base.'admin-theme.php?configure='.$config,'previewtestadmin');
        previewExpect(preg_match('/name="csrf" value="([^"]+)"/',$form,$token)===1
            && preg_match('/name="revision" value="([^"]+)"/',$form,$revision)===1,'Missing token/revision.');
        $fields+=['csrf'=>$token[1],'revision'=>$revision[1],'theme_id'=>$config];
        $body=file_get_contents($base.'admin-theme.php',false,stream_context_create(['http'=>[
            'ignore_errors'=>true,'follow_location'=>0,'method'=>'POST',
            'header'=>"Cookie: PHPSESSID=previewtestadmin\r\nContent-Type: application/x-www-form-urlencoded",
            'content'=>http_build_query($fields),
        ]]));
        return [(string)$body,implode("\n",$http_response_header??[])];
    }
    [, $headers]=submitThemeTest($base,'heimatatlas',['action'=>'settings','custom'=>['heading_font'=>'1'],'values'=>['heading_font'=>'sans']]);
    previewExpect(str_contains($headers,' 303 '),'Partial settings save failed.');
    $saved=splitThemeSettings();
    foreach($atlas as $key=>$value)previewExpect($saved['heimatatlas'][$key]===$value,'Partial save erased '.$key);
    previewExpect($saved['heimatatlas']['heading_font']==='sans','New setting not stored.');
    [, $headers]=submitThemeTest($base,'klar',['action'=>'copy-nordlicht','acknowledge'=>'1']);
    previewExpect(str_contains($headers,' 303 '),'Explicit legacy settings copy failed.');
    $saved=splitThemeSettings();
    previewExpect($saved['nordlicht']===$legacy && $saved['klar']===array_replace(['palette'=>'forest'],$legacy)
        && splitThemeSelection()==='nordlicht','Copy changed legacy settings or active theme.');
    [, $headers]=submitThemeTest($base,'klar',['action'=>'settings','custom'=>['palette'=>'1'],
        'values'=>['palette'=>'warm','accent'=>'#286348','background'=>'#eee9dc','font'=>'serif']]);
    previewExpect(str_contains($headers,' 303 '),'Palette settings save failed.');
    $effective=splitThemeEffectiveSettings('klar');
    previewExpect($effective['accent']==='#86532e' && $effective['background']==='#f7f0e6' && $effective['font']==='serif'
        && $effective['reader_size_default']==='125','Palette did not change defaults or destroyed an unsent reader option.');
    // Child-template versions are created via the existing admin and are not activated by creation.
    [, $headers] = submitThemeTest($base,'nordlicht',['action'=>'settings','custom'=>['body_size'=>'1','custom_css'=>'1'],
        'values'=>['body_size'=>'18','custom_css'=>'h2 { color: #355577; }']]);
    previewExpect(str_contains($headers,' 303 '),'Child fixture settings failed.');
    [$form] = previewRequest($base.'admin-theme.php?configure=nordlicht','previewtestadmin');
    previewExpect(preg_match('/name="child_revision" value="([^"]+)"/',$form,$childRevision)===1
        && str_contains($form,'Kindvorlage als neue Version anlegen'),'Child template creation form missing.');
    $creation = ['action'=>'child-create','child_revision'=>$childRevision[1],'child_id'=>'heritage',
        'child_name'=>'Heritage edition','child_version'=>'1.0.0','layouts'=>['post'=>'uebersicht','page'=>'']];
    [, $headers] = submitThemeTest($base,'nordlicht',$creation);
    previewExpect(str_contains($headers,' 303 '),'Child version creation failed.');
    $children = splitThemeCatalog()['nordlicht']['child_templates'];
    previewExpect(count($children)===1 && $children['heritage@1.0.0']['defaults']['accent']==='#286348'
        && $children['heritage@1.0.0']['layouts']===['post'=>'uebersicht']
        && !isset(splitThemeSettings()['nordlicht']['child_template']) && splitThemeSelection()==='nordlicht',
        'Creating a child must capture overrides without activating it.');
    previewExpect(!isset(splitThemeCatalog()['klar']['child_templates']['heritage@1.0.0']),
        'Child became selectable for the wrong base theme.');
    [, $headers] = submitThemeTest($base,'klar',['action'=>'settings','custom'=>['child_template'=>'1'],
        'values'=>['child_template'=>'heritage@1.0.0']]);
    previewExpect(str_contains($headers,' 400 '),'Cross-theme profile selection was accepted.');
    [, $headers] = submitThemeTest($base,'nordlicht',$creation);
    previewExpect(str_contains($headers,' 400 '),'A stale catalog revision was accepted.');
    [$form] = previewRequest($base.'admin-theme.php?configure=nordlicht','previewtestadmin');
    preg_match('/name="child_revision" value="([^"]+)"/',$form,$currentRevision);
    [, $headers] = submitThemeTest($base,'nordlicht',array_replace($creation,['child_revision'=>$currentRevision[1]]));
    previewExpect(str_contains($headers,' 400 '),'An existing version was overwritten.');
    [, $headers] = submitThemeTest($base,'nordlicht',array_replace($creation,
        ['child_revision'=>$currentRevision[1],'child_version'=>'1.1.0','layouts'=>[]]));
    previewExpect(str_contains($headers,' 303 ') && count(splitThemeCatalog()['nordlicht']['child_templates'])===2,
        'A new version must be stored independently of its predecessor.');
    $db = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $db->prepare("UPDATE content_versions SET body_format='structured', body_json=? WHERE slug='preview-published'")
        ->execute([json_encode("# Erste Überschrift\n\nActual published text",JSON_THROW_ON_ERROR)]);
    $db = null;
    $contentHash = hash_file('sha256',$root.'/private/state/content.sqlite');
    [, $headers] = submitThemeTest($base,'nordlicht',['action'=>'settings','custom'=>['child_template'=>'1','accent'=>'1'],
        'values'=>['child_template'=>'heritage@1.0.0','accent'=>'#112233','body_size'=>'18','custom_css'=>'h2 { color: #355577; }']]);
    previewExpect(str_contains($headers,' 303 '),'Child activation failed.');
    [$css,$headers] = previewRequest($base.'theme.php');
    previewExpect(str_contains($headers,' 200 ') && str_contains($css,'--pub-primary: #112233')
        && str_contains($css,'--site-body-size:1.125rem') && str_contains($css,'color:#355577'),
        'Explicit site overrides must outrank inherited tokens and child CSS.');
    [$article,$headers] = previewRequest($base.'index.php?seite=preview-published');
    previewExpect(str_contains($headers,' 200 ') && str_contains($article,'design-nordlicht')
        && str_contains($article,'class="contents-nav"') && str_contains($article,'Actual published text'),
        'Inherited template layout did not render with the exact parent shell and complete content.');
    $explicit=['type'=>'standard','intro'=>'','search'=>false,'letters'=>false,'abbreviations'=>false];
    previewExpect(splitThemeChildLayout('nordlicht','post',$explicit)===$explicit
        && splitThemeChildLayout('nordlicht','source',null)===null,
        'Child defaults replaced an explicit content layout or affected another role.');
    previewExpect(hash_file('sha256',$root.'/private/state/content.sqlite')===$contentHash,
        'Activating or rendering child templates modified the content database.');
    [, $headers] = submitThemeTest($base,'nordlicht',['action'=>'reset-overrides']);
    previewExpect(str_contains($headers,' 303 ') && splitThemeSettings()['nordlicht']===['child_template'=>'heritage@1.0.0']
        && splitThemeEffectiveSettings('nordlicht')['accent']==='#286348',
        'Reset must preserve the selected child and restore its inherited defaults.');
    $unsafe=$children['heritage@1.0.0'];
    $unsafe['defaults']['custom_css']='@import url(https://example.invalid/x)';
    try {
        splitThemeValidateChildren(['schema_version'=>1,'site_id'=>'preview-test','profiles'=>[$unsafe]],'preview-test',splitThemeCatalog());
        throw new RuntimeException('Executable or external CSS was accepted.');
    } catch (InvalidArgumentException $expected) {}
    $path=$root.'/content-data/site-config/theme-child-templates.json';
    $bytes=file_get_contents($path);
    file_put_contents($path,'{"broken":true}');
    [$article,$headers] = previewRequest($base.'index.php?seite=preview-published');
    previewExpect(str_contains($headers,' 200 ') && str_contains($article,'Actual published text')
        && !str_contains($article,'class="contents-nav"') && splitThemeSettings()['nordlicht']['child_template']==='heritage@1.0.0',
        'Damaged profiles must fall back to the parent without clearing selection or breaking the site.');
    file_put_contents($path,$bytes);
    [$article,$headers] = previewRequest($base.'index.php?seite=preview-published');
    previewExpect(str_contains($article,'class="contents-nav"'),'Restored pinned version was not reused.');
    [, $headers] = submitThemeTest($base,'nordlicht',['action'=>'reset']);
    previewExpect(str_contains($headers,' 303 ') && !isset(splitThemeSettings()['nordlicht'])
        && splitThemeChildLayout('nordlicht','post',null)===null && splitThemeSelection()==='nordlicht',
        'Full reset changed the parent selection instead of dropping child overrides.');
    previewExpect(count(splitThemeCatalog()['nordlicht']['child_templates'])===2,'Reset removed stored child versions.');
    echo "Theme compatibility: alias, selectable catalog, preserved old settings, complete schema, partial saves, explicit copy, versioned child inheritance and fallback OK.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}