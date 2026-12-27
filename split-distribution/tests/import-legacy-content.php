<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-legacy-import-' . bin2hex(random_bytes(8));
$state = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
$siteConfig = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
$old = $root . DIRECTORY_SEPARATOR . '.OLD' . DIRECTORY_SEPARATOR . 'content'
    . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'native';
mkdir($state, 0700, true);
mkdir($siteConfig, 0700, true);
mkdir($old, 0700, true);
$previousRoot = getenv('CMS_INSTANCE_ROOT');
try {
    verifySchemaUpgrade($projectRoot);
    file_put_contents($siteConfig . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1,
        'site_id' => 'legacy-import-test',
        'site_key' => 'legacy-import-test',
        'site_name' => 'Legacy Import Test',
        'language' => 'de',
    ], JSON_THROW_ON_ERROR));
    runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'initialize-split-databases.php',
        $root,
    ]);
    putenv('CMS_INSTANCE_ROOT=' . $root);
    runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'initialize-site.php',
    ]);
    $backupPath = $old . DIRECTORY_SEPARATOR . 'backup.json';
    file_put_contents($backupPath, json_encode(legacyFixture(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    [$code, $dryRun, $dryError] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-legacy-content.php',
        $root,
        $backupPath,
        '--dry-run',
    ]);
    expect($code === 0, 'Der Inhaltsimport-Dry-Run ist fehlgeschlagen: ' . $dryRun . $dryError);
    $dryResult = json_decode($dryRun, true, 16, JSON_THROW_ON_ERROR);
    expect($dryResult['classic_content'] === 1 && $dryResult['structured_content'] === 2
        && $dryResult['classic_versions'] === 1 && $dryResult['structured_versions'] === 2
        && $dryResult['structured_relations'] === 1 && $dryResult['working_drafts'] === 1
        && $dryResult['redirects'] === 1 && $dryResult['unresolved_media_references'] === 2
        && $dryResult['source_records'] === 17,
        'Der Dry-Run hat falsche Legacy-Datensatzmengen gemeldet: ' . $dryRun);

    $content = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    expect((int) $content->query('SELECT COUNT(*) FROM content_items')->fetchColumn() === 0
        && (int) $content->query('SELECT COUNT(*) FROM legacy_import_records')->fetchColumn() === 0,
        'Der Dry-Run hat Legacy-Daten gespeichert.');

    $badBackup = legacyFixture();
    $badBackup['data']['structured_relations'][0]['target_id'] = 999;
    file_put_contents($backupPath, json_encode($badBackup, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    [$code] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-legacy-content.php',
        $root,
        $backupPath,
        '--dry-run',
    ]);
    expect($code !== 0, 'Eine Beziehung ohne Zielinhalt wurde akzeptiert.');
    file_put_contents($backupPath, json_encode(legacyFixture(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    [$code, $applied, $applyError] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-legacy-content.php',
        $root,
        $backupPath,
        '--apply',
    ]);
    expect($code === 0, 'Der Legacy-Inhaltsimport ist fehlgeschlagen: ' . $applied . $applyError);
    $appliedResult = json_decode($applied, true, 16, JSON_THROW_ON_ERROR);
    expect($appliedResult['mode'] === 'applied', 'Der Import meldete keinen erfolgreichen Lauf.');

    $contentRows = $content->query(
        'SELECT legacy_namespace, legacy_source_id, content_id FROM content_items '
        . 'WHERE legacy_source_id = \'1\' ORDER BY legacy_namespace'
    )->fetchAll(PDO::FETCH_ASSOC);
    expect(count($contentRows) === 2 && $contentRows[0]['legacy_namespace'] === 'classic'
        && $contentRows[1]['legacy_namespace'] === 'structured'
        && $contentRows[0]['content_id'] !== $contentRows[1]['content_id'],
        'Kollidierende Inhalts-IDs wurden zusammengeführt.');
    $versionRows = $content->query(
        'SELECT legacy_namespace, legacy_source_id, version_id FROM content_versions '
        . 'WHERE legacy_source_id = \'10\' ORDER BY legacy_namespace'
    )->fetchAll(PDO::FETCH_ASSOC);
    expect(count($versionRows) === 2 && $versionRows[0]['version_id'] !== $versionRows[1]['version_id'],
        'Kollidierende Fassungs-IDs wurden zusammengeführt.');
    expect((int) $content->query('SELECT COUNT(*) FROM content_publications')->fetchColumn() === 0
        && (int) $content->query("SELECT COUNT(*) FROM content_versions WHERE lifecycle = 'draft'")->fetchColumn() === 3
        && (int) $content->query("SELECT COUNT(*) FROM content_versions WHERE lifecycle = 'archived'")->fetchColumn() === 0,
        'Importierte Inhalte wurden ohne Redaktion freigegeben oder falsch eingeordnet.');
    $draft = $content->query(
        'SELECT legacy_namespace, resolution_status, snapshot_json, base_version_id FROM content_working_drafts'
    )->fetch(PDO::FETCH_ASSOC);
    $draftSnapshot = is_array($draft) ? json_decode($draft['snapshot_json'], true, 32, JSON_THROW_ON_ERROR) : null;
    expect(is_array($draft) && $draft['legacy_namespace'] === 'classic'
        && $draft['resolution_status'] === 'pending-review'
        && $draft['base_version_id'] === $versionRows[0]['version_id']
        && is_array($draftSnapshot) && ($draftSnapshot['title'] ?? null) === 'Entwurfstitel',
        'Der Arbeitsentwurf wurde nicht mit seiner Legacy-Basisfassung erhalten.');
    $relation = $content->query(
        'SELECT from_content_id, to_content_id, legacy_namespace FROM content_relations'
    )->fetch(PDO::FETCH_ASSOC);
    expect(is_array($relation) && $relation['legacy_namespace'] === 'structured'
        && $relation['from_content_id'] === $contentRows[1]['content_id'],
        'Die strukturierte Beziehung wurde nicht im eigenen Quellraum verknüpft.');
    $redirect = $content->query(
        'SELECT old_path, new_path, resolution_status FROM content_redirects'
    )->fetch(PDO::FETCH_ASSOC);
    expect(is_array($redirect) && $redirect['old_path'] === '/alt'
        && $redirect['new_path'] === '/neu' && $redirect['resolution_status'] === 'unresolved',
        'Die Legacy-Weiterleitung wurde verworfen oder voreilig aufgelöst.');
    $unresolvedMedia = $content->query(
        "SELECT payload_json, target_content_id FROM legacy_import_records WHERE import_status = 'unresolved' "
        . "AND source_id = '1'"
    )->fetch(PDO::FETCH_ASSOC);
    $unresolvedMediaPayload = is_array($unresolvedMedia)
        ? json_decode($unresolvedMedia['payload_json'], true, 16, JSON_THROW_ON_ERROR)
        : null;
    expect((int) $content->query('SELECT COUNT(*) FROM legacy_import_records')->fetchColumn() === 17
        && (int) $content->query("SELECT COUNT(*) FROM legacy_import_records WHERE import_status = 'unresolved'")->fetchColumn() === 2
        && is_array($unresolvedMediaPayload) && $unresolvedMediaPayload['image'] === 'media:7'
        && $unresolvedMedia['target_content_id'] === $contentRows[1]['content_id']
        && $content->query('PRAGMA foreign_key_check')->fetch() === false,
        'Quellnachweise fehlen oder der Legacy-Import hat Fremdschlüssel verletzt.');

    $catalogDirectory = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
        . DIRECTORY_SEPARATOR . 'cms';
    mkdir($catalogDirectory, 0700, true);
    $mediaId = str_repeat('a', 32);
    file_put_contents($catalogDirectory . DIRECTORY_SEPARATOR . 'media-catalog.json', json_encode([
        'format' => 'hybrid-cms-media-catalog', 'schema_version' => 1, 'site_key' => 'legacy-import-test',
        'assets' => [[
            'asset_key' => $mediaId, 'legacy_media_id' => '7', 'deleted' => false,
            'files' => [], 'legacy_record' => ['id' => 7, 'legacyArchiveFile' => 'assets/images/wp-7.jpg'],
        ]],
    ], JSON_THROW_ON_ERROR));
    $content->prepare(
        'INSERT INTO media_assets (site_id, media_id, storage_key, media_type, mime_type, rights_status, created_at) '
        . "VALUES ('legacy-import-test', :media, :media, 'image', 'image/png', 'unverified', '2024-01-01')"
    )->execute(['media' => $mediaId]);
    $content->prepare(
        "INSERT INTO media_asset_sources (site_id, media_id, source_system, legacy_id) "
        . "VALUES ('legacy-import-test', :media, 'legacy-import-test-native', '7')"
    )->execute(['media' => $mediaId]);
    $linkCommand = [
        PHP_BINARY, $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'link-legacy-media.php',
        $root, $backupPath, '--dry-run',
    ];
    [$code, $linkDryRun, $linkError] = runCommand($linkCommand);
    $linkDryResult = $code === 0 ? json_decode($linkDryRun, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $linkDryResult['references'] === 2 && $linkDryResult['linked'] === 2
        && $linkDryResult['sources_mapped'] === 2
        && $linkDryResult['unresolved'] === 0 && $linkDryResult['inline_references'] === 2
        && $linkDryResult['inline_linked'] === 1 && $linkDryResult['inline_already_linked'] === 1
        && (int) $content->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn() === 0,
        'Die Medienzuordnung wurde nicht korrekt ohne Änderung geprüft: ' . $linkError);
    $catalogPath = $catalogDirectory . DIRECTORY_SEPARATOR . 'media-catalog.json';
    $catalogBytes = file_get_contents($catalogPath);
    $ambiguousCatalog = json_decode($catalogBytes, true, 16, JSON_THROW_ON_ERROR);
    $ambiguousCatalog['assets'][] = [
        'asset_key' => str_repeat('b', 32), 'legacy_media_id' => '8', 'deleted' => false,
        'files' => [], 'legacy_record' => ['id' => 8, 'legacyArchiveFile' => 'assets/images/wp-7.jpg'],
    ];
    file_put_contents($catalogPath, json_encode($ambiguousCatalog, JSON_THROW_ON_ERROR));
    [$code, $ambiguousMedia] = runCommand($linkCommand);
    $ambiguousResult = $code === 0 ? json_decode($ambiguousMedia, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $ambiguousResult['unresolved'] === 1 && $ambiguousResult['linked'] === 1
        && $ambiguousResult['inline_unresolved'] === 1,
        'Ein mehrdeutiger Archivpfad wurde nicht als ungeklärt gemeldet.');
    $deletedCatalog = json_decode($catalogBytes, true, 16, JSON_THROW_ON_ERROR);
    $deletedCatalog['assets'][0]['deleted'] = true;
    file_put_contents($catalogPath, json_encode($deletedCatalog, JSON_THROW_ON_ERROR));
    [$code, $deletedMedia] = runCommand($linkCommand);
    $deletedResult = $code === 0 ? json_decode($deletedMedia, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $deletedResult['unresolved'] === 2 && $deletedResult['inline_unresolved'] === 2,
        'Als gelöscht gekennzeichnete Medien wurden nicht als ungeklärt gemeldet.');
    file_put_contents($catalogPath, $catalogBytes);
    $content->prepare(
        "INSERT INTO content_publications (site_id, content_id, version_id, published_at, route) "
        . "VALUES ('legacy-import-test', :content, :version, '2024-01-01', '/test')"
    )->execute(['content' => $contentRows[1]['content_id'], 'version' => $versionRows[1]['version_id']]);
    [$code, $publishedMedia] = runCommand($linkCommand);
    $publishedResult = $code === 0 ? json_decode($publishedMedia, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $publishedResult['published_skipped'] === 1
        && $publishedResult['linked'] === 1 && $publishedResult['sources_mapped'] === 1,
        'Eine bereits veröffentlichte Fassung wurde nicht übersprungen.');
    $content->exec("DELETE FROM content_publications WHERE site_id = 'legacy-import-test' AND route = '/test'");
    $content->prepare(
        "INSERT INTO content_publications (site_id, content_id, version_id, published_at, route) "
        . "VALUES ('legacy-import-test', :content, :version, '2024-01-01', '/classic')"
    )->execute(['content' => $contentRows[0]['content_id'], 'version' => $versionRows[0]['version_id']]);
    [$code, $publishedInline] = runCommand($linkCommand);
    $publishedInlineResult = $code === 0 ? json_decode($publishedInline, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $publishedInlineResult['inline_published_skipped'] === 2
        && $publishedInlineResult['inline_linked'] === 0,
        'Eine bereits veröffentlichte Textfassung wurde nicht übersprungen.');
    $content->exec("DELETE FROM content_publications WHERE site_id = 'legacy-import-test' AND route = '/classic'");
    $content->exec("UPDATE media_asset_sources SET legacy_id = '8' WHERE legacy_id = '7'");
    [$code, $missingMedia] = runCommand($linkCommand);
    $missingResult = $code === 0 ? json_decode($missingMedia, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $missingResult['unresolved'] === 2 && $missingResult['linked'] === 0
        && $missingResult['inline_unresolved'] === 2,
        'Eine fehlende eindeutige Medienzuordnung wurde nicht als ungeklärt gemeldet.');
    $content->exec("UPDATE media_asset_sources SET legacy_id = '7' WHERE legacy_id = '8'");
    $backupBytes = file_get_contents($backupPath);
    file_put_contents($backupPath, ' ', FILE_APPEND);
    [$code] = runCommand($linkCommand);
    expect($code !== 0, 'Eine veränderte Legacy-Sicherung wurde akzeptiert.');
    file_put_contents($backupPath, $backupBytes);
    $linkCommand[4] = '--apply';
    $content->exec("UPDATE content_versions SET title = 'Verändert' WHERE legacy_namespace = 'structured' AND legacy_source_id = '20'");
    [$code] = runCommand($linkCommand);
    expect($code !== 0 && (int) $content->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn() === 0,
        'Ein Fehler während der Medienzuordnung wurde nicht vollständig zurückgerollt.');
    $content->exec("UPDATE content_versions SET title = 'Thema zwei' WHERE legacy_namespace = 'structured' AND legacy_source_id = '20'");
    $content->exec("UPDATE content_versions SET title = 'Verändert' WHERE legacy_namespace = 'classic' AND legacy_source_id = '10'");
    [$code] = runCommand($linkCommand);
    expect($code !== 0 && (int) $content->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn() === 0,
        'Eine veränderte Textfassung wurde nicht erkannt oder unvollständig zurückgerollt.');
    $content->exec("UPDATE content_versions SET title = 'Klassische Seite' WHERE legacy_namespace = 'classic' AND legacy_source_id = '10'");
    $cms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $cms->exec("CREATE TRIGGER test_media_link_audit_failure BEFORE INSERT ON cms_audit_events "
        . "WHEN NEW.action = 'legacy.media_link.completed' BEGIN SELECT RAISE(ABORT, 'fixture failure'); END");
    try {
        [$code, $linkApply, $linkError] = runCommand($linkCommand);
    } finally {
        $cms->exec('DROP TRIGGER test_media_link_audit_failure');
        $cms = null;
    }
    $linkApplyResult = $code === 0 ? json_decode($linkApply, true, 16, JSON_THROW_ON_ERROR) : null;
    $usage = $content->query(
        "SELECT media_id, content_id, version_id FROM content_media_usages WHERE content_id = '"
        . $contentRows[1]['content_id'] . "'"
    )->fetch(PDO::FETCH_ASSOC);
    expect($code === 0 && $linkApplyResult['audit_completed'] === false
        && str_contains($linkError, 'Die Zuordnungen wurden gespeichert')
        && $linkApplyResult['linked'] === 2 && $linkApplyResult['sources_mapped'] === 2
        && $linkApplyResult['inline_linked'] === 1
        && (int) $content->query("SELECT COUNT(*) FROM legacy_import_records WHERE record_type = 'media_reference' AND import_status = 'mapped' AND target_version_id IS NOT NULL")->fetchColumn() === 2
        && is_array($usage)
        && $usage['media_id'] === $mediaId && $usage['content_id'] === $contentRows[1]['content_id']
        && $usage['version_id'] === $versionRows[1]['version_id']
        && (int) $content->query('SELECT COUNT(*) FROM content_publications')->fetchColumn() === 0,
        'Die bildbezogene historische Fassung wurde falsch zugeordnet: ' . $linkError);
    [$code, $linkRepeat, $linkError] = runCommand($linkCommand);
    $linkRepeatResult = $code === 0 ? json_decode($linkRepeat, true, 16, JSON_THROW_ON_ERROR) : null;
    expect($code === 0 && $linkRepeatResult['audit_completed'] === true
        && $linkRepeatResult['linked'] === 0 && $linkRepeatResult['already_linked'] === 2
        && $linkRepeatResult['sources_mapped'] === 0 && $linkRepeatResult['inline_already_linked'] === 2
        && (int) $content->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn() === 3,
        'Die wiederholte Medienzuordnung ist nicht idempotent: ' . $linkError);
    $content->exec("UPDATE content_versions SET title = 'Verändert' WHERE legacy_namespace = 'structured' AND legacy_source_id = '10'");
    [$code] = runCommand($linkCommand);
    expect($code !== 0 && (int) $content->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn() === 3,
        'Eine veränderte historische Fassung wurde nicht erkannt.');

    [$code] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-legacy-content.php',
        $root,
        $backupPath,
        '--apply',
    ]);
    expect($code !== 0 && (int) $content->query('SELECT COUNT(*) FROM content_items')->fetchColumn() === 3,
        'Ein wiederholter Import hat bestehende Inhalte überschrieben.');
    $content = null;
    echo "Legacy-Inhaltsimporttests bestanden.\n";
} finally {
    $content = null;
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
    removeTestDirectory($root);
}

