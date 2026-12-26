<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-media-import-' . bin2hex(random_bytes(8));
$state = $root . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
$siteConfig = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'site-config';
$native = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'content'
    . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'native';
$assetKey = str_repeat('a', 32);
$deletedKey = str_repeat('b', 32);
$mediaDirectory = $native . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . $assetKey;
$content = null;
mkdir($state, 0700, true);
mkdir($siteConfig, 0700, true);
mkdir($mediaDirectory, 0700, true);

try {
    file_put_contents($siteConfig . DIRECTORY_SEPARATOR . 'site.json', json_encode([
        'schema_version' => 1,
        'site_id' => 'media-import-test',
        'site_key' => 'media-import-test',
        'site_name' => 'Media Import Test',
        'language' => 'de',
        'media_catalog_format' => 'test-media-catalog',
    ], JSON_THROW_ON_ERROR));
    runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'initialize-split-databases.php',
        $root,
    ]);

    $cms = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'cms.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $instance = $cms->prepare(
        'INSERT INTO cms_instance '
        . '(site_id, site_key, site_name, core_version, core_schema_version, data_schema_version) '
        . 'VALUES (:site_id, :site_key, :site_name, :core_version, 1, 5)'
    );
    $instance->execute([
        'site_id' => 'media-import-test',
        'site_key' => 'media-import-test',
        'site_name' => 'Media Import Test',
        'core_version' => 'test',
    ]);
    $instance = null;
    $cms = null;

    $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a9sAAAAASUVORK5CYII=',
        true
    );
    file_put_contents($mediaDirectory . DIRECTORY_SEPARATOR . 'original.png', $png);
    file_put_contents($native . DIRECTORY_SEPARATOR . 'backup.json', '{"source":"backup"}');
    file_put_contents($native . DIRECTORY_SEPARATOR . 'manifest.json', '{"source":"manifest"}');
    $backupHash = hash_file('sha256', $native . DIRECTORY_SEPARATOR . 'backup.json');
    $manifestHash = hash_file('sha256', $native . DIRECTORY_SEPARATOR . 'manifest.json');
    $asset = [
        'asset_key' => $assetKey,
        'legacy_media_id' => '42',
        'deleted' => false,
        'files' => [[
            'path' => 'media/' . $assetKey . '/original.png',
            'mime_type' => 'image/png',
            'byte_size' => strlen($png),
            'sha256' => hash('sha256', $png),
        ]],
        'legacy_record' => [
            'id' => 42,
            'storageKey' => 'legacy-media-42',
            'mimeType' => 'image/png',
            'createdAt' => '2024-01-02T03:04:05Z',
            'title' => 'Testbild',
            'altText' => 'Ein Testbild',
            'creator' => 'Test',
            'license' => 'CC0',
            'deleted' => false,
        ],
    ];
    $deletedAsset = [
        'asset_key' => $deletedKey,
        'legacy_media_id' => '43',
        'deleted' => true,
        'files' => [],
        'legacy_record' => [
            'id' => 43,
            'storageKey' => 'legacy-media-43',
            'mimeType' => 'image/jpeg',
            'createdAt' => '2024-01-03T03:04:05Z',
            'deletedAt' => '2024-02-01T00:00:00Z',
            'deleted' => true,
        ],
    ];
    $catalog = [
        'format' => 'test-media-catalog',
        'schema_version' => 1,
        'site_key' => 'media-import-test',
        'source' => [
            'backup_path' => 'content/cms/native/backup.json',
            'backup_sha256' => $backupHash,
            'manifest_path' => 'content/cms/native/manifest.json',
            'manifest_sha256' => $manifestHash,
        ],
        'summary' => [
            'asset_count' => 2,
            'version_count' => 2,
            'file_count' => 1,
            'unassigned_file_count' => 0,
            'assets_without_files_count' => 1,
            'deleted_assets_without_files_count' => 1,
        ],
        'assets' => [$asset, $deletedAsset],
        'versions' => [
            [
                'id' => 501,
                'media_id' => 42,
                'version_number' => 1,
                'created_at' => '2024-01-02T03:04:05Z',
                'change_summary' => 'Initial',
                'snapshot' => ['title' => 'Testbild'],
            ],
            [
                'id' => 502,
                'media_id' => 43,
                'version_number' => 1,
                'created_at' => '2024-01-03T03:04:05Z',
                'change_summary' => null,
                'snapshot' => ['deleted' => true],
            ],
        ],
        'unassigned_files' => [],
    ];
    $catalogPath = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR
        . 'content' . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'media-catalog.json';
    file_put_contents($catalogPath, json_encode($catalog, JSON_THROW_ON_ERROR));

    $backupPath = $native . DIRECTORY_SEPARATOR . 'backup.json';
    file_put_contents($backupPath, '{"source":"changed"}');
    [$code] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-media-catalog.php',
        $root,
        '--dry-run',
    ]);
    expect($code !== 0, 'Ein Medienkatalog mit abweichender nativer Quelle wurde akzeptiert.');
    file_put_contents($backupPath, '{"source":"backup"}');

    [$code, $dryRun] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-media-catalog.php',
        $root,
        '--dry-run',
    ]);
    expect($code === 0, 'Der Import-Dry-Run ist fehlgeschlagen: ' . $dryRun);
    $dryResult = json_decode($dryRun, true, 16, JSON_THROW_ON_ERROR);
    expect($dryResult['mode'] === 'dry-run' && $dryResult['assets'] === 2
        && $dryResult['files'] === 1 && $dryResult['sources'] === 2 && $dryResult['versions'] === 2,
        'Der Dry-Run hat falsche Medienzahlen gemeldet.');

    $content = new PDO('sqlite:' . $state . DIRECTORY_SEPARATOR . 'content.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    expect((int) $content->query('SELECT COUNT(*) FROM media_assets')->fetchColumn() === 0,
        'Der Dry-Run hat Datenbankzeilen geschrieben.');

    [$code, $applied] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-media-catalog.php',
        $root,
        '--apply',
    ]);
    expect($code === 0, 'Der Medienimport ist fehlgeschlagen: ' . $applied);
    $appliedResult = json_decode($applied, true, 16, JSON_THROW_ON_ERROR);
    expect($appliedResult['mode'] === 'applied' && $appliedResult['assets'] === 2,
        'Der Medienimport hat keine Erfolgszahlen zurückgegeben.');
    expect((int) $content->query('SELECT COUNT(*) FROM media_assets')->fetchColumn() === 2
        && (int) $content->query('SELECT COUNT(*) FROM media_files')->fetchColumn() === 1
        && (int) $content->query('SELECT COUNT(*) FROM media_asset_sources')->fetchColumn() === 2
        && (int) $content->query('SELECT COUNT(*) FROM media_asset_versions')->fetchColumn() === 2
        && (int) $content->query('SELECT COUNT(*) FROM content_media_usages')->fetchColumn() === 0,
        'Der Import hat Zeilen unvollständig oder an der falschen Stelle gespeichert.');
    $deleted = $content->query(
        "SELECT deleted, status, checksum, deleted_at FROM media_assets WHERE media_id = '$deletedKey'"
    )->fetch(PDO::FETCH_ASSOC);
    expect(is_array($deleted) && (int) $deleted['deleted'] === 1 && $deleted['status'] === 'deleted'
        && $deleted['checksum'] === null && $deleted['deleted_at'] === '2024-02-01T00:00:00Z',
        'Ein gelöschtes Medium wurde nicht verlustfrei abgebildet.');
    $active = $content->query(
        "SELECT storage_key, title, alt_text, creator, license, rights_status, metadata_json "
        . "FROM media_assets WHERE media_id = '$assetKey'"
    )->fetch(PDO::FETCH_ASSOC);
    $activeMetadata = is_array($active) ? json_decode($active['metadata_json'], true, 16, JSON_THROW_ON_ERROR) : null;
    expect(is_array($active) && $active['storage_key'] === 'legacy-media-42'
        && $active['title'] === 'Testbild' && $active['alt_text'] === 'Ein Testbild'
        && $active['creator'] === 'Test' && $active['license'] === 'CC0'
        && $active['rights_status'] === 'unverified'
        && is_array($activeMetadata) && $activeMetadata['id'] === 42,
        'Legacy-Metadaten oder Rechteprüfstatus wurden nicht erhalten.');
    $file = $content->query('SELECT storage_key, mime_type, byte_size, checksum FROM media_files')->fetch(PDO::FETCH_ASSOC);
    expect(is_array($file) && $file['storage_key'] === 'media/' . $assetKey . '/original.png'
        && $file['mime_type'] === 'image/png' && (int) $file['byte_size'] === strlen($png)
        && $file['checksum'] === hash('sha256', $png),
        'Die Medien-Dateiprüfsumme oder Pfadzuordnung wurde nicht gespeichert.');
    $version = $content->query(
        "SELECT media_id, version_no, snapshot_json FROM media_asset_versions WHERE legacy_version_id = '501'"
    )->fetch(PDO::FETCH_ASSOC);
    $snapshot = is_array($version) ? json_decode($version['snapshot_json'], true, 16, JSON_THROW_ON_ERROR) : null;
    $source = $content->query(
        "SELECT source_system, legacy_id FROM media_asset_sources WHERE legacy_id = '42'"
    )->fetch(PDO::FETCH_ASSOC);
    expect(is_array($version) && $version['media_id'] === $assetKey && (int) $version['version_no'] === 1
        && is_array($snapshot) && $snapshot['title'] === 'Testbild'
        && is_array($source) && $source['source_system'] === 'media-import-test-native',
        'Legacy-Quell- und Versionszuordnungen fehlen.');
    expect($content->query('PRAGMA foreign_key_check')->fetch() === false,
        'Der Medienimport hat ungültige Fremdschlüssel geschrieben.');

    [$code] = runCommand([
        PHP_BINARY,
        $projectRoot . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'import-media-catalog.php',
        $root,
        '--apply',
    ]);
    expect($code !== 0 && (int) $content->query('SELECT COUNT(*) FROM media_assets')->fetchColumn() === 2,
        'Ein erneuter Import hat vorhandene Medien überschrieben oder dupliziert.');
    echo "Medienkatalog-Importtests bestanden.\n";
} finally {
    $content = null;
    removeTestDirectory($root);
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
        . DIRECTORY_SEPARATOR . 'hybrid-cms-media-import-';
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
