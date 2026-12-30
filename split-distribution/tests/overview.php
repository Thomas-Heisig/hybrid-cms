<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-overview-' . bin2hex(random_bytes(8));
$config = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
$sessions = $root . DIRECTORY_SEPARATOR . 'sessions';
$state = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
foreach ([$config, $sessions, $state] as $path) {
    if (!mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('Testverzeichnis fehlt.');
    }
}
$previousRoot = getenv('CMS_INSTANCE_ROOT');
$previousPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
$server = null;
$cms = null;
$content = null;
try {
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'overview-test', 'site_key' => 'overview-test',
        'site_name' => 'Übersichtstest', 'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    $password = bin2hex(random_bytes(24));
    putenv('CMS_INSTANCE_ROOT=' . $root);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . $password);
    foreach ([
        ['initialize-split-databases.php', $root],
        ['initialize-site.php'],
        ['bootstrap-admin.php', 'overview-admin', 'Admin Test'],
    ] as $arguments) {
        $script = array_shift($arguments);
        $process = proc_open([PHP_BINARY, $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . $script, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        overviewExpect(is_resource($process), 'Testinitialisierung nicht gestartet.');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        overviewExpect(proc_close($process) === 0, 'Initialisierung fehlgeschlagen: ' . $output);
    }
    $cms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $cms->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $admin = $cms->query("SELECT user_id, password_hash FROM cms_users WHERE login_name = 'overview-admin'")
        ->fetch(PDO::FETCH_ASSOC);
    overviewExpect(is_array($admin), 'Adminkonto fehlt.');
    $users = ['admin' => $admin];
    foreach (['editor' => 'Redaktion %_ Test', 'reviewer' => 'Prüfung Test'] as $role => $name) {
        $id = bin2hex(random_bytes(16));
        $hash = password_hash('overview-test-password', PASSWORD_DEFAULT);
        $cms->prepare("INSERT INTO cms_users (site_id, user_id, login_name, display_name, password_hash, status, created_at, updated_at) "
            . "VALUES ('overview-test', ?, ?, ?, ?, 'active', '2020', '2020')")->execute([$id, $role, $name, $hash]);
        $cms->prepare("INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_at) VALUES ('overview-test', ?, ?, '2020')")
            ->execute([$id, $role]);
        $users[$role] = ['user_id' => $id, 'password_hash' => $hash];
    }
    $colleagueId = bin2hex(random_bytes(16));
    $colleagueHash = password_hash('overview-test-password', PASSWORD_DEFAULT);
    $cms->prepare("INSERT INTO cms_users (site_id, user_id, login_name, display_name, password_hash, status, created_at, updated_at) "
        . "VALUES ('overview-test', ?, 'colleague', 'Weitere Redaktion', ?, 'active', '2020', '2020')")
        ->execute([$colleagueId, $colleagueHash]);
    $cms->prepare("INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_at) "
        . "VALUES ('overview-test', ?, 'editor', '2020')")->execute([$colleagueId]);
    $users['colleague'] = ['user_id' => $colleagueId, 'password_hash' => $colleagueHash];
    $content = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $content->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $item = $content->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by, deleted_at) VALUES (?, ?, ?, ?, ?)');
    $version = $content->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES (?, ?, ?, ?, ?, 'default', ?, ?, ?, 'plain', '{}', '{}', ?, 1, ?, ?)");
    $alpha = str_repeat('a', 32);
    $beta = str_repeat('b', 32);
    $deleted = str_repeat('c', 32);
    $foreign = str_repeat('d', 32);
    foreach ([
        ['overview-test', $alpha, 'Alpha', 'post', 'de', 'draft', $users['editor']['user_id'], null],
        ['overview-test', $beta, 'Beta', 'page', 'en', 'published', $admin['user_id'], null],
        ['overview-test', $deleted, 'Gelöscht', 'post', 'de', 'draft', $admin['user_id'], '2025-01-01'],
        ['other-site', $foreign, 'Fremder Inhalt', 'post', 'de', 'draft', $admin['user_id'], null],
    ] as [$site, $id, $title, $type, $language, $lifecycle, $actor, $deletedAt]) {
        $item->execute([$site, $id, '2025-01-01T10:00:00Z', $actor, $deletedAt]);
        $version->execute([$site, $id, $id, 1, $type, $title, strtolower($title), $language,
            $lifecycle, $actor, '2025-01-01T10:00:00Z']);
    }
    $version->execute(['overview-test', str_repeat('e', 32), $alpha, 2, 'post', 'Alpha neu', 'alpha', 'de',
        'draft', $admin['user_id'], '2025-01-02T10:00:00Z']);
    $content->prepare('UPDATE content_versions SET body_json = ? WHERE version_id = ?')
        ->execute(['"Testinhalt"', str_repeat('e', 32)]);
    $content->prepare('UPDATE content_versions SET created_at = ? WHERE site_id = ? AND version_id = ?')
        ->execute(['2025-01-01T23:30:00Z', 'overview-test', $beta]);
    $content->prepare('INSERT INTO content_publications (site_id, content_id, version_id, scheduled_at, route) '
        . "VALUES ('overview-test', ?, ?, ?, '/beta')")->execute([$beta, $beta, gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]);
    $editorScheduled = str_repeat('8', 32);
    $item->execute(['overview-test', $editorScheduled, '2025-01-01T10:00:00Z', $users['editor']['user_id'], null]);
    $version->execute(['overview-test', $editorScheduled, $editorScheduled, 1, 'post', 'Eigener Termin',
        'eigener-termin', 'de', 'published', $users['editor']['user_id'], '2025-01-03T10:00:00Z']);
    $content->prepare('INSERT INTO content_publications (site_id, content_id, version_id, scheduled_at, route) '
        . "VALUES ('overview-test', ?, ?, ?, '/eigener-termin')")->execute([
            $editorScheduled, $editorScheduled, gmdate('Y-m-d\TH:i:s\Z', time() + 172800),
        ]);
    for ($i = 1; $i <= 51; $i++) {
        $id = sprintf('%032x', $i);
        $title = sprintf('Zusatz %02d', $i);
        $item->execute(['overview-test', $id, '2024-01-01T10:00:00Z', $admin['user_id'], null]);
        $version->execute(['overview-test', $id, $id, 1, 'chapter', $title, 'zusatz-' . $i, 'de',
            $i === 1 ? 'archived' : 'draft', $admin['user_id'], '2024-01-01T10:00:00Z']);
    }
    $content->prepare("INSERT INTO editorial_tasks (site_id, task_id, content_id, field_key, task_type, status, assigned_to, created_at) "
        . "VALUES ('overview-test', ?, ?, 'Titel', 'complete_field', 'pending', ?, '2025')")->execute([
            str_repeat('f', 32), $alpha, $admin['user_id'],
        ]);
    $task = $content->prepare("INSERT INTO editorial_tasks (site_id, task_id, content_id, field_key, task_type, status, assigned_to, created_at) "
        . "VALUES ('overview-test', ?, ?, ?, 'complete_field', 'pending', ?, '2025')");
    for ($i = 1; $i <= 8; $i++) {
        $task->execute([sprintf('%032x', $i + 1000), $alpha, 'Feld ' . $i, $admin['user_id']]);
    }
    $task->execute([str_repeat('7', 32), $alpha, 'Fremde Aufgabe', $users['editor']['user_id']]);
    $content->exec("INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, title, rights_status, created_at) "
        . "VALUES ('overview-test', '11111111111111111111111111111111', 'test-image', 'image', 'image/png', "
        . "'Testbild', 'unverified', '2025-01-01')");
    $content->exec("INSERT INTO media_files (site_id, file_id, media_id, variant_key, storage_key, mime_type, byte_size, checksum) "
        . "VALUES ('overview-test', '22222222222222222222222222222222', '11111111111111111111111111111111', "
        . "'original', 'test-image.png', 'image/png', 1, 'test')");
    $task = null;
    $item = $version = null;
    $cms = $content = null;

    session_save_path($sessions);
    ini_set('session.use_strict_mode', '0');
    foreach ($users as $role => $user) {
        session_id('overview' . $role);
        session_start();
        $_SESSION = ['split_admin_user_id' => $user['user_id'],
            'split_password_version' => hash('sha256', $user['password_hash']), 'split_last_activity' => time(),
            'csrf' => 'overview-csrf-token'];
        session_write_close();
    }
    session_id('overviewadminsecond');
    session_start();
    $_SESSION = ['split_admin_user_id' => $admin['user_id'],
        'split_password_version' => hash('sha256', $admin['password_hash']), 'split_last_activity' => time(),
        'csrf' => 'overview-csrf-token'];
    session_write_close();
    $loginToken = bin2hex(random_bytes(32));
    session_id('overviewlogin');
    session_start();
    $_SESSION = ['csrf' => $loginToken];
    session_write_close();
    session_id('overviewreviewlogin');
    session_start();
    $_SESSION = ['csrf' => $loginToken];
    session_write_close();
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    overviewExpect(is_resource($socket), 'Testport fehlt.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-d', 'date.timezone=Europe/Berlin',
        '-S', '127.0.0.1:' . $port,
        '-t', $project . DIRECTORY_SEPARATOR . 'public'],
        [0 => ['pipe', 'r'], 1 => ['file', $root . DIRECTORY_SEPARATOR . 'server.log', 'a'],
            2 => ['file', $root . DIRECTORY_SEPARATOR . 'server.log', 'a']], $pipes);
    overviewExpect(is_resource($server), 'Testserver fehlt.');
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @fsockopen('127.0.0.1', $port);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    overviewExpect($ready, 'Testserver nicht erreichbar.');
    $base = 'http://127.0.0.1:' . $port . '/';
    foreach (['page=999999','page%5B%5D=2','q%5B%5D=bad','sort=unexpected'] as $invalidDirectory) {
        [$badDirectory, $badDirectoryHeaders] = overviewRequest($base . 'index.php?ansicht=alle&' . $invalidDirectory, '');
        overviewExpect(str_contains($badDirectoryHeaders[0], '400') && str_contains($badDirectory,'role="alert"'),
            'Malformed directory parameters accepted or error status was emitted too late.');
    }
    [, $headers] = overviewRequest($base . 'login.php', 'overviewlogin', [
        'csrf' => $loginToken, 'login_name' => 'overview-admin', 'password' => $password,
    ]);
    overviewExpect(in_array('Location: admin-dashboard.php', $headers, true), 'Anmeldung führt nicht zum Dashboard.');
    [, $headers] = overviewRequest($base . 'login.php', 'overviewreviewlogin', [
        'csrf' => $loginToken, 'login_name' => 'reviewer', 'password' => 'overview-test-password',
    ]);
    overviewExpect(in_array('Location: admin-review.php', $headers, true), 'Prüfanmeldung führt nicht zur Prüfübersicht.');
    $process = proc_open(['node', $project . '/tests/fixtures/content-list-browser.cjs', $base, $root],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $browserPipes);
    overviewExpect(is_resource($process), 'Responsive content-list browser failed to start.');
    fclose($browserPipes[0]);
    $browserOutput = stream_get_contents($browserPipes[1]);
    $browserErrors = stream_get_contents($browserPipes[2]);
    fclose($browserPipes[1]); fclose($browserPipes[2]);
    $browserStatus = proc_close($process);
    fwrite(STDERR, $browserOutput);
    overviewExpect($browserStatus === 0, 'Responsive content-list regression: ' . $browserErrors);
    // Isolated aggregate counts for an old and a current day; no visitor records.
    $metricsDb=new PDO('sqlite:'.$state.DIRECTORY_SEPARATOR.'page-metrics.sqlite');
    $metricsDb->exec('CREATE TABLE page_hits(site_id TEXT,day TEXT,content_id TEXT,hits INTEGER,PRIMARY KEY(site_id,day,content_id)) WITHOUT ROWID; PRAGMA user_version=1');
    $metric=$metricsDb->prepare('INSERT INTO page_hits VALUES(?,?,?,?)');$metric->execute(['overview-test',gmdate('Y-m-d'),$alpha,2]);$metric->execute(['overview-test',gmdate('Y-m-d',time()-15*86400),$alpha,3]);$metric=$metricsDb=null;
    [$body, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Meine Feldaufgaben')
        && str_contains($body, 'Letzte Aktivitäten') && str_contains($body, 'Alpha neu')
        && str_contains($body, 'Gespeicherte Veröffentlichungstermine') && str_contains($body, '>Beta</a>'),
        'Admin-Dashboard unvollständig.');
    overviewExpect(str_contains($body, 'Meine Feldaufgaben (9)')
        && !str_contains($body, 'Fremde Aufgabe') && str_contains($body, '>Eigener Termin</a>')
        && str_contains($body, 'admin-media.php?alt=missing') && str_contains($body, 'Administration')
        && str_contains($body, 'admin.php#neuer-entwurf'),
        'Dashboard-Aufgabenlimit, Rollentrennung oder Schnellzugriff fehlerhaft.');
    $dashboardDocument = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dashboardDocument->loadHTML('<?xml encoding="UTF-8">' . $body);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $dashboardXpath = new DOMXPath($dashboardDocument);
    $dashboardTasks = $dashboardXpath->query('//article[h3[contains(., "Meine Feldaufgaben")]]/ul/li');
    $dashboardRecent = $dashboardXpath->query('//article[h3[contains(., "Zuletzt von mir bearbeitet")]]/ul/li');
    overviewExpect($dashboardTasks !== false && $dashboardTasks->length === 8
        && $dashboardRecent !== false && $dashboardRecent->length === 5,
        'Aufgaben oder zuletzt bearbeitete Inhalte überschreiten ihr Limit.');
    foreach (['draft' => '51', 'scheduled' => '2', 'published' => '0', 'archived' => '1'] as $status => $expectedCount) {
        $count = $dashboardXpath->query('//ul[contains(@class, "cms-dashboard-counts")]/li/a'
            . '[@href="admin-content.php?status=' . $status . '"]/strong');
        overviewExpect($count !== false && $count->length === 1 && $count->item(0)->textContent === $expectedCount,
            'Statuszahl oder Link zur Inhaltsliste ist fehlerhaft: ' . $status);
    }
    foreach (['admin-site-check.php', 'admin-site-portfolio.php', 'admin-content-update.php'] as $link) {
        overviewExpect(str_contains($body, $link), 'Adminnavigation verloren: ' . $link);
    }
    foreach ([
        ['Redaktion', 'admin-content.php', 'Inhalte'],
        ['Redaktion', 'admin-proposal.php', 'Vorschläge prüfen'],
        ['Redaktion', 'admin-workflow.php', 'Prüfungen'],
        ['Redaktion', 'admin-calendar.php', 'Redaktionskalender'],
        ['Website', 'admin-contact.php', 'Kontakt-Eingang'],
        ['Website', 'admin-site-portfolio.php', 'Website-Portfolio'],
        ['Verwaltung', 'admin-content-update.php', 'Inhaltspakete importieren'],
        ['Verwaltung', 'admin-legacy-drafts.php', 'Nicht überführte Altentwürfe'],
    ] as [$group, $href, $label]) {
        $links = $dashboardXpath->query('//nav[@aria-label="Redaktionsnavigation"]'
            . '/div[@data-cms-tab="' . $group . '"]/ul/li/a[@href="' . $href . '"]/span');
        overviewExpect($links !== false && $links->length === 1 && $links->item(0)->textContent === $label,
            'Navigationspunkt fehlt oder ist falsch zugeordnet: ' . $label);
    }
    overviewExpect($dashboardXpath->query('//nav[@aria-label="Redaktionsnavigation"]/div[@data-cms-tab="Redaktion"]/ul/li/a[@href="admin.php"]')->length === 0, 'Doppelter Editor-Menüpunkt');
    overviewExpect(!str_contains($body, 'Fremder Inhalt') && !str_contains($body, 'Gelöscht'), 'Dashboard überschreitet Inhaltsgrenzen.');
    overviewExpect(!str_contains($body,'Erhaltene Arbeitsentwürfe')&&!str_contains($body,'Altimport zu prüfen'),'Completed/empty historic migration must not clutter dashboard');
    overviewExpect(substr_count($body,'<h3>Seitenaufrufe</h3>')===1&&str_contains($body,'Letzte 7 Tage')&&str_contains($body,'Letzte 30 Tage')&&str_contains($body,'Top-Beiträge · 30 Tage'),'Single compact metrics card with both periods');
    foreach(['index.php?ansicht=alle','admin-content.php?status=draft','admin-content.php?status=scheduled','admin-workflow.php']as $target)overviewExpect(str_contains($body,'class="dashboard-kpi-link" href="'.$target.'"'),'Direct KPI action missing: '.$target);
    // An apparently resolved snapshot without proof still requires the exact legacy classification.
    $legacyFixture=new PDO('sqlite:'.$state.DIRECTORY_SEPARATOR.'content.sqlite');$draftId=str_repeat('6',32);
    $legacyFixture->prepare("INSERT INTO content_working_drafts(site_id,draft_id,legacy_namespace,legacy_source_id,content_id,base_version_id,snapshot_json,updated_at,conflict_marker,resolution_status) VALUES('overview-test',?,'audit-fixture','unproven',?,?,'{}','2025',NULL,'merge-resolved')")->execute([$draftId,$alpha,$alpha]);
    [$pendingBody]=overviewRequest($base.'admin-dashboard.php','overviewadmin');overviewExpect(str_contains($pendingBody,'Altimport zu prüfen')&&str_contains($pendingBody,'admin-legacy-drafts.php?status=open'),'Unproven legacy snapshot is not reported as open');
    [$editorPending]=overviewRequest($base.'admin-dashboard.php','overvieweditor');overviewExpect(!str_contains($editorPending,'Altimport zu prüfen'),'Legacy admin card exposed to editor');
    $legacyFixture->prepare('DELETE FROM content_working_drafts WHERE site_id=? AND draft_id=?')->execute(['overview-test',$draftId]);$legacyFixture=null;
    [$sevenBody]=overviewRequest($base.'admin-dashboard.php?metrics_days=7','overviewadmin');overviewExpect(str_contains($sevenBody,'Top-Beiträge · 7 Tage'),'Selected metrics timeframe not reflected');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(str_contains($body, 'Alpha neu') && !str_contains($body, 'Letzte Aktivitäten')
        && !str_contains($body, 'Meine Feldaufgaben') && !str_contains($body, 'admin-site-portfolio.php')
        && !str_contains($body, 'admin-content-update.php'), 'Redaktions-Dashboard zeigt falsche Inhalte.');
    overviewExpect(str_contains($body, '>Eigener Termin</a>') && !str_contains($body, '>Beta</a>')
        && str_contains($body, 'Redaktion') && str_contains($body, 'admin-media.php?alt=missing'),
        'Redaktion sieht fremde Termine oder eigene Termine und Aktionen fehlen.');
    $calendarMonth = (new DateTimeImmutable('@' . (time() + 86400)))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m');
    [$calendar, $headers] = overviewRequest($base . 'admin-calendar.php?monat=' . $calendarMonth, 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($calendar, 'Redaktionskalender')
        && str_contains($calendar, '>Beta</a>') && str_contains($calendar, 'preview.php?inhalt=' . $beta),
        'Adminkalender zeigt den gespeicherten Termin nicht.');
    [$calendar, $headers] = overviewRequest($base . 'admin-calendar.php?monat=' . $calendarMonth, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && !str_contains($calendar, '>Beta</a>'),
        'Die Redaktion sieht fremde Termine im Kalender.');
    $ownMonth = (new DateTimeImmutable('@' . (time() + 172800)))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m');
    [$calendar, $headers] = overviewRequest($base . 'admin-calendar.php?monat=' . $ownMonth, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && str_contains($calendar, '>Eigener Termin</a>'),
        'Der eigene gespeicherte Termin fehlt im Kalender.');
    [, $headers] = overviewRequest($base . 'admin-calendar.php?monat=2025-13', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '400'), 'Ein ungültiger Kalendermonat wurde akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-calendar.php', 'overviewreviewer');
    overviewExpect(str_contains($headers[0], '403'), 'Der Kalender wurde für die Prüfrolle freigegeben.');
    [$body, $headers] = overviewRequest($base . 'admin.php?bearbeiten=' . $alpha, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'id="edit-media"')
        && str_contains($body, 'data-media-picker-open hidden') && str_contains($body, 'data-media-picker')
        && str_contains($body, 'Testbild') && str_contains($body, 'sandbox data-live-preview-frame hidden'),
        'Medienauswahl im Editor fehlt oder ist ohne JavaScript nicht zugänglich.');
    overviewExpect(str_contains($body, 'data-editor-block-tools hidden')
        && str_contains($body, '<textarea id="edit-body" name="body"')
        && str_contains($body, 'type="button" data-editor-block-insert'),
        'Die Block-Einfügehilfe oder das weiterhin nutzbare Textfeld fehlt.');
    overviewExpect(str_contains($body, 'data-visual-blocks hidden')
        && str_contains($body, 'type="button" data-visual-toggle')
        && str_contains($body, 'type="button" data-visual-refresh hidden')
        && str_contains($body, 'type="button" data-visual-undo hidden'),
        'Die progressive Blockansicht oder ihre Steuerung fehlt im Editor.');
    $cms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $cms->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $cms->exec("UPDATE cms_instance SET sync_status = 'failed' WHERE site_id = 'overview-test'");
    $cms = null;
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin');
    overviewExpect(str_contains($body, 'Systemhinweise') && str_contains($body, 'Synchronisationsstatus meldet einen Fehler')
        && str_contains($body, 'admin-audit.php'), 'Admin sieht keinen handlungsorientierten Systemhinweis.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(!str_contains($body, 'Synchronisationsstatus meldet einen Fehler'),
        'Betriebshinweis ist für die Redaktion sichtbar.');
    $cms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $cms->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $cms->exec("UPDATE cms_instance SET sync_status = 'idle' WHERE site_id = 'overview-test'");
    $cms = null;
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewreviewer');
    overviewExpect(str_contains($headers[0], '403'), 'Dashboard wurde für die Prüfrolle unerwartet freigegeben.');
    [$body, $headers] = overviewRequest($base . 'admin-content.php?typ=post&status=draft&sprache=de', 'overviewadmin');
    overviewExpect(str_contains($body, 'index.php?ansicht=beitraege&amp;sprache=de')
        && str_contains($body, 'zeigt nur veröffentlichte Inhalte'),
        'Der öffentliche Link übernimmt Inhaltstyp und Sprache nicht.');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Alpha neu')
        && !str_contains($body, '>Beta</a>') && !str_contains($body, 'Fremder Inhalt'), 'Listenfilter oder Websitegrenze fehlerhaft.');
    overviewExpect(str_contains($body, 'href="admin.php#neuer-entwurf"')
        && str_contains($body, 'Meine zuletzt gespeicherten Entwürfe')
        && str_contains($body, 'Diese Woche geändert'), 'Schnellzugriff fehlt.');
    foreach (['' => 'alle', 'post' => 'beitraege', 'chronology' => 'chronik', 'place' => 'orte', 'topic' => 'themen'] as $type => $view) {
        [$linked] = overviewRequest($base . 'admin-content.php?typ=' . $type . '&sprache=en-US', 'overviewadmin');
        overviewExpect(str_contains($linked, 'href="index.php?ansicht=' . $view . '&amp;sprache=en-US"'),
            'Falsche öffentliche Übersicht oder Sprache für Typ ' . $type);
    }
    [$linked] = overviewRequest($base . 'admin-content.php?typ=post&sprache=de-Latn', 'overviewadmin');
    overviewExpect(str_contains($linked, 'href="index.php?ansicht=beitraege"'),
        'Ungültige öffentliche Sprache wurde an den Übersichtslink weitergegeben.');
    [$linked] = overviewRequest($base . 'admin-content.php?typ=post&sprache=', 'overviewadmin');
    overviewExpect(str_contains($linked, 'href="index.php?ansicht=beitraege&amp;sprache="'),
        'Die Auswahl aller Sprachen geht auf dem öffentlichen Link verloren.');
    [$linked] = overviewRequest($base . 'admin-content.php?typ=page', 'overviewadmin');
    overviewExpect(!str_contains($linked, 'Passende öffentliche Übersicht öffnen'),
        'Für einen Typ ohne öffentliche Übersicht wurde ein irreführender Link angezeigt.');
    [$body] = overviewRequest($base . 'admin-content.php?typ=post&status=draft&sprache=de&seite=2&ansicht=karten'
        . '&sortierung=title&richtung=asc', 'overviewadmin');
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $body);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $chips = $xpath->query('//nav[@aria-label="Aktive Filter"]/a');
    overviewExpect($chips !== false && $chips->length === 3, 'Aktive Filter werden nicht einzeln angezeigt.');
    $statusChip = $xpath->query('//nav[@aria-label="Aktive Filter"]/a[starts-with(@aria-label, "Status:")]');
    overviewExpect($statusChip !== false && $statusChip->length === 1, 'Statusfilter-Chip fehlt.');
    parse_str((string) parse_url($statusChip->item(0)->getAttribute('href'), PHP_URL_QUERY), $remaining);
    overviewExpect(($remaining['status'] ?? null) === '' && ($remaining['typ'] ?? null) === 'post'
        && ($remaining['sprache'] ?? null) === 'de' && ($remaining['seite'] ?? null) === '1'
        && ($remaining['ansicht'] ?? null) === 'karten' && ($remaining['richtung'] ?? null) === 'asc',
        'Filter entfernen verändert weitere Filter oder die Ansicht.');
    $preset = $xpath->query('//nav[@aria-label="Schnellfilter"]/a[starts-with(text(), "Meine zuletzt")]');
    overviewExpect($preset !== false && $preset->length === 1, 'Entwurfs-Schnellfilter fehlt.');
    parse_str((string) parse_url($preset->item(0)->getAttribute('href'), PHP_URL_QUERY), $presetParams);
    overviewExpect(($presetParams['typ'] ?? null) === 'post' && ($presetParams['status'] ?? null) === 'draft'
        && ($presetParams['meine'] ?? null) === '1' && ($presetParams['sprache'] ?? null) === ''
        && ($presetParams['seite'] ?? null) === '1' && ($presetParams['ansicht'] ?? null) === 'karten',
        'Schnellfilter setzt unpassende Filter nicht zurück.');
    [$body] = overviewRequest($base . 'admin-content.php?typ=collection', 'overviewadmin');
    overviewExpect(str_contains($body, 'Noch keine Inhalte dieses Typs vorhanden.')
        && str_contains($body, 'admin.php#neuer-entwurf'), 'Leerzustand für Inhaltstyp fehlt.');
    [$body] = overviewRequest($base . 'admin-content.php?status=archived', 'overviewadmin');
    overviewExpect(str_contains($body, '○') && str_contains($body, 'Archiviert'), 'Statussymbol fehlt.');
    foreach (['post', 'topic'] as $type) {
        [$body] = overviewRequest($base . 'admin-content.php?typ=' . $type, 'overviewadmin');
        overviewExpect(str_contains($body, 'admin-content-trash.php?typ=' . $type)
            && str_contains($body, 'status=archived'), 'Archiv- oder Papierkorbzugang für ' . $type . ' fehlt.');
        [$trashBody, $trashHeaders] = overviewRequest($base . 'admin-content-trash.php?typ=' . $type, 'overviewadmin');
        overviewExpect(str_contains($trashHeaders[0], '200') && str_contains($trashBody, 'Papierkorb nach Inhaltstyp')
            && str_contains($trashBody, 'admin-content.php?typ=' . $type),
            'Der typenbezogene Papierkorb ist nicht erreichbar.');
    }
    [$body] = overviewRequest($base . 'admin-content.php?von=2025-01-02&bis=2025-01-02', 'overviewadmin');
    overviewExpect(str_contains($body, 'Alpha neu') && str_contains($body, '>Beta</a>'),
        'Datumsfilter berücksichtigen nicht die lokale Tagesgrenze.');
    [$body] = overviewRequest($base . 'admin-content.php?suche=Zusatz', 'overviewadmin');
    overviewExpect(str_contains($body, 'Mehr als 50 Treffer'), 'Hinweis für viele Suchtreffer fehlt.');
    [$body] = overviewRequest($base . 'admin-content.php?suche=Admin%20Test&ansicht=karten', 'overviewadmin');
    overviewExpect(str_contains($body, 'Alpha neu') && str_contains($body, 'Beta'), 'Suche nach Bearbeiter fehlgeschlagen.');
    [$body] = overviewRequest($base . 'admin-content.php?meine=1', 'overvieweditor');
    overviewExpect(!str_contains($body, 'Alpha neu'), 'Filter für letzte eigene Fassungen ist ungenau.');
    [$body] = overviewRequest($base . 'admin-content.php?meine=1&autor=' . $users['editor']['user_id'], 'overviewadmin');
    overviewExpect(str_contains($body, 'Keine Ergebnisse für diese Filter'), 'Kombinierte Bearbeiterfilter sind ungenau.');
    [$body] = overviewRequest($base . 'admin-content.php?anzahl=25&seite=2&typ=chapter', 'overviewadmin');
    overviewExpect(str_contains($body, 'Seite 2 von 3') && str_contains($body, 'Zurück')
        && str_contains($body, 'Weiter'), 'Seitenwechsel oder Filtererhalt fehlgeschlagen.');
    [$body] = overviewRequest($base . 'admin-content.php?typ=post&sortierung=title&richtung=asc', 'overviewadmin');
    overviewExpect(str_contains($body, 'aria-sort="ascending"'), 'Sortierrichtung ist nicht zugänglich.');
    [, $headers] = overviewRequest($base . 'admin-content.php', 'overviewreviewer');
    overviewExpect(str_contains($headers[0], '403'), 'Inhaltsliste wurde für die Prüfrolle unerwartet freigegeben.');
    [, $headers] = overviewRequest($base . 'admin-content.php?status%5B%5D=draft', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '400'), 'Ungültige Filter werden nicht zurückgewiesen.');
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'none');
    overviewExpect(str_contains($headers[0], '303'), 'Dashboard ist anonym erreichbar.');

    $request = ['csrf' => 'overview-csrf-token', 'action' => 'request', 'content' => $alpha,
        'version' => str_repeat('e', 32)];
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', array_replace($request, ['csrf' => 'wrong']));
    overviewExpect(str_contains($headers[0], '403'), 'Prüfanfrage ohne CSRF-Schutz akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $request);
    overviewExpect(str_contains($headers[0], '303'), 'Prüfanfrage wurde nicht gespeichert: ' . implode(' | ', $headers));
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $request);
    overviewExpect(str_contains($headers[0], '400'), 'Doppelte offene Prüfanfrage akzeptiert.');
    $workflow = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite');
    $workflow->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $reviewId = $workflow->query("SELECT review_id FROM review_requests WHERE status = 'pending'")->fetchColumn();
    $adminNotification = $workflow->query("SELECT notification_id FROM workflow_notifications WHERE kind = 'requested'")->fetchColumn();
    overviewExpect(is_string($reviewId) && is_string($adminNotification), 'Prüfanfrage oder Adminbenachrichtigung fehlt.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin');
    overviewExpect(str_contains($body, 'Freigabe-Queue (1)') && str_contains($body, '1 ungelesen')
        && str_contains($body, 'Änderungen anfordern'), 'Dashboard zeigt Prüfanfrage oder Schnellaktionen nicht.');
    $workflow->prepare('UPDATE review_requests SET requested_at = ? WHERE review_id = ?')
        ->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 73 * 3600), $reviewId]);
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin');
    overviewExpect(str_contains($body, 'cms-review-wait--critical'), 'Lange offene Prüfung wird nicht hervorgehoben.');
    [$body] = overviewRequest($base . 'admin-review.php', 'overviewreviewer');
    overviewExpect(str_contains($body, 'Offene Prüfanfragen (1)') && str_contains($body, 'Alpha neu')
        && !str_contains($body, 'Änderungen anfordern'), 'Lesender Prüfzugang zeigt die Queue oder Berechtigungen falsch.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewreviewer',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $reviewId]);
    overviewExpect(str_contains($headers[0], '403'), 'Prüfzugang durfte eine Entscheidung ausführen.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $reviewId]);
    overviewExpect(str_contains($headers[0], '400'), 'Redaktion durfte eine Prüfentscheidung treffen.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        ['csrf' => 'overview-csrf-token', 'action' => 'read', 'notification' => $adminNotification]);
    overviewExpect(str_contains($headers[0], '400'), 'Fremde Benachrichtigung konnte gelesen werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'changes_requested', 'review' => $reviewId]);
    overviewExpect(str_contains($headers[0], '400'), 'Änderungswunsch ohne Kommentar akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php?review=' . $reviewId, 'overviewcolleague');
    overviewExpect(str_contains($headers[0], '404'), 'Fremde Prüfanfrage war vor einer Erwähnung zugänglich.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $reviewId, 'comment' => '@reviewer']);
    overviewExpect(str_contains($headers[0], '400'), 'Die lesende Prüfrolle konnte unzulässig erwähnt werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $reviewId, 'comment' => '@unbekannt']);
    overviewExpect(str_contains($headers[0], '400'), 'Eine unbekannte Erwähnung wurde akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $reviewId,
            'comment' => 'Geprüft: test@example.com @colleague @colleague']);
    overviewExpect(str_contains($headers[0], '303'), 'Prüfentscheidung wurde nicht gespeichert.');
    [$body, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewcolleague');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'In Prüfung erwähnt')
        && str_contains($body, $reviewId), 'Benachrichtigung über Erwähnung fehlt.');
    [$body, $headers] = overviewRequest($base . 'admin-workflow.php?review=' . $reviewId, 'overviewcolleague');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, '@colleague')
        && !str_contains($body, 'value="approved">Fassung freigeben'), 'Erwähnung erlaubt keinen lesenden Zugriff.');
    $mentionQuery = $workflow->prepare("SELECT COUNT(*) FROM workflow_notifications WHERE review_id = ? AND user_id = ? AND kind = 'mentioned'");
    $mentionQuery->execute([$reviewId, $colleagueId]);
    overviewExpect((int) $mentionQuery->fetchColumn() === 1, 'Mehrfache Erwähnung erzeugte doppelte Benachrichtigungen.');
    $mentionQuery->closeCursor();
    $mentionQuery = null;
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $reviewId]);
    overviewExpect(str_contains($headers[0], '400'), 'Erneute Entscheidung für abgeschlossene Anfrage akzeptiert.');
    [$body] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor');
    overviewExpect(str_contains($body, 'Fassung freigegeben') && str_contains($body, 'Geprüft'),
        'Entscheidung und Kommentar fehlen für die anfragende Person.');
    [$body, $headers] = overviewRequest($base . 'admin-workflow.php?review=' . $reviewId, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Geprüft')
        && str_contains($body, 'Angefragte Fassung ansehen'), 'Benachrichtigung öffnet die Prüfentscheidung nicht.');
    $editorNotification = $workflow->query("SELECT notification_id FROM workflow_notifications WHERE kind = 'approved'")->fetchColumn();
    overviewExpect(is_string($editorNotification), 'Benachrichtigung über Entscheidung fehlt.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        ['csrf' => 'overview-csrf-token', 'action' => 'read', 'notification' => $editorNotification]);
    overviewExpect(str_contains($headers[0], '303'), 'Eigene Benachrichtigung konnte nicht gelesen werden.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(!str_contains($body, '1 ungelesen'), 'Gelesene Benachrichtigung blieb ungelesen.');
    $checkContent = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    overviewExpect($checkContent->query("SELECT lifecycle FROM content_versions WHERE version_id = '" . str_repeat('e', 32) . "'")->fetchColumn() === 'draft',
        'Prüfentscheidung hat eine Fassung veröffentlicht.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $request);
    overviewExpect(str_contains($headers[0], '303'), 'Neue Prüfanfrage konnte nicht angelegt werden.');
    $staleReview = $workflow->query("SELECT review_id FROM review_requests WHERE status = 'pending'")->fetchColumn();
    $newVersion = str_repeat('6', 32);
    $checkContent->exec("INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, "
        . "title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) "
        . "SELECT site_id, '$newVersion', content_id, 3, role_key, template_key, title, slug, language, body_format, "
        . "body_json, metadata_json, lifecycle, schema_version, created_by, '2026-01-01T10:00:00Z' "
        . "FROM content_versions WHERE version_id = '" . str_repeat('e', 32) . "'");
    $checkContent = null;
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $staleReview]);
    overviewExpect(str_contains($headers[0], '400'), 'Veraltete Fassung konnte freigegeben werden.');
    [$body] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin');
    overviewExpect(str_contains($body, 'Fassung ist nicht mehr aktuell'), 'Veraltete Prüfanfrage wurde nicht angezeigt.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        ['csrf' => 'overview-csrf-token', 'action' => 'withdrawn', 'review' => $staleReview]);
    overviewExpect(str_contains($headers[0], '303'), 'Veraltete Prüfanfrage konnte nicht zurückgezogen werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', array_replace($request, ['version' => $newVersion]));
    overviewExpect(str_contains($headers[0], '303'), 'Aktualisierte Fassung konnte nicht erneut angefragt werden.');
    $changesReview = $workflow->query("SELECT review_id FROM review_requests WHERE status = 'pending'")->fetchColumn();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin',
        ['csrf' => 'overview-csrf-token', 'action' => 'changes_requested', 'review' => $changesReview,
            'comment' => 'Bitte <script> ändern']);
    overviewExpect(str_contains($headers[0], '303'), 'Änderungswunsch konnte nicht gespeichert werden.');
    [$body] = overviewRequest($base . 'admin-workflow.php?review=' . $changesReview, 'overvieweditor');
    overviewExpect(str_contains($body, 'Änderungen angefordert') && str_contains($body, 'Bitte &lt;script&gt; ändern')
        && !str_contains($body, 'Bitte <script> ändern'), 'Änderungswunsch fehlt oder wird unsicher dargestellt.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', array_replace($request, ['version' => $newVersion]));
    overviewExpect(str_contains($headers[0], '303'), 'Erneute Prüfung nach Änderungswunsch nicht möglich.');
    $insertNotification = $workflow->prepare("INSERT INTO workflow_notifications "
        . "(site_id, notification_id, user_id, review_id, kind, created_at) VALUES "
        . "('overview-test', ?, ?, ?, 'requested', '2020-01-01T00:00:00Z')");
    for ($i = 1; $i <= 51; $i++) {
        $insertNotification->execute([sprintf('%032x', $i + 3000), $admin['user_id'], $reviewId]);
    }
    $insertNotification = null;
    $workflow = null;
    [$body] = overviewRequest($base . 'admin-workflow.php?notification_page=2', 'overviewadmin');
    overviewExpect(str_contains($body, 'aria-label="Benachrichtigungsseiten"')
        && str_contains($body, 'Seite 2 von 2'), 'Ältere Benachrichtigungen sind nicht erreichbar.');

    $settings = ['csrf' => 'overview-csrf-token', 'action' => 'preferences',
        'visible' => ['queue', 'status'],
        'position' => ['queue' => '1', 'status' => '2', 'tasks' => '3', 'recent' => '4',
            'schedule' => '5', 'activity' => '6', 'quick' => '7', 'metrics' => '8']];
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin', $settings);
    overviewExpect(str_contains($headers[0], '303'), 'Dashboard-Einstellungen konnten nicht gespeichert werden.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overviewadminsecond');
    overviewExpect(str_contains($body, 'Freigabe-Queue (1)') && str_contains($body, 'Fassungsstatus')
        && strpos($body, '<h3>Freigabe-Queue') < strpos($body, '<h3>Fassungsstatus')
        && !str_contains($body, '<h3>Meine Feldaufgaben') && !str_contains($body, '<h3>Letzte Aktivitäten') && !str_contains($body,'<h3>Seitenaufrufe'),
        'Dashboard-Einstellungen gelten nicht kontobezogen über Sitzungen hinweg.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(str_contains($body, '<h3>Zuletzt von mir bearbeitet'), 'Dashboard-Einstellungen wirken auf ein anderes Konto.');
    $settings['position']['tasks'] = '1';
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin', $settings);
    overviewExpect(str_contains($headers[0], '400'), 'Doppelte Dashboard-Positionen wurden akzeptiert.');
    $roleSettings = ['csrf' => 'overview-csrf-token', 'action' => 'role_preferences', 'role' => 'editor',
        'visible' => ['queue', 'status'],
        'position' => ['queue' => '1', 'status' => '2', 'recent' => '3', 'schedule' => '4', 'quick' => '5']];
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor', $roleSettings);
    overviewExpect(str_contains($headers[0], '400'), 'Redaktion durfte Organisationsvorgaben ändern.');
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin', $roleSettings);
    overviewExpect(str_contains($headers[0], '303'), 'Admin konnte Organisationsvorgaben nicht speichern.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(!str_contains($body, '<h3>Zuletzt von mir bearbeitet') && str_contains($body, '<h3>Fassungsstatus'),
        'Rollenvorgabe wirkt nicht für Konten ohne eigene Einstellungen.');
    $editorSettings = ['csrf' => 'overview-csrf-token', 'action' => 'preferences', 'visible' => ['recent'],
        'position' => ['recent' => '1', 'queue' => '2', 'schedule' => '3', 'status' => '4', 'quick' => '5']];
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor', $editorSettings);
    overviewExpect(str_contains($headers[0], '303'), 'Eigene Redaktionseinstellungen konnten nicht gespeichert werden.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(str_contains($body, '<h3>Zuletzt von mir bearbeitet') && !str_contains($body, '<h3>Fassungsstatus'),
        'Eigene Einstellungen überschreiben die Rollenvorgabe nicht.');
    [, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor',
        ['csrf' => 'overview-csrf-token', 'action' => 'reset_preferences']);
    overviewExpect(str_contains($headers[0], '303'), 'Dashboard konnte nicht auf die Rollenvorgabe zurückgesetzt werden.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overvieweditor');
    overviewExpect(!str_contains($body, '<h3>Zuletzt von mir bearbeitet') && str_contains($body, '<h3>Fassungsstatus'),
        'Rollenvorgabe gilt nach dem Zurücksetzen nicht.');
    $workflow = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite');
    $workflow->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $workflow->exec('DROP TABLE dashboard_role_preferences');
    $workflow->exec('DROP TRIGGER review_request_set_order');
    $workflow->exec('DROP INDEX review_request_order');
    $workflow->exec('DROP INDEX review_assignee');
    $workflow->exec('ALTER TABLE review_requests DROP COLUMN assigned_to');
    $workflow->exec('ALTER TABLE review_requests DROP COLUMN request_order');
    $workflow->exec('PRAGMA user_version = 1');
    $workflow = null;
    [$body, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewadminsecond');
    overviewExpect(str_contains($headers[0], '200') && !str_contains($body, '<h3>Meine Feldaufgaben'),
        'Migration des Redaktionsablaufs hat eigene Einstellungen verloren: ' . implode(' | ', $headers)
            . ' tasks=' . (str_contains($body, '<h3>Meine Feldaufgaben') ? 'sichtbar' : 'verborgen'));
    $workflow = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite');
    overviewExpect((int) $workflow->query('PRAGMA user_version')->fetchColumn() === 4,
        'Redaktionsablauf wurde nicht auf Schema 4 migriert.');
    overviewExpect((int) $workflow->query('SELECT COUNT(*) FROM review_requests WHERE request_order IS NULL')->fetchColumn() === 0,
        'Bestehende Prüfanfragen haben bei der Migration keine Reihenfolge erhalten.');
    $insertReview = $workflow->prepare("INSERT INTO review_requests "
        . "(site_id, review_id, content_id, version_id, requested_by, requested_at, status) "
        . "VALUES ('overview-test', ?, ?, ?, ?, '2020-01-01T00:00:00Z', 'pending')");
    for ($i = 1; $i <= 5; $i++) {
        $id = sprintf('%032x', $i);
        $insertReview->execute([sprintf('%032x', $i + 4000), $id, $id, $users['editor']['user_id']]);
    }
    $insertReview = null;
    $workflow = null;
    [$body, $headers] = overviewRequest($base . 'admin-review.php?review_page=2&suche=Alpha', 'overviewreviewer');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Offene Prüfanfragen (6)')
        && str_contains($body, 'Seite 2 von 2') && str_contains($body, 'review_page=1'),
        'Lesende Prüfansicht erreicht nicht alle offenen Anfragen.');
    $workflow = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite');
    $workflow->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $insertReview = $workflow->prepare("INSERT INTO review_requests "
        . "(site_id, review_id, content_id, version_id, requested_by, requested_at, status) "
        . "VALUES ('overview-test', ?, ?, ?, ?, '2020-01-01T00:00:00Z', 'pending')");
    $otherReview = str_repeat('5', 32);
    $otherContent = sprintf('%032x', 6);
    $insertReview->execute([$otherReview, $otherContent, $otherContent, $admin['user_id']]);
    $deletedReview = str_repeat('4', 32);
    $insertReview->execute([$deletedReview, $deleted, $deleted, $admin['user_id']]);
    $insertReview = $workflow = null;
    [$body] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor');
    overviewExpect(!str_contains($body, '<h3>Zusatz 06</h3>'),
        'Redaktion sieht fremde Prüfanfragen.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php?review=' . $otherReview, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '404'), 'Redaktion konnte fremde Prüfanfrage direkt abrufen.');
    [$body] = overviewRequest($base . 'admin-workflow.php?review=' . $deletedReview, 'overviewadmin');
    overviewExpect(str_contains($body, 'Inhalt nicht verfügbar') && !str_contains($body, '>Gelöscht</'),
        'Gelöschter Inhalt wurde in der Prüfübersicht offengelegt.');
    $workflowPath = $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite';
    overviewExpect(rename($workflowPath, $workflowPath . '.test-backup'), 'Testdatenbank konnte nicht isoliert werden.');
    try {
        $brokenWorkflow = new PDO('sqlite:' . $workflowPath);
        $brokenWorkflow->exec('PRAGMA user_version = 999');
        $brokenWorkflow = null;
        [$body, $headers] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin');
        overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Prüfanfragen und Dashboard-Einstellungen sind nicht verfügbar')
            && str_contains($body, '<h3>Meine Feldaufgaben') && str_contains($body, 'Erneut laden'),
            'Dashboard isoliert einen Fehler im Redaktionsablauf nicht.');
        [$body, $headers] = overviewRequest($base . 'admin-review.php', 'overviewreviewer');
        overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Die Prüfanfragen konnten nicht geladen werden')
            && str_contains($body, 'Inhalte suchen'), 'Prüfübersicht bleibt bei Workflowfehler nicht benutzbar.');
    } finally {
        if (is_file($workflowPath)) {
            unlink($workflowPath);
        }
        rename($workflowPath . '.test-backup', $workflowPath);
    }

    $bulkDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $bulkDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $bulkIds = [str_repeat('c1', 16), str_repeat('c2', 16)];
    foreach ($bulkIds as $index => $id) {
        $bulkDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
            ->execute(['overview-test', $id, '2025-01-01T10:00:00Z', $admin['user_id']]);
        $bulkDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
            . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . "VALUES (?, ?, ?, 1, 'page', 'default', ?, ?, 'de', 'plain', "
            . "'\"Testinhalt\"', '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
            ->execute(['overview-test', str_repeat($index === 0 ? 'c3' : 'c4', 16), $id,
                'Masseninhalt ' . $index, 'masseninhalt-' . $index, $admin['user_id']]);
    }
    $bulkForm = ['csrf' => 'overview-csrf-token', 'action' => 'publish', 'confirm' => '1',
        'content' => [$bulkIds[0] . ':1', $bulkIds[1] . ':2']];
    foreach (['tabelle', 'karten'] as $view) {
        [$body] = overviewRequest($base . 'admin-content.php?suche=Masseninhalt&ansicht=' . $view, 'overviewadmin');
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $body);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($document);
        $selection = $xpath->query('//form[@action="admin-content-bulk.php"]//input[@name="content[]"]');
        overviewExpect($selection !== false && $selection->length === 2,
            'Massenauswahl fehlt in der Ansicht ' . $view . '.');
        overviewExpect($xpath->query('//form//form')->length === 0, 'Verschachtelte Formulare in der Inhaltsliste.');
        overviewExpect($xpath->query('//form[@action="admin-content-bulk.php"]//option[@value="language"]')->length === 1,
            'Sprachzuweisung fehlt in der Ansicht ' . $view . '.');
        overviewExpect($xpath->query('//form[@action="admin-content-bulk.php"]//option[@value="repair-headings"]')->length === 1,
            'Überschriftenkorrektur fehlt in der Ansicht ' . $view . '.');
    }
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewreviewer', $bulkForm);
    overviewExpect(str_contains($headers[0], '403'), 'Die Prüfrolle konnte eine Massenveröffentlichung ausführen.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', array_replace($bulkForm, ['csrf' => 'wrong']));
    overviewExpect(str_contains($headers[0], '403'), 'Massenveröffentlichung ohne gültigen CSRF-Schutz akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', array_diff_key($bulkForm, ['confirm' => true]));
    overviewExpect(str_contains($headers[0], '400'), 'Massenveröffentlichung ohne Bestätigung war möglich.');
    [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', $bulkForm);
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, $bulkIds[0])
        && str_contains($body, 'Veröffentlicht') && str_contains($body, $bulkIds[1])
        && str_contains($body, 'Nicht veröffentlicht'), 'Einzelergebnisse der Massenveröffentlichung fehlen.');
    overviewExpect((int) $bulkDb->query("SELECT COUNT(*) FROM content_publications WHERE content_id = '"
        . $bulkIds[0] . "'")->fetchColumn() === 1
        && (int) $bulkDb->query("SELECT COUNT(*) FROM content_publications WHERE content_id = '"
            . $bulkIds[1] . "'")->fetchColumn() === 0, 'Massenveröffentlichung ignorierte eine veraltete Fassung.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($bulkForm, ['content' => [$bulkIds[1] . ':1', $bulkIds[1] . ':1']]));
    overviewExpect(str_contains($headers[0], '400'), 'Doppelte Inhalte in der Massenauswahl wurden akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($bulkForm, ['content' => [$bulkIds[1] . ':2147483647']]));
    overviewExpect(str_contains($headers[0], '400'), 'Eine ungültige Fassungsnummer wurde akzeptiert.');
    $repairId = str_repeat('c5', 16);
    $bulkDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
        ->execute(['overview-test', $repairId, '2025-01-01T10:00:00Z', $admin['user_id']]);
    $bulkDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES (?, ?, ?, 1, 'page', 'default', 'Korrektur', 'korrektur', 'de', 'structured', ?, '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
        ->execute(['overview-test', str_repeat('c6', 16), $repairId,
            json_encode("## Abschnitt\n\n## Zweiter", JSON_THROW_ON_ERROR), $admin['user_id']]);
    $repairForm = ['csrf' => 'overview-csrf-token', 'action' => 'repair-headings', 'confirm' => '1',
        'content' => [$repairId . ':1']];
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewreviewer', $repairForm);
    overviewExpect(str_contains($headers[0], '403'), 'Die Prüfrolle konnte Überschriften ändern.');
    [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', $repairForm);
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Überschriften korrigiert')
        && (int) $bulkDb->query("SELECT MAX(version_no) FROM content_versions WHERE content_id = '$repairId'")->fetchColumn() === 2
        && (int) $bulkDb->query("SELECT COUNT(*) FROM content_publications WHERE content_id = '$repairId'")->fetchColumn() === 0,
        'Die Überschriftenkorrektur erstellte keine Entwurfsfassung oder veröffentlichte sie.');
    [$body] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', $repairForm);
    overviewExpect(str_contains($body, 'Nicht geändert'),
        'Eine veraltete Fassung konnte erneut korrigiert werden.');
    $bulkDb = null;
    $assignedRequest = ['csrf' => 'overview-csrf-token', 'action' => 'request', 'content' => $bulkIds[1],
        'version' => str_repeat('c4', 16), 'assignee' => $admin['user_id']];
    [$body, $headers] = overviewRequest($base . 'admin-workflow.php?content=' . $bulkIds[1]
        . '&version=' . str_repeat('c4', 16), 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Prüfung zuweisen')
        && str_contains($body, $admin['user_id']), 'Auswahl der prüfenden Person fehlt.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        array_replace($assignedRequest, ['assignee' => $users['reviewer']['user_id']]));
    overviewExpect(str_contains($headers[0], '400'), 'Ein nicht entscheidungsberechtigtes Konto konnte zugewiesen werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $assignedRequest);
    overviewExpect(str_contains($headers[0], '303'), 'Persönliche Prüfzuweisung konnte nicht angelegt werden.');
    [$body, $headers] = overviewRequest($base . 'admin-workflow.php?assigned=1', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Mir zugewiesene Prüfungen (1)')
        && str_contains($body, 'Masseninhalt 1'), 'Zugewiesene Prüfung fehlt in der persönlichen Ansicht.');
    [$body] = overviewRequest($base . 'admin-dashboard.php', 'overviewadmin');
    overviewExpect(str_contains($body, 'Mir zugewiesene Prüfungen (1)'), 'Persönliche Prüfungen fehlen im Dashboard.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php?assigned=1', 'overvieweditor');
    overviewExpect(str_contains($headers[0], '400'), 'Redaktion erhielt einen fremden Zuweisungsfilter.');
    $workflow = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite');
    $query = $workflow->prepare("SELECT review_id FROM review_requests WHERE content_id = ? AND status = 'pending'");
    $query->execute([$bulkIds[1]]);
    $assignedReview = $query->fetchColumn();
    overviewExpect(is_string($assignedReview), 'Zugewiesene Prüfanfrage fehlt.');
    $query = $workflow->prepare("SELECT COUNT(*) FROM workflow_notifications WHERE review_id = ? AND user_id = ? AND kind = 'assigned'");
    $query->execute([$assignedReview, $admin['user_id']]);
    overviewExpect((int) $query->fetchColumn() === 1, 'Benachrichtigung über Zuweisung fehlt.');
    $query->closeCursor();
    $query = null;
    $workflow = null;
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        ['csrf' => 'overview-csrf-token', 'action' => 'withdrawn', 'review' => $assignedReview]);
    overviewExpect(str_contains($headers[0], '303'), 'Zugewiesene Prüfung konnte nicht zurückgezogen werden.');

    $bulkDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $bulkDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $bulkDb->prepare("INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status) "
        . "VALUES ('overview-test', ?, 'example', '\"Wert\"', 'complete')")->execute([str_repeat('c4', 16)]);
    $bulkDb->exec("INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, rights_status, created_at) "
        . "VALUES ('overview-test', 'bulk-media', 'bulk-media', 'image', 'image/jpeg', 'unknown', '2020')");
    $bulkDb->prepare("INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, "
        . "block_id, usage_role, sort_order, created_at) VALUES ('overview-test', 'bulk-usage', 'bulk-media', ?, ?, "
        . "'block', 'cover', 7, '2020')")->execute([$bulkIds[1], str_repeat('c4', 16)]);
    $languageForm = ['csrf' => 'overview-csrf-token', 'action' => 'language', 'confirm' => '1',
        'language' => 'en-US', 'content' => [$bulkIds[1] . ':1', $bulkIds[0] . ':2']];
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($languageForm, ['language' => 'en-us']));
    overviewExpect(str_contains($headers[0], '400'), 'Eine ungültige Sprachkennung wurde akzeptiert.');
    [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', $languageForm);
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Sprache zugewiesen; neue Entwurfsfassung 2')
        && str_contains($body, 'Nicht geändert:'), 'Sprachzuweisung oder Einzelresultate fehlen.');
    $query = $bulkDb->prepare('SELECT version_id, language, lifecycle FROM content_versions WHERE content_id = ? ORDER BY version_no');
    $query->execute([$bulkIds[1]]);
    $versions = $query->fetchAll(PDO::FETCH_ASSOC);
    $query->closeCursor();
    overviewExpect(count($versions) === 2 && $versions[0]['language'] === 'de' && $versions[1]['language'] === 'en-US'
        && $versions[1]['lifecycle'] === 'draft', 'Die Sprachzuweisung hat die Fassungshistorie nicht erhalten.');
    $query = $bulkDb->prepare('SELECT value_json FROM content_field_values WHERE version_id = ? AND field_key = ?');
    $query->execute([$versions[1]['version_id'], 'example']);
    overviewExpect($query->fetchColumn() === '"Wert"', 'Feldwerte wurden bei der Sprachzuweisung nicht übernommen.');
    $query->closeCursor();
    $query = $bulkDb->prepare('SELECT block_id, usage_role, sort_order FROM content_media_usages WHERE version_id = ?');
    $query->execute([$versions[1]['version_id']]);
    $usage = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    overviewExpect(is_array($usage) && $usage['block_id'] === 'block' && $usage['usage_role'] === 'cover'
        && (int) $usage['sort_order'] === 7, 'Medienzuordnungen wurden bei der Sprachzuweisung nicht erhalten.');
    $query = null;
    $bulkDb = null;
    [$body] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', $languageForm);
    overviewExpect(str_contains($body, 'Nicht geändert:'), 'Eine veraltete Fassung wurde erneut geändert.');

    $languageId = str_repeat('de', 16);
    $languageVersion = str_repeat('ef', 16);
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $languageDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $languageDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) '
        . "VALUES ('overview-test', ?, '2020', ?)")->execute([$languageId, $users['editor']['user_id']]);
    $languageDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, '
        . 'schema_version, created_by, created_at) SELECT site_id, ?, ?, 1, role_key, template_key, title, '
        . "'sprache-editor', summary, 'de', body_format, body_json, metadata_json, 'draft', schema_version, created_by, created_at "
        . 'FROM content_versions WHERE site_id = ? AND version_id = ?')
        ->execute([$languageVersion, $languageId, 'overview-test', str_repeat('c4', 16)]);
    $languageDb = null;
    [$body, $headers] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Sprache als Entwurf ändern')
        && str_contains($body, 'value="de" pattern='), 'Die Sprachänderung fehlt im Editor.');
    $editorLanguage = ['csrf' => 'overview-csrf-token', 'action' => 'change-language',
        'content_id' => $languageId, 'version_no' => '1', 'language' => 'fr'];
    [, $headers] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor',
        array_replace($editorLanguage, ['csrf' => 'ungueltig']));
    overviewExpect(str_contains($headers[0], '403'), 'Sprachänderung ohne gültigen CSRF-Schutz war möglich.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor',
        array_replace($editorLanguage, ['language' => 'fr-fr']));
    overviewExpect(str_contains($body, 'ungültig'), 'Eine ungültige Sprache im Editor wurde nicht zurückgewiesen.');
    [, $headers] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor', $editorLanguage);
    overviewExpect(str_contains($headers[0], '303'), 'Die Sprache konnte im Editor nicht geändert werden.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    overviewExpect(str_contains($body, '<dt>Sprache</dt><dd>fr</dd>')
        && str_contains($body, 'value="2"'), 'Die neue Entwurfsfassung oder Sprache fehlt.');
    [$body] = overviewRequest($base . 'admin.php?versionen=' . $languageId, 'overvieweditor');
    overviewExpect(str_contains($body, 'Sprache: de') && str_contains($body, 'Sprache: fr'),
        'Der Fassungsverlauf zeigt die jeweiligen Sprachen nicht.');
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $query = $languageDb->prepare('SELECT version_id FROM content_versions WHERE content_id = ? AND version_no = 2');
    $query->execute([$languageId]);
    $newLanguageVersion = $query->fetchColumn();
    $query = null;
    $languageDb = null;
    overviewExpect(is_string($newLanguageVersion), 'Die neue Sprachfassung fehlt.');
    [$body] = overviewRequest($base . 'admin.php?versionen=' . $languageId . '&version_a='
        . $languageVersion . '&version_b=' . $newLanguageVersion, 'overvieweditor');
    overviewExpect(str_contains($body, '<h4>Sprache</h4>') && str_contains($body, '<pre>de</pre>')
        && str_contains($body, '<pre>fr</pre>'), 'Der Fassungsvergleich zeigt die Sprachänderung nicht.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor', $editorLanguage);
    overviewExpect(str_contains($body, 'wurde geändert'), 'Eine veraltete Sprachänderung wurde akzeptiert.');

    $sameLanguageId = str_repeat('df', 16);
    $sameLanguageVersion = str_repeat('fa', 16);
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $languageDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) '
        . "VALUES ('overview-test', ?, '2020', ?)")->execute([$sameLanguageId, $users['editor']['user_id']]);
    $languageDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, '
        . 'schema_version, created_by, created_at) SELECT site_id, ?, ?, 1, role_key, template_key, title, '
        . "'sprache-identisch', summary, language, body_format, body_json, metadata_json, 'draft', schema_version, created_by, created_at "
        . 'FROM content_versions WHERE site_id = ? AND version_id = ?')
        ->execute([$sameLanguageVersion, $sameLanguageId, 'overview-test', $newLanguageVersion]);
    $languageDb = null;
    $translationForm = ['csrf' => 'overview-csrf-token', 'action' => 'add-relation', 'content_id' => $languageId,
        'target_content_id' => $bulkIds[1], 'relation_type' => 'translation-public'];
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    preg_match('/<select id="translation-target"[^>]*>(.*?)<\/select>/s', $body, $translationOptions);
    overviewExpect(isset($translationOptions[1])
        && preg_match('/<option value="' . preg_quote($bulkIds[1], '/') . '">[^<]* · en-US · /', $translationOptions[1]) === 1
        && !str_contains($translationOptions[1], 'value="' . $sameLanguageId . '"'),
        'Die Übersetzungsauswahl zeigt falsche Kandidaten oder keine Sprache.');
    [, $headers] = overviewRequest($base . 'admin.php', 'overvieweditor',
        array_replace($translationForm, ['content_id' => $sameLanguageId]));
    overviewExpect(str_contains($headers[0], '303'), 'Testbeziehung konnte nicht erstellt werden.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    preg_match('/<select id="translation-target"[^>]*>(.*?)<\/select>/s', $body, $translationOptions);
    overviewExpect(!isset($translationOptions[1])
        || !str_contains($translationOptions[1], 'value="' . $bulkIds[1] . '"'),
        'Eine auf der Gegenseite bereits belegte Sprache wurde angeboten.');
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $query = $languageDb->prepare("SELECT relation_id FROM content_relations WHERE from_content_id = ? AND relation_type = 'translation-public'");
    $query->execute([$sameLanguageId]);
    $conflictingTranslationId = $query->fetchColumn();
    $query = null;
    $languageDb = null;
    overviewExpect(is_string($conflictingTranslationId), 'Testbeziehung fehlt.');
    [, $headers] = overviewRequest($base . 'admin.php', 'overvieweditor', [
        'csrf' => 'overview-csrf-token', 'action' => 'remove-translation',
        'content_id' => $sameLanguageId, 'relation_id' => $conflictingTranslationId,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Testbeziehung konnte nicht entfernt werden.');
    [$body] = overviewRequest($base . 'admin.php', 'overvieweditor',
        array_replace($translationForm, ['target_content_id' => $sameLanguageId]));
    overviewExpect(str_contains($body, 'unterschiedlichen gültigen Sprachen'),
        'Inhalte gleicher Sprache wurden als Übersetzungen verknüpft.');
    [, $headers] = overviewRequest($base . 'admin.php', 'overvieweditor', $translationForm);
    overviewExpect(str_contains($headers[0], '303'), 'Eine Übersetzung konnte nicht verknüpft werden.');
    $otherGermanId = str_repeat('db', 16);
    $otherGermanVersion = str_repeat('fb', 16);
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $languageDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) '
        . "VALUES ('overview-test', ?, '2020', ?)")->execute([$otherGermanId, $users['editor']['user_id']]);
    $languageDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, '
        . 'schema_version, created_by, created_at) SELECT site_id, ?, ?, 1, role_key, template_key, title, '
        . "'sprache-weiteres-ziel', summary, 'en-US', body_format, body_json, metadata_json, 'draft', schema_version, created_by, created_at "
        . 'FROM content_versions WHERE site_id = ? AND version_id = ?')
        ->execute([$otherGermanVersion, $otherGermanId, 'overview-test', $newLanguageVersion]);
    $languageDb = null;
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    preg_match('/<select id="translation-target"[^>]*>(.*?)<\/select>/s', $body, $translationOptions);
    overviewExpect(!isset($translationOptions[1])
        || (!str_contains($translationOptions[1], 'value="' . $bulkIds[1] . '"')
            && !str_contains($translationOptions[1], 'value="' . $otherGermanId . '"')),
        'Eine bereits verknüpfte oder auf der Quellseite belegte Sprache wurde erneut angeboten.');
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $languageDb->prepare('DELETE FROM content_versions WHERE version_id = ?')->execute([$otherGermanVersion]);
    $languageDb->prepare('DELETE FROM content_items WHERE content_id = ?')->execute([$otherGermanId]);
    $languageDb = null;
    [$body] = overviewRequest($base . 'admin.php', 'overvieweditor', array_replace($translationForm, [
        'content_id' => $bulkIds[1], 'target_content_id' => $languageId,
    ]));
    overviewExpect(str_contains($body, 'bereits vorhanden'), 'Eine umgekehrte doppelte Verknüpfung wurde akzeptiert.');
    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $query = $languageDb->prepare("SELECT relation_id FROM content_relations WHERE from_content_id = ? AND relation_type = 'translation-public'");
    $query->execute([$languageId]);
    $translationId = $query->fetchColumn();
    $query = null;
    $languageDb = null;
    overviewExpect(is_string($translationId), 'Die Übersetzungsbeziehung fehlt.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $bulkIds[1], 'overvieweditor');
    overviewExpect(str_contains($body, 'Öffentliche Übersetzungen') && str_contains($body, $translationId),
        'Die Übersetzungsbeziehung ist nicht von beiden Seiten verwaltbar.');
    $removeTranslation = ['csrf' => 'overview-csrf-token', 'action' => 'remove-translation',
        'content_id' => $bulkIds[1], 'relation_id' => $translationId];
    [, $headers] = overviewRequest($base . 'admin.php', 'overvieweditor',
        array_replace($removeTranslation, ['csrf' => 'ungueltig']));
    overviewExpect(str_contains($headers[0], '403'), 'Übersetzung konnte ohne gültigen CSRF-Schutz entfernt werden.');
    [, $headers] = overviewRequest($base . 'admin.php', 'overvieweditor', $removeTranslation);
    overviewExpect(str_contains($headers[0], '303'), 'Die Übersetzungsbeziehung konnte nicht entfernt werden.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    overviewExpect(!str_contains($body, $translationId), 'Die entfernte Übersetzungsbeziehung blieb bestehen.');
    preg_match('/<select id="translation-target"[^>]*>(.*?)<\/select>/s', $body, $translationOptions);
    overviewExpect(isset($translationOptions[1])
        && str_contains($translationOptions[1], 'value="' . $bulkIds[1] . '"'),
        'Eine getrennte Übersetzung wurde nicht wieder zur Auswahl angeboten.');

    $languageDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $languageDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $languageDb->beginTransaction();
    $insertItem = $languageDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) '
        . "VALUES ('overview-test', ?, '2020', ?)");
    $insertVersion = $languageDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, '
        . "schema_version, created_by, created_at) SELECT site_id, ?, ?, 1, role_key, template_key, ?, ?, summary, 'it', "
        . "body_format, body_json, metadata_json, 'draft', schema_version, created_by, created_at "
        . 'FROM content_versions WHERE site_id = ? AND version_id = ?');
    $limitIds = [];
    for ($index = 0; $index <= 500; $index++) {
        $suffix = str_pad(dechex($index), 28, '0', STR_PAD_LEFT);
        $id = 'a19e' . $suffix;
        $version = 'b29e' . $suffix;
        $limitIds[] = [$id, $version];
        $insertItem->execute([$id, $users['editor']['user_id']]);
        $insertVersion->execute([$version, $id, sprintf('000 Übersetzung %04d', $index),
            sprintf('translation-limit-%04d', $index), 'overview-test', $newLanguageVersion]);
    }
    $languageDb->commit();
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $languageId, 'overvieweditor');
    preg_match('/<select id="translation-target"[^>]*>(.*?)<\/select>/s', $body, $translationOptions);
    overviewExpect(isset($translationOptions[1]) && substr_count($translationOptions[1], '<option ') === 500
        && str_contains($translationOptions[1], 'value="' . $limitIds[0][0] . '"')
        && str_contains($translationOptions[1], 'value="' . $limitIds[499][0] . '"')
        && !str_contains($translationOptions[1], 'value="' . $limitIds[500][0] . '"'),
        'Die Übersetzungsauswahl begrenzt oder sortiert die passenden Ziele nicht korrekt.');
    $languageDb->beginTransaction();
    $deleteVersion = $languageDb->prepare('DELETE FROM content_versions WHERE version_id = ?');
    $deleteItem = $languageDb->prepare('DELETE FROM content_items WHERE content_id = ?');
    foreach ($limitIds as [$id, $version]) {
        $deleteVersion->execute([$version]);
        $deleteItem->execute([$id]);
    }
    $languageDb->commit();
    $insertItem = $insertVersion = $deleteVersion = $deleteItem = null;
    $languageDb = null;

    $autoRequest = ['csrf' => 'overview-csrf-token', 'action' => 'read', 'content_id' => $bulkIds[1]];
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overviewreviewer', $autoRequest);
    overviewExpect(str_contains($headers[0], '403'), 'Die Prüfrolle konnte Editor-Sicherungen lesen.');
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor',
        array_replace($autoRequest, ['csrf' => 'wrong']));
    overviewExpect(str_contains($headers[0], '403'), 'Editor-Sicherung ohne CSRF-Schutz war möglich.');
    [$body, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $autoRequest);
    overviewExpect(str_contains($headers[0], '200') && json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'] === null
        && !file_exists($state . DIRECTORY_SEPARATOR . 'editor-autosave.sqlite'),
        'Lesen einer fehlenden Sicherung hat Daten angelegt.');
    $snapshot = json_encode(['version' => '2', 'fields' => [
        ['name' => 'title', 'kind' => 'text', 'value' => 'Ungespeicherter Titel'],
        ['name' => 'fields[example]', 'kind' => 'checkbox', 'value' => true],
        ['name' => 'media_ids[]', 'kind' => 'multiple', 'value' => ['a', 'b']],
    ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $saveAuto = array_replace($autoRequest, ['action' => 'save', 'version_no' => '2', 'snapshot' => $snapshot, 'revision' => '']);
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor',
        array_replace($saveAuto, ['snapshot' => '{"invalid":true}']));
    overviewExpect(str_contains($headers[0], '400'), 'Ungültige Editor-Sicherung wurde akzeptiert.');
    [$body, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $saveAuto);
    $savedAuto = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'];
    overviewExpect(str_contains($headers[0], '200') && is_array($savedAuto) && strlen($savedAuto['revision']) === 32,
        'Die Editor-Sicherung konnte nicht gespeichert werden.');
    [$body] = overviewRequest($base . 'admin-editor-autosave.php', 'overviewcolleague', $autoRequest);
    overviewExpect(json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'] === null,
        'Ein anderes Redaktionskonto konnte die Editor-Sicherung lesen.');
    [$body] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $autoRequest);
    $readAuto = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'];
    overviewExpect($readAuto['snapshot_json'] === $snapshot && $readAuto['revision'] === $savedAuto['revision'],
        'Die Editor-Sicherung wurde nicht unverändert gelesen.');
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $saveAuto);
    overviewExpect(str_contains($headers[0], '400'), 'Eine bestehende Sicherung wurde ohne Revision überschrieben.');
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor',
        array_replace($saveAuto, ['revision' => $savedAuto['revision'], 'version_no' => '1']));
    overviewExpect(str_contains($headers[0], '400'), 'Eine veraltete Inhaltsfassung wurde automatisch gesichert.');
    $deleteAuto = array_replace($autoRequest, ['action' => 'delete', 'revision' => $savedAuto['revision']]);
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor',
        array_replace($deleteAuto, ['revision' => str_repeat('f', 32)]));
    overviewExpect(str_contains($headers[0], '400'), 'Eine veraltete Sicherungsrevision konnte gelöscht werden.');
    [, $headers] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $deleteAuto);
    overviewExpect(str_contains($headers[0], '200'), 'Die Editor-Sicherung konnte nicht gelöscht werden.');
    [$body] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $autoRequest);
    overviewExpect(json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'] === null,
        'Die gelöschte Editor-Sicherung blieb lesbar.');
    [$body] = overviewRequest($base . 'admin-editor-autosave.php', 'overvieweditor', $saveAuto);
    $savedAuto = json_decode($body, true, 16, JSON_THROW_ON_ERROR)['data'];
    $autoDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $autoDb->prepare('UPDATE content_items SET deleted_at = ? WHERE site_id = ? AND content_id = ?')
        ->execute(['2025', 'overview-test', $bulkIds[1]]);
    $autoDb = null;
    [$body, $headers] = overviewRequest($base . 'admin-editor-saves.php', 'overvieweditor');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, $bulkIds[1]),
        'Eine Sicherung eines gelöschten Inhalts war nicht verwaltbar.');
    [, $headers] = overviewRequest($base . 'admin-editor-saves.php', 'overviewcolleague', [
        'csrf' => 'overview-csrf-token', 'confirm' => '1', 'content_id' => $bulkIds[1], 'revision' => $savedAuto['revision'],
    ]);
    overviewExpect(str_contains($headers[0], '400'), 'Ein anderes Konto konnte die Sicherung löschen.');
    [, $headers] = overviewRequest($base . 'admin-editor-saves.php', 'overvieweditor', [
        'csrf' => 'overview-csrf-token', 'confirm' => '1', 'content_id' => $bulkIds[1], 'revision' => $savedAuto['revision'],
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Eine Sicherung eines gelöschten Inhalts konnte nicht gelöscht werden.');
    $autoDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $autoDb->prepare('UPDATE content_items SET deleted_at = NULL WHERE site_id = ? AND content_id = ?')
        ->execute(['overview-test', $bulkIds[1]]);
    $autoDb = null;

    $faultIds = [str_repeat('ca', 16), str_repeat('cb', 16)];
    $faultDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $faultDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach ($faultIds as $index => $id) {
        $faultDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
            ->execute(['overview-test', $id, '2025-01-01T10:00:00Z', $admin['user_id']]);
        $faultDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
            . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
            . "VALUES (?, ?, ?, 1, 'page', 'default', ?, ?, 'de', 'plain', "
            . "'\"Testinhalt\"', '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
            ->execute(['overview-test', str_repeat($index === 0 ? 'cd' : 'ce', 16), $id,
                'Fehlerfall ' . $index, 'fehlerfall-' . $index, $admin['user_id']]);
    }
    $faultCms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $faultCms->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $faultCms->exec("CREATE TRIGGER test_bulk_audit_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'content.published' AND NEW.object_id = '" . $faultIds[0] . "' "
        . "BEGIN SELECT RAISE(FAIL, 'test audit failure'); END");
    try {
        [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', [
            'csrf' => 'overview-csrf-token', 'action' => 'publish', 'confirm' => '1',
            'content' => [$faultIds[0] . ':1', $faultIds[1] . ':1'],
        ]);
        overviewExpect(str_contains($headers[0], '503') && str_contains($body, 'Ergebnis nicht bestätigt')
            && str_contains($body, 'Nicht aufgeführte Inhalte wurden nicht bearbeitet'),
            'Ein technischer Fehler wurde nicht als mögliches Teilergebnis gemeldet.');
        $query = $faultDb->prepare('SELECT COUNT(*) FROM content_publications WHERE content_id = ?');
        $query->execute([$faultIds[0]]);
        $firstPublished = (int) $query->fetchColumn();
        $query->closeCursor();
        $query->execute([$faultIds[1]]);
        $secondPublished = (int) $query->fetchColumn();
        $query->closeCursor();
        overviewExpect($firstPublished === 1 && $secondPublished === 0,
            'Der Vorgang hielt bei einem nachgelagerten Auditfehler nicht korrekt an.');
    } finally {
        $faultCms->exec('DROP TRIGGER test_bulk_audit_failure');
        $query = null;
        $faultCms = null;
        $faultDb = null;
    }

    $archiveId = str_repeat('d1', 16);
    $archiveDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $archiveDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $archiveDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
        ->execute(['overview-test', $archiveId, '2025-01-01T10:00:00Z', $admin['user_id']]);
    $archiveVersion = $archiveDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES ('overview-test', ?, ?, ?, 'page', 'default', 'Archivtest', 'archivtest', 'de', 'plain', "
        . "'\"Archivinhalt\"', '{}', 'published', 1, ?, '2025-01-01T10:00:00Z')");
    $archivePublication = $archiveDb->prepare('INSERT INTO content_publications '
        . '(site_id, content_id, version_id, published_at, scheduled_at, route) VALUES (?, ?, ?, ?, ?, ?)');
    for ($i = 1; $i <= 3; $i++) {
        $id = str_repeat('d' . $i, 16);
        $archiveVersion->execute([$id, $archiveId, $i, $admin['user_id']]);
        $archivePublication->execute(['overview-test', $archiveId, $id,
            $i < 3 ? '2025-01-0' . $i . 'T10:00:00Z' : null,
            $i === 3 ? gmdate('Y-m-d\TH:i:s\Z', time() + 86400) : null, '/archivtest']);
    }
    $archiveDb->prepare("INSERT INTO content_field_values (site_id, version_id, field_key, value_json, value_status) "
        . "VALUES ('overview-test', ?, 'example', '\"Wert\"', 'complete')")->execute([str_repeat('d3', 16)]);
    $archiveDb->prepare("INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, "
        . "block_id, usage_role, sort_order, created_at) VALUES ('overview-test', 'archive-usage', 'bulk-media', ?, ?, "
        . "'block', 'cover', 7, '2020')")->execute([$archiveId, str_repeat('d3', 16)]);
    [$body, $headers] = overviewRequest($base . 'index.php?seite=archivtest', '');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Archivinhalt'),
        'Die veröffentlichte Testfassung ist nicht sichtbar.');
    foreach (['tabelle', 'karten'] as $view) {
        [$body] = overviewRequest($base . 'admin-content.php?suche=Archivtest&ansicht=' . $view, 'overviewadmin');
        overviewExpect(str_contains($body, 'value="' . $archiveId . ':3"') && str_contains($body, 'value="archive"')
            && str_contains($body, 'action=archive&amp;id=' . $archiveId . '&amp;version=3')
            && str_contains($body, 'action=trash&amp;id=' . $archiveId . '&amp;version=3'),
            'Geplanter Inhalt oder Archivaktion fehlt in der Ansicht ' . $view . '.');
        [$editorBody] = overviewRequest($base . 'admin-content.php?suche=Archivtest&ansicht=' . $view, 'overvieweditor');
        overviewExpect(!str_contains($editorBody, 'admin-content-action.php?'),
            'Nicht berechtigten Nutzern wurden Einzelaktionen angezeigt.');
    }
    $singleArchiveUrl = $base . 'admin-content-action.php?action=archive&id=' . $archiveId . '&version=3';
    [$body, $headers] = overviewRequest($singleArchiveUrl, 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Archivtest')
        && str_contains($body, 'name="content[]" value="' . $archiveId . ':3"')
        && str_contains($body, 'name="confirm" value="1" required')
        && str_contains($body, 'geplante Termine zurückgenommen'),
        'Bestätigung der Einzelarchivierung fehlt oder zeigt nicht die erwartete Fassung.');
    overviewExpect((int) $archiveDb->query("SELECT COUNT(*) FROM content_versions WHERE content_id = '$archiveId'")
        ->fetchColumn() === 3, 'Das Öffnen der Bestätigung hat Inhalte verändert.');
    [, $headers] = overviewRequest($singleArchiveUrl, 'overvieweditor');
    overviewExpect(str_contains($headers[0], '403'), 'Redaktion konnte die Bestätigung einer Adminaktion öffnen.');
    [, $headers] = overviewRequest($singleArchiveUrl, 'overviewadmin', ['confirm' => '1']);
    overviewExpect(str_contains($headers[0], '405'), 'Die Bestätigungsseite hat POST akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-content-action.php?action=trash&id=' . $archiveId . '&version=2', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '409'), 'Die Bestätigung akzeptierte eine veraltete Fassung.');
    [, $headers] = overviewRequest($base . 'admin-content-action.php?action=trash&id[]=x&version=3', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '400'), 'Die Bestätigung akzeptierte ungültige Eingaben.');
    $archiveForm = ['csrf' => 'overview-csrf-token', 'action' => 'archive', 'confirm' => '1',
        'content' => [$archiveId . ':3']];
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', $archiveForm);
    overviewExpect(str_contains($headers[0], '403'), 'Redaktion konnte einen fremden Termin durch Archivierung zurücknehmen.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', array_diff_key($archiveForm, ['confirm' => true]));
    overviewExpect(str_contains($headers[0], '400'), 'Archivierung ohne Bestätigung war möglich.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($archiveForm, ['csrf' => 'wrong']));
    overviewExpect(str_contains($headers[0], '403'), 'Archivierung ohne gültigen CSRF-Schutz war möglich.');
    [$body] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($archiveForm, ['content' => [$archiveId . ':2']]));
    overviewExpect(str_contains($body, 'Nicht geändert:'), 'Eine veraltete Fassung konnte archiviert werden.');
    [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', $archiveForm);
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Archiviert; neue Fassung 4'),
        'Der Inhalt konnte nicht archiviert werden.');
    $archived = $archiveDb->query("SELECT version_id, lifecycle FROM content_versions WHERE content_id = '$archiveId' "
        . 'ORDER BY version_no DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    overviewExpect(is_array($archived) && $archived['lifecycle'] === 'archived'
        && (int) $archiveDb->query("SELECT COUNT(*) FROM content_publications WHERE content_id = '$archiveId' "
            . "AND (expires_at IS NULL OR expires_at > strftime('%Y-%m-%dT%H:%M:%SZ', 'now'))")->fetchColumn() === 0,
        'Archivierung hat nicht alle aktiven und geplanten Veröffentlichungen beendet.');
    $check = $archiveDb->prepare('SELECT value_json FROM content_field_values WHERE version_id = ? AND field_key = ?');
    $check->execute([$archived['version_id'], 'example']);
    overviewExpect($check->fetchColumn() === '"Wert"', 'Das Archiv hat Feldwerte verloren.');
    $check = $archiveDb->prepare('SELECT block_id, usage_role, sort_order FROM content_media_usages WHERE version_id = ?');
    $check->execute([$archived['version_id']]);
    $usage = $check->fetch(PDO::FETCH_ASSOC);
    overviewExpect(is_array($usage) && $usage['block_id'] === 'block' && $usage['usage_role'] === 'cover'
        && (int) $usage['sort_order'] === 7, 'Das Archiv hat Medienzuordnungen verloren.');
    $check = null;
    [$body, $headers] = overviewRequest($base . 'index.php?seite=archivtest', '');
    overviewExpect(str_contains($headers[0], '404') && !str_contains($body, 'Archivinhalt'),
        'Eine ältere Veröffentlichung blieb nach der Archivierung sichtbar.');
    [$body, $headers] = overviewRequest($base . 'admin-content.php?status=archived&suche=Archivtest', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'admin.php?versionen=' . $archiveId),
        'Der Fassungsverlauf eines archivierten Inhalts ist nicht erreichbar.');
    overviewExpect(!str_contains($body, 'action=archive&amp;id=' . $archiveId)
        && str_contains($body, 'action=trash&amp;id=' . $archiveId . '&amp;version=4'),
        'Archivierte Inhalte bieten nicht die passende Einzelaktion an.');
    [, $headers] = overviewRequest($base . 'admin-content-action.php?action=archive&id=' . $archiveId . '&version=4', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '409'), 'Bereits archivierter Inhalt konnte erneut archiviert werden.');
    [$body, $headers] = overviewRequest($base . 'admin-content-action.php?action=trash&id=' . $archiveId . '&version=4', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'nicht endgültig gelöscht')
        && str_contains($body, 'name="content[]" value="' . $archiveId . ':4"'),
        'Bestätigung für den Papierkorb ist nicht vollständig.');
    [, $headers] = overviewRequest($base . 'admin.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'restore-version', 'content_id' => $archiveId,
        'source_version_id' => $archived['version_id'], 'version_no' => '4',
    ]);
    $restored = $archiveDb->query("SELECT version_id, lifecycle FROM content_versions WHERE content_id = '$archiveId' "
        . 'ORDER BY version_no DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    overviewExpect(str_contains($headers[0], '303') && is_array($restored) && $restored['lifecycle'] === 'draft',
        'Archivierter Inhalt konnte nicht als Entwurf wiederhergestellt werden.');
    $check = $archiveDb->prepare('SELECT block_id, usage_role, sort_order FROM content_media_usages WHERE version_id = ?');
    $check->execute([$restored['version_id']]);
    $usage = $check->fetch(PDO::FETCH_ASSOC);
    overviewExpect(is_array($usage) && $usage['block_id'] === 'block' && $usage['usage_role'] === 'cover'
        && (int) $usage['sort_order'] === 7, 'Die Wiederherstellung hat Medienzuordnungen verändert.');
    $check = null;
    [, $headers] = overviewRequest($base . 'index.php?seite=archivtest', '');
    overviewExpect(str_contains($headers[0], '404'), 'Die Wiederherstellung hat den Inhalt vorzeitig veröffentlicht.');
    $trashForm = ['csrf' => 'overview-csrf-token', 'action' => 'trash', 'confirm' => '1',
        'content' => [$archiveId . ':5']];
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', $trashForm);
    overviewExpect(str_contains($headers[0], '403'), 'Redaktion konnte Inhalte löschen.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_diff_key($trashForm, ['confirm' => true]));
    overviewExpect(str_contains($headers[0], '400'), 'Löschen ohne Bestätigung war möglich.');
    [, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($trashForm, ['csrf' => 'wrong']));
    overviewExpect(str_contains($headers[0], '403'), 'Löschen ohne CSRF-Schutz war möglich.');
    [$body] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin',
        array_replace($trashForm, ['content' => [$archiveId . ':4']]));
    overviewExpect(str_contains($body, 'Nicht geändert:'), 'Ein veralteter Inhalt konnte gelöscht werden.');
    [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', $trashForm);
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'In den Papierkorb verschoben'),
        'Der Inhalt konnte nicht in den Papierkorb verschoben werden.');
    [$body, $headers] = overviewRequest($base . 'admin-content-trash.php', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Archivtest')
        && str_contains($body, 'Als archivierten Inhalt wiederherstellen') && !str_contains($body, $deleted),
        'Papierkorb zeigt neue Löschungen nicht oder alte Löschmarkierungen unzulässig an.');
    [$pagesTrash] = overviewRequest($base . 'admin-content-trash.php?typ=page', 'overviewadmin');
    [$topicsTrash] = overviewRequest($base . 'admin-content-trash.php?typ=topic', 'overviewadmin');
    overviewExpect(str_contains($pagesTrash, 'Archivtest') && !str_contains($topicsTrash, 'Archivtest'),
        'Der Papierkorb filtert Inhalte nicht nach ihrem tatsächlichen Typ.');
    [, $headers] = overviewRequest($base . 'admin-content-trash.php', 'overvieweditor');
    overviewExpect(str_contains($headers[0], '403'), 'Redaktion konnte den Inhaltspapierkorb öffnen.');
    [$body] = overviewRequest($base . 'admin-content.php?suche=Archivtest', 'overviewadmin');
    overviewExpect(!str_contains($body, $archiveId), 'Ein gelöschter Inhalt blieb in der Inhaltsliste.');
    $restoreTrash = ['csrf' => 'overview-csrf-token', 'action' => 'restore', 'confirm' => '1',
        'content_id' => $archiveId, 'version_no' => '6'];
    [, $headers] = overviewRequest($base . 'admin-content-trash.php', 'overviewadmin',
        array_replace($restoreTrash, ['version_no' => '5']));
    overviewExpect(str_contains($headers[0], '400'), 'Veraltete Papierkorbversion wurde akzeptiert.');
    [, $headers] = overviewRequest($base . 'admin-content-trash.php', 'overviewadmin',
        array_diff_key($restoreTrash, ['confirm' => true]));
    overviewExpect(str_contains($headers[0], '400'), 'Papierkorb-Wiederherstellung ohne Bestätigung war möglich.');
    [, $headers] = overviewRequest($base . 'admin-content-trash.php', 'overviewadmin', $restoreTrash);
    overviewExpect(str_contains($headers[0], '303'), 'Der Inhalt konnte nicht aus dem Papierkorb wiederhergestellt werden.');
    $itemState = $archiveDb->query("SELECT deleted_at FROM content_items WHERE content_id = '$archiveId'")->fetch(PDO::FETCH_ASSOC);
    overviewExpect(is_array($itemState) && $itemState['deleted_at'] === null
        && $archiveDb->query("SELECT lifecycle FROM content_versions WHERE content_id = '$archiveId' ORDER BY version_no DESC LIMIT 1")
            ->fetchColumn() === 'archived', 'Wiederherstellung hat den Archivzustand nicht erhalten.');
    [, $headers] = overviewRequest($base . 'index.php?seite=archivtest', '');
    overviewExpect(str_contains($headers[0], '404'), 'Papierkorb-Wiederherstellung hat den Inhalt veröffentlicht.');
    $failureId = str_repeat('d4', 16);
    $archiveDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
        ->execute(['overview-test', $failureId, '2025-01-01T10:00:00Z', $admin['user_id']]);
    $archiveDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES ('overview-test', ?, ?, 1, 'page', 'default', 'Fehler', 'papierkorb-fehler', 'de', 'plain', "
        . "'\"Text\"', '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
        ->execute([str_repeat('d5', 16), $failureId, $admin['user_id']]);
    $archiveDb->exec("CREATE TRIGGER test_content_trash_failure BEFORE UPDATE OF deleted_at ON content_items "
        . "WHEN NEW.content_id = '$failureId' AND NEW.deleted_at IS NOT NULL BEGIN SELECT RAISE(FAIL, 'test failure'); END");
    try {
        [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', [
            'csrf' => 'overview-csrf-token', 'action' => 'trash', 'confirm' => '1',
            'content' => [$archiveId . ':6', $failureId . ':1'],
        ]);
        overviewExpect(str_contains($headers[0], '503') && str_contains($body, 'Ergebnis nicht bestätigt'),
            'Ein Papierkorbfehler wurde nicht als mögliches Teilergebnis gemeldet.');
        $trashDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content-trash.sqlite');
        overviewExpect((int) $trashDb->query("SELECT COUNT(*) FROM content_trash WHERE content_id = '$archiveId'")->fetchColumn() === 1
            && (int) $trashDb->query("SELECT COUNT(*) FROM content_trash WHERE content_id = '$failureId'")->fetchColumn() === 0
            && (int) $archiveDb->query("SELECT COUNT(*) FROM content_versions WHERE content_id = '$failureId'")->fetchColumn() === 1,
            'Teilaktion oder Rollback des Inhaltspapierkorbs ist inkonsistent.');
        $trashDb = null;
    } finally {
        $archiveDb->exec('DROP TRIGGER test_content_trash_failure');
    }
    $restoreTrash['version_no'] = '7';
    [, $headers] = overviewRequest($base . 'admin-content-trash.php', 'overviewadmin', $restoreTrash);
    overviewExpect(str_contains($headers[0], '303'), 'Nach einer Teilaktion konnte nicht wiederhergestellt werden.');
    $archiveVersion = $archivePublication = $archiveDb = null;

    $scheduleId = str_repeat('6', 32);
    $scheduleVersion = str_repeat('6a', 16);
    $scheduleDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $scheduleDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $scheduleDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
        ->execute(['overview-test', $scheduleId, '2025-01-01T10:00:00Z', $admin['user_id']]);
    $scheduleDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES (?, ?, ?, 1, 'page', 'default', 'Geplanter Beitrag', 'geplanter-beitrag', 'de', 'plain', "
        . "'\"Testinhalt\"', '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
        ->execute(['overview-test', $scheduleVersion, $scheduleId, $admin['user_id']]);
    $scheduleForm = ['csrf' => 'overview-csrf-token', 'action' => 'schedule',
        'content_id' => $scheduleId, 'version_no' => '1', 'scheduled_at' => '2025-99-99T12:00'];
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', $scheduleForm);
    overviewExpect(str_contains($body, 'Veröffentlichungstermin in UTC ist ungültig'),
        'Ein ungültiger Termin wurde akzeptiert.');
    $scheduleForm['scheduled_at'] = gmdate('Y-m-d\TH:i', time() - 3600);
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', $scheduleForm);
    overviewExpect(str_contains($body, 'mehr als eine Minute in der Zukunft'),
        'Ein vergangener Termin wurde akzeptiert.');
    $scheduleForm['scheduled_at'] = gmdate('Y-m-d\TH:i', time() + 3 * 86400);
    [, $headers] = overviewRequest($base . 'admin.php', 'overviewadmin', $scheduleForm);
    overviewExpect(str_contains($headers[0], '303') && str_contains(implode(' ', $headers), 'admin-calendar.php'),
        'Die Planung wurde nicht bestätigt.');
    $scheduled = $scheduleDb->query("SELECT p.version_id, p.scheduled_at, p.published_at, v.lifecycle "
        . "FROM content_publications p JOIN content_versions v ON v.site_id = p.site_id AND v.version_id = p.version_id "
        . "WHERE p.content_id = '$scheduleId'")->fetch(PDO::FETCH_ASSOC);
    overviewExpect(is_array($scheduled) && $scheduled['published_at'] === null
        && $scheduled['scheduled_at'] === $scheduleForm['scheduled_at'] . ':00Z'
        && $scheduled['lifecycle'] === 'published', 'Die geplante Fassung wurde nicht korrekt gespeichert.');
    [$body, $headers] = overviewRequest($base . 'index.php?seite=geplanter-beitrag', '');
    overviewExpect(str_contains($headers[0], '404') && !str_contains($body, 'Testinhalt'),
        'Ein zukünftiger Termin wurde vorzeitig öffentlich.');
    [$body, $headers] = overviewRequest($base . 'admin-content.php?status=scheduled', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Geplanter Beitrag')
        && str_contains($body, 'Geplant'), 'Geplanter Inhalt wird nicht korrekt gefiltert.');
    $collisionId = str_repeat('b1', 16);
    $scheduleDb->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
        ->execute(['overview-test', $collisionId, '2025-01-01T10:00:00Z', $admin['user_id']]);
    $scheduleDb->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES (?, ?, ?, 1, 'page', 'default', 'Adresskonflikt', 'geplanter-beitrag', 'de', 'plain', "
        . "'\"Text\"', '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
        ->execute(['overview-test', str_repeat('b2', 16), $collisionId, $admin['user_id']]);
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'publish', 'content_id' => $collisionId, 'version_no' => '1',
    ]);
    overviewExpect(str_contains($body, 'bereits eine Veröffentlichung geplant'),
        'Eine geplante Adresse wurde von einem anderen Inhalt belegt.');
    $scheduleMonth = (new DateTimeImmutable($scheduled['scheduled_at']))
        ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m');
    $calendarUrl = $base . 'admin-calendar.php?monat=' . rawurlencode($scheduleMonth);
    $definition = $scheduleDb->prepare('INSERT INTO content_field_definitions '
        . '(site_id, role_key, field_key, value_type, label, public_visible, sensitive, validation_rules_json, completeness_policy) '
        . "VALUES ('overview-test', ?, ?, 'text', ?, 0, ?, ?, ?)");
    $definition->execute(['page', 'calendar_length', 'Längenregel', 0, '{"min_length":2}', 'optional']);
    $scheduleDb->prepare('INSERT INTO content_field_values '
        . '(site_id, version_id, field_key, value_json, value_status, source_content_id) '
        . "VALUES ('overview-test', ?, 'calendar_length', '\"x\"', 'provided', NULL)")
        ->execute([$scheduled['version_id']]);
    $siteConfigPath = $config . DIRECTORY_SEPARATOR . 'site.json';
    $originalCalendarConfig = file_get_contents($siteConfigPath);
    try {
        [$body, $headers] = overviewRequest($calendarUrl, 'overviewadmin');
        overviewExpect(str_contains($headers[0], '200')
            && str_contains($body, 'Diese Fassung erfüllt die aktuellen Feldregeln nicht')
            && str_contains($body, 'wird trotzdem zum Termin veröffentlicht'),
            'Der Kalender warnt nicht vor nachträglich ungültigen Feldwerten.');
        $scheduleDb->exec("UPDATE content_field_definitions SET validation_rules_json = '{}' "
            . "WHERE site_id = 'overview-test' AND field_key = 'calendar_length'");
        [$body] = overviewRequest($calendarUrl, 'overviewadmin');
        overviewExpect(!str_contains($body, 'Diese Fassung erfüllt die aktuellen Feldregeln nicht'),
            'Der Kalender warnt trotz gültiger Feldregeln.');
        $definition->execute(['page', 'calendar_secret', 'Vertraulicher Testname', 1, '{}', 'required']);
        $definition->execute(['post', 'calendar_secret', 'Vertraulicher Testname', 1, '{}', 'required']);
        $calendarConfig = json_decode($originalCalendarConfig, true, 8, JSON_THROW_ON_ERROR);
        $calendarConfig['require_complete_fields_before_publish'] = true;
        file_put_contents($siteConfigPath, json_encode($calendarConfig, JSON_THROW_ON_ERROR));
        [$body] = overviewRequest($calendarUrl, 'overviewadmin');
        overviewExpect(str_contains($body, 'Diese Fassung erfüllt die aktuellen Feldregeln nicht')
            && !str_contains($body, 'Vertraulicher Testname'),
            'Ein nachträglich aktiviertes Pflichtfeld wird nicht sicher im Kalender gemeldet.');
        $editorMonth = (new DateTimeImmutable(gmdate('Y-m-d\TH:i:s\Z', time() + 172800)))
            ->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m');
        [$body] = overviewRequest($base . 'admin-calendar.php?monat=' . rawurlencode($editorMonth), 'overvieweditor');
        overviewExpect(str_contains($body, 'Eigener Termin')
            && str_contains($body, 'Diese Fassung erfüllt die aktuellen Feldregeln nicht')
            && !str_contains($body, 'Vertraulicher Testname'),
            'Die Redaktion sieht die Warnung nicht oder sieht vertrauliche Feldnamen.');
    } finally {
        file_put_contents($siteConfigPath, $originalCalendarConfig);
        $scheduleDb->exec("DELETE FROM content_field_values WHERE field_key = 'calendar_length'");
        $scheduleDb->exec("DELETE FROM content_field_definitions WHERE field_key IN ('calendar_length', 'calendar_secret')");
        $definition = null;
    }
    $cancel = ['csrf' => 'overview-csrf-token', 'action' => 'cancel', 'monat' => $scheduleMonth,
        'content_id' => $scheduleId, 'version_id' => $scheduled['version_id'],
        'scheduled_at' => $scheduled['scheduled_at'], 'confirm' => '1'];
    [$body, $headers] = overviewRequest($base . 'admin-calendar.php', 'overvieweditor', $cancel);
    overviewExpect(str_contains($headers[0], '400') && str_contains($body, 'Termin ist nicht verfügbar'),
        'Die Redaktion konnte einen fremden Termin zurücknehmen.');
    [, $headers] = overviewRequest($base . 'admin-calendar.php', 'overviewadmin', array_diff_key($cancel, ['confirm' => true]));
    overviewExpect(str_contains($headers[0], '400'), 'Die Rücknahme war ohne Bestätigung möglich.');
    [, $headers] = overviewRequest($base . 'admin-calendar.php', 'overviewadmin', $cancel);
    overviewExpect(str_contains($headers[0], '303'), 'Der geplante Termin konnte nicht zurückgenommen werden.');
    $cancelled = $scheduleDb->query("SELECT lifecycle FROM content_versions WHERE version_id = '"
        . $scheduled['version_id'] . "'")->fetchColumn();
    $remaining = $scheduleDb->query("SELECT COUNT(*) FROM content_publications WHERE content_id = '$scheduleId'")->fetchColumn();
    overviewExpect($cancelled === 'draft' && (int) $remaining === 0,
        'Die Rücknahme hat den Termin nicht entfernt und die Fassung nicht als Entwurf erhalten.');
    [, $headers] = overviewRequest($base . 'admin-calendar.php', 'overviewadmin', $cancel);
    overviewExpect(str_contains($headers[0], '400'), 'Ein veralteter Termin konnte erneut zurückgenommen werden.');
    $scheduleForm['version_no'] = '2';
    [, $headers] = overviewRequest($base . 'admin.php', 'overviewadmin', $scheduleForm);
    overviewExpect(str_contains($headers[0], '303'), 'Der zurückgenommene Entwurf konnte nicht erneut geplant werden.');
    $scheduleDb->prepare('UPDATE content_publications SET scheduled_at = ? WHERE site_id = ? AND content_id = ?')
        ->execute([gmdate('Y-m-d\TH:i:s\Z', time() - 10), 'overview-test', $scheduleId]);
    [$body, $headers] = overviewRequest($base . 'index.php?seite=geplanter-beitrag', '');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Testinhalt'),
        'Die geplante Fassung wurde zum Termin nicht öffentlich.');
    [$body, $headers] = overviewRequest($base . 'admin-content.php?status=published', 'overviewadmin');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Geplanter Beitrag'),
        'Die fällige Fassung wird nicht als veröffentlicht angezeigt.');
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'publish', 'content_id' => $collisionId, 'version_no' => '1',
    ]);
    overviewExpect(str_contains($body, 'Adresse wird bereits von einem anderen veröffentlichten Inhalt verwendet'),
        'Nach dem Termin konnte ein anderer Inhalt die öffentliche Adresse übernehmen.');
    $scheduleDb = null;

    $strictConfig = [
        'schema_version' => 1, 'site_id' => 'overview-test', 'site_key' => 'overview-test',
        'site_name' => 'Übersichtstest', 'language' => 'de', 'require_review_before_publish' => true,
    ];
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode($strictConfig, JSON_THROW_ON_ERROR));
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', [
        'csrf' => 'overview-csrf-token', 'action' => 'request', 'content' => $bulkIds[1],
        'version' => $versions[1]['version_id'],
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Sprachfassung konnte nicht zur Prüfung angefragt werden.');
    $workflow = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite');
    $query = $workflow->prepare("SELECT review_id FROM review_requests WHERE content_id = ? AND status = 'pending'");
    $query->execute([$bulkIds[1]]);
    $languageReview = $query->fetchColumn();
    $query->closeCursor();
    $query = null;
    $workflow = null;
    overviewExpect(is_string($languageReview), 'Prüfung der Sprachfassung fehlt.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $languageReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Sprachfassung konnte nicht freigegeben werden.');
    [$body] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', [
        'csrf' => 'overview-csrf-token', 'action' => 'language', 'confirm' => '1',
        'language' => 'de', 'content' => [$bulkIds[1] . ':2'],
    ]);
    overviewExpect(str_contains($body, 'neue Entwurfsfassung 3'), 'Erneute Sprachzuweisung fehlgeschlagen.');
    [$body] = overviewRequest($base . 'admin-content-bulk.php', 'overvieweditor', [
        'csrf' => 'overview-csrf-token', 'action' => 'publish', 'confirm' => '1', 'content' => [$bulkIds[1] . ':3'],
    ]);
    overviewExpect(str_contains($body, 'Vor der Veröffentlichung muss die aktuelle Fassung freigegeben werden'),
        'Die Freigabe einer früheren Fassung galt nach der Sprachänderung weiter.');
    $checkContent = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $checkContent->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $strictId = str_repeat('9', 32);
    $strictVersion = str_repeat('a1', 16);
    $checkContent->prepare('INSERT INTO content_items (site_id, content_id, created_at, created_by) VALUES (?, ?, ?, ?)')
        ->execute(['overview-test', $strictId, '2025-01-01T10:00:00Z', $admin['user_id']]);
    $checkContent->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . "VALUES (?, ?, ?, 1, 'page', 'default', 'Prüfpflicht', 'pruefpflicht', 'de', 'plain', "
        . "'\"Testinhalt\"', '{}', 'draft', 1, ?, '2025-01-01T10:00:00Z')")
        ->execute(['overview-test', $strictVersion, $strictId, $admin['user_id']]);
    [$body] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin');
    overviewExpect(str_contains($body, 'Vor der Veröffentlichung ist die Freigabe der aktuellen Fassung erforderlich.'),
        'Die aktivierte Prüfpflicht wird im Backend nicht angezeigt.');
    [$body] = overviewRequest($base . 'admin.php?bearbeiten=' . $strictId, 'overviewadmin');
    overviewExpect(str_contains($body, 'Vor der Veröffentlichung muss diese gespeicherte Fassung freigegeben sein.')
        && str_contains($body, 'admin-workflow.php?content=' . $strictId . '&amp;version=' . $strictVersion),
        'Der Editor zeigt die Prüfpflicht oder den Zugang zur Prüfanfrage nicht.');
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'publish', 'content_id' => $strictId, 'version_no' => '1',
    ]);
    overviewExpect(str_contains($body, 'Vor der Veröffentlichung muss die aktuelle Fassung freigegeben werden.'),
        'Das Backend veröffentlichte ohne Prüfentscheidung.');
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'schedule', 'content_id' => $strictId, 'version_no' => '1',
        'scheduled_at' => gmdate('Y-m-d\TH:i', time() + 86400),
    ]);
    overviewExpect(str_contains($body, 'Vor der Veröffentlichung muss die aktuelle Fassung freigegeben werden.'),
        'Die Terminplanung umging die konfigurierte Prüfpflicht.');
    $publish = ['action' => 'publish', 'content_id' => $strictId, 'version_no' => 1];
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Die API veröffentlichte ohne Prüfentscheidung.');
    $strictRequest = ['csrf' => 'overview-csrf-token', 'action' => 'request', 'content' => $strictId, 'version' => $strictVersion];
    [$body, $headers] = overviewRequest($base . 'admin-content-bulk.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'publish', 'confirm' => '1', 'content' => [$strictId . ':1'],
    ]);
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Nicht veröffentlicht'),
        'Die Massenveröffentlichung umging die konfigurierte Prüfpflicht.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $strictRequest);
    overviewExpect(str_contains($headers[0], '303'), 'Prüfung für die Prüfpflicht konnte nicht angefragt werden.');
    $workflow = new PDO('sqlite:' . $workflowPath);
    $workflow->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $lookup = $workflow->prepare("SELECT review_id FROM review_requests WHERE content_id = ? AND status = 'pending'");
    $lookup->execute([$strictId]);
    $strictReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Eine offene Prüfung erlaubte die Veröffentlichung.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $strictReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Prüfpflichtige Fassung konnte nicht freigegeben werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $strictRequest);
    overviewExpect(str_contains($headers[0], '303'), 'Eine erneute Prüfung konnte nicht angefragt werden.');
    $lookup->execute([$strictId]);
    $newReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    $workflow->exec('VACUUM');
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Eine ältere Freigabe überging eine neue offene Prüfung.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', [
        'csrf' => 'overview-csrf-token', 'action' => 'withdrawn', 'review' => $newReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Prüfanfrage konnte nicht zurückgezogen werden.');
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Eine zurückgezogene Anfrage aktivierte eine ältere Freigabe erneut.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $strictRequest);
    overviewExpect(str_contains($headers[0], '303'), 'Neue Prüfung nach Rückzug konnte nicht angefragt werden.');
    $lookup->execute([$strictId]);
    $newReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'changes_requested', 'review' => $newReview, 'comment' => 'Bitte ändern',
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Änderungswunsch konnte nicht gespeichert werden.');
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Ein Änderungswunsch erlaubte die Veröffentlichung.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', $strictRequest);
    overviewExpect(str_contains($headers[0], '303'), 'Prüfung nach Änderungswunsch konnte nicht angefragt werden.');
    $lookup->execute([$strictId]);
    $newReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $newReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Erneute Freigabe fehlgeschlagen.');
    $nextVersion = str_repeat('a2', 16);
    $checkContent->prepare('INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, '
        . 'template_key, title, slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_by, created_at) '
        . 'SELECT site_id, ?, content_id, 2, role_key, template_key, title, slug, language, body_format, body_json, '
        . 'metadata_json, lifecycle, schema_version, created_by, created_at FROM content_versions WHERE version_id = ?')
        ->execute([$nextVersion, $strictVersion]);
    $publish['version_no'] = 2;
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Eine Freigabe für eine ältere Fassung blieb gültig.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor', array_replace($strictRequest, ['version' => $nextVersion]));
    overviewExpect(str_contains($headers[0], '303'), 'Neue Fassung konnte nicht zur Prüfung angefragt werden.');
    $lookup->execute([$strictId]);
    $newReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $newReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Neue Fassung konnte nicht freigegeben werden.');
    $strictConfig['require_separate_reviewer'] = true;
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode($strictConfig, JSON_THROW_ON_ERROR));
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '400'), 'Eine frühere Selbstfreigabe umging die Vier-Augen-Regel.');
    [$body] = overviewRequest($base . 'admin.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'schedule', 'content_id' => $strictId, 'version_no' => '2',
        'scheduled_at' => gmdate('Y-m-d\TH:i', time() + 86400),
    ]);
    overviewExpect(str_contains($body, 'Die Freigabe muss durch eine andere Person'),
        'Die Terminplanung umging die Vier-Augen-Regel.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        array_replace($strictRequest, ['version' => $nextVersion, 'assignee' => $admin['user_id']]));
    overviewExpect(str_contains($headers[0], '400'), 'Die erstellende Person konnte trotz Vier-Augen-Regel zugewiesen werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        array_replace($strictRequest, ['version' => $nextVersion]));
    overviewExpect(str_contains($headers[0], '303'), 'Neue Prüfanfrage für die Vier-Augen-Regel fehlgeschlagen.');
    $lookup->execute([$strictId]);
    $newReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [$body] = overviewRequest($base . 'admin-workflow.php?review=' . $newReview, 'overviewadmin');
    $detailStart = strpos($body, '<section id="ausgewaehlte-pruefung">');
    $detailEnd = $detailStart === false ? false : strpos($body, '</section>', $detailStart);
    $detail = $detailEnd === false ? '' : substr($body, $detailStart, $detailEnd - $detailStart);
    overviewExpect(str_contains($detail, 'Die Freigabe muss durch eine andere Person')
        && !str_contains($detail, 'value="approved">Fassung freigeben'),
        'Die Oberfläche bietet der erstellenden Person eine eigene Freigabe an.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewadmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $newReview,
    ]);
    overviewExpect(str_contains($headers[0], '400'), 'Die erstellende Person durfte ihre Fassung freigeben.');
    $secondId = bin2hex(random_bytes(16));
    $secondHash = password_hash('another-test-password', PASSWORD_DEFAULT);
    $cms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $cms->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $cms->prepare("INSERT INTO cms_users (site_id, user_id, login_name, display_name, password_hash, status, created_at, updated_at) "
        . "VALUES ('overview-test', ?, 'other-admin', 'Andere Administration', ?, 'active', '2020', '2020')")
        ->execute([$secondId, $secondHash]);
    $cms->prepare("INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_at) VALUES ('overview-test', ?, 'admin', '2020')")
        ->execute([$secondId]);
    $cms = null;
    session_id('overviewotheradmin');
    session_start();
    $_SESSION = ['split_admin_user_id' => $secondId, 'split_password_version' => hash('sha256', $secondHash),
        'split_last_activity' => time(), 'csrf' => 'overview-csrf-token'];
    session_write_close();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewotheradmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $newReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Eine unabhängige Administration konnte nicht freigeben.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewotheradmin',
        array_replace($strictRequest, ['version' => $nextVersion]));
    overviewExpect(str_contains($headers[0], '303'), 'Eine eigene Prüfanfrage konnte nicht angelegt werden.');
    $lookup->execute([$strictId]);
    $ownReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewotheradmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $ownReview,
    ]);
    overviewExpect(str_contains($headers[0], '400'), 'Die anfragende Person durfte ihre eigene Prüfanfrage freigeben.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewotheradmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'withdrawn', 'review' => $ownReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Eigene Prüfanfrage konnte nicht zurückgezogen werden.');
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overvieweditor',
        array_replace($strictRequest, ['version' => $nextVersion]));
    overviewExpect(str_contains($headers[0], '303'), 'Erneute unabhängige Prüfanfrage fehlgeschlagen.');
    $lookup->execute([$strictId]);
    $newReview = $lookup->fetchColumn();
    $lookup->closeCursor();
    [, $headers] = overviewRequest($base . 'admin-workflow.php', 'overviewotheradmin', [
        'csrf' => 'overview-csrf-token', 'action' => 'approved', 'review' => $newReview,
    ]);
    overviewExpect(str_contains($headers[0], '303'), 'Erneute unabhängige Freigabe fehlgeschlagen.');
    $lookup = $workflow = $checkContent = null;
    $lock = new PDO('sqlite:' . $workflowPath);
    $lock->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $attach = $lock->prepare('ATTACH DATABASE ? AS content_db');
    $attach->execute([$state . DIRECTORY_SEPARATOR . 'content.sqlite']);
    $lock->exec('BEGIN IMMEDIATE');
    try {
        [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
        overviewExpect(str_contains($headers[0], '503'), 'Eine konkurrierende Prüfung erlaubte eine unsichere Veröffentlichung.');
    } finally {
        $lock->exec('ROLLBACK');
        $attach = $lock = null;
    }
    [, $headers] = overviewRequest($base . 'api.php?slug=pruefpflicht', 'none');
    overviewExpect(str_contains($headers[0], '404'), 'Bei konkurrierender Prüfung wurde ein Inhalt veröffentlicht.');
    overviewExpect(rename($workflowPath, $workflowPath . '.strict-backup'), 'Prüfdatenbank konnte nicht isoliert werden.');
    try {
        $brokenWorkflow = new PDO('sqlite:' . $workflowPath);
        $brokenWorkflow->exec('PRAGMA user_version = 999');
        $brokenWorkflow = null;
        [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
        overviewExpect(str_contains($headers[0], '503'), 'Bei defekter Prüfdatenbank wurde nicht geschlossen abgelehnt.');
    } finally {
        if (is_file($workflowPath)) {
            unlink($workflowPath);
        }
        rename($workflowPath . '.strict-backup', $workflowPath);
    }
    [, $headers] = overviewJsonRequest($base . 'api-admin.php', 'overviewadmin', $publish);
    overviewExpect(str_contains($headers[0], '200'), 'Freigegebene aktuelle Fassung konnte nicht veröffentlicht werden.');
    [$body, $headers] = overviewRequest($base . 'api.php?slug=pruefpflicht', 'none');
    overviewExpect(str_contains($headers[0], '200') && str_contains($body, 'Prüfpflicht'),
        'Die freigegebene Veröffentlichung ist nicht öffentlich sichtbar.');
    $strictConfig['require_review_before_publish'] = false;
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode($strictConfig, JSON_THROW_ON_ERROR));
    [, $headers] = overviewRequest($base . 'api.php', 'none');
    overviewExpect(str_contains($headers[0], '503'), 'Die Vier-Augen-Regel ohne Prüfpflicht wurde akzeptiert.');
    $strictConfig['require_review_before_publish'] = null;
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode($strictConfig, JSON_THROW_ON_ERROR));
    [, $headers] = overviewRequest($base . 'api.php', 'none');
    overviewExpect(str_contains($headers[0], '503'), 'Eine ungültige Prüfpflicht-Konfiguration wurde akzeptiert.');
    $lookup = $workflow = $checkContent = null;
    fwrite(STDOUT, "Übersichtstests bestanden.\n");
} finally {
    $lookup = $workflow = $checkContent = $cms = $content = null;
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
    putenv($previousPassword === false ? 'CMS_BOOTSTRAP_PASSWORD' : 'CMS_BOOTSTRAP_PASSWORD=' . $previousPassword);
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($root);
    }
}

function overviewRequest(string $url, string $session, ?array $post = null): array
{
    $options = ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        'header' => 'Cookie: PHPSESSID=' . $session . "\r\n"];
    if ($post !== null) {
        $options['method'] = 'POST';
        $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content'] = http_build_query($post);
    }
    $body = file_get_contents($url, false, stream_context_create(['http' => $options]));
    overviewExpect(is_string($body), 'HTTP-Anfrage fehlgeschlagen.');
    return [$body, $http_response_header ?? []];
}

function overviewJsonRequest(string $url, string $session, array $post): array
{
    $body = file_get_contents($url, false, stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        'header' => "Cookie: PHPSESSID=$session\r\nContent-Type: application/json\r\nX-CSRF-Token: overview-csrf-token\r\n",
        'content' => json_encode($post, JSON_THROW_ON_ERROR),
    ]]));
    overviewExpect(is_string($body), 'JSON-Anfrage fehlgeschlagen.');
    return [$body, $http_response_header ?? []];
}

function overviewExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