function legacyFixture(): array
{
    $classicSnapshot = [
        'title' => 'Klassische Seite',
        'slug' => 'klassische-seite',
        'excerpt' => " Zusammenfassung \n",
        'body' => "Classic body\n\n![Bild](media:7)\n\n![Alt](assets/images/wp-7.jpg)\n\n```\n![Code](media:7)\n```",
        'type' => 'page',
        'status' => 'published',
        'body_format' => 'structured',
        'relations' => [],
    ];
    $structuredOne = [
        'id' => 1,
        'type' => 'topic',
        'status' => 'published',
        'created_at' => '2024-01-01T00:00:00Z',
        'updated_at' => '2024-01-02T00:00:00Z',
        'slug' => 'thema-eins',
        'title' => 'Thema eins',
        'summary' => '',
        'body' => 'Structured body one',
        'version' => 1,
        'image' => 'media:7',
        'target' => '',
        'relations' => [],
    ];
    $structuredTwo = $structuredOne;
    $structuredTwo['id'] = 2;
    $structuredTwo['slug'] = 'thema-zwei';
    $structuredTwo['title'] = 'Thema zwei';
    $structuredTwo['body'] = 'Structured body two';
    $structuredTwo['image'] = 'assets/images/wp-7.jpg';
    $structuredSnapshotOne = $structuredOne;
    unset($structuredSnapshotOne['id']);
    $structuredSnapshotTwo = $structuredTwo;
    unset($structuredSnapshotTwo['id']);
    return [
        'schema_version' => 3,
        'exported_at' => '2026-12-26T00:00:00Z',
        'source_storage' => 'legacy',
        'scope' => [
            'contents' => true, 'drafts' => true, 'versions' => true,
            'relations' => true, 'redirects' => true, 'settings' => true,
        ],
        'settings' => ['site_name' => 'Legacy Test'],
        'data' => [
            'calculator_state' => [],
            'content' => [[
                'id' => 1, 'title' => 'Klassische Seite', 'slug' => 'klassische-seite',
                'excerpt' => $classicSnapshot['excerpt'], 'body' => $classicSnapshot['body'], 'body_format' => 'structured',
                'published_at' => '2024-01-01T00:00:00Z', 'published_version_id' => 10,
                'status' => 'published', 'type' => 'page', 'version' => 1,
            ]],
            'media_state' => ['items' => [['id' => 7, 'legacyArchiveFile' => 'assets/images/wp-7.jpg']]],
            'plugin_state' => [],
            'redirects' => [[
                'created_at' => '2024-01-01T00:00:00Z', 'id' => 77,
                'new_path' => '/neu', 'old_path' => '/alt', 'source' => 'wordpress',
            ]],
            'structured_content' => [[
                'id' => 1, 'title' => 'Thema eins', 'slug' => 'thema-eins',
                'summary' => '', 'body' => 'Structured body one', 'created_at' => '2024-01-01T00:00:00Z',
                'updated_at' => '2024-01-02T00:00:00Z', 'image' => 'media:7', 'target' => '',
                'published_version_id' => 10, 'status' => 'published', 'type' => 'topic', 'version' => 1,
            ], [
                'id' => 2, 'title' => 'Thema zwei', 'slug' => 'thema-zwei',
                'summary' => '', 'body' => 'Structured body two', 'created_at' => '2024-01-01T00:00:00Z',
                'updated_at' => '2024-01-02T00:00:00Z', 'image' => 'assets/images/wp-7.jpg', 'target' => '',
                'published_version_id' => 20, 'status' => 'published', 'type' => 'topic', 'version' => 1,
            ]],
            'structured_relations' => [[
                'relation_type' => 'references', 'source_id' => 1, 'target_id' => 2,
            ]],
            'structured_versions' => [[
                'change_summary' => 'Thema eins', 'content_id' => 1,
                'created_at' => '2024-01-01T00:00:00Z', 'id' => 10,
                'snapshot' => $structuredSnapshotOne, 'updated_by' => 'legacy-editor', 'version_number' => 1,
            ], [
                'change_summary' => 'Thema zwei', 'content_id' => 2,
                'created_at' => '2024-01-01T00:00:00Z', 'id' => 20,
                'snapshot' => $structuredSnapshotTwo, 'updated_by' => 'legacy-editor', 'version_number' => 1,
            ]],
            'versions' => [[
                'change_summary' => 'Classic', 'content_id' => 1,
                'created_at' => '2024-01-01T00:00:00Z', 'id' => 10, 'published' => true,
                'snapshot' => $classicSnapshot, 'updated_by' => 'legacy-editor', 'version_number' => 1,
            ]],
            'working_drafts' => [[
                'base_version_id' => 10, 'conflict_marker' => '',
                'content_id' => 1, 'snapshot' => ['title' => 'Entwurfstitel'],
                'updated_at' => '2024-01-03T00:00:00Z', 'updated_by' => 'legacy-editor',
            ]],
        ],
        'counts' => [
            'content' => 1, 'structured_content' => 2, 'relations' => 1,
            'versions' => 1, 'working_drafts' => 1, 'structured_versions' => 2,
            'redirects' => 1, 'media' => 0, 'status' => [],
        ],
    ];
}

