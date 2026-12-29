<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-page-tabs-' . bin2hex(random_bytes(8));
$state = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
$config = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
$workshopConfig = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'config';
$legacy = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
    . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'site';
$sessions = $root . DIRECTORY_SEPARATOR . 'sessions';
foreach ([$state, $config, $workshopConfig, $legacy, $sessions] as $directory) {
    if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Testverzeichnis konnte nicht angelegt werden.');
    }
}
$previousRoot = getenv('CMS_INSTANCE_ROOT');
$previousPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
$server = null;
try {
    file_put_contents($config . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'tabs-test', 'site_key' => 'tabs-test',
        'site_name' => 'Tabs Test', 'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    file_put_contents($legacy . DIRECTORY_SEPARATOR . 'website-elements.json', json_encode([
        'navigation' => ['primary' => [['target' => 'route:topics', 'label' => 'Alte Navigation']]],
    ], JSON_THROW_ON_ERROR));
    $workshopTasks = [];
    for ($i = 1; $i <= 27; $i++) {
        $workshopTasks[] = [
            'id' => sprintf('aufgabe-%02d', $i), 'title' => sprintf('Probe %02d', $i),
            'location' => 'Ort', 'group' => $i <= 26 ? 'Tour A' : 'Tour B', 'kind' => 'Denkmal',
            'source' => 'https://example.test/quelle', 'note' => 'Rechte prüfen',
        ];
    }
    file_put_contents($workshopConfig . DIRECTORY_SEPARATOR . 'workshop-tasks.json', json_encode([
        'schema' => 1, 'page_slug' => 'werkstatt', 'title' => 'Werkstatt Test',
        'intro' => 'Hinweise prüfen', 'tasks' => $workshopTasks,
    ], JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT=' . $root);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . bin2hex(random_bytes(24)));
    foreach ([
        ['initialize-split-databases.php', $root],
        ['initialize-site.php'],
        ['bootstrap-admin.php', 'tabs-admin', 'Tabs Admin'],
    ] as $arguments) {
        $script = array_shift($arguments);
        $process = proc_open([PHP_BINARY, $project . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR
            . 'bin' . DIRECTORY_SEPARATOR . $script, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Testinitialisierung konnte nicht gestartet werden.');
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        check(proc_close($process) === 0, 'Testinitialisierung fehlgeschlagen: ' . $output);
    }
    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $user = $db->query("SELECT user_id, password_hash FROM cms_users WHERE login_name = 'tabs-admin'")
        ->fetch(PDO::FETCH_ASSOC);
    check(is_array($user), 'Testkonto fehlt.');
    $db = null;
    $token = bin2hex(random_bytes(32));
    session_save_path($sessions);
    ini_set('session.use_strict_mode', '0');
    session_id('backendtabstest');
    session_start();
    $_SESSION = [
        'split_admin_user_id' => $user['user_id'],
        'split_password_version' => hash('sha256', $user['password_hash']),
        'split_last_activity' => time(), 'csrf' => $token,
    ];
    session_write_close();
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    check(is_resource($socket), 'Testport konnte nicht reserviert werden.');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $sessions, '-S', '127.0.0.1:' . $port,
        '-t', $project . DIRECTORY_SEPARATOR . 'public'],
        [0 => ['pipe', 'r'], 1 => ['file', $root . DIRECTORY_SEPARATOR . 'server.log', 'a'],
            2 => ['file', $root . DIRECTORY_SEPARATOR . 'server.log', 'a']], $pipes);
    check(is_resource($server), 'Testserver konnte nicht gestartet werden.');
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
    check($ready, 'Testserver ist nicht erreichbar.');
    $base = 'http://127.0.0.1:' . $port . '/';

    [$body, $headers] = request($base . 'admin-contact.php');
    check(str_contains($headers[0], '200'), 'Kontakt-Eingang nicht erreichbar.');
    $xpath = html($body);
    checkNodes($xpath, '//*[@id="kontakt-nachrichten" and @data-cms-tab-active]', 1, 'Nachrichten als Standard');
    checkNodes($xpath, '//*[@id="kontakt-einstellungen" and not(@hidden)]//form[@action="admin-contact.php"]',
        1, 'Kontakteinstellungen ohne JavaScript');
    checkNodes($xpath, '//*[@id="kontakt-nachrichten" and not(@hidden)]', 1, 'Nachrichten ohne JavaScript');
    [$body, $headers] = request($base . 'admin-contact.php', [
        'csrf' => $token, 'action' => 'settings', 'expected' => 'bad', 'enabled' => '1',
    ]);
    check(str_contains($headers[0], '400'), 'Ungültige Kontakteinstellung nicht zurückgewiesen.');
    checkNodes(html($body), '//*[@id="kontakt-einstellungen" and @data-cms-tab-active]', 1, 'Fehlerregister Kontakt');
    [$body, $headers] = request($base . 'admin-contact.php', [
        'csrf' => $token, 'action' => 'delete', 'message_id' => 'missing',
    ]);
    check(str_contains($headers[0], '400'), 'Unbestätigte Kontaktlöschung nicht zurückgewiesen.');
    checkNodes(html($body), '//*[@id="kontakt-nachrichten" and @data-cms-tab-active]', 1, 'Fehlerregister Nachrichten');
    [, $headers] = request($base . 'admin-contact.php', [
        'csrf' => $token, 'action' => 'settings', 'expected' => '0', 'enabled' => '1',
    ]);
    check(in_array('Location: admin-contact.php#kontakt-einstellungen', $headers, true), 'Kontakt-Rücksprung fehlt.');

    [$body, $headers] = request($base . 'admin-link-audit.php', ['csrf' => $token]);
    check(str_contains($headers[0], '200'), 'Linkprüfung fehlgeschlagen.');
    $xpath = html($body);
    checkNodes($xpath, '//*[@id="linkpruefung-ergebnis" and @data-cms-tab-active]', 1, 'Ergebnisregister');
    checkNodes($xpath, '//*[@id="linkpruefung-start"]//form[@action="admin-link-audit.php"]', 1, 'Erneute Prüfung');

    $content = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $insertItem = $content->prepare(
        'INSERT INTO content_items (site_id, content_id, created_at, deleted_at) VALUES (?, ?, ?, ?)'
    );
    $draftId = str_repeat('a', 32);
    $deletedId = str_repeat('b', 32);
    $otherSiteId = str_repeat('c', 32);
    $insertItem->execute(['tabs-test', $draftId, '2026-01-01T00:00:00Z', null]);
    $insertItem->execute(['tabs-test', $deletedId, '2026-01-01T00:00:00Z', '2026-02-01T00:00:00Z']);
    $insertItem->execute(['another-site', $otherSiteId, '2026-01-01T00:00:00Z', null]);
    $insertItem = null;
    $content = null;
    $elementsFile = $config . DIRECTORY_SEPARATOR . 'website-elements.json';
    $elements = [
        'schema_version' => 1, 'site_id' => 'tabs-test', 'enabled' => false,
        'navigation' => [
            ['label' => 'Entwurf', 'target' => 'content:' . $draftId],
            ['label' => 'Gelöscht', 'target' => 'content:' . $deletedId],
            ['label' => 'Fehlt', 'target' => 'content:' . $otherSiteId],
        ],
        'footer_links' => [], 'footer_note' => '', 'home_enabled' => false,
        'home_heading' => '', 'home_cards' => [], 'archive_heading' => '', 'archive_cards' => [],
    ];
    $elementsBytes = json_encode($elements, JSON_THROW_ON_ERROR);
    file_put_contents($elementsFile, $elementsBytes);
    [$body, $headers] = request($base . 'admin-website.php');
    check(str_contains($headers[0], '200'), 'Website-Bausteine nicht erreichbar.');
    check(str_contains($body, 'Inhalt derzeit nicht öffentlich verfügbar: content:' . $draftId)
        && str_contains($body, 'Inhalt gelöscht: content:' . $deletedId)
        && str_contains($body, 'Inhalt nicht gefunden: content:' . $otherSiteId)
        && file_get_contents($elementsFile) === $elementsBytes,
        'Nicht öffentliche Inhaltsziele wurden falsch eingeordnet oder verändert.');
    $xpath = html($body);
    checkNodes($xpath, '//*[@id="website-bearbeiten"]//*[@data-cms-tabs="Website-Bausteine"]', 1, 'Verschachtelte Formularregister');
    checkNodes($xpath, '//*[@id="website-bearbeiten"]//form[@data-website-form and input[@name="action" and @value="save"]]',
        1, 'Bearbeitungsfunktionen am Speicherformular');
    checkNodes($xpath, '//*[@id="website-bearbeiten"]//*[@data-website-row]', 100, 'Alle Einträge ohne JavaScript verfügbar');
    checkNodes($xpath, '//*[@id="website-bearbeiten"]//*[@data-cms-paginate and @data-cms-page-size="5"]',
        4, 'Kompakte Eintragsseiten');
    checkNodes($xpath, '//*[@data-cms-tabs="Startseitenkarten"]/*[@data-cms-tab]', 2, 'Startseitenkarten in Registern');
    checkNodes($xpath, '//*[@id="website-altangaben"]//form[input[@name="action" and @value="prepare-legacy"]]',
        1, 'Vorbelegung im Hinweisregister');
    checkNodes($xpath, '//*[@id="website-altangaben"]//pre', 1, 'Alte Website-Angaben');

    [$body, $headers] = request($base . 'admin-plugins.php');
    check(str_contains($headers[0], '200'), 'Plugins nicht erreichbar.');
    $xpath = html($body);
    checkNodes($xpath, '//*[@id="plugins-verfuegbar" and @data-cms-tab-active]', 1, 'Verfügbare Plugins als Standard');
    $forms = $xpath->query('//*[@id="plugins-verfuegbar"]//form');
    check($forms !== false && $forms->length > 0, 'Kein Plugin für den Installationstest verfügbar.');
    $fields = [];
    foreach ($xpath->query('.//input', $forms->item(0)) as $input) {
        $fields[$input->getAttribute('name')] = $input->getAttribute('value');
    }
    [, $headers] = request($base . 'admin-plugins.php', $fields);
    check(in_array('Location: admin-plugins.php?saved=1#plugins-installiert', $headers, true), 'Plugin-Rücksprung fehlt.');
    [$body, $headers] = request($base . 'admin-plugins.php', $fields);
    check(str_contains($headers[0], '400'), 'Veraltete Plugin-Aktion nicht zurückgewiesen.');
    checkNodes(html($body), '//*[@id="plugins-verfuegbar" and @data-cms-tab-active]', 1, 'Fehlerregister Plugins');
    [$body] = request($base . 'admin-plugins.php');
    $xpath = html($body);
    checkNodes($xpath, '(//*[@id="plugins-installiert" and @data-cms-tab-active]//input[@name="plugin_id" and @value="'
        . $fields['plugin_id'] . '"])[1]', 1, 'Installiertes Plugin im richtigen Register');
    checkNodes($xpath, '//*[@id="plugins-verfuegbar"]//input[@name="plugin_id" and @value="'
        . $fields['plugin_id'] . '"]', 0, 'Installiertes Plugin nicht als verfügbar');

    [$body] = request($base . 'admin-tasks.php?status=in_progress');
    checkNodes(html($body), '//nav[@aria-label="Aufgabenstatus"]/a[@aria-current="page" and @href="?status=in_progress"]',
        1, 'Aktiver Aufgabenstatus');
    check(str_contains($body, 'Derzeit sind keine Aufgaben in Bearbeitung.'), 'Leerzustand für Aufgaben fehlt.');
    $content = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $insertVersion = $content->prepare(
        'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, title, slug, '
        . 'language, body_format, body_json, lifecycle, schema_version, created_at) '
        . 'VALUES (?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
    );
    $insertVersion->execute(['tabs-test', str_repeat('d', 32), $draftId, 'page', 'page', 'Aufgabe <Test>',
        'aufgabe-test', 'de', 'text', '{}', 'draft', '2026-01-01T00:00:00Z']);
    $insertVersion->execute(['tabs-test', str_repeat('e', 32), $deletedId, 'page', 'page', 'Gelöschter Inhalt',
        'geloeschter-inhalt', 'de', 'text', '{}', 'draft', '2026-01-01T00:00:00Z']);
    $insertTask = $content->prepare(
        'INSERT INTO editorial_tasks (site_id, task_id, content_id, field_key, task_type, status, created_at) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $taskId = str_repeat('f', 32);
    $insertTask->execute(['tabs-test', $taskId, $draftId, 'feld<test>', 'complete_field', 'pending', '2026-01-01T00:00:00Z']);
    $insertTask->execute(['tabs-test', str_repeat('1', 32), $deletedId, 'titel', 'complete_field', 'pending', '2026-01-02T00:00:00Z']);
    $insertVersion = null;
    $insertTask = null;
    $content = null;
    [$body, $headers] = request($base . 'admin-tasks.php');
    check(str_contains($headers[0], '200') && str_contains($body, 'Aufgabe &lt;Test&gt;')
        && str_contains($body, 'feld&lt;test&gt;') && !str_contains($body, 'complete_field'),
        'Aufgaben werden nicht verständlich und sicher dargestellt.');
    $xpath = html($body);
    checkNodes($xpath, '//ul[@class="tasks-list" and @data-cms-page-size="10"]/li', 2, 'Kompakte Aufgabenliste');
    checkNodes($xpath, '//a[@href="admin.php?bearbeiten=' . $draftId . '"]', 1, 'Bearbeitbarer Inhalt');
    checkNodes($xpath, '//a[@href="admin.php?bearbeiten=' . $deletedId . '"]', 0, 'Gelöschter Inhalt nicht bearbeitbar');
    check(str_contains($body, 'Inhalt gelöscht'), 'Gelöschter Inhalt nicht gekennzeichnet.');
    $taskChange = ['csrf' => $token, 'task_id' => $taskId, 'expected' => 'pending', 'status' => 'in_progress'];
    [, $headers] = request($base . 'admin-tasks.php', $taskChange);
    check(in_array('Location: admin-tasks.php?status=in_progress', $headers, true), 'Aufgabenstatus nicht geändert.');
    [$body] = request($base . 'admin-tasks.php?status=in_progress');
    check(str_contains($body, $taskId) && str_contains($body, 'Wieder öffnen'), 'Geänderte Aufgabe nicht angezeigt.');
    [, $headers] = request($base . 'admin-tasks.php', $taskChange);
    check(str_contains($headers[0], '400'), 'Veraltete Aufgabenänderung nicht zurückgewiesen.');

    $workshopUrl = $base . 'admin-workshop.php';
    [$body, $headers] = request($workshopUrl . '?q=Probe&status_filter=open&gruppe=Tour+A&page=2');
    check(str_contains($headers[0], '200') && str_contains($body, '26 von 27 Aufgaben gefunden.')
        && str_contains($body, 'Probe 26') && !str_contains($body, 'Probe 27'),
        'Werkstattfilter oder Seitenauswahl falsch.');
    $xpath = html($body);
    checkNodes($xpath, '//*[@class="workshop-task"]', 1, 'Kompakte zweite Werkstattseite');
    checkNodes($xpath, '//form[@class="workshop-task-form"]//input[@name="task_id" and @value="aufgabe-26"]',
        1, 'Werkstattformular vorhanden');
    check(preg_match('/name="state_revision" value="([a-f0-9]{64})"/', $body, $stateRevision) === 1
        && preg_match('/name="catalog_revision" value="([a-f0-9]{64})"/', $body, $catalogRevision) === 1,
        'Werkstattrevisionen fehlen.');
    $workshopChange = [
        'csrf' => $token, 'action' => 'task', 'task_id' => 'aufgabe-26', 'status' => 'review',
        'content_id' => $draftId, 'state_revision' => $stateRevision[1], 'catalog_revision' => $catalogRevision[1],
    ];
    [, $headers] = request($workshopUrl . '?q=Probe&status_filter=open&gruppe=Tour+A&page=2', $workshopChange);
    check(in_array('Location: admin-workshop.php?q=Probe&status_filter=open&gruppe=Tour+A&page=1&saved=1#werkstatt-aufgaben', $headers, true),
        'Filter oder Rücksprung nach Aufgabenänderung falsch.');
    [$body, $headers] = request($workshopUrl . '?status_filter=review&gruppe=Tour+A');
    check(str_contains($headers[0], '200') && str_contains($body, '1 von 27 Aufgaben gefunden.')
        && str_contains($body, 'Probe 26') && !str_contains($body, 'Probe 25')
        && str_contains($body, 'Zugeordneten Inhalt öffnen'), 'Gespeicherte Werkstattaufgabe falsch gefiltert.');
    [, $headers] = request($workshopUrl, $workshopChange);
    check(str_contains($headers[0], '400'), 'Veraltete Werkstattänderung wurde akzeptiert.');
    [, $headers] = request($workshopUrl . '?status_filter=unknown');
    check(str_contains($headers[0], '400'), 'Ungültiger Werkstattfilter wurde akzeptiert.');
    [, $headers] = request($workshopUrl, ['csrf' => $token, 'action' => 'settings', 'expected' => '0', 'enabled' => '1']);
    check(str_contains($headers[0], '303'), 'Werkstatteingang konnte nicht aktiviert werden.');
    $workshopInbox = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'workshop-inbox.sqlite');
    $entryId = str_repeat('2', 32);
    $workshopInbox->prepare(
        'INSERT INTO workshop_entries (site_id, entry_id, task_id, task_json, received_at, name, email, message, source, rights, processed) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
    )->execute(['tabs-test', $entryId, 'aufgabe-26', json_encode(['title' => 'Probe <26>'], JSON_THROW_ON_ERROR),
        '2026-01-01T00:00:00Z', 'Test', '', 'Hinweis <script>', '', 'unknown']);
    $workshopInbox = null;
    [$body, $headers] = request($workshopUrl);
    check(str_contains($headers[0], '200') && str_contains($body, '1 unbearbeitet')
        && str_contains($body, 'Probe &lt;26&gt;') && str_contains($body, 'Hinweis &lt;script&gt;')
        && !str_contains($body, 'Hinweis <script>'), 'Werkstatteingang wird falsch oder unsicher angezeigt.');
    checkNodes(html($body), '//details[@class="workshop-entry"]//input[@name="confirm" and @required]',
        1, 'Löschung der Einsendung erfordert Bestätigung');
    $processEntry = ['csrf' => $token, 'action' => 'processed', 'entry_id' => $entryId, 'expected' => '0', 'processed' => '1'];
    [, $headers] = request($workshopUrl, $processEntry);
    check(str_contains($headers[0], '303'), 'Einsendung konnte nicht bearbeitet werden.');
    [, $headers] = request($workshopUrl, $processEntry);
    check(str_contains($headers[0], '400'), 'Veralteter Einsendungsstatus wurde akzeptiert.');
    [, $headers] = request($workshopUrl, ['csrf' => $token, 'action' => 'delete', 'entry_id' => $entryId]);
    check(str_contains($headers[0], '400'), 'Einsendung ohne Bestätigung gelöscht.');
    [$body] = request($workshopUrl);
    check(str_contains($body, 'Bearbeitet · 2026-01-01T00:00:00Z') && str_contains($body, '0 unbearbeitet'),
        'Bearbeitete Einsendung nicht richtig gekennzeichnet.');

    [$body, $headers] = request($base . 'admin.php');
    check(str_contains($headers[0], '200'), 'Benutzer- und Feldverwaltung nicht erreichbar.');
    $xpath = html($body);
    checkNodes($xpath, '//*[@id="benutzer"]//details[contains(@class,"admin-compact-item")]//form'
        . '[input[@name="action" and @value="set-user-access"] and input[@name="csrf"]]', 1,
        'Benutzerbearbeitung mit CSRF-Schutz');
    checkNodes($xpath, '//*[@id="benutzer"]//form[input[@name="action" and @value="create-user"] and input[@name="csrf"]]',
        1, 'Benutzeranlage mit CSRF-Schutz');
    checkNodes($xpath, '//*[@id="felddefinitionen"]//form[input[@name="action" and @value="save-field-definition"]'
        . ' and input[@name="csrf"]]', 1, 'Felddefinition mit CSRF-Schutz');
    [, $headers] = request($base . 'admin.php', [
        'csrf' => $token, 'action' => 'create-user', 'login_name' => 'test-editor', 'display_name' => 'Test Redaktion',
        'email' => '', 'role_key' => 'editor', 'password' => bin2hex(random_bytes(16)),
    ]);
    check(in_array('Location: admin.php?user=created#benutzer', $headers, true), 'Rücksprung nach Benutzeranlage fehlt.');
    [, $headers] = request($base . 'admin.php', [
        'csrf' => $token, 'action' => 'save-field-definition', 'role_key' => 'post', 'field_key' => 'testfeld',
        'value_type' => 'text', 'label' => 'Testfeld', 'completeness_policy' => 'optional',
    ]);
    check(in_array('Location: admin.php?field=updated#felddefinitionen', $headers, true),
        'Rücksprung nach Felddefinition fehlt.');
    [$body] = request($base . 'admin.php');
    check(str_contains($body, 'Test Redaktion') && str_contains($body, 'post.testfeld'),
        'Angelegter Benutzer oder Felddefinition fehlt in der Übersicht.');

    $rightsEntry = [
        'id' => 1, 'media_id' => 42, 'status' => 'pending',
        'created_at' => '2026-01-01', 'updated_at' => '2026-01-01', 'subject' => 'Probe <Bild>',
        'owner' => 'Test', 'request_type' => '', 'source_url' => '', 'article_slug' => '',
        'confirmation' => '', 'confirmation_date' => '', 'scope' => '', 'notes' => '',
    ];
    $rightsPath = $state . DIRECTORY_SEPARATOR . 'rights-requests.json';
    file_put_contents($rightsPath, json_encode(['schema' => 1, 'next_id' => 2, 'requests' => [$rightsEntry]],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    [$body, $headers] = request($base . 'admin-rights.php');
    check(str_contains($headers[0], '200') && str_contains($body, 'Probe &lt;Bild&gt;')
        && str_contains($body, 'keine Medienfreigabe'), 'Rechteanfragen falsch dargestellt.');
    checkNodes(html($body), '//details[contains(@class,"admin-compact-item")]//form[input[@name="csrf"]'
        . ' and input[@name="revision"] and input[@name="id"]]', 1, 'Rechteformular mit Revision und CSRF');
    $revision = hash('sha256', json_encode($rightsEntry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    [, $headers] = request($base . 'admin-rights.php', [
        'csrf' => $token, 'id' => '1', 'revision' => $revision, 'status' => 'confirmed',
        'confirmation' => '', 'confirmation_date' => '', 'scope' => '', 'notes' => 'Geprüft',
        'linked_content_id' => '', 'linked_media_id' => '',
    ]);
    $savedRights = json_decode((string) file_get_contents($rightsPath), true, 64, JSON_THROW_ON_ERROR);
    check(str_contains($headers[0], '303') && $savedRights['requests'][0]['status'] === 'confirmed',
        'Rechteanfrage konnte nicht gespeichert werden.');
    [, $headers] = request($base . 'admin-rights.php', [
        'csrf' => $token, 'id' => '1', 'revision' => $revision, 'status' => 'denied',
        'confirmation' => '', 'confirmation_date' => '', 'scope' => '', 'notes' => '',
        'linked_content_id' => '', 'linked_media_id' => '',
    ]);
    check(str_contains($headers[0], '400'), 'Veraltete Rechteanfrage wurde akzeptiert.');

    // The production UI can create its own private registry with no historical import.
    $priorRightsBytes = file_get_contents($rightsPath);
    check(unlink($rightsPath), 'Test rights registry could not be removed.');
    try {
        $create = [
            'csrf' => $token, 'action' => 'create', 'subject' => 'New photograph <test>',
            'owner' => 'Example archive', 'request_type' => 'Web use', 'source_url' => 'https://example.test/photo',
            'contact_reference' => 'archive@example.test', 'request_draft' => 'May we publish?',
            'followup_date' => '2024-01-01', 'linked_content_id' => '', 'linked_media_id' => '',
        ];
        [, $headers] = request($base . 'admin-rights.php', array_replace($create, ['csrf' => 'invalid']));
        check(str_contains($headers[0], '403') && !file_exists($rightsPath), 'Creation accepted invalid CSRF.');
        [, $headers] = request($base . 'admin-rights.php', array_replace($create, ['source_url' => 'javascript:alert(1)']));
        check(str_contains($headers[0], '400') && !file_exists($rightsPath), 'Unsafe source URL accepted.');
        [, $headers] = request($base . 'admin-rights.php', array_replace($create, ['followup_date' => '2024-02-31']));
        check(str_contains($headers[0], '400') && !file_exists($rightsPath), 'Invalid followup accepted.');
        [, $headers] = request($base . 'admin-rights.php', $create);
        $created = json_decode((string) file_get_contents($rightsPath), true, 64, JSON_THROW_ON_ERROR);
        check(str_contains($headers[0], '303') && $created['requests'][0]['status'] === 'pending'
            && $created['next_id'] === 2 && $created['requests'][0]['contact_reference'] === 'archive@example.test'
            && $created['requests'][0]['request_sent_date'] === '', 'Private pending request creation failed.');
        [, $headers] = request($base . 'admin-rights.php', array_replace($create, ['subject' => 'Other photograph']));
        $created = json_decode((string) file_get_contents($rightsPath), true, 64, JSON_THROW_ON_ERROR);
        check(str_contains($headers[0], '303') && count($created['requests']) === 2
            && $created['next_id'] === 3, 'Subsequent request did not retain the first one.');
        [$filtered, $headers] = request($base . 'admin-rights.php?q=New%20photograph&due=1');
        check(str_contains($headers[0], '200') && str_contains($filtered, 'New photograph &lt;test&gt;')
            && !str_contains($filtered, 'Other photograph') && str_contains($filtered, 'May we publish?'),
            'Search, followup filtering or escaping failed.');
        $createdEntry = $created['requests'][0];
        $updateRights = [
            'csrf' => $token, 'action' => 'update', 'id' => '1',
            'revision' => hash('sha256', json_encode($createdEntry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'status' => 'confirmed', 'confirmation' => '', 'confirmation_date' => '', 'scope' => '', 'notes' => '',
            'request_draft' => 'May we publish?', 'linked_content_id' => '', 'linked_media_id' => '',
        ];
        [, $headers] = request($base . 'admin-rights.php', $updateRights);
        check(str_contains($headers[0], '400'), 'A productive confirmation without evidence was accepted.');
        [, $headers] = request($base . 'admin-rights.php', array_replace($updateRights, [
            'confirmation' => 'Archive permission 123', 'confirmation_date' => '2024-01-02', 'scope' => 'Web use only',
            'request_sent_date' => '2024-01-01', 'response_date' => '2024-01-02',
        ]));
        $confirmed = json_decode((string) file_get_contents($rightsPath), true, 64, JSON_THROW_ON_ERROR);
        check(str_contains($headers[0], '303') && $confirmed['requests'][0]['status'] === 'confirmed'
            && $confirmed['requests'][0]['scope'] === 'Web use only'
            && $confirmed['requests'][0]['response_date'] === '2024-01-02',
            'Documented response could not be stored.');
        [$filtered] = request($base . 'admin-rights.php?due=1');
        check(!str_contains($filtered, 'New photograph &lt;test&gt;') && str_contains($filtered, 'Other photograph'),
            'Completed request incorrectly appears on the followup queue.');
    } finally {
        file_put_contents($rightsPath, $priorRightsBytes);
    }

    $db = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $insertEvent = $db->prepare('INSERT INTO cms_audit_events '
        . '(event_id, site_id, actor_id, action, object_type, object_id, created_at, details_json) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    for ($i = 0; $i < 52; $i++) {
        $insertEvent->execute([sprintf('%032x', $i + 1), 'tabs-test', $user['user_id'],
            $i === 51 ? 'auditneedleAB' : 'auditneedle_%', 'test', (string) $i,
            '2020-01-01T00:00:00Z', '{}']);
    }
    $insertEvent = null;
    $db = null;
    [$body, $headers] = request($base . 'admin-audit.php?q=' . rawurlencode('auditneedle_%') . '&size=50');
    check(str_contains($headers[0], '200') && str_contains($body, '51 Ereignisse gefunden.')
        && !str_contains($body, 'auditneedleAB') && str_contains($body, 'Seite 1 von 2'),
        'Protokollweite Suche oder Behandlung von Platzhalterzeichen falsch.');
    checkNodes(html($body), '//nav[@aria-label="Protokollseiten"]/a[contains(@href,"page=2")'
        . ' and contains(@href,"q=auditneedle_%25")]', 1, 'Auditsuche bei Seitenwechsel erhalten');
    [$body, $headers] = request($base . 'admin-audit.php?q=' . rawurlencode('auditneedle_%') . '&size=50&page=2');
    check(str_contains($headers[0], '200') && str_contains($body, 'Seite 2 von 2'),
        'Zweite gefilterte Auditseite fehlt.');
    checkNodes(html($body), '//details[contains(@class,"admin-compact-item")]', 1, 'Zweite Auditseite');

    [$body, $headers] = request($base . 'admin-content-update.php');
    check(str_contains($headers[0], '200') && str_contains($body, 'es wird nichts veröffentlicht'),
        'Inhaltspaket-Sicherheitshinweis fehlt.');
    checkNodes(html($body), '//form[input[@name="action" and @value="prepare"] and input[@name="csrf"]'
        . ' and input[@name="package" and @required]]', 1, 'Paketprüfung mit CSRF');
    [, $headers] = request($base . 'admin-content-update.php', [
        'csrf' => $token, 'action' => 'apply', 'confirm' => '1', 'generation' => 'invalid', 'package' => '',
    ]);
    check(str_contains($headers[0], '400'), 'Ungeprüftes Inhaltspaket wurde akzeptiert.');

    $content = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite');
    $legacyDraft = str_repeat('d', 32);
    $content->prepare('INSERT INTO content_working_drafts '
        . '(site_id, draft_id, legacy_namespace, legacy_source_id, content_id, snapshot_json, updated_at, conflict_marker, resolution_status) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            'tabs-test', $legacyDraft, 'classic', 'alt-test', $draftId,
            json_encode(['title' => 'Alt-Test', 'body' => '<script>'], JSON_THROW_ON_ERROR),
            '2026-01-01T00:00:00Z', 'conflict', 'pending-review',
        ]);
    $content = null;
    [$body, $headers] = request($base . 'admin-legacy-drafts.php?entwurf=' . $legacyDraft . '&suche=Alt-Test');
    check(str_contains($headers[0], '200') && str_contains($body, 'Zu prüfen')
        && str_contains($body, '&lt;script&gt;') && str_contains($body, 'nicht möglich'),
        'Altentwurf oder Konflikthinweis falsch dargestellt.');
    checkNodes(html($body), '//details[summary="Gesicherte Daten anzeigen" and not(@open)]/pre',
        1, 'Altentwurf-Snapshot eingeklappt');

    [$body, $headers] = request($base . 'admin-backup.php');
    check(str_contains($headers[0], '200') && str_contains($body, 'Die Aktivierung erfolgt ausschließlich offline')
        && str_contains($body, 'Nicht auf der laufenden Instanz oder dem einzigen Backup ausführen'),
        'Sicherheitshinweis der Sicherungsanleitung fehlt.');
    checkNodes(html($body), '//details[summary="Wiederherstellung prüfen" and not(@open)]', 1,
        'Wiederherstellungsanleitung eingeklappt');
    checkNodes(html($body), '//main//form', 0, 'Sicherungsanleitung ohne Schreibaktion');
    // All six functions retain their original routes and one accessible diagnosis navigation.
    $diagnosisRoutes = ['admin-site-check.php','admin-link-audit.php','admin-inventory.php','admin-performance.php','admin-background-jobs.php','admin-backup.php'];
    foreach ($diagnosisRoutes as $route) {
        [$diagnosisBody, $diagnosisHeaders] = request($base . $route);
        check(str_contains($diagnosisHeaders[0], '200'), 'Diagnoseseite fehlt: ' . $route);
        $diagnosisXPath = html($diagnosisBody);
        checkNodes($diagnosisXPath, '//nav[@aria-label="Website-Diagnose"]/a', 6, 'Sechs Diagnosewege: ' . $route);
        checkNodes($diagnosisXPath, '//nav[@aria-label="Website-Diagnose"]/a[@href="' . $route . '" and @aria-current="page"]', 1, 'Aktives Diagnoseregister: ' . $route);
        checkNodes($diagnosisXPath, '//nav[contains(@class,"cms-sidebar-nav")]//a[span="Website-Diagnose"]', 1, 'Ein Menüeintrag Diagnose');
        checkNodes($diagnosisXPath, '//nav[contains(@class,"cms-sidebar-nav")]//a[@href="admin-link-audit.php" or @href="admin-performance.php" or @href="admin-background-jobs.php" or @href="admin-inventory.php"]', 0, 'Keine doppelten Diagnose-Menüeinträge');
        [, $guestHeaders] = request($base . $route, null, '');
        check(!str_contains($guestHeaders[0], '200'), 'Diagnoseseite ohne Anmeldung zugänglich');
    }
    $roleDb = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite');
    $editor = $roleDb->query("SELECT user_id,password_hash FROM cms_users WHERE login_name='test-editor'")->fetch(PDO::FETCH_ASSOC);
    $roleDb = null;
    check(is_array($editor), 'Editor-Rollenfixture fehlt');
    session_id('backendtabseditor');
    session_start();
    $_SESSION = ['split_admin_user_id'=>$editor['user_id'],'split_password_version'=>hash('sha256',$editor['password_hash']),'split_last_activity'=>time(),'csrf'=>$token];
    session_write_close();
    foreach ($diagnosisRoutes as $route) {
        [, $editorHeaders] = request($base . $route, null, 'backendtabseditor');
        check(str_contains($editorHeaders[0], '403'), 'Editor darf Diagnoseseite öffnen: ' . $route);
    }
    [$editorBody, $editorHeaders] = request($base . 'admin-dashboard.php', null, 'backendtabseditor');
    check(str_contains($editorHeaders[0], '200') && !str_contains($editorBody, 'Website-Diagnose'), 'Diagnose-Menü für Editor sichtbar');
    fwrite(STDOUT, "Backend-Seitenregister-Tests bestanden.\n");
} finally {
    $db = null;
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
    putenv($previousPassword === false ? 'CMS_BOOTSTRAP_PASSWORD' : 'CMS_BOOTSTRAP_PASSWORD=' . $previousPassword);
    if (is_dir($root)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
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

function request(string $url, ?array $post = null, string $session = 'backendtabstest'): array
{
    $options = ['ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        'header' => $session === '' ? '' : "Cookie: PHPSESSID=" . $session . "\r\n"];
    if ($post !== null) {
        $options['method'] = 'POST';
        $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content'] = http_build_query($post);
    }
    $body = file_get_contents($url, false, stream_context_create(['http' => $options]));
    check(is_string($body), 'HTTP-Anfrage fehlgeschlagen.');
    return [$body, $http_response_header ?? []];
}

function html(string $body): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $body);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

function checkNodes(DOMXPath $xpath, string $query, int $count, string $message): void
{
    $nodes = $xpath->query($query);
    check($nodes !== false && $nodes->length === $count, $message);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
