<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
if (($argv[1] ?? null) === '--child') {
    runRuntimeAssertions($argv[2] ?? '');
    exit(0);
}

if (($argv[1] ?? null) === '--attachment-child') {
    verifyRestrictedAttachments($argv[2] ?? '', $argv[3] ?? '');
    exit(0);
}

runCommand([PHP_BINARY, __DIR__ . '/split-login-identity.php']);
runCommand([PHP_BINARY, __DIR__ . '/split-public-search.php']);
runCommand([PHP_BINARY, __DIR__ . '/split-person-portrait.php']);

$temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-split-runtime-' . bin2hex(random_bytes(8));
$state = $temporaryRoot . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
$siteConfig = $temporaryRoot . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
if (!mkdir($state, 0700, true) || !mkdir($siteConfig, 0700, true)) {
    throw new RuntimeException('Runtime-Testverzeichnisse konnten nicht angelegt werden.');
}

$previousRoot = getenv('CMS_INSTANCE_ROOT');
$previousPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
$password = bin2hex(random_bytes(24));
try {
    $testAssets = $temporaryRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets';
    mkdir($testAssets, 0700, true);
    file_put_contents($testAssets . DIRECTORY_SEPARATOR . 'test-atlas.png', 'test image');
    $siteAssets = $temporaryRoot . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-assets';
    mkdir($siteAssets, 0700, true);
    $testImage = imagecreatetruecolor(2, 2);
    imagepng($testImage, $siteAssets . DIRECTORY_SEPARATOR . 'site-image.png');
    imagepng($testImage, $siteAssets . DIRECTORY_SEPARATOR . 'unselected.png');
    imagedestroy($testImage);
    file_put_contents($siteConfig . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1,
        'site_id' => 'runtime-test',
        'site_key' => 'runtime-test',
        'site_name' => 'Runtime Test',
        'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    $workshopDirectory = $temporaryRoot . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'config';
    mkdir($workshopDirectory, 0700, true);
    file_put_contents($workshopDirectory . DIRECTORY_SEPARATOR . 'workshop-tasks.json', json_encode([
        'schema' => 1, 'page_slug' => 'testseite', 'title' => 'Werkstatt', 'intro' => 'Interne Aufgaben',
        'tasks' => [
            ['id' => 'aufgabe-eins', 'title' => 'Probe <script>', 'location' => 'Ort', 'group' => 'Gruppe',
                'kind' => 'Thema', 'source' => 'https://example.test/quelle', 'note' => 'Eine Aufgabe'],
            ['id' => 'aufgabe-zwei', 'title' => 'Anderes Thema', 'location' => 'Ort', 'group' => 'Gruppe',
                'kind' => 'Thema', 'source' => '', 'note' => 'Eine zweite Aufgabe'],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'initialize-split-databases.php',
        $temporaryRoot,
    ]);
    putenv('CMS_INSTANCE_ROOT=' . $temporaryRoot);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . $password);
    runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'initialize-site.php',
    ]);
    runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'bootstrap-admin.php',
        'runtime-admin',
        'Runtime Admin',
    ]);
    $rightsSource = $temporaryRoot . DIRECTORY_SEPARATOR . 'legacy-rights.json';
    file_put_contents($rightsSource, json_encode([
        'schema' => 1, 'next_id' => 2, 'requests' => [[
            'id' => 1, 'created_at' => '2024-01-01T00:00:00+00:00',
            'updated_at' => '2024-01-01T00:00:00+00:00', 'subject' => '<script>Rechte</script>',
            'owner' => 'Testperson', 'request_type' => 'image', 'source_url' => 'https://example.test/source',
            'media_id' => 12, 'article_slug' => 'testseite', 'status' => 'pending',
            'confirmation' => '', 'confirmation_date' => '', 'scope' => 'Bild', 'notes' => 'Originalnotiz',
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    runCommand([
        PHP_BINARY, $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-legacy-rights.php', $rightsSource,
    ]);
    runCommand([PHP_BINARY, __FILE__, '--child', $projectRoot]);
    verifyHistoryHttp($temporaryRoot, $projectRoot);
    $attachmentRoot = $temporaryRoot . DIRECTORY_SEPARATOR . "attach-check's";
    mkdir($attachmentRoot . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state', 0700, true);
    runCommand([PHP_BINARY, __FILE__, '--attachment-child', $projectRoot, $attachmentRoot]);
    runCommand([PHP_BINARY, __DIR__ . DIRECTORY_SEPARATOR . 'split-workflow-diagnostics.php']);
    fwrite(STDOUT, "Split-Runtime-Tests bestanden.\n");
} finally {
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
    putenv($previousPassword === false ? 'CMS_BOOTSTRAP_PASSWORD' : 'CMS_BOOTSTRAP_PASSWORD=' . $previousPassword);
    removeTestDirectory($temporaryRoot);
}

/** Exercise real attachment paths in a separate PHP process with filesystem restrictions. */
function verifyRestrictedAttachments(string $projectRoot, string $root): void
{
    ini_set('open_basedir', $projectRoot . PATH_SEPARATOR . $root);
    expect(ini_get('open_basedir') !== '', 'Der Test muss die Hosting-Beschränkung aktivieren.');
    putenv('CMS_INSTANCE_ROOT=' . $root);
    require_once $projectRoot . '/core/app/split-runtime.php';
    require_once $projectRoot . '/core/app/split-editorial-workflow.php';
    require_once $projectRoot . '/core/app/split-content-trash.php';
    $state = $root . '/private/state';
    $db = new PDO('sqlite:' . $state . '/content.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('CREATE TABLE test_content (id INTEGER); INSERT INTO test_content VALUES (1)');
    $workflow = splitWorkflowDatabase();
    expect((int) $workflow->query('SELECT COUNT(*) FROM content_db.test_content')->fetchColumn() === 1,
        'Workflow konnte die Inhaltsdatenbank unter open_basedir nicht verbinden.');
    splitWorkflowAttachForPublication($db);
    expect((int) $db->query('PRAGMA editorial_workflow.user_version')->fetchColumn() === 4,
        'Publikationsschutz konnte die Workflow-Datenbank unter open_basedir nicht verbinden.');
    expect(splitAttachContentTrash($db), 'Papierkorb konnte unter open_basedir nicht verbunden werden.');
    $db->exec('BEGIN IMMEDIATE');
    $db->exec('INSERT INTO test_content VALUES (2)');
    $db->exec("INSERT INTO content_trash_db.content_trash VALUES ('test', 'item', 'version', 'now', 'actor')");
    $db->exec('ROLLBACK');
    expect((int) $db->query('SELECT COUNT(*) FROM test_content')->fetchColumn() === 1
        && (int) $db->query('SELECT COUNT(*) FROM content_trash_db.content_trash')->fetchColumn() === 0,
        'Datenbankübergreifende Transaktion wurde nicht vollständig zurückgerollt.');
    try {
        splitAttachStateDatabase($db, "content_db; SELECT 1");
        throw new RuntimeException('Frei wählbarer Datenbankalias wurde nicht abgewiesen.');
    } catch (InvalidArgumentException $expected) {
        // Only the three fixed aliases are supported.
    }
}

function verifyHistoryHttp(string $root, string $projectRoot): void
{
    $sessions = $root . DIRECTORY_SEPARATOR . 'sessions';
    mkdir($sessions, 0700, true);
    $cms = new PDO('sqlite:' . $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $user = $cms->query("SELECT user_id, password_hash FROM cms_users WHERE login_name = 'runtime-admin'")->fetch(PDO::FETCH_ASSOC);
    expect(is_array($user), 'Admin für HTTP-Test fehlt.');
    session_save_path($sessions);
    ini_set('session.use_strict_mode', '0');
    session_id('historytestadmin');
    session_start();
    $_SESSION = [
        'split_admin_user_id' => $user['user_id'],
        'split_password_version' => hash('sha256', $user['password_hash']),
        'split_last_activity' => time(),
    ];
    session_write_close();
    $editor = $cms->query("SELECT user_id, password_hash FROM cms_users WHERE login_name = 'runtime-editor'")->fetch(PDO::FETCH_ASSOC);
    expect(is_array($editor), 'Redaktionskonto für HTTP-Test fehlt.');
    session_id('historytesteditor');
    session_start();
    $_SESSION = [
        'split_admin_user_id' => $editor['user_id'],
        'split_password_version' => hash('sha256', $editor['password_hash']),
        'split_last_activity' => time(),
    ];
    session_write_close();
    $loginToken = bin2hex(random_bytes(32));
    session_id('logintest');
    session_start();
    $_SESSION = ['csrf' => $loginToken];
    session_write_close();
    $reviewLoginToken = bin2hex(random_bytes(32));
    session_id('reviewlogin');
    session_start();
    $_SESSION = ['csrf' => $reviewLoginToken];
    session_write_close();
    $contactToken = bin2hex(random_bytes(32));
    session_id('contacttest');
    session_start();
    $_SESSION = ['csrf' => $contactToken];
    session_write_close();
    $workshopToken = bin2hex(random_bytes(32));
    session_id('workshopvisitor');
    session_start();
    $_SESSION = ['csrf' => $workshopToken];
    session_write_close();
    $secondWorkshopToken = bin2hex(random_bytes(32));
    session_id('workshopvisitor2');
    session_start();
    $_SESSION = ['csrf' => $secondWorkshopToken];
    session_write_close();
    $content = new PDO('sqlite:' . $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'content.sqlite');
    $mediaId = str_repeat('c', 32);
    $mediaDirectory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'native' . DIRECTORY_SEPARATOR . 'media'
        . DIRECTORY_SEPARATOR . $mediaId;
    mkdir($mediaDirectory, 0700, true);
    $testImage = imagecreatetruecolor(1, 1);
    ob_start();
    imagepng($testImage);
    $testImageBytes = ob_get_clean();
    imagedestroy($testImage);
    expect(is_string($testImageBytes), 'Das Medien-Testbild fehlt.');
    file_put_contents($mediaDirectory . DIRECTORY_SEPARATOR . 'original.png', $testImageBytes);
    $testFile = [
        'path' => 'media/' . $mediaId . '/original.png', 'mime_type' => 'image/png',
        'byte_size' => strlen($testImageBytes), 'sha256' => hash('sha256', $testImageBytes),
    ];
    $catalog = [
        'format' => 'hybrid-cms-media-catalog', 'schema_version' => 1, 'site_key' => 'runtime-test',
        'assets' => [[
            'asset_key' => $mediaId, 'legacy_media_id' => '123', 'deleted' => false,
            'legacy_record' => ['legacyArchiveFile' => 'assets/images/legacy.png'], 'files' => [$testFile],
        ]],
    ];
    file_put_contents($root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'media-catalog.json',
        json_encode($catalog, JSON_THROW_ON_ERROR));
    $legacySite = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'site';
    mkdir($legacySite, 0700, true);
    file_put_contents($legacySite . DIRECTORY_SEPARATOR . 'website-elements.json', json_encode([
        'navigation' => ['primary' => [
            ['target' => 'route:topics', 'label' => '<script>Alt</script>'],
            ['target' => 'page:testseite', 'label' => 'Alter Seitenlink'],
            ['target' => 'page:nicht-vorhanden', 'label' => 'Unklar'],
        ]],
        'home' => [
            'main_sections' => [['target' => 'page:testseite', 'label' => 'Alte Karte', 'image_media_id' => 42]],
            'copy' => ['explore_heading' => 'Alte Überschrift'],
        ],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
        . DIRECTORY_SEPARATOR . 'website-elements.json', json_encode([
            'schema_version' => 1, 'site_id' => 'runtime-test', 'enabled' => false,
            'navigation' => [], 'footer_links' => [], 'footer_note' => '',
        ], JSON_THROW_ON_ERROR));
    $content->prepare('UPDATE media_files SET byte_size = ?, checksum = ? WHERE file_id = ?')
        ->execute([strlen($testImageBytes), hash('sha256', $testImageBytes), str_repeat('d', 64)]);
    $content->prepare(
        "INSERT INTO media_asset_sources (site_id, media_id, source_system, legacy_id) "
        . "VALUES (?, ?, 'runtime-test-native', '123')"
    )->execute(['runtime-test', $mediaId]);
    $query = $content->query(
        "SELECT content_id, version_id, version_no FROM content_versions "
        . "WHERE content_id = (SELECT content_id FROM content_versions WHERE slug = 'testseite' LIMIT 1) "
        . "AND version_no IN (1, 5) ORDER BY version_no"
    );
    $versions = $query->fetchAll(PDO::FETCH_ASSOC);
    expect(count($versions) >= 2, 'Fassungen für HTTP-Test fehlen.');
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect(is_resource($socket), 'HTTP-Testport konnte nicht reserviert werden.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $log = $root . DIRECTORY_SEPARATOR . 'http-test.log';
    $mockSocket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect(is_resource($mockSocket), 'KI-Testport konnte nicht reserviert werden.');
    $mockPort = (int) substr(strrchr(stream_socket_get_name($mockSocket, false), ':'), 1);
    fclose($mockSocket);
    $previousAiPort = getenv('CMS19_OLLAMA_PORT');
    $previousMockRoot = getenv('CMS_AI_MOCK_ROOT');
    putenv('CMS19_OLLAMA_PORT=' . $mockPort);
    putenv('CMS_AI_MOCK_ROOT=' . $root);
    $mock = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $mockPort, $projectRoot . DIRECTORY_SEPARATOR . 'tests'
            . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'split-ollama-mock.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $mockPipes
    );
    if (!is_resource($mock)) {
        putenv($previousAiPort === false ? 'CMS19_OLLAMA_PORT' : 'CMS19_OLLAMA_PORT=' . $previousAiPort);
        putenv($previousMockRoot === false ? 'CMS_AI_MOCK_ROOT' : 'CMS_AI_MOCK_ROOT=' . $previousMockRoot);
        throw new RuntimeException('KI-Testserver konnte nicht gestartet werden.');
    }
    fclose($mockPipes[0]);
    $server = proc_open(
        [PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-S', '127.0.0.1:' . $port,
            '-t', $projectRoot . DIRECTORY_SEPARATOR . 'public'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes
    );
    if (!is_resource($server)) {
        proc_terminate($mock);
        proc_close($mock);
        putenv($previousAiPort === false ? 'CMS19_OLLAMA_PORT' : 'CMS19_OLLAMA_PORT=' . $previousAiPort);
        putenv($previousMockRoot === false ? 'CMS_AI_MOCK_ROOT' : 'CMS_AI_MOCK_ROOT=' . $previousMockRoot);
        throw new RuntimeException('HTTP-Testserver konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    try {
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port);
            if ($probe !== false) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(100000);
        }
        expect($ready, 'HTTP-Testserver ist nicht erreichbar.');
        $mockReady = false;
        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $mockPort);
            if ($probe !== false) {
                fclose($probe);
                $mockReady = true;
                break;
            }
            usleep(100000);
        }
        expect($mockReady, 'KI-Testserver ist nicht erreichbar.');
        $publicOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        $metadataUrl = 'http://127.0.0.1:' . $port . '/search-metadata.php';
        file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Eine Sitemap war ohne konfigurierte öffentliche Basisadresse verfügbar.');
        $seoPageUrl = 'http://127.0.0.1:' . $port . '/index.php?seite=testseite';
        $seoPage = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
        expect(is_string($seoPage) && !str_contains($seoPage, 'rel="canonical"')
            && !str_contains($seoPage, 'application/ld+json'),
            'Ohne öffentliche Basisadresse wurden absolute SEO-Daten ausgegeben.');
        $seoHomeUrl = 'http://127.0.0.1:' . $port . '/index.php';
        $seoHome = file_get_contents($seoHomeUrl, false, stream_context_create($publicOptions));
        expect(is_string($seoHome) && !str_contains($seoHome, 'rel="canonical"'),
            'Die Startseite erhielt ohne konfigurierte Basisadresse eine kanonische Adresse.');
        $siteConfigFile = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
            . DIRECTORY_SEPARATOR . 'site.json';
        $siteConfigBytes = file_get_contents($siteConfigFile);
        $siteConfigData = json_decode($siteConfigBytes, true, 8, JSON_THROW_ON_ERROR);
        $siteConfigData['public_base_url'] = 'https://evil.test@example.test/';
        file_put_contents($siteConfigFile, json_encode($siteConfigData, JSON_THROW_ON_ERROR));
        file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Eine ungültige öffentliche Basisadresse wurde akzeptiert.');
        file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Eine ungültige öffentliche Basisadresse wurde für SEO-Daten akzeptiert.');
        $siteConfigData['public_base_url'] = 'https://example.test/unterseite/';
        $siteConfigData['site_description'] = 'Geprüfte öffentliche Beschreibung.';
        file_put_contents($siteConfigFile, json_encode($siteConfigData, JSON_THROW_ON_ERROR));
        $metadataOptions = $publicOptions;
        $metadataOptions['http']['header'] = 'Host: attacker.invalid';
        $seoHome = file_get_contents($seoHomeUrl, false, stream_context_create($metadataOptions));
        expect(is_string($seoHome) && str_contains($seoHome, '<link rel="canonical" href="https://example.test/unterseite/">')
            && !str_contains($seoHome, 'attacker.invalid')
            && str_contains($seoHome, '<meta name="description" content="Geprüfte öffentliche Beschreibung.">')
            && preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $seoHome, $homeSeoJson) === 1,
            'Die Startseite enthält keine korrekten SEO-Daten.');
        $homeSeo = json_decode($homeSeoJson[1], true, 16, JSON_THROW_ON_ERROR);
        expect(($homeSeo['@type'] ?? null) === 'WebSite' && ($homeSeo['name'] ?? null) === 'Runtime Test'
            && ($homeSeo['url'] ?? null) === 'https://example.test/unterseite/',
            'Die strukturierten Daten der Startseite sind ungültig.');
        $defaultHome = file_get_contents($seoHomeUrl . '?sprache=de', false, stream_context_create($publicOptions));
        expect(is_string($defaultHome) && str_contains($defaultHome, 'rel="canonical" href="https://example.test/unterseite/"'),
            'Die explizite Standardsprache erhielt keine kanonische Startseitenadresse.');
        $overviewSeo = file_get_contents($seoHomeUrl . '?ansicht=alle&sprache=de', false, stream_context_create($metadataOptions));
        expect(is_string($overviewSeo)
            && str_contains($overviewSeo, 'rel="canonical" href="https://example.test/unterseite/index.php?ansicht=alle"')
            && str_contains($overviewSeo, '<meta name="description"')
            && str_contains($overviewSeo, '"@type":"CollectionPage"') && !str_contains($overviewSeo, 'attacker.invalid'),
            'Die Übersichtsseite erhielt keine eigenständigen kanonischen Metadaten.');
        foreach (['?q=test', '?ansicht=alle&q=test', '?ansicht=alle&page=2'] as $filteredQuery) {
            $filteredHome = file_get_contents($seoHomeUrl . $filteredQuery, false, stream_context_create($publicOptions));
            expect(is_string($filteredHome) && !str_contains($filteredHome, 'rel="canonical"')
                && !str_contains($filteredHome, 'application/ld+json')
                && stripos(implode("\n", $http_response_header ?? []), 'X-Robots-Tag: noindex, follow') !== false,
                'Eine gefilterte Ansicht erhielt indexierbare SEO-Daten.');
        }
        $sitemap = file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($metadataOptions));
        $sitemapHeaders = implode("\n", $http_response_header ?? []);
        expect(str_contains($sitemapHeaders, '200') && is_string($sitemap)
            && stripos($sitemapHeaders, 'application/xml') !== false
            && str_contains($sitemap, '<loc>https://example.test/unterseite/index.php?seite=testseite</loc>')
            && !str_contains($sitemap, 'suche.php')
            && str_contains($sitemap, '<loc>https://example.test/unterseite/index.php?ansicht=alle</loc>')
            && !str_contains($sitemap, 'ansicht=orte')
            && !str_contains($sitemap, 'redaktionsentwurf') && !str_contains($sitemap, 'attacker.invalid'),
            'Die Sitemap enthält falsche Adressen oder unveröffentlichte Inhalte.');
        $sitemapDocument = new DOMDocument();
        expect($sitemapDocument->loadXML($sitemap), 'Die Sitemap ist kein gültiges XML.');
        $seoPage = file_get_contents($seoPageUrl . '&sprache=de', false, stream_context_create($metadataOptions));
        $seoHeaders = $http_response_header ?? [];
        expect(is_string($seoPage) && str_contains($seoHeaders[0] ?? '', '200')
            && str_contains($seoPage, '<link rel="canonical" href="https://example.test/unterseite/index.php?seite=testseite">')
            && str_contains($seoPage, '<meta property="og:url" content="https://example.test/unterseite/index.php?seite=testseite">')
            && str_contains($seoPage, '<meta name="twitter:card" content="summary">')
            && !str_contains($seoPage, 'attacker.invalid')
            && preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $seoPage, $seoJson) === 1,
            'Die öffentliche Seite enthält falsche oder fehlende SEO-Metadaten.');
        $seoData = json_decode($seoJson[1], true, 16, JSON_THROW_ON_ERROR);
        expect(($seoData['@context'] ?? null) === 'https://schema.org'
            && ($seoData['url'] ?? null) === 'https://example.test/unterseite/index.php?seite=testseite'
            && ($seoData['inLanguage'] ?? null) === 'de',
            'Die strukturierten SEO-Daten enthalten falsche Werte.');
        $missingSeoPage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=redaktionsentwurf',
            false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404') && is_string($missingSeoPage)
            && !str_contains($missingSeoPage, 'rel="canonical"') && !str_contains($missingSeoPage, 'application/ld+json'),
            'Für einen unveröffentlichten Inhalt werden SEO-Daten ausgegeben.');
        $publishedVersion = $content->query(
            "SELECT v.version_id, v.title, v.summary, v.role_key FROM content_versions v "
            . "JOIN content_publications p ON p.version_id = v.version_id AND p.site_id = v.site_id "
            . "WHERE v.slug = 'testseite' AND v.lifecycle = 'published' "
            . 'ORDER BY v.version_no DESC LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        expect(is_array($publishedVersion), 'Eine veröffentlichte Fassung für den SEO-Test fehlt.');
        expect(($seoData['@type'] ?? null) === ($publishedVersion['role_key'] === 'post' ? 'Article' : 'WebPage')
            && ($seoData['headline'] ?? $seoData['name'] ?? null) === $publishedVersion['title']
            && ($seoData['description'] ?? null) === $publishedVersion['summary'],
            'Die SEO-Daten entsprechen nicht der veröffentlichten Fassung.');
        // Temporarily mark only the active publication unlisted, leaving older revisions untouched.
        $metadataRead = $content->prepare('SELECT metadata_json FROM content_versions WHERE version_id = ?');
        $metadataRead->execute([$publishedVersion['version_id']]);
        $originalMetadata = $metadataRead->fetchColumn();
        $metadataRead->closeCursor();
        $metadataUpdate = $content->prepare('UPDATE content_versions SET metadata_json = ? WHERE version_id = ?');
        $unlistedMetadata = json_decode($originalMetadata, false, 64, JSON_THROW_ON_ERROR);
        $unlistedMetadata->public_unlisted = true;
        $metadataUpdate->execute([json_encode($unlistedMetadata, JSON_THROW_ON_ERROR), $publishedVersion['version_id']]);
        try {
            $hidden = file_get_contents($seoPageUrl . '&sprache=de', false, stream_context_create($publicOptions));
            $hiddenHeaders = implode("\n", $http_response_header ?? []);
            expect(str_contains($hiddenHeaders, '200') && stripos($hiddenHeaders, 'X-Robots-Tag: noindex, nofollow') !== false
                && is_string($hidden) && str_contains($hidden, '<meta name="robots" content="noindex, nofollow">')
                && !str_contains($hidden, 'application/ld+json') && !str_contains($hidden, 'rel="canonical"'),
                'Unlisted page must remain directly readable without indexable metadata.');
            foreach (['/index.php?ansicht=alle', '/suche.php?q=testseite',
                '/search-metadata.php?document=sitemap'] as $listing) {
                $listed = file_get_contents('http://127.0.0.1:' . $port . $listing,
                    false, stream_context_create($publicOptions));
                expect(is_string($listed) && !str_contains($listed, 'seite=testseite'),
                    'Unlisted publication exposed by public discovery: ' . $listing);
            }
            $listedApi = file_get_contents('http://127.0.0.1:' . $port . '/api.php',
                false, stream_context_create($publicOptions));
            $apiData = json_decode($listedApi, true, 64, JSON_THROW_ON_ERROR);
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
                && !in_array('testseite', array_column($apiData['data'], 'slug'), true),
                'Unlisted publication exposed by the public API listing.');
            file_get_contents('http://127.0.0.1:' . $port . '/api.php?slug=testseite',
                false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
                'Unlisted publication must not be delivered by the public API.');
        } finally {
            $metadataUpdate->execute([$originalMetadata, $publishedVersion['version_id']]);
        }
        $seoMediaFixture = $content->prepare('SELECT rights_status, alt_text FROM media_assets WHERE media_id = ?');
        $seoMediaFixture->execute([$mediaId]);
        $seoMediaOriginal = $seoMediaFixture->fetch(PDO::FETCH_ASSOC);
        $seoMediaFixture->closeCursor();
        expect(is_array($seoMediaOriginal), 'Das Testmedium für die SEO-Prüfung fehlt.');
        $seoUsage = bin2hex(random_bytes(16));
        $content->prepare('INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, '
            . 'usage_role, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['runtime-test', $seoUsage, $mediaId, $versions[0]['content_id'],
                $publishedVersion['version_id'], 'inline', 0, gmdate('Y-m-d\TH:i:s\Z')]);
        $content->prepare("UPDATE media_assets SET rights_status = 'approved', alt_text = ? WHERE media_id = ?")
            ->execute(['Bild & <Beschreibung>', $mediaId]);
        try {
            $inlineSeo = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
            expect(is_string($inlineSeo) && !str_contains($inlineSeo, 'property="og:image"'),
                'Ein normales Inhaltsbild wurde ohne Titelbildzuordnung als SEO-Bild ausgegeben.');
            $content->prepare("UPDATE content_media_usages SET usage_role = 'cover' WHERE usage_id = ?")
                ->execute([$seoUsage]);
            $coverSeo = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
            $coverUrl = 'https://example.test/unterseite/media.php?id=' . $mediaId . '&file=' . str_repeat('d', 64);
            expect(is_string($coverSeo) && str_contains($coverSeo, '<meta property="og:image" content="'
                . htmlspecialchars($coverUrl, ENT_QUOTES, 'UTF-8') . '">')
                && str_contains($coverSeo, '<meta name="twitter:image"')
                && str_contains($coverSeo, 'content="Bild &amp; &lt;Beschreibung&gt;"')
                && preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $coverSeo, $coverJson) === 1,
                'Das freigegebene Titelbild fehlt oder wird unsicher ausgegeben.');
            $coverData = json_decode($coverJson[1], true, 16, JSON_THROW_ON_ERROR);
            expect(($coverData['image'] ?? null) === $coverUrl, 'Das Titelbild fehlt im JSON-LD.');
            $coverResponse = file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $mediaId
                . '&file=' . str_repeat('d', 64), false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && $coverResponse === $testImageBytes,
                'Das veröffentlichte SEO-Titelbild ist nicht abrufbar.');
            // Historical id-only URLs use the very same delivery handler, but require a listed current publication.
            $legacyMediaUrl = 'http://127.0.0.1:' . $port . '/media.php?id=' . $mediaId;
            $legacyRead = static function (string $url, string $method = 'GET') use ($publicOptions): array {
                $options = $publicOptions; $options['http']['method'] = $method;
                $body = file_get_contents($url, false, stream_context_create($options));
                return [(string)$body, implode("\n", $http_response_header ?? [])];
            };
            [$legacyBody, $legacyHeaders] = $legacyRead($legacyMediaUrl);
            expect($legacyBody === $coverResponse && str_contains($legacyHeaders, ' 200 ')
                && str_contains($legacyHeaders, 'Cache-Control: no-store')
                && str_contains($legacyHeaders, 'X-Content-Type-Options: nosniff'), 'Legacy media delivery parity failed.');
            [$legacyHead, $legacyHeadHeaders] = $legacyRead($legacyMediaUrl, 'HEAD');
            expect($legacyHead === '' && str_contains($legacyHeadHeaders, ' 200 '), 'Legacy media HEAD failed.');
            foreach ([$legacyMediaUrl.'&thumb=320', $legacyMediaUrl.'&x=1', $legacyMediaUrl.'&id='.$mediaId,
                str_replace('id=', 'id%5B%5D=', $legacyMediaUrl), str_replace('id=', '%69d=', $legacyMediaUrl),
                str_replace($mediaId, strtoupper($mediaId), $legacyMediaUrl),
                str_replace($mediaId, str_repeat('f', 32), $legacyMediaUrl)] as $invalidLegacy) {
                expect(str_contains($legacyRead($invalidLegacy)[1], ' 404 '), 'Invalid legacy media alias accepted.');
            }
            expect(str_contains($legacyRead($legacyMediaUrl, 'POST')[1], ' 404 '), 'Legacy media accepted POST.');
            $mediaUsageMetadata=$content->prepare('SELECT DISTINCT v.version_id,v.metadata_json FROM content_media_usages u JOIN content_versions v ON v.site_id=u.site_id AND v.version_id=u.version_id WHERE u.site_id=? AND u.media_id=?');
            $mediaUsageMetadata->execute(['runtime-test',$mediaId]); $mediaUsageRows=$mediaUsageMetadata->fetchAll(PDO::FETCH_ASSOC);
            $mediaUsageMetadata->closeCursor();
            try {
                foreach($mediaUsageRows as $row){
                    $unlistedMediaMetadata=json_decode($row['metadata_json'],false,64,JSON_THROW_ON_ERROR);
                    $unlistedMediaMetadata->public_unlisted=true;
                    $metadataUpdate->execute([json_encode($unlistedMediaMetadata,JSON_THROW_ON_ERROR),$row['version_id']]);
                }
                expect(str_contains($legacyRead($legacyMediaUrl)[1],' 404 ')
                    && str_contains($legacyRead($legacyMediaUrl.'&file='.str_repeat('d',64))[1],' 200 '),
                    'Legacy unlisted media disclosed or explicit known file URL changed.');
            } finally {
                foreach($mediaUsageRows as $row)$metadataUpdate->execute([$row['metadata_json'],$row['version_id']]);
            }
            $content->prepare("UPDATE media_files SET variant_key='thumbnail' WHERE file_id=?")->execute([str_repeat('d',64)]);
            expect(str_contains($legacyRead($legacyMediaUrl)[1],' 404 '), 'Non-original media selected.');
            $content->prepare("UPDATE media_files SET variant_key='original' WHERE file_id=?")->execute([str_repeat('d',64)]);
            $duplicateFileId=str_repeat('a',64);
            $content->prepare('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)')
                ->execute(['runtime-test',$duplicateFileId,$mediaId,'original','media/'.$mediaId.'/duplicate.png','image/png',strlen($testImageBytes),hash('sha256',$testImageBytes)]);
            expect(str_contains($legacyRead($legacyMediaUrl)[1],' 404 '), 'Ambiguous original media alias accepted.');
            $content->prepare('DELETE FROM media_files WHERE file_id=?')->execute([$duplicateFileId]);
            $legacyPath=$mediaDirectory.DIRECTORY_SEPARATOR.'original.png';
            file_put_contents($legacyPath,'corrupt');
            expect(str_contains($legacyRead($legacyMediaUrl)[1],' 404 '), 'Corrupt legacy media delivered.');
            file_put_contents($legacyPath,$testImageBytes);
            $content->prepare("UPDATE media_assets SET rights_status='unverified' WHERE media_id=?")->execute([$mediaId]);
            expect(str_contains($legacyRead($legacyMediaUrl)[1],' 404 '), 'Unverified legacy media delivered.');
            $content->prepare("UPDATE media_assets SET rights_status = 'restricted' WHERE media_id = ?")->execute([$mediaId]);
            expect(str_contains($legacyRead($legacyMediaUrl)[1],' 404 '), 'Revoked legacy media remained accessible.');
            $restrictedSeo = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
            expect(is_string($restrictedSeo) && !str_contains($restrictedSeo, 'property="og:image"')
                && !str_contains($restrictedSeo, 'name="twitter:image"'),
                'Ein nicht freigegebenes Titelbild wurde in SEO-Metadaten veröffentlicht.');
            file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $mediaId
                . '&file=' . str_repeat('d', 64), false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
                'Das eingeschränkte Titelbild blieb öffentlich abrufbar.');
        } finally {
            $content->prepare('DELETE FROM content_media_usages WHERE usage_id = ?')->execute([$seoUsage]);
            $content->prepare('UPDATE media_assets SET rights_status = ?, alt_text = ? WHERE media_id = ?')
                ->execute([$seoMediaOriginal['rights_status'], $seoMediaOriginal['alt_text'], $mediaId]);
        }
        $attackText = '</script><script>alert("seo")</script>';
        $updateSeoFixture = $content->prepare('UPDATE content_versions SET title = ?, summary = ? WHERE version_id = ?');
        $updateSeoFixture->execute([$attackText, $attackText, $publishedVersion['version_id']]);
        $unsafeSeoPage = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
        expect(is_string($unsafeSeoPage) && !str_contains($unsafeSeoPage, $attackText)
            && preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $unsafeSeoPage, $unsafeSeoJson) === 1,
            'SEO-Daten enthalten nicht maskierte HTML- oder Script-Texte.');
        $unsafeSeoData = json_decode($unsafeSeoJson[1], true, 16, JSON_THROW_ON_ERROR);
        expect(($unsafeSeoData['headline'] ?? $unsafeSeoData['name'] ?? null) === $attackText
            && ($unsafeSeoData['description'] ?? null) === $attackText,
            'Maskierte strukturierte SEO-Daten sind nicht verlustfrei lesbar.');
        $updateSeoFixture->execute([$publishedVersion['title'], null, $publishedVersion['version_id']]);
        $emptySeoPage = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
        expect(is_string($emptySeoPage) && str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && !str_contains($emptySeoPage, 'og:description'),
            'Ein fehlender Kurztext verhindert die Ausgabe oder erzeugt eine falsche Beschreibung.');
        $updateSeoFixture->execute([$publishedVersion['title'], $publishedVersion['summary'], $publishedVersion['version_id']]);
        $publicationTimes = $content->prepare(
            'SELECT version_id, published_at, scheduled_at, expires_at FROM content_publications WHERE content_id = ?'
        );
        $publicationTimes->execute([$versions[0]['content_id']]);
        $originalPublications = $publicationTimes->fetchAll(PDO::FETCH_ASSOC);
        $publicationTimes->closeCursor();
        expect($originalPublications !== [], 'Veröffentlichungszeiten für den Sitemap-Test fehlen.');
        $content->prepare('UPDATE content_publications SET published_at = NULL, scheduled_at = ?, expires_at = NULL '
            . 'WHERE content_id = ?')->execute(['2999-01-01T00:00:00Z', $versions[0]['content_id']]);
        $futureSitemap = file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($publicOptions));
        expect(is_string($futureSitemap) && !str_contains($futureSitemap, 'seite=testseite'),
            'Eine zukünftige Veröffentlichung erschien in der Sitemap.');
        $futureSeoPage = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404') && is_string($futureSeoPage)
            && !str_contains($futureSeoPage, 'application/ld+json'),
            'Eine zukünftige Veröffentlichung erzeugte öffentliche SEO-Daten.');
        $content->prepare('UPDATE content_publications SET published_at = ?, scheduled_at = NULL, expires_at = ? '
            . 'WHERE content_id = ?')->execute(['2000-01-01T00:00:00Z', '2001-01-01T00:00:00Z', $versions[0]['content_id']]);
        $expiredSitemap = file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($publicOptions));
        expect(is_string($expiredSitemap) && !str_contains($expiredSitemap, 'seite=testseite'),
            'Eine abgelaufene Veröffentlichung erschien in der Sitemap.');
        $expiredSeoPage = file_get_contents($seoPageUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404') && is_string($expiredSeoPage)
            && !str_contains($expiredSeoPage, 'application/ld+json'),
            'Eine abgelaufene Veröffentlichung erzeugte öffentliche SEO-Daten.');
        $restorePublication = $content->prepare('UPDATE content_publications SET published_at = ?, scheduled_at = ?, '
            . 'expires_at = ? WHERE version_id = ?');
        foreach ($originalPublications as $publication) {
            $restorePublication->execute([$publication['published_at'], $publication['scheduled_at'],
                $publication['expires_at'], $publication['version_id']]);
        }
        $content->prepare('UPDATE content_items SET deleted_at = ? WHERE content_id = ?')
            ->execute([gmdate('Y-m-d\TH:i:s\Z'), $versions[0]['content_id']]);
        $deletedSitemap = file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($publicOptions));
        expect(is_string($deletedSitemap) && !str_contains($deletedSitemap, 'seite=testseite'),
            'Ein gelöschter Inhalt erschien in der Sitemap.');
        $content->prepare('UPDATE content_items SET deleted_at = NULL WHERE content_id = ?')
            ->execute([$versions[0]['content_id']]);
        $robots = file_get_contents($metadataUrl . '?document=robots', false, stream_context_create($publicOptions));
        expect(is_string($robots) && str_contains($robots, 'Disallow: /unterseite/admin')
            && str_contains($robots, 'Sitemap: https://example.test/unterseite/sitemap.xml'),
            'robots.txt enthält falsche Pfade.');
        $headOptions = $publicOptions;
        $headOptions['http']['method'] = 'HEAD';
        $head = file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($headOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && $head === '',
            'Die Sitemap beantwortet HEAD nicht korrekt.');
        $headOptions['http']['method'] = 'POST';
        file_get_contents($metadataUrl . '?document=sitemap', false, stream_context_create($headOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405'),
            'Die Sitemap akzeptiert eine unzulässige Methode.');
        file_put_contents($siteConfigFile, $siteConfigBytes);
        $assetUrl = 'http://127.0.0.1:' . $port . '/admin-assets.php';
        foreach (['css' => 'text/css', 'js' => 'application/javascript'] as $asset => $type) {
            $assetBody = file_get_contents($assetUrl . '?file=' . $asset, false, stream_context_create($publicOptions));
            $assetHeaders = implode("\n", $http_response_header ?? []);
            expect(is_string($assetBody) && strlen($assetBody) > 100 && str_contains($assetHeaders, '200')
                && stripos($assetHeaders, 'Content-Type: ' . $type) !== false
                && stripos($assetHeaders, 'X-Content-Type-Options: nosniff') !== false,
                'Admin-Ressource oder Sicherheitsheader fehlt: ' . $asset);
        }
        foreach (['?file=../app/split-runtime.php', '?file[]=css', '?file=css&extra=js'] as $invalidAsset) {
            file_get_contents($assetUrl . $invalidAsset, false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
                'Die Admin-Ressource akzeptierte einen ungültigen Dateinamen.');
        }
        $loginPage = file_get_contents('http://127.0.0.1:' . $port . '/login.php',
            false, stream_context_create($publicOptions));
        expect(is_string($loginPage) && str_contains($loginPage, 'class="cms-login"')
            && !str_contains($loginPage, 'Redaktionsnavigation')
            && str_contains($loginPage, '</main></body></html>'),
            'Die Anmeldeseite hat keine korrekte Gastansicht.');
        $shellOptions = $publicOptions;
        $shellOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        $editorShell = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($shellOptions));
        expect(is_string($editorShell) && str_contains($editorShell, 'Redaktionsnavigation')
            && str_contains($editorShell, 'admin-media.php') && !str_contains($editorShell, 'admin-rights.php')
            && !str_contains($editorShell, 'admin-site-check.php')
            && !str_contains($editorShell, 'admin-site-portfolio.php')
            && !str_contains($editorShell, 'admin-content-update.php')
            && !str_contains($editorShell, 'admin-legacy-drafts.php')
            && !str_contains($editorShell, 'id="benutzer"')
            && str_contains($editorShell, '</main></div></div></body></html>'),
            'Die Redaktionsnavigation ist unvollständig oder enthält Adminbereiche.');
        expect(preg_match('~<span class="cms-brand-logo">.*?<button type="button" class="cms-sidebar-toggle"'
            . '.*?</button></span>~s', $editorShell) === 1
            && str_contains($editorShell, '<a class="cms-brand-copy" href="admin-dashboard.php">')
            && substr_count($editorShell, 'class="cms-sidebar-toggle"') === 1,
            'Der Seitenleistenschalter muss im CMS-Logo liegen und der Link zur Übersicht erhalten bleiben.');
        $shellOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $adminShell = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($shellOptions));
        foreach (['admin-mail-inbox.php','admin-mail.php','admin-mail-compose.php','admin-mail-settings.php','admin-rights.php'] as $mailPage) {
            $mailBody = file_get_contents('http://127.0.0.1:' . $port . '/' . $mailPage,false,stream_context_create($shellOptions));
            expect(is_string($mailBody) && str_contains(($http_response_header ?? [])[0] ?? '', '200')
                && str_contains($mailBody,'aria-label="E-Mail-Verwaltung"')
                && str_contains($mailBody,'admin-mail-settings.php'), 'Mail-Register fehlt: ' . $mailPage);
        }
        expect(is_string($adminShell) && str_contains($adminShell, 'admin-mail-inbox.php')
            && str_contains($adminShell, 'admin-legacy-drafts.php')
            && str_contains($adminShell, 'admin-site-check.php')
            && str_contains($adminShell, 'admin-site-portfolio.php')
            && str_contains($adminShell, 'admin-content-update.php')
            && str_contains($adminShell, 'id="benutzer"') && str_contains($adminShell, 'id="felddefinitionen"')
            && str_contains($adminShell, 'action="logout.php"')
            && preg_match('/action="logout.php"><input type="hidden" name="csrf" value="[a-f0-9]+"/', $adminShell) === 1,
            'Die Adminnavigation oder der geschützte Logout fehlt.');
        $loggedInLogin = file_get_contents('http://127.0.0.1:' . $port . '/login.php',
            false, stream_context_create($shellOptions));
        expect(is_string($loggedInLogin) && str_contains($loggedInLogin, 'class="cms-login"')
            && !str_contains($loggedInLogin, 'Redaktionsnavigation')
            && str_contains($loggedInLogin, '</main></body></html>'),
            'Die Anmeldung ist mit bestehender Sitzung strukturell ungültig.');
        $homepagePublication = $content->prepare(
            'SELECT p.version_id FROM content_publications p JOIN content_versions v '
            . 'ON v.site_id = p.site_id AND v.version_id = p.version_id '
            . 'WHERE p.content_id = ? AND v.lifecycle = ? '
            . 'ORDER BY COALESCE(p.published_at, p.scheduled_at) DESC, v.version_no DESC LIMIT 1'
        );
        $homepagePublication->execute([$versions[0]['content_id'], 'published']);
        $homepageVersion = $homepagePublication->fetchColumn();
        $homepagePublication->closeCursor();
        expect(is_string($homepageVersion), 'Eine veröffentlichte Fassung für die Startseite fehlt.');
        $homepageUsage = bin2hex(random_bytes(16));
        $content->prepare('INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, '
            . 'usage_role, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['runtime-test', $homepageUsage, $mediaId, $versions[0]['content_id'],
                $homepageVersion, 'body', 0, gmdate('Y-m-d\TH:i:s\Z')]);
        $galleryUrl = 'http://127.0.0.1:' . $port . '/bilderbibliothek.php';
        $gallery = file_get_contents($galleryUrl . '?q=testseite', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($gallery)
            && substr_count($gallery, '<img src="media.php?id=' . $mediaId . '&amp;file=') === 1
            && str_contains($gallery, 'srcset="media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64) . '&amp;thumb=320"')
            && str_contains($gallery, 'bilderbibliothek.php?id=' . $mediaId . '&amp;file=')
            && str_contains($gallery, 'index.php?seite=testseite'),
            'Das Bildarchiv zeigt ein freigegebenes Bild oder seine Zuordnung nicht korrekt.');
        $mediaDetail = file_get_contents($galleryUrl . '?id=' . $mediaId . '&file=' . str_repeat('d', 64),
            false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($mediaDetail)
            && str_contains($mediaDetail, 'Originaldatei öffnen')
            && str_contains($mediaDetail, 'Verwendung im Archiv')
            && str_contains($mediaDetail, 'index.php?seite=testseite'),
            'Die freigegebene Medien-Detailansicht oder ihre Archivverknüpfung fehlt.');
        $mediaSourcePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=testseite',
            false, stream_context_create($publicOptions));
        expect(is_string($mediaSourcePage)
            && str_contains($mediaSourcePage, 'bilderbibliothek.php?id=' . $mediaId . '&amp;file='),
            'Die Medien-Detailseite ist vom zugehörigen Inhalt aus nicht erreichbar.');
        file_get_contents($galleryUrl . '?id=' . $mediaId . '&file=' . str_repeat('e', 64),
            false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die Medien-Detailansicht gab eine nicht verwendete Datei frei.');
        $siteSearchUrl = 'http://127.0.0.1:' . $port . '/suche.php';
        $mediaSearch = file_get_contents($siteSearchUrl . '?q=testseite&typ=media',
            false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($mediaSearch)
            && str_contains($mediaSearch, 'bilderbibliothek.php?id=' . $mediaId . '&amp;file=')
            && str_contains($mediaSearch, 'Medium ·'),
            'Die bereichsübergreifende Suche findet freigegebene Medien nicht.');
        $pageSearch = file_get_contents($siteSearchUrl . '?q=testseite',
            false, stream_context_create($publicOptions));
        expect(is_string($pageSearch) && str_contains($pageSearch, 'index.php?seite=testseite')
            && str_contains($pageSearch, 'name="thema"') && str_contains($pageSearch, 'name="von"'),
            'Die Suche findet veröffentlichte Seiten nicht oder zeigt ihre Filter nicht.');
        foreach (['?typ[]=media', '?thema[]=abc', '?von=3000&bis=1000'] as $invalidSiteSearch) {
            file_get_contents($siteSearchUrl . $invalidSiteSearch, false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
                'Die Suche akzeptierte ungültige Filter.');
        }
        foreach (['?q[]=x', '?page=0', '?page=20002'] as $invalidGallery) {
            file_get_contents($galleryUrl . $invalidGallery, false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Das Bildarchiv akzeptierte eine ungültige Suche.');
        }
        foreach (['?id[]=x&file=x', '?id=' . $mediaId, '?id=' . $mediaId . '&file=invalid'] as $invalidMediaDetail) {
            file_get_contents($galleryUrl . $invalidMediaDetail, false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
                'Die Medien-Detailansicht akzeptierte ungültige Kennungen.');
        }
        $galleryPost = $publicOptions;
        $galleryPost['http']['method'] = 'POST';
        file_get_contents($galleryUrl, false, stream_context_create($galleryPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405'), 'Das Bildarchiv akzeptierte eine POST-Anfrage.');
        $websiteUrl = 'http://127.0.0.1:' . $port . '/admin-website.php';
        file_get_contents($websiteUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Website-Bausteine waren ohne Anmeldung erreichbar.');
        $editorOptions = $publicOptions;
        $editorOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($websiteUrl, false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Redaktionskonten durften Website-Bausteine verwalten.');
        $websiteBody = file_get_contents($websiteUrl, false, stream_context_create($shellOptions));
        expect(is_string($websiteBody) && str_contains($websiteBody, '&lt;script&gt;Alt&lt;/script&gt;')
            && !str_contains($websiteBody, '<script>Alt</script>')
            && str_contains($websiteBody, 'Keine öffentliche Basisadresse eingerichtet')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $websiteBody, $websiteCsrf) === 1
            && preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', $websiteBody, $websiteRevision) === 1,
            'Die geschützte Altansicht oder das Formular der Website-Bausteine fehlt.');
        $websiteSiteBytes = file_get_contents($siteConfigFile);
        $websiteSite = json_decode($websiteSiteBytes, true, 8, JSON_THROW_ON_ERROR);
        $websiteSite['public_base_url'] = 'https://example.test/unterseite/';
        file_put_contents($siteConfigFile, json_encode($websiteSite, JSON_THROW_ON_ERROR));
        $websiteSeo = file_get_contents($websiteUrl, false, stream_context_create($shellOptions));
        expect(is_string($websiteSeo) && str_contains($websiteSeo, 'Suchmaschinen-Basisadresse:')
            && str_contains($websiteSeo, 'https://example.test/unterseite/')
            && str_contains($websiteSeo, 'search-metadata.php?document=sitemap'),
            'Die konfigurierte Suchmaschinen-Basisadresse ist im Backend nicht sichtbar.');
        $websiteSite['public_base_url'] = 'https://evil.test@example.test/';
        file_put_contents($siteConfigFile, json_encode($websiteSite, JSON_THROW_ON_ERROR));
        $websiteSeo = file_get_contents($websiteUrl, false, stream_context_create($shellOptions));
        expect(is_string($websiteSeo) && str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && str_contains($websiteSeo, 'Suchmaschinen-Basisadresse ungültig'),
            'Eine fehlerhafte Suchmaschinen-Konfiguration ist im Backend nicht sichtbar.');
        file_put_contents($siteConfigFile, $websiteSiteBytes);
        $websitePost = $shellOptions;
        $websitePost['http']['method'] = 'POST';
        $websitePost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $websiteConfigFile = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
            . DIRECTORY_SEPARATOR . 'website-elements.json';
        $websiteBeforeProposal = file_get_contents($websiteConfigFile);
        $websitePost['http']['content'] = http_build_query([
            'csrf' => $websiteCsrf[1], 'expected_revision' => $websiteRevision[1],
            'action' => 'prepare-legacy', 'confirm' => '1',
        ]);
        $websiteProposal = file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($websiteProposal)
            && str_contains($websiteProposal, 'Vorbelegung erstellt, nicht gespeichert und nicht aktiviert.')
            && str_contains($websiteProposal, '2 alte Links konnten nicht eindeutig übernommen werden')
            && str_contains($websiteProposal, '1 Bildzuordnungen müssen geprüft')
            && str_contains($websiteProposal, 'value="Alter Seitenlink"')
            && str_contains($websiteProposal, 'value="content:' . $versions[0]['content_id'] . '" selected')
            && str_contains($websiteProposal, 'value="Alte Karte"')
            && file_get_contents($websiteConfigFile) === $websiteBeforeProposal,
            'Die alte Website-Konfiguration wurde unsicher vorbelegt oder ohne Bestätigung gespeichert.');
        $websiteValues = [
            'csrf' => $websiteCsrf[1], 'expected_revision' => $websiteRevision[1], 'action' => 'save', 'enabled' => '1',
            'navigation' => [
                ['label' => 'Start <script>', 'target' => 'route:home'],
                ['label' => 'Öffentliche Seite', 'target' => 'content:' . $versions[0]['content_id']],
                ['label' => 'Kontakt', 'target' => 'route:contact'],
                ['label' => 'Bildarchiv', 'target' => 'route:image-library'],
            ],
            'footer_links' => [['label' => 'Suche & Mehr', 'target' => 'route:search']],
            'footer_note' => 'Fuß <script>',
            'home_enabled' => '1', 'home_heading' => 'Themen <script>',
            'home_cards' => [['label' => 'Karte Eins', 'target' => 'content:' . $versions[0]['content_id'],
                'media_id' => $mediaId]],
            'archive_heading' => 'Archiv', 'archive_cards' => [['label' => '', 'target' => '', 'media_id' => '']],
        ];
        $websitePost['http']['content'] = http_build_query(array_replace($websiteValues, ['csrf' => 'invalid']));
        file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Website-Bausteine konnten ohne CSRF-Token gespeichert werden.');
        $draftContent = $content->query(
            "SELECT content_id FROM content_versions WHERE slug = 'redaktionsentwurf' LIMIT 1"
        )->fetchColumn();
        $badWebsiteValues = $websiteValues;
        $badWebsiteValues['navigation'][1]['target'] = 'content:' . $draftContent;
        $websitePost['http']['content'] = http_build_query($badWebsiteValues);
        $badWebsite = file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400') && is_string($badWebsite)
            && str_contains($badWebsite, 'Neue Inhaltslinks müssen auf veröffentlichte Inhalte zeigen.')
            && str_contains($badWebsite, 'Start &lt;script&gt;'),
            'Ein Entwurfslink wurde akzeptiert oder ungültige Formulareingaben gingen verloren.');
        $badWebsiteValues = $websiteValues;
        $badWebsiteValues['home_cards'][0]['media_id'] = str_repeat('f', 32);
        $websitePost['http']['content'] = http_build_query($badWebsiteValues);
        $badWebsite = file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400') && is_string($badWebsite)
            && str_contains($badWebsite, 'Kartenbilder müssen freigegeben'),
            'Ein nicht zugeordnetes Kartenbild wurde akzeptiert.');
        $websitePost['http']['content'] = http_build_query($websiteValues);
        file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Website-Bausteine konnten nicht gespeichert werden.');
        $websitePublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php',
            false, stream_context_create($publicOptions));
        expect(is_string($websitePublic) && str_contains($websitePublic, 'Start &lt;script&gt;')
            && str_contains($websitePublic, 'index.php?seite=testseite">Öffentliche Seite</a>')
            && str_contains($websitePublic, 'bilderbibliothek.php">Bildarchiv</a>')
            && !str_contains($websitePublic, '>Kontakt</a>') && str_contains($websitePublic, 'Suche &amp; Mehr')
            && str_contains($websitePublic, 'Fuß &lt;script&gt;')
            && str_contains($websitePublic, 'Themen &lt;script&gt;')
            && str_contains($websitePublic, 'index.php?seite=testseite">Karte Eins</a>')
            && str_contains($websitePublic, 'media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64))
            && !str_contains($websitePublic, '<script>'),
            'Aktivierte Website-Bausteine wurden falsch, unsicher oder mit deaktiviertem Kontakt ausgegeben.');
        $content->prepare("UPDATE media_assets SET rights_status = 'restricted' WHERE media_id = ?")->execute([$mediaId]);
        $restrictedCard = file_get_contents('http://127.0.0.1:' . $port . '/index.php',
            false, stream_context_create($publicOptions));
        expect(is_string($restrictedCard) && str_contains($restrictedCard, '>Karte Eins</a>')
            && !str_contains($restrictedCard, 'media.php?id=' . $mediaId),
            'Ein nicht freigegebenes Kartenbild blieb öffentlich sichtbar.');
        $restrictedGallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(is_string($restrictedGallery) && !str_contains($restrictedGallery, 'media.php?id=' . $mediaId),
            'Ein nicht freigegebenes Bild blieb im Bildarchiv sichtbar.');
        $restrictedAdmin = file_get_contents($websiteUrl, false, stream_context_create($shellOptions));
        expect(is_string($restrictedAdmin)
            && str_contains($restrictedAdmin, 'Nicht öffentlich verfügbar: ' . $mediaId)
            && preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', $restrictedAdmin, $restrictedRevision) === 1,
            'Die bestehende Kartenbildzuordnung wurde bei zurückgezogenen Rechten nicht erhalten.');
        $restrictedValues = $websiteValues;
        $restrictedValues['expected_revision'] = $restrictedRevision[1];
        $restrictedValues['footer_note'] = 'Geprüfter Hinweis';
        $websitePost['http']['content'] = http_build_query($restrictedValues);
        file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Eine bestehende, zurückgezogene Bildzuordnung verhinderte unabhängige Änderungen.');
        $content->prepare("UPDATE media_assets SET rights_status = 'approved' WHERE media_id = ?")->execute([$mediaId]);
        $content->prepare('UPDATE content_items SET deleted_at = ? WHERE content_id = ?')
            ->execute([gmdate('Y-m-d\TH:i:s\Z'), $versions[0]['content_id']]);
        $hiddenWebsite = file_get_contents('http://127.0.0.1:' . $port . '/index.php',
            false, stream_context_create($publicOptions));
        expect(is_string($hiddenWebsite) && !str_contains($hiddenWebsite, '>Öffentliche Seite</a>')
            && !str_contains($hiddenWebsite, '>Karte Eins</a>')
            && str_contains($hiddenWebsite, 'keine Startseitenkarten mit veröffentlichten Inhalten'),
            'Ein zurückgezogener Inhalt blieb im Menü oder auf der Startseite sichtbar.');
        $hiddenGallery = file_get_contents($galleryUrl . '?q=testseite', false, stream_context_create($publicOptions));
        expect(is_string($hiddenGallery) && !str_contains($hiddenGallery, 'index.php?seite=testseite'),
            'Ein zurückgezogener Inhalt blieb im Bildarchiv sichtbar.');
        $content->prepare('UPDATE content_items SET deleted_at = NULL WHERE content_id = ?')
            ->execute([$versions[0]['content_id']]);
        $websitePost['http']['content'] = http_build_query($websiteValues);
        file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine veraltete Bearbeitung hat Website-Bausteine überschrieben.');
        $websiteBody = file_get_contents($websiteUrl, false, stream_context_create($shellOptions));
        expect(is_string($websiteBody)
            && preg_match('/name="expected_revision" value="([a-f0-9]{64})"/', $websiteBody, $newWebsiteRevision) === 1,
            'Der neue Bearbeitungsstand der Website-Bausteine fehlt.');
        $websiteValues['expected_revision'] = $newWebsiteRevision[1];
        $websiteValues['enabled'] = '0';
        $websitePost['http']['content'] = http_build_query($websiteValues);
        file_get_contents($websiteUrl, false, stream_context_create($websitePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Website-Bausteine konnten nicht deaktiviert werden.');
        $defaultWebsite = file_get_contents('http://127.0.0.1:' . $port . '/index.php',
            false, stream_context_create($publicOptions));
        expect(is_string($defaultWebsite) && str_contains($defaultWebsite, '<a href="suche.php">Suche</a>')
            && !str_contains($defaultWebsite, 'Suche &amp; Mehr'),
            'Die ursprüngliche Navigation wurde beim Deaktivieren nicht wiederhergestellt.');
        $websiteAudit = $cms->query(
            "SELECT COUNT(*) FROM cms_audit_events WHERE action IN ('website_elements.change_requested', 'website_elements.changed')"
        )->fetchColumn();
        expect((int) $websiteAudit === 6, 'Änderungen an Website-Bausteinen wurden nicht vollständig protokolliert.');
        $content->prepare('DELETE FROM content_media_usages WHERE usage_id = ?')->execute([$homepageUsage]);
        $searchUrl = 'http://127.0.0.1:' . $port . '/suche.php';
        $searchBody = file_get_contents($searchUrl . '?q=testseite', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($searchBody)
            && str_contains($searchBody, 'index.php?seite=testseite')
            && !str_contains($searchBody, 'redaktionsentwurf'),
            'Die Suche zeigt veröffentlichte Inhalte falsch an.');
        $searchBody = file_get_contents($searchUrl . '?q=redaktionsentwurf', false, stream_context_create($publicOptions));
        expect(is_string($searchBody) && str_contains($searchBody, 'Keine passenden veröffentlichten Inhalte oder freigegebenen Medien gefunden.')
            && !str_contains($searchBody, 'index.php?seite=redaktionsentwurf'),
            'Die öffentliche Suche zeigte einen Entwurf.');
        $searchBody = file_get_contents($searchUrl . '?q=%3Cscript%3E', false, stream_context_create($publicOptions));
        expect(is_string($searchBody) && str_contains($searchBody, '&lt;script&gt;')
            && !str_contains($searchBody, '<script>'), 'Die Suche maskierte den Suchbegriff nicht.');
        $searchBody = file_get_contents($searchUrl . '?q=%25', false, stream_context_create($publicOptions));
        expect(is_string($searchBody) && !str_contains($searchBody, 'index.php?seite=testseite'),
            'Ein Platzhalter wurde in der Suche als Wildcard interpretiert.');
        $searchApi = 'http://127.0.0.1:' . $port . '/api.php?q=testseite';
        $searchApiBody = file_get_contents($searchApi, false, stream_context_create($publicOptions));
        $searchApiResult = json_decode((string) $searchApiBody, true, 32, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && ($searchApiResult['data'][0]['slug'] ?? null) === 'testseite'
            && ($searchApiResult['meta']['limit'] ?? null) === 50,
            'Die öffentliche Such-API lieferte kein begrenztes Ergebnis.');
        foreach (['?q[]=x', '?q=test&slug=testseite'] as $invalidSearch) {
            file_get_contents('http://127.0.0.1:' . $port . '/api.php' . $invalidSearch,
                false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Die Such-API akzeptierte eine ungültige Anfrage.');
        }
        $loginUrl = 'http://127.0.0.1:' . $port . '/login.php';
        $loginOptions = ['http' => [
            'method' => 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
            'header' => "Cookie: PHPSESSID=logintest\r\nContent-Type: application/x-www-form-urlencoded",
        ]];
        $loginOptions['http']['content'] = http_build_query([
            'csrf' => 'invalid', 'login_name' => 'runtime-admin', 'password' => 'invalid',
        ]);
        file_get_contents($loginUrl, false, stream_context_create($loginOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Anmeldung akzeptierte ein ungültiges CSRF-Token.');
        $loginOptions['http']['content'] = http_build_query([
            'csrf' => $loginToken, 'login_name' => 'runtime-admin', 'password' => 'invalid',
        ]);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $loginOptions['http']['content'] = http_build_query([
                'csrf' => $loginToken, 'login_name' => $attempt % 2 === 0 ? 'runtime-admin' : 'RUNTIME-ADMIN', 'password' => 'invalid',
            ]);
            $body = file_get_contents($loginUrl, false, stream_context_create($loginOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
                && is_string($body) && str_contains($body, 'Anmeldung fehlgeschlagen.'),
                'Ein zulässiger Anmeldeversuch wurde nicht korrekt verarbeitet.');
        }
        file_get_contents($loginUrl, false, stream_context_create($loginOptions));
        $loginHeaders = $http_response_header ?? [];
        expect(str_contains($loginHeaders[0] ?? '', '429')
            && preg_match('/retry-after:\s*[1-9][0-9]*/i', implode("\n", $loginHeaders)) === 1,
            'Der Anmeldeschutz sperrte überzählige Versuche nicht mit Wartezeit.');
        $throttle = new PDO('sqlite:' . $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . 'login-throttle.sqlite');
        $throttle->exec('UPDATE login_windows SET window_start = 1');
        $throttle = null;
        $loginOptions['http']['content'] = http_build_query([
            'csrf' => $loginToken, 'login_name' => 'Runtime-Admin', 'password' => getenv('CMS_BOOTSTRAP_PASSWORD'),
        ]);
        file_get_contents($loginUrl, false, stream_context_create($loginOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Nach Ablauf der Anmeldesperre ist keine gültige Anmeldung möglich.');
        $loginAudit = $cms->query(
            "SELECT action, actor_id, details_json FROM cms_audit_events "
            . "WHERE action IN ('auth.login_failed', 'auth.login_verified')"
        )->fetchAll(PDO::FETCH_ASSOC);
        $loginActions = array_count_values(array_column($loginAudit, 'action'));
        expect(($loginActions['auth.login_failed'] ?? 0) === 10
            && ($loginActions['auth.login_verified'] ?? 0) === 1,
            'Anmeldeversuche wurden nicht korrekt protokolliert.');
        foreach ($loginAudit as $event) {
            $details = json_decode($event['details_json'], true, 16, JSON_THROW_ON_ERROR);
            expect(($details['remote_address'] ?? null) === '127.0.0.1'
                && $event['actor_id'] === $user['user_id'],
                'Das Anmeldeprotokoll enthält keine direkte Clientadresse oder keinen Akteur.');
        }

        $reviewLogin = $loginOptions;
        $reviewLogin['http']['header'] = "Cookie: PHPSESSID=reviewlogin\r\nContent-Type: application/x-www-form-urlencoded";
        $reviewLogin['http']['content'] = http_build_query([
            'csrf' => $reviewLoginToken, 'login_name' => 'runtime-reviewer', 'password' => 'runtime-reviewer-password-123',
        ]);
        file_get_contents($loginUrl, false, stream_context_create($reviewLogin));
        $reviewHeaders = implode("\n", $http_response_header ?? []);
        expect(str_contains($reviewHeaders, '303') && stripos($reviewHeaders, 'Location: admin-review.php') !== false
            && preg_match('/Set-Cookie:\s*PHPSESSID=([^;]+)/i', $reviewHeaders, $reviewCookie) === 1,
            'Die Prüfanmeldung oder Weiterleitung ist fehlgeschlagen.');
        $reviewOptions = ['http' => [
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => 'Cookie: PHPSESSID=' . $reviewCookie[1],
        ]];
        $reviewUrl = 'http://127.0.0.1:' . $port . '/';
        $reviewPage = file_get_contents($reviewUrl . 'admin-review.php?suche=testseite',
            false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($reviewPage)
            && str_contains($reviewPage, 'testseite') && str_contains($reviewPage, 'preview.php?inhalt=')
            && !str_contains($reviewPage, 'admin-media.php') && !str_contains($reviewPage, 'admin.php'),
            'Die Prüfübersicht oder ihre eingeschränkte Navigation ist fehlerhaft.');
        $reviewPreview = file_get_contents($reviewUrl . 'preview.php?inhalt=' . $versions[0]['content_id']
            . '&fassung=' . $versions[0]['version_id'], false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($reviewPreview)
            && str_contains($reviewPreview, 'admin-review.php') && !str_contains($reviewPreview, 'admin-media.php'),
            'Die Prüfvorschau ist nicht erreichbar oder verweist auf private Medien.');
        $reviewApi = $reviewUrl . 'api-admin.php';
        $reviewTokenBody = file_get_contents($reviewApi, false, stream_context_create($reviewOptions));
        $reviewToken = json_decode((string) $reviewTokenBody, true, 16, JSON_THROW_ON_ERROR)['data']['csrf_token'] ?? null;
        expect(is_string($reviewToken), 'Der Prüfzugang hat kein Sitzungstoken.');
        file_get_contents($reviewApi . '?resource=contents', false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'), 'Die lesende Inhalts-API ist gesperrt.');
        foreach (['tasks', 'evidence', 'relations'] as $resource) {
            file_get_contents($reviewApi . '?resource=' . $resource . '&content_id=' . $versions[0]['content_id'],
                false, stream_context_create($reviewOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
                'Vertrauliche API-Ressource für Prüfzugang erreichbar: ' . $resource);
        }
        $reviewPost = $reviewOptions;
        $reviewPost['http']['method'] = 'POST';
        $reviewPost['http']['header'] .= "\r\nContent-Type: application/json\r\nX-CSRF-Token: " . $reviewToken;
        $reviewPost['http']['content'] = '{"action":"create","title":"Unerlaubt","slug":"unerlaubt","summary":"","body":""}';
        file_get_contents($reviewApi, false, stream_context_create($reviewPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Der Prüfzugang konnte die API verändern.');
        file_get_contents($reviewUrl . 'preview-unsaved.php', false, stream_context_create($reviewPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Der Prüfzugang konnte die Vorschau ungespeicherter Eingaben verwenden.');
        foreach (glob($projectRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'admin*.php') as $adminFile) {
            $name = basename($adminFile);
            if (in_array($name, ['admin-assets.php', 'admin-review.php'], true)) {
                continue;
            }
            file_get_contents($reviewUrl . $name, false, stream_context_create($reviewOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
                'Administrationsseite für Prüfzugang erreichbar: ' . $name);
            file_get_contents($reviewUrl . $name, false, stream_context_create($reviewPost));
            $status = ($http_response_header ?? [])[0] ?? '';
            expect(str_contains($status, '403') || str_contains($status, '405'),
                'Administrationsseite akzeptierte einen schreibenden Prüfzugang: ' . $name);
        }
        $reviewId = $cms->query("SELECT user_id FROM cms_users WHERE login_name = 'runtime-reviewer'")->fetchColumn();
        $changeRole = $cms->prepare("UPDATE cms_user_roles SET role_key = ? WHERE user_id = ?");
        $changeRole->execute(['editor', $reviewId]);
        file_get_contents($reviewUrl . 'admin.php', false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'), 'Eine Beförderung wirkte nicht sofort.');
        $changeRole->execute(['reviewer', $reviewId]);
        file_get_contents($reviewUrl . 'admin.php', false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Eine Herabstufung wirkte nicht sofort.');
        $adminApiUrl = 'http://127.0.0.1:' . $port . '/api-admin.php';
        $adminApiOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '401'),
            'Die Schreib-API war unangemeldet zugänglich.');
        $adminApiOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $adminApiBody = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $adminApiToken = json_decode((string) $adminApiBody, true, 16, JSON_THROW_ON_ERROR)['data']['csrf_token'] ?? null;
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($adminApiToken),
            'Die Schreib-API stellte keinen Sitzungsschutz bereit.');
        $updateUrl = 'http://127.0.0.1:' . $port . '/admin-content-update.php';
        file_get_contents($updateUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Inhaltsupdates waren ohne Anmeldung erreichbar.');
        $updateOptions = $publicOptions;
        $updateOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($updateUrl, false, stream_context_create($updateOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte Inhaltsupdates ausführen.');
        $updateOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $updatePage = file_get_contents($updateUrl, false, stream_context_create($updateOptions));
        expect(is_string($updatePage) && str_contains($updatePage, 'JSON-Inhaltspaket'),
            'Die Vorbereitung eines Inhaltspakets fehlt im Backend.');
        $backupUrl = 'http://127.0.0.1:' . $port . '/admin-backup.php';
        file_get_contents($backupUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Sicherungsanleitung war ohne Anmeldung erreichbar.');
        $backupOptions = $publicOptions;
        $backupOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($backupUrl, false, stream_context_create($backupOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte die administrative Sicherungsanleitung aufrufen.');
        $backupOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $backupPage = file_get_contents($backupUrl, false, stream_context_create($backupOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($backupPage)
            && str_contains($backupPage, 'href="admin-backup.php"')
            && str_contains($backupPage, 'externes, verschlüsseltes Ziel')
            && str_contains($backupPage, 'verify-instance-backup.php')
            && str_contains($backupPage, 'check-restored-instance.php')
            && str_contains($backupPage, 'prüft weder Verschlüsselung noch Wiederherstellbarkeit')
            && str_contains($backupPage, 'Die Aktivierung erfolgt ausschließlich offline'),
            'Die Sicherungsanleitung ist im Backend nicht sichtbar oder beschreibt ihren Umfang falsch.');
        $backupOptions['http']['method'] = 'POST';
        file_get_contents($backupUrl, false, stream_context_create($backupOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405'),
            'Die Sicherungsanleitung akzeptierte eine schreibende Anfrage.');
        $calculatorAdminUrl = 'http://127.0.0.1:' . $port . '/admin-calculators.php';
        $calculatorUrl = 'http://127.0.0.1:' . $port . '/calculator.php';
        file_get_contents($calculatorUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die öffentliche Rechnerausgabe war ohne Aktivierung erreichbar.');
        file_get_contents($calculatorAdminUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Rechnerverwaltung war ohne Anmeldung erreichbar.');
        $calculatorEditorOptions = $publicOptions;
        $calculatorEditorOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorEditorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Rechnerverwaltung war für Redaktionskonten zugänglich.');
        $calculatorOptions = $publicOptions;
        $calculatorOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $calculatorDashboard = file_get_contents('http://127.0.0.1:' . $port . '/admin-dashboard.php',
            false, stream_context_create($calculatorOptions));
        $calculatorEditorDashboard = file_get_contents('http://127.0.0.1:' . $port . '/admin-dashboard.php',
            false, stream_context_create($calculatorEditorOptions));
        expect(is_string($calculatorDashboard) && str_contains($calculatorDashboard, 'href="admin-calculators.php"')
            && is_string($calculatorEditorDashboard) && !str_contains($calculatorEditorDashboard, 'href="admin-calculators.php"'),
            'Der Rechnerbereich ist im Dashboard nicht rollenabhängig sichtbar.');
        // Verify diagnostics are admin-only and never downgrade or overwrite a newer workflow DB.
        $workflowFile = $root . '/private/state/editorial-workflow.sqlite';
        $workflowTestDb = new PDO('sqlite:' . $workflowFile);
        $workflowVersion = (int) $workflowTestDb->query('PRAGMA user_version')->fetchColumn();
        expect($workflowVersion === 4, 'Test-Workflow wurde nicht regulär initialisiert.');
        $workflowTestDb->exec('PRAGMA user_version = 7');
        $workflowTestDb = null;
        $workflowHash = hash_file('sha256', $workflowFile);
        try {
            $diagnoseAdmin = file_get_contents('http://127.0.0.1:' . $port . '/admin-dashboard.php',
                false, stream_context_create($calculatorOptions));
            $diagnoseEditor = file_get_contents('http://127.0.0.1:' . $port . '/admin-dashboard.php',
                false, stream_context_create($calculatorEditorOptions));
            expect(is_string($diagnoseAdmin) && str_contains($diagnoseAdmin, 'Workflow-Diagnose (Administration)')
                && str_contains($diagnoseAdmin, '<code>schema-version</code>')
                && str_contains($diagnoseAdmin, 'Core erwartet:</strong> 4')
                && str_contains($diagnoseAdmin, 'Datenbankschema:</strong> 7')
                && str_contains($diagnoseAdmin, 'Derzeit nicht verfügbar')
                && !str_contains($diagnoseAdmin, $workflowFile)
                && is_string($diagnoseEditor) && !str_contains($diagnoseEditor, 'Workflow-Diagnose (Administration)')
                && str_contains($diagnoseEditor, 'Derzeit nicht verfügbar')
                && hash_file('sha256', $workflowFile) === $workflowHash,
                'Workflow-Diagnose offenbart Pfade, Rechte oder ändert eine neuere Datenbank.');
        } finally {
            $workflowTestDb = new PDO('sqlite:' . $workflowFile);
            $workflowTestDb->exec('PRAGMA user_version = ' . $workflowVersion);
            $workflowTestDb = null;
        }

        $mediaAdminPage = file_get_contents('http://127.0.0.1:' . $port . '/admin-media.php',
            false, stream_context_create($calculatorOptions));
        $mediaEditorPage = file_get_contents('http://127.0.0.1:' . $port . '/admin-media.php',
            false, stream_context_create($calculatorEditorOptions));
        expect(is_string($mediaAdminPage) && str_contains($mediaAdminPage, 'Bildverweise aus Alttexten zuordnen')
            && is_string($mediaEditorPage) && !str_contains($mediaEditorPage, 'Bildverweise aus Alttexten zuordnen'),
            'Der Hinweis zum Legacy-Medienabgleich ist nicht rollenabhängig sichtbar.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin) && str_contains($calculatorAdmin, 'href="admin-calculators.php"')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $calculatorRevision) === 1,
            'Die Rechnerverwaltung ist im Backend nicht sichtbar.');
        $calculatorDefinition = [
            'kind' => 'calculator', 'status' => 'draft', 'id' => 'area', 'title' => 'Fläche',
            'inputs' => [
                ['key' => 'width', 'label' => 'Breite', 'unit' => 'm', 'type' => 'number', 'required' => true],
                ['key' => 'height', 'label' => 'Höhe', 'unit' => 'm', 'type' => 'number', 'required' => true],
            ],
            'formula' => 'width * height', 'unit' => 'm2', 'hints' => [],
        ];
        $calculatorPost = $calculatorOptions;
        $calculatorPost['http']['method'] = 'POST';
        $calculatorPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $calculatorData = ['csrf' => $adminApiToken, 'revision' => $calculatorRevision[1],
            'original_id' => '', 'definition' => json_encode($calculatorDefinition, JSON_THROW_ON_ERROR),
            'example' => '{"width":2.5,"height":4}', 'action' => 'preview'];
        $calculatorPost['http']['content'] = http_build_query($calculatorData);
        $calculatedPreview = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        $calculatorConfigPath = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
            . DIRECTORY_SEPARATOR . 'calculators.json';
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($calculatedPreview)
            && str_contains($calculatedPreview, 'Ergebnis: <output>10 m2</output>')
            && !file_exists($calculatorConfigPath),
            'Die Rechner-Vorschau ist falsch oder hat Daten gespeichert.');
        $calculatorPost['http']['content'] = http_build_query(array_replace($calculatorData, ['action' => 'save', 'csrf' => 'invalid']));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403') && !file_exists($calculatorConfigPath),
            'Die Rechnerverwaltung akzeptierte ein falsches CSRF-Token.');
        $calculatorPost['http']['content'] = http_build_query(array_replace($calculatorData, ['action' => 'save']));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303') && is_file($calculatorConfigPath),
            'Der Rechnerentwurf wurde nicht gespeichert.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl . '?id=area', false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin) && str_contains($calculatorAdmin, 'area')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $currentCalculatorRevision) === 1,
            'Der gespeicherte Rechner ist im Backend nicht auffindbar.');
        $calculatorPost['http']['content'] = http_build_query(array_replace($calculatorData, ['action' => 'save']));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine veraltete Rechnerrevision wurde akzeptiert.');
        $calculatorDefinition['status'] = 'published';
        $calculatorData = array_replace($calculatorData, ['action' => 'save', 'original_id' => 'area',
            'revision' => $currentCalculatorRevision[1],
            'definition' => json_encode($calculatorDefinition, JSON_THROW_ON_ERROR)]);
        $calculatorPost['http']['content'] = http_build_query($calculatorData);
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Ein Rechner wurde ohne ausdrückliche Bestätigung veröffentlicht.');
        $calculatorPost['http']['content'] = http_build_query($calculatorData + ['confirm' => '1']);
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der Rechner konnte nicht ausdrücklich veröffentlicht werden.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin)
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $publishedCalculatorRevision) === 1,
            'Die Rechnerrevision nach der Veröffentlichung fehlt.');
        $calculatorPost['http']['content'] = http_build_query(['csrf' => $adminApiToken,
            'action' => 'availability', 'revision' => $publishedCalculatorRevision[1], 'enabled' => '1']);
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die öffentliche Rechnerausgabe wurde ohne Bestätigung aktiviert.');
        $calculatorPost['http']['content'] = http_build_query(['csrf' => $adminApiToken,
            'action' => 'availability', 'revision' => $publishedCalculatorRevision[1], 'enabled' => '1', 'confirm' => '1']);
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die öffentliche Rechnerausgabe konnte nicht aktiviert werden.');
        $calculatorIndex = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($publicOptions));
        $calculatorPublic = file_get_contents($calculatorUrl, false, stream_context_create($publicOptions));
        expect(is_string($calculatorIndex) && str_contains($calculatorIndex, 'href="calculator.php"')
            && is_string($calculatorPublic) && str_contains($calculatorPublic, 'calculator.php?id=area'),
            'Der veröffentlichte Rechner ist öffentlich nicht auffindbar.');
        $calculateOptions = $publicOptions;
        $calculateOptions['http']['method'] = 'POST';
        $calculateOptions['http']['header'] = 'Content-Type: application/x-www-form-urlencoded';
        $calculateOptions['http']['content'] = http_build_query(['input' => ['width' => '2.5', 'height' => '4']]);
        $calculated = file_get_contents($calculatorUrl . '?id=area', false, stream_context_create($calculateOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($calculated)
            && str_contains($calculated, 'Ergebnis: <output>10 m2</output>'),
            'Der öffentliche Rechner liefert ein falsches Ergebnis.');
        $calculateOptions['http']['content'] = http_build_query(['input' => ['width' => 'ungültig', 'height' => '4']]);
        file_get_contents($calculatorUrl . '?id=area', false, stream_context_create($calculateOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '422'),
            'Der öffentliche Rechner akzeptierte ungültige Zahlen.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin)
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $tableRevision) === 1,
            'Die Rechnerrevision nach der Aktivierung fehlt.');
        $tableDefinition = ['kind' => 'table', 'status' => 'draft', 'id' => 'values', 'title' => 'Tabelle',
            'columns' => [['key' => 'name', 'label' => 'Name', 'type' => 'text']],
            'rows' => [['name' => '<script>alert(1)</script>']]];
        $tableData = ['csrf' => $adminApiToken, 'revision' => $tableRevision[1], 'original_id' => '',
            'action' => 'preview', 'definition' => json_encode($tableDefinition, JSON_THROW_ON_ERROR), 'example' => '{}'];
        $calculatorPost['http']['content'] = http_build_query($tableData);
        $tablePreview = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(is_string($tablePreview) && str_contains($tablePreview, '&lt;script&gt;alert(1)&lt;/script&gt;')
            && !str_contains($tablePreview, '<script>alert(1)</script>'),
            'Die Tabellenvorschau maskierte Zellinhalte nicht sicher.');
        $calculatorPost['http']['content'] = http_build_query(array_replace($tableData, ['action' => 'save']));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der Tabellenentwurf konnte nicht gespeichert werden.');
        file_get_contents($calculatorUrl . '?id=values', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Ein Tabellenentwurf war öffentlich erreichbar.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl . '?id=values', false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin)
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $draftTableRevision) === 1,
            'Die gespeicherte Tabelle fehlt in der Verwaltung.');
        $tableDefinition['status'] = 'published';
        $calculatorPost['http']['content'] = http_build_query(array_replace($tableData, [
            'action' => 'save', 'original_id' => 'values', 'revision' => $draftTableRevision[1],
            'definition' => json_encode($tableDefinition, JSON_THROW_ON_ERROR), 'confirm' => '1',
        ]));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Tabelle konnte nicht ausdrücklich veröffentlicht werden.');
        $tablePublic = file_get_contents($calculatorUrl . '?id=values', false, stream_context_create($publicOptions));
        expect(is_string($tablePublic) && str_contains($tablePublic, '&lt;script&gt;alert(1)&lt;/script&gt;')
            && !str_contains($tablePublic, '<script>alert(1)</script>'),
            'Die öffentliche Tabelle fehlt oder gibt ungeprüftes HTML aus.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin)
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $activeCalculatorRevision) === 1,
            'Die aktuelle Rechnerrevision fehlt.');
        $invalidTableDefinition = $tableDefinition + ['unexpected' => 'ignored?'];
        $calculatorPost['http']['content'] = http_build_query(array_replace($tableData, [
            'action' => 'save', 'original_id' => 'values', 'revision' => $activeCalculatorRevision[1],
            'definition' => json_encode($invalidTableDefinition, JSON_THROW_ON_ERROR), 'confirm' => '1',
        ]));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Unbekannte Felder in einer Rechnerdefinition wurden akzeptiert.');
        $tableDefinition['status'] = 'withdrawn';
        $calculatorPost['http']['content'] = http_build_query(array_replace($tableData, [
            'action' => 'save', 'original_id' => 'values', 'revision' => $activeCalculatorRevision[1],
            'definition' => json_encode($tableDefinition, JSON_THROW_ON_ERROR),
        ]));
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Tabelle konnte nicht zurückgezogen werden.');
        file_get_contents($calculatorUrl . '?id=values', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Eine zurückgezogene Tabelle war öffentlich erreichbar.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl . '?id=values', false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin)
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $withdrawnTableRevision) === 1,
            'Die zurückgezogene Tabelle fehlt in der Verwaltung.');
        $deleteTableData = ['csrf' => $adminApiToken, 'action' => 'delete',
            'revision' => $withdrawnTableRevision[1], 'original_id' => 'values'];
        $calculatorPost['http']['content'] = http_build_query($deleteTableData);
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine Tabelle wurde ohne ausdrückliche Bestätigung gelöscht.');
        $calculatorPost['http']['content'] = http_build_query($deleteTableData + ['confirm' => '1']);
        file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Tabelle konnte nicht bestätigt gelöscht werden.');
        file_get_contents($calculatorAdminUrl . '?id=values', false, stream_context_create($calculatorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die gelöschte Tabelle war in der Verwaltung weiter vorhanden.');
        $calculatorAdmin = file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorOptions));
        expect(is_string($calculatorAdmin)
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $calculatorAdmin, $activeCalculatorRevision) === 1,
            'Die Rechnerrevision nach der Löschung fehlt.');
        $cms->exec("CREATE TRIGGER test_calculator_audit_failure BEFORE INSERT ON cms_audit_events "
            . "WHEN NEW.action = 'calculators.changed' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
        try {
            $calculatorPost['http']['content'] = http_build_query(['csrf' => $adminApiToken,
                'action' => 'availability', 'revision' => $activeCalculatorRevision[1], 'enabled' => '0']);
            file_get_contents($calculatorAdminUrl, false, stream_context_create($calculatorPost));
            $auditFailureHeader = implode("\n", $http_response_header ?? []);
        } finally {
            $cms->exec('DROP TRIGGER test_calculator_audit_failure');
        }
        file_get_contents($calculatorUrl, false, stream_context_create($publicOptions));
        expect(str_contains($auditFailureHeader, 'saved=audit-fehler')
            && str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Ein Auditfehler nach erfolgreichem Deaktivieren wurde nicht eindeutig gemeldet.');
        $updateEntry = static fn(string $slug): array => [
            'slug' => $slug, 'title' => 'Paket <' . $slug . '>', 'excerpt' => '',
            'body' => "# Neuer Text\n\nInhalt", 'type' => 'post', 'body_format' => 'structured',
        ];
        $updatePackage = json_encode(['format' => 'hybrid-cms-content-update-v1', 'entries' => [
            $updateEntry('testseite'), $updateEntry('paket-neu'), $updateEntry('spaeter-belegt'),
            $updateEntry('alte-query-adresse'),
        ]], JSON_THROW_ON_ERROR);
        $boundary = 'runtime-content-update-boundary';
        $multipart = "--$boundary\r\nContent-Disposition: form-data; name=\"csrf\"\r\n\r\n$adminApiToken\r\n"
            . "--$boundary\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nprepare\r\n"
            . "--$boundary\r\nContent-Disposition: form-data; name=\"package\"; filename=\"package.json\"\r\n"
            . "Content-Type: application/json\r\n\r\n$updatePackage\r\n--$boundary--\r\n";
        $updateOptions['http']['method'] = 'POST';
        $updateOptions['http']['header'] .= "\r\nContent-Type: multipart/form-data; boundary=$boundary";
        $updateOptions['http']['content'] = $multipart;
        $updatePreview = file_get_contents($updateUrl, false, stream_context_create($updateOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($updatePreview)
            && str_contains($updatePreview, 'Paket &lt;paket-neu&gt;')
            && str_contains($updatePreview, 'bereits belegt – wird übersprungen')
            && preg_match('/name="generation" value="([a-f0-9]{32})"/', $updatePreview, $updateGeneration) === 1,
            'Das Paket wurde nicht geschützt und sicher zur Prüfung angezeigt.');
        $content->prepare(
            'INSERT INTO content_redirects (site_id, redirect_id, legacy_namespace, legacy_source_id, '
            . 'old_path, new_path, source, created_at, resolution_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(['runtime-test', str_repeat('b', 32), 'test-update', 'test-update',
            '/SPAETER-BELEGT/', '/testseite', 'test', gmdate('Y-m-d\TH:i:s\Z'), 'unresolved']);
        $content->prepare(
            'INSERT INTO content_redirects (site_id, redirect_id, legacy_namespace, legacy_source_id, '
            . 'old_path, new_path, source, created_at, resolution_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute(['runtime-test', str_repeat('c', 32), 'test-update', 'test-update-query',
            '/?seite=alte-query-adresse', '/testseite', 'test', gmdate('Y-m-d\TH:i:s\Z'), 'unresolved']);
        $applyOptions = $publicOptions;
        $applyOptions['http']['method'] = 'POST';
        $applyOptions['http']['header'] = "Cookie: PHPSESSID=historytestadmin\r\nContent-Type: application/x-www-form-urlencoded";
        $applyData = ['csrf' => $adminApiToken, 'action' => 'apply', 'generation' => $updateGeneration[1],
            'package' => base64_encode($updatePackage), 'confirm' => '1'];
        $applyOptions['http']['content'] = http_build_query(array_replace($applyData, ['package' => base64_encode('{}')]));
        file_get_contents($updateUrl, false, stream_context_create($applyOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Ein verändertes Paket konnte nach der Vorschau übernommen werden.');
        $applyOptions['http']['content'] = http_build_query($applyData);
        $updateResult = file_get_contents($updateUrl, false, stream_context_create($applyOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($updateResult)
            && str_contains($updateResult, '1 Entwürfe angelegt; 3 belegte Adressen übersprungen')
            && str_contains($updateResult, 'Letzter gespeicherter Übernahmebericht')
            && str_contains($updateResult, hash('sha256', $updatePackage)),
            'Die Inhaltsübernahme hat freie oder zwischenzeitlich belegte Adressen falsch behandelt.');
        $reportPage = file_get_contents($updateUrl, false, stream_context_create($shellOptions));
        expect(is_string($reportPage) && str_contains($reportPage, hash('sha256', $updatePackage))
            && str_contains($reportPage, 'Angelegt: paket-neu')
            && str_contains($reportPage, 'Übersprungen: spaeter-belegt')
            && str_contains($reportPage, 'Übersprungen: alte-query-adresse'),
            'Der Übernahmebericht war nach einem erneuten Aufruf nicht vollständig sichtbar.');
        $imported = $content->query("SELECT lifecycle, body_format FROM content_versions WHERE slug = 'paket-neu'")
            ->fetch(PDO::FETCH_ASSOC);
        expect(is_array($imported) && $imported['lifecycle'] === 'draft' && $imported['body_format'] === 'structured',
            'Ein Inhaltspaket wurde nicht als strukturierter Entwurf übernommen.');
        file_get_contents($updateUrl, false, stream_context_create($applyOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die bereits verwendete Prüfversion konnte erneut übernommen werden.');
        $updateConfigDirectory = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'config';
        if (!is_dir($updateConfigDirectory)) {
            mkdir($updateConfigDirectory, 0700, true);
        }
        file_put_contents($updateConfigDirectory . DIRECTORY_SEPARATOR . 'content-update-source.json', json_encode([
            'repository' => 'example/content', 'commit' => str_repeat('a', 40),
            'path' => 'content.json', 'sha256' => hash('sha256', $updatePackage),
        ], JSON_THROW_ON_ERROR));
        $githubPage = file_get_contents($updateUrl, false, stream_context_create($shellOptions));
        expect(is_string($githubPage) && str_contains($githubPage, 'GitHub-Paket abrufen und prüfen')
            && str_contains($githubPage, 'example/content'),
            'Die konfigurierte GitHub-Quelle ist im Backend nicht sichtbar.');
        $applyOptions['http']['content'] = http_build_query([
            'csrf' => $adminApiToken, 'action' => 'prepare-github', 'expected_source' => str_repeat('0', 64),
        ]);
        file_get_contents($updateUrl, false, stream_context_create($applyOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine geänderte GitHub-Quelle wurde ohne erneute Bestätigung akzeptiert.');
        $siteCheckUrl = 'http://127.0.0.1:' . $port . '/admin-site-check.php';
        file_get_contents($siteCheckUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Website-Prüfung war ohne Anmeldung erreichbar.');
        $siteCheckOptions = $publicOptions;
        $siteCheckOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($siteCheckUrl, false, stream_context_create($siteCheckOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte die Website-Prüfung aufrufen.');
        $siteCheckOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $siteCheckBody = file_get_contents($siteCheckUrl, false, stream_context_create($siteCheckOptions));
        expect(is_string($siteCheckBody) && str_contains($siteCheckBody, 'Keine Websites konfiguriert'),
            'Die Website-Prüfung zeigt die fehlende Konfiguration nicht an.');
        $privateConfig = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'config';
        if (!is_dir($privateConfig)) {
            mkdir($privateConfig, 0700, true);
        }
        file_put_contents($privateConfig . DIRECTORY_SEPARATOR . 'sites.json', json_encode([
            'version' => 1,
            'sites' => [[
                'id' => 'example', 'base_url' => 'https://example.test/',
                'canonical_host' => 'example.test', 'expected_title' => 'Start',
                'detail_pages' => [['path' => 'detail', 'expected_title' => 'Detail']],
                'portfolio' => ['name' => 'Testseite', 'brand' => 'Testmarke',
                    'market' => 'DE', 'locale' => 'de-DE', 'theme' => 'Standard'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $statusUrl = 'http://127.0.0.1:' . $port . '/theme-status.php';
        file_get_contents($statusUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die Theme-Statusschnittstelle ist ohne Freigabe erreichbar.');
        $peerToken = bin2hex(random_bytes(32));
        file_put_contents($privateConfig . DIRECTORY_SEPARATOR . 'theme-status.json', json_encode([
            'schema' => 1, 'tokens' => [$peerToken],
        ], JSON_THROW_ON_ERROR));
        $statusOptions = $publicOptions;
        $statusOptions['http']['header'] = 'Authorization: Bearer ' . str_repeat('0', 64);
        file_get_contents($statusUrl, false, stream_context_create($statusOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die Theme-Statusschnittstelle akzeptiert ein falsches Token.');
        $statusOptions['http']['header'] = 'Authorization: Bearer ' . $peerToken;
        $statusBody = file_get_contents($statusUrl, false, stream_context_create($statusOptions));
        $statusData = json_decode($statusBody, true, 8, JSON_THROW_ON_ERROR);
        expect(($statusData['site_id'] ?? null) === 'runtime-test' && ($statusData['theme_id'] ?? null) === 'nordlicht'
            && ($statusData['theme_version'] ?? null) === '1.0.0' && !str_contains($statusBody, $peerToken),
            'Die geschützte Theme-Statusschnittstelle lieferte falsche Daten.');
        unlink($privateConfig . DIRECTORY_SEPARATOR . 'theme-status.json');
        $siteCheckBody = file_get_contents($siteCheckUrl, false, stream_context_create($siteCheckOptions));
        expect(is_string($siteCheckBody) && str_contains($siteCheckBody, 'https://example.test/')
            && str_contains($siteCheckBody, 'Website jetzt prüfen'),
            'Ein konfiguriertes Prüfziel ist im Backend nicht sichtbar.');
        $portfolioUrl = 'http://127.0.0.1:' . $port . '/admin-site-portfolio.php';
        file_get_contents($portfolioUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Das Website-Portfolio war ohne Anmeldung erreichbar.');
        $portfolioOptions = $publicOptions;
        $portfolioOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($portfolioUrl, false, stream_context_create($portfolioOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte das Website-Portfolio lesen.');
        $portfolioOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $portfolio = file_get_contents($portfolioUrl . '?q=Testmarke&market=DE',
            false, stream_context_create($portfolioOptions));
        expect(is_string($portfolio) && str_contains($portfolio, 'Testseite')
            && str_contains($portfolio, 'https://example.test/admin.php')
            && str_contains($portfolio, '1 von 1 Treffern'),
            'Das Website-Portfolio zeigt oder filtert konfigurierte Sites falsch.');
        $portfolio = file_get_contents($portfolioUrl . '?q=nicht-vorhanden',
            false, stream_context_create($portfolioOptions));
        expect(is_string($portfolio) && str_contains($portfolio, '0 von 1 Treffern')
            && !str_contains($portfolio, 'https://example.test/admin.php'),
            'Die Suche im Website-Portfolio filtert nicht.');
        $siteCheckOptions['http']['method'] = 'POST';
        $siteCheckOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $siteCheckOptions['http']['content'] = http_build_query(['csrf' => 'invalid', 'site' => 'example']);
        file_get_contents($siteCheckUrl, false, stream_context_create($siteCheckOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Website-Prüfung akzeptierte ein ungültiges CSRF-Token.');
        $siteCheckOptions['http']['content'] = http_build_query(['csrf' => $adminApiToken, 'site' => 'unknown']);
        file_get_contents($siteCheckUrl, false, stream_context_create($siteCheckOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Website-Prüfung akzeptierte ein nicht konfiguriertes Ziel.');
        $taskSiteQuery = $content->prepare('SELECT site_id FROM content_items WHERE content_id = ?');
        $taskSiteQuery->execute([$versions[0]['content_id']]);
        $taskSite = $taskSiteQuery->fetchColumn();
        $taskSiteQuery->closeCursor();
        expect(is_string($taskSite), 'Die Website für den Aufgabentest fehlt.');
        $editorialTaskId = bin2hex(random_bytes(16));
        $content->prepare(
            'INSERT INTO editorial_tasks (site_id, task_id, content_id, field_key, task_type, status, created_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$taskSite, $editorialTaskId, $versions[0]['content_id'], 'test-field',
            'complete_field', 'pending', gmdate('Y-m-d\TH:i:s\Z')]);
        $tasksUrl = 'http://127.0.0.1:' . $port . '/admin-tasks.php';
        $tasksOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Redaktionsaufgaben waren anonym erreichbar.');
        $tasksOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht-Admins konnten die vertrauliche Aufgabenliste lesen.');
        $tasksOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $tasksBody = file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($tasksBody)
            && str_contains($tasksBody, $editorialTaskId) && str_contains($tasksBody, 'test-field'),
            'Die offene Redaktionsaufgabe wurde nicht angezeigt.');
        $tasksOptions['http']['method'] = 'POST';
        $tasksOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $taskChange = ['csrf' => 'invalid', 'task_id' => $editorialTaskId, 'expected' => 'pending', 'status' => 'in_progress'];
        $tasksOptions['http']['content'] = http_build_query($taskChange);
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Eine Aufgabenänderung ohne CSRF-Schutz war möglich.');
        $taskChange['csrf'] = $adminApiToken;
        $tasksOptions['http']['content'] = http_build_query($taskChange);
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Die Aufgabe konnte nicht in Bearbeitung genommen werden.');
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine veraltete Aufgabenänderung wurde akzeptiert.');
        $tasksOptions['http']['content'] = http_build_query(array_replace($taskChange, ['expected' => 'in_progress', 'status' => 'done']));
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine fehlende Angabe wurde manuell als erledigt markiert.');
        $tasksOptions['http']['content'] = http_build_query(array_replace($taskChange, ['expected' => 'in_progress', 'status' => 'pending']));
        file_get_contents($tasksUrl, false, stream_context_create($tasksOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Die Aufgabe konnte nicht wieder geöffnet werden.');
        $taskEvents = $cms->prepare(
            "SELECT COUNT(*) FROM cms_audit_events WHERE object_id = ? AND action = 'editorial.task.status_changed'"
        );
        $taskEvents->execute([$editorialTaskId]);
        expect((int) $taskEvents->fetchColumn() === 2, 'Aufgabenänderungen wurden nicht protokolliert.');
        $taskEvents->closeCursor();
        $workshopUrl = 'http://127.0.0.1:' . $port . '/admin-workshop.php';
        $workshopOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Werkstatt war unangemeldet zugänglich.');
        $workshopOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Werkstatt war ohne Adminrolle zugänglich.');
        $workshopOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $workshopBody = file_get_contents($workshopUrl . '?q=Probe', false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && is_string($workshopBody) && str_contains($workshopBody, 'Probe &lt;script&gt;')
            && !str_contains($workshopBody, 'Anderes Thema')
            && preg_match('/name="state_revision" value="([a-f0-9]{64})"/', $workshopBody, $workshopRevision) === 1
            && preg_match('/name="catalog_revision" value="([a-f0-9]{64})"/', $workshopBody, $workshopCatalogRevision) === 1,
            'Werkstattaufgaben wurden nicht sicher und durchsuchbar angezeigt.');
        $workshopData = [
            'csrf' => $adminApiToken, 'task_id' => 'aufgabe-eins', 'status' => 'review',
            'content_id' => $versions[0]['content_id'], 'state_revision' => $workshopRevision[1],
            'catalog_revision' => $workshopCatalogRevision[1],
        ];
        $workshopOptions['http']['method'] = 'POST';
        $workshopOptions['http']['header'] = "Cookie: PHPSESSID=historytesteditor\r\nContent-Type: application/x-www-form-urlencoded";
        $workshopOptions['http']['content'] = http_build_query($workshopData);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Ein Redaktionskonto konnte Werkstattdaten ändern.');
        $workshopOptions['http']['header'] = "Cookie: PHPSESSID=historytestadmin\r\nContent-Type: application/x-www-form-urlencoded";
        $workshopOptions['http']['content'] = http_build_query(array_replace($workshopData, ['csrf' => 'invalid']));
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Ein Werkstattupdate ohne CSRF-Schutz war möglich.');
        $workshopOptions['http']['content'] = http_build_query(array_replace($workshopData, ['content_id' => str_repeat('f', 32)]));
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Ein unbekannter Werkstattinhalt wurde zugeordnet.');
        $workshopOptions['http']['content'] = http_build_query($workshopData);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Die Werkstattaufgabe konnte nicht gespeichert werden.');
        $workshopPath = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . 'workshop-status.json';
        $workshopState = json_decode((string) file_get_contents($workshopPath), true, 16, JSON_THROW_ON_ERROR);
        expect(($workshopState['statuses']['aufgabe-eins'] ?? null) === 'review'
            && ($workshopState['links']['aufgabe-eins'] ?? null) === $versions[0]['content_id'],
            'Werkstattstatus oder ausdrückliche Inhaltszuordnung fehlt.');
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Ein veralteter Werkstattstand wurde akzeptiert.');
        $workshopOptions['http']['method'] = 'GET';
        unset($workshopOptions['http']['content']);
        $workshopBody = file_get_contents($workshopUrl . '?q=Probe', false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && str_contains((string) $workshopBody, 'Zugeordneten Inhalt öffnen')
            && preg_match('/name="state_revision" value="([a-f0-9]{64})"/', (string) $workshopBody, $newWorkshopRevision) === 1,
            'Die gespeicherte Werkstattzuordnung wurde nicht angezeigt.');
        $content->prepare("UPDATE content_items SET deleted_at = '2024-01-01' WHERE content_id = :id")
            ->execute(['id' => $versions[0]['content_id']]);
        $workshopBody = file_get_contents($workshopUrl . '?q=Probe', false, stream_context_create($workshopOptions));
        expect(str_contains((string) $workshopBody, 'Der zugeordnete Inhalt ist nicht mehr verfügbar.')
            && !str_contains((string) $workshopBody, 'Zugeordneten Inhalt öffnen'),
            'Eine gelöschte Werkstattzuordnung wurde nicht als fehlend angezeigt.');
        $content->prepare('UPDATE content_items SET deleted_at = NULL WHERE content_id = :id')
            ->execute(['id' => $versions[0]['content_id']]);
        $workshopData['state_revision'] = $newWorkshopRevision[1];
        $workshopOptions['http']['method'] = 'POST';
        $workshopOptions['http']['content'] = http_build_query($workshopData);
        $catalogPath = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'config'
            . DIRECTORY_SEPARATOR . 'workshop-tasks.json';
        $catalogBytes = file_get_contents($catalogPath);
        file_put_contents($catalogPath, $catalogBytes . ' ');
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Ein geänderter Werkstattkatalog wurde nicht erkannt.');
        file_put_contents($catalogPath, $catalogBytes);
        $workshopOptions['http']['content'] = http_build_query(array_replace($workshopData, [
            'status' => 'done', 'content_id' => '',
        ]));
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Eine Werkstattzuordnung konnte nicht entfernt werden.');
        $workshopState = json_decode((string) file_get_contents($workshopPath), true, 16, JSON_THROW_ON_ERROR);
        expect(($workshopState['statuses']['aufgabe-eins'] ?? null) === 'done'
            && !isset($workshopState['links']['aufgabe-eins']),
            'Der Werkstattstatus oder die entfernte Zuordnung wurde nicht gespeichert.');
        $workshopAudit = $cms->query(
            "SELECT COUNT(*) FROM cms_audit_events WHERE action = 'workshop.task.updated' AND object_id = 'aufgabe-eins'"
        )->fetchColumn();
        expect((int) $workshopAudit === 2, 'Werkstattänderungen wurden nicht protokolliert.');
        $badCatalog = json_decode($catalogBytes, true, 32, JSON_THROW_ON_ERROR);
        $badCatalog['tasks'][] = $badCatalog['tasks'][0];
        file_put_contents($catalogPath, json_encode($badCatalog, JSON_THROW_ON_ERROR));
        $workshopOptions['http']['method'] = 'GET';
        unset($workshopOptions['http']['content']);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Ein Werkstattkatalog mit doppelten Aufgaben wurde akzeptiert.');
        file_put_contents($catalogPath, $catalogBytes);
        rename($workshopPath, $workshopPath . '.missing');
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Ein fehlender protokollierter Werkstattstatus wurde stillschweigend zurückgesetzt.');
        rename($workshopPath . '.missing', $workshopPath);
        $publicWorkshop = 'http://127.0.0.1:' . $port . '/workshop.php';
        $visitorOptions = ['http' => [
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => 'Cookie: PHPSESSID=workshopvisitor',
        ]];
        $disabledWorkshop = file_get_contents($publicWorkshop . '?aufgabe=aufgabe-zwei', false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($disabledWorkshop)
            && str_contains($disabledWorkshop, 'Einsendungen werden derzeit nicht angenommen')
            && !str_contains($disabledWorkshop, 'name="attachment"'),
            'Deaktivierter Werkstatteingang muss lesbar bleiben, aber ohne Einsendeformular.');
        $disabledPost = $visitorOptions;
        $disabledPost['http']['method'] = 'POST';
        $disabledPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $disabledPost['http']['content'] = http_build_query(['task' => 'aufgabe-zwei']);
        file_get_contents($publicWorkshop, false, stream_context_create($disabledPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Deaktivierter Eingang akzeptiert Einsendungen.');
        $publishedWorkshopPage = 'http://127.0.0.1:' . $port . '/index.php?seite=testseite';
        $publishedBody = file_get_contents($publishedWorkshopPage, false, stream_context_create($visitorOptions));
        expect(!str_contains((string) $publishedBody, 'href="workshop.php"'), 'Die deaktivierte Werkstatt wurde verlinkt.');
        $workshopOptions['http']['method'] = 'POST';
        $workshopOptions['http']['content'] = http_build_query([
            'csrf' => $adminApiToken, 'action' => 'settings', 'enabled' => '1', 'expected' => '0',
        ]);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der Werkstatteingang konnte nicht aktiviert werden.');
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine veraltete Werkstatteinstellung wurde akzeptiert.');
        $publishedBody = file_get_contents($publishedWorkshopPage, false, stream_context_create($visitorOptions));
        expect(str_contains((string) $publishedBody, 'href="workshop.php"'), 'Der öffentliche Werkstattlink fehlt.');
        $visitorBody = file_get_contents($publicWorkshop . '?aufgabe=aufgabe-zwei', false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && str_contains((string) $visitorBody, 'Beitrag an die Redaktion'),
            'Das veröffentlichte Werkstattformular fehlt.');
        $themePreviewOptions = $publicOptions;
        $themePreviewOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $themePage = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false,
            stream_context_create($themePreviewOptions));
        expect(is_string($themePage) && preg_match('/href="index\.php\?(theme_preview=klar[^"]+)"/', $themePage, $workshopPreview) === 1,
            'Der Theme-Vorschau-Link fehlt.');
        $previewQuery = html_entity_decode($workshopPreview[1], ENT_QUOTES, 'UTF-8');
        $previewWorkshopUrl = $publicWorkshop . '?aufgabe=aufgabe-zwei&' . $previewQuery;
        $previewWorkshop = file_get_contents($previewWorkshopUrl, false, stream_context_create($themePreviewOptions));
        expect(is_string($previewWorkshop) && str_contains($previewWorkshop, 'Einsendungen sind in der Theme-Vorschau deaktiviert')
            && !str_contains($previewWorkshop, 'name="attachment"'), 'Die Vorschau zeigte ein aktives Werkstattformular.');
        $previewPost = $themePreviewOptions;
        $previewPost['http']['method'] = 'POST';
        $previewPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $previewPost['http']['content'] = http_build_query(['csrf' => $adminApiToken, 'task' => 'aufgabe-zwei',
            'message' => 'Darf nicht gespeichert werden']);
        file_get_contents($previewWorkshopUrl, false, stream_context_create($previewPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'In der Theme-Vorschau wurde eine Werkstatteinsendung angenommen.');
        $submission = [
            'csrf' => 'invalid', 'task' => 'aufgabe-zwei', 'message' => '<script>Privat</script>',
            'name' => 'Test', 'email' => 'test@example.test', 'source' => '', 'rights' => 'unknown', 'consent' => '1',
        ];
        $visitorOptions['http']['method'] = 'POST';
        $visitorOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $visitorOptions['http']['content'] = http_build_query($submission);
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Eine Werkstatteinsendung ohne CSRF-Schutz wurde akzeptiert.');
        $submission['csrf'] = $workshopToken;
        $visitorOptions['http']['content'] = http_build_query(array_replace($submission, ['consent' => '0']));
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine unbestätigte Einsendung wurde akzeptiert.');
        $visitorOptions['http']['content'] = http_build_query($submission);
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Die private Texteinsendung wurde nicht gespeichert.');
        $visitorOptions['http']['content'] = http_build_query(array_replace($submission, ['task' => 'aufgabe-eins']));
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine erledigte Aufgabe nahm eine Einsendung an.');
        $image = imagecreatetruecolor(1, 1);
        ob_start();
        imagepng($image);
        $workshopPng = ob_get_clean();
        imagedestroy($image);
        expect(is_string($workshopPng), 'Das Werkstatt-Testbild fehlt.');
        $boundary = 'test' . bin2hex(random_bytes(12));
        $parts = array_replace($submission, ['message' => '', 'source' => 'Eigene Aufnahme', 'location_consent' => '1', 'latitude' => '53.04', 'longitude' => '8.57', 'accuracy' => '12']);
        $multipart = '';
        foreach ($parts as $field => $value) {
            $multipart .= "--$boundary\r\nContent-Disposition: form-data; name=\"$field\"\r\n\r\n$value\r\n";
        }
        $multipart .= "--$boundary\r\nContent-Disposition: form-data; name=\"attachment\"; filename=\"probe.png\"\r\n"
            . "Content-Type: image/png\r\n\r\n$workshopPng\r\n--$boundary--\r\n";
        $visitorOptions['http']['header'] = "Cookie: PHPSESSID=workshopvisitor\r\nContent-Type: multipart/form-data; boundary=$boundary";
        $visitorOptions['http']['content'] = str_replace($workshopPng, "\x00\x01\x02\x03", $multipart);
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Ein ungültiger Dateityp wurde akzeptiert.');
        $visitorOptions['http']['content'] = str_replace('Eigene Aufnahme', '', $multipart);
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine Datei ohne Herkunft wurde akzeptiert.');
        $visitorOptions['http']['content'] = $multipart;
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Die Quarantäneeinsendung wurde nicht gespeichert.');
        $inboxPath = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . 'workshop-inbox.sqlite';
        $inboxDb = new PDO('sqlite:' . $inboxPath);
        $entriesQuery = $inboxDb->query('SELECT site_id, entry_id, file_name FROM workshop_entries ORDER BY file_name IS NULL');
        $workshopEntries = $entriesQuery->fetchAll(PDO::FETCH_ASSOC);
        $entriesQuery->closeCursor();
        expect(count($workshopEntries) === 2 && $workshopEntries[0]['file_name'] === 'probe.png',
            'Der private Werkstatteingang enthält falsche Daten.');
        $attachmentId = $workshopEntries[0]['entry_id'];
        $attachmentPath = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
            . DIRECTORY_SEPARATOR . 'workshop-uploads' . DIRECTORY_SEPARATOR . $attachmentId . DIRECTORY_SEPARATOR . 'original';
        expect(file_get_contents($attachmentPath) === $workshopPng, 'Die Datei wurde nicht in Quarantäne gespeichert.');
        $workshopOptions['http']['method'] = 'GET';
        unset($workshopOptions['http']['content']);
        $workshopBody = file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains((string) $workshopBody, '&lt;script&gt;Privat&lt;/script&gt;')
            && !str_contains((string) $workshopBody, '<script>Privat</script>'),
            'Private Werkstatteingaben wurden nicht sicher angezeigt.');
        expect(str_contains((string) $workshopBody, '53.04, 8.57') && str_contains((string) $workshopBody, '12 m'),
            'Private Standortdaten konnten nicht im Admin eingesehen werden.');
        $visitorLocationResponse = file_get_contents($publicWorkshop . '?aufgabe=aufgabe-zwei', false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($visitorLocationResponse) && !str_contains($visitorLocationResponse, '53.04, 8.57'),
            'Private Standortdaten wurden öffentlich angezeigt.');
        $download = file_get_contents($workshopUrl . '?download=' . $attachmentId, false, stream_context_create($workshopOptions));
        $downloadHeaders = $http_response_header ?? [];
        expect(str_contains($downloadHeaders[0] ?? '', '200') && $download === $workshopPng
            && stripos(implode("\n", $downloadHeaders), 'attachment; filename="einsendung.bin"') !== false,
            'Die Quarantänedatei wurde nicht sicher heruntergeladen.');
        file_get_contents($workshopUrl . '?download=' . $attachmentId, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Eine anonyme Person konnte Quarantänedateien herunterladen.');
        $editorWorkshopOptions = $workshopOptions;
        $editorWorkshopOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($workshopUrl . '?download=' . $attachmentId, false, stream_context_create($editorWorkshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redakteur konnte ohne Adminberechtigung Quarantänedateien herunterladen.');
        file_put_contents($attachmentPath, 'beschädigt');
        file_get_contents($workshopUrl . '?download=' . $attachmentId, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Eine beschädigte Quarantänedatei wurde ausgeliefert.');
        file_put_contents($attachmentPath, $workshopPng);
        $inboxState = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
        $orphan = $inboxState . DIRECTORY_SEPARATOR . 'workshop-uploads' . DIRECTORY_SEPARATOR . str_repeat('a', 32);
        mkdir($orphan);
        $workshopBody = file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains((string) $workshopBody, '1 nicht zugeordnete Quarantäneverzeichnisse'),
            'Ein verwaistes Quarantäneverzeichnis wurde nicht gemeldet.');
        rmdir($orphan);
        $visitorOptions['http']['header'] = "Cookie: PHPSESSID=workshopvisitor\r\nContent-Type: application/x-www-form-urlencoded";
        $visitorOptions['http']['content'] = http_build_query($submission);
        for ($i = 0; $i < 3; $i++) {
            file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Eine zulässige Einsendung wurde abgelehnt.');
        }
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '429'), 'Das Sitzungslimit wurde nicht durchgesetzt.');
        $inboxDb->exec('DELETE FROM workshop_submissions');
        $rateInsert = $inboxDb->prepare('INSERT INTO workshop_submissions (site_id, submitted_at) VALUES (?, ?)');
        for ($i = 0; $i < 30; $i++) {
            $rateInsert->execute([$workshopEntries[0]['site_id'], time()]);
        }
        $visitorOptions['http']['header'] = "Cookie: PHPSESSID=workshopvisitor2\r\nContent-Type: application/x-www-form-urlencoded";
        $visitorOptions['http']['content'] = http_build_query(array_replace($submission, ['csrf' => $secondWorkshopToken]));
        file_get_contents($publicWorkshop, false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '429'), 'Das globale Einsendungslimit wurde nicht durchgesetzt.');
        $inboxDb->exec('DELETE FROM workshop_submissions');
        $workshopOptions['http']['method'] = 'POST';
        $workshopOptions['http']['content'] = http_build_query([
            'csrf' => $adminApiToken, 'action' => 'processed', 'entry_id' => $attachmentId,
            'expected' => '0', 'processed' => '1',
        ]);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Der Bearbeitungsstatus wurde nicht geändert.');
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Ein veralteter Bearbeitungsstatus wurde akzeptiert.');
        $workshopOptions['http']['content'] = http_build_query([
            'csrf' => $adminApiToken, 'action' => 'delete', 'entry_id' => $attachmentId,
        ]);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine unbestätigte Löschung wurde akzeptiert.');
        $workshopOptions['http']['content'] = http_build_query([
            'csrf' => $adminApiToken, 'action' => 'delete', 'entry_id' => $attachmentId, 'confirm' => '1',
        ]);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303') && !file_exists($attachmentPath),
            'Die bestätigte Einsendung und ihre Datei wurden nicht gelöscht.');
        $workshopOptions['http']['content'] = http_build_query([
            'csrf' => $adminApiToken, 'action' => 'settings', 'enabled' => '0', 'expected' => '1',
        ]);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Der Werkstatteingang konnte nicht deaktiviert werden.');
        $visitorOptions['http']['method'] = 'GET';
        unset($visitorOptions['http']['content']);
        $disabledWorkshop = file_get_contents($publicWorkshop . '?aufgabe=aufgabe-zwei', false, stream_context_create($visitorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($disabledWorkshop)
            && !str_contains($disabledWorkshop, 'name="attachment"'), 'Der deaktivierte Eingang zeigte ein Einsendeformular.');
        file_get_contents($publicWorkshop, false, stream_context_create($disabledPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Deaktivierter Eingang akzeptiert Einsendungen.');
        $rateInsert = null;
        $entriesQuery = null;
        $inboxDb = null;
        expect(rename($inboxPath, $inboxPath . '.missing'), 'Der Eingang konnte für den Fehlertest nicht umbenannt werden.');
        $workshopOptions['http']['method'] = 'GET';
        unset($workshopOptions['http']['content']);
        file_get_contents($workshopUrl, false, stream_context_create($workshopOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Ein fehlender eingerichteter Werkstatteingang wurde nicht als Fehler erkannt.');
        expect(rename($inboxPath . '.missing', $inboxPath), 'Der Eingang konnte nach dem Fehlertest nicht wiederhergestellt werden.');
        $adminApiOptions['http']['method'] = 'POST';
        $adminApiOptions['http']['header'] .= "\r\nContent-Type: application/json";
        $apiCreate = ['action' => 'create', 'title' => 'API Test', 'slug' => 'api-test',
            'summary' => '', 'body' => 'Ursprünglicher Text', 'body_format' => 'structured'];
        $adminApiOptions['http']['content'] = json_encode($apiCreate, JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Schreib-API akzeptierte eine Anfrage ohne CSRF-Token.');
        $adminApiOptions['http']['header'] .= "\r\nX-CSRF-Token: " . $adminApiToken;
        $wrongTypeOptions = $adminApiOptions;
        $wrongTypeOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin'
            . "\r\nContent-Type: text/plain\r\nX-CSRF-Token: " . $adminApiToken;
        file_get_contents($adminApiUrl, false, stream_context_create($wrongTypeOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '415'),
            'Die Schreib-API akzeptierte einen anderen Medientyp.');
        $adminApiOptions['http']['content'] = json_encode(
            $apiCreate + ['fields' => ['geheim' => 'verboten']], JSON_THROW_ON_ERROR
        );
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Schreib-API akzeptierte nicht unterstützte strukturierte Felder.');
        $adminApiOptions['http']['content'] = json_encode(
            array_diff_key($apiCreate, ['body' => true]), JSON_THROW_ON_ERROR
        );
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Schreib-API akzeptierte einen unvollständigen Entwurf.');
        $adminApiOptions['http']['content'] = json_encode(
            array_replace($apiCreate, ['body_format' => 'html']), JSON_THROW_ON_ERROR
        );
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Schreib-API akzeptierte ein nicht unterstütztes Textformat.');
        $adminApiOptions['http']['content'] = json_encode($apiCreate, JSON_THROW_ON_ERROR);
        $adminApiBody = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $apiDraft = json_decode((string) $adminApiBody, true, 16, JSON_THROW_ON_ERROR)['data'] ?? null;
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '201') && is_array($apiDraft)
            && ($apiDraft['version_no'] ?? null) === 1 && is_string($apiDraft['content_id'] ?? null),
            'Die Schreib-API erstellte keinen Entwurf.');
        $apiUpdate = ['action' => 'update', 'content_id' => $apiDraft['content_id'], 'version_no' => 1,
            'title' => 'API geändert', 'slug' => 'api-test', 'summary' => '', 'body' => 'Neue Fassung'];
        $adminApiOptions['http']['content'] = json_encode($apiUpdate, JSON_THROW_ON_ERROR);
        $adminApiBody = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $apiUpdated = json_decode((string) $adminApiBody, true, 16, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && ($apiUpdated['data']['version_no'] ?? null) === 2,
            'Die Schreib-API speicherte keine neue Entwurfsfassung.');
        $formatQuery = $content->prepare('SELECT body_format FROM content_versions WHERE content_id = ? ORDER BY version_no');
        $formatQuery->execute([$apiDraft['content_id']]);
        expect($formatQuery->fetchAll(PDO::FETCH_COLUMN) === ['structured', 'structured'],
            'Das angelegte Textformat wurde nicht gespeichert oder beim API-Update ohne Formatangabe verändert.');
        $formatQuery->closeCursor();
        $formatOnlyCreate = array_replace($apiCreate, ['title' => 'Format API', 'slug' => 'format-api', 'body_format' => 'plain']);
        $adminApiOptions['http']['content'] = json_encode($formatOnlyCreate, JSON_THROW_ON_ERROR);
        $formatOnlyResponse = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $formatOnly = json_decode((string) $formatOnlyResponse, true, 16, JSON_THROW_ON_ERROR)['data'] ?? null;
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '201') && is_array($formatOnly),
            'Der Format-Testentwurf konnte nicht über die API erstellt werden.');
        $formatOnlyUpdate = ['action' => 'update', 'content_id' => $formatOnly['content_id'], 'version_no' => 1,
            'title' => 'Format API', 'slug' => 'format-api', 'summary' => '', 'body' => '# Überschrift',
            'body_format' => 'structured'];
        $adminApiOptions['http']['content'] = json_encode($formatOnlyUpdate, JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $formatQuery->execute([$formatOnly['content_id']]);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && $formatQuery->fetchAll(PDO::FETCH_COLUMN) === ['plain', 'structured'],
            'Das API-Update änderte das Format nicht in einer neuen Fassung.');
        $formatQuery->closeCursor();
        $readOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        $apiVersionUrl = $adminApiUrl . '?resource=version&content_id=' . $apiDraft['content_id'];
        file_get_contents($apiVersionUrl, false, stream_context_create($readOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '401'), 'Ein Entwurf war ohne Anmeldung über die API lesbar.');
        $readOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        $readBody = file_get_contents($adminApiUrl . '?resource=contents&q=api-test&page=1', false, stream_context_create($readOptions));
        $readList = json_decode((string) $readBody, true, 32, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && ($readList['meta']['total'] ?? null) === 1 && ($readList['meta']['page_size'] ?? null) === 50
            && ($readList['data'][0]['content_id'] ?? null) === $apiDraft['content_id']
            && (int) ($readList['data'][0]['version_no'] ?? 0) === 2,
            'Die redaktionelle API-Liste lieferte nicht die aktuelle Fassung.');
        $readBody = file_get_contents($apiVersionUrl, false, stream_context_create($readOptions));
        $readVersion = json_decode((string) $readBody, true, 32, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && ($readVersion['data']['version_no'] ?? null) === 2
            && ($readVersion['data']['body'] ?? null) === 'Neue Fassung'
            && ($readVersion['data']['body_editable'] ?? null) === true
            && !array_key_exists('metadata_json', $readVersion['data'])
            && !array_key_exists('body_json', $readVersion['data']),
            'Die API lieferte eine ungültige aktuelle Entwurfsfassung.');
        $readBody = file_get_contents($adminApiUrl . '?resource=versions&content_id=' . $apiDraft['content_id'],
            false, stream_context_create($readOptions));
        $readHistory = json_decode((string) $readBody, true, 32, JSON_THROW_ON_ERROR);
        expect(($readHistory['meta']['total'] ?? null) === 2 && count($readHistory['data'] ?? []) === 2,
            'Der API-Fassungsverlauf ist unvollständig.');
        $olderVersionId = $readHistory['data'][1]['version_id'];
        $readBody = file_get_contents($apiVersionUrl . '&version_id=' . $olderVersionId,
            false, stream_context_create($readOptions));
        $readOlder = json_decode((string) $readBody, true, 32, JSON_THROW_ON_ERROR);
        expect(($readOlder['data']['version_no'] ?? null) === 1 && ($readOlder['data']['body'] ?? null) === 'Ursprünglicher Text',
            'Die API lieferte nicht die angeforderte historische Fassung.');
        $changeTestBody = $content->prepare('UPDATE content_versions SET body_json = :body WHERE version_id = :version');
        try {
            $changeTestBody->execute(['body' => '{"blocks":[{"text":"Nur Spezialeditor"}]}', 'version' => $olderVersionId]);
            $readBody = file_get_contents($apiVersionUrl . '&version_id=' . $olderVersionId,
                false, stream_context_create($readOptions));
            $readUnsupported = json_decode((string) $readBody, true, 32, JSON_THROW_ON_ERROR);
            expect(($readUnsupported['data']['body_editable'] ?? null) === false
                && array_key_exists('body', $readUnsupported['data']) && $readUnsupported['data']['body'] === null,
                'Ein nicht editierbarer Text wurde von der API als editierbar ausgegeben.');
        } finally {
            $changeTestBody->execute([
                'body' => json_encode('Ursprünglicher Text', JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'version' => $olderVersionId,
            ]);
        }
        file_get_contents($apiVersionUrl . '&version_id=' . $versions[0]['version_id'],
            false, stream_context_create($readOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die API ordnete eine Fassung dem falschen Inhalt zu.');
        foreach (['?resource=contents&page=0', '?resource=contents&other=1', '?resource=version&content_id[]=x'] as $invalidQuery) {
            file_get_contents($adminApiUrl . $invalidQuery, false, stream_context_create($readOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
                'Die redaktionelle API akzeptierte eine ungültige Abfrage.');
        }
        $editorApiTokenBody = file_get_contents($adminApiUrl, false, stream_context_create($readOptions));
        $editorApiToken = json_decode((string) $editorApiTokenBody, true, 16, JSON_THROW_ON_ERROR)['data']['csrf_token'] ?? null;
        expect(is_string($editorApiToken), 'Das Redaktionstoken für den Beziehungstest fehlt.');
        $editorApiPost = $readOptions;
        $editorApiPost['http']['method'] = 'POST';
        $editorApiPost['http']['header'] .= "\r\nContent-Type: application/json\r\nX-CSRF-Token: " . $editorApiToken;
        file_get_contents($adminApiUrl . '?resource=tasks', false, stream_context_create($readOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht-Admins konnten Redaktionsaufgaben über die API lesen.');
        $taskApiInput = ['action' => 'task_status', 'task_id' => $editorialTaskId,
            'expected' => 'pending', 'status' => 'in_progress'];
        $editorApiPost['http']['content'] = json_encode($taskApiInput, JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($editorApiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht-Admins konnten Redaktionsaufgaben über die API ändern.');
        $adminApiOptions['http']['content'] = json_encode($taskApiInput, JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'),
            'Ein Admin konnte den Aufgabenstatus nicht über die API ändern.');
        $taskReadOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => 'Cookie: PHPSESSID=historytestadmin']];
        $taskApiBody = file_get_contents($adminApiUrl . '?resource=tasks&status=in_progress',
            false, stream_context_create($taskReadOptions));
        $taskApiList = json_decode((string) $taskApiBody, true, 16, JSON_THROW_ON_ERROR);
        expect(in_array($editorialTaskId, array_column($taskApiList['data'] ?? [], 'task_id'), true),
            'Die API zeigt die bearbeitete Aufgabe nicht an.');
        $relationInput = [
            'action' => 'add_relation', 'content_id' => $apiDraft['content_id'],
            'target_content_id' => $versions[0]['content_id'], 'relation_type' => 'api_test',
            'sort_order' => 10, 'label' => 'API-Verweis',
        ];
        $editorApiPost['http']['content'] = json_encode($relationInput, JSON_THROW_ON_ERROR);
        $relationBody = file_get_contents($adminApiUrl, false, stream_context_create($editorApiPost));
        $relationResult = json_decode((string) $relationBody, true, 16, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '201')
            && is_string($relationResult['data']['relation_id'] ?? null), 'Eine API-Beziehung wurde nicht angelegt.');
        file_get_contents($adminApiUrl, false, stream_context_create($editorApiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine doppelte API-Beziehung wurde angelegt.');
        $relationBody = file_get_contents($adminApiUrl . '?resource=relations&content_id=' . $apiDraft['content_id'],
            false, stream_context_create($readOptions));
        $relationsResult = json_decode((string) $relationBody, true, 16, JSON_THROW_ON_ERROR);
        expect(($relationsResult['data'][0]['relation_id'] ?? null) === $relationResult['data']['relation_id']
            && ($relationsResult['meta']['has_more'] ?? null) === false, 'Die API-Beziehung ist nicht lesbar.');
        $siteQuery = $content->prepare('SELECT site_id FROM content_items WHERE content_id = ?');
        $siteQuery->execute([$apiDraft['content_id']]);
        $relationSite = $siteQuery->fetchColumn();
        $siteQuery->closeCursor();
        expect(is_string($relationSite), 'Die Website für den Beziehungstest fehlt.');
        $manyRelations = $content->prepare(
            'INSERT INTO content_relations (site_id, relation_id, from_content_id, to_content_id, relation_type, sort_order, created_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        for ($i = 0; $i < 50; $i++) {
            $manyRelations->execute([$relationSite, bin2hex(random_bytes(16)), $apiDraft['content_id'],
                $versions[0]['content_id'], 'api_page_' . $i, $i + 11, gmdate('Y-m-d\TH:i:s\Z')]);
        }
        $firstPage = file_get_contents($adminApiUrl . '?resource=relations&content_id=' . $apiDraft['content_id'],
            false, stream_context_create($readOptions));
        $secondPage = file_get_contents($adminApiUrl . '?resource=relations&content_id=' . $apiDraft['content_id'] . '&page=2',
            false, stream_context_create($readOptions));
        $firstPage = json_decode((string) $firstPage, true, 16, JSON_THROW_ON_ERROR);
        $secondPage = json_decode((string) $secondPage, true, 16, JSON_THROW_ON_ERROR);
        expect(count($firstPage['data'] ?? []) === 50 && ($firstPage['meta']['has_more'] ?? null) === true
            && count($secondPage['data'] ?? []) === 1 && ($secondPage['meta']['has_more'] ?? null) === false,
            'Die API-Beziehungsseiten sind fehlerhaft.');
        $editorApiPost['http']['content'] = json_encode([
            'action' => 'add_evidence', 'content_id' => $apiDraft['content_id'],
            'source_content_id' => $versions[0]['content_id'], 'block_id' => 'block-1',
            'relation_type' => 'api_source', 'locator' => 'Seite 12',
        ], JSON_THROW_ON_ERROR);
        $evidenceBody = file_get_contents($adminApiUrl, false, stream_context_create($editorApiPost));
        $evidenceResult = json_decode((string) $evidenceBody, true, 16, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '201')
            && is_string($evidenceResult['data']['evidence_id'] ?? null), 'Ein API-Quellenbezug wurde nicht angelegt.');
        $reviewInput = [
            'action' => 'review_evidence', 'evidence_id' => $evidenceResult['data']['evidence_id'], 'status' => 'verified',
        ];
        $editorApiPost['http']['content'] = json_encode($reviewInput, JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($editorApiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte Quellen ohne Adminrechte freigeben.');
        $evidenceBody = file_get_contents($adminApiUrl . '?resource=evidence&content_id=' . $apiDraft['content_id'],
            false, stream_context_create($readOptions));
        $evidenceList = json_decode((string) $evidenceBody, true, 16, JSON_THROW_ON_ERROR);
        expect(($evidenceList['data'][0]['review_status'] ?? null) === 'unreviewed',
            'Ein unberechtigter Prüfversuch änderte den Quellenstatus.');
        $adminApiOptions['http']['content'] = json_encode($reviewInput, JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'), 'Ein Admin konnte die Quelle nicht prüfen.');
        $evidenceBody = file_get_contents($adminApiUrl . '?resource=evidence&content_id=' . $apiDraft['content_id'],
            false, stream_context_create($readOptions));
        $evidenceList = json_decode((string) $evidenceBody, true, 16, JSON_THROW_ON_ERROR);
        expect(($evidenceList['data'][0]['review_status'] ?? null) === 'verified',
            'Die API zeigt den geprüften Quellenstatus nicht an.');
        $adminApiOptions['http']['content'] = json_encode([
            'action' => 'publish', 'content_id' => $apiDraft['content_id'], 'version_no' => 1,
        ], JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Schreib-API veröffentlichte eine veraltete Fassung.');
        $content->prepare('UPDATE content_versions SET body_format = ?, body_json = ? WHERE content_id = ? AND version_no = 2')
            ->execute(['structured', json_encode(':::block unbekannt {}', JSON_THROW_ON_ERROR), $apiDraft['content_id']]);
        $adminApiOptions['http']['content'] = json_encode([
            'action' => 'publish', 'content_id' => $apiDraft['content_id'], 'version_no' => 2,
        ], JSON_THROW_ON_ERROR);
        $invalidPublish = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400')
            && is_string($invalidPublish) && str_contains($invalidPublish, 'Funktionsblock'),
            'Die Schreib-API veröffentlichte einen nicht unterstützten Funktionsblock.');
        $content->prepare('UPDATE content_versions SET body_format = ?, body_json = ? WHERE content_id = ? AND version_no = 2')
            ->execute(['plain', json_encode('Neue Fassung', JSON_THROW_ON_ERROR), $apiDraft['content_id']]);
        $requiredFixture = $content->prepare('SELECT version_id, role_key FROM content_versions '
            . 'WHERE content_id = ? AND version_no = 2');
        $requiredFixture->execute([$apiDraft['content_id']]);
        $requiredVersion = $requiredFixture->fetch(PDO::FETCH_ASSOC);
        $requiredFixture->closeCursor();
        expect(is_array($requiredVersion), 'Der Entwurf für den Pflichtfeldtest fehlt.');
        $fieldDefinitionPost = $taskReadOptions;
        $fieldDefinitionPost['http']['method'] = 'POST';
        $fieldDefinitionPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $lengthField = [
            'csrf' => $adminApiToken, 'action' => 'save-field-definition', 'role_key' => $requiredVersion['role_key'],
            'field_key' => 'laengenprobe', 'value_type' => 'text', 'label' => 'Längenprobe',
            'completeness_policy' => 'optional', 'update_validation' => '1', 'min_length' => '2', 'max_length' => '4',
        ];
        $fieldDefinitionPost['http']['content'] = http_build_query($lengthField);
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($fieldDefinitionPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Textlängenregeln konnten in der Feldverwaltung nicht gespeichert werden.');
        $lengthEditorUrl = 'http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $apiDraft['content_id'];
        $lengthEditor = file_get_contents($lengthEditorUrl, false, stream_context_create($readOptions));
        expect(is_string($lengthEditor) && str_contains($lengthEditor, 'mindestens 2 Zeichen')
            && str_contains($lengthEditor, 'höchstens 4 Zeichen'), 'Textlängenregeln fehlen im Editor.');
        $invalidLengthPost = $readOptions;
        $invalidLengthPost['http']['method'] = 'POST';
        $invalidLengthPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $invalidLengthPost['http']['content'] = http_build_query([
            'csrf' => $editorApiToken, 'action' => 'save-draft', 'content_id' => $apiDraft['content_id'],
            'version_no' => 2, 'title' => 'API geändert', 'slug' => 'api-test', 'summary' => '',
            'body' => 'Neue Fassung', 'body_format' => 'plain', 'fields' => ['laengenprobe' => 'x'],
        ]);
        $invalidLengthEditor = file_get_contents($lengthEditorUrl, false, stream_context_create($invalidLengthPost));
        expect(is_string($invalidLengthEditor) && str_contains($invalidLengthEditor, 'Zeichenlänge')
            && str_contains($invalidLengthEditor, 'Längenprobe'),
            'Der Editor akzeptierte einen ungültigen Textfeldwert oder meldete ihn nicht.');
        unset($lengthField['update_validation']);
        $lengthField['label'] = 'Längenprobe geändert';
        $fieldDefinitionPost['http']['content'] = http_build_query($lengthField);
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($fieldDefinitionPost));
        $storedLengthRules = $content->query("SELECT validation_rules_json FROM content_field_definitions "
            . "WHERE site_id = 'runtime-test' AND field_key = 'laengenprobe'")->fetchColumn();
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303')
            && json_decode((string) $storedLengthRules, true, 8, JSON_THROW_ON_ERROR)
                === ['min_length' => 2, 'max_length' => 4],
            'Eine Änderung ohne ausdrückliche Auswahl entfernte die Textlängenregeln.');
        $content->exec("DELETE FROM content_field_definitions WHERE site_id = 'runtime-test' AND field_key = 'laengenprobe'");
        $dateField = [
            'csrf' => $adminApiToken, 'action' => 'save-field-definition', 'role_key' => $requiredVersion['role_key'],
            'field_key' => 'datumsprobe', 'value_type' => 'date', 'label' => 'Datumsprobe',
            'completeness_policy' => 'optional', 'update_validation' => '1',
            'min_date' => '2024-02-29', 'max_date' => '2024-03-02',
        ];
        $fieldDefinitionPost['http']['content'] = http_build_query($dateField);
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($fieldDefinitionPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Datumsregeln konnten in der Feldverwaltung nicht gespeichert werden.');
        $dateEditor = file_get_contents($lengthEditorUrl, false, stream_context_create($readOptions));
        expect(is_string($dateEditor) && str_contains($dateEditor, 'frühestens 2024-02-29')
            && str_contains($dateEditor, 'spätestens 2024-03-02'), 'Datumsregeln fehlen im Editor.');
        $invalidLengthPost['http']['content'] = http_build_query([
            'csrf' => $editorApiToken, 'action' => 'save-draft', 'content_id' => $apiDraft['content_id'],
            'version_no' => 2, 'title' => 'API geändert', 'slug' => 'api-test', 'summary' => '',
            'body' => 'Neue Fassung', 'body_format' => 'plain', 'fields' => ['datumsprobe' => '2024-03-03'],
        ]);
        $invalidDateEditor = file_get_contents($lengthEditorUrl, false, stream_context_create($invalidLengthPost));
        expect(is_string($invalidDateEditor) && str_contains($invalidDateEditor, 'Zeitraums')
            && str_contains($invalidDateEditor, 'Datumsprobe'), 'Der Editor akzeptierte ein Datum außerhalb der Grenzen.');
        $content->exec("DELETE FROM content_field_definitions WHERE site_id = 'runtime-test' AND field_key = 'datumsprobe'");
        $addField = $content->prepare('INSERT INTO content_field_definitions '
            . '(site_id, role_key, field_key, value_type, label, public_visible, sensitive, validation_rules_json, completeness_policy) '
            . "VALUES ('runtime-test', ?, ?, ?, ?, 0, ?, '{}', ?)");
        $addField->execute([$requiredVersion['role_key'], 'pflicht_probe', 'text', 'Pflicht Probe', 0, 'required']);
        $addField->execute([$requiredVersion['role_key'], 'pflicht_bool', 'boolean', 'Ja Nein', 0, 'required']);
        $addField->execute([$requiredVersion['role_key'], 'intern_probe', 'text', 'Interner Geheimname', 1, 'required']);
        $addField->execute([$requiredVersion['role_key'], 'empfohlen_probe', 'text', 'Empfohlen', 0, 'recommended']);
        $requiredSiteBytes = file_get_contents($siteConfigFile);
        $requiredSite = json_decode($requiredSiteBytes, true, 8, JSON_THROW_ON_ERROR);
        $requiredSite['require_complete_fields_before_publish'] = 'true';
        file_put_contents($siteConfigFile, json_encode($requiredSite, JSON_THROW_ON_ERROR));
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Eine ungültige Pflichtfeldeinstellung wurde akzeptiert.');
        $requiredSite['require_complete_fields_before_publish'] = null;
        file_put_contents($siteConfigFile, json_encode($requiredSite, JSON_THROW_ON_ERROR));
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Eine leere Pflichtfeldeinstellung wurde akzeptiert.');
        $requiredSite['require_complete_fields_before_publish'] = true;
        file_put_contents($siteConfigFile, json_encode($requiredSite, JSON_THROW_ON_ERROR));
        $blockedPublish = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400') && is_string($blockedPublish)
            && str_contains($blockedPublish, 'Pflicht Probe') && str_contains($blockedPublish, 'Ja Nein')
            && str_contains($blockedPublish, 'Vertrauliches Pflichtfeld')
            && !str_contains($blockedPublish, 'Interner Geheimname'),
            'Die redaktionelle API veröffentlichte eine Fassung ohne Pflichtfelder.');
        $requiredEditor = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $apiDraft['content_id'],
            false, stream_context_create($readOptions));
        expect(is_string($requiredEditor) && str_contains($requiredEditor, 'Fehlende Pflichtfelder:')
            && str_contains($requiredEditor, 'Pflicht Probe') && str_contains($requiredEditor, 'Vertrauliches Pflichtfeld')
            && !str_contains($requiredEditor, 'Interner Geheimname'),
            'Fehlende Pflichtfelder fehlen im Editor oder vertrauliche Feldnamen sind sichtbar.');
        $adminRequiredEditor = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $apiDraft['content_id'],
            false, stream_context_create($taskReadOptions));
        expect(is_string($adminRequiredEditor) && str_contains($adminRequiredEditor, 'Interner Geheimname'),
            'Admins können das fehlende vertrauliche Pflichtfeld nicht identifizieren.');
        $scheduleRequired = $readOptions;
        $scheduleRequired['http']['method'] = 'POST';
        $scheduleRequired['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $scheduleRequired['http']['content'] = http_build_query([
            'csrf' => $editorApiToken, 'action' => 'schedule', 'content_id' => $apiDraft['content_id'],
            'version_no' => 2, 'scheduled_at' => gmdate('Y-m-d\TH:i', time() + 3600),
        ]);
        $blockedSchedule = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($scheduleRequired));
        expect(is_string($blockedSchedule) && str_contains($blockedSchedule, 'Pflicht Probe'),
            'Ein Termin konnte trotz fehlender Pflichtfelder geplant werden.');
        $bulkRequired = $scheduleRequired;
        $bulkRequired['http']['content'] = http_build_query([
            'csrf' => $editorApiToken, 'action' => 'publish', 'confirm' => '1',
            'content' => [$apiDraft['content_id'] . ':2'],
        ]);
        $blockedBulk = file_get_contents('http://127.0.0.1:' . $port . '/admin-content-bulk.php',
            false, stream_context_create($bulkRequired));
        expect(is_string($blockedBulk) && str_contains($blockedBulk, 'Nicht veröffentlicht:')
            && str_contains($blockedBulk, 'Pflicht Probe') && !str_contains($blockedBulk, 'Interner Geheimname'),
            'Eine Massenaktion umging die Pflichtfeldprüfung oder zeigte vertrauliche Feldnamen.');
        $publicationCount = $content->prepare('SELECT COUNT(*) FROM content_publications WHERE content_id = ?');
        $publicationCount->execute([$apiDraft['content_id']]);
        expect((int) $publicationCount->fetchColumn() === 0, 'Eine abgelehnte Veröffentlichung wurde gespeichert.');
        $publicationCount->closeCursor();
        $requiredValue = $content->prepare('INSERT INTO content_field_values '
            . '(site_id, version_id, field_key, value_json, value_status, source_content_id) '
            . "VALUES ('runtime-test', ?, ?, ?, ?, NULL)");
        $requiredValue->execute([$requiredVersion['version_id'], 'pflicht_probe', 'null', 'missing']);
        $requiredValue->execute([$requiredVersion['version_id'], 'pflicht_bool', 'false', 'provided']);
        $requiredValue->execute([$requiredVersion['version_id'], 'intern_probe', '"vorhanden"', 'provided']);
        $blockedPublish = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400') && is_string($blockedPublish)
            && str_contains($blockedPublish, 'Pflicht Probe') && !str_contains($blockedPublish, 'Ja Nein'),
            'Leere Pflichtwerte oder ein gültiger Ja/Nein-Wert wurden falsch bewertet.');
        $content->prepare("UPDATE content_field_values SET value_json = ?, value_status = 'provided' "
            . "WHERE version_id = ? AND field_key = 'pflicht_probe'")
            ->execute([json_encode('Ausgefüllt', JSON_THROW_ON_ERROR), $requiredVersion['version_id']]);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'),
            'Die Schreib-API veröffentlichte die bestätigte Fassung nicht.');
        $publishedFixture = $content->prepare('SELECT version_id, published_at FROM content_publications WHERE content_id = ?');
        $publishedFixture->execute([$apiDraft['content_id']]);
        $publishedRow = $publishedFixture->fetch(PDO::FETCH_ASSOC);
        $publishedFixture->closeCursor();
        expect(is_array($publishedRow), 'Die Veröffentlichung für den Terminprüfungstest fehlt.');
        $content->prepare('UPDATE content_publications SET published_at = NULL, scheduled_at = ? '
            . 'WHERE content_id = ? AND version_id = ?')
            ->execute([gmdate('Y-m-d\TH:i:s\Z', time() + 3600), $apiDraft['content_id'], $publishedRow['version_id']]);
        $newRequiredField = [
            'csrf' => $adminApiToken, 'action' => 'save-field-definition', 'role_key' => $requiredVersion['role_key'],
            'field_key' => 'neues_pflichtfeld', 'value_type' => 'text', 'label' => 'Neues Pflichtfeld',
            'completeness_policy' => 'required',
        ];
        $fieldDefinitionPost['http']['content'] = http_build_query($newRequiredField);
        $blockedDefinition = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($fieldDefinitionPost));
        expect(is_string($blockedDefinition) && str_contains($blockedDefinition, 'geplanten Veröffentlichung'),
            'Ein neues Pflichtfeld konnte einen geplanten Termin ungültig machen.');
        $definitionCount = $content->query("SELECT COUNT(*) FROM content_field_definitions "
            . "WHERE site_id = 'runtime-test' AND field_key = 'neues_pflichtfeld'")->fetchColumn();
        expect((int) $definitionCount === 0, 'Eine abgelehnte Felddefinition wurde gespeichert.');
        $content->prepare('UPDATE content_publications SET published_at = ?, scheduled_at = NULL '
            . 'WHERE content_id = ? AND version_id = ?')
            ->execute([$publishedRow['published_at'], $apiDraft['content_id'], $publishedRow['version_id']]);
        file_put_contents($siteConfigFile, $requiredSiteBytes);
        $content->exec("DELETE FROM content_field_values WHERE field_key IN ('pflicht_probe', 'pflicht_bool', 'intern_probe', 'empfohlen_probe')");
        $content->exec("DELETE FROM content_field_definitions WHERE field_key IN ('pflicht_probe', 'pflicht_bool', 'intern_probe', 'empfohlen_probe')");
        $publicApiBody = file_get_contents('http://127.0.0.1:' . $port . '/api.php?slug=api-test',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        $publicApi = json_decode((string) $publicApiBody, true, 16, JSON_THROW_ON_ERROR);
        expect(($publicApi['data']['title'] ?? null) === 'API geändert',
            'Der über die Schreib-API veröffentlichte Inhalt fehlt in der öffentlichen API.');
        $content->prepare('UPDATE content_versions SET language = ? WHERE content_id = ? AND version_no = 3')
            ->execute(['ar', $apiDraft['content_id']]);
        $languageApi = file_get_contents('http://127.0.0.1:' . $port . '/api.php?language=ar&fields=slug,language',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        $languageData = json_decode((string) $languageApi, true, 16, JSON_THROW_ON_ERROR);
        expect(($languageData['data'] ?? null) === [['slug' => 'api-test', 'language' => 'ar']],
            'Die API filtert nicht nach der Sprache der veröffentlichten Fassung.');
        $languageDetail = file_get_contents('http://127.0.0.1:' . $port . '/api.php?slug=api-test&language=ar&fields=language',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        $languageDetailData = json_decode((string) $languageDetail, true, 16, JSON_THROW_ON_ERROR);
        expect(($languageDetailData['data'] ?? null) === ['language' => 'ar'],
            'Der Sprachfilter liefert die passende Einzelabfrage nicht.');
        $languageDetail = file_get_contents('http://127.0.0.1:' . $port . '/api.php?slug=api-test&language=de',
            false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Ein Inhalt mit anderer Sprache wurde trotz Sprachfilter ausgegeben.');
        file_get_contents('http://127.0.0.1:' . $port . '/api.php?language=ar-invalid',
            false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine ungültige Sprache wurde akzeptiert.');
        $languagePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=api-test',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($languagePage) && str_contains($languagePage, '<article lang="ar" dir="auto">'),
            'Der veröffentlichte Inhalt kennzeichnet Sprache und Schreibrichtung nicht.');
        $languageSearch = file_get_contents('http://127.0.0.1:' . $port . '/suche.php?q=api-test',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($languageSearch) && str_contains($languageSearch, '<article lang="ar" dir="auto">'),
            'Das Suchergebnis kennzeichnet seine Inhaltssprache nicht.');
        $testPageQuery = $content->query("SELECT content_id FROM content_versions WHERE slug = 'testseite' "
            . "AND lifecycle = 'published' ORDER BY version_no DESC LIMIT 1");
        $testPageId = $testPageQuery->fetchColumn();
        $testPageQuery->closeCursor();
        expect(is_string($testPageId), 'Die öffentliche Testseite für Übersetzungen fehlt.');
        $translationId = bin2hex(random_bytes(16));
        $translationInsert = $content->prepare(
            "INSERT INTO content_relations (site_id, relation_id, from_content_id, to_content_id, relation_type, sort_order, created_at) "
            . "VALUES ('runtime-test', ?, ?, ?, 'translation-public', 0, '2020')"
        );
        $translationInsert->execute([$translationId, $apiDraft['content_id'], $testPageId]);
        $translationSiteBytes = file_get_contents($siteConfigFile);
        $translationSite = json_decode($translationSiteBytes, true, 8, JSON_THROW_ON_ERROR);
        $translationSite['public_base_url'] = 'https://example.test/unterseite/';
        file_put_contents($siteConfigFile, json_encode($translationSite, JSON_THROW_ON_ERROR));
        $languagePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=api-test&sprache=ar',
            false, stream_context_create($metadataOptions));
        expect(is_string($languagePage) && str_contains($languagePage, 'index.php?seite=testseite&amp;sprache=de')
            && str_contains($languagePage, 'hreflang="de"'), 'Die veröffentlichte Übersetzung fehlt.');
        expect(str_contains($languagePage, '<link rel="alternate" hreflang="ar" href="https://example.test/unterseite/index.php?seite=api-test">')
            && str_contains($languagePage, '<link rel="alternate" hreflang="de" href="https://example.test/unterseite/index.php?seite=testseite">')
            && !str_contains($languagePage, 'attacker.invalid'),
            'Die SEO-Sprachversionen enthalten falsche öffentliche Adressen.');
        $draftQuery = $content->query("SELECT content_id FROM content_versions WHERE slug = 'redaktionsentwurf' "
            . "AND lifecycle = 'draft' ORDER BY version_no DESC LIMIT 1");
        $draftTranslationId = $draftQuery->fetchColumn();
        $draftQuery->closeCursor();
        expect(is_string($draftTranslationId), 'Ein unveröffentlichter Testinhalt fehlt.');
        $draftRelationId = bin2hex(random_bytes(16));
        $translationInsert->execute([$draftRelationId, $apiDraft['content_id'], $draftTranslationId]);
        $languagePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=api-test',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($languagePage) && !str_contains($languagePage, 'redaktionsentwurf'),
            'Eine unveröffentlichte Übersetzung wurde verlinkt.');
        $content->prepare('DELETE FROM content_relations WHERE site_id = ? AND relation_id = ?')
            ->execute(['runtime-test', $draftRelationId]);
        $translationExpiryQuery = $content->prepare('SELECT version_id, expires_at FROM content_publications '
            . 'WHERE site_id = ? AND content_id = ?');
        $translationExpiryQuery->execute(['runtime-test', $testPageId]);
        $translationExpiries = $translationExpiryQuery->fetchAll(PDO::FETCH_ASSOC);
        $translationExpiryQuery->closeCursor();
        $content->prepare('UPDATE content_publications SET expires_at = ? WHERE site_id = ? AND content_id = ?')
            ->execute(['2001-01-01T00:00:00Z', 'runtime-test', $testPageId]);
        $expiredTranslation = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=api-test',
            false, stream_context_create($publicOptions));
        expect(is_string($expiredTranslation) && !str_contains($expiredTranslation, '<link rel="alternate" hreflang='),
            'Eine abgelaufene Übersetzung wurde als SEO-Sprachversion ausgegeben.');
        $restoreTranslationExpiry = $content->prepare('UPDATE content_publications SET expires_at = ? '
            . 'WHERE site_id = ? AND version_id = ?');
        foreach ($translationExpiries as $translationExpiry) {
            $restoreTranslationExpiry->execute([$translationExpiry['expires_at'], 'runtime-test', $translationExpiry['version_id']]);
        }
        $languagePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=testseite&sprache=de',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($languagePage) && str_contains($languagePage, 'index.php?seite=api-test&amp;sprache=ar')
            && str_contains($languagePage, 'hreflang="ar"')
            && str_contains($languagePage, '<link rel="alternate" hreflang="ar" href="https://example.test/unterseite/index.php?seite=api-test">')
            && str_contains($languagePage, '<link rel="alternate" hreflang="de" href="https://example.test/unterseite/index.php?seite=testseite">'),
            'Die Übersetzungsbeziehung ist öffentlich nicht beidseitig.');
        $content->prepare('DELETE FROM content_relations WHERE site_id = ? AND relation_id = ?')
            ->execute(['runtime-test', $translationId]);
        file_put_contents($siteConfigFile, $translationSiteBytes);
        $languageHome = file_get_contents('http://127.0.0.1:' . $port . '/index.php?sprache=ar',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($languageHome) && str_contains($languageHome, 'index.php?seite=api-test')
            && !str_contains($languageHome, 'index.php?seite=testseite')
            && str_contains($languageHome, 'ansicht=alle&amp;sprache=ar')
            && !str_contains($languageHome, 'ansicht=beitraege&amp;sprache=ar'),
            'Die öffentliche Sprachansicht filtert Inhalte nicht oder verliert den Filter in der Navigation.');
        file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=api-test&sprache=de',
            false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Eine Inhaltsadresse wurde mit falscher Sprache ausgeliefert.');
        file_get_contents('http://127.0.0.1:' . $port . '/index.php?sprache=ar-invalid',
            false, stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die öffentliche Ansicht akzeptierte einen ungültigen Sprachcode.');
        $content->prepare('UPDATE content_versions SET language = ? WHERE content_id = ? AND version_no = 3')
            ->execute(['de', $apiDraft['content_id']]);
        $apiSource = $content->prepare(
            'SELECT version_id FROM content_versions WHERE content_id = :id AND version_no = 1'
        );
        $apiSource->execute(['id' => $apiDraft['content_id']]);
        $apiSourceId = $apiSource->fetchColumn();
        $apiSource->closeCursor();
        $adminApiOptions['http']['content'] = json_encode([
            'action' => 'restore', 'content_id' => $apiDraft['content_id'], 'version_no' => 3,
            'source_version_id' => $apiSourceId,
        ], JSON_THROW_ON_ERROR);
        $adminApiBody = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $apiRestored = json_decode((string) $adminApiBody, true, 16, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && ($apiRestored['data']['version_no'] ?? null) === 4,
            'Die Schreib-API stellte eine historische Fassung nicht als Entwurf wieder her.');
        $structuredSourceQuery = $content->query(
            "SELECT v.content_id, v.version_id FROM content_versions v WHERE v.slug = 'strukturierter-datensatz' "
            . 'AND EXISTS (SELECT 1 FROM content_field_values f WHERE f.version_id = v.version_id) '
            . 'AND EXISTS (SELECT 1 FROM content_media_usages m WHERE m.version_id = v.version_id) '
            . 'ORDER BY v.version_no DESC LIMIT 1'
        );
        $structuredSource = $structuredSourceQuery->fetch(PDO::FETCH_ASSOC);
        $structuredSourceQuery->closeCursor();
        $structuredLatestQuery = $content->prepare(
            'SELECT MAX(version_no) FROM content_versions WHERE content_id = :id'
        );
        expect(is_array($structuredSource), 'Eine verknüpfte historische Testfassung fehlt.');
        $structuredLatestQuery->execute(['id' => $structuredSource['content_id']]);
        $structuredLatest = (int) $structuredLatestQuery->fetchColumn();
        $structuredLatestQuery->closeCursor();
        $adminApiOptions['http']['content'] = json_encode([
            'action' => 'restore', 'content_id' => $structuredSource['content_id'],
            'version_no' => $structuredLatest, 'source_version_id' => $structuredSource['version_id'],
        ], JSON_THROW_ON_ERROR);
        file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'),
            'Eine historische Fassung mit Verknüpfungen konnte nicht übernommen werden.');
        $structuredCurrent = $content->query(
            "SELECT content_id, version_id, version_no, title, slug, summary, body_json FROM content_versions "
            . "WHERE slug = 'strukturierter-datensatz' ORDER BY version_no DESC LIMIT 1"
        );
        $structuredBefore = $structuredCurrent->fetch(PDO::FETCH_ASSOC);
        $structuredCurrent->closeCursor();
        expect(is_array($structuredBefore), 'Strukturierter API-Testinhalt fehlt.');
        $linkedFields = $content->prepare(
            'SELECT field_key, value_json, value_status FROM content_field_values WHERE version_id = :version ORDER BY field_key'
        );
        $linkedFields->execute(['version' => $structuredBefore['version_id']]);
        $fieldsBefore = $linkedFields->fetchAll(PDO::FETCH_ASSOC);
        $linkedFields->closeCursor();
        $linkedMedia = $content->prepare(
            'SELECT media_id FROM content_media_usages WHERE version_id = :version ORDER BY media_id'
        );
        $linkedMedia->execute(['version' => $structuredBefore['version_id']]);
        $mediaBefore = $linkedMedia->fetchAll(PDO::FETCH_COLUMN);
        $linkedMedia->closeCursor();
        expect($fieldsBefore !== [] && $mediaBefore !== [], 'Strukturierte API-Testdaten fehlen.');
        $adminApiOptions['http']['content'] = json_encode([
            'action' => 'update', 'content_id' => $structuredBefore['content_id'],
            'version_no' => (int) $structuredBefore['version_no'], 'title' => $structuredBefore['title'],
            'slug' => $structuredBefore['slug'], 'summary' => $structuredBefore['summary'] ?? '',
            'body' => json_decode($structuredBefore['body_json'], true, 16, JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR);
        $adminApiBody = file_get_contents($adminApiUrl, false, stream_context_create($adminApiOptions));
        $structuredUpdate = json_decode((string) $adminApiBody, true, 16, JSON_THROW_ON_ERROR);
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200'),
            'Die Schreib-API konnte einen Inhalt mit strukturierten Daten nicht bearbeiten.');
        $newVersion = $content->prepare(
            'SELECT version_id FROM content_versions WHERE content_id = :id AND version_no = :number'
        );
        $newVersion->execute(['id' => $structuredBefore['content_id'], 'number' => $structuredUpdate['data']['version_no']]);
        $newVersionId = $newVersion->fetchColumn();
        $newVersion->closeCursor();
        $linkedFields->execute(['version' => $newVersionId]);
        $fieldsAfter = $linkedFields->fetchAll(PDO::FETCH_ASSOC);
        $linkedFields->closeCursor();
        $linkedMedia->execute(['version' => $newVersionId]);
        $mediaAfter = $linkedMedia->fetchAll(PDO::FETCH_COLUMN);
        $linkedMedia->closeCursor();
        expect($fieldsAfter === $fieldsBefore && $mediaAfter === $mediaBefore,
            'Die Schreib-API verwarf strukturierte Felder oder Medienzuordnungen.');

        $auditUrl = 'http://127.0.0.1:' . $port . '/admin-audit.php';
        $auditOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($auditUrl, false, stream_context_create($auditOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Das Auditprotokoll war unangemeldet zugänglich.');
        $auditOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($auditUrl, false, stream_context_create($auditOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte das Auditprotokoll lesen.');
        $auditInsert = $cms->prepare(
            'INSERT INTO cms_audit_events (event_id, site_id, actor_id, action, object_type, object_id, created_at, details_json) '
            . 'VALUES (:id, :site, :actor, :action, :type, :object, :created, :details)'
        );
        $auditInsert->execute([
            'id' => str_repeat('f', 32), 'site' => 'runtime-test', 'actor' => $user['user_id'],
            'action' => 'test.event', 'type' => 'test', 'object' => '1', 'created' => '2099-01-01T00:00:00Z',
            'details' => '{"text":"<script>Audit</script>"}',
        ]);
        $auditInsert->closeCursor();
        $auditOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $auditBody = file_get_contents($auditUrl, false, stream_context_create($auditOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($auditBody)
            && str_contains($auditBody, '&lt;script&gt;Audit&lt;/script&gt;')
            && !str_contains($auditBody, '<script>Audit</script>'),
            'Das Auditprotokoll ist nicht sicher für Admins dargestellt.');
        file_get_contents($auditUrl . '?page=0', false, stream_context_create($auditOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine ungültige Audit-Seitennummer wurde akzeptiert.');

        $rightsUrl = 'http://127.0.0.1:' . $port . '/admin-rights.php';
        $rightsOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($rightsUrl, false, stream_context_create($rightsOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Private Rechteanfragen waren unangemeldet erreichbar.');
        $rightsOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($rightsUrl, false, stream_context_create($rightsOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte private Rechteanfragen lesen.');
        $rightsOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $rightsBody = file_get_contents($rightsUrl, false, stream_context_create($rightsOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($rightsBody)
            && str_contains($rightsBody, '&lt;script&gt;Rechte&lt;/script&gt;')
            && !str_contains($rightsBody, '<script>Rechte</script>')
            && str_contains($rightsBody, 'Geprüft')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $rightsBody, $rightsCsrf) === 1
            && preg_match('/name="revision" value="([a-f0-9]+)"/', $rightsBody, $rightsRevision) === 1,
            'Rechteanfragen sind für Admins nicht korrekt oder nicht sicher dargestellt.');
        $rightsOptions['http']['method'] = 'POST';
        $rightsOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $rightsOptions['http']['content'] = http_build_query(['csrf' => 'invalid']);
        file_get_contents($rightsUrl, false, stream_context_create($rightsOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Eine Rechteänderung ohne gültiges CSRF-Token wurde akzeptiert.');
        $rightsOptions['http']['content'] = http_build_query([
            'csrf' => $rightsCsrf[1], 'id' => 1, 'revision' => $rightsRevision[1], 'status' => 'requested',
            'confirmation' => '', 'confirmation_date' => '', 'scope' => 'Nutzung', 'notes' => 'HTTP-Test',
            'linked_content_id' => $versions[0]['content_id'], 'linked_media_id' => str_repeat('c', 32),
        ]);
        file_get_contents($rightsUrl, false, stream_context_create($rightsOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Admins konnten eine Rechteanfrage über HTTP nicht speichern.');
        file_get_contents($rightsUrl, false, stream_context_create($rightsOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine veraltete Rechteänderung wurde über HTTP akzeptiert.');

        $contactUrl = 'http://127.0.0.1:' . $port . '/contact.php';
        $contactAdminUrl = 'http://127.0.0.1:' . $port . '/admin-contact.php';
        $contactPublicOptions = ['http' => [
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => 'Cookie: PHPSESSID=contacttest',
        ]];
        $contactFallback = file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($contactFallback)
            && str_contains($contactFallback, 'Das Kontaktformular ist derzeit nicht verfügbar')
            && !str_contains($contactFallback, 'name="message"'),
            'Die deaktivierte Kontaktseite zeigt kein sicheres Formular-Fallback.');
        $disabledContactPost = $contactPublicOptions;
        $disabledContactPost['http']['method'] = 'POST';
        $disabledContactPost['http']['content'] = 'message=Test';
        $disabledContactPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        file_get_contents($contactUrl, false, stream_context_create($disabledContactPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Das deaktivierte Kontaktformular akzeptiert eine Nachricht.');
        $contactAdminOptions = ['http' => [
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
            'header' => 'Cookie: PHPSESSID=historytesteditor',
        ]];
        file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte den privaten Kontakteingang lesen.');
        $contactAdminOptions['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $adminContactBody = file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(is_string($adminContactBody) && str_contains($adminContactBody, 'Deaktiviert')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $adminContactBody, $contactAdminCsrf) === 1,
            'Der Kontakteingang konnte nicht verwaltet werden.');
        $contactAdminOptions['http']['method'] = 'POST';
        $contactAdminOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $contactAdminOptions['http']['content'] = http_build_query([
            'csrf' => $contactAdminCsrf[1], 'action' => 'settings', 'expected' => '0', 'enabled' => '1',
        ]);
        file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Das Kontaktformular konnte nicht aktiviert werden.');
        $homepageBody = file_get_contents('http://127.0.0.1:' . $port . '/index.php',
            false, stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($homepageBody) && str_contains($homepageBody, 'href="contact.php"'),
            'Das aktive Kontaktformular wurde nicht auf der Website verlinkt.');
        $contactBody = file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($contactBody)
            && str_contains($contactBody, 'Nachricht senden'),
            'Das aktivierte Kontaktformular war nicht erreichbar.');
        $previewContactUrl = $contactUrl . '?' . $previewQuery;
        $previewContact = file_get_contents($previewContactUrl, false, stream_context_create($themePreviewOptions));
        expect(is_string($previewContact) && str_contains($previewContact, 'Kontaktformular ist in der Theme-Vorschau deaktiviert')
            && !str_contains($previewContact, 'name="message"'), 'Die Vorschau zeigte ein aktives Kontaktformular.');
        $previewPost['http']['content'] = http_build_query(['csrf' => $adminApiToken, 'name' => 'Test',
            'email' => 'test@example.test', 'message' => 'Darf nicht gespeichert werden']);
        file_get_contents($previewContactUrl, false, stream_context_create($previewPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'In der Theme-Vorschau wurde eine Kontaktnachricht angenommen.');
        $contactPublicOptions['http']['method'] = 'POST';
        $contactPublicOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $contactPublicOptions['http']['content'] = http_build_query([
            'csrf' => 'invalid', 'name' => 'Test', 'email' => 'test@example.test', 'message' => 'Hallo',
        ]);
        file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Eine Kontaktnachricht ohne gültiges CSRF-Token wurde akzeptiert.');
        $contactPublicOptions['http']['content'] = http_build_query([
            'csrf' => $contactToken, 'name' => 'Test', 'email' => 'test@example.test',
            'message' => '<script>Kontakt</script>',
        ]);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
                'Eine zulässige Kontaktnachricht wurde nicht angenommen.');
        }
        file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '429'),
            'Das Sitzungslimit für Kontaktnachrichten wurde nicht durchgesetzt.');
        $contactAdminOptions['http']['method'] = 'GET';
        unset($contactAdminOptions['http']['content']);
        $adminContactBody = file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(is_string($adminContactBody) && str_contains($adminContactBody, '&lt;script&gt;Kontakt&lt;/script&gt;')
            && !str_contains($adminContactBody, '<script>Kontakt</script>')
            && preg_match('/name="message_id" value="([a-f0-9]{32})"/', $adminContactBody, $contactMessage) === 1,
            'Die private Nachricht wurde nicht sicher dargestellt.');
        $contactAdminOptions['http']['method'] = 'POST';
        $contactAdminOptions['http']['content'] = http_build_query([
            'csrf' => $contactAdminCsrf[1], 'action' => 'delete', 'message_id' => $contactMessage[1],
        ]);
        file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine Kontaktnachricht wurde ohne Bestätigung gelöscht.');
        $contactAdminOptions['http']['content'] = http_build_query([
            'csrf' => $contactAdminCsrf[1], 'action' => 'delete', 'message_id' => $contactMessage[1], 'confirm' => '1',
        ]);
        file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die bestätigte Löschung einer Kontaktnachricht schlug fehl.');
        $contactAdminOptions['http']['content'] = http_build_query([
            'csrf' => $contactAdminCsrf[1], 'action' => 'settings', 'expected' => '1', 'enabled' => '0',
        ]);
        file_get_contents($contactAdminUrl, false, stream_context_create($contactAdminOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Das Kontaktformular konnte nicht deaktiviert werden.');
        $contactPublicOptions['http']['method'] = 'GET';
        unset($contactPublicOptions['http']['content']);
        $contactFallback = file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($contactFallback)
            && !str_contains($contactFallback, 'name="message"')
            && str_contains($contactFallback, 'Das Kontaktformular ist derzeit nicht verfügbar'),
            'Die deaktivierte Kontaktseite bietet kein sicheres Fallback.');

        $url = 'http://127.0.0.1:' . $port . '/admin.php?versionen=' . $versions[0]['content_id']
            . '&version_a=' . $versions[0]['version_id'] . '&version_b=' . $versions[1]['version_id'];
        $options = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($url, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der Fassungsvergleich ist ohne Anmeldung erreichbar.');
        $options['http']['header'] = 'Cookie: PHPSESSID=historytestadmin';
        $body = file_get_contents($url, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($body)
            && str_contains($body, 'Vergleich: Fassung')
            && str_contains($body, '&lt;script&gt;') && !str_contains($body, '<script>'),
            'Der angemeldete Fassungsvergleich oder das HTML-Escaping ist fehlerhaft: '
            . implode(' | ', $http_response_header ?? []) . ' ' . (string) file_get_contents($log));
        expect(str_contains($body, 'preview.php?inhalt=' . $versions[0]['content_id']),
            'Der Fassungsverlauf verlinkt keine Vorschau.');
        $draftId = $content->query(
            "SELECT content_id FROM content_versions WHERE slug = 'redaktionsentwurf' LIMIT 1"
        )->fetchColumn();
        $draftList = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?suche=redaktionsentwurf',
            false, stream_context_create($options));
        expect(is_string($draftId) && is_string($draftList)
            && str_contains($draftList, 'name="version_no" value="1"')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $draftList, $publishCsrf) === 1,
            'Das Veröffentlichungsformular enthält keine erwartete Fassung.');
        foreach (['/admin.php?suche=redaktionsentwurf', '/admin-content.php?suche=redaktionsentwurf',
            '/admin-content.php?suche=redaktionsentwurf&ansicht=karten'] as $noCoverPath) {
            $noCover = file_get_contents('http://127.0.0.1:' . $port . $noCoverPath, false, stream_context_create($options));
            expect(is_string($noCover) && str_contains($noCover, 'cms-content-thumb-generic'),
                'A missing cover has no placeholder.');
        }
        $draftQuery = $content->prepare('SELECT version_id, title FROM content_versions WHERE content_id = ? ORDER BY version_no DESC LIMIT 1');
        $draftQuery->execute([$draftId]);
        $draftVersion = $draftQuery->fetch(PDO::FETCH_ASSOC);
        $draftQuery->closeCursor();
        expect(is_array($draftVersion), 'Eine Entwurfsfassung für die Vorschau fehlt.');
        $previewUrl = 'http://127.0.0.1:' . $port . '/preview.php?inhalt=' . $draftId
            . '&fassung=' . $draftVersion['version_id'];
        $previewOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]];
        file_get_contents($previewUrl, false, stream_context_create($previewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Die Vorschau war ohne Anmeldung erreichbar.');
        $previewOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        $previewBody = file_get_contents($previewUrl, false, stream_context_create($previewOptions));
        $previewHeaders = implode("\n", $http_response_header ?? []);
        expect(str_contains($previewHeaders, '200') && is_string($previewBody)
            && str_contains($previewBody, htmlspecialchars($draftVersion['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            && str_contains($previewBody, 'Geschützte Vorschau')
            && stripos($previewHeaders, 'Cache-Control: no-store') !== false
            && stripos($previewHeaders, 'X-Robots-Tag: noindex, nofollow') !== false,
            'Die geschützte Entwurfsvorschau oder ihre Datenschutzheader fehlen.');
        $editDraft = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $draftId,
            false, stream_context_create($previewOptions));
        expect(is_string($editDraft) && str_contains($editDraft, 'preview.php?inhalt=' . $draftId)
            && str_contains($editDraft, 'data-editor-form') && str_contains($editDraft, 'data-editor-state')
            && str_contains($editDraft, 'name="body_format"') && str_contains($editDraft, 'Strukturierter Text')
            && str_contains($editDraft, 'formaction="preview-unsaved.php"')
            && str_contains($editDraft, 'Text auf Barrierefreiheit prüfen')
            && str_contains($editDraft, 'data-editor-publish')
            && str_contains($editDraft, '<summary>Suchvorschau</summary>')
            && str_contains($editDraft, 'Kein Kurztext vorhanden.')
            && str_contains($editDraft, 'Gespeicherte Fassung veröffentlichen')
            && str_contains($editDraft, 'name="version_no" value="1"'),
            'Editorinformationen, gespeicherte Vorschau oder versionsgebundene Veröffentlichung fehlen.');
        $draftSummary = 'Privater Entwurf "nur Redaktion" <script>';
        $content->prepare('UPDATE content_versions SET summary = ? WHERE version_id = ?')
            ->execute([$draftSummary, $draftVersion['version_id']]);
        $seoDraft = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $draftId,
            false, stream_context_create($previewOptions));
        $seoStart = is_string($seoDraft) ? strstr($seoDraft, '<summary>Suchvorschau</summary>') : false;
        $seoPanel = is_string($seoStart) ? strstr($seoStart, '</details>', true) : false;
        expect(is_string($seoPanel) && str_contains($seoPanel, htmlspecialchars($draftSummary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            && !str_contains($seoPanel, '<script>'), 'Die Suchvorschau maskiert den gespeicherten Kurztext nicht.');
        $draftPublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=redaktionsentwurf',
            false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404') && is_string($draftPublic)
            && !str_contains($draftPublic, $draftSummary) && !str_contains($draftPublic, 'name="description"'),
            'Ein Entwurf wurde durch öffentliche Metadaten offengelegt.');
        $content->prepare('UPDATE content_versions SET summary = ? WHERE version_id = ?')
            ->execute(['', $draftVersion['version_id']]);
        $publishedMeta = $content->query(
            "SELECT v.version_id, v.summary FROM content_versions v JOIN content_publications p "
            . "ON p.site_id = v.site_id AND p.version_id = v.version_id "
            . "WHERE v.slug = 'testseite' AND v.lifecycle = 'published' "
            . "ORDER BY COALESCE(p.published_at, p.scheduled_at) DESC, v.version_no DESC LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        expect(is_array($publishedMeta), 'Die veröffentlichte Fassung für den Metadatentest fehlt.');
        $metaSummary = 'Öffentlich "zitiert" <script>';
        $content->prepare('UPDATE content_versions SET summary = ? WHERE version_id = ?')
            ->execute([$metaSummary, $publishedMeta['version_id']]);
        $seoPublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=testseite',
            false, stream_context_create($publicOptions));
        expect(is_string($seoPublic) && str_contains($seoPublic, '<meta name="description" content="'
            . htmlspecialchars($metaSummary, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">')
            && !str_contains($seoPublic, '<script>'),
            'Die Meta-Description der veröffentlichten Fassung fehlt oder ist nicht maskiert.');
        $content->prepare('UPDATE content_versions SET summary = ? WHERE version_id = ?')
            ->execute([$publishedMeta['summary'], $publishedMeta['version_id']]);
        expect(preg_match('/name="csrf" value="([a-f0-9]+)"/', $editDraft, $editorCsrf) === 1,
            'Das Editortoken fehlt.');
        $unsavedUrl = 'http://127.0.0.1:' . $port . '/preview-unsaved.php';
        file_get_contents($unsavedUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die ungespeicherte Vorschau war ohne Anmeldung erreichbar.');
        file_get_contents($unsavedUrl, false, stream_context_create($previewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405'),
            'Die ungespeicherte Vorschau akzeptierte GET.');
        $unsavedOptions = $previewOptions;
        $unsavedOptions['http']['method'] = 'POST';
        $unsavedOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $unsavedData = ['csrf' => $editorCsrf[1], 'content_id' => $draftId, 'version_no' => '1',
            'title' => 'Vorschau <script>', 'summary' => 'Nicht gespeichert', 'body' => 'Nur im Formular'];
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, ['csrf' => 'invalid']));
        file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die ungespeicherte Vorschau akzeptierte ein ungültiges CSRF-Token.');
        $unsavedOptions['http']['content'] = http_build_query($unsavedData);
        $unsavedPreview = file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        $unsavedHeaders = implode("\n", $http_response_header ?? []);
        expect(str_contains($unsavedHeaders, '200') && is_string($unsavedPreview)
            && str_contains($unsavedPreview, 'Vorschau &lt;script&gt;')
            && str_contains($unsavedPreview, 'Nur im Formular') && !str_contains($unsavedPreview, '<script>')
            && str_contains($unsavedPreview, 'Es wurde nichts gespeichert.')
            && stripos($unsavedHeaders, 'Cache-Control: no-store') !== false
            && stripos($unsavedHeaders, 'X-Robots-Tag: noindex, nofollow') !== false,
            'Die ungespeicherte Vorschau zeigt Eingaben oder Sicherheitsheader falsch an.');
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, [
            'body_format' => 'structured', 'body' => ':::block faq {"frage":"Vorschaufrage","antwort":"Antwort"}',
        ]));
        $changedFormatPreview = file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(is_string($changedFormatPreview) && str_contains($changedFormatPreview, '<summary>Vorschaufrage</summary>'),
            'Die ungespeicherte Vorschau übernahm das ausgewählte Textformat nicht.');
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, ['body_format' => 'html']));
        file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die ungespeicherte Vorschau akzeptierte ein unbekanntes Textformat.');
        $draftQuery->execute([$draftId]);
        $draftAfterPreview = $draftQuery->fetch(PDO::FETCH_ASSOC);
        $draftQuery->closeCursor();
        expect($draftAfterPreview === $draftVersion, 'Die Vorschau hat die gespeicherte Fassung verändert.');
        $content->prepare('UPDATE content_versions SET body_format = ? WHERE version_id = ?')
            ->execute(['structured', $draftVersion['version_id']]);
        $structuredEditor = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $draftId,
            false, stream_context_create($previewOptions));
        expect(is_string($structuredEditor) && str_contains($structuredEditor, 'FAQ- und Öffnungszeitenblöcke')
            && str_contains($structuredEditor, '<option value="opening-hours">Öffnungszeiten</option>'),
            'Der Hinweis auf verfügbare Funktionsblöcke fehlt im Editor.');
        $functionalText = ':::block faq {"frage":"Frage <script>","antwort":"Antwort"}' . "\n\n"
            . ':::block opening-hours {"timezone":"Europe/Berlin","week":{"mon":[["08:00","12:00"]]}}';
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, ['body' => $functionalText]));
        $functionalPreview = file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($functionalPreview)
            && str_contains($functionalPreview, '<summary>Frage &lt;script&gt;</summary>')
            && str_contains($functionalPreview, 'Öffnungszeiten')
            && str_contains($functionalPreview, '08:00') && !str_contains($functionalPreview, '<script>'),
            'FAQ oder Öffnungszeiten sind in der geschützten Vorschau nicht sicher sichtbar.');
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, [
            'release_check' => '1', 'body' => "## Übersprungene Ebene\n\n[hier](https://example.test/)",
        ]));
        $report = file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($report)
            && str_contains($report, 'Freigabecheck für aktuelle Texteingaben')
            && str_contains($report, 'überspringt') && str_contains($report, 'Warnung')
            && str_contains($report, 'Medien, Zusatzfelder und die Website')
            && !str_contains($report, '<script>'),
            'Der Freigabecheck ist im Editor nicht erreichbar oder zeigt Befunde falsch an.');
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, [
            'release_check' => '1', 'body_format' => 'structured',
            'body' => ":::block unbekannt {}\n\n![Bild](https://example.test/image.png)",
        ]));
        $blockReport = file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(is_string($blockReport) && str_contains($blockReport, 'Funktionsblock ist ungültig')
            && str_contains($blockReport, 'Bildangabe ist ungültig'),
            'Ungültige Bild- und Funktionsblöcke sind im Editor-Freigabecheck nicht sichtbar.');
        $content->prepare('UPDATE content_versions SET body_format = ? WHERE version_id = ?')
            ->execute(['plain', $draftVersion['version_id']]);
        $draftQuery->execute([$draftId]);
        expect($draftQuery->fetch(PDO::FETCH_ASSOC) === $draftVersion,
            'Der Freigabecheck hat die gespeicherte Fassung verändert.');
        $draftQuery->closeCursor();
        $unsavedOptions['http']['content'] = http_build_query(array_replace($unsavedData, ['version_no' => '999']));
        file_get_contents($unsavedUrl, false, stream_context_create($unsavedOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die Vorschau akzeptierte eine unbekannte Ausgangsfassung.');
        $editPostOptions = $previewOptions;
        $editPostOptions['http']['method'] = 'POST';
        $editPostOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $editPostOptions['http']['content'] = http_build_query([
            'csrf' => $editorCsrf[1], 'action' => 'save-draft', 'content_id' => $draftId,
            'version_no' => '1', 'title' => 'Ungespeicherter Testtitel', 'slug' => 'testseite',
            'summary' => 'Unveröffentlichter Kurztext', 'body' => 'Unveröffentlichter Text',
        ]);
        $editError = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $draftId,
            false, stream_context_create($editPostOptions));
        expect(is_string($editError) && str_contains($editError, 'bereits vergeben')
            && str_contains($editError, 'Ungespeicherter Testtitel')
            && str_contains($editError, 'Unveröffentlichter Text')
            && str_contains($editError, 'data-editor-dirty="true"')
            && str_contains($editError, 'name="version_no" value="1"'),
            'Ein fehlgeschlagener Speicherversuch verlor Eingaben oder die erwartete Fassung.');
        $errorSeoStart = strstr($editError, '<summary>Suchvorschau</summary>');
        $errorSeo = is_string($errorSeoStart) ? strstr($errorSeoStart, '</details>', true) : false;
        expect(is_string($errorSeo) && !str_contains($errorSeo, 'Unveröffentlichter Kurztext')
            && str_contains($errorSeo, 'Kein Kurztext vorhanden.'),
            'Die Suchvorschau zeigte ungespeicherte statt gespeicherter Eingaben.');
        $editPostOptions['http']['content'] = http_build_query([
            'csrf' => $editorCsrf[1], 'action' => 'save-draft', 'content_id' => $draftId,
            'version_no' => '999', 'title' => 'Konflikttext erhalten', 'slug' => 'redaktionsentwurf',
            'summary' => '', 'body' => 'Nicht überschreiben',
        ]);
        $editConflict = file_get_contents('http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $draftId,
            false, stream_context_create($editPostOptions));
        expect(is_string($editConflict) && str_contains($editConflict, 'Konflikttext erhalten')
            && str_contains($editConflict, 'name="version_no" value="999"')
            && str_contains($editConflict, 'Sichern Sie Ihre Eingaben und laden Sie die Seite neu.'),
            'Ein Versionskonflikt verlor Eingaben oder ersetzte die erwartete Fassung.');
        $scriptVersion = $content->query(
            "SELECT content_id, version_id FROM content_versions WHERE body_json LIKE '%<script>%' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        expect(is_array($scriptVersion), 'Eine Fassung mit Test-Markup fehlt.');
        $scriptPreview = file_get_contents('http://127.0.0.1:' . $port . '/preview.php?inhalt='
            . $scriptVersion['content_id'] . '&fassung=' . $scriptVersion['version_id'],
            false, stream_context_create($previewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($scriptPreview)
            && str_contains($scriptPreview, '&lt;script&gt;') && !str_contains($scriptPreview, '<script>'),
            'Markup in einer Fassung wurde in der Vorschau nicht sicher dargestellt.');
        $wrongPreview = 'http://127.0.0.1:' . $port . '/preview.php?inhalt=' . $draftId
            . '&fassung=' . $versions[0]['version_id'];
        file_get_contents($wrongPreview, false, stream_context_create($previewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die Vorschau akzeptierte eine Fassung eines anderen Inhalts.');
        $previewOptions['http']['method'] = 'POST';
        file_get_contents($previewUrl, false, stream_context_create($previewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405'), 'Die Vorschau akzeptierte eine POST-Anfrage.');
        $publishOptions = $options;
        $publishOptions['http']['method'] = 'POST';
        $publishOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $publishOptions['http']['content'] = http_build_query([
            'csrf' => $publishCsrf[1], 'action' => 'publish', 'content_id' => $draftId, 'version_no' => 2,
        ]);
        $publishBody = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($publishOptions));
        $publishedDraft = $content->prepare('SELECT COUNT(*) FROM content_publications WHERE content_id = :id');
        $publishedDraft->execute(['id' => $draftId]);
        $publishedDraftCount = (int) $publishedDraft->fetchColumn();
        $publishedDraft->closeCursor();
        expect(is_string($publishBody) && str_contains($publishBody, 'zwischenzeitlich geändert')
            && $publishedDraftCount === 0,
            'Eine nicht bestätigte Entwurfsfassung wurde über HTTP veröffentlicht.');
        $structuredVersions = $content->query(
            "SELECT content_id, version_id FROM content_versions WHERE content_id = "
            . "(SELECT content_id FROM content_versions WHERE slug = 'strukturierter-datensatz' LIMIT 1) "
            . "AND version_no IN (1, 2) ORDER BY version_no"
        )->fetchAll(PDO::FETCH_ASSOC);
        expect(count($structuredVersions) === 2, 'Strukturierte Fassungen für HTTP-Test fehlen.');
        $bodyQuery = $content->prepare('SELECT body_format, body_json FROM content_versions WHERE version_id = ?');
        $bodyQuery->execute([$structuredVersions[1]['version_id']]);
        $previewOriginalBody = $bodyQuery->fetch(PDO::FETCH_ASSOC);
        $bodyQuery->closeCursor();
        $inlineText = "Text vor dem Bild\n\n![Ignorierter Alternativtext](media:123)\n\nText nach dem Bild"
            . "\n\n![Nicht zugeordnet](media:999)";
        $updateBody = $content->prepare('UPDATE content_versions SET body_format = ?, body_json = ? WHERE version_id = ?');
        $updateBody->execute(['structured', json_encode($inlineText, JSON_THROW_ON_ERROR),
            $structuredVersions[1]['version_id']]);
        $structuredPreviewUrl = 'http://127.0.0.1:' . $port . '/preview.php?inhalt='
            . $structuredVersions[1]['content_id'] . '&fassung=' . $structuredVersions[1]['version_id'];
        $structuredPreviewBody = file_get_contents($structuredPreviewUrl, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($structuredPreviewBody)
            && str_contains($structuredPreviewBody, 'Geburtsjahr') && str_contains($structuredPreviewBody, '1984')
            && !str_contains($structuredPreviewBody, 'example.test/source')
            && str_contains($structuredPreviewBody, 'admin-media.php?asset=' . $mediaId . '&amp;file=0')
            && substr_count($structuredPreviewBody, 'admin-media.php?asset=' . $mediaId . '&amp;file=0') === 1
            && strpos($structuredPreviewBody, 'Text vor dem Bild') < strpos($structuredPreviewBody, 'admin-media.php?asset=' . $mediaId)
            && strpos($structuredPreviewBody, 'admin-media.php?asset=' . $mediaId) < strpos($structuredPreviewBody, 'Text nach dem Bild')
            && str_contains($structuredPreviewBody, 'Bildverweis noch nicht freigegeben.')
            && str_contains($structuredPreviewBody, 'index.php?seite=testseite')
            && str_contains($structuredPreviewBody, 'Seite 7'),
            'Die Vorschau zeigt öffentliche oder vertrauliche Felder falsch an.');
        $reviewStructuredPreview = file_get_contents($structuredPreviewUrl, false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($reviewStructuredPreview)
            && str_contains($reviewStructuredPreview, '1984')
            && !str_contains($reviewStructuredPreview, 'example.test/source')
            && !str_contains($reviewStructuredPreview, 'admin-media.php')
            && str_contains($reviewStructuredPreview, 'Originalmedien'),
            'Die Prüfvorschau zeigt vertrauliche Felder oder Originalmedien.');
        $previewImageUrl = 'http://127.0.0.1:' . $port . '/admin-media.php?asset=' . $mediaId . '&file=0';
        file_get_contents($previewImageUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Ein Vorschau-Medium war ohne Anmeldung erreichbar.');
        $privateImage = file_get_contents($previewImageUrl, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && $privateImage === $testImageBytes,
            'Das verknüpfte Medium war in der geschützten Vorschau nicht abrufbar.');
        $content->prepare("UPDATE media_assets SET rights_status = 'restricted' WHERE media_id = ?")->execute([$mediaId]);
        $restrictedPreview = file_get_contents($structuredPreviewUrl, false, stream_context_create($options));
        expect(is_string($restrictedPreview) && !str_contains($restrictedPreview, 'admin-media.php?asset=' . $mediaId)
            && str_contains($restrictedPreview, 'Nicht alle verknüpften Medien')
            && str_contains($restrictedPreview, 'Bildverweis noch nicht freigegeben.'),
            'Ein nicht freigegebenes Medium erschien in der gespeicherten Vorschau.');
        $content->prepare("UPDATE media_assets SET rights_status = 'approved' WHERE media_id = ?")->execute([$mediaId]);
        $content->prepare("UPDATE evidence_links SET review_status = 'unreviewed' WHERE content_id = ?")
            ->execute([$structuredVersions[1]['content_id']]);
        $unreviewedPreview = file_get_contents($structuredPreviewUrl, false, stream_context_create($options));
        expect(is_string($unreviewedPreview) && !str_contains($unreviewedPreview, 'Seite 7'),
            'Ein ungeprüfter Quellenbezug erschien in der Vorschau.');
        $content->prepare("UPDATE evidence_links SET review_status = 'verified' WHERE content_id = ?")
            ->execute([$structuredVersions[1]['content_id']]);
        $updateBody->execute([$previewOriginalBody['body_format'], $previewOriginalBody['body_json'],
            $structuredVersions[1]['version_id']]);
        $publication = $content->prepare(
            'SELECT p.site_id, p.version_id FROM content_publications p JOIN content_versions v '
            . 'ON v.site_id = p.site_id AND v.version_id = p.version_id '
            . 'WHERE p.content_id = ? AND v.lifecycle = ? '
            . 'ORDER BY COALESCE(p.published_at, p.scheduled_at) DESC, v.version_no DESC LIMIT 1'
        );
        $publication->execute([$structuredVersions[1]['content_id'], 'published']);
        $publishedVersion = $publication->fetch(PDO::FETCH_ASSOC);
        $publication->closeCursor();
        expect(is_array($publishedVersion), 'Eine veröffentlichte Fassung für den Medientest fehlt.');
        $usageId = bin2hex(random_bytes(16));
        $content->prepare('INSERT INTO content_media_usages (site_id, usage_id, media_id, content_id, version_id, '
            . 'usage_role, sort_order, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$publishedVersion['site_id'], $usageId, $mediaId, $structuredVersions[1]['content_id'],
                $publishedVersion['version_id'], 'body', 0, gmdate('Y-m-d\TH:i:s\Z')]);
        $bodyQuery->execute([$publishedVersion['version_id']]);
        $publishedOriginalBody = $bodyQuery->fetch(PDO::FETCH_ASSOC);
        $bodyQuery->closeCursor();
        $updateBody->execute(['structured', json_encode($inlineText, JSON_THROW_ON_ERROR), $publishedVersion['version_id']]);
        $publicPage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($publicPage) && str_contains($publicPage,
            'media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64))
            && str_contains($publicPage, 'gallery.php?seite=strukturierter-datensatz')
            && substr_count($publicPage, 'media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64)) === 1
            && strpos($publicPage, 'Text vor dem Bild') < strpos($publicPage, 'media.php?id=' . $mediaId)
            && strpos($publicPage, 'media.php?id=' . $mediaId) < strpos($publicPage, 'Text nach dem Bild')
            && str_contains($publicPage, 'Bildverweis noch nicht freigegeben.')
            && !str_contains($publicPage, 'Ignorierter Alternativtext') && !str_contains($publicPage, '&amp;amp;file='),
            'Die veröffentlichte Seite enthält einen fehlerhaft maskierten Medienlink.');
        $galleryUrl = 'http://127.0.0.1:' . $port . '/gallery.php?seite=strukturierter-datensatz';
        $gallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($gallery)
            && substr_count($gallery, 'media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64)) === 1
            && str_contains($gallery, 'bilderbibliothek.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64))
            && !str_contains($gallery, 'media:999') && str_contains($gallery, 'Zurück zum Inhalt'),
            'Die Bilderübersicht zeigt freigegebene oder nicht zugeordnete Bilder falsch.');
        $emptyGallery = file_get_contents($galleryUrl . '&q=nicht-vorhanden', false, stream_context_create($publicOptions));
        expect(is_string($emptyGallery) && str_contains($emptyGallery, 'Keine passenden freigegebenen Bilder')
            && !str_contains($emptyGallery, 'media.php?id=' . $mediaId),
            'Der Galerie-Suchfilter zeigt nicht passende Bilder.');
        file_get_contents('http://127.0.0.1:' . $port . '/gallery.php?seite=redaktionsentwurf',
            false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Eine unveröffentlichte Seite war über die Bilderübersicht erreichbar.');
        $galleryPost = $publicOptions;
        $galleryPost['http']['method'] = 'POST';
        file_get_contents($galleryUrl, false, stream_context_create($galleryPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405'),
            'Die Bilderübersicht akzeptierte eine schreibende Anfrage.');
        $publicImage = file_get_contents('http://127.0.0.1:' . $port . '/media.php?id=' . $mediaId
            . '&file=' . str_repeat('d', 64), false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($publicImage)
            && str_starts_with($publicImage, "\x89PNG\r\n\x1a\n"),
            'Das freigegebene öffentliche Bild wurde nicht bereitgestellt.');
        $updateBody->execute(['structured', json_encode(str_repeat("![Bild](media:123)\n\n", 25), JSON_THROW_ON_ERROR),
            $publishedVersion['version_id']]);
        $firstGalleryPage = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        $secondGalleryPage = file_get_contents($galleryUrl . '&page=2', false, stream_context_create($publicOptions));
        expect(is_string($firstGalleryPage) && is_string($secondGalleryPage)
            && substr_count($firstGalleryPage, 'media.php?id=' . $mediaId . '&amp;file=') === 24
            && substr_count($secondGalleryPage, 'media.php?id=' . $mediaId . '&amp;file=') === 1
            && str_contains($firstGalleryPage, 'Seite 1 von 2') && str_contains($secondGalleryPage, 'Seite 2 von 2'),
            'Die Bilderübersicht zeigt Bildzahl oder Seitennavigation falsch.');
        file_get_contents($galleryUrl . '&page=3', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Eine nicht vorhandene Galerieseite wurde akzeptiert.');
        $updateBody->execute(['structured', json_encode('!{decorative}(media:123)', JSON_THROW_ON_ERROR),
            $publishedVersion['version_id']]);
        $decorativePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($decorativePage) && str_contains($decorativePage,
            'media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64) . '" alt=""')
            && !str_contains($decorativePage, 'gallery.php?seite='),
            'Ein dekorativer Bildverweis erhielt keinen leeren Alternativtext.');
        $decorativeGallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(is_string($decorativeGallery) && !str_contains($decorativeGallery, 'media.php?id=' . $mediaId),
            'Ein dekoratives Bild erschien in der Bilderübersicht.');
        $localText = "Vorher\n\n![Bild](assets/images/legacy.png)\n\nNachher";
        $updateBody->execute(['structured', json_encode($localText, JSON_THROW_ON_ERROR), $publishedVersion['version_id']]);
        $localPage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($localPage) && strpos($localPage, 'Vorher') < strpos($localPage, 'media.php?id=' . $mediaId)
            && strpos($localPage, 'media.php?id=' . $mediaId) < strpos($localPage, 'Nachher')
            && !str_contains($localPage, 'src="assets/images/legacy.png"'),
            'Ein eindeutig zugeordneter Archivbildpfad wurde nicht über die geschützte Medienroute eingebunden.');
        $localGallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(is_string($localGallery) && str_contains($localGallery, 'media.php?id=' . $mediaId),
            'Ein eindeutig zugeordneter Archivbildpfad fehlt in der Bilderübersicht.');
        $catalogPath = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
            . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'media-catalog.json';
        $originalCatalog = file_get_contents($catalogPath);
        $ambiguousCatalog = json_decode($originalCatalog, true, 64, JSON_THROW_ON_ERROR);
        $ambiguousCatalog['assets'][] = [
            'asset_key' => str_repeat('e', 32), 'legacy_media_id' => '124', 'deleted' => false,
            'legacy_record' => ['legacyArchiveFile' => 'assets/images/legacy.png'], 'files' => [],
        ];
        file_put_contents($catalogPath, json_encode($ambiguousCatalog, JSON_THROW_ON_ERROR));
        $ambiguousPage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($ambiguousPage) && str_contains($ambiguousPage, 'Bildverweis noch nicht freigegeben.')
            && !str_contains($ambiguousPage, 'src="assets/images/legacy.png"'),
            'Ein mehrdeutiger Archivbildpfad wurde automatisch zugeordnet.');
        $ambiguousGallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(is_string($ambiguousGallery) && !str_contains($ambiguousGallery, 'media.php?id=' . $mediaId),
            'Ein mehrdeutiger Archivbildpfad erschien in der Bilderübersicht.');
        file_put_contents($catalogPath, $originalCatalog);
        $updateBody->execute(['structured', json_encode("```\n![Beispiel](media:123)\n```", JSON_THROW_ON_ERROR),
            $publishedVersion['version_id']]);
        $codePage = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($codePage) && str_contains($codePage, '<code>![Beispiel](media:123)</code>')
            && str_contains($codePage, 'media.php?id=' . $mediaId . '&amp;file=' . str_repeat('d', 64)),
            'Ein Bildbeispiel innerhalb eines Codeblocks wurde als aktive Referenz behandelt.');
        $codeGallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(is_string($codeGallery) && !str_contains($codeGallery, 'media.php?id=' . $mediaId),
            'Ein Bildbeispiel aus einem Codeblock erschien in der Bilderübersicht.');
        $updateBody->execute(['structured', json_encode($inlineText, JSON_THROW_ON_ERROR), $publishedVersion['version_id']]);
        $content->prepare("UPDATE media_assets SET rights_status = 'restricted' WHERE media_id = ?")->execute([$mediaId]);
        $restrictedInline = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($restrictedInline) && !str_contains($restrictedInline, 'media.php?id=' . $mediaId)
            && str_contains($restrictedInline, 'Bildverweis noch nicht freigegeben.')
            && !str_contains($restrictedInline, 'gallery.php?seite='),
            'Ein eingeschränktes Medium wurde über einen Textverweis veröffentlicht.');
        $restrictedGallery = file_get_contents($galleryUrl, false, stream_context_create($publicOptions));
        expect(is_string($restrictedGallery) && !str_contains($restrictedGallery, 'media.php?id=' . $mediaId),
            'Ein eingeschränktes Medium erschien in der Bilderübersicht.');
        $content->prepare("UPDATE media_assets SET rights_status = 'approved' WHERE media_id = ?")->execute([$mediaId]);
        $content->prepare('DELETE FROM content_media_usages WHERE usage_id = ?')->execute([$usageId]);
        $unlinkedInline = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=strukturierter-datensatz',
            false, stream_context_create($publicOptions));
        expect(is_string($unlinkedInline) && !str_contains($unlinkedInline, 'media.php?id=' . $mediaId)
            && str_contains($unlinkedInline, 'Bildverweis noch nicht freigegeben.'),
            'Ein nicht mit der Fassung verknüpftes Medium wurde veröffentlicht.');
        $updateBody->execute([$publishedOriginalBody['body_format'], $publishedOriginalBody['body_json'],
            $publishedVersion['version_id']]);
        $structuredOlderUrl = 'http://127.0.0.1:' . $port . '/preview.php?inhalt='
            . $structuredVersions[0]['content_id'] . '&fassung=' . $structuredVersions[0]['version_id'];
        $structuredOlderBody = file_get_contents($structuredOlderUrl, false, stream_context_create($options));
        expect(is_string($structuredOlderBody) && !str_contains($structuredOlderBody, '1984'),
            'Die Vorschau zeigt Feldwerte einer anderen Fassung an.');
        $structuredUrl = 'http://127.0.0.1:' . $port . '/admin.php?versionen=' . $structuredVersions[0]['content_id']
            . '&version_a=' . $structuredVersions[0]['version_id'] . '&version_b=' . $structuredVersions[1]['version_id'];
        $adminComparisonBody = file_get_contents($structuredUrl, false, stream_context_create($options));
        expect(is_string($adminComparisonBody) && str_contains($adminComparisonBody, 'example.test'),
            'Admins sehen vertrauliche Felder im Fassungsvergleich nicht.');
        $editorComparisonOptions = $options;
        $editorComparisonOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        $editorComparisonBody = file_get_contents($structuredUrl, false, stream_context_create($editorComparisonOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($editorComparisonBody)
            && str_contains($editorComparisonBody, '1984') && !str_contains($editorComparisonBody, 'example.test'),
            'Der Fassungsvergleich gibt vertrauliche Felder an Nicht-Admins aus.');
        $apiCompareUrl = $adminApiUrl . '?resource=comparison&content_id=' . $structuredVersions[0]['content_id']
            . '&before_id=' . $structuredVersions[0]['version_id'] . '&after_id=' . $structuredVersions[1]['version_id'];
        $apiEditorComparison = file_get_contents($apiCompareUrl, false, stream_context_create($editorComparisonOptions));
        $apiEditorHeaders = $http_response_header ?? [];
        $apiAdminComparison = file_get_contents($apiCompareUrl, false, stream_context_create($options));
        expect(str_contains($apiEditorHeaders[0] ?? '', '200')
            && is_string($apiEditorComparison) && str_contains($apiEditorComparison, '1984')
            && !str_contains($apiEditorComparison, 'example.test')
            && is_string($apiAdminComparison) && str_contains($apiAdminComparison, 'example.test'),
            'Der API-Fassungsvergleich schützt vertrauliche Felder nicht entsprechend der Rolle.');
        $reviewComparison = file_get_contents($apiCompareUrl, false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($reviewComparison)
            && str_contains($reviewComparison, '1984') && !str_contains($reviewComparison, 'example.test'),
            'Der Prüfzugang sieht vertrauliche Felder im API-Fassungsvergleich.');
        $logout = $reviewOptions;
        $logout['http']['method'] = 'POST';
        $logout['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $logout['http']['content'] = http_build_query(['csrf' => $reviewToken]);
        file_get_contents($reviewUrl . 'logout.php', false, stream_context_create($logout));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Abmeldung des Prüfzugangs fehlgeschlagen.');
        file_get_contents($reviewUrl . 'admin-review.php', false, stream_context_create($reviewOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Prüfzugang blieb nach Abmeldung aktiv.');
        file_get_contents($apiCompareUrl . '&unknown=1', false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Der API-Fassungsvergleich akzeptierte unbekannte Parameter.');
        $foreignQuery = $content->prepare('SELECT version_id FROM content_versions WHERE content_id <> :id LIMIT 1');
        $foreignQuery->execute(['id' => $versions[0]['content_id']]);
        $foreignVersion = $foreignQuery->fetchColumn();
        $foreignQuery->closeCursor();
        expect(is_string($foreignVersion), 'Fremde Testfassung fehlt.');
        $foreignUrl = 'http://127.0.0.1:' . $port . '/admin.php?versionen=' . $versions[0]['content_id']
            . '&version_a=' . $versions[0]['version_id'] . '&version_b=' . $foreignVersion;
        file_get_contents($foreignUrl, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine Fassung aus einem anderen Inhalt wurde im Vergleich akzeptiert.');
        $longId = $content->query("SELECT content_id FROM content_versions WHERE slug = 'langer-text' LIMIT 1")->fetchColumn();
        expect(is_string($longId), 'Langer Inhalt für HTTP-Test fehlt.');
        $editorBody = file_get_contents(
            'http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $longId,
            false,
            stream_context_create($options)
        );
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($editorBody)
            && str_contains($editorBody, str_repeat('a', 25000)),
            'Ein langer Text wurde im Editor abgeschnitten.');
        $searchBody = file_get_contents(
            'http://127.0.0.1:' . $port . '/admin.php?suche=search-109',
            false,
            stream_context_create($options)
        );
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($searchBody)
            && str_contains($searchBody, 'Archiv 109') && str_contains($searchBody, 'classic / search-109'),
            'Die Legacy-ID-Suche ist im Backend nicht nutzbar.');
        $draftUrl = 'http://127.0.0.1:' . $port . '/admin-legacy-drafts.php?entwurf=' . str_repeat('f', 32);
        $editorOptions = $options;
        $editorOptions['http']['header'] = 'Cookie: PHPSESSID=historytesteditor';
        file_get_contents($draftUrl, false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht privilegierte Redakteure können Legacy-Arbeitsentwürfe lesen.');
        $draftBody = file_get_contents($draftUrl, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($draftBody)
            && str_contains($draftBody, '&lt;script&gt;legacy&lt;/script&gt;')
            && !str_contains($draftBody, '<script>legacy</script>'),
            'Legacy-Arbeitsentwurf fehlt oder wird unsicher ausgegeben.');
        $draftSearchUrl = 'http://127.0.0.1:' . $port . '/admin-legacy-drafts.php';
        $draftSearch = file_get_contents($draftSearchUrl . '?suche=topic-4&status=pending-review',
            false, stream_context_create($options));
        expect(is_string($draftSearch) && str_contains($draftSearch, '1 Arbeitsentwürfe')
            && str_contains($draftSearch, str_repeat('e', 32)) && !str_contains($draftSearch, str_repeat('f', 32)),
            'Gesicherte Altangaben sind nicht durchsuchbar oder der Statusfilter ist fehlerhaft.');
        $draftSearch = file_get_contents($draftSearchUrl . '?suche=%25%25%25',
            false, stream_context_create($options));
        expect(is_string($draftSearch) && str_contains($draftSearch, '0 Arbeitsentwürfe'),
            'Platzhalterzeichen wurden in der Altentwurfssuche nicht maskiert.');
        $draftSearch = file_get_contents($draftSearchUrl . '?suche=____',
            false, stream_context_create($options));
        expect(is_string($draftSearch) && str_contains($draftSearch, '0 Arbeitsentwürfe'),
            'Unterstriche wurden in der Altentwurfssuche als Platzhalter interpretiert.');
        file_get_contents($draftSearchUrl . '?status=invalid', false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Altentwurfssuche akzeptierte einen ungültigen Status.');
        $recoveryUrl = 'http://127.0.0.1:' . $port . '/admin-legacy-drafts.php?entwurf=' . str_repeat('e', 32);
        $recoveryBody = file_get_contents($recoveryUrl, false, stream_context_create($options));
        expect(is_string($recoveryBody) && str_contains($recoveryBody, 'classic_topics')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $recoveryBody, $recoveryToken) === 1,
            'Der übernehmbare Arbeitsentwurf zeigt keine Übernahmebedingungen oder keinen CSRF-Schutz.');
        $content->exec(
            "INSERT INTO content_working_drafts (site_id, draft_id, legacy_namespace, legacy_source_id, content_id, "
            . "base_version_id, snapshot_json, updated_at, resolution_status) SELECT site_id, '" . str_repeat('d', 32)
            . "', 'structured', 'test-structured', content_id, base_version_id, snapshot_json, updated_at, resolution_status "
            . "FROM content_working_drafts WHERE draft_id = '" . str_repeat('e', 32) . "'"
        );
        $unsupportedDraft = file_get_contents($draftSearchUrl . '?entwurf=' . str_repeat('d', 32),
            false, stream_context_create($options));
        expect(is_string($unsupportedDraft) && str_contains($unsupportedDraft, 'noch nicht automatisch übernommen')
            && !str_contains($unsupportedDraft, '>Als neuen Entwurf übernehmen</button>'),
            'Für einen nicht unterstützten Altentwurf wurde eine unwirksame Übernahme angeboten.');
        $recoveryData = [
            'csrf' => $recoveryToken[1], 'entwurf' => str_repeat('e', 32), 'seite' => '1',
            'expected_version' => sprintf('%032x', 200000), 'acknowledge' => '1',
        ];
        $recoveryPost = $options;
        $recoveryPost['http']['method'] = 'POST';
        $recoveryPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $recoveryPost['http']['content'] = http_build_query(array_replace($recoveryData, ['csrf' => 'invalid']));
        file_get_contents($recoveryUrl, false, stream_context_create($recoveryPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Übernahme akzeptiert einen ungültigen CSRF-Token.');
        $recoveryPost['http']['content'] = http_build_query(array_replace($recoveryData, ['expected_version' => str_repeat('a', 32)]));
        file_get_contents($recoveryUrl, false, stream_context_create($recoveryPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Übernahme akzeptiert eine veraltete Basisfassung.');
        $recoveryPost['http']['content'] = http_build_query($recoveryData);
        $editorPost = $recoveryPost;
        $editorPost['http']['header'] = "Cookie: PHPSESSID=historytesteditor\r\nContent-Type: application/x-www-form-urlencoded";
        file_get_contents($recoveryUrl, false, stream_context_create($editorPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Redaktionskonto konnte einen Altentwurf übernehmen.');
        file_get_contents($recoveryUrl, false, stream_context_create($recoveryPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der Altentwurf konnte nicht übernommen werden: ' . implode(' | ', $http_response_header ?? [])
                . ' ' . (string) file_get_contents($log));
        $recovered = $content->query(
            "SELECT title, body_format, body_json, metadata_json, lifecycle FROM content_versions "
            . "WHERE content_id = '" . sprintf('%032x', 100000) . "' AND version_no = 2"
        )->fetch(PDO::FETCH_ASSOC);
        $recoveredMetadata = is_array($recovered) ? json_decode($recovered['metadata_json'], true, 64, JSON_THROW_ON_ERROR) : null;
        $recoveredSnapshot = is_array($recoveredMetadata)
            ? json_decode($recoveredMetadata['legacy_working_draft_recovery']['snapshot_json'], true, 64, JSON_THROW_ON_ERROR)
            : null;
        expect(is_array($recovered) && $recovered['title'] === 'Wiederhergestellter Titel'
            && $recovered['body_format'] === 'structured' && $recovered['lifecycle'] === 'draft'
            && json_decode($recovered['body_json'], true, 8, JSON_THROW_ON_ERROR) === "# Alter Entwurf\n\n**Text**"
            && ($recoveredSnapshot['classic_topics']['primary'] ?? null) === 'topic-4'
            && $content->query("SELECT resolution_status FROM content_working_drafts WHERE draft_id = '"
                . str_repeat('e', 32) . "'")->fetchColumn() === 'recovered'
            && (int) $content->query("SELECT COUNT(*) FROM content_publications WHERE content_id = '"
                . sprintf('%032x', 100000) . "'")->fetchColumn() === 0,
            'Der Altentwurf wurde nicht vollständig erhalten oder versehentlich veröffentlicht.');
        $recoveredSearch = file_get_contents($draftSearchUrl . '?suche=43&status=recovered',
            false, stream_context_create($options));
        expect(is_string($recoveredSearch) && str_contains($recoveredSearch, '1 Arbeitsentwürfe')
            && str_contains($recoveredSearch, str_repeat('e', 32)),
            'Übernommene Altentwürfe sind nicht anhand von Status und Legacy-ID auffindbar.');
        $recoveredEditor = file_get_contents(
            'http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . sprintf('%032x', 100000),
            false,
            stream_context_create($options)
        );
        expect(is_string($recoveredEditor) && str_contains($recoveredEditor, 'Nicht zugeordnete Altangaben')
            && str_contains($recoveredEditor, 'admin-legacy-drafts.php?entwurf=' . str_repeat('e', 32)),
            'Der Editor weist nicht auf die noch zu prüfenden Altangaben hin.');
        file_get_contents($recoveryUrl, false, stream_context_create($recoveryPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Derselbe Altentwurf wurde erneut übernommen.');
        expect((int) $cms->query("SELECT COUNT(*) FROM cms_audit_events WHERE action IN "
            . "('legacy_draft.recovery_requested', 'legacy_draft.recovered')")->fetchColumn() === 2,
            'Die Übernahme wurde nicht nachvollziehbar protokolliert.');
        $content->exec("UPDATE content_working_drafts SET resolution_status = 'merge-review' WHERE draft_id = '"
            . str_repeat('d', 32) . "'");
        $mergeEditorUrl = 'http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . sprintf('%032x', 100000);
        $mergeEditor = file_get_contents($mergeEditorUrl, false, stream_context_create($editorOptions));
        expect(is_string($mergeEditor) && str_contains($mergeEditor, 'Manueller Abgleich erforderlich')
            && str_contains($mergeEditor, 'Kurztext des Altentwurfs')
            && str_contains($mergeEditor, 'classic_topics') && str_contains($mergeEditor, 'resolve_legacy_merge')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $mergeEditor, $mergeToken) === 1,
            'Der manuelle Altentwurfsabgleich ist für Redakteure nicht zugänglich.');
        $mergeCurrent = $content->query("SELECT title, slug, summary, body_json, version_no FROM content_versions "
            . "WHERE content_id = '" . sprintf('%032x', 100000) . "' ORDER BY version_no DESC LIMIT 1")
            ->fetch(PDO::FETCH_ASSOC);
        $mergePost = $editorOptions;
        $mergePost['http']['method'] = 'POST';
        $mergePost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $mergePost['http']['content'] = http_build_query([
            'csrf' => $mergeToken[1], 'action' => 'save-draft', 'content_id' => sprintf('%032x', 100000),
            'version_no' => $mergeCurrent['version_no'], 'title' => $mergeCurrent['title'], 'slug' => $mergeCurrent['slug'],
            'summary' => $mergeCurrent['summary'] ?? '', 'body' => json_decode($mergeCurrent['body_json'], true),
            'resolve_legacy_merge' => '1',
        ]);
        file_get_contents($mergeEditorUrl, false, stream_context_create($mergePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303')
            && $content->query("SELECT resolution_status FROM content_working_drafts WHERE draft_id = '"
                . str_repeat('d', 32) . "'")->fetchColumn() === 'merge-resolved',
            'Der manuelle Abgleich konnte nicht durch einen Redakteur abgeschlossen werden.');
        $auditUrl = 'http://127.0.0.1:' . $port . '/admin-link-audit.php';
        file_get_contents($auditUrl, false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht privilegierte Redakteure können die Linkprüfung ausführen.');
        $auditPost = $options;
        $auditPost['http']['method'] = 'POST';
        $auditPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $auditPost['http']['content'] = http_build_query(['csrf' => 'invalid']);
        file_get_contents($auditUrl, false, stream_context_create($auditPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Linkprüfung akzeptiert einen ungültigen CSRF-Token.');
        $auditPost['http']['content'] = http_build_query(['csrf' => $recoveryToken[1]]);
        $auditBody = file_get_contents($auditUrl, false, stream_context_create($auditPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($auditBody)
            && str_contains($auditBody, 'pruefseite') && str_contains($auditBody, 'Linkposition 2')
            && !str_contains($auditBody, 'private-token'),
            'Die Linkprüfung zeigt das Ergebnis nicht sicher an.');
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht privilegierte Redakteure können Theme-Einstellungen ändern.');
        $themeBody = file_get_contents('http://127.0.0.1:' . $port . '/theme.php', false, stream_context_create($options));
        $themeHeaders = $http_response_header ?? [];
        expect(str_contains($themeHeaders[0] ?? '', '200') && is_string($themeBody)
            && str_contains(strtolower(implode("\n", $themeHeaders)), 'content-type: text/css')
            && str_contains($themeBody, 'body.starter.design-nordlicht'),
            'Das gewählte Core-Theme wird nicht korrekt ausgeliefert.');
        $publicBody = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($publicBody)
            && str_contains($publicBody, 'href="theme.php"') && str_contains($publicBody, 'design-nordlicht'),
            'Das gewählte Core-Theme ist nicht in die öffentliche Seite eingebunden.');
        $themeAdmin = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($options));
        expect(is_string($themeAdmin) && preg_match('/name="csrf" value="([a-f0-9]+)"/', $themeAdmin, $token) === 1,
            'Das Theme-Formular enthält keinen CSRF-Schutz.');
        $releaseFile = $privateConfig . DIRECTORY_SEPARATOR . 'theme-releases.json';
        file_put_contents($releaseFile, json_encode(['schema' => 1, 'core_version' => '2.0.0',
            'themes' => ['klar' => '1.2.0']], JSON_THROW_ON_ERROR));
        $releasePage = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($options));
        expect(is_string($releasePage) && str_contains($releasePage, 'Update v1.2.0 mit Core v2.0.0 verfügbar')
            && str_contains($releasePage, 'Changelog und Core-Kompatibilität'),
            'Die Theme-Releaseinformationen werden nicht korrekt angezeigt.');
        unlink($releaseFile);
        expect(str_contains($themeAdmin, 'Aktives Theme') && str_contains($themeAdmin, 'Klar')
            && str_contains($themeAdmin, 'Nordlicht')
            && preg_match('/href="(index\.php\?theme_preview=klar[^"]+)"/', $themeAdmin, $previewMatch) === 1,
            'Theme-Katalog oder Vorschau fehlen.');
        foreach (['zahlenforum', 'werkportraet'] as $editorialId) {
            expect(preg_match('/href="(index\.php\?theme_preview=' . $editorialId . '[^"]+)"/', $themeAdmin, $editorialMatch) === 1,
                'Eine redaktionelle Theme-Vorschau fehlt: ' . $editorialId);
            $editorialPreview = 'http://127.0.0.1:' . $port . '/' . html_entity_decode($editorialMatch[1], ENT_QUOTES, 'UTF-8');
            $editorialHome = file_get_contents($editorialPreview, false, stream_context_create($options));
            expect(is_string($editorialHome) && str_contains(($http_response_header ?? [])[0] ?? '', '200')
                && str_contains($editorialHome, 'editorial-home-' . $editorialId)
                && str_contains($editorialHome, 'class="editorial-hero"')
                && str_contains($editorialHome, 'class="atlas-mobile-menu"')
                && !str_contains($editorialHome, 'redaktionsentwurf'),
                'Das neue Theme rendert nicht die echte Startseitenvorlage: ' . $editorialId);
            $editorialContent = file_get_contents($editorialPreview . '&seite=testseite', false, stream_context_create($options));
            expect(is_string($editorialContent) && str_contains(($http_response_header ?? [])[0] ?? '', '200')
                && str_contains($editorialContent, 'class="editorial-article-header"')
                && str_contains($editorialContent, 'class="editorial-breadcrumb"'),
                'Die redaktionelle Beitragsvorlage fehlt: ' . $editorialId);
            expect(preg_match('/href="(theme\.php\?theme_preview=' . $editorialId . '[^"]+)"/', $editorialHome, $editorialCssMatch) === 1,
                'Das Stylesheet der Theme-Vorschau fehlt.');
            $editorialCss = file_get_contents('http://127.0.0.1:' . $port . '/'
                . html_entity_decode($editorialCssMatch[1], ENT_QUOTES, 'UTF-8'), false, stream_context_create($options));
            expect(is_string($editorialCss) && str_contains($editorialCss, 'body.starter.design-' . $editorialId)
                && str_contains($editorialCss, '--ed-section-space') && str_contains($editorialCss, 'prefers-reduced-motion'),
                'Das neue Theme liefert keine vollständigen responsive Styles.');
            $editorialAdmin = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php?configure=' . $editorialId,
                false, stream_context_create($options));
            expect(is_string($editorialAdmin) && str_contains($editorialAdmin, 'hero_title')
                && str_contains($editorialAdmin, 'hero_image') && str_contains($editorialAdmin, 'hero_art_text')
                && str_contains($editorialAdmin, 'section_spacing'),
                'Die neue Vorlage ist nicht im Expert-Bereich konfigurierbar.');
        }
        $previewUrl = 'http://127.0.0.1:' . $port . '/' . html_entity_decode($previewMatch[1], ENT_QUOTES, 'UTF-8');
        $previewBody = file_get_contents($previewUrl, false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($previewBody)
            && str_contains($previewBody, 'design-klar') && str_contains($previewBody, 'Theme-Vorschau')
            && preg_match('/href="(theme\.php\?theme_preview=klar[^"]+)"/', $previewBody, $previewCss) === 1,
            'Die signierte Theme-Vorschau zeigt das Zieltheme nicht.');
        $previewSiteConfigBytes = file_get_contents($siteConfigFile);
        $previewSiteConfig = json_decode($previewSiteConfigBytes, true, 8, JSON_THROW_ON_ERROR);
        $previewSiteConfig['public_base_url'] = 'https://example.test/unterseite/';
        file_put_contents($siteConfigFile, json_encode($previewSiteConfig, JSON_THROW_ON_ERROR));
        $previewContent = file_get_contents($previewUrl . '&seite=testseite', false, stream_context_create($options));
        $previewHeaders = implode("\n", $http_response_header ?? []);
        expect(is_string($previewContent) && str_contains($previewHeaders, '200')
            && stripos($previewHeaders, 'X-Robots-Tag: noindex, nofollow') !== false
            && !str_contains($previewContent, 'rel="canonical"') && !str_contains($previewContent, 'application/ld+json'),
            'Eine Theme-Vorschau gibt öffentliche SEO-Metadaten aus.');
        file_put_contents($siteConfigFile, $previewSiteConfigBytes);
        $previewCssUrl = 'http://127.0.0.1:' . $port . '/' . html_entity_decode($previewCss[1], ENT_QUOTES, 'UTF-8');
        $previewStyle = file_get_contents($previewCssUrl, false, stream_context_create($options));
        expect(is_string($previewStyle) && str_contains($previewStyle, 'body.starter.design-klar'),
            'Das Vorschau-Stylesheet zeigt das falsche Theme.');
        file_get_contents($previewUrl, false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Eine fremde Sitzung konnte den Vorschau-Link verwenden.');
        file_get_contents($previewUrl . '0', false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Eine manipulierte Vorschau-Signatur wurde akzeptiert.');
        $publicBody = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($options));
        expect(is_string($publicBody) && str_contains($publicBody, 'design-nordlicht'),
            'Die Vorschau hat das aktive Theme verändert.');
        $confirmation = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php?confirm=klar',
            false, stream_context_create($options));
        expect(is_string($confirmation) && str_contains($confirmation, 'Theme wechseln?')
            && str_contains($confirmation, 'veröffentlichten strukturierten Texten')
            && str_contains($confirmation, 'Wechsel bestätigen'),
            'Der Theme-Wechsel zeigt keine Bestätigung mit Kompatibilitätsprüfung.');
        $configuration = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php?configure=klar',
            false, stream_context_create($options));
        expect(is_string($configuration) && preg_match('/name="revision" value="([a-f0-9]{64})"/', $configuration, $revision) === 1
            && str_contains($configuration, 'name="values[logo]"')
            && str_contains($configuration, 'name="values[favicon]"')
            && str_contains($configuration, 'data-theme-color-profile'),
            'Das Theme-Konfigurationsformular fehlt.');
        $post = $options;
        $post['http']['method'] = 'POST';
        $post['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'settings', 'theme_id' => 'klar',
            'revision' => $revision[1], 'custom' => ['accent' => '1', 'background' => '1', 'font' => '1',
                'width' => '1', 'header' => '1', 'logo' => '1', 'favicon' => '1', 'header_position' => '1',
                'navigation_alignment' => '1', 'navigation_style' => '1', 'footer_layout' => '1',
                'box_style' => '1', 'image_style' => '1', 'section_spacing' => '1', 'animation' => '1'],
            'values' => ['accent' => '#345678', 'background' => '#abcdef', 'font' => 'serif',
                'width' => 'wide', 'header' => 'compact', 'logo' => 'siteasset:site-image.png',
                'favicon' => 'siteasset:site-image.png', 'header_position' => 'sticky',
                'navigation_alignment' => 'center', 'navigation_style' => 'pills', 'footer_layout' => 'compact',
                'box_style' => 'soft', 'image_style' => 'rounded', 'section_spacing' => 'compact',
                'animation' => 'subtle']]);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Theme-Overrides konnten nicht gespeichert werden.');
        $previewStyle = file_get_contents($previewCssUrl, false, stream_context_create($options));
        expect(is_string($previewStyle) && str_contains($previewStyle, '--pub-primary: #345678')
            && str_contains($previewStyle, '--pub-bg: #abcdef') && str_contains($previewStyle, '--pub-font: Georgia, serif')
            && str_contains($previewStyle, 'max-width: 1280px') && str_contains($previewStyle, 'min-height: 3rem')
            && str_contains($previewStyle, 'position: sticky') && str_contains($previewStyle, 'border-radius: 999px')
            && str_contains($previewStyle, 'prefers-reduced-motion'),
            'Gespeicherte Theme-Overrides werden nicht in der Vorschau angewendet.');
        $previewBrand = file_get_contents($previewUrl, false, stream_context_create($options));
        expect(is_string($previewBrand) && str_contains($previewBrand, 'rel="icon"')
            && str_contains($previewBrand, 'class="site-logo atlas-logo"')
            && str_contains($previewBrand, 'theme-asset.php?name=site-image.png'),
            'Logo oder Favicon werden im öffentlichen Theme nicht verwendet.');
        $configuration = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php?configure=klar',
            false, stream_context_create($options));
        expect(is_string($configuration) && preg_match('/name="revision" value="([a-f0-9]{64})"/', $configuration, $revision) === 1,
            'Das Theme-Konfigurationsformular ist nach dem Speichern nicht verfügbar.');
        $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'reset', 'theme_id' => 'klar',
            'revision' => $revision[1]]);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Theme-Overrides konnten nicht zurückgesetzt werden.');
        $previewStyle = file_get_contents($previewCssUrl, false, stream_context_create($options));
        expect(is_string($previewStyle) && str_contains($previewStyle, '--pub-primary: #155e75'),
            'Der Theme-Default wurde nicht wiederhergestellt.');
        expect(preg_match('/href="(index\.php\?theme_preview=heimatatlas[^"]+)"/', $themeAdmin, $atlasMatch) === 1,
            'Die Heimatatlas-Vorschau fehlt.');
        $atlasUrl = 'http://127.0.0.1:' . $port . '/' . html_entity_decode($atlasMatch[1], ENT_QUOTES, 'UTF-8');
        $atlasBody = file_get_contents($atlasUrl, false, stream_context_create($options));
        expect(is_string($atlasBody) && str_contains($atlasBody, 'design-heimatatlas')
            && str_contains($atlasBody, 'Geschichte. Sagen. Heimat.')
            && str_contains($atlasBody, 'Auf Spurensuche')
            && !str_contains($atlasBody, 'assets/heimatatlas-logo.jpg')
            && !str_contains($atlasBody, 'Ganderkesee')
            && !str_contains($atlasBody, 'id="content-language"'),
            'Die Heimatatlas-Vorschau zeigt die Standardregionen nicht.');
        $allTypes = file_get_contents($atlasUrl . '&ansicht=alle', false, stream_context_create($options));
        expect(is_string($allTypes) && str_contains($allTypes, '<h1>Alle Inhalte</h1>')
            && str_contains($allTypes, 'seite=testseite'), 'Die Übersicht aller Inhaltstypen fehlt im Heimatatlas.');
        $allTypesOtherTheme = file_get_contents('http://127.0.0.1:' . $port . '/index.php?ansicht=alle',
            false, stream_context_create($options));
        expect(is_string($allTypesOtherTheme) && str_contains($allTypesOtherTheme, '<h1>Alle Inhalte</h1>')
            && str_contains($allTypesOtherTheme, 'seite=testseite'),
            'Die Übersicht aller Inhaltstypen ist vom Theme abhängig.');
        $emptyAtlas = file_get_contents($atlasUrl . '&sprache=fr', false, stream_context_create($options));
        expect(is_string($emptyAtlas) && substr_count($emptyAtlas, 'class="atlas-card atlas-feature"') <= 4
            && !str_contains($emptyAtlas, 'assets/heimatatlas-orte.jpg')
            && (str_contains($emptyAtlas, 'Keine passenden Inhalte veröffentlicht') || str_contains($emptyAtlas, 'keine veröffentlichten Inhalte')),
            'Heimatatlas zeigt bei fehlenden Inhalten keine ehrliche Leermeldung.');
        $publishedVersions = $content->prepare("SELECT v.content_id, v.version_id, v.role_key, v.language FROM content_versions v "
            . "WHERE v.content_id IN (?, ?) AND v.version_id = (SELECT p.version_id FROM content_publications p "
            . "JOIN content_versions pv ON pv.version_id = p.version_id AND pv.site_id = p.site_id "
            . "WHERE p.content_id = v.content_id AND p.site_id = v.site_id AND pv.lifecycle = 'published' "
            . "AND COALESCE(p.published_at, p.scheduled_at) <= ? AND (p.expires_at IS NULL OR p.expires_at > ?) "
            . "ORDER BY COALESCE(p.published_at, p.scheduled_at) DESC, pv.version_no DESC LIMIT 1)");
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $publishedVersions->execute([$apiDraft['content_id'], $testPageId, $now, $now]);
        $languageFixtures = $publishedVersions->fetchAll(PDO::FETCH_ASSOC);
        expect(count($languageFixtures) === 2, 'Die veröffentlichten Sprachtest-Inhalte fehlen.');
        $updateFixture = $content->prepare('UPDATE content_versions SET role_key = ?, language = ? WHERE version_id = ?');
        foreach ($languageFixtures as $fixture) {
            $updateFixture->execute(['post', $fixture['content_id'] === $apiDraft['content_id'] ? 'ar' : 'de', $fixture['version_id']]);
        }
        $browserOptions = $options;
        $browserOptions['http']['header'] .= "\r\nAccept-Language: de-DE;q=0.4, ar-EG;q=0.9";
        $browserListing = file_get_contents($atlasUrl . '&ansicht=beitraege', false, stream_context_create($browserOptions));
        expect(is_string($browserListing) && preg_match('~<ul class="content-list atlas-listing-results">(.*?)</ul>~s', $browserListing, $languageList) === 1
            && str_contains($languageList[1], 'seite=api-test') && !str_contains($languageList[1], 'seite=testseite')
            && str_contains(implode("\n", $http_response_header ?? []), 'Vary: Accept-Language'),
            'Die priorisierte Browsersprache wird nicht für Heimatatlas-Übersichten verwendet.');
        $explicitListing = file_get_contents($atlasUrl . '&ansicht=beitraege&sprache=de', false, stream_context_create($browserOptions));
        expect(is_string($explicitListing) && preg_match('~<ul class="content-list atlas-listing-results">(.*?)</ul>~s', $explicitListing, $languageList) === 1
            && str_contains($languageList[1], 'seite=testseite') && !str_contains($languageList[1], 'seite=api-test'),
            'Eine ausdrücklich gewählte Sprache überschreibt die Browsersprache nicht.');
        $allListing = file_get_contents($atlasUrl . '&ansicht=beitraege&sprache=', false, stream_context_create($browserOptions));
        expect(is_string($allListing) && preg_match('~<ul class="content-list atlas-listing-results">(.*?)</ul>~s', $allListing, $languageList) === 1
            && str_contains($languageList[1], 'seite=testseite') && str_contains($languageList[1], 'seite=api-test')
            && str_contains($allListing, 'href="index.php?sprache="')
            && !str_contains($allListing, 'ansicht=sagen&amp;sprache=')
            && str_contains($allListing, 'admin-content.php?typ=post&amp;sprache='),
            'Die explizite Auswahl aller Sprachen wird nicht beibehalten.');
        $filteredListing = file_get_contents($atlasUrl . '&ansicht=beitraege&sprache=&q=API&sort=title',
            false, stream_context_create($browserOptions));
        expect(is_string($filteredListing)
            && preg_match('~<ul class="content-list atlas-listing-results">(.*?)</ul>~s', $filteredListing, $languageList) === 1
            && str_contains($languageList[1], 'seite=api-test') && !str_contains($languageList[1], 'seite=testseite')
            && str_contains($filteredListing, '1 veröffentlichter Beitrag'),
            'Die Suche in der Heimatatlas-Übersicht filtert oder zählt Inhalte nicht korrekt.');
        $invalidListingOptions = $browserOptions;
        $invalidListingOptions['http']['ignore_errors'] = true;
        file_get_contents($atlasUrl . '&ansicht=beitraege&sort=invalid', false, stream_context_create($invalidListingOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Die Heimatatlas-Übersicht akzeptiert ungültige Filter.');
        $directPage = file_get_contents($atlasUrl . '&seite=testseite', false, stream_context_create($browserOptions));
        expect(is_string($directPage) && str_contains(($http_response_header ?? [])[0] ?? '', '200'),
            'Ein direkter Inhaltslink wurde durch die Browsersprache unzugänglich.');
        $fallbackOptions = $options;
        $fallbackOptions['http']['header'] .= "\r\nAccept-Language: fr-CA, fr;q=0.8";
        $fallbackListing = file_get_contents($atlasUrl . '&ansicht=beitraege', false, stream_context_create($fallbackOptions));
        expect(is_string($fallbackListing) && preg_match('~<ul class="content-list atlas-listing-results">(.*?)</ul>~s', $fallbackListing, $languageList) === 1
            && str_contains($languageList[1], 'seite=testseite') && !str_contains($languageList[1], 'seite=api-test'),
            'Bei fehlender Browsersprache wird nicht auf die Website-Sprache zurückgefallen.');
        foreach (['orte' => 'Orte entdecken', 'themen' => 'Themen entdecken'] as $view => $heading) {
            $listing = file_get_contents($atlasUrl . '&ansicht=' . $view, false, stream_context_create($options));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($listing)
                && str_contains($listing, '<h1>' . $heading . '</h1>'),
                'Eine Heimatatlas-Übersicht ist nicht verfügbar.');
        }
        $atlasForm = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php?configure=heimatatlas',
            false, stream_context_create($options));
        expect(is_string($atlasForm) && str_contains($atlasForm, 'role="tablist"')
            && str_contains($atlasForm, 'name="values[logo]"') && str_contains($atlasForm, 'name="values[hero_image]"')
            && str_contains($atlasForm, 'name="values[favicon]"') && str_contains($atlasForm, 'name="values[home_layout]"')
            && str_contains($atlasForm, 'name="values[language_selector]"')
            && str_contains($atlasForm, 'name="values[language_default]"')
            && str_contains($atlasForm, 'asset:test-atlas.png')
            && str_contains($atlasForm, 'siteasset:site-image.png')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $atlasForm, $atlasRevision) === 1,
            'Die Heimatatlas-Konfiguration enthält nicht alle Bereiche.');
        $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'settings',
            'theme_id' => 'heimatatlas', 'revision' => $atlasRevision[1],
            'custom' => ['hero_title' => '1', 'hero' => '1', 'logo' => '1', 'hero_image' => '1',
                'language_selector' => '1', 'language_default' => '1', 'place_art' => '1',
                'landscape_art' => '1', 'places_title' => '1', 'placeholder_1' => '1'],
            'values' => ['hero_title' => 'Mein Titel', 'hero' => 'off', 'logo' => 'siteasset:site-image.png', 'hero_image' => 'none',
                'language_selector' => 'on', 'language_default' => 'site', 'place_art' => 'siteasset:site-image.png',
                'landscape_art' => 'siteasset:site-image.png', 'places_title' => 'Orte vor Ort',
                'placeholder_1' => 'siteasset:site-image.png']]);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Heimatatlas-Einstellungen konnten nicht gespeichert werden.');
        $atlasBody = file_get_contents($atlasUrl, false, stream_context_create($options));
        expect(is_string($atlasBody) && !str_contains($atlasBody, 'class="atlas-hero"')
            && str_contains($atlasBody, 'theme-asset.php?name=site-image.png')
            && str_contains($atlasBody, 'Auf Spurensuche') && str_contains($atlasBody, 'id="content-language"'),
            'Heimatatlas-Overrides wurden nicht angewendet.');
        $siteListing = file_get_contents($atlasUrl . '&ansicht=beitraege', false, stream_context_create($browserOptions));
        expect(is_string($siteListing) && preg_match('~<ul class="content-list atlas-listing-results">(.*?)</ul>~s', $siteListing, $languageList) === 1
            && str_contains($languageList[1], 'seite=testseite') && !str_contains($languageList[1], 'seite=api-test'),
            'Die Website-Sprache kann nicht als Sprachvorgabe ausgewählt werden.');
        expect(preg_match('/href="(theme\.php\?theme_preview=heimatatlas[^"]+)"/', $atlasBody, $atlasCss) === 1,
            'Das Heimatatlas-Stylesheet fehlt.');
        $atlasStyle = file_get_contents('http://127.0.0.1:' . $port . '/'
            . html_entity_decode($atlasCss[1], ENT_QUOTES, 'UTF-8'), false, stream_context_create($options));
        expect(is_string($atlasStyle) && str_contains($atlasStyle, '--atlas-hero-image: none'),
            'Das abgewählte Bühnenbild wird nicht berücksichtigt.');
        expect(str_contains($atlasStyle, '--atlas-landscape-image: url("theme-asset.php?name=site-image.png")'),
            'Das konfigurierte Website-Bild wird nicht im Theme verwendet.');
        expect(str_contains($atlasStyle, 'width: 100%; max-width: none'),
            'Die breite Heimatatlas-Variante begrenzt die Fensterbreite erneut.');
        $siteImage = file_get_contents('http://127.0.0.1:' . $port . '/theme-asset.php?name=site-image.png',
            false, stream_context_create($publicOptions));
        expect(is_string($siteImage) && str_starts_with($siteImage, "\x89PNG\r\n\x1a\n")
            && str_contains(($http_response_header ?? [])[0] ?? '', '200'),
            'Ein ausgewähltes Website-Bild wird nicht ausgeliefert.');
        foreach (['unselected.png', '..%2Fsite-config%2Fsite.json'] as $name) {
            @file_get_contents('http://127.0.0.1:' . $port . '/theme-asset.php?name=' . $name,
                false, stream_context_create($publicOptions));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
                'Eine nicht ausgewählte oder ungültige Website-Datei wurde ausgeliefert.');
        }
        // Activate temporarily: listings must use the active theme's placeholder, not a preview.
        $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'activate',
            'theme_id' => 'heimatatlas', 'expected_theme_id' => 'nordlicht']);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Cannot activate the fixture theme.');
        try {
            foreach (['/admin.php?suche=redaktionsentwurf', '/admin-content.php?suche=redaktionsentwurf',
                '/admin-content.php?suche=redaktionsentwurf&ansicht=karten'] as $listingPath) {
                $activePlaceholder = file_get_contents('http://127.0.0.1:' . $port . $listingPath,
                    false, stream_context_create($options));
                expect(is_string($activePlaceholder) && str_contains($activePlaceholder,
                    'class="cms-content-thumb-placeholder" src="theme-asset.php?name=site-image.png"'),
                    'Active theme placeholder missing in admin listing.');
            }
        } finally {
            $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'activate',
                'theme_id' => 'nordlicht', 'expected_theme_id' => 'heimatatlas']);
            file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        }
        $customPlaces = file_get_contents($atlasUrl . '&ansicht=orte', false, stream_context_create($options));
        expect(is_string($customPlaces) && str_contains($customPlaces, '<h1>Orte vor Ort</h1>')
            && str_contains($customPlaces, 'atlas-places-hero'),
            'Die Website-Vorgaben für Ortsübersicht und Illustration fehlen.');
        $atlasForm = file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php?configure=heimatatlas',
            false, stream_context_create($options));
        expect(is_string($atlasForm) && str_contains($atlasForm, 'value="Mein Titel"')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $atlasForm, $atlasRevision) === 1,
            'Heimatatlas-Text wurde nicht unverändert gespeichert.');
        $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'reset',
            'theme_id' => 'heimatatlas', 'revision' => $atlasRevision[1]]);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Heimatatlas-Defaults konnten nicht wiederhergestellt werden.');
        foreach ($languageFixtures as $fixture) {
            $updateFixture->execute([$fixture['role_key'], $fixture['language'], $fixture['version_id']]);
        }
        $post['http']['content'] = http_build_query(['csrf' => 'invalid', 'action' => 'activate', 'theme_id' => 'klar', 'expected_theme_id' => 'nordlicht']);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Theme-Auswahl akzeptiert Anfragen ohne gültigen CSRF-Token.');
        $post['http']['content'] = http_build_query(['csrf' => $token[1], 'action' => 'activate', 'theme_id' => 'klar', 'expected_theme_id' => 'nordlicht']);
        file_get_contents('http://127.0.0.1:' . $port . '/admin-theme.php', false, stream_context_create($post));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Theme-Auswahl konnte im Backend nicht gespeichert werden.');
        $themeBody = file_get_contents('http://127.0.0.1:' . $port . '/theme.php', false, stream_context_create($options));
        expect(is_string($themeBody) && str_contains($themeBody, 'body.starter.design-klar'),
            'Die im Backend gespeicherte Theme-Auswahl ist nicht aktiv.');
        $pluginUrl = 'http://127.0.0.1:' . $port . '/admin-plugins.php';
        file_get_contents($pluginUrl, false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Nicht privilegierte Redakteure können Plugins verwalten.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && str_contains($pluginBody, 'Beispielhinweis')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $pluginBody, $pluginToken) === 1
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $pluginRevision) === 1,
            'Die Pluginverwaltung zeigt keinen geprüften Katalog oder keine Schutzwerte.');
        $pluginPost = $options;
        $pluginPost['http']['method'] = 'POST';
        $pluginPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $pluginData = ['csrf' => $pluginToken[1], 'revision' => $pluginRevision[1],
            'plugin_id' => 'beispiel-hinweis', 'action' => 'enable'];
        $pluginPost['http']['content'] = http_build_query(array_replace($pluginData, ['csrf' => 'invalid']));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Pluginverwaltung akzeptiert einen ungültigen CSRF-Token.');
        $pluginPost['http']['content'] = http_build_query($pluginData);
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Plugin konnte nicht aktiviert werden.');
        $pluginPublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($options));
        expect(is_string($pluginPublic) && str_contains($pluginPublic, 'Dies ist ein Beispielhinweis des CMS.')
            && str_contains($pluginPublic, 'Beispiel für einen Fußbereich-Hinweis.'),
            'Das aktivierte Plugin erscheint nicht in der öffentlichen Darstellung.');
        $pluginPost['http']['content'] = http_build_query(array_replace($pluginData, ['action' => 'disable']));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine veraltete Plugin-Auswahl konnte die aktuelle überschreiben.');
        $pluginStatePath = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config'
            . DIRECTORY_SEPARATOR . 'plugins.json';
        $pluginState = json_decode((string) file_get_contents($pluginStatePath), true, 16, JSON_THROW_ON_ERROR);
        $pluginState['plugins'][0]['manifest_sha256'] = str_repeat('0', 64);
        file_put_contents($pluginStatePath, json_encode($pluginState, JSON_THROW_ON_ERROR));
        file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($options));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503'),
            'Ein geändertes aktives Plugin wurde nicht sicher abgewiesen.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && str_contains($pluginBody, 'Update nötig') && str_contains($pluginBody, 'Manifest aktualisieren')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Ein geändertes Plugin kann nicht über die Verwaltung geprüft werden.');
        $pluginPost['http']['content'] = http_build_query(array_replace($pluginData, [
            'action' => 'update', 'revision' => $updatedRevision[1],
        ]));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Das geänderte Plugin konnte nicht ausdrücklich aktualisiert werden.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Pluginrevision nach Aktualisierung fehlt.');
        $pluginPost['http']['content'] = http_build_query(array_replace($pluginData, [
            'action' => 'remove', 'revision' => $updatedRevision[1],
        ]));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Plugin konnte nicht entfernt werden.');
        $pluginPublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($options));
        expect(is_string($pluginPublic) && !str_contains($pluginPublic, 'Dies ist ein Beispielhinweis des CMS.'),
            'Ein entferntes Plugin blieb öffentlich aktiv.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Pluginrevision für Navigation fehlt.');
        $navigationData = ['csrf' => $pluginToken[1], 'revision' => $updatedRevision[1],
            'plugin_id' => 'beispiel-navigation', 'action' => 'install'];
        $pluginPost['http']['content'] = http_build_query($navigationData);
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Navigationsplugin konnte nicht installiert werden.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Pluginrevision nach Installation fehlt.');
        $pluginPost['http']['content'] = http_build_query(array_replace($navigationData, [
            'action' => 'enable', 'revision' => $updatedRevision[1],
        ]));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Navigationsplugin konnte nicht aktiviert werden.');
        $adminWithPlugin = file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($options));
        expect(is_string($adminWithPlugin) && str_contains($adminWithPlugin, 'Beispiel-Link')
            && str_contains($adminWithPlugin, 'https://example.org/'),
            'Ein aktivierter Plugin-Link erscheint nicht in der Redaktion.');

        $pluginApiUrl = 'http://127.0.0.1:' . $port . '/plugin-api.php?plugin=beispiel-api-info';
        file_get_contents($pluginApiUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Eine nicht installierte Plugin-Information ist öffentlich erreichbar.');
        file_get_contents('http://127.0.0.1:' . $port . '/plugin-api.php?plugin=beispiel-navigation', false,
            stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Ein Plugin ohne API-Fähigkeit liefert eine öffentliche Information.');
        file_get_contents('http://127.0.0.1:' . $port . '/plugin-api.php?plugin[]=beispiel-api-info', false,
            stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Eine ungültige Plugin-Kennung wurde akzeptiert.');
        file_get_contents($pluginApiUrl . '&unknown=1', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'), 'Unbekannte API-Parameter wurden akzeptiert.');
        $pluginApiPost = $publicOptions;
        $pluginApiPost['http']['method'] = 'POST';
        file_get_contents($pluginApiUrl, false, stream_context_create($pluginApiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '405')
            && in_array('Allow: GET', $http_response_header ?? [], true), 'Die Plugin-API erlaubt eine andere Methode als GET.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && str_contains($pluginBody, 'Beispiel API-Information')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Das API-Plugin oder die Pluginrevision fehlt in der Verwaltung.');
        $apiPluginData = ['csrf' => $pluginToken[1], 'revision' => $updatedRevision[1],
            'plugin_id' => 'beispiel-api-info', 'action' => 'install'];
        $pluginPost['http']['content'] = http_build_query($apiPluginData);
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Das API-Plugin konnte nicht installiert werden.');
        file_get_contents($pluginApiUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Ein installiertes, deaktiviertes API-Plugin ist öffentlich erreichbar.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && !str_contains($pluginBody, 'plugin-api.php?plugin=beispiel-api-info')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Für das deaktivierte API-Plugin wird ein öffentlicher Link angezeigt.');
        $pluginPost['http']['content'] = http_build_query(array_replace($apiPluginData, [
            'action' => 'enable', 'revision' => $updatedRevision[1],
        ]));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Das API-Plugin konnte nicht aktiviert werden.');
        $apiBody = file_get_contents($pluginApiUrl, false, stream_context_create($publicOptions));
        $apiHeaders = $http_response_header ?? [];
        expect(is_string($apiBody) && json_decode($apiBody, true, 16, JSON_THROW_ON_ERROR) === ['data' => [
            'plugin' => 'beispiel-api-info', 'title' => 'Beispielinformation',
            'text' => 'Diese Information stammt aus einem aktivierten Plugin.',
        ]] && str_contains($apiHeaders[0] ?? '', '200') && in_array('Cache-Control: no-store', $apiHeaders, true),
            'Die aktivierte Plugin-API liefert nicht die erwartete ungecachte Information.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && str_contains($pluginBody, 'plugin-api.php?plugin=beispiel-api-info')
            && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $updatedRevision) === 1,
            'Der aktive API-Endpunkt ist nicht in der Pluginverwaltung sichtbar.');
        $originalPluginState = file_get_contents($pluginStatePath);
        $pluginState = json_decode((string) $originalPluginState, true, 16, JSON_THROW_ON_ERROR);
        foreach ($pluginState['plugins'] as &$pluginRecord) {
            if ($pluginRecord['id'] === 'beispiel-api-info') {
                $pluginRecord['manifest_sha256'] = str_repeat('0', 64);
            }
        }
        unset($pluginRecord);
        file_put_contents($pluginStatePath, json_encode($pluginState, JSON_THROW_ON_ERROR));
        $apiBody = file_get_contents($pluginApiUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503')
            && is_string($apiBody) && !str_contains($apiBody, 'Beispielinformation'),
            'Die API liefert Informationen trotz veränderter Plugin-Freigabe aus.');
        file_put_contents($pluginStatePath, $originalPluginState);
        $pluginPost['http']['content'] = http_build_query(array_replace($apiPluginData, [
            'action' => 'disable', 'revision' => $updatedRevision[1],
        ]));
        file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Das API-Plugin konnte nicht deaktiviert werden.');
        file_get_contents($pluginApiUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '404'),
            'Die Information eines deaktivierten API-Plugins blieb öffentlich.');
        $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
        expect(is_string($pluginBody) && !str_contains($pluginBody, 'plugin-api.php?plugin=beispiel-api-info'),
            'Der Link eines deaktivierten API-Plugins blieb in der Verwaltung sichtbar.');

        // Browser workflow: checking an external adapter has no side effect, and
        // installing/activating it remains a separate reviewed plugin action.
        $portableUrl = 'http://127.0.0.1:' . $port . '/admin-plugin-import.php';
        $portablePath = dirname($pluginStatePath) . DIRECTORY_SEPARATOR . 'portable-plugins.json';
        file_get_contents($portableUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Externer Plugin-Import ist öffentlich erreichbar.');
        file_get_contents($portableUrl, false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'), 'Editor kann externe Plugins importieren.');
        $portableBody = file_get_contents($portableUrl, false, stream_context_create($options));
        expect(is_string($portableBody) && str_contains($portableBody, 'Paket nur prüfen')
            && preg_match('/name="csrf" value="([a-f0-9]+)"/', $portableBody, $portableCsrf) === 1,
            'Die geschützte Importvorschau fehlt.');
        $portableAdapter = json_encode(['format' => 'hybrid-cms-portable-plugin', 'schema' => 1,
            'source' => ['system' => 'wordpress', 'slug' => 'runtime-hinweis', 'version' => '4.3',
                'url' => 'https://example.test/plugin', 'license' => 'MIT'],
            'manifest' => ['schema' => 1, 'id' => 'ext-wordpress-runtime-hinweis', 'name' => 'Portabler Runtime-Hinweis',
                'version' => '1.0.0', 'license' => 'MIT', 'capabilities' => ['public.notice'],
                'settings' => ['public.notice' => ['text' => 'Portabler Runtime-Testhinweis']]]], JSON_THROW_ON_ERROR);
        $portableUpload = $options;
        $portableUpload['http']['method'] = 'POST';
        $boundary = 'test-' . bin2hex(random_bytes(12));
        $portableUpload['http']['header'] .= "\r\nContent-Type: multipart/form-data; boundary=" . $boundary;
        $portableUpload['http']['content'] = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"csrf\"\r\n\r\n"
            . $portableCsrf[1] . "\r\n--" . $boundary . "\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nprepare\r\n--"
            . $boundary . "\r\nContent-Disposition: form-data; name=\"package\"; filename=\"adapter.json\"\r\n"
            . "Content-Type: application/json\r\n\r\n" . $portableAdapter . "\r\n--" . $boundary . "--\r\n";
        file_get_contents($portableUrl, false, stream_context_create($portableUpload));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303') && !file_exists($portablePath),
            'Die Browser-Vorschau schrieb ungeprüft eine Paketfreigabe.');
        $portableBody = file_get_contents($portableUrl, false, stream_context_create($options));
        expect(is_string($portableBody) && str_contains($portableBody, hash('sha256', $portableAdapter))
            && preg_match('/name="generation" value="([a-f0-9]{32})"/', $portableBody, $generation) === 1,
            'Prüfhash oder Bestätigungszustand fehlt in der Paketvorschau.');
        $portablePost = $options;
        $portablePost['http']['method'] = 'POST';
        $portablePost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $portableAction = ['csrf' => $portableCsrf[1], 'action' => 'approve', 'generation' => $generation[1], 'rights' => '1'];
        $portablePost['http']['content'] = http_build_query(array_replace($portableAction, ['csrf' => 'invalid']));
        file_get_contents($portableUrl, false, stream_context_create($portablePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403') && !file_exists($portablePath),
            'Paketfreigabe ohne CSRF war möglich.');
        $portablePost['http']['content'] = http_build_query(array_replace($portableAction, ['rights' => '0']));
        file_get_contents($portableUrl, false, stream_context_create($portablePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400') && !file_exists($portablePath),
            'Paketfreigabe ohne Rechtebestätigung war möglich.');
        $portablePost['http']['content'] = http_build_query($portableAction);
        file_get_contents($portableUrl, false, stream_context_create($portablePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303') && is_file($portablePath),
            'Geprüfter Adapter wurde nicht freigegeben.');
        $portablePublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($publicOptions));
        expect(is_string($portablePublic) && !str_contains($portablePublic, 'Portabler Runtime-Testhinweis'),
            'Die Rechtefreigabe hat das Modul automatisch aktiviert.');
        $portablePluginId = 'ext-wordpress-runtime-hinweis';
        foreach (['install', 'enable'] as $portablePluginAction) {
            $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
            expect(is_string($pluginBody) && str_contains($pluginBody, $portablePluginId)
                && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $portableRevision) === 1,
                'Externe Freigabe fehlt im regulären Plugin-Katalog.');
            $pluginPost['http']['content'] = http_build_query(['csrf' => $pluginToken[1], 'plugin_id' => $portablePluginId,
                'action' => $portablePluginAction, 'revision' => $portableRevision[1]]);
            file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Portable Installation bzw. Aktivierung fehlgeschlagen.');
        }
        $portablePublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($publicOptions));
        expect(is_string($portablePublic) && str_contains($portablePublic, 'Portabler Runtime-Testhinweis'),
            'Das separat aktivierte Drittanbietermodul ist öffentlich nicht funktionsfähig.');
        $portablePreimage = file_get_contents($portablePath);
        $portableDamaged = json_decode($portablePreimage, true, 32, JSON_THROW_ON_ERROR);
        $portableDamaged['releases'][0]['source']['license'] = 'Ungültige Änderung';
        file_put_contents($portablePath, json_encode($portableDamaged, JSON_THROW_ON_ERROR));
        $portablePublic = file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '200') && is_string($portablePublic)
            && !str_contains($portablePublic, 'Portabler Runtime-Testhinweis'),
            'Beschädigte externe Freigabe wurde gerendert oder blockierte die unabhängige öffentliche Seite.');
        file_put_contents($portablePath, $portablePreimage);
        foreach (['disable', 'remove'] as $portablePluginAction) {
            $pluginBody = file_get_contents($pluginUrl, false, stream_context_create($options));
            expect(is_string($pluginBody) && preg_match('/name="revision" value="([a-f0-9]{64})"/', $pluginBody, $portableRevision) === 1,
                'Modul-Änderungsstand fehlt.');
            $pluginPost['http']['content'] = http_build_query(['csrf' => $pluginToken[1], 'plugin_id' => $portablePluginId,
                'action' => $portablePluginAction, 'revision' => $portableRevision[1]]);
            file_get_contents($pluginUrl, false, stream_context_create($pluginPost));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'), 'Portables Modul konnte nicht unabhängig entfernt werden.');
        }
        $portableRegistry = json_decode((string) file_get_contents($portablePath), true, 32, JSON_THROW_ON_ERROR);
        $portablePost['http']['content'] = http_build_query(['csrf' => $portableCsrf[1], 'action' => 'revoke',
            'release' => $portablePluginId . ':1.0.0', 'receipt' => $portableRegistry['releases'][0]['approval_sha256'], 'confirm' => '1']);
        file_get_contents($portableUrl, false, stream_context_create($portablePost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303')
            && json_decode((string) file_get_contents($portablePath), true, 32, JSON_THROW_ON_ERROR)['releases'] === [],
            'Externe Katalogfreigabe konnte nicht unabhängig zurückgenommen werden.');

        expect(preg_match('/name="csrf" value="([a-f0-9]+)"/', $adminWithPlugin, $resetToken) === 1,
            'Das Admin-Token für die Kennwortverwaltung fehlt.');
        $aiUrl = 'http://127.0.0.1:' . $port . '/admin-ai-generate.php';
        file_get_contents($aiUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die lokale KI-Erzeugung war ohne Anmeldung erreichbar.');
        $aiPost = $editorOptions;
        $aiPost['http']['method'] = 'POST';
        $aiPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $aiData = ['csrf' => $editorCsrf[1], 'action' => 'generate',
            'topic' => 'Lokales Testthema', 'sources' => 'Lokale Testquelle'];
        $aiPost['http']['content'] = http_build_query(array_replace($aiData, ['csrf' => 'invalid']));
        file_get_contents($aiUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die lokale KI-Erzeugung akzeptierte ein ungültiges CSRF-Token.');
        $remoteMarker = $root . DIRECTORY_SEPARATOR . 'remote-model';
        $generateMarker = $root . DIRECTORY_SEPARATOR . 'generate-called';
        file_put_contents($remoteMarker, '1');
        $aiPost['http']['content'] = http_build_query($aiData);
        $remoteAi = file_get_contents($aiUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503') && is_string($remoteAi)
            && str_contains($remoteAi, 'Kein geeignetes lokal installiertes')
            && !file_exists($generateMarker),
            'Ein fernes Modell wurde nicht vor der Erzeugung abgewiesen.');
        unlink($remoteMarker);
        $incompleteMarker = $root . DIRECTORY_SEPARATOR . 'incomplete-output';
        file_put_contents($incompleteMarker, '1');
        $incompleteAi = file_get_contents($aiUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '503') && is_string($incompleteAi)
            && str_contains($incompleteAi, 'keinen vollständigen verwendbaren Vorschlag'),
            'Eine unvollständige Modellausgabe wurde akzeptiert.');
        unlink($incompleteMarker);
        unlink($generateMarker);
        file_get_contents($aiUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303') && is_file($generateMarker),
            'Der lokale KI-Testvorschlag konnte nicht erzeugt werden.');
        $localAi = file_get_contents($aiUrl, false, stream_context_create($editorOptions));
        expect(is_string($localAi) && str_contains($localAi, 'Lokaler Testvorschlag &lt;script&gt;')
            && preg_match('/name="local_token" value="([a-f0-9]{64})"/', $localAi, $localAiToken) === 1,
            'Die lokale KI-Ausgabe oder ihr Sitzungstoken fehlt.');
        $aiHandoff = [
            'csrf' => $editorCsrf[1], 'action' => 'review', 'local_token' => $localAiToken[1],
            'title' => 'Lokaler KI-Test', 'slug' => 'lokaler-ki-test', 'type' => 'page', 'excerpt' => '',
            'proposal' => 'Manipulierter KI-Text', 'sources' => 'Manipulierte Quelle',
        ];
        $aiPost['http']['content'] = http_build_query(array_replace($aiHandoff, ['local_token' => str_repeat('0', 64)]));
        file_get_contents($aiUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Ein ungültiges Token konnte eine lokale Ausgabe übernehmen.');
        $aiPost['http']['content'] = http_build_query($aiHandoff);
        file_get_contents($aiUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die lokale Ausgabe konnte nicht zur Prüfung übergeben werden.');
        $proposalUrl = 'http://127.0.0.1:' . $port . '/admin-proposal.php';
        $aiReview = file_get_contents($proposalUrl, false, stream_context_create($editorOptions));
        expect(is_string($aiReview) && str_contains($aiReview, 'Lokaler Testvorschlag &lt;script&gt;Text&lt;/script&gt;')
            && str_contains($aiReview, 'Lokale Testquelle') && !str_contains($aiReview, 'Manipulierter KI-Text')
            && preg_match('/name="review_token" value="([a-f0-9]{64})"/', $aiReview, $aiReviewToken) === 1,
            'Bei der Prüfungsübergabe wurde die lokale Ausgabe verändert.');
        $aiPost['http']['content'] = http_build_query(['csrf' => $editorCsrf[1], 'action' => 'accept',
            'review_token' => $aiReviewToken[1], 'confirm' => '1']);
        file_get_contents($proposalUrl, false, stream_context_create($aiPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der geprüfte lokale KI-Vorschlag konnte nicht übernommen werden.');
        $aiDraft = $content->query(
            "SELECT content_id, body_json, lifecycle FROM content_versions WHERE slug = 'lokaler-ki-test'"
        )->fetch(PDO::FETCH_ASSOC);
        $aiBody = is_array($aiDraft) ? json_decode($aiDraft['body_json'], true, 16, JSON_THROW_ON_ERROR) : null;
        expect(is_array($aiDraft) && $aiDraft['lifecycle'] === 'draft' && is_string($aiBody)
            && str_contains($aiBody, 'Lokaler Testvorschlag <script>Text</script>')
            && str_contains($aiBody, 'Lokale Testquelle') && str_contains($aiBody, 'local-test:latest'),
            'Der lokale KI-Entwurf enthält nicht den geprüften Text samt Herkunft.');
        file_get_contents($proposalUrl, false, stream_context_create($publicOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Die Vorschlagsprüfung war ohne Anmeldung erreichbar.');
        $proposalPost = $editorOptions;
        $proposalPost['http']['method'] = 'POST';
        $proposalPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $proposalData = [
            'csrf' => $editorCsrf[1], 'action' => 'review', 'title' => 'Geprüfter Vorschlag',
            'slug' => 'gepruefter-vorschlag', 'type' => 'page', 'excerpt' => 'Kurztext',
            'origin' => 'Manuell übernommen', 'kind' => 'ai',
            'sources' => 'Quelle <script>ungesichert</script>', 'proposal' => 'Geprüfter ursprünglicher Text',
        ];
        $proposalPost['http']['content'] = http_build_query(array_replace($proposalData, ['csrf' => 'invalid']));
        file_get_contents($proposalUrl, false, stream_context_create($proposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Ein Vorschlag konnte ohne CSRF-Schutz vorbereitet werden.');
        $proposalPost['http']['content'] = http_build_query($proposalData);
        file_get_contents($proposalUrl, false, stream_context_create($proposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Ein Vorschlag konnte nicht zur Prüfung vorbereitet werden.');
        $proposalReview = file_get_contents($proposalUrl, false, stream_context_create($editorOptions));
        expect(is_string($proposalReview) && str_contains($proposalReview, 'Geprüfter ursprünglicher Text')
            && str_contains($proposalReview, '&lt;script&gt;ungesichert&lt;/script&gt;')
            && !str_contains($proposalReview, '<script>ungesichert</script>')
            && preg_match('/name="review_token" value="([a-f0-9]{64})"/', $proposalReview, $proposalToken) === 1,
            'Die sitzungsgebundene Vorschlagsprüfung oder ihre Maskierung fehlt.');
        $acceptData = ['csrf' => $editorCsrf[1], 'action' => 'accept', 'review_token' => $proposalToken[1],
            'confirm' => '1', 'title' => 'Manipulierter Titel', 'proposal' => 'Manipulierter Text'];
        $proposalPost['http']['content'] = http_build_query(array_replace($acceptData, ['confirm' => '0']));
        file_get_contents($proposalUrl, false, stream_context_create($proposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Ein Vorschlag wurde ohne ausdrückliche Bestätigung übernommen.');
        $proposalPost['http']['content'] = http_build_query(array_replace($acceptData, ['review_token' => str_repeat('0', 64)]));
        file_get_contents($proposalUrl, false, stream_context_create($proposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Ein veraltetes Vorschlagstoken wurde akzeptiert.');
        $otherProposalPost = $proposalPost;
        $otherProposalPost['http']['header'] = "Cookie: PHPSESSID=historytestadmin\r\nContent-Type: application/x-www-form-urlencoded";
        $otherProposalPost['http']['content'] = http_build_query(array_replace($acceptData, ['csrf' => $resetToken[1]]));
        file_get_contents($proposalUrl, false, stream_context_create($otherProposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Eine andere Sitzung konnte die Vorschlagsprüfung übernehmen.');
        $proposalPost['http']['content'] = http_build_query($acceptData);
        file_get_contents($proposalUrl, false, stream_context_create($proposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der geprüfte Vorschlag konnte nicht übernommen werden.');
        $proposalQuery = $content->query(
            "SELECT content_id, title, body_json, lifecycle FROM content_versions WHERE slug = 'gepruefter-vorschlag'"
        );
        $proposalDraft = $proposalQuery->fetch(PDO::FETCH_ASSOC);
        $proposalQuery->closeCursor();
        $proposalBody = is_array($proposalDraft) ? json_decode($proposalDraft['body_json'], true, 16, JSON_THROW_ON_ERROR) : null;
        expect(is_array($proposalDraft) && $proposalDraft['title'] === 'Geprüfter Vorschlag'
            && $proposalDraft['lifecycle'] === 'draft' && is_string($proposalBody)
            && str_contains($proposalBody, 'Geprüfter ursprünglicher Text')
            && str_contains($proposalBody, 'Quelle <script>ungesichert</script>')
            && !str_contains($proposalBody, 'Manipulierter Text'),
            'Nicht der geprüfte Stand wurde als unveröffentlichter Entwurf gespeichert.');
        $proposalPublications = $content->prepare('SELECT COUNT(*) FROM content_publications WHERE content_id = ?');
        $proposalPublications->execute([$proposalDraft['content_id']]);
        expect((int) $proposalPublications->fetchColumn() === 0,
            'Ein übernommener Vorschlag wurde ohne weitere Freigabe veröffentlicht.');
        $proposalPublications->closeCursor();
        file_get_contents($proposalUrl, false, stream_context_create($proposalPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '400'),
            'Ein bereits übernommener Vorschlag konnte erneut übernommen werden.');

        $coverPost = $options;
        $coverPost['http']['method'] = 'POST';
        $coverPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $coverForm = [
            'csrf' => $resetToken[1], 'action' => 'create-draft', 'title' => 'Titelbild im Editor',
            'slug' => 'titelbild-im-editor', 'summary' => 'Kurztext', 'body' => 'Text',
            'role_key' => 'page', 'cover_media_id' => $mediaId,
        ];
        $coverPost['http']['content'] = http_build_query($coverForm);
        $invalidCover = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($coverPost));
        expect(is_string($invalidCover) && str_contains($invalidCover, 'ausgewähltes Medium'),
            'Ein nicht ausgewähltes Titelbild wurde akzeptiert.');
        expect((int) $content->query("SELECT COUNT(*) FROM content_versions WHERE slug = 'titelbild-im-editor'")->fetchColumn() === 0,
            'Eine ungültige Titelbildauswahl hat einen Entwurf gespeichert.');
        $coverForm['media_ids'] = [$mediaId];
        $coverPost['http']['content'] = http_build_query($coverForm);
        $content->prepare("UPDATE media_files SET mime_type = 'application/pdf' WHERE file_id = ?")
            ->execute([str_repeat('d', 64)]);
        try {
            $invalidCover = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
                false, stream_context_create($coverPost));
            expect(is_string($invalidCover) && str_contains($invalidCover, 'geeigneter Bilddatei'),
                'Eine Nichtbilddatei wurde als Titelbild akzeptiert.');
        } finally {
            $content->prepare("UPDATE media_files SET mime_type = 'image/png' WHERE file_id = ?")
                ->execute([str_repeat('d', 64)]);
        }
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($coverPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Ein Entwurf mit Titelbild konnte nicht angelegt werden.');
        $coverDraft = $content->query("SELECT content_id, version_id FROM content_versions "
            . "WHERE slug = 'titelbild-im-editor' AND version_no = 1")->fetch(PDO::FETCH_ASSOC);
        expect(is_array($coverDraft), 'Der Titelbildentwurf fehlt.');
        $coverRole = $content->prepare('SELECT usage_role FROM content_media_usages WHERE version_id = ? AND media_id = ?');
        $coverRole->execute([$coverDraft['version_id'], $mediaId]);
        expect($coverRole->fetchColumn() === 'cover', 'Das gewählte Titelbild wurde nicht gespeichert.');
        $coverRole->closeCursor();
        $coverEditUrl = 'http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $coverDraft['content_id'];
        $coverEditor = file_get_contents($coverEditUrl, false, stream_context_create($options));
        expect(is_string($coverEditor) && str_contains($coverEditor, 'name="cover_media_id"')
            && str_contains($coverEditor, 'Bestehende Zuordnung beibehalten (1)'),
            'Die Titelbildauswahl oder die bestehende Zuordnung fehlt im Editor.');
        $coverListUrl = 'http://127.0.0.1:' . $port . '/admin.php?suche=titelbild-im-editor';
        $coverThumb = 'admin-media.php?asset=' . $mediaId . '&amp;file=cover&amp;thumbnail=1';
        $coverDraftRights = $content->prepare('SELECT rights_status FROM media_assets WHERE media_id = ?');
        $coverDraftRights->execute([$mediaId]);
        $savedDraftRights = $coverDraftRights->fetchColumn();
        $coverDraftRights->closeCursor();
        $content->prepare("UPDATE media_assets SET rights_status = 'restricted' WHERE media_id = ?")->execute([$mediaId]);
        try {
            foreach ([$coverListUrl, 'http://127.0.0.1:' . $port . '/admin-content.php?suche=titelbild-im-editor',
                'http://127.0.0.1:' . $port . '/admin-content.php?suche=titelbild-im-editor&ansicht=karten'] as $listingUrl) {
                $coverListing = file_get_contents($listingUrl, false, stream_context_create($options));
                expect(is_string($coverListing) && str_contains($coverListing, 'cms-content-thumb-cover')
                    && str_contains($coverListing, $coverThumb),
                    'An authenticated listing does not show the restricted draft cover.');
            }
            $publicCoverDraft = file_get_contents('http://127.0.0.1:' . $port . '/index.php?seite=titelbild-im-editor',
                false, stream_context_create($publicOptions));
            expect(is_string($publicCoverDraft) && !str_contains($publicCoverDraft, $coverThumb),
                'Protected cover URL leaked on the public page.');
        } finally {
            $content->prepare('UPDATE media_assets SET rights_status = ? WHERE media_id = ?')->execute([$savedDraftRights, $mediaId]);
        }
        $coverForm['action'] = 'save-draft';
        $coverForm['content_id'] = $coverDraft['content_id'];
        unset($coverForm['role_key']);
        $invalidCoverForm = $coverForm;
        unset($invalidCoverForm['media_ids']);
        $invalidCoverForm['version_no'] = 1;
        $coverPost['http']['content'] = http_build_query($invalidCoverForm);
        $invalidCoverEdit = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($coverPost));
        expect(is_string($invalidCoverEdit) && str_contains($invalidCoverEdit, 'ausgewähltes Medium'),
            'Eine ungültige Titelbildänderung wurde akzeptiert.');
        $coverVersionCount = $content->prepare('SELECT MAX(version_no) FROM content_versions WHERE content_id = ?');
        $coverVersionCount->execute([$coverDraft['content_id']]);
        expect((int) $coverVersionCount->fetchColumn() === 1,
            'Eine ungültige Titelbildänderung erzeugte eine neue Fassung.');
        $coverVersionCount->closeCursor();
        foreach (['__keep' => 'cover', '' => 'inline', $mediaId => 'cover'] as $choice => $expectedRole) {
            $coverForm['version_no'] = isset($coverForm['version_no']) ? $coverForm['version_no'] + 1 : 1;
            $coverForm['cover_media_id'] = $choice;
            $coverPost['http']['content'] = http_build_query($coverForm);
            file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($coverPost));
            expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
                'Eine Titelbildänderung konnte nicht gespeichert werden.');
            $latestCover = $content->prepare('SELECT u.usage_role FROM content_versions v JOIN content_media_usages u '
                . 'ON u.site_id = v.site_id AND u.version_id = v.version_id '
                . 'WHERE v.content_id = ? AND v.version_no = ? AND u.media_id = ?');
            $latestCover->execute([$coverDraft['content_id'], $coverForm['version_no'] + 1, $mediaId]);
            expect($latestCover->fetchColumn() === $expectedRole, 'Die Titelbildänderung wurde falsch übernommen.');
            $latestCover->closeCursor();
        }
        $coverPost['http']['content'] = http_build_query([
            'csrf' => $resetToken[1], 'action' => 'publish', 'content_id' => $coverDraft['content_id'],
            'version_no' => 4,
        ]);
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($coverPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Der Entwurf mit Titelbild konnte nicht veröffentlicht werden.');
        $coverPublication = $content->prepare('SELECT u.usage_role FROM content_publications p '
            . 'JOIN content_media_usages u ON u.site_id = p.site_id AND u.version_id = p.version_id '
            . 'WHERE p.content_id = ? AND u.media_id = ?');
        $coverPublication->execute([$coverDraft['content_id'], $mediaId]);
        expect($coverPublication->fetchColumn() === 'cover', 'Die Titelbildauswahl ging bei der Veröffentlichung verloren.');
        $coverPublication->closeCursor();
        $coverSiteBytes = file_get_contents($siteConfigFile);
        $coverSiteConfig = json_decode($coverSiteBytes, true, 16, JSON_THROW_ON_ERROR);
        $coverSiteConfig['public_base_url'] = 'https://example.test/unterseite/';
        $coverOldRights = $content->prepare('SELECT rights_status FROM media_assets WHERE media_id = ?');
        $coverOldRights->execute([$mediaId]);
        $coverRights = $coverOldRights->fetchColumn();
        $coverOldRights->closeCursor();
        expect(is_string($coverRights), 'Die Rechteangabe für das Titelbild fehlt.');
        file_put_contents($siteConfigFile, json_encode($coverSiteConfig, JSON_THROW_ON_ERROR));
        $content->prepare("UPDATE media_assets SET rights_status = 'approved' WHERE media_id = ?")->execute([$mediaId]);
        try {
            foreach ([$coverListUrl, 'http://127.0.0.1:' . $port . '/admin-content.php?suche=titelbild-im-editor',
                'http://127.0.0.1:' . $port . '/admin-content.php?suche=titelbild-im-editor&ansicht=karten'] as $listingUrl) {
                $coverListing = file_get_contents($listingUrl, false, stream_context_create($options));
                expect(is_string($coverListing) && str_contains($coverListing, $coverThumb),
                    'An approved, published cover is missing from an admin listing.');
            }
            $publishedCoverPage = file_get_contents(
                'http://127.0.0.1:' . $port . '/index.php?seite=titelbild-im-editor',
                false, stream_context_create($publicOptions)
            );
            expect(is_string($publishedCoverPage) && str_contains($publishedCoverPage,
                '<meta property="og:image" content="https://example.test/unterseite/media.php?id='
                . $mediaId . '&amp;file=' . str_repeat('d', 64) . '">'),
                'Das im Editor ausgewählte Titelbild fehlt nach der Veröffentlichung in den Metadaten.');
        } finally {
            file_put_contents($siteConfigFile, $coverSiteBytes);
            $content->prepare('UPDATE media_assets SET rights_status = ? WHERE media_id = ?')->execute([$coverRights, $mediaId]);
        }

        $resetPost = $options;
        $resetPost['http']['method'] = 'POST';
        $resetPost['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
        $resetData = [
            'csrf' => $resetToken[1], 'action' => 'reset-user-password', 'user_id' => $editor['user_id'],
            'password' => 'Neues-sicheres-Testkennwort-123', 'password_confirm' => 'Neues-sicheres-Testkennwort-123',
        ];
        $resetPost['http']['content'] = http_build_query(array_replace($resetData, ['csrf' => 'invalid']));
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($resetPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '403'),
            'Die Kennwortänderung akzeptierte einen ungültigen CSRF-Token.');
        $editorReset = $resetPost;
        $editorReset['http']['header'] = "Cookie: PHPSESSID=historytesteditor\r\nContent-Type: application/x-www-form-urlencoded";
        $editorReset['http']['content'] = http_build_query(array_replace($resetData, ['csrf' => $editorCsrf[1]]));
        $rejectedReset = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($editorReset));
        expect(is_string($rejectedReset) && str_contains($rejectedReset, 'Nur Admins dürfen Kennwörter zurücksetzen'),
            'Ein Redaktionskonto konnte die Kennwortverwaltung aufrufen.');
        foreach ([
            ['password_confirm' => 'Anderes-sicheres-Kennwort-123'],
            ['password' => str_repeat('a', 73), 'password_confirm' => str_repeat('a', 73)],
            ['password' => "123456789012345\0", 'password_confirm' => "123456789012345\0"],
        ] as $invalidPassword) {
            $resetPost['http']['content'] = http_build_query(array_replace($resetData, $invalidPassword));
            $rejectedReset = file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
                false, stream_context_create($resetPost));
            expect(is_string($rejectedReset) && str_contains($rejectedReset, 'ungültig'),
                'Ein ungültiges Kennwort wurde akzeptiert.');
        }
        $resetPost['http']['content'] = http_build_query($resetData);
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($resetPost));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Das Redaktionskennwort konnte nicht zurückgesetzt werden.');
        $newHash = $cms->prepare('SELECT password_hash FROM cms_users WHERE user_id = ?');
        $newHash->execute([$editor['user_id']]);
        $storedHash = $newHash->fetchColumn();
        $newHash->closeCursor();
        expect(is_string($storedHash) && password_verify($resetData['password'], $storedHash)
            && !password_verify('runtime-editor-password-123', $storedHash),
            'Das Kennwort wurde nicht korrekt erneuert.');
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php',
            false, stream_context_create($editorOptions));
        expect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
            'Eine bestehende Sitzung blieb nach der Kennwortänderung gültig.');
        $audit = $cms->prepare("SELECT details_json FROM cms_audit_events WHERE action = 'user.password_reset' AND object_id = ?");
        $audit->execute([$editor['user_id']]);
        $auditDetails = $audit->fetchAll(PDO::FETCH_COLUMN);
        expect(count($auditDetails) === 1 && !str_contains($auditDetails[0], $resetData['password']),
            'Die Kennwortänderung wurde nicht sicher protokolliert.');
        $resetPost['http']['content'] = http_build_query(array_replace($resetData, ['user_id' => $user['user_id']]));
        file_get_contents('http://127.0.0.1:' . $port . '/admin.php', false, stream_context_create($resetPost));
        $ownHeaders = implode("\n", $http_response_header ?? []);
        expect(str_contains($ownHeaders, '303') && stripos($ownHeaders, 'Location: login.php?password=changed') !== false,
            'Die eigene Kennwortänderung erforderte keine erneute Anmeldung.');

        // Isolated fixture: the fallback may expose only an explicitly published contact link.
        $legalSite = $content->query('SELECT site_id FROM content_items LIMIT 1')->fetchColumn();
        $nowLegal = gmdate('Y-m-d\TH:i:s\Z', time() - 10);
        $legalItem = $content->prepare('INSERT INTO content_items (site_id, content_id, created_at) VALUES (?, ?, ?)');
        $legalVersion = $content->prepare(
            'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, title, '
            . 'slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_at) '
            . "VALUES (?, ?, ?, 1, 'page', 'default', ?, ?, 'de', 'plain', ?, '{}', ?, 1, ?)"
        );
        $legalPublish = $content->prepare(
            'INSERT INTO content_publications (site_id, content_id, version_id, published_at, route) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ([
            ['impressum', 'Impressum', "E-Mail: [redaktion@example.test](mailto:redaktion@example.test)\r\n\r\nWeitere Angaben", 'published'],
            ['datenschutzerklaerung', 'Datenschutz', 'Test Datenschutz', 'published'],
            ['kontakt', 'Privater Entwurf', 'E-Mail: [privat@example.test](mailto:privat@example.test)', 'draft'],
        ] as [$legalSlug, $legalTitle, $legalBody, $legalStatus]) {
            $legalId = bin2hex(random_bytes(16));
            $legalVersionId = bin2hex(random_bytes(16));
            $legalItem->execute([$legalSite, $legalId, $nowLegal]);
            $legalVersion->execute([$legalSite, $legalVersionId, $legalId, $legalTitle, $legalSlug,
                json_encode($legalBody, JSON_THROW_ON_ERROR), $legalStatus, $nowLegal]);
            if ($legalStatus === 'published') {
                $legalPublish->execute([$legalSite, $legalId, $legalVersionId, $nowLegal, '/' . $legalSlug]);
            }
        }
        $legalFallback = file_get_contents($contactUrl, false, stream_context_create($contactPublicOptions));
        expect(is_string($legalFallback) && str_contains($legalFallback, 'href="mailto:redaktion@example.test"')
            && str_contains($legalFallback, 'href="index.php?seite=impressum"')
            && !str_contains($legalFallback, 'privat@example.test') && !str_contains($legalFallback, 'name="message"'),
            'Der sichere Kontaktfallback verbindet keine veröffentlichte Kontaktadresse.');
        expect(is_string(file_get_contents('http://127.0.0.1:' . $port . '/index.php'))
            && str_contains((string) file_get_contents('http://127.0.0.1:' . $port . '/index.php'), 'href="contact.php"'),
            'Der veröffentlichte Kontaktfallback wird nicht verlinkt.');
        $inboxDb = new PDO('sqlite:' . $inboxPath);
        $inboxDb->exec('UPDATE workshop_settings SET enabled = 1');
        $legalWorkshop = file_get_contents($publicWorkshop . '?aufgabe=aufgabe-zwei', false,
            stream_context_create(['http' => ['timeout' => 5]]));
        expect(is_string($legalWorkshop) && str_contains($legalWorkshop, 'href="index.php?seite=datenschutzerklaerung"')
            && str_contains($legalWorkshop, 'Datenschutzerklärung zur Verarbeitung Ihrer Einsendung'),
            'Der direkte Datenschutzhinweis fehlt im Werkstattformular.');
    } finally {
        proc_terminate($server);
        proc_close($server);
        proc_terminate($mock);
        proc_close($mock);
        putenv($previousAiPort === false ? 'CMS19_OLLAMA_PORT' : 'CMS19_OLLAMA_PORT=' . $previousAiPort);
        putenv($previousMockRoot === false ? 'CMS_AI_MOCK_ROOT' : 'CMS_AI_MOCK_ROOT=' . $previousMockRoot);
    }
}

function runRuntimeAssertions(string $projectRoot): void
{
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-runtime.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-content-api.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-content-history.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-content-list.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-link-audit.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-plugins.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-login-throttle.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-rights-requests.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-contact.php';
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-website-elements.php';
    $site = splitSiteInstance();
    expect($site['site_key'] === 'runtime-test', 'Die Site-Konfiguration wurde nicht geladen.');
    $olderWebsite = splitWebsiteElementsDefaults();
    $olderWebsite['home_cards'] = [['label' => 'Alt', 'target' => 'content:' . str_repeat('a', 32)]];
    expect(splitWebsiteElementsValidate($olderWebsite)['home_cards'][0]['media_id'] === '',
        'Ältere Startseitenkarten ohne Bild konnten nicht weiterverwendet werden.');
    $atlasNavigation = splitWebsiteElementsDefaults();
    $atlasNavigation['navigation'] = array_map(static fn(string $route): array =>
        ['label' => $route, 'target' => 'route:' . $route], ['places', 'chronology', 'topics', 'posts']);
    expect(count(splitWebsiteElementsValidate($atlasNavigation)['navigation']) === 4,
        'Die Atlas-Übersichten konnten nicht als redaktionelle Navigation gewählt werden.');
    for ($attempt = 0; $attempt < 10; $attempt++) {
        expect(splitLoginThrottle($site['site_id'], '192.0.2.1', 10000) === 0,
            'Der Anmeldeschutz sperrte zu früh.');
    }
    expect(splitLoginThrottle($site['site_id'], '192.0.2.1', 10000) === 600
        && splitLoginThrottle($site['site_id'], '192.0.2.2', 10000) === 0
        && splitLoginThrottle('other-site', '192.0.2.1', 10000) === 0
        && splitLoginThrottle($site['site_id'], '192.0.2.1', 10600) === 0,
        'Anmeldesperre, Trennung oder Ablauf funktionieren nicht.');
    $invalidAddressRejected = false;
    try {
        splitLoginThrottle($site['site_id'], 'not-an-address', 10600);
    } catch (SplitRuntimeException) {
        $invalidAddressRejected = true;
    }
    expect($invalidAddressRejected, 'Der Anmeldeschutz akzeptierte eine ungültige Clientadresse.');
    $throttlePath = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'login-throttle.sqlite';
    $throttle = new PDO('sqlite:' . $throttlePath);
    $throttle->exec('PRAGMA user_version = 99');
    $throttle = null;
    $invalidSchemaRejected = false;
    try {
        splitLoginThrottle($site['site_id'], '192.0.2.1', 10600);
    } catch (SplitRuntimeException) {
        $invalidSchemaRejected = true;
    } finally {
        $throttle = new PDO('sqlite:' . $throttlePath);
        $throttle->exec('PRAGMA user_version = 1');
        $throttle = null;
    }
    expect($invalidSchemaRejected, 'Eine unbekannte Anmeldeschutz-Datenbankversion wurde akzeptiert.');
    $cms = splitCmsDatabase();
    $userQuery = $cms->prepare(
        'SELECT user_id, password_hash FROM cms_users WHERE site_id = :site_id AND login_name = :login_name'
    );
    $userQuery->execute(['site_id' => $site['site_id'], 'login_name' => 'runtime-admin']);
    $user = $userQuery->fetch();
    $password = getenv('CMS_BOOTSTRAP_PASSWORD');
    expect(is_array($user) && is_string($password) && password_verify($password, $user['password_hash']),
        'Das CLI-Administratorkonto wurde nicht korrekt eingerichtet.');

    $content = splitContentDatabase();
    $editorId = splitCreateUser(
        'runtime-editor',
        'Runtime Editor',
        '',
        'runtime-editor-password-123',
        'editor',
        $user['user_id']
    );
    expect(splitValidPassword(str_repeat('a', 72)) && !splitValidPassword(str_repeat('a', 73))
        && splitValidPassword(str_repeat('ä', 16)) && !splitValidPassword(str_repeat('ä', 8))
        && !splitValidPassword("123456789012345\0"),
        'Die Kennwortvalidierung beachtet Zeichen, Bytes oder Nullbytes nicht.');
    $unauthorizedReset = false;
    try {
        splitResetUserPassword($user['user_id'], 'Nur-ein-sicheres-Testkennwort', $editorId);
    } catch (InvalidArgumentException) {
        $unauthorizedReset = true;
    }
    expect($unauthorizedReset, 'Ein Redaktionskonto konnte Kennwörter auf Diensteebene zurücksetzen.');
    expect(splitContactDatabase(false) === null, 'Ein nicht eingerichteter Kontakteingang war bereits aktiv.');
    splitContactSetEnabled(true, false, $user['user_id']);
    $contactDatabase = splitContactDatabase(false);
    expect($contactDatabase instanceof PDO && splitContactEnabled($contactDatabase, $site['site_id']),
        'Der Kontakteingang konnte nicht aktiviert werden.');
    $contactEditorDenied = false;
    try {
        splitContactMessages($contactDatabase, $site['site_id'], $editorId);
    } catch (InvalidArgumentException) {
        $contactEditorDenied = true;
    }
    expect($contactEditorDenied, 'Ein Redaktionskonto konnte private Kontaktnachrichten lesen.');
    $invalidContactRejected = false;
    try {
        splitContactSubmit($contactDatabase, $site['site_id'], [
            'name' => 'Test', 'email' => 'invalid', 'message' => 'Nachricht',
        ], time());
    } catch (InvalidArgumentException) {
        $invalidContactRejected = true;
    }
    expect($invalidContactRejected, 'Eine ungültige Kontaktnachricht wurde akzeptiert.');
    splitContactSubmit($contactDatabase, $site['site_id'], [
        'name' => 'Test', 'email' => 'test@example.test', 'message' => 'Nachricht',
    ], time());
    $contactMessages = splitContactMessages($contactDatabase, $site['site_id'], $user['user_id']);
    expect(count($contactMessages) === 1 && $contactMessages[0]['message'] === 'Nachricht',
        'Eine Kontaktnachricht wurde nicht privat gespeichert.');
    $rateInsert = $contactDatabase->prepare(
        'INSERT INTO contact_submissions (site_id, submitted_at) VALUES (:site, :time)'
    );
    for ($i = 1; $i < SPLIT_CONTACT_SITE_LIMIT; $i++) {
        $rateInsert->execute(['site' => $site['site_id'], 'time' => time()]);
    }
    $globalLimitRejected = false;
    try {
        splitContactSubmit($contactDatabase, $site['site_id'], [
            'name' => 'Test', 'email' => 'test@example.test', 'message' => 'Über Limit',
        ], time());
    } catch (SplitContactLimitException) {
        $globalLimitRejected = true;
    }
    expect($globalLimitRejected
        && count(splitContactMessages($contactDatabase, $site['site_id'], $user['user_id'])) === 1,
        'Das globale Kontaktlimit wurde überschritten.');
    $contactDatabase->exec('DELETE FROM contact_submissions');
    $rateInsert = null;
    $staleContactRejected = false;
    try {
        splitContactSetEnabled(false, false, $user['user_id']);
    } catch (InvalidArgumentException) {
        $staleContactRejected = true;
    }
    expect($staleContactRejected, 'Eine veraltete Kontakteinstellung wurde akzeptiert.');
    splitContactDelete($contactDatabase, $site['site_id'], $contactMessages[0]['message_id'], $user['user_id']);
    splitContactSetEnabled(false, true, $user['user_id']);
    expect(splitContactMessages($contactDatabase, $site['site_id'], $user['user_id']) === []
        && !splitContactEnabled($contactDatabase, $site['site_id']),
        'Eine Kontaktnachricht wurde nicht gelöscht oder das Formular nicht deaktiviert.');
    $contactDatabase = null;
    $contactPath = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'contact.sqlite';
    expect(rename($contactPath, $contactPath . '.test-missing'), 'Kontaktbestand konnte für den Test nicht verschoben werden.');
    try {
        foreach ([false, true] as $create) {
            $missingRejected = false;
            try {
                splitContactDatabase($create);
            } catch (SplitRuntimeException) {
                $missingRejected = true;
            }
            expect($missingRejected, 'Ein fehlender eingerichteter Kontakteingang wurde stillschweigend ersetzt.');
        }
    } finally {
        expect(rename($contactPath . '.test-missing', $contactPath), 'Kontaktbestand konnte nicht wiederhergestellt werden.');
    }
    $rightsState = splitRightsRead();
    expect(is_array($rightsState) && count($rightsState['requests']) === 1,
        'Der historische Rechtebestand wurde nicht importiert.');
    $rightsEntry = $rightsState['requests'][0];
    $rightsRevision = splitRightsRevision($rightsEntry);
    $rightsInput = [
        'status' => 'confirmed', 'confirmation' => 'Schriftlich', 'confirmation_date' => '2024-02-29',
        'scope' => 'Online', 'notes' => 'Geprüft',
        'linked_content_id' => '', 'linked_media_id' => '',
    ];
    $editorRightsRejected = false;
    try {
        splitUpdateRightsRequest(1, $rightsRevision, $rightsInput, $editorId);
    } catch (InvalidArgumentException) {
        $editorRightsRejected = true;
    }
    expect($editorRightsRejected, 'Eine Redaktion ohne Adminrolle konnte Rechteanfragen ändern.');
    $invalidDateRejected = false;
    try {
        splitUpdateRightsRequest(1, $rightsRevision, array_replace($rightsInput, ['confirmation_date' => '2023-02-29']), $user['user_id']);
    } catch (InvalidArgumentException) {
        $invalidDateRejected = true;
    }
    expect($invalidDateRejected, 'Ein ungültiges Bestätigungsdatum wurde akzeptiert.');
    $invalidLinkRejected = false;
    try {
        splitUpdateRightsRequest(1, $rightsRevision, array_replace(
            $rightsInput, ['linked_content_id' => str_repeat('f', 32)]
        ), $user['user_id']);
    } catch (InvalidArgumentException) {
        $invalidLinkRejected = true;
    }
    expect($invalidLinkRejected, 'Ein unbekannter Inhalt wurde einer Rechteanfrage zugeordnet.');
    splitUpdateRightsRequest(1, $rightsRevision, $rightsInput, $user['user_id']);
    $updatedRights = splitRightsRead()['requests'][0];
    expect($updatedRights['status'] === 'confirmed' && $updatedRights['notes'] === 'Geprüft'
        && $updatedRights['media_id'] === 12 && $updatedRights['article_slug'] === 'testseite'
        && $updatedRights['owner'] === 'Testperson',
        'Eine Rechteänderung verwarf historische Angaben.');
    $staleRightsRejected = false;
    try {
        splitUpdateRightsRequest(1, $rightsRevision, $rightsInput, $user['user_id']);
    } catch (InvalidArgumentException) {
        $staleRightsRejected = true;
    }
    expect($staleRightsRejected, 'Eine veraltete Rechteänderung wurde akzeptiert.');
    $repeatImportRejected = false;
    try {
        splitImportRights(splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'legacy-rights.json');
    } catch (InvalidArgumentException) {
        $repeatImportRejected = true;
    }
    expect($repeatImportRejected && splitRightsRead()['requests'][0]['notes'] === 'Geprüft',
        'Ein erneuter Import überschrieb den bestehenden Rechtebestand.');
    expect((int) $cms->query(
        "SELECT COUNT(*) FROM cms_audit_events WHERE action IN ('rights.import_requested', 'rights.imported', "
        . "'rights.update_requested', 'rights.updated')"
    )->fetchColumn() === 4, 'Import oder Änderung des Rechtebestands wurden nicht auditiert.');
    $editorQuery = $cms->prepare(
        'SELECT u.status, u.password_hash, r.role_key FROM cms_users u '
        . 'JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id '
        . 'WHERE u.site_id = :site_id AND u.user_id = :user_id'
    );
    $editorQuery->execute(['site_id' => $site['site_id'], 'user_id' => $editorId]);
    $editor = $editorQuery->fetch();
    expect(is_array($editor) && $editor['status'] === 'active' && $editor['role_key'] === 'editor'
        && password_verify('runtime-editor-password-123', $editor['password_hash']),
        'Das Redaktionskonto wurde nicht korrekt eingerichtet.');

    $duplicateUserRejected = false;
    try {
        splitCreateUser(
            'runtime-editor',
            'Duplicate Editor',
            '',
            'runtime-editor-password-456',
            'editor',
            $user['user_id']
        );
    } catch (InvalidArgumentException) {
        $duplicateUserRejected = true;
    }
    expect($duplicateUserRejected, 'Ein doppelter Benutzername wurde akzeptiert.');

    $editorCannotManageUsers = false;
    try {
        splitCreateUser(
            'unauthorized-user',
            'Unauthorized User',
            '',
            'unauthorized-password-123',
            'editor',
            $editorId
        );
    } catch (InvalidArgumentException) {
        $editorCannotManageUsers = true;
    }
    expect($editorCannotManageUsers, 'Ein Redaktionskonto konnte Benutzer anlegen.');

    $lastAdminProtected = false;
    try {
        splitSetUserAccess($user['user_id'], 'editor', true, $user['user_id']);
    } catch (InvalidArgumentException) {
        $lastAdminProtected = true;
    }
    expect($lastAdminProtected, 'Das letzte aktive Admin-Konto konnte herabgestuft werden.');

    splitSetUserAccess($editorId, 'admin', true, $user['user_id']);
    splitSetUserAccess($editorId, 'editor', false, $user['user_id']);
    $editorQuery->execute(['site_id' => $site['site_id'], 'user_id' => $editorId]);
    $editor = $editorQuery->fetch();
    expect(is_array($editor) && $editor['status'] === 'disabled' && $editor['role_key'] === 'editor',
        'Benutzerrolle oder Deaktivierungsstatus wurde nicht gespeichert.');
    expect((int) $cms->query(
        "SELECT COUNT(*) FROM cms_audit_events WHERE action IN ('user.created', 'user.access_changed')"
    )->fetchColumn() === 3, 'Benutzeränderungen wurden nicht im Audit-Protokoll festgehalten.');

    splitCreateUser('runtime-reviewer', 'Runtime Reviewer', '', 'runtime-reviewer-password-123',
        'reviewer', $user['user_id']);
    splitSetUserAccess($editorId, 'editor', true, $user['user_id']);
    $editorContentId = splitCreateDraft('Redaktionsentwurf', 'redaktionsentwurf', '', 'Text', $editorId);
    $editorVersionQuery = $content->prepare(
        'SELECT version_id FROM content_versions WHERE site_id = :site AND content_id = :id'
    );
    $editorVersionQuery->execute(['site' => $site['site_id'], 'id' => $editorContentId]);
    $editorVersionId = $editorVersionQuery->fetchColumn();
    splitSetUserAccess($editorId, 'editor', false, $user['user_id']);
    $forbiddenOperations = [
        static fn() => splitCreateDraft('Unberechtigt', 'unberechtigt', '', '', $editorId),
        static fn() => splitUpdateDraft($editorContentId, 1, 'Unberechtigt', 'redaktionsentwurf', '', '', $editorId),
        static fn() => splitRestoreVersionAsDraft($editorContentId, $editorVersionId, 1, $editorId),
        static fn() => splitPublishDraft($editorContentId, $editorId, 1),
        static fn() => splitCreateDraft('Unbekannt', 'unbekannt', '', '', str_repeat('f', 32)),
    ];
    foreach ($forbiddenOperations as $operation) {
        $rejected = false;
        try {
            $operation();
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        expect($rejected, 'Ein nicht berechtigter Akteur konnte Inhalte ändern.');
    }

    expect(splitPublishedPages() === [], 'Nicht veröffentlichte Inhalte wurden öffentlich sichtbar.');
    $contentId = splitCreateDraft('Testseite', 'testseite', 'Kurztext', '<script>alert(1)</script>', $user['user_id']);
    $content->prepare('UPDATE content_versions SET metadata_json = :metadata WHERE site_id = :site AND content_id = :id')
        ->execute(['metadata' => '{"legacy":{"unmapped":"preserve"}}', 'site' => $site['site_id'], 'id' => $contentId]);
    $updatedVersion = splitUpdateDraft(
        $contentId,
        1,
        'Überarbeitete Testseite',
        'testseite',
        'Aktualisierter Kurztext',
        '<script>alert(1)</script>',
        $user['user_id']
    );
    expect($updatedVersion === 2, 'Eine Bearbeitung wurde nicht als neue Fassung gespeichert.');
    $metadataQuery = $content->prepare(
        'SELECT metadata_json FROM content_versions WHERE site_id = :site AND content_id = :id AND version_no = 2'
    );
    $metadataQuery->execute(['site' => $site['site_id'], 'id' => $contentId]);
    expect($metadataQuery->fetchColumn() === '{"legacy":{"unmapped":"preserve"}}',
        'Eine Bearbeitung hat vorhandene Fassungsmetadaten verworfen.');
    $staleUpdateRejected = false;
    try {
        splitUpdateDraft($contentId, 1, 'Veraltete Fassung', 'testseite', '', '', $user['user_id']);
    } catch (InvalidArgumentException) {
        $staleUpdateRejected = true;
    }
    expect($staleUpdateRejected, 'Eine Bearbeitung mit veralteter Versionsnummer wurde akzeptiert.');
    expect(splitPublishedPages() === [], 'Ein Entwurf wurde vor der Veröffentlichung angezeigt.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', []);
    expect($apiStatus === 200 && $apiResponse['data'] === [],
        'Die Content-API hat einen unveröffentlichten Entwurf ausgegeben.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', ['slug' => 'testseite']);
    expect($apiStatus === 404 && $apiResponse['error']['code'] === 'not_found',
        'Die Content-API hat einen unveröffentlichten Entwurf einzeln ausgegeben.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('POST', []);
    expect($apiStatus === 405 && $apiResponse['error']['code'] === 'method_not_allowed',
        'Die Content-API akzeptiert unerlaubte Methoden.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', ['slug' => ['testseite']]);
    expect($apiStatus === 400 && $apiResponse['error']['code'] === 'invalid_slug',
        'Die Content-API akzeptiert einen ungültigen Slug.');
    $stalePublishRejected = false;
    try {
        splitPublishDraft($contentId, $user['user_id'], 1);
    } catch (InvalidArgumentException) {
        $stalePublishRejected = true;
    }
    expect($stalePublishRejected && splitPublishedPages() === [],
        'Eine veraltete Entwurfsfassung konnte veröffentlicht werden.');
    splitPublishDraft($contentId, $user['user_id'], 2);
    $pages = splitPublishedPages();
    expect(count($pages) === 1 && $pages[0]['slug'] === 'testseite'
        && $pages[0]['title'] === 'Überarbeitete Testseite',
        'Die veröffentlichte Fassung fehlt in der öffentlichen Abfrage.');
    expect(splitPlainBody($pages[0]['body_json']) === '<script>alert(1)</script>',
        'Der Textkörper wurde bei der Speicherung verändert.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', ['slug' => 'testseite']);
    expect($apiStatus === 200 && $apiResponse['data']['title'] === 'Überarbeitete Testseite'
        && $apiResponse['data']['body'] === '<script>alert(1)</script>',
        'Die Content-API liefert die veröffentlichte Fassung nicht korrekt.');
    $html = splitRenderBody($pages[0]['body_json']);
    expect(str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'),
        'Der Seitentext wird nicht sicher HTML-escaped.');
    $structuredHtml = splitRenderBody(json_encode(
        "# Abschnitt\n\n**Fett** und [Beleg](https://example.test/)\n\n![Bild](media:1)\n\n"
        . '[Medium](media:2) <script>alert(1)</script>',
        JSON_THROW_ON_ERROR
    ), 'structured');
    expect(str_contains($structuredHtml, '<h2 id="abschnitt-1">Abschnitt</h2>')
        && str_contains($structuredHtml, '<strong>Fett</strong>')
        && str_contains($structuredHtml, 'Bildverweis noch nicht freigegeben.')
        && str_contains($structuredHtml, '[Medium](media:2)')
        && str_contains($structuredHtml, '&lt;script&gt;')
        && !str_contains($structuredHtml, '<script>'),
        'Strukturierter Text wurde nicht sicher dargestellt.');
    expect(splitUpdateDraft(
        $contentId,
        3,
        'Neue Arbeitsfassung',
        'neue-adresse',
        '',
        'Noch unveröffentlicht',
        $user['user_id']
    ) === 4, 'Eine veröffentlichte Fassung konnte nicht als neue Arbeitsfassung bearbeitet werden.');
    $pages = splitPublishedPages();
    expect(count($pages) === 1 && $pages[0]['title'] === 'Überarbeitete Testseite',
        'Eine unveröffentlichte Änderung hat die öffentliche Fassung ersetzt.');
    splitPublishDraft($contentId, $user['user_id'], 4);
    $pages = splitPublishedPages();
    expect(count($pages) === 1 && $pages[0]['title'] === 'Neue Arbeitsfassung'
        && $pages[0]['slug'] === 'neue-adresse',
        'Die aktualisierte Arbeitsfassung wurde nicht veröffentlicht.');

    $sourceVersionQuery = $content->prepare(
        'SELECT version_id FROM content_versions WHERE site_id = :site_id '
        . 'AND content_id = :content_id AND version_no = 2'
    );
    $sourceVersionQuery->execute(['site_id' => $site['site_id'], 'content_id' => $contentId]);
    $sourceVersionId = $sourceVersionQuery->fetchColumn();
    expect(is_string($sourceVersionId), 'Die historische Testfassung fehlt.');
    $currentVersionQuery = $content->prepare(
        'SELECT version_id FROM content_versions WHERE site_id = :site_id '
        . 'AND content_id = :content_id AND version_no = 5'
    );
    $currentVersionQuery->execute(['site_id' => $site['site_id'], 'content_id' => $contentId]);
    $currentVersionId = $currentVersionQuery->fetchColumn();
    expect(is_string($currentVersionId), 'Die aktuelle Testfassung fehlt.');
    $comparison = splitCompareContentVersions($content, $site['site_id'], $contentId, $sourceVersionId, $currentVersionId);
    expect($comparison['before_version'] === 2 && $comparison['after_version'] === 5
        && in_array('Titel', array_column($comparison['changes'], 'label'), true)
        && in_array('Text', array_column($comparison['changes'], 'label'), true),
        'Der Fassungsvergleich zeigt die Textänderungen nicht korrekt an.');
    expect(splitCompareContentVersions($content, $site['site_id'], $contentId, $sourceVersionId, $sourceVersionId)['changes'] === [],
        'Identische Fassungen wurden als unterschiedlich gemeldet.');
    $otherSiteRejected = false;
    try {
        splitCompareContentVersions($content, 'other-site', $contentId, $sourceVersionId, $currentVersionId);
    } catch (InvalidArgumentException) {
        $otherSiteRejected = true;
    }
    expect($otherSiteRejected, 'Der Fassungsvergleich hat standortfremde Daten zugänglich gemacht.');
    $staleRestoreRejected = false;
    try {
        splitRestoreVersionAsDraft($contentId, $sourceVersionId, 4, $user['user_id']);
    } catch (InvalidArgumentException) {
        $staleRestoreRejected = true;
    }
    expect($staleRestoreRejected, 'Eine Wiederherstellung mit veraltetem Stand wurde akzeptiert.');
    expect(splitRestoreVersionAsDraft($contentId, $sourceVersionId, 5, $user['user_id']) === 6,
        'Die historische Fassung wurde nicht als neuer Entwurf wiederhergestellt.');
    $pages = splitPublishedPages();
    expect(count($pages) === 1 && $pages[0]['title'] === 'Neue Arbeitsfassung',
        'Die Wiederherstellung hat die veröffentlichte Fassung sofort ersetzt.');
    splitPublishDraft($contentId, $user['user_id'], 6);
    $pages = splitPublishedPages();
    expect(count($pages) === 1 && $pages[0]['title'] === 'Überarbeitete Testseite'
        && $pages[0]['slug'] === 'testseite',
        'Die wiederhergestellte Fassung konnte nicht veröffentlicht werden.');

    $auditQuery = $cms->prepare(
        'SELECT action, actor_id, details_json FROM cms_audit_events WHERE site_id = :site AND object_id = :id'
    );
    $auditQuery->execute(['site' => $site['site_id'], 'id' => $contentId]);
    $events = $auditQuery->fetchAll();
    $actions = array_count_values(array_column($events, 'action'));
    foreach ([
        'content.create_requested' => 1, 'content.created' => 1,
        'content.update_requested' => 2, 'content.updated' => 2,
        'content.restore_requested' => 1, 'content.restored_as_draft' => 1,
        'content.publish_requested' => 3, 'content.published' => 3,
    ] as $action => $expectedCount) {
        expect(($actions[$action] ?? 0) === $expectedCount, 'Redaktionsaktion nicht vollständig protokolliert: ' . $action);
    }
    foreach ($events as $event) {
        $details = json_decode($event['details_json'], true, 16, JSON_THROW_ON_ERROR);
        expect($event['actor_id'] === $user['user_id'] && isset($details['version_id'], $details['version_no']),
            'Redaktionsaudit enthält keinen Akteur oder keine Fassung.');
    }
    $cms->exec("CREATE TRIGGER test_audit_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'content.update_requested' BEGIN SELECT RAISE(FAIL, 'audit unavailable'); END");
    $auditFailureRejected = false;
    try {
        splitUpdateDraft($contentId, 7, 'Nicht speichern', 'testseite', '', '', $user['user_id']);
    } catch (PDOException) {
        $auditFailureRejected = true;
    } finally {
        $cms->exec('DROP TRIGGER test_audit_failure');
    }
    $versionCount = $content->prepare('SELECT MAX(version_no) FROM content_versions WHERE site_id = :site AND content_id = :id');
    $versionCount->execute(['site' => $site['site_id'], 'id' => $contentId]);
    expect($auditFailureRejected && (int) $versionCount->fetchColumn() === 7,
        'Eine Änderung wurde trotz fehlgeschlagener Audit-Absicht gespeichert.');

    $rejectedDuplicate = false;
    try {
        splitCreateDraft('Andere Seite', 'testseite', '', '', $user['user_id']);
    } catch (InvalidArgumentException) {
        $rejectedDuplicate = true;
    }
    expect($rejectedDuplicate, 'Doppelte Seitenadressen wurden akzeptiert.');

    splitUpsertContentFieldDefinition($content, $site['site_id'], 'person', 'birth-year', 'number',
        'Geburtsjahr', true, false, 'required');
    splitUpsertContentFieldDefinition($content, $site['site_id'], 'person', 'source-url', 'url',
        'Quellenadresse', false, true, 'recommended');
    splitUpsertContentFieldDefinition($content, $site['site_id'], 'person', 'verified', 'boolean',
        'Geprüft', false, false, 'optional');
    splitUpsertContentFieldDefinition($content, $site['site_id'], 'person', 'event-date', 'date',
        'Ereignisdatum', false, false, 'optional');
    splitUpsertContentFieldDefinition($content, $site['site_id'], 'person', 'metadata', 'json',
        'Metadaten', false, false, 'optional');
    $sensitivePublicFieldRejected = false;
    try {
        splitUpsertContentFieldDefinition($content, $site['site_id'], 'person', 'secret', 'text',
            'Vertraulicher Wert', true, true, 'optional');
    } catch (InvalidArgumentException) {
        $sensitivePublicFieldRejected = true;
    }
    expect($sensitivePublicFieldRejected, 'Ein vertrauliches Feld wurde zur Veröffentlichung freigegeben.');
    expect(in_array('person', splitContentRoles($content, $site['site_id']), true),
        'Der neue Inhaltstyp wurde nicht verfügbar gemacht.');
    $testMediaId = str_repeat('c', 32);
    $content->prepare(
        'INSERT INTO media_assets '
        . '(site_id, media_id, storage_key, media_type, mime_type, rights_status, created_at, metadata_json) '
        . 'VALUES (:site_id, :media_id, :storage_key, :media_type, :mime_type, :rights_status, :created_at, :metadata_json)'
    )->execute([
        'site_id' => $site['site_id'],
        'media_id' => $testMediaId,
        'storage_key' => 'runtime-media',
        'media_type' => 'image',
        'mime_type' => 'image/png',
        'rights_status' => 'unverified',
        'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'metadata_json' => '{}',
    ]);
    $rightsRevision = splitRightsRevision(splitRightsRead()['requests'][0]);
    splitUpdateRightsRequest(1, $rightsRevision, array_replace($rightsInput, [
        'linked_content_id' => $contentId, 'linked_media_id' => $testMediaId,
    ]), $user['user_id']);
    $linkedRights = splitRightsRead()['requests'][0];
    expect($linkedRights['linked_content_id'] === $contentId && $linkedRights['linked_media_id'] === $testMediaId
        && $linkedRights['media_id'] === 12 && $linkedRights['article_slug'] === 'testseite',
        'Eine ausdrückliche Zuordnung verwarf historische Kennungen.');
    $content->prepare(
        'INSERT INTO media_files '
        . '(site_id, file_id, media_id, variant_key, storage_key, mime_type, byte_size, checksum) '
        . 'VALUES (:site_id, :file_id, :media_id, :variant_key, :storage_key, :mime_type, :byte_size, :checksum)'
    )->execute([
        'site_id' => $site['site_id'],
        'file_id' => str_repeat('d', 64),
        'media_id' => $testMediaId,
        'variant_key' => 'original',
        'storage_key' => 'media/' . $testMediaId . '/original.png',
        'mime_type' => 'image/png',
        'byte_size' => 1,
        'checksum' => str_repeat('e', 64),
    ]);
    expect(count(splitAvailableMedia($content, $site['site_id'])) === 1,
        'Ein aktives Medium mit Datei wurde nicht auswählbar.');
    $structuredId = splitCreateDraft(
        'Strukturierter Datensatz',
        'strukturierter-datensatz',
        '',
        '',
        $user['user_id'],
        'person',
        [],
        [$testMediaId]
    );
    $initialVersionQuery = $content->prepare(
        'SELECT version_id FROM content_versions WHERE site_id = :site_id AND content_id = :content_id '
        . 'AND version_no = 1'
    );
    $initialVersionQuery->execute(['site_id' => $site['site_id'], 'content_id' => $structuredId]);
    $initialVersionId = $initialVersionQuery->fetchColumn();
    expect(count(splitContentMediaUsages($content, $site['site_id'], $initialVersionId)) === 1,
        'Ein ausgewähltes Medium wurde nicht an die Inhaltsfassung gebunden.');
    $taskCount = $content->prepare(
        'SELECT COUNT(*) FROM editorial_tasks WHERE site_id = :site_id AND content_id = :content_id '
        . 'AND status = :status'
    );
    $taskCount->execute(['site_id' => $site['site_id'], 'content_id' => $structuredId, 'status' => 'pending']);
    expect((int) $taskCount->fetchColumn() === 2, 'Fehlende Pflicht-/Empfehlungsfelder erzeugen keine Aufgaben.');
    $structuredVersion = splitUpdateDraft(
        $structuredId,
        1,
        'Strukturierter Datensatz',
        'strukturierter-datensatz',
        '',
        '',
        $user['user_id'],
        [
            'birth-year' => '1984',
            'source-url' => 'https://example.test/source',
            'verified' => '1',
            'event-date' => '2024-02-29',
            'metadata' => '{"note":"geprüft"}',
        ]
    );
    expect($structuredVersion === 2, 'Strukturierte Felder konnten nicht als Fassung gespeichert werden.');
    $structuredVersionQuery = $content->prepare(
        'SELECT version_id FROM content_versions WHERE site_id = :site_id AND content_id = :content_id '
        . 'AND version_no = :version_no'
    );
    $structuredVersionQuery->execute([
        'site_id' => $site['site_id'],
        'content_id' => $structuredId,
        'version_no' => 2,
    ]);
    $structuredVersionId = $structuredVersionQuery->fetchColumn();
    $structuredValues = splitContentFieldValues($content, $site['site_id'], $structuredVersionId);
    expect($structuredValues['birth-year'] === 1984 && $structuredValues['verified'] === true
        && $structuredValues['source-url'] === 'https://example.test/source'
        && $structuredValues['event-date'] === '2024-02-29'
        && $structuredValues['metadata'] === ['note' => 'geprüft'],
        'Strukturierte Werte wurden nicht typisiert gespeichert.');
    $editorComparison = splitCompareContentVersions(
        $content, $site['site_id'], $structuredId, $initialVersionId, $structuredVersionId
    );
    $adminComparison = splitCompareContentVersions(
        $content, $site['site_id'], $structuredId, $initialVersionId, $structuredVersionId, true
    );
    expect(str_contains(json_encode($editorComparison, JSON_THROW_ON_ERROR), '1984')
        && !str_contains(json_encode($editorComparison, JSON_THROW_ON_ERROR), 'example.test')
        && str_contains(json_encode($adminComparison, JSON_THROW_ON_ERROR), 'example.test'),
        'Der Fassungsvergleich zeigt strukturierte Werte oder vertrauliche Felder falsch an.');
    $invalidStructuredUpdateRejected = false;
    try {
        splitUpdateDraft(
            $structuredId,
            2,
            'Ungültiger Datensatz',
            'strukturierter-datensatz',
            '',
            '',
            $user['user_id'],
            ['birth-year' => '1985', 'source-url' => 'javascript:alert(1)']
        );
    } catch (InvalidArgumentException) {
        $invalidStructuredUpdateRejected = true;
    }
    expect($invalidStructuredUpdateRejected, 'Eine ungültige strukturierte URL wurde akzeptiert.');
    $structuredVersion = splitUpdateDraft(
        $structuredId,
        2,
        'Strukturierter Datensatz',
        'strukturierter-datensatz',
        '',
        '',
        $user['user_id'],
        ['birth-year' => '1985', 'verified' => '0']
    );
    expect($structuredVersion === 3, 'Eine fehlende vertrauliche Eingabe verhinderte die Bearbeitung.');
    $structuredVersionQuery->execute([
        'site_id' => $site['site_id'],
        'content_id' => $structuredId,
        'version_no' => 3,
    ]);
    $structuredFinalVersionId = $structuredVersionQuery->fetchColumn();
    $structuredValues = splitContentFieldValues($content, $site['site_id'], $structuredFinalVersionId);
    expect($structuredValues['source-url'] === 'https://example.test/source'
        && $structuredValues['birth-year'] === 1985 && $structuredValues['verified'] === false,
        'Eine nicht editierbare vertrauliche Eingabe wurde nicht sicher übernommen.');
    $taskCount->execute(['site_id' => $site['site_id'], 'content_id' => $structuredId, 'status' => 'pending']);
    expect((int) $taskCount->fetchColumn() === 0, 'Vollständige Felder haben offene Redaktionsaufgaben behalten.');
    $content->prepare("UPDATE content_media_usages SET usage_role = 'cover' "
        . 'WHERE site_id = ? AND content_id = ? AND version_id = ? AND media_id = ?')
        ->execute([$site['site_id'], $structuredId, $structuredFinalVersionId, $testMediaId]);
    publishLatestRuntimeDraft($structuredId, $user['user_id']);
    $relationId = splitAddContentRelation(
        $content,
        $site['site_id'],
        $structuredId,
        $contentId,
        'references',
        2,
        'Belegseite'
    );
    $relations = splitContentRelations($content, $site['site_id'], $structuredId);
    expect(count($relations) === 1 && $relations[0]['relation_id'] === $relationId
        && $relations[0]['target_title'] === 'Überarbeitete Testseite'
        && $relations[0]['label'] === 'Belegseite',
        'Die Inhaltsbeziehung wurde nicht vollständig geladen.');
    $duplicateRelationRejected = false;
    try {
        splitAddContentRelation($content, $site['site_id'], $structuredId, $contentId, 'references', 3, '');
    } catch (InvalidArgumentException) {
        $duplicateRelationRejected = true;
    }
    expect($duplicateRelationRejected, 'Eine doppelte Inhaltsbeziehung wurde akzeptiert.');
    // Native imports carry camel-case relationship types. Editing must retain their exact semantics.
    $content->beginTransaction();
    try {
        foreach (['belongsTo', 'relatedTo', 'cites'] as $type) {
            $id = splitAddContentRelation($content, $site['site_id'], $structuredId, $contentId, $type, 0, '');
            $lookup = $content->prepare('SELECT relation_type FROM content_relations WHERE site_id = ? AND relation_id = ?');
            $lookup->execute([$site['site_id'], $id]);
            expect($lookup->fetchColumn() === $type, 'Native Beziehung wurde verändert: ' . $type);
        }
        $invalidRejected = false;
        try {
            splitAddContentRelation($content, $site['site_id'], $structuredId, $contentId, 'unknownType', 0, '');
        } catch (InvalidArgumentException) {
            $invalidRejected = true;
        }
        expect($invalidRejected, 'Unbekannte CamelCase-Beziehung wurde akzeptiert.');
    } finally {
        $content->rollBack();
    }
    $evidenceId = splitAddEvidenceLink(
        $content,
        $site['site_id'],
        $structuredId,
        $contentId,
        'body-1',
        'supports',
        'Seite 7'
    );
    $unreviewedEvidence = splitEvidenceLinks($content, $site['site_id'], $structuredId);
    $publishedPages = splitPublishedPages();
    $publishedStructuredPage = array_values(array_filter(
        $publishedPages,
        static fn(array $page): bool => $page['slug'] === 'strukturierter-datensatz'
    ))[0] ?? null;
    expect(count($unreviewedEvidence) === 1 && $unreviewedEvidence[0]['review_status'] === 'unreviewed'
        && is_array($publishedStructuredPage) && $publishedStructuredPage['public_evidence'] === [],
        'Ungeprüfte Quellenbezüge wurden öffentlich sichtbar.');
    $duplicateEvidenceRejected = false;
    try {
        splitAddEvidenceLink($content, $site['site_id'], $structuredId, $contentId, 'body-1', 'supports', 'Seite 7');
    } catch (InvalidArgumentException) {
        $duplicateEvidenceRejected = true;
    }
    expect($duplicateEvidenceRejected, 'Ein doppelter Quellenbezug wurde akzeptiert.');
    splitReviewEvidenceLink($content, $site['site_id'], $evidenceId, 'verified', $user['user_id']);
    $publishedPages = splitPublishedPages();
    $publishedStructuredPage = array_values(array_filter(
        $publishedPages,
        static fn(array $page): bool => $page['slug'] === 'strukturierter-datensatz'
    ))[0] ?? null;
    $publicEvidence = is_array($publishedStructuredPage) ? $publishedStructuredPage['public_evidence'] : [];
    expect(count($publicEvidence) === 1 && $publicEvidence[0]['source_title'] === 'Überarbeitete Testseite'
        && $publicEvidence[0]['source_slug'] === 'testseite' && $publicEvidence[0]['locator'] === 'Seite 7',
        'Geprüfte Quellenbezüge zu veröffentlichten Quellen wurden nicht angezeigt.');
    $targetedPage = splitPublishedPages('strukturierter-datensatz');
    expect(count($targetedPage) === 1 && $targetedPage[0]['public_evidence'] === $publicEvidence,
        'Eine gezielte Inhaltsabfrage verlor den Bezug zu einer anderen veröffentlichten Quelle.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', ['slug' => 'strukturierter-datensatz']);
    expect($apiStatus === 200 && count($apiResponse['data']['evidence']) === 1
        && $apiResponse['data']['evidence'][0]['slug'] === 'testseite',
        'Die gezielte API-Abfrage verlor einen öffentlichen Quellenbezug.');
    $content->prepare('UPDATE content_items SET deleted_at = :deleted WHERE site_id = :site AND content_id = :id')
        ->execute(['deleted' => '2024-01-01T00:00:00Z', 'site' => $site['site_id'], 'id' => $contentId]);
    expect(splitPublishedPages('strukturierter-datensatz')[0]['public_evidence'] === [],
        'Eine gelöschte Quelle blieb als öffentlicher Quellenbezug sichtbar.');
    $content->prepare('UPDATE content_items SET deleted_at = NULL WHERE site_id = :site AND content_id = :id')
        ->execute(['site' => $site['site_id'], 'id' => $contentId]);
    $incompleteId = splitCreateDraft(
        'Unvollständiger Datensatz',
        'unvollstaendiger-datensatz',
        '',
        '',
        $user['user_id'],
        'person'
    );
    splitPublishDraft($incompleteId, $user['user_id'], 1);
    $incompletePages = splitPublishedPages('unvollstaendiger-datensatz');
    expect(count($incompletePages) === 1 && $incompletePages[0]['public_fields'] === [],
        'Fehlende redaktionelle Angaben haben die Veröffentlichung verhindert oder offengelegt.');
    [$firstStatus, $firstPage] = splitContentApiResponse('GET', ['limit' => '1']);
    [$secondStatus, $secondPage] = splitContentApiResponse('GET', ['limit' => '1', 'offset' => '1']);
    expect($firstStatus === 200 && $secondStatus === 200
        && count($firstPage['data']) === 1 && count($secondPage['data']) === 1
        && $firstPage['data'][0]['id'] !== $secondPage['data'][0]['id']
        && $firstPage['meta'] === ['limit' => 1, 'offset' => 0, 'has_more' => true],
        'Die API-Seitennavigation lieferte keine getrennten, begrenzten Ergebnisse.');
    [$emptyStatus, $emptyPage] = splitContentApiResponse('GET', ['limit' => '1', 'offset' => '1000000']);
    expect($emptyStatus === 200 && $emptyPage['data'] === [] && $emptyPage['meta']['has_more'] === false,
        'Eine leere API-Seite wurde nicht korrekt gekennzeichnet.');
    [$filteredStatus, $filteredPage] = splitContentApiResponse('GET', [
        'type' => 'person', 'sort' => 'title_asc', 'limit' => '1', 'fields' => 'slug,title',
    ]);
    [$filteredNextStatus, $filteredNext] = splitContentApiResponse('GET', [
        'type' => 'person', 'sort' => 'title_asc', 'limit' => '1', 'offset' => '1', 'fields' => 'slug,title',
    ]);
    expect($filteredStatus === 200 && $filteredNextStatus === 200
        && $filteredPage['data'] === [['title' => 'Strukturierter Datensatz', 'slug' => 'strukturierter-datensatz']]
        && $filteredNext['data'] === [['title' => 'Unvollständiger Datensatz', 'slug' => 'unvollstaendiger-datensatz']]
        && $filteredPage['meta']['has_more'] === true && $filteredNext['meta']['has_more'] === false,
        'Typfilter, Sortierung, Feldauswahl oder Seitennavigation der API sind fehlerhaft.');
    [$descendingStatus, $descending] = splitContentApiResponse('GET', [
        'type' => 'person', 'sort' => 'title_desc', 'fields' => 'title',
    ]);
    expect($descendingStatus === 200 && array_column($descending['data'], 'title')
        === ['Unvollständiger Datensatz', 'Strukturierter Datensatz'],
        'Die absteigende API-Sortierung ist fehlerhaft.');
    $content->beginTransaction();
    try {
        $changeDate = $content->prepare('UPDATE content_publications SET published_at = :date WHERE content_id = :id');
        $changeDate->execute(['date' => '2001-01-01T00:00:00Z', 'id' => $structuredId]);
        $changeDate->execute(['date' => '2002-01-01T00:00:00Z', 'id' => $incompleteId]);
        [$ascStatus, $ascDates] = splitContentApiResponse('GET', [
            'type' => 'person', 'sort' => 'published_asc', 'fields' => 'slug',
        ]);
        [$descStatus, $descDates] = splitContentApiResponse('GET', [
            'type' => 'person', 'sort' => 'published_desc', 'fields' => 'slug',
        ]);
        expect($ascStatus === 200 && $descStatus === 200
            && array_column($ascDates['data'], 'slug') === ['strukturierter-datensatz', 'unvollstaendiger-datensatz']
            && array_column($descDates['data'], 'slug') === ['unvollstaendiger-datensatz', 'strukturierter-datensatz'],
            'Die Sortierung nach Veröffentlichungszeitpunkt ist fehlerhaft.');
    } finally {
        $content->rollBack();
    }
    [$singleSparseStatus, $singleSparse] = splitContentApiResponse('GET', [
        'slug' => 'strukturierter-datensatz', 'fields' => 'title,evidence',
    ]);
    expect($singleSparseStatus === 200 && array_keys($singleSparse['data']) === ['title', 'evidence']
        && $singleSparse['data']['evidence'][0]['slug'] === 'testseite',
        'Die Feldauswahl für einen einzelnen Inhalt ist fehlerhaft.');
    [$searchTypeStatus, $searchType] = splitContentApiResponse('GET', [
        'type' => 'person', 'q' => 'unvollstaendig', 'fields' => 'slug',
    ]);
    expect($searchTypeStatus === 200 && $searchType['data'] === [['slug' => 'unvollstaendiger-datensatz']],
        'Suchbegriff und Typfilter lassen sich nicht kombinieren.');
    [$draftStatus] = splitContentApiResponse('GET', ['slug' => 'redaktionsentwurf', 'fields' => 'title']);
    expect($draftStatus === 404, 'Die Feldauswahl machte einen Entwurf öffentlich sichtbar.');
    foreach ([
        ['type' => ['person']], ['type' => 'person;DROP'], ['sort' => 'title;DROP'],
        ['sort' => ['title_asc']], ['sort' => null], ['fields' => ''], ['fields' => ['title']],
        ['fields' => 'title,title'], ['fields' => 'title,password_hash'],
        ['slug' => 'testseite', 'type' => 'page'], ['slug' => 'testseite', 'sort' => 'title_asc'],
    ] as $invalidFilter) {
        [$status] = splitContentApiResponse('GET', $invalidFilter);
        expect($status === 400, 'Die API akzeptierte einen ungültigen Filter oder eine ungültige Feldauswahl.');
    }
    foreach ([
        ['limit' => '0'], ['limit' => '101'], ['limit' => ['1']], ['offset' => '-1'],
        ['offset' => '1000001'], ['limit' => '01'], ['slug' => 'testseite', 'limit' => '1'],
    ] as $invalidPagination) {
        [$status] = splitContentApiResponse('GET', $invalidPagination);
        expect($status === 400, 'Die API akzeptierte ungültige Seitennavigation.');
    }
    $publishedStructured = $content->prepare(
        'SELECT v.version_id FROM content_publications p JOIN content_versions v '
        . 'ON v.site_id = p.site_id AND v.version_id = p.version_id '
        . 'WHERE p.site_id = :site_id AND p.content_id = :content_id'
    );
    $publishedStructured->execute(['site_id' => $site['site_id'], 'content_id' => $structuredId]);
    $publishedVersionId = $publishedStructured->fetchColumn();
    $publishedValues = splitContentFieldValues($content, $site['site_id'], $publishedVersionId);
    expect($publishedValues['birth-year'] === 1985
        && $publishedValues['source-url'] === 'https://example.test/source',
        'Die Veröffentlichung hat strukturierte Feldwerte nicht übernommen.');
    expect(count(splitContentMediaUsages($content, $site['site_id'], $publishedVersionId)) === 1,
        'Eine verknüpfte Mediendatei wurde beim Veröffentlichen nicht übernommen.');
    expect(splitContentMediaUsages($content, $site['site_id'], $publishedVersionId)[0]['usage_role'] === 'cover',
        'Die Titelbildzuordnung wurde beim Veröffentlichen nicht übernommen.');
    splitSetMediaRightsStatus($content, $site['site_id'], $testMediaId, 'approved');
    $publicMedia = splitPublicMediaRecord($content, $site['site_id'], $testMediaId, str_repeat('d', 64));
    expect(is_array($publicMedia) && $publicMedia['storage_key'] === 'media/' . $testMediaId . '/original.png',
        'Ein freigegebenes Medium einer aktuell veröffentlichten Fassung wurde nicht verfügbar.');
    $publishedMediaPage = splitPublishedPages('strukturierter-datensatz')[0];
    expect(count($publishedMediaPage['public_media']) === 1
        && $publishedMediaPage['public_media'][0]['file_id'] === str_repeat('d', 64),
        'Freigegebene Medien wurden nicht in die öffentliche Seite eingebunden.');
    $reusablePublicImageQuery = splitPublicMediaUsageQuery($content);
    expect(splitReadPublicMediaUsages($reusablePublicImageQuery, $site['site_id'], $publishedVersionId)
        === $publishedMediaPage['public_media'], 'Prepared query changed the approved public image projection.');
    splitSetMediaRightsStatus($content, $site['site_id'], $testMediaId, 'restricted');
    expect(splitReadPublicMediaUsages($reusablePublicImageQuery, $site['site_id'], $publishedVersionId) === [],
        'Reusing a prepared statement exposed revoked media.');
    expect(splitPublicMediaRecord($content, $site['site_id'], $testMediaId, str_repeat('d', 64)) === null,
        'Ein eingeschränktes Medium wurde öffentlich verfügbar gemacht.');
    expect(splitPublishedPages('strukturierter-datensatz')[0]['public_media'] === [],
        'Ein eingeschränktes Medium wurde in der öffentlichen Seite angezeigt.');
    splitUpsertContentFieldDefinition($content, $site['site_id'], 'article', 'source-url', 'url',
        'Öffentliche Adresse', true, false, 'optional');
    splitUpsertContentFieldDefinition($content, $site['site_id'], 'article', 'birth-year', 'number',
        'Anderer Inhaltstyp', true, false, 'optional');
    $publicFields = splitPublishedPages('strukturierter-datensatz')[0]['public_fields'];
    expect(count($publicFields) === 1 && $publicFields[0]['field_key'] === 'birth-year'
        && $publicFields[0]['value'] === 1985,
        'Nur ausdrücklich öffentliche, nicht vertrauliche Felder dürfen erscheinen.');
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', ['slug' => 'strukturierter-datensatz']);
    expect($apiStatus === 200 && count($apiResponse['data']['fields']) === 1
        && $apiResponse['data']['fields'][0]['field_key'] === 'birth-year'
        && !str_contains(json_encode($apiResponse, JSON_THROW_ON_ERROR), 'example.test/source'),
        'Die Content-API hat vertrauliche oder falsche Felder ausgegeben.');
    [$sparseStatus, $sparseResponse] = splitContentApiResponse('GET', [
        'slug' => 'strukturierter-datensatz', 'fields' => 'fields,media',
    ]);
    expect($sparseStatus === 200 && $sparseResponse['data']['fields'] === $apiResponse['data']['fields']
        && $sparseResponse['data']['media'] === []
        && !str_contains(json_encode($sparseResponse, JSON_THROW_ON_ERROR), 'example.test/source'),
        'Die Feldauswahl umging die Freigabe vertraulicher Felder oder eingeschränkter Medien.');
    splitSetMediaRightsStatus($content, $site['site_id'], $testMediaId, 'approved');
    expect(splitUpdateDraft(
        $structuredId,
        4,
        'Strukturierter Datensatz',
        'strukturierter-datensatz',
        '',
        '',
        $user['user_id'],
        null,
        []
    ) === 5, 'Eine Medienverwendung konnte nicht aus der neuen Fassung entfernt werden.');
    $structuredVersionQuery->execute([
        'site_id' => $site['site_id'], 'content_id' => $structuredId, 'version_no' => 5,
    ]);
    $withoutMediaId = $structuredVersionQuery->fetchColumn();
    $mediaComparison = splitCompareContentVersions(
        $content, $site['site_id'], $structuredId, $initialVersionId, $withoutMediaId
    );
    expect(in_array('Medienverknüpfungen', array_column($mediaComparison['changes'], 'label'), true)
        && str_contains(json_encode($mediaComparison, JSON_THROW_ON_ERROR), $testMediaId),
        'Eine entfernte Medienverknüpfung fehlt im Fassungsvergleich.');
    publishLatestRuntimeDraft($structuredId, $user['user_id']);
    expect(splitPublicMediaRecord($content, $site['site_id'], $testMediaId, str_repeat('d', 64)) === null,
        'Ein Medium aus einer abgelösten Veröffentlichung blieb öffentlich erreichbar.');
    expect(splitPublishedPages('strukturierter-datensatz')[0]['public_media'] === [],
        'Ein altes Medium blieb in der neuen veröffentlichten Fassung sichtbar.');
    $longBody = str_repeat('a', 25000);
    $longContentId = splitCreateDraft('Langer Text', 'langer-text', '', $longBody, $user['user_id']);
    splitPublishDraft($longContentId, $user['user_id'], 1);
    [$apiStatus, $apiResponse] = splitContentApiResponse('GET', ['slug' => 'langer-text']);
    expect($apiStatus === 200 && $apiResponse['data']['body'] === $longBody,
        'Die Content-API hat einen längeren veröffentlichten Text abgeschnitten.');
    expect(str_contains(splitRenderBody(json_encode($longBody, JSON_THROW_ON_ERROR)), $longBody),
        'Die öffentliche Darstellung hat einen längeren Text abgeschnitten.');
    $structuredBodyId = splitCreateDraft('Blockinhalt', 'blockinhalt', '', 'Ausgangstext', $user['user_id']);
    $content->prepare('UPDATE content_versions SET body_json = :body WHERE site_id = :site AND content_id = :id')
        ->execute([
            'body' => '{"blocks":[{"text":"Erhalten"}]}',
            'site' => $site['site_id'],
            'id' => $structuredBodyId,
        ]);
    $structuredBodyRejected = false;
    try {
        splitUpdateDraft($structuredBodyId, 1, 'Blockinhalt', 'blockinhalt', '', 'Verlust', $user['user_id']);
    } catch (InvalidArgumentException) {
        $structuredBodyRejected = true;
    }
    expect($structuredBodyRejected, 'Ein strukturierter Text konnte verlustbehaftet überschrieben werden.');
    $deletedId = splitCreateDraft('Gelöschter Test', 'geloeschter-test', '', 'Text', $user['user_id']);
    $content->prepare('UPDATE content_items SET deleted_at = :deleted WHERE site_id = :site AND content_id = :id')
        ->execute(['deleted' => '2024-01-01T00:00:00Z', 'site' => $site['site_id'], 'id' => $deletedId]);
    $deletedPublicationRejected = false;
    try {
        splitPublishDraft($deletedId, $user['user_id'], 1);
    } catch (InvalidArgumentException) {
        $deletedPublicationRejected = true;
    }
    expect($deletedPublicationRejected, 'Ein gelöschter Inhalt konnte veröffentlicht werden.');
    $linkContentId = splitCreateDraft(
        'Linkprüfung', 'pruefseite', '',
        '[Gültig](index.php?seite=testseite) [Fehlt](index.php?seite=nicht-da) '
            . '[Extern](https://example.invalid/private-token)',
        $user['user_id']
    );
    $content->prepare('UPDATE content_versions SET body_format = :format WHERE site_id = :site AND content_id = :id')
        ->execute(['format' => 'structured', 'site' => $site['site_id'], 'id' => $linkContentId]);
    splitPublishDraft($linkContentId, $user['user_id'], 1);
    $content->prepare(
        'INSERT INTO content_redirects (site_id, redirect_id, legacy_namespace, legacy_source_id, old_path, new_path, '
        . 'source, created_at, target_content_id, resolution_status) VALUES (:site, :id, :namespace, :legacy, '
        . ':old, :new, :source, :created, NULL, :status)'
    )->execute([
        'site' => $site['site_id'], 'id' => str_repeat('8', 32), 'namespace' => 'legacy', 'legacy' => 'audit',
        'old' => '/test-weiterleitung', 'new' => '/nicht-da', 'source' => 'legacy',
        'created' => '2024-01-01T00:00:00Z', 'status' => 'resolved',
    ]);
    $linkReport = splitAuditPublicLinks();
    $linkFindings = array_values(array_filter($linkReport['findings'], static fn(array $entry): bool =>
        $entry['kind'] === 'link' && $entry['slug'] === 'pruefseite'));
    expect($linkReport['complete'] && $linkReport['ok'] >= 1 && $linkReport['broken'] >= 2
        && $linkReport['skipped'] >= 1 && count($linkFindings) === 1 && $linkFindings[0]['position'] === 2
        && !str_contains(json_encode($linkReport, JSON_THROW_ON_ERROR), 'private-token'),
        'Die lokale Linkprüfung bewertet Links oder Weiterleitungen falsch.');
    $duplicateId = splitCreateDraft('Doppelter Altinhalt', 'alter-test', '', 'Text', $user['user_id']);
    $content->prepare('UPDATE content_versions SET slug = :slug WHERE site_id = :site AND content_id = :id')
        ->execute(['slug' => 'testseite', 'site' => $site['site_id'], 'id' => $duplicateId]);
    expect(splitUpdateDraft($duplicateId, 1, 'Doppelter Altinhalt', 'testseite', '', 'Geänderter Text', $user['user_id']) === 2,
        'Ein bereits kollidierender Legacy-Slug verhindert das Speichern eines Entwurfs.');
    $duplicatePublicationRejected = false;
    try {
        publishLatestRuntimeDraft($duplicateId, $user['user_id']);
    } catch (InvalidArgumentException) {
        $duplicatePublicationRejected = true;
    }
    expect($duplicatePublicationRejected, 'Zwei öffentliche Inhalte konnten dieselbe Adresse erhalten.');
    $content->prepare('UPDATE content_versions SET slug = :slug WHERE site_id = :site AND content_id = :id AND version_no = 2')
        ->execute(['slug' => 'ungültige adresse', 'site' => $site['site_id'], 'id' => $duplicateId]);
    $invalidPublicationRejected = false;
    try {
        publishLatestRuntimeDraft($duplicateId, $user['user_id']);
    } catch (InvalidArgumentException) {
        $invalidPublicationRejected = true;
    }
    expect($invalidPublicationRejected, 'Eine ungültige Legacy-Adresse konnte veröffentlicht werden.');
    $deletedRouteId = splitCreateDraft('Alte Adresse', 'geloeschte-adresse', '', 'Alt', $user['user_id']);
    splitPublishDraft($deletedRouteId, $user['user_id'], 1);
    $content->prepare('UPDATE content_items SET deleted_at = :deleted WHERE site_id = :site AND content_id = :id')
        ->execute(['deleted' => '2024-01-01T00:00:00Z', 'site' => $site['site_id'], 'id' => $deletedRouteId]);
    $replacementId = splitCreateDraft('Neuer Inhalt', 'ersatz-adresse', '', 'Neu', $user['user_id']);
    $content->prepare('UPDATE content_versions SET slug = :slug WHERE site_id = :site AND content_id = :id')
        ->execute(['slug' => 'geloeschte-adresse', 'site' => $site['site_id'], 'id' => $replacementId]);
    splitPublishDraft($replacementId, $user['user_id'], 1);
    $replacement = splitPublishedPages('geloeschte-adresse');
    expect(count($replacement) === 1 && $replacement[0]['content_id'] === $replacementId,
        'Ein gelöschter Inhalt blockierte eine bereits bestehende kollidierende Legacy-Adresse.');
    $itemInsert = $content->prepare(
        'INSERT INTO content_items (site_id, content_id, legacy_namespace, legacy_source_id, created_at) '
        . 'VALUES (:site, :id, :namespace, :legacy, :created)'
    );
    $versionInsert = $content->prepare(
        'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, title, '
        . 'slug, language, body_format, body_json, metadata_json, lifecycle, schema_version, created_at) '
        . 'VALUES (:site, :version, :id, 1, :role, :template, :title, :slug, :language, :format, :body, '
        . ':metadata, :lifecycle, 1, :created)'
    );
    for ($i = 0; $i < 110; $i++) {
        $id = sprintf('%032x', $i + 100000);
        $itemInsert->execute([
            'site' => $site['site_id'], 'id' => $id, 'namespace' => 'classic',
            'legacy' => 'search-' . $i, 'created' => '2024-01-01T00:00:00Z',
        ]);
        $versionInsert->execute([
            'site' => $site['site_id'], 'version' => sprintf('%032x', $i + 200000), 'id' => $id,
            'role' => 'page', 'template' => 'default', 'title' => $i === 0 ? 'Archiv %_ Beispiel' : 'Archiv ' . $i,
            'slug' => 'listing-' . $i, 'language' => 'de', 'format' => 'plain', 'body' => '""',
            'metadata' => '{}', 'lifecycle' => 'draft', 'created' => '2024-01-01T00:00:00Z',
        ]);
    }
    $firstPage = splitListContent($content, $site['site_id'], 'Archiv', 1);
    $thirdPage = splitListContent($content, $site['site_id'], 'Archiv', 3);
    expect($firstPage['total'] === 110 && count($firstPage['items']) === 50 && $firstPage['pages'] === 3
        && count($thirdPage['items']) === 10,
        'Die Inhaltsliste zeigt nicht alle Treffer seitenweise an.');
    expect(splitListContent($content, $site['site_id'], '%_', 1)['total'] === 1,
        'Suchzeichen wurden als Platzhalter statt als Text behandelt.');
    expect(splitListContent($content, $site['site_id'], 'search-109', 1)['total'] === 1
        && splitListContent($content, 'other-site', 'Archiv', 1)['total'] === 0,
        'Legacy-ID-Suche oder Standorttrennung der Inhaltsliste ist fehlerhaft.');
    $content->prepare(
        'INSERT INTO content_working_drafts (site_id, draft_id, legacy_namespace, legacy_source_id, '
        . 'content_id, base_version_id, snapshot_json, updated_at, resolution_status) '
        . 'VALUES (:site, :draft, :namespace, :legacy, :content, :base, :snapshot, :updated, :status)'
    )->execute([
        'site' => $site['site_id'], 'draft' => str_repeat('f', 32), 'namespace' => 'classic', 'legacy' => '42',
        'content' => $contentId, 'base' => $sourceVersionId,
        'snapshot' => json_encode(['body' => '<script>legacy</script>'], JSON_THROW_ON_ERROR),
        'updated' => '2024-01-01T00:00:00Z', 'status' => 'pending-review',
    ]);
    $recoverySnapshot = [
        'title' => 'Wiederhergestellter Titel', 'slug' => 'listing-0', 'excerpt' => 'Alt-Kurztext',
        'body' => "# Alter Entwurf\n\n**Text**", 'type' => 'page', 'status' => 'published',
        'body_format' => 'structured', 'relations' => [], 'classic_topics' => ['primary' => 'topic-4'],
    ];
    $content->prepare(
        'INSERT INTO content_working_drafts (site_id, draft_id, legacy_namespace, legacy_source_id, '
        . 'content_id, base_version_id, snapshot_json, updated_at, resolution_status) '
        . 'VALUES (:site, :draft, :namespace, :legacy, :content, :base, :snapshot, :updated, :status)'
    )->execute([
        'site' => $site['site_id'], 'draft' => str_repeat('e', 32), 'namespace' => 'classic', 'legacy' => '43',
        'content' => sprintf('%032x', 100000), 'base' => sprintf('%032x', 200000),
        'snapshot' => json_encode($recoverySnapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'updated' => '2024-01-02T00:00:00Z', 'status' => 'pending-review',
    ]);
    splitSetUserAccess($editorId, 'editor', true, $user['user_id']);
    $themes = splitThemeCatalog();
    expect(isset($themes['nordlicht'], $themes['klar']) && splitThemeSelection() === null,
        'Core-Theme-Pakete oder Standardauswahl sind ungültig.');
    $releaseRange = ['min_core' => '2.0.0', 'max_core' => '3.0.0'];
    expect(splitThemeCoreCompatibility(null, $releaseRange) === 'unknown'
        && splitThemeCoreCompatibility('1.0.0', $releaseRange) === 'outside'
        && splitThemeCoreCompatibility('4.0.0', $releaseRange) === 'outside'
        && splitThemeCoreCompatibility('2.0.0', $releaseRange) === 'within'
        && splitThemeCoreCompatibility('2.0.0', ['min_core' => null, 'max_core' => null]) === 'unknown',
        'Die Core-Kompatibilität wurde falsch bewertet.');
    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-theme-peers.php';
    $counts = splitThemeKnownSiteCounts('local', 'klar', '1.0.0', [
        ['site_id' => 'remote', 'theme_id' => 'nordlicht', 'version' => '1.0.0', 'error' => null],
        ['site_id' => 'remote', 'theme_id' => 'nordlicht', 'version' => '1.0.0', 'error' => null],
        ['site_id' => 'conflict', 'theme_id' => 'klar', 'version' => '1.0.0', 'error' => null],
        ['site_id' => 'conflict', 'theme_id' => 'klar', 'version' => '2.0.0', 'error' => null],
        ['error' => 'nicht erreichbar'],
    ]);
    expect($counts['counts'] === ['klar' => 1, 'nordlicht' => 1] && $counts['conflicts'] === ['conflict'],
        'Doppelte oder widersprüchliche Theme-Iststände wurden falsch gezählt.');
    foreach (['http://127.0.0.1/theme-status.php', 'https://example.test/theme-status.php?query=1'] as $url) {
        $rejected = false;
        try {
            splitThemePeerRequest($url, str_repeat('a', 64));
        } catch (SplitRuntimeException) {
            $rejected = true;
        }
        expect($rejected, 'Eine unsichere Theme-Gegenstellenadresse wurde akzeptiert.');
    }
    $editorThemeRejected = false;
    try {
        splitSaveThemeSelection('nordlicht', null, $editorId);
    } catch (InvalidArgumentException) {
        $editorThemeRejected = true;
    }
    expect($editorThemeRejected && splitThemeSelection() === null, 'Ein Editor konnte das Theme ändern.');
    splitSaveThemeSelection('nordlicht', null, $user['user_id']);
    expect(splitThemeSelection() === 'nordlicht', 'Die Theme-Auswahl wurde nicht gespeichert.');
    $staleThemeRejected = false;
    try {
        splitSaveThemeSelection('klar', null, $user['user_id']);
    } catch (InvalidArgumentException) {
        $staleThemeRejected = true;
    }
    expect($staleThemeRejected && splitThemeSelection() === 'nordlicht',
        'Eine veraltete Theme-Auswahl konnte eine Änderung überschreiben.');
    splitSaveThemeSettings('nordlicht', ['accent' => '#123456'], splitThemeSettingsRevision([]), $user['user_id']);
    $staleSettingsRejected = false;
    try {
        splitSaveThemeSettings('klar', ['font' => 'serif'], splitThemeSettingsRevision([]), $user['user_id']);
    } catch (InvalidArgumentException) {
        $staleSettingsRejected = true;
    }
    expect($staleSettingsRejected, 'Eine veraltete Theme-Konfiguration konnte gespeichert werden.');
    $compatibility = splitThemeCompatibility([
        ['content_id' => 'test', 'title' => 'Ungültiger Block', 'body_format' => 'structured',
            'body_json' => json_encode(":::block unbekannt {}\n\n```\n:::block unbekannt {}\n```", JSON_THROW_ON_ERROR)],
        ['content_id' => 'valid', 'title' => 'Gültig', 'body_format' => 'structured',
            'body_json' => json_encode(':::block faq {"frage":"Frage","antwort":"Antwort"}', JSON_THROW_ON_ERROR)],
    ]);
    expect(count($compatibility) === 1 && $compatibility[0]['content_id'] === 'test'
        && $compatibility[0]['count'] === 1, 'Die Theme-Kompatibilitätsprüfung bewertet Funktionsblöcke falsch.');
    $fieldFixture = new PDO('sqlite::memory:');
    $fieldFixture->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $fieldFixture->exec('CREATE TABLE content_field_definitions (site_id TEXT, role_key TEXT, field_key TEXT, label TEXT, completeness_policy TEXT, sensitive INTEGER DEFAULT 0);
        CREATE TABLE content_field_values (site_id TEXT, version_id TEXT, field_key TEXT, value_status TEXT);
        INSERT INTO content_field_definitions (site_id, role_key, field_key, label, completeness_policy)
            VALUES ("runtime-test", "page", "hero", "Titelbild", "required"),
            ("runtime-test", "page", "note", "Notiz", "optional");
        INSERT INTO content_field_values VALUES ("runtime-test", "v1", "hero", "missing")');
    $fieldIssues = splitThemeCompatibility([['content_id' => 'test', 'title' => 'Test', 'body_format' => 'plain',
        'body_json' => '""', 'version_id' => 'v1', 'role_key' => 'page']], $fieldFixture, 'runtime-test');
    expect(count($fieldIssues) === 1 && $fieldIssues[0]['missing_fields'] === ['Titelbild'],
        'Fehlende redaktionelle Pflichtfelder wurden nicht korrekt gemeldet.');
    splitSaveThemeSelection('klar', 'nordlicht', $user['user_id']);
    expect(splitThemeSelectionState()['previous_theme_id'] === 'nordlicht'
        && splitThemeSettings()['nordlicht']['accent'] === '#123456',
        'Rollback oder gespeicherte Theme-Konfiguration fehlt.');
    $invalidThemeSettingsRejected = false;
    try {
        splitSaveThemeSettings('klar', ['accent' => 'red; }'], splitThemeSettingsRevision(splitThemeSettings()), $user['user_id']);
    } catch (InvalidArgumentException) {
        $invalidThemeSettingsRejected = true;
    }
    expect($invalidThemeSettingsRejected, 'Ungültige CSS-Werte wurden akzeptiert.');
    splitSaveThemeSelection(null, 'klar', $user['user_id']);
    expect(splitThemeSelection() === null, 'Die bisherige Darstellung konnte nicht wiederhergestellt werden.');
    splitSaveThemeSelection('nordlicht', null, $user['user_id']);
    expect((int) $cms->query("SELECT COUNT(*) FROM cms_audit_events WHERE action = 'theme.changed'")->fetchColumn() === 4,
        'Theme-Änderungen wurden nicht im Audit-Protokoll festgehalten.');
    $later = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    splitThemeRequestChange('klar', 'nordlicht', $later, $user['user_id']);
    $planned = splitThemeSelectionState();
    expect($planned['theme_id'] === 'nordlicht' && $planned['pending_change']['target'] === 'klar',
        'Ein zukünftiger Theme-Wechsel wurde vorzeitig aktiviert oder nicht gespeichert.');
    $pendingRevision = hash('sha256', json_encode($planned['pending_change'], JSON_THROW_ON_ERROR));
    $blocked = false;
    try {
        splitSaveThemeSelection('klar', 'nordlicht', $user['user_id']);
    } catch (InvalidArgumentException) {
        $blocked = true;
    }
    expect($blocked, 'Ein offener geplanter Wechsel konnte überschrieben werden.');
    splitThemeDecideChange('cancel', $pendingRevision, $user['user_id']);
    expect(splitThemeSelection() === 'nordlicht' && splitThemeSelectionState()['pending_change'] === null,
        'Der geplante Wechsel konnte nicht zurückgezogen werden.');
    splitThemeRequestChange('klar', 'nordlicht', $later, $user['user_id']);
    $scheduledFile = splitThemeSelectionPath();
    $scheduledData = json_decode(file_get_contents($scheduledFile), true, 16, JSON_THROW_ON_ERROR);
    $scheduledData['pending_change']['scheduled_at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 10);
    file_put_contents($scheduledFile, json_encode($scheduledData, JSON_THROW_ON_ERROR));
    expect(splitThemeSelection() === 'klar' && splitThemeSelectionState()['previous_theme_id'] === 'nordlicht',
        'Ein fälliger Theme-Wechsel ist nicht wirksam.');
    splitSaveThemeSelection('nordlicht', 'klar', $user['user_id']);
    $pluginCatalog = splitPluginCatalog();
    expect(count($pluginCatalog['entries']) === 3 && $pluginCatalog['problems'] === [] && splitPluginState() === [],
        'Der geprüfte Plugin-Katalog oder der Ausgangszustand ist ungültig.');
    $apiManifest = array_column($pluginCatalog['entries'], 'manifest', 'id')['beispiel-api-info'];
    unset($apiManifest['settings']['public.api-info']['title']);
    expect(\HybridCms\Plugins\inspectManifest($apiManifest)['manifest'] === null,
        'Eine API-Information ohne Titel wurde akzeptiert.');
    $apiManifest['settings']['public.api-info']['title'] = str_repeat('x', 121);
    expect(\HybridCms\Plugins\inspectManifest($apiManifest)['manifest'] === null,
        'Ein zu langer Titel der API-Information wurde akzeptiert.');
    $pluginRevision = splitPluginRevision(splitPluginState());
    $editorPluginRejected = false;
    try {
        splitChangePluginState('beispiel-hinweis', 'install', $pluginRevision, $editorId);
    } catch (InvalidArgumentException) {
        $editorPluginRejected = true;
    }
    expect($editorPluginRejected && splitPluginState() === [], 'Ein Editor konnte ein Plugin installieren.');
    splitChangePluginState('beispiel-hinweis', 'install', $pluginRevision, $user['user_id']);
    $stalePluginRejected = false;
    try {
        splitChangePluginState('beispiel-hinweis', 'enable', $pluginRevision, $user['user_id']);
    } catch (InvalidArgumentException) {
        $stalePluginRejected = true;
    }
    expect($stalePluginRejected && splitActivePlugins() === [], 'Eine veraltete Plugin-Auswahl wurde akzeptiert.');
    splitChangePluginState('beispiel-hinweis', 'enable', splitPluginRevision(splitPluginState()), $user['user_id']);
    $activePlugins = splitActivePlugins();
    expect(count($activePlugins) === 1
        && str_contains(splitPluginSlot($activePlugins, 'public.main.before'), 'Beispielhinweis')
        && str_contains(splitPluginSlot($activePlugins, 'public.footer.note'), 'Fußbereich-Hinweis'),
        'Das aktivierte Plugin wird nicht in den vorgesehenen Slots ausgegeben.');
    $unsafePlugin = [['capabilities' => ['public.notice'],
        'settings' => ['public.notice' => ['text' => '<script>alert(1)</script>']]]];
    expect(str_contains(splitPluginSlot($unsafePlugin, 'public.main.before'), '&lt;script&gt;')
        && !str_contains(splitPluginSlot($unsafePlugin, 'public.main.before'), '<script>'),
        'Plugin-Texte werden nicht sicher ausgegeben.');
    splitChangePluginState('beispiel-hinweis', 'disable', splitPluginRevision(splitPluginState()), $user['user_id']);
    expect(splitActivePlugins() === [], 'Ein deaktiviertes Plugin blieb aktiv.');
    $checkId = splitCreateDraft('Freigabeprüfung', 'freigabepruefung', '',
        "## Fehler\r\n\r\n```\r\n## Code\r\n```", $user['user_id'], 'page', [], [$testMediaId]);
    $content->prepare('UPDATE content_versions SET body_format = ?, metadata_json = ? WHERE content_id = ?')
        ->execute(['structured', '{"legacy":{"unmapped":"preserve"}}', $checkId]);
    $rejected = false;
    try {
        splitPublishDraft($checkId, $user['user_id'], 1);
    } catch (InvalidArgumentException $exception) {
        $rejected = str_contains($exception->getMessage(), 'Freigabecheck')
            && str_contains($exception->getMessage(), 'überspringt');
    }
    expect($rejected && splitPublishedPages('freigabepruefung') === [],
        'Eine fehlerhafte Überschriftenfolge wurde veröffentlicht.');
    expect(splitRepairFlatHeadingDraft($checkId, 1, $user['user_id']) === 2,
        'Der abgelehnte Entwurf konnte nicht korrigiert werden.');
    $correctedQuery = $content->prepare('SELECT body_json, metadata_json FROM content_versions WHERE content_id = ? AND version_no = 2');
    $correctedQuery->execute([$checkId]);
    $corrected = $correctedQuery->fetch(PDO::FETCH_ASSOC);
    expect(is_array($corrected) && json_decode($corrected['body_json'], true, 64, JSON_THROW_ON_ERROR)
        === "# Fehler\r\n\r\n```\r\n## Code\r\n```"
        && $corrected['metadata_json'] === '{"legacy":{"unmapped":"preserve"}}',
        'Die Überschriftenkorrektur veränderte Code oder Metadaten.');
    $correctedMedia = $content->prepare('SELECT COUNT(*) FROM content_media_usages u '
        . 'JOIN content_versions v ON v.site_id = u.site_id AND v.version_id = u.version_id '
        . 'WHERE v.content_id = ? AND v.version_no = 2 AND u.media_id = ?');
    $correctedMedia->execute([$checkId, $testMediaId]);
    expect((int) $correctedMedia->fetchColumn() === 1,
        'Die Überschriftenkorrektur verwarf eine Medienzuordnung.');
    $rejected = false;
    try {
        splitRepairFlatHeadingDraft($checkId, 1, $user['user_id']);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    expect($rejected, 'Eine veraltete Fassung konnte korrigiert werden.');
    $mixedId = splitCreateDraft('Gemischte Ebenen', 'gemischte-ebenen', '', "## Erstes\n\n# Zweites", $user['user_id']);
    $content->prepare('UPDATE content_versions SET body_format = ? WHERE content_id = ?')
        ->execute(['structured', $mixedId]);
    $rejected = false;
    try {
        splitRepairFlatHeadingDraft($mixedId, 1, $user['user_id']);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    expect($rejected, 'Verschiedene Überschriftenebenen wurden automatisch verändert.');
    splitPublishDraft($checkId, $user['user_id'], 2);
    expect(count(splitPublishedPages('freigabepruefung')) === 1,
        'Eine Warnung blockierte die Veröffentlichung einer korrigierten Fassung.');
    $blockText = ':::block faq {"frage":"Frage <script>","antwort":"Antwort"}' . "\n\n"
        . ':::block opening-hours {"timezone":"Europe/Berlin","week":{"mon":[["08:00","12:00"]]}}'
        . "\n\n" . ':::block person {"name":"Muster","lebensdaten":"1900–1980","text":"Biografie","quelle":"[Quelle](media:2)"}'
        . "\n\n" . ':::block source-note {"beleg":"[Fundstelle](https://example.test/)","hinweis":"Hinweis"}'
        . "\n\n" . ':::block tool-link {"id":"nicht-verfuegbar"}'
        . "\n\n" . ':::block faq {"frage":"unvollständig"}'
        . "\n\n```\n" . ':::block faq {"frage":"Code","antwort":"Code"}' . "\n```";
    $blockOutput = splitRenderBody(json_encode($blockText, JSON_THROW_ON_ERROR), 'structured');
    expect(str_contains($blockOutput, '<summary>Frage &lt;script&gt;</summary>')
        && str_contains($blockOutput, 'Öffnungszeiten') && str_contains($blockOutput, '08:00')
        && str_contains($blockOutput, '<h2>Muster</h2>') && str_contains($blockOutput, '[Quelle](media:2)')
        && str_contains($blockOutput, '<a href="https://example.test/">Fundstelle</a>')
        && str_contains($blockOutput, 'Dieser Funktionsblock ist noch nicht verfügbar.')
        && str_contains($blockOutput, '<pre><code>:::block faq')
        && !str_contains($blockOutput, '<script>'),
        'Funktionsblöcke werden nicht sicher und kontextabhängig gerendert.');
    $validBlock = ':::block person {"name":"Muster","lebensdaten":"1900–1980","text":"Biografie","quelle":"Quelle"}';
    $personReport = splitReleaseTextReport('Titel', '', json_encode($validBlock, JSON_THROW_ON_ERROR), 'structured');
    expect(count(array_filter($personReport->findings,
        static fn($finding): bool => $finding->severity === \HybridCms\Accessibility\Severity::error)) === 0,
        'Ein Personenblock erzeugt eine fehlerhafte Überschriftenhierarchie.');
    $invalidBlocks = ":::block unbekannt {}\n\n![Bild](https://example.test/image.png)";
    $invalidReport = splitReleaseTextReport('Titel', '', json_encode($invalidBlocks, JSON_THROW_ON_ERROR), 'structured');
    expect(count(array_filter($invalidReport->findings,
        static fn($finding): bool => $finding->severity === \HybridCms\Accessibility\Severity::error)) === 2,
        'Ungültige strukturierte Bild- oder Funktionsblöcke wurden nicht als Fehler erkannt.');
    $codeReport = splitReleaseTextReport('Titel', '', json_encode("```\n" . $invalidBlocks . "\n```", JSON_THROW_ON_ERROR), 'structured');
    expect(count(array_filter($codeReport->findings,
        static fn($finding): bool => $finding->severity === \HybridCms\Accessibility\Severity::error)) === 0,
        'Beispiele in Codeblöcken wurden als aktive Funktions- oder Bildblöcke geprüft.');
    $plainReport = splitReleaseTextReport('Titel', '', json_encode($invalidBlocks, JSON_THROW_ON_ERROR), 'plain');
    expect(count(array_filter($plainReport->findings,
        static fn($finding): bool => $finding->severity === \HybridCms\Accessibility\Severity::error)) === 0,
        'Klartext wurde fälschlich als strukturierter Block geprüft.');
    $invalidId = splitCreateDraft('Fehlerhafter Block', 'fehlerhafter-block', '', $invalidBlocks,
        $user['user_id'], bodyFormat: 'structured');
    $invalidRejected = false;
    try {
        splitPublishDraft($invalidId, $user['user_id'], 1);
    } catch (InvalidArgumentException $exception) {
        $invalidRejected = str_contains($exception->getMessage(), 'Funktionsblock');
    }
    expect($invalidRejected && splitPublishedPages('fehlerhafter-block') === [],
        'Ein nicht unterstützter Block wurde trotz Freigabefehler veröffentlicht.');
    splitUpdateDraft($invalidId, 1, 'Korrigierter Block', 'fehlerhafter-block', '', $validBlock, $user['user_id']);
    splitPublishDraft($invalidId, $user['user_id'], 2);
    expect(count(splitPublishedPages('fehlerhafter-block')) === 1,
        'Ein korrigierter Block konnte nicht veröffentlicht werden.');
    expect(str_contains(\HybridCms\PageBlocks\render('person', [
        'name' => 'Muster', 'lebensdaten' => '1900–1980', 'text' => 'Biografie', 'quelle' => 'Quelle',
    ]), '<h3>Muster</h3>'), 'Der bisherige Personenblock-Renderer wurde verändert.');
    $formatContent = splitCreateDraft('Formatwechsel', 'formatwechsel', '', $validBlock, $user['user_id'],
        bodyFormat: 'structured');
    expect(splitUpdateDraft($formatContent, 1, 'Formatwechsel', 'formatwechsel', '', $validBlock,
        $user['user_id'], bodyFormat: 'plain') === 2, 'Das Textformat konnte nicht explizit geändert werden.');
    $formats = $content->prepare('SELECT body_format, body_json FROM content_versions WHERE content_id = ? ORDER BY version_no');
    $formats->execute([$formatContent]);
    $formatVersions = $formats->fetchAll(PDO::FETCH_ASSOC);
    expect(count($formatVersions) === 2 && $formatVersions[0]['body_format'] === 'structured'
        && $formatVersions[1]['body_format'] === 'plain' && $formatVersions[0]['body_json'] === $formatVersions[1]['body_json'],
        'Der Formatwechsel hat den Text oder die ursprüngliche Fassung verändert.');
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'split-content-update.php';
    $packageEntry = static fn(string $slug): array => [
        'slug' => $slug, 'title' => 'Transaktion', 'excerpt' => '', 'body' => 'Text',
        'type' => 'page', 'body_format' => 'plain',
    ];
    $package = json_encode(['format' => 'hybrid-cms-content-update-v1', 'entries' => [
        $packageEntry('tx-a'), $packageEntry('tx-fail'),
    ]], JSON_THROW_ON_ERROR);
    $githubSource = ['repository' => 'example/content', 'commit' => str_repeat('a', 40),
        'path' => 'content.json', 'sha256' => hash('sha256', $package)];
    $retrieved = \HybridCms\ContentUpdate\pull($githubSource,
        static fn(string $url, int $limit): string => $package);
    expect($retrieved === $package, 'Das freigegebene GitHub-Paket konnte nicht geprüft werden.');
    $digestRejected = false;
    try {
        \HybridCms\ContentUpdate\pull($githubSource,
            static fn(string $url, int $limit): string => '{}');
    } catch (\HybridCms\ContentUpdate\ContentUpdateException) {
        $digestRejected = true;
    }
    expect($digestRejected, 'Ein GitHub-Paket mit falscher Prüfsumme wurde akzeptiert.');
    $content->exec("CREATE TRIGGER test_content_update_failure BEFORE INSERT ON content_versions "
        . "WHEN NEW.slug = 'tx-fail' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
    $failed = false;
    try {
        splitApplyContentUpdate($package, $user['user_id']);
    } catch (PDOException) {
        $failed = true;
    } finally {
        $content->exec('DROP TRIGGER test_content_update_failure');
    }
    expect($failed && (int) $content->query(
        "SELECT COUNT(*) FROM content_versions WHERE slug IN ('tx-a', 'tx-fail')"
    )->fetchColumn() === 0, 'Ein fehlerhaftes Inhaltspaket wurde teilweise übernommen.');
    $reportPackage = json_encode(['format' => 'hybrid-cms-content-update-v1',
        'entries' => [$packageEntry('audit-bericht-ausfall')]], JSON_THROW_ON_ERROR);
    $cms->exec("CREATE TRIGGER test_content_update_audit_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'content_update.applied' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
    try {
        $withoutReport = splitApplyContentUpdate($reportPackage, $user['user_id']);
    } finally {
        $cms->exec('DROP TRIGGER test_content_update_audit_failure');
    }
    expect(!$withoutReport['report_saved'] && $withoutReport['created'] === ['audit-bericht-ausfall']
        && (int) $content->query(
            "SELECT COUNT(*) FROM content_versions WHERE slug = 'audit-bericht-ausfall' AND lifecycle = 'draft'"
        )->fetchColumn() === 1,
        'Ein Auditfehler nach erfolgreicher Übernahme wurde nicht eindeutig gemeldet.');
    splitRecordAudit($cms, $site['site_id'], $user['user_id'], 'content_update.applied', 'content_update',
        str_repeat('c', 64), ['created' => 1, 'skipped' => 2], gmdate('Y-m-d\TH:i:s\Z'));
    $oldReport = splitLastContentUpdateReport();
    expect(is_array($oldReport) && $oldReport['created_count'] === 1 && $oldReport['skipped_count'] === 2
        && $oldReport['created'] === null,
        'Ein älterer Übernahmebericht ohne Adressliste konnte nicht gelesen werden.');
    require_once $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
        . DIRECTORY_SEPARATOR . 'verification.php';
    $siteConfig = [
        'id' => 'example', 'base_url' => 'https://example.test/', 'canonical_host' => 'example.test',
        'expected_title' => 'Start', 'detail_pages' => [['path' => 'detail', 'expected_title' => 'Detail']],
    ];
    $requests = [];
    $findings = \HybridCms\Verification\verifySiteWithRequester(
        $siteConfig,
        $siteConfig['base_url'],
        static function (string $url) use (&$requests): array {
            $requests[] = $url;
            $detail = str_ends_with($url, '/detail');
            $title = $detail ? 'Detail' : 'Start';
            return ['status' => 200, 'location' => null, 'body' => '<html><head><title>' . $title
                . '</title><link rel="canonical" href="https://example.test/"></head><body>'
                . ($detail ? 'Detailinhalt' : 'Startinhalt') . '</body></html>'];
        }
    );
    expect(count($requests) === 2
        && \HybridCms\Verification\verificationSummary($findings)['verdict'] === 'ERREICHBAR',
        'Die Website-Prüfung bewertet gültige Start- und Detailseiten falsch.');
    expect($content->query('PRAGMA foreign_key_check')->fetch() === false,
        'Der Runtime-Schreibpfad hat ungültige Fremdschlüssel erzeugt.');
}

function publishLatestRuntimeDraft(string $contentId, string $userId): void
{
    $query = splitContentDatabase()->prepare(
        'SELECT MAX(version_no) FROM content_versions WHERE site_id = :site AND content_id = :id'
    );
    $query->execute(['site' => splitSiteConfig()['site_id'], 'id' => $contentId]);
    $version = $query->fetchColumn();
    $query->closeCursor();
    expect($version !== false && $version !== null, 'Testentwurf fehlt.');
    splitPublishDraft($contentId, $userId, (int) $version);
}

function runCommand(array $command): void
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Ein Runtime-Testprozess konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        throw new RuntimeException('Ein Runtime-Testprozess ist fehlgeschlagen: ' . $stdout . $stderr);
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTestDirectory(string $path): void
{
    $realPath = realpath($path);
    $temporaryPrefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'hybrid-cms-split-runtime-';
    if ($realPath === false || stripos($realPath, $temporaryPrefix) !== 0) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($realPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($realPath);
}