function runCommand(array $command): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Ein Import-Testprozess konnte nicht gestartet werden.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    return [$code, $stdout, $stderr];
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
        . DIRECTORY_SEPARATOR . 'hybrid-cms-legacy-import-';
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

function verifySchemaUpgrade(string $projectRoot): void
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-content-v5-' . bin2hex(random_bytes(8));
    $state = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    mkdir($state, 0700, true);
    try {
        $database = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        for ($version = 1; $version <= 4; $version++) {
            $schemaPath = $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'database'
                . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'content-v' . $version . '.sql';
            $sql = file_get_contents($schemaPath);
            if (!is_string($sql)) {
                throw new RuntimeException('Ein vorheriges Content-Schema fehlt.');
            }
            $disableForeignKeys = in_array($version, [3, 4], true);
            if ($disableForeignKeys) {
                $database->exec('PRAGMA foreign_keys = OFF');
            }
            $database->beginTransaction();
            try {
                $database->exec($sql);
                $database->exec('PRAGMA user_version = ' . $version);
                $database->commit();
            } catch (Throwable $error) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                throw $error;
            } finally {
                if ($disableForeignKeys) {
                    $database->exec('PRAGMA foreign_keys = ON');
                }
            }
        }
        $database->prepare(
            'INSERT INTO media_assets '
            . '(site_id, media_id, storage_key, media_type, mime_type, checksum, rights_status, created_at, metadata_json) '
            . 'VALUES (:site_id, :media_id, :storage_key, :media_type, :mime_type, NULL, :rights_status, :created_at, :metadata_json)'
        )->execute([
            'site_id' => 'upgrade-test',
            'media_id' => str_repeat('f', 32),
            'storage_key' => 'existing-media',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'rights_status' => 'unverified',
            'created_at' => '2024-01-01T00:00:00Z',
            'metadata_json' => '{}',
        ]);
        $database = null;
        [$code, $stdout, $stderr] = runCommand([
            PHP_BINARY,
            $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
                . DIRECTORY_SEPARATOR . 'initialize-split-databases.php',
            $root,
        ]);
        expect($code === 0, 'Schema-5-Upgrade fehlgeschlagen: ' . $stdout . $stderr);
        $database = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $media = $database->query('SELECT storage_key FROM media_assets')->fetchColumn();
        expect((int) $database->query('PRAGMA user_version')->fetchColumn() === 5
            && $media === 'existing-media'
            && $database->query('PRAGMA foreign_key_check')->fetch() === false,
            'Das Schema-5-Upgrade hat bestehende Mediendaten nicht erhalten.');
        $database = null;
    } finally {
        $database = null;
        removeTemporaryDirectory($root, 'hybrid-cms-content-v5-');
    }
}

function removeTemporaryDirectory(string $path, string $prefix): void
{
    $realPath = realpath($path);
    $temporaryPrefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $prefix;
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
