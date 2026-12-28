<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-live-preview-' . bin2hex(random_bytes(8));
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
    previewExpect(!preg_match('/(?:Warning|Fatal error|Notice|Deprecated):|headers already sent|Cannot modify header information/i',(string)$body), 'PHP diagnostic leaked into preview response.');
    return [(string) $body, implode("\n", $http_response_header ?? [])];
}
try {
    foreach (['/content-data/site-config', '/private/state', '/sessions'] as $directory) {
        previewExpect(mkdir($root . $directory, 0700, true), 'Test directory could not be created.');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'preview-test', 'site_key' => 'preview-test',
        'site_name' => 'Live Preview Fixture', 'language' => 'de',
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
            ->execute(['preview-test',$id,$id,1,'post','default','Fixture ' . $status,$slug,'de','plain',$status==='published'?'"Actual published text"':'"PRIVATE DRAFT SENTINEL"','{}',$status,1,$user['user_id'],$stamp]);
        if ($status === 'published') {
            $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')
                ->execute(['preview-test',$id,$id,$stamp,'/' . $slug]);
        }
    }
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
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'output_buffering=0', '-d', 'display_errors=1', '-d', 'error_reporting=32767', '-S', '127.0.0.1:' . $port,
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
    $selection = splitThemeSelection();
    [$html, $headers] = previewRequest($base . 'admin-theme.php', 'previewtestadmin');
    previewExpect(str_contains($headers, ' 200 ') && !str_contains($html, '<iframe'), 'Catalog must not load previews before selection.');
    previewExpect(!str_contains($html, 'admin-theme.php?live_preview=nordlicht#live-preview')
        && isset(splitThemeCatalog()['nordlicht']) && !isset(splitSelectableThemeCatalog()['nordlicht']),
        'Legacy Nordlicht must remain supported without a duplicate selectable card.');
    foreach (array_keys(splitThemeCatalog()) as $id) {
        if ($id !== 'nordlicht') {
            previewExpect(str_contains($html, 'admin-theme.php?live_preview=' . $id . '#live-preview'), 'Catalog preview missing: ' . $id);
        }
        [$page, $headers] = previewRequest($base . 'admin-theme.php?live_preview=' . $id . '&preview_size=mobile', 'previewtestadmin');
        previewExpect(str_contains($headers, ' 200 ') && str_contains($page, 'theme-live-viewport--mobile')
            && substr_count($page, '<iframe') === 1 && preg_match('/<iframe[^>]+src="([^"]+)"[^>]+sandbox/', $page, $matches) === 1,
            'No unique sandboxed mobile preview for ' . $id);
        $url = $base . html_entity_decode($matches[1], ENT_QUOTES, 'UTF-8');
        [$body, $headers] = previewRequest($url, 'previewtestadmin');
        previewExpect(str_contains($headers, ' 200 ') && str_contains($body, 'Live Preview Fixture')
            && str_contains($headers, "frame-ancestors 'self'") && str_contains($headers, "form-action 'none'")
            && str_contains($headers, 'sandbox') && str_contains($headers, 'no-store')
            && str_contains($headers, 'noindex, nofollow') && str_contains($headers, 'Referrer-Policy: no-referrer'),
            'Missing real site or scope-limited read-only headers for ' . $id);
        previewExpect(str_contains($body, 'design-' . $id)
            && preg_match('/href="(theme\.php\?[^"]+)"/', $body, $styleMatch) === 1,
            'Theme stylesheet link missing: ' . $id);
        [$css, $cssHeaders] = previewRequest($base . html_entity_decode($styleMatch[1], ENT_QUOTES, 'UTF-8'), 'previewtestadmin');
        previewExpect(str_contains($cssHeaders, ' 200 ') && str_contains($cssHeaders, 'text/css')
            && str_contains($css, 'design-' . $id), 'Actual signed theme stylesheet missing: ' . $id);
        if (in_array($id, ['steinwerk', 'www1991', 'webkirmes'], true)) {
            previewExpect(str_contains($body, match ($id) { 'steinwerk' => 'class="stone-home"', 'www1991' => 'class="hypertext-home"', 'webkirmes' => 'class="kirmes-home"' })
                && !str_contains($body, 'Fixture draft'), 'Distinct template missing or private content leaked: ' . $id);
        }
        [$article, $articleHeaders] = previewRequest($url . '&seite=preview-published', 'previewtestadmin');
        previewExpect(str_contains($articleHeaders, ' 200 ') && str_contains($article, 'Actual published text')
            && str_contains($articleHeaders, "frame-ancestors 'self'") && str_contains($articleHeaders, "form-action 'none'")
            && str_contains($articleHeaders, 'Referrer-Policy: no-referrer') && !str_contains($article,'PRIVATE DRAFT SENTINEL'),
            'Actual published article missing: ' . $id);
        if (in_array($id, ['steinwerk', 'www1991', 'webkirmes'], true)) {
            previewExpect(str_contains($article, match ($id) { 'steinwerk' => 'class="stone-article-header"', 'www1991' => 'class="hypertext-article-header"', 'webkirmes' => 'class="kirmes-article-header"' }),
                'Distinct article template missing: ' . $id);
        }
        // Every public overview is rendered within the authenticated read-only preview.
        foreach (['themen','orte','chronik','quellen','beitraege','sammlungen','personen'] as $view) {
            [$overview,$overviewHeaders]=previewRequest($url.'&ansicht='.$view,'previewtestadmin');
            previewExpect(str_contains($overviewHeaders,' 200 ')&&str_contains($overviewHeaders,"frame-ancestors 'self'")
                &&str_contains($overviewHeaders,"form-action 'none'")&&str_contains($overviewHeaders,'Referrer-Policy: no-referrer')
                &&str_contains($overviewHeaders,'noindex, nofollow')&&str_contains($overview,'design-'.$id)
                &&!str_contains($overview,'PRIVATE DRAFT SENTINEL')&&!str_contains($overview,'Fixture draft'),
                'Overview preview broken or private content leaked: '.$id.'/'.$view);
        }
        // Suche is a separate public script: it may use only the ordinary signed resource query, not embed.
        $regularQuery=substr(html_entity_decode($styleMatch[1],ENT_QUOTES,'UTF-8'),strlen('theme.php?'));
        [$search,$searchHeaders]=previewRequest($base.'suche.php?'.$regularQuery.'&q=Fixture','previewtestadmin');
        previewExpect(str_contains($searchHeaders,' 200 ')&&str_contains($searchHeaders,"frame-ancestors 'none'")
            &&str_contains($searchHeaders,'Referrer-Policy: no-referrer')&&str_contains($searchHeaders,'noindex, nofollow')
            &&str_contains($search,'Fixture published')&&!str_contains($search,'PRIVATE DRAFT SENTINEL')&&!str_contains($search,'Fixture draft'),
            'Ordinary search preview broken or private content leaked: '.$id);
        [$draft, $draftHeaders] = previewRequest($url . '&seite=preview-draft', 'previewtestadmin');
        previewExpect(str_contains($draftHeaders, ' 404 ') && !str_contains($draft, 'Actual published text') && !str_contains($draft,'PRIVATE DRAFT SENTINEL'),
            'Draft leaked through theme preview.');
        [$body, $headers] = previewRequest($url);
        previewExpect(str_contains($headers, ' 403 ') && str_contains($headers, "frame-ancestors 'none'"),
            'Anonymous embed was not rejected.');
        [$body, $headers] = previewRequest(str_replace('&embed=1', '', $url), 'previewtestadmin');
        previewExpect(str_contains($headers, ' 403 '), 'Embed signature works as regular preview.');
        [$body, $headers] = previewRequest($url, 'previewtestadmin', 'POST');
        previewExpect(str_contains($headers, ' 403 '), 'Embed accepts POST.');
    }
    [$body, $headers] = previewRequest($base . 'index.php');
    previewExpect(str_contains($headers, "frame-ancestors 'none'"), 'Public framing policy changed.');
    previewExpect(splitThemeSelection() === $selection, 'Preview modified active theme.');
    // First preview lookup after output is already too late: no authentication or headers can be established.
    $late=proc_open([PHP_BINARY,'-d','output_buffering=0','-d','display_errors=1','-d','error_reporting=32767','-r',
        'require $argv[1]; $_GET=["theme_preview"=>"modern"]; echo "already-output:"; splitThemePreview(); echo "UNSAFE-CONTINUATION";',
        $project.'/core/app/split-themes.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$latePipes);
    previewExpect(is_resource($late),'Late-preview fixture could not start');fclose($latePipes[0]);$lateOutput=stream_get_contents($latePipes[1]).stream_get_contents($latePipes[2]);fclose($latePipes[1]);fclose($latePipes[2]);
    previewExpect(proc_close($late)===0&&str_contains($lateOutput,'already-output:')&&!str_contains($lateOutput,'UNSAFE-CONTINUATION')&&!preg_match('/Warning|Fatal error|headers already sent/i',$lateOutput),'First late preview invocation did not fail closed');
    $serverErrors=(string)file_get_contents($root.'/stderr.log');
    previewExpect(!preg_match('/PHP (?:Warning|Fatal error|Notice|Deprecated)|headers already sent|Cannot modify header information/i',$serverErrors),'PHP diagnostics in unbuffered preview server log.');
    echo "Theme live preview: all themes, read-only embedding, authentication and isolation OK.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    foreach (['CMS_INSTANCE_ROOT' => $oldRoot, 'CMS_BOOTSTRAP_PASSWORD' => $oldPassword] as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    if (is_dir($root)) { previewRemove($root); }
}