<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gandrikesarde-restore-check-' . bin2hex(random_bytes(8));
$live = $fixture . DIRECTORY_SEPARATOR . 'live';
$restored = $fixture . DIRECTORY_SEPARATOR . 'restored # copy';
$check = $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
    . DIRECTORY_SEPARATOR . 'check-restored-instance.php';
$previousRoot = getenv('CMS_INSTANCE_ROOT');
$db = null;
$hardlinksTested = false;

function restoreTestExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function restoreTestCommand(array $arguments): array
{
    $process = proc_open([PHP_BINARY, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Das Testprogramm konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

function restoreTestRemove(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        restoreTestRemove($entry->getPathname());
    }
    rmdir($path);
}

try {
    foreach ([$live, $restored] as $root) {
        foreach (['public', 'core', 'content-data/site-config', 'private/config', 'private/state'] as $directory) {
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $directory);
            restoreTestExpect(mkdir($path, 0700, true), 'Testverzeichnis fehlt.');
        }
        file_put_contents($root . DIRECTORY_SEPARATOR . 'release-manifest.json', '{"schemaVersion":5}');
        file_put_contents($root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
            . DIRECTORY_SEPARATOR . 'site.json', json_encode([
                'schema_version' => 1, 'site_id' => 'restore-test', 'site_key' => 'restore-test',
                'site_name' => 'Restoration test', 'language' => 'de',
            ], JSON_THROW_ON_ERROR));
    }
    $bin = $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR;
    putenv('CMS_INSTANCE_ROOT=' . $restored);
    foreach ([[$bin . 'initialize-split-databases.php', $restored], [$bin . 'initialize-site.php']] as $command) {
        [$code, , $error] = restoreTestCommand($command);
        restoreTestExpect($code === 0, 'Initialisierung fehlgeschlagen: ' . $error);
    }
    $state = $restored . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $liveState = $live . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    foreach (['cms.sqlite', 'content.sqlite'] as $name) {
        restoreTestExpect(copy($state . DIRECTORY_SEPARATOR . $name, $liveState . DIRECTORY_SEPARATOR . $name),
            'Testdatenbank konnte nicht kopiert werden.');
    }
    $args = [$check, $live, $restored, '--confirm-isolated-copy', '--confirm-offline'];
    $cms = $state . DIRECTORY_SEPARATOR . 'cms.sqlite';
    $content = $state . DIRECTORY_SEPARATOR . 'content.sqlite';
    $before = [hash_file('sha256', $cms), hash_file('sha256', $content)];
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && $result['status'] === 'checks_passed'
        && count($result['databases']) === 2 && count($result['optional_missing']) === 11,
        'Eine intakte Testkopie wurde nicht geprüft: ' . $error);
    restoreTestExpect($before === [hash_file('sha256', $cms), hash_file('sha256', $content)],
        'Die Prüfung hat eine Datenbankdatei verändert.');
    $mailInbox = new PDO('sqlite:' . $state . '/mail-inbox.sqlite');
    $mailInbox->exec('CREATE TABLE fixture (id INTEGER); PRAGMA user_version=2'); $mailInbox=null;
    $mailOutbox = new PDO('sqlite:' . $state . '/mail-outbox.sqlite');
    $mailOutbox->exec('CREATE TABLE fixture (id INTEGER); PRAGMA user_version=0'); $mailOutbox=null;
    [$code,$stdout,$error]=restoreTestCommand($args);
    $mailCheck=json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
    restoreTestExpect($code===0 && in_array(['name'=>'mail-inbox.sqlite','schema_version'=>2],$mailCheck['databases'],true)
        && in_array(['name'=>'mail-outbox.sqlite','schema_version'=>0],$mailCheck['databases'],true), 'Maildatenbanken fehlten bei Wiederherstellung: '.$error);
    // Schema 3 preserves the independent local mail folders; reject invalid folder state.
    $mailInbox=new PDO('sqlite:'.$state.'/mail-inbox.sqlite');
    $mailInbox->exec("CREATE TABLE mail_messages(site_id TEXT,mailbox_key TEXT,validity INTEGER,uid INTEGER,status TEXT,folder TEXT,restore_folder TEXT); INSERT INTO mail_messages VALUES('restore-test','fixture',1,2,'working','trash','archive'); PRAGMA user_version=3");$mailInbox=null;
    [$code,$stdout,$error]=restoreTestCommand($args);$mailCheck=json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
    restoreTestExpect($code===0&&in_array(['name'=>'mail-inbox.sqlite','schema_version'=>3],$mailCheck['databases'],true),'Mailordner-Schema 3 wurde nicht geprüft: '.$error);
    $mailInbox=new PDO('sqlite:'.$state.'/mail-inbox.sqlite');$mailInbox->exec("UPDATE mail_messages SET restore_folder='invalid'");$mailInbox=null;
    [$code]=restoreTestCommand($args);restoreTestExpect($code!==0,'Ungültige Mailordnerstruktur wurde akzeptiert.');
    unlink($state.'/mail-inbox.sqlite'); unlink($state.'/mail-outbox.sqlite');
    // A secondary account is a private, independently checked backup component.
    $secondaryId=str_repeat('e',32);$relativeAccount='mail-accounts/'.$secondaryId;
    $secondaryDir=$state.'/'.$relativeAccount;mkdir($secondaryDir,0700,true);
    file_put_contents($secondaryDir.'/account.json',json_encode(['schema'=>1,'site_id'=>'restore-test','id'=>$secondaryId,'label'=>'Synthetic secondary account'],JSON_THROW_ON_ERROR));chmod($secondaryDir.'/account.json',0600);
    $secondaryInbox=new PDO('sqlite:'.$secondaryDir.'/mail-inbox.sqlite');
    $secondaryInbox->exec("CREATE TABLE mail_messages(site_id TEXT,mailbox_key TEXT,validity INTEGER,uid INTEGER,status TEXT,folder TEXT,restore_folder TEXT); CREATE TABLE mail_cursor(site_id TEXT); INSERT INTO mail_messages VALUES('restore-test','fixture',1,2,'working','archive','inbox'); INSERT INTO mail_cursor VALUES('restore-test'); PRAGMA user_version=3");$secondaryInbox=null;
    $secondaryOutbox=new PDO('sqlite:'.$secondaryDir.'/mail-outbox.sqlite');$secondaryOutbox->exec("CREATE TABLE mail_attempts(site_id TEXT); INSERT INTO mail_attempts VALUES('restore-test'); PRAGMA user_version=0");$secondaryOutbox=null;
    [$code,$stdout,$error]=restoreTestCommand($args);$secondaryCheck=json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
    restoreTestExpect($code===0&&in_array(['name'=>$relativeAccount.'/mail-inbox.sqlite','schema_version'=>3],$secondaryCheck['databases'],true)
        &&in_array(['name'=>$relativeAccount.'/mail-outbox.sqlite','schema_version'=>0],$secondaryCheck['databases'],true),'Secondary mail databases not separately checked: '.$error);
    $secondaryOutbox=new PDO('sqlite:'.$secondaryDir.'/mail-outbox.sqlite');$secondaryOutbox->exec("UPDATE mail_attempts SET site_id='foreign-site'");$secondaryOutbox=null;
    [$code]=restoreTestCommand($args);restoreTestExpect($code!==0,'Foreign secondary outbox was accepted.');
    $secondaryOutbox=new PDO('sqlite:'.$secondaryDir.'/mail-outbox.sqlite');$secondaryOutbox->exec("UPDATE mail_attempts SET site_id='restore-test'");$secondaryOutbox=null;
    // Real offline backup, isolated restore, and replacement with rollback in a disposable deployment.
    $backupPath = $fixture . DIRECTORY_SEPARATOR . 'backup directory';
    $testCopy = $fixture . DIRECTORY_SEPARATOR . 'checked copy';
    $rollbackPath = $fixture . DIRECTORY_SEPARATOR . 'rollback deployment';
    $flags = ['--confirm-stopped', '--confirm-encrypted-storage', '--confirm-private-target'];
    $restoreTool = $bin . 'restore-instance-backup.php';
    $mediaDir = $restored . '/content-data/media'; mkdir($mediaDir, 0700);
    file_put_contents($mediaDir . '/photo.png', random_bytes(2048));
    file_put_contents($restored . '/private/config/fixture-secret.txt', 'opaque offline fixture only');
    file_put_contents($restored . '/content-data/site-config/page-options.json', '{"title":"Original"}');
    $metrics = new PDO('sqlite:' . $state . '/page-metrics.sqlite');
    $metrics->exec('CREATE TABLE page_hits(site_id TEXT, day TEXT, content_id TEXT, hits INTEGER); PRAGMA user_version=1; INSERT INTO page_hits VALUES (\'restore-test\',\'2026-12-28\',\'fixture\',7)');
    $metrics = null;
    $research = new PDO('sqlite:' . $state . '/editorial-research.sqlite');
    $research->exec("CREATE TABLE research_versions (site_id TEXT NOT NULL, content_id TEXT NOT NULL, revision INTEGER NOT NULL, notes TEXT NOT NULL, links TEXT NOT NULL, questions TEXT NOT NULL, author_id TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY(site_id,content_id,revision)); PRAGMA user_version=1; INSERT INTO research_versions VALUES ('restore-test','fixture',1,'private synthetic marker','','','fixture','2026-12-29')");
    $research=null;
    file_put_contents($live . '/private/config/fixture-secret.txt', 'different target fixture');
    [$code, , $error] = restoreTestCommand([$bin . 'create-instance-backup.php', $restored, $backupPath, ...$flags]);
    restoreTestExpect($code === 0, 'Vollständige Sicherung fehlgeschlagen: ' . $error);
    [$code] = restoreTestCommand([$restoreTool, 'activate', $live, $backupPath, $rollbackPath, ...$flags]);
    restoreTestExpect($code === 2 && !file_exists($rollbackPath), 'Aktivierung ohne gesonderte Freigaben möglich.');
    [$code, $out, $error] = restoreTestCommand([$restoreTool, 'prepare', $live, $backupPath, $testCopy, ...$flags]);
    $prepared = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && $prepared['status'] === 'prepared_not_activated'
        && file_get_contents($live . '/private/config/fixture-secret.txt') === 'different target fixture'
        && hash_file('sha256',$testCopy . '/content-data/media/photo.png') === hash_file('sha256',$restored . '/content-data/media/photo.png')
        && in_array(['name'=>'page-metrics.sqlite','schema_version'=>1],$prepared['check']['databases'],true)
        && in_array(['name'=>'editorial-research.sqlite','schema_version'=>1],$prepared['check']['databases'],true)
        && in_array(['name'=>$relativeAccount.'/mail-inbox.sqlite','schema_version'=>3],$prepared['check']['databases'],true)
        && hash_file('sha256',$testCopy.'/private/state/'.$relativeAccount.'/mail-inbox.sqlite')===hash_file('sha256',$secondaryDir.'/mail-inbox.sqlite')
        && hash_file('sha256',$testCopy . '/private/state/editorial-research.sqlite')===hash_file('sha256',$restored . '/private/state/editorial-research.sqlite'), 'Isolierte Wiederherstellung fehlgeschlagen: ' . $error);
    [$code, $out, $error] = restoreTestCommand([$restoreTool, 'activate', $live, $backupPath, $rollbackPath, ...$flags,
        '--confirm-application-tested','--confirm-full-state']);
    $activated = json_decode($out, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && $activated['status'] === 'activated_original_retained'
        && file_get_contents($rollbackPath . '/private/config/fixture-secret.txt') === 'different target fixture'
        && file_get_contents($live . '/private/config/fixture-secret.txt') === 'opaque offline fixture only'
        && hash_file('sha256',$live . '/private/state/content.sqlite') === hash_file('sha256',$backupPath . '/private/state/content.sqlite')
        && hash_file('sha256',$live . '/private/state/cms.sqlite') === hash_file('sha256',$backupPath . '/private/state/cms.sqlite')
        && hash_file('sha256',$live . '/private/state/page-metrics.sqlite') === hash_file('sha256',$backupPath . '/private/state/page-metrics.sqlite')
        && hash_file('sha256',$live . '/private/state/editorial-research.sqlite') === hash_file('sha256',$backupPath . '/private/state/editorial-research.sqlite')
        && hash_file('sha256',$live.'/private/state/'.$relativeAccount.'/mail-outbox.sqlite')===hash_file('sha256',$backupPath.'/private/state/'.$relativeAccount.'/mail-outbox.sqlite')
        && file_get_contents($live . '/content-data/site-config/page-options.json') === '{"title":"Original"}', 'Wiederherstellung bestehender Instanz fehlgeschlagen: ' . $error);
    restoreTestRemove($state.'/mail-accounts');
    // Reset disposable comparison fixture's optional metrics to preserve subsequent pre-existing test expectations.
    unlink($restored . '/private/state/page-metrics.sqlite');
    unlink($restored . '/private/state/editorial-research.sqlite');
    $itemId = str_repeat('a', 32);
    $deletedId = str_repeat('b', 32);
    $missingId = str_repeat('c', 32);
    $mediaId = str_repeat('d', 32);
    $missingMediaId = str_repeat('e', 32);
    $db = new PDO('sqlite:' . $content, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $items = $db->prepare('INSERT INTO content_items (site_id, content_id, created_at, deleted_at) VALUES (?, ?, ?, ?)');
    $items->execute(['restore-test', $itemId, '2020', null]);
    $items->execute(['restore-test', $deletedId, '2020', '2025']);
    $items->execute(['another-site', $missingId, '2020', null]);
    $media = $db->prepare('INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, '
        . 'rights_status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $media->execute(['restore-test', $mediaId, 'test', 'image', 'image/png', 'unverified', '2020']);
    $media->execute(['another-site', $missingMediaId, 'other', 'image', 'image/png', 'unverified', '2020']);
    $items = $media = $db = null;
    $elementsPath = $restored . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
        . DIRECTORY_SEPARATOR . 'website-elements.json';
    $elements = [
        'schema_version' => 1, 'site_id' => 'restore-test', 'enabled' => true,
        'navigation' => [
            ['label' => 'Vorhanden', 'target' => 'content:' . $itemId],
            ['label' => 'Gelöscht', 'target' => 'content:' . $deletedId],
            ['label' => 'Fehlt', 'target' => 'content:' . $missingId],
        ],
        'footer_links' => [], 'footer_note' => '', 'home_enabled' => true, 'home_heading' => '',
        'home_cards' => [
            ['label' => 'Eins', 'target' => 'content:' . $itemId, 'media_id' => $mediaId],
            ['label' => 'Zwei', 'target' => 'content:' . $missingId, 'media_id' => $missingMediaId],
        ],
        'archive_heading' => '', 'archive_cards' => [],
    ];
    $elementsBytes = json_encode($elements, JSON_THROW_ON_ERROR);
    file_put_contents($elementsPath, $elementsBytes);
    $before = [hash_file('sha256', $cms), hash_file('sha256', $content), hash_file('sha256', $elementsPath)];
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && $result['status'] === 'checks_passed_with_warnings'
        && $result['warnings'] === ['website_content_unresolved', 'website_card_media_missing']
        && $result['website_references'] === [
        'content' => ['present' => 2, 'deleted' => 1, 'missing' => 2],
        'card_media' => ['present' => 1, 'missing' => 1],
    ] && $before === [hash_file('sha256', $cms), hash_file('sha256', $content), hash_file('sha256', $elementsPath)],
        'Website-Verweise wurden falsch eingeordnet oder bei der Prüfung verändert: ' . $error);
    $elements['site_id'] = 'another-site';
    file_put_contents($elementsPath, json_encode($elements, JSON_THROW_ON_ERROR));
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine Website-Konfiguration mit falscher Site-ID wurde akzeptiert.');
    unlink($elementsPath);
    $siteConfig = dirname($elementsPath);
    $pluginPath = $siteConfig . DIRECTORY_SEPARATOR . 'plugins.json';
    $calculatorPath = $siteConfig . DIRECTORY_SEPARATOR . 'calculators.json';
    $plugins = ['schema_version' => 1, 'site_id' => 'restore-test', 'plugins' => [
        ['id' => 'plugin-enabled', 'enabled' => true, 'manifest_sha256' => str_repeat('a', 64)],
        ['id' => 'plugin-disabled', 'enabled' => false, 'manifest_sha256' => str_repeat('b', 64)],
    ]];
    $table = ['kind' => 'table', 'id' => 'Example', 'title' => 'Beispiel',
        'columns' => [['key' => 'value', 'label' => 'Wert', 'type' => 'text']], 'rows' => []];
    $calculators = ['schema_version' => 1, 'site_id' => 'restore-test', 'enabled' => false,
        'definitions' => [
            $table + ['status' => 'draft'],
            array_replace($table, ['id' => 'Public', 'status' => 'published']),
            array_replace($table, ['id' => 'Old', 'status' => 'withdrawn']),
        ]];
    file_put_contents($pluginPath, json_encode($plugins, JSON_THROW_ON_ERROR));
    file_put_contents($calculatorPath, json_encode($calculators, JSON_THROW_ON_ERROR));
    $before = [hash_file('sha256', $pluginPath), hash_file('sha256', $calculatorPath)];
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && $result['status'] === 'checks_passed_with_warnings'
        && $result['warnings'] === ['active_plugin_manifests_not_checked'] && $result['plugins'] === [
        'enabled' => 1, 'disabled' => 1, 'manifests_checked' => false,
    ] && $result['calculators'] === [
        'enabled' => false, 'draft' => 1, 'published' => 1, 'withdrawn' => 1,
        'audited_registered'=>0,'audited_public'=>0,'audited_hidden'=>0,
    ] && $before === [hash_file('sha256', $pluginPath), hash_file('sha256', $calculatorPath)],
        'Plugin- oder Rechnerzustand wurde verändert oder falsch eingeordnet: ' . $error);
    $plugins['plugins'][0]['manifest_sha256'] = 'ungueltig';
    file_put_contents($pluginPath, json_encode($plugins, JSON_THROW_ON_ERROR));
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Ein ungültiger Pluginzustand wurde akzeptiert.');
    unlink($pluginPath);
    $calculators['definitions'][0]['status'] = 'ungueltig';
    file_put_contents($calculatorPath, json_encode($calculators, JSON_THROW_ON_ERROR));
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Ein ungültiger Rechnerstatus wurde akzeptiert.');
    unlink($calculatorPath);
    // Portable plugin authorization is preserved alongside the plugin pin.
    $portablePath = $siteConfig . DIRECTORY_SEPARATOR . 'portable-plugins.json';
    $portableHash = static fn(array $value): string => hash('sha256', json_encode($value,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $portableManifest = ['schema' => 1, 'id' => 'ext-wordpress-fixture', 'name' => 'Fixture',
        'version' => '1.0.0', 'license' => 'MIT', 'capabilities' => ['public.notice'],
        'settings' => ['public.notice' => ['text' => 'A fixture notice']]];
    $portableRecord = ['package_kind' => 'json', 'package_sha256' => str_repeat('c', 64),
        'adapter_sha256' => str_repeat('c', 64),
        'source' => ['system' => 'wordpress', 'slug' => 'fixture', 'version' => '1.0',
            'url' => 'https://example.test/fixture', 'license' => 'MIT'],
        'manifest' => $portableManifest, 'manifest_sha256' => $portableHash($portableManifest),
        'approved_at' => '2026-01-01T00:00:00Z'];
    $portableRecord['approval_sha256'] = $portableHash($portableRecord);
    $portableRegistry = ['schema_version' => 1, 'site_id' => 'restore-test', 'releases' => [$portableRecord]];
    file_put_contents($pluginPath, json_encode(['schema_version' => 1, 'site_id' => 'restore-test', 'plugins' => [[
        'id' => $portableManifest['id'], 'enabled' => false, 'manifest_sha256' => $portableRecord['manifest_sha256'],
    ]]], JSON_THROW_ON_ERROR));
    file_put_contents($portablePath, json_encode($portableRegistry, JSON_THROW_ON_ERROR));
    $portablePreimage = hash_file('sha256', $portablePath);
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && $result['plugins']['portable_approved'] === 1
        && $result['plugins']['portable_pins_checked'] === 1 && hash_file('sha256', $portablePath) === $portablePreimage,
        'Externe Paketfreigabe wurde nicht lesend geprüft: ' . $error);
    unlink($portablePath);
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Installierte externe Fassung ohne Freigabe wurde akzeptiert.');
    unlink($pluginPath);
    $portableRegistry['releases'][0]['source']['license'] = 'Tampered';
    file_put_contents($portablePath, json_encode($portableRegistry, JSON_THROW_ON_ERROR));
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Beschädigte externe Freigabe wurde akzeptiert.');
    unlink($portablePath);

    // A preserved operator-pinned calculator is a separate verified public tool, not a generic formula.
    $toolName='fixture-tool.js';$toolScript='/* reviewed fixture */';
    $toolTemplate='<!doctype html><html><head><title>{{HCMS_TITLE}}</title></head><body><main><section id="calc"><form><input id="value"></form></section></main><script src="fixture-tool.js" defer></script></body></html>';
    mkdir($restored.'/content-data/site-resources/templates',0700,true);mkdir($restored.'/content-data/site-resources/assets',0700,true);
    file_put_contents($restored.'/content-data/site-resources/templates/page.html',$toolTemplate);file_put_contents($restored.'/content-data/site-resources/assets/'.$toolName,$toolScript);
    $tool=['title'=>'Fixture tool','description'=>'Reviewed fixture','kind'=>'calculator','page'=>'index.html','anchor'=>'calc','scripts'=>[$toolName]];
    $presentationPath=$restored.'/private/config/trusted-presentation.json';
    file_put_contents($presentationPath,json_encode(['schema'=>1,'site_id'=>'restore-test','pages'=>['index.html'=>['file'=>'templates/page.html','sha256'=>hash('sha256',$toolTemplate),'content_id'=>$itemId,'slots'=>[]]],'assets'=>[$toolName=>['file'=>'assets/'.$toolName,'sha256'=>hash('sha256',$toolScript)]],'audited_tools'=>['fixture-visible'=>$tool,'fixture-hidden'=>$tool]],JSON_THROW_ON_ERROR));
    $toolSettings=$siteConfig.'/audited-calculators.json';file_put_contents($toolSettings,json_encode(['schema_version'=>1,'site_id'=>'restore-test','hidden'=>['fixture-hidden']],JSON_THROW_ON_ERROR));
    $db=new PDO('sqlite:'.$content);$versionId=str_repeat('9',32);$stamp='2020-01-01T00:00:00Z';
    $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['restore-test',$versionId,$itemId,1,'page','default','Fixture tool','fixture-tool','de','plain','"{}"','{}','published',1,str_repeat('8',32),$stamp]);
    $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')->execute(['restore-test',$itemId,$versionId,$stamp,'/fixture-tool']);$db=null;
    $toolBefore=[hash_file('sha256',$content),hash_file('sha256',$presentationPath),hash_file('sha256',$toolSettings)];
    [$code,$stdout,$error]=restoreTestCommand($args);restoreTestExpect($code===0, $error);$toolResult=json_decode($stdout,true,16,JSON_THROW_ON_ERROR);
    restoreTestExpect($code===0&&$toolResult['calculators']['audited_registered']===2&&$toolResult['calculators']['audited_public']===1&&$toolResult['calculators']['audited_hidden']===1,'Geprüfte Werkzeuge fehlen in Wiederherstellungsprüfung: '.$error);
    restoreTestExpect($toolBefore===[hash_file('sha256',$content),hash_file('sha256',$presentationPath),hash_file('sha256',$toolSettings)],'Werkzeugprüfung verändert wiederhergestellte Daten.');
    file_put_contents($restored.'/content-data/site-resources/assets/'.$toolName,'tampered');[$code]=restoreTestCommand($args);restoreTestExpect($code!==0,'Beschädigtes Werkzeugskript bei Wiederherstellung akzeptiert.');
    unlink($presentationPath);unlink($toolSettings);
    $db = new PDO('sqlite:' . $content, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('DELETE FROM content_publications');
    $db->exec('DELETE FROM content_versions');
    $db->exec('DELETE FROM content_items');
    $db->exec('DELETE FROM media_assets');
    $db = null;
    $runtime = var_export($project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'split-runtime.php', true);
    $workflow = var_export($project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'split-editorial-workflow.php', true);
    [$code, , $error] = restoreTestCommand(['-r', "require $runtime; require $workflow; splitWorkflowDatabase();"]);
    restoreTestExpect($code === 0, 'Der Redaktionsablauf konnte nicht initialisiert werden: ' . $error);
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && count($result['databases']) === 3
        && in_array(['name' => 'editorial-workflow.sqlite', 'schema_version' => 4], $result['databases'], true),
        'Die aktuelle Redaktionsdatenbank wurde bei der Wiederherstellung abgelehnt: ' . $error);
    $workflowPath = $state . DIRECTORY_SEPARATOR . 'editorial-workflow.sqlite';
    $db = new PDO('sqlite:' . $workflowPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA user_version = 999');
    $db = null;
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine unbekannte Redaktions-Schemaversion wurde akzeptiert.');
    $db = new PDO('sqlite:' . $workflowPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA user_version = 4');
    $db = null;
    $organization = var_export($project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'split-media-organization.php', true);
    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'media-organization.sqlite', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE media_organization (site_id TEXT NOT NULL, media_id TEXT NOT NULL, '
        . 'folder TEXT NOT NULL, tags_json TEXT NOT NULL, revision TEXT NOT NULL, PRIMARY KEY (site_id, media_id)); '
        . "INSERT INTO media_organization VALUES ('restore-test', 'old-media', 'Altbestand', '[]', 'old-revision'); "
        . 'PRAGMA user_version = 1');
    $db = null;
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && in_array(['name' => 'media-organization.sqlite', 'schema_version' => 1],
        $result['databases'], true), 'Die frühere Medienorganisation wurde abgelehnt: ' . $error);
    [$code, , $error] = restoreTestCommand(['-r', "require $runtime; require $organization; splitMediaOrganizationDatabase(true);"]);
    restoreTestExpect($code === 0, 'Die Medienorganisation konnte nicht initialisiert werden: ' . $error);
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && in_array(['name' => 'media-organization.sqlite', 'schema_version' => 2],
        $result['databases'], true), 'Die Medienorganisation wurde bei der Wiederherstellung abgelehnt: ' . $error);
    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'media-organization.sqlite', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    restoreTestExpect($db->query("SELECT folder FROM media_organization WHERE media_id = 'old-media'")->fetchColumn() === 'Altbestand',
        'Die Schemaerweiterung hat die bisherige Medienorganisation verändert.');
    $db->exec("INSERT INTO media_archive VALUES ('restore-test', 'missing-media', '2026', 'admin')");
    $db = null;
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine verwaiste Medienarchivmarkierung wurde akzeptiert.');
    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'media-organization.sqlite', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('DELETE FROM media_archive');
    $db->exec('PRAGMA user_version = 999');
    $db = null;
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine unbekannte Medienorganisationsversion wurde akzeptiert.');
    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'media-organization.sqlite', null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA user_version = 2');
    $db = null;
    $trash = var_export($project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'split-content-trash.php', true);
    [$code, , $error] = restoreTestCommand(['-r', "require $runtime; require $trash; splitContentTrashDatabase(true);"]);
    restoreTestExpect($code === 0, 'Der Inhaltspapierkorb konnte nicht initialisiert werden: ' . $error);
    $trashPath = $state . DIRECTORY_SEPARATOR . 'content-trash.sqlite';
    $db = new PDO('sqlite:' . $trashPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("INSERT INTO content_trash VALUES ('restore-test', 'item', 'version', '2025', 'actor')");
    $db = null;
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Ein verwaister Inhaltspapierkorb-Eintrag wurde akzeptiert.');
    $db = new PDO('sqlite:' . $content, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("INSERT INTO content_items (site_id, content_id, created_at, deleted_at) VALUES ('restore-test', 'item', '2020', '2025')");
    $db->exec("INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, title, slug, "
        . "language, body_format, body_json, metadata_json, lifecycle, schema_version, created_at) "
        . "VALUES ('restore-test', 'version', 'item', 1, 'page', 'default', 'Test', 'test', 'de', 'plain', "
        . "'\"Text\"', '{}', 'archived', 1, '2020')");
    $db = null;
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && in_array(['name' => 'content-trash.sqlite', 'schema_version' => 1],
        $result['databases'], true), 'Der Inhaltspapierkorb wurde nicht korrekt geprüft: ' . $error);
    $autosave = var_export($project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR
        . 'split-editor-autosave.php', true);
    [$code, , $error] = restoreTestCommand(['-r', "require $runtime; require $autosave; splitEditorAutosaveDatabase(true);"]);
    restoreTestExpect($code === 0, 'Die Editor-Sicherung konnte nicht initialisiert werden: ' . $error);
    [$code, $stdout, $error] = restoreTestCommand($args);
    $result = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    restoreTestExpect($code === 0 && in_array(['name' => 'editor-autosave.sqlite', 'schema_version' => 1],
        $result['databases'], true), 'Die Editor-Sicherung wurde nicht geprüft: ' . $error);
    [$code] = restoreTestCommand([$check, $live, $restored]);
    restoreTestExpect($code === 2, 'Fehlende Bestätigung wurde akzeptiert.');
    [$code] = restoreTestCommand([$check, $live, $live, '--confirm-isolated-copy', '--confirm-offline']);
    restoreTestExpect($code !== 0, 'Die laufende Instanz wurde als Testkopie akzeptiert.');
    [$code] = restoreTestCommand([$check, $live, $live . DIRECTORY_SEPARATOR . 'private',
        '--confirm-isolated-copy', '--confirm-offline']);
    restoreTestExpect($code !== 0, 'Ein verschachteltes Testziel wurde akzeptiert.');
    $manifest = $restored . DIRECTORY_SEPARATOR . 'release-manifest.json';
    file_put_contents($manifest, '{"schemaVersion":999}');
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Ein inkompatibles Release-Manifest wurde akzeptiert.');
    file_put_contents($manifest, '{"schemaVersion":5}');
    unlink($cms);
    if (@link($liveState . DIRECTORY_SEPARATOR . 'cms.sqlite', $cms)) {
        $hardlinksTested = true;
        [$code] = restoreTestCommand($args);
        restoreTestExpect($code !== 0, 'Eine mit der laufenden Instanz verknüpfte Datenbank wurde akzeptiert.');
        unlink($cms);
    }
    restoreTestExpect(copy($liveState . DIRECTORY_SEPARATOR . 'cms.sqlite', $cms), 'Testdatenbank konnte nicht restauriert werden.');

    $db = new PDO('sqlite:' . $content, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA user_version = 99');
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine unbekannte Inhalts-Schemaversion wurde akzeptiert.');
    $db->exec('PRAGMA user_version = 5');
    $db->exec("INSERT INTO content_relations (site_id, relation_id, from_content_id, to_content_id, relation_type, created_at) "
        . "VALUES ('restore-test', 'invalid', 'missing', 'missing', 'related', '2020')");
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Ein ungültiger Fremdschlüssel wurde akzeptiert.');
    $db->exec("DELETE FROM content_relations WHERE relation_id = 'invalid'");
    $db = null;

    $db = new PDO('sqlite:' . $cms, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("UPDATE cms_instance SET site_name = 'Falsch'");
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine abweichende Website-Konfiguration wurde akzeptiert.');
    $db->exec("UPDATE cms_instance SET site_name = 'Restoration test'");
    $db = null;
    $optional = $state . DIRECTORY_SEPARATOR . 'contact.sqlite';
    file_put_contents($optional, 'keine Datenbank');
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine beschädigte optionale Datenbank wurde akzeptiert.');
    unlink($optional);

    $db = new PDO('sqlite:' . $content, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    restoreTestExpect(strtolower((string) $db->query('PRAGMA journal_mode = WAL')->fetchColumn()) === 'wal',
        'WAL-Modus für den Test nicht verfügbar.');
    $db->exec('PRAGMA user_version = 99');
    restoreTestExpect(is_file($content . '-wal'), 'Die WAL-Testdatei fehlt.');
    [$code] = restoreTestCommand($args);
    restoreTestExpect($code !== 0, 'Eine abweichende Schemaversion in der WAL-Datei wurde übersehen.');
    $db->exec('PRAGMA user_version = 5');
    [$code, , $error] = restoreTestCommand($args);
    restoreTestExpect($code === 0, 'Eine konsistente Datenbank mit WAL konnte nicht geprüft werden: ' . $error);
    $db = null;
    [$code, , $error] = restoreTestCommand($args);
    restoreTestExpect($code === 0, 'Die abschließende Prüfung ist fehlgeschlagen: ' . $error);
    fwrite(STDOUT, "Wiederherstellungsprüfungen bestanden. Hardlink: "
        . ($hardlinksTested ? 'geprüft' : 'nicht verfügbar') . ".\n");
} finally {
    $db = null;
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
    if (is_dir($fixture)) {
        restoreTestRemove($fixture);
    }
}
