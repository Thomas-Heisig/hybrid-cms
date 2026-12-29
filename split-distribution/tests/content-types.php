<?php
declare(strict_types=1);

$project = dirname(__DIR__);
if (($argv[1] ?? null) !== '--child') {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-content-types-' . bin2hex(random_bytes(8));
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $root],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Typentestprozess konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $path = realpath($root);
    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-content-types-';
    if ($path !== false && stripos($path, $prefix) === 0) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
    if ($status !== 0) {
        throw new RuntimeException('Typentest fehlgeschlagen: ' . $stdout . $stderr);
    }
    echo $stdout;
    exit(0);
}
$root = $argv[2] ?? '';
$prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-content-types-';
if (preg_match('/\A' . preg_quote($prefix, '/') . '[a-f0-9]{16}\z/D', $root) !== 1 || file_exists($root)) {
    throw new RuntimeException('Ungültiges Testverzeichnis.');
}
$state = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
$config = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
if (!mkdir($state, 0700, true) || !mkdir($config, 0700, true)) {
    throw new RuntimeException('Testverzeichnis konnte nicht erstellt werden.');
}
$previousRoot = getenv('CMS_INSTANCE_ROOT');
$server = null;
try {
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'types-test', 'site_key' => 'types-test',
        'site_name' => 'Typentest', 'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    foreach (['cms' => 1, 'content' => 5] as $name => $count) {
        $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . $name . '.sqlite');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        for ($version = 1; $version <= $count; $version++) {
            $path = $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . $name . '-v' . $version . '.sql';
            $schema = file_get_contents($path);
            if ($schema === false) {
                throw new RuntimeException('Testschema fehlt.');
            }
            $db->exec($schema);
        }
        $db->exec('PRAGMA user_version = ' . $count);
        $db = null;
    }
    putenv('CMS_INSTANCE_ROOT=' . $root);
    require_once $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-runtime.php';
    require_once $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-content-list.php';
    require_once $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'split-search-metadata.php';
    $translationDb = new PDO('sqlite::memory:');
    $translationDb->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $translationDb->exec('CREATE TABLE content_relations (site_id TEXT, from_content_id TEXT, to_content_id TEXT, relation_type TEXT)');
    $translationDb->exec("INSERT INTO content_relations VALUES ('types-test', 'source', 'first', 'translation-public'), "
        . "('types-test', 'source', 'second', 'translation-public')");
    $sourceTranslation = ['content_id' => 'source', 'role_key' => 'page', 'language' => 'ar', 'slug' => 'arabisch'];
    $translationCandidates = [
        ['content_id' => 'first', 'role_key' => 'page', 'language' => 'de', 'slug' => 'deutsch'],
        ['content_id' => 'second', 'role_key' => 'page', 'language' => 'de', 'slug' => 'zweites-deutsch'],
    ];
    typeExpect(splitPublishedTranslationLinks($translationDb, 'types-test', $sourceTranslation, $translationCandidates) === [],
        'Mehrdeutige Übersetzungen derselben Sprache wurden öffentlich verlinkt.');
    $allTranslations = [$sourceTranslation, ...$translationCandidates];
    $reverse = splitPublishedTranslationLinks($translationDb, 'types-test', $translationCandidates[0], $allTranslations);
    typeExpect(splitPublishedSeoAlternates($translationDb, 'types-test', 'https://example.test/', $translationCandidates[0],
        $allTranslations, $reverse) === [], 'Eine nicht gegenseitige SEO-Sprachzuordnung wurde ausgegeben.');
    $translationDb->exec("DELETE FROM content_relations WHERE to_content_id = 'second'");
    $translations = splitPublishedTranslationLinks($translationDb, 'types-test', $sourceTranslation, $allTranslations);
    typeExpect(splitPublishedSeoAlternates($translationDb, 'types-test', 'https://example.test/', $sourceTranslation,
        $allTranslations, $translations) === [
            'ar' => 'https://example.test/index.php?seite=arabisch',
            'de' => 'https://example.test/index.php?seite=deutsch',
        ], 'Gegenseitige SEO-Sprachzuordnungen fehlen.');
    $cms = splitCmsDatabase();
    $cms->exec("INSERT INTO cms_instance (site_id, site_key, site_name, core_version, core_schema_version, data_schema_version) "
        . "VALUES ('types-test', 'types-test', 'Typentest', 'test', 1, 5)");
    $cms->exec("INSERT INTO cms_roles (site_id, role_key, name) VALUES ('types-test', 'editor', 'Redaktion')");
    $userId = str_repeat('a', 32);
    $passwordHash = password_hash('type-test-password', PASSWORD_DEFAULT);
    $cms->prepare("INSERT INTO cms_users (site_id, user_id, login_name, display_name, password_hash, status, created_at, updated_at) "
        . "VALUES ('types-test', ?, 'editor', 'Redaktion', ?, 'active', '2020', '2020')")->execute([$userId, $passwordHash]);
    $cms->prepare("INSERT INTO cms_user_roles (site_id, user_id, role_key, granted_at) VALUES ('types-test', ?, 'editor', '2020')")
        ->execute([$userId]);
    $content = splitContentDatabase();
    typeExpect(in_array('chronology', splitContentRoles($content, 'types-test'), true)
        && in_array('post', splitContentRoles($content, 'types-test'), true), 'Standardtypen fehlen ohne Felddefinitionen.');

    $topic = splitCreateDraft('Thema Eins', 'thema-eins', '', 'Thema', $userId, 'topic');
    splitPublishDraft($topic, $userId, 1);
    $post = splitCreateDraft('Beitrag Eins', 'beitrag-eins', '', 'Text', $userId, 'post', [], [], null, [$topic]);
    splitPublishDraft($post, $userId, 1);
    $page = splitCreateDraft('Nur Seite', 'nur-seite', '', 'Text', $userId);
    splitPublishDraft($page, $userId, 1);
    $eventLate = splitCreateDraft('Spätes Ereignis', 'ereignis-spaet', '', 'Text', $userId, 'chronology', [], [], '1950', [$topic]);
    splitPublishDraft($eventLate, $userId, 1);
    $eventEarly = splitCreateDraft('Frühes Ereignis', 'ereignis-frueh', '', 'Text', $userId, 'chronology', [], [], '1800-03-02');
    splitPublishDraft($eventEarly, $userId, 1);
    $eventUndated = splitCreateDraft('Undatiertes Ereignis', 'ereignis-ohne-datum', '', 'Text', $userId, 'chronology');
    splitPublishDraft($eventUndated, $userId, 1);
    $draftOnly = splitCreateDraft('Geheimer Entwurf', 'geheimer-entwurf', '', 'Text', $userId, 'post', [], [], null, [$topic]);
    $legacy = splitCreateDraft('Altes Kapitel', 'altes-kapitel', '', 'Text', $userId, 'chapter');
    $content->prepare("INSERT INTO content_relations (site_id, relation_id, from_content_id, to_content_id, "
        . "relation_type, sort_order, created_at) VALUES ('types-test', ?, ?, ?, 'belongsTo', 0, '2020')")
        ->execute([str_repeat('b', 32), $legacy, $topic]);
    splitPublishDraft($legacy, $userId, 1);

    $typeFilter = splitListContent($content, 'types-test', '', 1, 'chronology');
    typeExpect($typeFilter['total'] === 3, 'Der Inhaltsfilter berücksichtigt den Typ nicht.');
    try {
        splitUpdateDraft($eventLate, 2, 'Spätes Ereignis', 'ereignis-spaet', '', 'Text', $userId,
            [], [], false, '2025-02-29', [$topic]);
        throw new RuntimeException('Ungültiges Datum wurde angenommen.');
    } catch (InvalidArgumentException $expected) {
        typeExpect(str_contains($expected->getMessage(), 'Ereignisdatum'), 'Falscher Fehler beim Datum.');
    }
    splitUpdateDraft($eventLate, 2, 'Spätes Ereignis', 'ereignis-spaet', '', 'Text', $userId,
        [], [], false, '1700', []);
    $public = splitPublishedPages('ereignis-spaet')[0];
    typeExpect($public['event_date'] === '1950' && $public['topic_ids'] === [$topic],
        'Unveröffentlichte Änderungen an Datum oder Themen waren öffentlich sichtbar.');

    splitUpsertContentFieldDefinition($content, 'types-test', 'post', 'secret', 'text', 'Geheim', false, true, 'optional');
    splitUpsertContentFieldDefinition($content, 'types-test', 'page', 'secret', 'text', 'Öffentlich', true, false, 'optional');
    $secret = splitCreateDraft('Geheimer Typ', 'geheimer-typ', '', 'Text', $userId, 'post', ['secret' => 'vertraulich']);
    try {
        splitChangeContentType($secret, 1, 'page', $userId);
        throw new RuntimeException('Vertrauliches Feld hätte öffentlich werden können.');
    } catch (InvalidArgumentException $expected) {
        typeExpect(str_contains($expected->getMessage(), 'vertrauliche'), 'Falscher Fehler beim Feldschutz.');
    }
    typeExpect(splitChangeContentType($secret, 1, 'chronology', $userId) === 2, 'Typwechsel fehlgeschlagen.');
    splitUpdateDraft($secret, 2, 'Geheimer Typ', 'geheimer-typ', '', 'Text', $userId, [], [], false, '1900', []);
    $field = $content->query("SELECT f.value_json FROM content_field_values f JOIN content_versions v "
        . "ON v.site_id = f.site_id AND v.version_id = f.version_id WHERE v.content_id = '$secret' AND v.version_no = 3 "
        . "AND f.field_key = 'secret'")->fetchColumn();
    typeExpect(json_decode($field, true, 8, JSON_THROW_ON_ERROR) === 'vertraulich',
        'Beim Typwechsel oder späteren Speichern ging ein strukturiertes Feld verloren.');
    try {
        splitChangeContentType($secret, 1, 'post', $userId);
        throw new RuntimeException('Veraltete Fassung wurde angenommen.');
    } catch (InvalidArgumentException $expected) {
        typeExpect(str_contains($expected->getMessage(), 'neu laden'), 'Falscher Fehler bei veralteter Fassung.');
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($socket)) {
        throw new RuntimeException('Testport konnte nicht reserviert werden.');
    }
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $log = $root . DIRECTORY_SEPARATOR . 'server.log';
    $sessions = $root . DIRECTORY_SEPARATOR . 'sessions';
    mkdir($sessions, 0700, true);
    session_save_path($sessions);
    ini_set('session.use_strict_mode', '0');
    session_id('contenttypeseditor');
    session_start();
    $_SESSION = [
        'split_admin_user_id' => $userId,
        'split_password_version' => hash('sha256', $passwordHash),
        'split_last_activity' => time(),
    ];
    session_write_close();
    $metricsLog = $root . DIRECTORY_SEPARATOR . 'api-errors.log';
    $serverEnv = getenv();
    $serverEnv['CMS_API_METRICS'] = '1';
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions,
        '-d', 'log_errors=1', '-d', 'error_log=' . $metricsLog,
        '-S', '127.0.0.1:' . $port, '-t', $project . DIRECTORY_SEPARATOR . 'public'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $serverEnv);
    if (!is_resource($server)) {
        throw new RuntimeException('Testserver konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.1);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    typeExpect($ready, 'Testserver ist nicht erreichbar.');
    $options = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
    $base = 'http://127.0.0.1:' . $port . '/index.php';
    $posts = file_get_contents($base . '?ansicht=beitraege', false, $options);
    typeExpect(is_string($posts) && str_contains($posts, 'Beitrag Eins') && !str_contains($posts, 'Nur Seite')
        && !str_contains($posts, 'Geheimer Entwurf'), 'Die Beitragsübersicht zeigt falsche Inhalte.');
    foreach (['beitraege' => 'post', 'chronik' => 'chronology', 'orte' => 'place', 'themen' => 'topic', 'alle' => ''] as $view => $type) {
        $overview = file_get_contents($base . '?ansicht=' . $view . '&sprache=de', false, $options);
        typeExpect(is_string($overview)
            && str_contains(($http_response_header ?? [])[0] ?? '', '200')
            && ($view === 'orte' || str_contains($overview, 'index.php?ansicht=' . $view . '&amp;sprache=de" aria-current="page"'))
            && str_contains($overview, 'admin-content.php?typ=' . $type . '&amp;sprache=de')
            && !str_contains($overview, 'Geheimer Entwurf'),
            'Öffentliche Übersicht oder ihr geschützter Redaktionslink ist fehlerhaft: ' . $view);
        foreach (['beitraege', 'chronik', 'themen', 'alle'] as $other) {
            typeExpect(str_contains($overview, 'index.php?ansicht=' . $other . '&amp;sprache=de'),
                'Öffentliche Übersichtsnavigation verliert Ansicht oder Sprache: ' . $other);
        }
        typeExpect(!str_contains($overview, 'index.php?ansicht=orte&amp;sprache=de'),
            'Ein Ort fehlt im veröffentlichten Testbestand; die direkte Übersicht bleibt aufrufbar, aber kein automatischer Link darf erscheinen.');
    }
    $noRedirect = stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5]]);
    file_get_contents('http://127.0.0.1:' . $port . '/admin-content.php?typ=topic&sprache=de', false, $noRedirect);
    typeExpect(str_contains(($http_response_header ?? [])[0] ?? '', '303'),
        'Die verlinkte Redaktionsansicht war ohne Anmeldung erreichbar.');
    $chronology = file_get_contents($base . '?ansicht=chronik', false, $options);
    typeExpect(is_string($chronology) && str_contains($chronology, '1800-03-02') && str_contains($chronology, '1950')
        && !str_contains($chronology, '1700') && str_contains($chronology, 'Ohne Ereignisdatum')
        && str_contains($chronology, 'Frühes Ereignis') && str_contains($chronology, 'Spätes Ereignis')
        && str_contains($chronology, 'Undatiertes Ereignis')
        && strpos($chronology, 'Spätes Ereignis') < strpos($chronology, 'Frühes Ereignis')
        && strpos($chronology, 'Frühes Ereignis') < strpos($chronology, 'Undatiertes Ereignis'),
        'Die Chronik zeigt falsche Daten oder Reihenfolge.');
    $ascendingChronology = file_get_contents($base . '?ansicht=chronik&sort=chronology', false, $options);
    typeExpect(is_string($ascendingChronology)
        && strpos($ascendingChronology, 'Frühes Ereignis') < strpos($ascendingChronology, 'Spätes Ereignis'),
        'Manuelle aufsteigende Chronologie funktioniert nicht.');
    $topicPage = file_get_contents($base . '?seite=thema-eins', false, $options);
    typeExpect(is_string($topicPage) && str_contains($topicPage, 'Beitrag Eins')
        && str_contains($topicPage, 'Spätes Ereignis') && str_contains($topicPage, 'Altes Kapitel')
        && !str_contains($topicPage, 'Geheimer Entwurf'), 'Die Themenübersicht zeigt falsche Zuordnungen.');
    $api = file_get_contents('http://127.0.0.1:' . $port . '/api.php?slug=ereignis-spaet', false, $options);
    typeExpect(is_string($api) && !str_contains($api, 'editorial_topic_ids') && !str_contains($api, 'metadata_json'),
        'Interne Fassungsmetadaten wurden über die öffentliche API ausgegeben.');
    $apiHeaders = $http_response_header ?? [];
    $apiHeadersText = implode("\n", $apiHeaders);
    typeExpect(preg_match('/^ETag: (W\/"sha256-[a-f0-9]{64}")\r?$/mi', $apiHeadersText, $etagMatch) === 1
        && stripos($apiHeadersText, 'Cache-Control: private, no-cache') !== false
        && preg_match('/^Server-Timing: cms_api;dur=[0-9]+\.[0-9]{2}\r?$/mi', $apiHeadersText) === 1,
        'Die öffentliche API liefert keine private, erneut zu prüfende ETag-Antwort.');
    $etag = $etagMatch[1];
    $apiUrl = 'http://127.0.0.1:' . $port . '/api.php?slug=ereignis-spaet';
    $conditional = static function (string $url, string $validator, string $method = 'GET'): array {
        $context = stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'timeout' => 5,
            'header' => 'If-None-Match: ' . $validator,
        ]]);
        $body = file_get_contents($url, false, $context);
        return [$body, $http_response_header ?? []];
    };
    foreach ([$etag, substr($etag, 2), '"other,tag", ' . $etag, '*'] as $validator) {
        [$body, $headers] = $conditional($apiUrl, $validator);
        typeExpect(str_contains($headers[0] ?? '', '304') && $body === ''
            && stripos(implode("\n", $headers), 'ETag: ' . $etag) !== false
            && preg_match('/^Server-Timing: cms_api;dur=[0-9]+\.[0-9]{2}\r?$/mi', implode("\n", $headers)) === 1,
            'Eine passende bedingte API-Anfrage wurde nicht korrekt beantwortet.');
    }
    foreach (['"other"', $etag . ', invalid'] as $validator) {
        [$body, $headers] = $conditional($apiUrl, $validator);
        typeExpect(str_contains($headers[0] ?? '', '200') && $body === $api,
            'Ein nicht passender oder ungültiger Validator ersetzte die API-Antwort.');
    }
    [$body, $headers] = $conditional($apiUrl . '&fields=slug', $etag);
    typeExpect(str_contains($headers[0] ?? '', '200') && $body !== $api,
        'Ein Validator einer anderen Feldauswahl wurde übernommen.');
    foreach ([[$apiUrl, 'POST', '405'], [$apiUrl . '-nicht-vorhanden', 'GET', '404']] as [$url, $method, $status]) {
        [$body, $headers] = $conditional($url, '*', $method);
        $headersText = implode("\n", $headers);
        typeExpect(str_contains($headers[0] ?? '', $status) && stripos($headersText, 'Cache-Control: no-store') !== false
            && stripos($headersText, 'ETag:') === false && is_string($body) && $body !== ''
            && preg_match('/^Server-Timing: cms_api;dur=[0-9]+\.[0-9]{2}\r?$/mi', $headersText) === 1,
            'Ein API-Fehler wurde zwischengespeichert oder durch 304 ersetzt.');
    }
    $siteConfigPath = $config . DIRECTORY_SEPARATOR . 'site.json';
    $originalConfig = file_get_contents($siteConfigPath);
    typeExpect(is_string($originalConfig), 'Testkonfiguration konnte nicht gelesen werden.');
    $cacheConfig = json_decode($originalConfig, true, 8, JSON_THROW_ON_ERROR);
    $cacheConfig['public_api_shared_cache'] = true;
    file_put_contents($siteConfigPath, json_encode($cacheConfig, JSON_THROW_ON_ERROR));
    [$body, $headers] = $conditional($apiUrl, '"other"');
    typeExpect(str_contains($headers[0] ?? '', '200') && $body === $api
        && stripos(implode("\n", $headers), 'Cache-Control: public, no-cache') !== false,
        'Der ausdrücklich aktivierte gemeinsame Cache wurde nicht freigegeben.');
    [$body, $headers] = $conditional($apiUrl, $etag);
    typeExpect(str_contains($headers[0] ?? '', '304') && $body === ''
        && stripos(implode("\n", $headers), 'Cache-Control: public, no-cache') !== false,
        'Ein gemeinsamer Cache musste nicht erneut prüfen.');
    $cacheConfig['public_api_shared_cache'] = 'true';
    file_put_contents($siteConfigPath, json_encode($cacheConfig, JSON_THROW_ON_ERROR));
    [$body, $headers] = $conditional($apiUrl, '*');
    typeExpect(str_contains($headers[0] ?? '', '503')
        && stripos(implode("\n", $headers), 'Cache-Control: no-store') !== false
        && stripos(implode("\n", $headers), 'ETag:') === false,
        'Ungültige Cache-Konfiguration wurde nicht geschlossen abgelehnt.');
    $cacheConfig['public_api_shared_cache'] = true;
    file_put_contents($siteConfigPath, json_encode($cacheConfig, JSON_THROW_ON_ERROR));
    splitPublishDraft($eventLate, $userId, 3);
    [$body, $headers] = $conditional($apiUrl, $etag);
    typeExpect(str_contains($headers[0] ?? '', '200') && is_string($body) && $body !== $api
        && stripos(implode("\n", $headers), 'Cache-Control: public, no-cache') !== false,
        'Eine veränderte Veröffentlichung wurde mit dem alten Validator nicht ausgeliefert.');
    $currentHeaders = implode("\n", $headers);
    typeExpect(preg_match('/^ETag: (W\/"sha256-[a-f0-9]{64}")\r?$/mi', $currentHeaders, $currentTag) === 1,
        'Die veränderte Veröffentlichung besitzt keinen Validator.');
    $expire = $content->prepare("UPDATE content_publications SET expires_at = '2000-01-01T00:00:00Z' "
        . "WHERE site_id = 'types-test' AND content_id = ?");
    $expire->execute([$eventLate]);
    [$body, $headers] = $conditional($apiUrl, $currentTag[1]);
    typeExpect(str_contains($headers[0] ?? '', '404')
        && stripos(implode("\n", $headers), 'Cache-Control: no-store') !== false,
        'Eine abgelaufene Veröffentlichung wurde durch einen alten Validator bestätigt.');
    file_put_contents($siteConfigPath, $originalConfig);
    [$body, $headers] = $conditional('http://127.0.0.1:' . $port . '/api.php?slug=nur-seite', '"other"');
    typeExpect(str_contains($headers[0] ?? '', '200')
        && stripos(implode("\n", $headers), 'Cache-Control: private, no-cache') !== false,
        'Nach dem Deaktivieren blieb die API für gemeinsame Caches freigegeben.');
    $topicAfterPublish = file_get_contents($base . '?seite=thema-eins', false, $options);
    typeExpect(is_string($topicAfterPublish) && !str_contains($topicAfterPublish, 'Spätes Ereignis')
        && str_contains($topicAfterPublish, 'Altes Kapitel'), 'Die veröffentlichte Themenauswahl wurde nicht übernommen.');
    $adminUrl = 'http://127.0.0.1:' . $port . '/admin.php?bearbeiten=' . $page;
    $editorOptions = ['http' => ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
        'header' => 'Cookie: PHPSESSID=contenttypeseditor']];
    $editor = file_get_contents($adminUrl, false, stream_context_create($editorOptions));
    typeExpect(is_string($editor) && str_contains($editor, 'Inhaltstyp ändern')
        && str_contains($editor, 'Chronikeintrag') && str_contains($editor, 'name="topic_ids[]"')
        && preg_match('/name="csrf" value="([a-f0-9]+)"/', $editor, $token) === 1,
        'Typ- oder Themenauswahl fehlt im Editor.');
    $editorOptions['http']['method'] = 'POST';
    $editorOptions['http']['header'] .= "\r\nContent-Type: application/x-www-form-urlencoded";
    $editorOptions['http']['content'] = http_build_query([
        'csrf' => $token[1], 'action' => 'change-type', 'content_id' => $page, 'version_no' => 2, 'role_key' => 'post',
    ]);
    file_get_contents($adminUrl, false, stream_context_create($editorOptions));
    typeExpect(str_contains(($http_response_header ?? [])[0] ?? '', '303')
        && splitPublishedPages('nur-seite')[0]['role_key'] === 'page',
        'Typwechsel änderte die veröffentlichte Fassung oder schlug fehl.');
    splitPublishDraft($page, $userId, 3);
    $postsAfterPublish = file_get_contents($base . '?ansicht=beitraege', false, $options);
    typeExpect(is_string($postsAfterPublish) && str_contains($postsAfterPublish, 'Nur Seite'),
        'Der veröffentlichte neue Typ erscheint nicht in der Beitragsübersicht.');
    $content->exec('ALTER TABLE content_versions RENAME TO test_unavailable_versions');
    try {
        [$body, $headers] = $conditional('http://127.0.0.1:' . $port . '/api.php?slug=nur-seite', '"other"');
        typeExpect(str_contains($headers[0] ?? '', '503'),
            'Eine fehlgeschlagene Hauptabfrage wurde nicht als Fehler gemeldet.');
    } finally {
        $content->exec('ALTER TABLE test_unavailable_versions RENAME TO content_versions');
    }
    $metricLines = file($metricsLog, FILE_IGNORE_NEW_LINES);
    typeExpect(is_array($metricLines), 'API-Metrikprotokoll fehlt.');
    $records = array_values(array_filter($metricLines, static fn(string $line): bool => str_contains($line, 'CMS_API_METRIC ')));
    typeExpect(count($records) >= 13, 'API-Anfragen wurden nicht vollständig protokolliert.');
    $failedQueryMeasured = false;
    $methodWithoutQuery = false;
    foreach ($records as $record) {
        typeExpect(!str_contains($record, 'ereignis-spaet') && !str_contains($record, 'geheimer-entwurf')
            && !str_contains($record, 'If-None-Match'), 'API-Metriken enthalten Anfrage- oder Inhaltsdaten.');
        $marker = strpos($record, 'CMS_API_METRIC ');
        $event = json_decode(substr($record, $marker + strlen('CMS_API_METRIC ')), true, 8, JSON_THROW_ON_ERROR);
        typeExpect($event['version'] === 2 && array_key_exists('published_query_ms', $event),
            'Die Zeitmessung der Hauptabfrage fehlt im Metrikeintrag.');
        $failedQueryMeasured = $failedQueryMeasured || ($event['status'] === 503 && $event['published_query_ms'] !== null);
        $methodWithoutQuery = $methodWithoutQuery || ($event['status'] === 405 && $event['published_query_ms'] === null);
    }
    typeExpect($failedQueryMeasured && $methodWithoutQuery,
        'Fehlgeschlagene oder nicht ausgeführte Abfragen wurden falsch gemessen.');
    file_put_contents($metricsLog, 'CMS_API_METRIC {"version":1,"at":"2026-01-01T00:00:00Z",'
        . '"status":200,"duration_ms":1000}' . "\n", FILE_APPEND);
    $report = $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
        . DIRECTORY_SEPARATOR . 'report-api-metrics.php';
    [$reportCode, $reportOutput] = typeCommand([PHP_BINARY, $report, $metricsLog]);
    $metrics = json_decode($reportOutput, true, 8, JSON_THROW_ON_ERROR);
    typeExpect($reportCode === 0 && $metrics['status'] === 'ok' && $metrics['requests'] === count($records) + 1
        && $metrics['not_modified'] >= 5 && $metrics['client_errors'] >= 2 && $metrics['server_errors'] >= 1
        && $metrics['requests_at_least_1000_ms'] >= 1 && $metrics['mean_duration_ms'] > 0
        && $metrics['measured_published_queries'] > 0 && $metrics['mean_published_query_ms'] !== null,
        'API-Metrikbericht enthält falsche Aggregationen.');
    $badLog = $root . DIRECTORY_SEPARATOR . 'invalid-metrics.log';
    file_put_contents($badLog, "CMS_API_METRIC {invalid}\n");
    [$reportCode] = typeCommand([PHP_BINARY, $report, $badLog]);
    typeExpect($reportCode !== 0, 'Ein ungültiger Metrikeintrag wurde ignoriert.');
    file_put_contents($badLog, "Kein API-Metrikeintrag\n");
    [$reportCode, $reportOutput] = typeCommand([PHP_BINARY, $report, $badLog]);
    $emptyMetrics = json_decode($reportOutput, true, 8, JSON_THROW_ON_ERROR);
    typeExpect($reportCode === 0 && $emptyMetrics['status'] === 'no_data'
        && $emptyMetrics['requests'] === 0 && $emptyMetrics['mean_duration_ms'] === null,
        'Ein leeres Metrikprotokoll wurde nicht ausdrücklich gemeldet.');
    $synthetic = '';
    foreach ([[200, 2000], [304, 0], [404, 1], [503, 3]] as [$status, $duration]) {
        $synthetic .= 'CMS_API_METRIC ' . json_encode([
            'version' => 1, 'at' => '2026-01-01T00:00:00Z', 'status' => $status, 'duration_ms' => $duration,
        ], JSON_THROW_ON_ERROR) . "\n";
    }
    file_put_contents($badLog, $synthetic);
    [$reportCode, $reportOutput] = typeCommand([PHP_BINARY, $report, $badLog]);
    $fixedMetrics = json_decode($reportOutput, true, 8, JSON_THROW_ON_ERROR);
    typeExpect($reportCode === 0 && $fixedMetrics['requests'] === 4 && $fixedMetrics['not_modified'] === 1
        && $fixedMetrics['not_modified_percent'] === 25 && $fixedMetrics['client_errors'] === 1
        && $fixedMetrics['server_errors'] === 1 && $fixedMetrics['server_error_percent'] === 25
        && $fixedMetrics['mean_duration_ms'] === 501 && $fixedMetrics['requests_at_least_1000_ms'] === 1
        && $fixedMetrics['measured_published_queries'] === 0 && $fixedMetrics['mean_published_query_ms'] === null,
        'API-Metrikbericht berechnet Kennzahlen oder Schwellen falsch.');
    foreach ([25, 99.999, 100, null] as $duration) {
        $synthetic .= 'CMS_API_METRIC ' . json_encode([
            'version' => 2, 'at' => '2026-01-01T00:00:00Z', 'status' => 200,
            'duration_ms' => 101, 'published_query_ms' => $duration,
        ], JSON_THROW_ON_ERROR) . "\n";
    }
    file_put_contents($badLog, $synthetic);
    [$reportCode, $reportOutput] = typeCommand([PHP_BINARY, $report, $badLog]);
    $mixedMetrics = json_decode($reportOutput, true, 8, JSON_THROW_ON_ERROR);
    typeExpect($reportCode === 0 && $mixedMetrics['requests'] === 8
        && $mixedMetrics['measured_published_queries'] === 3 && $mixedMetrics['mean_published_query_ms'] === 75
        && $mixedMetrics['published_queries_at_least_100_ms'] === 1,
        'Alte und neue Metrikeinträge oder die 100-ms-Schwelle wurden falsch ausgewertet.');
    file_put_contents($badLog, 'CMS_API_METRIC {"version":2,"at":"2026-01-01T00:00:00Z",'
        . '"status":200,"duration_ms":100,"published_query_ms":-1}' . "\n");
    [$reportCode] = typeCommand([PHP_BINARY, $report, $badLog]);
    typeExpect($reportCode !== 0, 'Eine ungültige Abfragedauer wurde akzeptiert.');
    $logA = $root . DIRECTORY_SEPARATOR . 'metrics-a.log';
    $logB = $root . DIRECTORY_SEPARATOR . 'metrics-b.log';
    $metricLine = static function (string $at, int $status, int $duration, ?int $query): string {
        return 'CMS_API_METRIC ' . json_encode([
            'version' => 2, 'at' => $at, 'status' => $status,
            'duration_ms' => $duration, 'published_query_ms' => $query,
        ], JSON_THROW_ON_ERROR) . "\n";
    };
    file_put_contents($logA, $metricLine('2025-12-31T23:59:59Z', 200, 5, null)
        . $metricLine('2026-01-01T00:00:00Z', 304, 100, null)
        . $metricLine('2026-01-01T00:30:00Z', 503, 200, 5)
        . $metricLine('2026-01-01T01:00:00Z', 200, 999, null));
    file_put_contents($logB, $metricLine('2026-01-01T00:45:00Z', 400, 50, null)
        . $metricLine('2026-01-01T00:30:00Z', 200, 1000, 100));
    [$reportCode, $reportOutput] = typeCommand([PHP_BINARY, $report, '--since=2026-01-01T00:00:00Z',
        '--until=2026-01-01T01:00:00Z', $logA, $logB]);
    $windowMetrics = json_decode($reportOutput, true, 8, JSON_THROW_ON_ERROR);
    typeExpect($reportCode === 0 && $windowMetrics['requests'] === 4 && $windowMetrics['not_modified'] === 1
        && $windowMetrics['client_errors'] === 1 && $windowMetrics['server_errors'] === 1
        && $windowMetrics['mean_duration_ms'] === 337.5 && $windowMetrics['requests_at_least_1000_ms'] === 1
        && $windowMetrics['measured_published_queries'] === 2
        && $windowMetrics['mean_published_query_ms'] === 52.5
        && $windowMetrics['published_queries_at_least_100_ms'] === 1,
        'Dateiübergreifende Metriken oder Zeitfenstergrenzen wurden falsch ausgewertet.');
    [$reportCode, $reportOutput] = typeCommand([PHP_BINARY, $report, '--since=2027-01-01T00:00:00Z', $logA, $logB]);
    $emptyWindow = json_decode($reportOutput, true, 8, JSON_THROW_ON_ERROR);
    typeExpect($reportCode === 0 && $emptyWindow['status'] === 'no_data', 'Ein leeres Zeitfenster wurde nicht gemeldet.');
    foreach ([
        ['--since=2026-02-29T00:00:00Z', $logA],
        ['--since=2026-01-01T01:00:00Z', '--until=2026-01-01T01:00:00Z', $logA],
        ['--since=2026-01-01T00:00:00Z', '--since=2026-01-02T00:00:00Z', $logA],
        [$logA, $logA],
        [$logA, $root . DIRECTORY_SEPARATOR . 'missing-metrics.log'],
    ] as $invalidArguments) {
        [$reportCode] = typeCommand([PHP_BINARY, $report, ...$invalidArguments]);
        typeExpect($reportCode !== 0, 'Ungültiges Zeitfenster oder doppeltes beziehungsweise fehlendes Protokoll akzeptiert.');
    }
    $hardLink = $root . DIRECTORY_SEPARATOR . 'metrics-hardlink.log';
    if (@link($logA, $hardLink)) {
        $stat = stat($logA);
        if ($stat !== false && $stat['ino'] !== 0) {
            [$reportCode] = typeCommand([PHP_BINARY, $report, $logA, $hardLink]);
            typeExpect($reportCode !== 0, 'Derselbe Protokollinhalt wurde über einen Hardlink doppelt gezählt.');
        }
    }
    file_put_contents($logB, "CMS_API_METRIC {invalid}\n", FILE_APPEND);
    [$reportCode] = typeCommand([PHP_BINARY, $report, '--since=2027-01-01T00:00:00Z', $logA, $logB]);
    typeExpect($reportCode !== 0, 'Ein ungültiger Eintrag außerhalb des Zeitfensters wurde verschwiegen.');
    $disabledLog = $root . DIRECTORY_SEPARATOR . 'disabled-metrics.log';
    $disabledEnv = getenv();
    $disabledEnv['CMS_API_METRICS'] = '0';
    $inline = '$_SERVER["REQUEST_METHOD"]="GET"; $_GET=["unknown"=>"value"]; require $argv[1];';
    [$disabledCode, $disabledOutput] = typeCommand([PHP_BINARY, '-d', 'log_errors=1',
        '-d', 'error_log=' . $disabledLog, '-r', $inline, $project . DIRECTORY_SEPARATOR . 'public'
        . DIRECTORY_SEPARATOR . 'api.php'], $disabledEnv);
    typeExpect($disabledCode === 0 && str_contains($disabledOutput, 'invalid_request')
        && (!file_exists($disabledLog) || !str_contains((string) file_get_contents($disabledLog), 'CMS_API_METRIC ')),
        'Bei deaktivierten Metriken wurde ein Metrikeintrag geschrieben.');
    $disabledEnv['CMS_API_METRICS'] = 'yes';
    [$invalidCode, $invalidOutput, $invalidError] = typeCommand([PHP_BINARY, '-d', 'log_errors=1',
        '-d', 'error_log=' . $disabledLog, '-r', $inline . ' fwrite(STDERR, (string) http_response_code());',
        $project . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api.php'], $disabledEnv);
    typeExpect($invalidCode === 0 && str_contains($invalidOutput, 'service_unavailable') && $invalidError === '503',
        'Ungültige Metrikkonfiguration wurde nicht geschlossen abgelehnt.');
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'kurztext', 'text', 'Kurzer Text',
        false, false, 'optional', ['min_length' => 2, 'max_length' => 4]);
    typeExpect(splitNormalizeContentFieldValue('text', '', ['min_length' => 2]) === null,
        'Ein leeres optionales Textfeld wurde durch die Mindestlänge blockiert.');
    try {
        splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'zahl', 'number', 'Zahl',
            false, false, 'optional', ['max_length' => 4]);
        throw new RuntimeException('Textlängenregeln wurden für ein Zahlenfeld akzeptiert.');
    } catch (InvalidArgumentException $expected) {
        typeExpect(str_contains($expected->getMessage(), 'nicht unterstützte'), 'Ein ungültiger Regeltyp wurde falsch gemeldet.');
    }
    foreach (['x', 'abcde'] as $invalidText) {
        try {
            splitCreateDraft('Ungültiger Text', 'ungueltiger-text', '', 'Text', $userId, 'service', ['kurztext' => $invalidText]);
            throw new RuntimeException('Ein Text außerhalb der Zeichengrenzen wurde akzeptiert.');
        } catch (InvalidArgumentException $expected) {
            typeExpect(str_contains($expected->getMessage(), 'Zeichenlänge'), 'Die ungültige Textlänge wurde falsch gemeldet.');
        }
    }
    $bounded = splitCreateDraft('Text mit Regeln', 'text-mit-regeln', '', 'Text', $userId, 'service', ['kurztext' => 'äöü']);
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'kurztext', 'text', 'Kurzer Text',
        false, false, 'optional', ['min_length' => 2, 'max_length' => 2]);
    foreach ([null, gmdate('Y-m-d\TH:i:s\Z', time() + 3600)] as $when) {
        try {
            splitPublishDraft($bounded, $userId, 1, $when);
            throw new RuntimeException('Eine Fassung mit ungültiger Textlänge wurde veröffentlicht oder geplant.');
        } catch (InvalidArgumentException $expected) {
            typeExpect(str_contains($expected->getMessage(), 'Kurzer Text')
                && str_contains($expected->getMessage(), 'Zeichenlänge'), 'Die Feldvalidierung meldet den falschen Fehler.');
        }
    }
    typeExpect(splitPublishedPages('text-mit-regeln') === [],
        'Eine wegen der Feldvalidierung abgelehnte Fassung wurde öffentlich.');
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'kurztext', 'text', 'Umbenannter Text',
        false, false, 'optional');
    $definition = splitContentFieldDefinitions($content, 'types-test', 'service')[0];
    typeExpect(splitFieldRules($definition['value_type'], $definition['validation_rules_json'])
        === ['min_length' => 2, 'max_length' => 2], 'Beim Umbenennen wurden die Validierungsregeln entfernt.');
    splitUpdateDraft($bounded, 1, 'Text mit Regeln', 'text-mit-regeln', '', 'Text', $userId, ['kurztext' => 'äö']);
    $content->exec("UPDATE content_field_definitions SET validation_rules_json = '{\"unknown\":1}' "
        . "WHERE site_id = 'types-test' AND role_key = 'service' AND field_key = 'kurztext'");
    try {
        splitPublishDraft($bounded, $userId, 2);
        throw new RuntimeException('Eine unbekannte gespeicherte Regel wurde ignoriert.');
    } catch (SplitRuntimeException $expected) {
        typeExpect(str_contains($expected->getMessage(), 'Feldvalidierungen'), 'Ein ungültiges Regelwerk wurde falsch gemeldet.');
    }
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'kurztext', 'text', 'Umbenannter Text',
        false, false, 'optional', ['min_length' => 2, 'max_length' => 2]);
    splitPublishDraft($bounded, $userId, 2);
    typeExpect(count(splitPublishedPages('text-mit-regeln')) === 1,
        'Eine Fassung mit gültiger Zeichenanzahl konnte nicht veröffentlicht werden.');
    try {
        splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'kurztext', 'text', 'Umbenannter Text',
            false, false, 'optional', ['min_length' => 3, 'max_length' => 2]);
        throw new RuntimeException('Widersprüchliche Längenregeln wurden akzeptiert.');
    } catch (InvalidArgumentException $expected) {
        typeExpect(str_contains($expected->getMessage(), 'minimale'), 'Der Fehler für widersprüchliche Regeln fehlt.');
    }
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'kurztext', 'text', 'Umbenannter Text',
        false, false, 'optional', []);
    $definition = splitContentFieldDefinitions($content, 'types-test', 'service')[0];
    typeExpect(splitFieldRules($definition['value_type'], $definition['validation_rules_json']) === [],
        'Die explizite Entfernung von Validierungsregeln schlug fehl.');
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'termin', 'date', 'Termin',
        false, false, 'optional', ['min_date' => '2024-02-29', 'max_date' => '2024-03-02']);
    typeExpect(splitNormalizeContentFieldValue('date', '', ['min_date' => '2024-02-29']) === null,
        'Ein leeres optionales Datumsfeld wurde blockiert.');
    foreach (['2024-02-29', '2024-03-02'] as $date) {
        typeExpect(splitNormalizeContentFieldValue('date', $date,
            ['min_date' => '2024-02-29', 'max_date' => '2024-03-02']) === $date,
            'Eine gültige Datumsgrenze wurde ausgeschlossen.');
    }
    foreach (['2024-02-28', '2024-03-03', '2023-02-29'] as $date) {
        try {
            splitCreateDraft('Ungültiges Datum', 'ungueltiges-datum', '', 'Text', $userId, 'service', ['termin' => $date]);
            throw new RuntimeException('Ein ungültiges oder außerhalb liegendes Datum wurde akzeptiert.');
        } catch (InvalidArgumentException $expected) {
            typeExpect(str_contains($expected->getMessage(), 'Datumsfeld'), 'Das ungültige Datum wurde falsch gemeldet.');
        }
    }
    foreach ([
        ['min_date' => '2023-02-29'],
        ['min_date' => '2024-03-03', 'max_date' => '2024-03-02'],
        ['min_length' => 1],
    ] as $invalidRules) {
        try {
            splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'termin', 'date', 'Termin',
                false, false, 'optional', $invalidRules);
            throw new RuntimeException('Eine ungültige Datumsregel wurde akzeptiert.');
        } catch (InvalidArgumentException $expected) {
            typeExpect($expected->getMessage() !== '', 'Die ungültige Datumsregel wurde nicht gemeldet.');
        }
    }
    $dated = splitCreateDraft('Datum mit Regeln', 'datum-mit-regeln', '', 'Text', $userId, 'service',
        ['termin' => '2024-03-01']);
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'termin', 'date', 'Termin',
        false, false, 'optional', ['min_date' => '2024-03-02']);
    foreach ([null, gmdate('Y-m-d\TH:i:s\Z', time() + 3600)] as $when) {
        try {
            splitPublishDraft($dated, $userId, 1, $when);
            throw new RuntimeException('Eine Fassung mit ungültigem Datum wurde veröffentlicht oder geplant.');
        } catch (InvalidArgumentException $expected) {
            typeExpect(str_contains($expected->getMessage(), 'Termin')
                && str_contains($expected->getMessage(), 'Zeitraums'), 'Die Datumsregel meldet den falschen Fehler.');
        }
    }
    splitUpdateDraft($dated, 1, 'Datum mit Regeln', 'datum-mit-regeln', '', 'Text', $userId,
        ['termin' => '2024-03-02']);
    splitPublishDraft($dated, $userId, 2);
    typeExpect(count(splitPublishedPages('datum-mit-regeln')) === 1,
        'Eine Fassung mit gültigem Datum konnte nicht veröffentlicht werden.');
    $scheduledId = splitCreateDraft('Geplantes Datum', 'geplantes-datum', '', 'Text', $userId, 'service',
        ['termin' => '2024-03-02', 'kurztext' => 'abcd']);
    $scheduledAt = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
    splitPublishDraft($scheduledId, $userId, 1, $scheduledAt);
    foreach ([
        ['termin', 'date', ['min_date' => '2024-03-03']],
        ['kurztext', 'text', ['max_length' => 3]],
    ] as [$fieldKey, $valueType, $rules]) {
        try {
            splitUpsertContentFieldDefinition($content, 'types-test', 'service', $fieldKey, $valueType, 'Regelprobe',
                false, false, 'optional', $rules);
            throw new RuntimeException('Eine geplante Veröffentlichung wurde durch eine neue Regel ungültig.');
        } catch (InvalidArgumentException $expected) {
            typeExpect(str_contains($expected->getMessage(), 'geplanten Veröffentlichung'),
                'Der Konflikt mit einer geplanten Veröffentlichung wurde nicht gemeldet.');
        }
    }
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'termin', 'date', 'Termin',
        false, false, 'optional', ['min_date' => '2024-03-01']);
    $scheduledVersion = $content->prepare('SELECT version_id FROM content_publications WHERE content_id = ?');
    $scheduledVersion->execute([$scheduledId]);
    $scheduledVersionId = $scheduledVersion->fetchColumn();
    $scheduledVersion->closeCursor();
    splitCancelScheduledPublication($scheduledId, $scheduledVersionId, $scheduledAt, $userId);
    splitUpsertContentFieldDefinition($content, 'types-test', 'service', 'termin', 'date', 'Termin',
        false, false, 'optional', ['min_date' => '2024-03-03']);
    fwrite(STDOUT, "Inhaltstyp- und Übersichtstests bestanden.\n");
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}

function typeExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function typeCommand(array $arguments, ?array $environment = null): array
{
    $process = proc_open($arguments, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, null, $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Testkommando konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}
