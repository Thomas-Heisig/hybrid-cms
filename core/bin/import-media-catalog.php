<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$instanceRoot = $argv[1] ?? null;
$mode = $argv[2] ?? null;
if (!is_string($instanceRoot) || $instanceRoot === '' || !in_array($mode, ['--dry-run', '--apply'], true)
    || count($argv) !== 3) {
    fwrite(STDERR, "Aufruf: php core/bin/import-media-catalog.php <Instanz-Root> --dry-run|--apply\n");
    exit(2);
}

$root = realpath($instanceRoot);
if ($root === false || !is_dir($root)) {
    throw new RuntimeException('Das Instanz-Root-Verzeichnis ist ungültig.');
}
$previousRoot = getenv('CMS_INSTANCE_ROOT');
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-media-catalog.php';

try {
    $site = splitSiteInstance();
    $format = $site['media_catalog_format'] ?? null;
    if (!is_string($format)) {
        throw new RuntimeException('Das Medienkatalogformat fehlt in der Website-Konfiguration.');
    }
    $catalogPath = splitMediaPath($root, 'content-data/content/cms/media-catalog.json');
    $catalogBytes = @file_get_contents($catalogPath, false, null, 0, SPLIT_MEDIA_CATALOG_LIMIT + 1);
    if ($catalogBytes === false || strlen($catalogBytes) > SPLIT_MEDIA_CATALOG_LIMIT) {
        throw new RuntimeException('Der Medienkatalog ist nicht lesbar oder zu groß.');
    }
    $catalog = json_decode($catalogBytes, true, 64, JSON_THROW_ON_ERROR);
    $assets = splitMediaCatalog($root, $site['site_key'], $format);
    $catalogAfterValidation = @file_get_contents($catalogPath, false, null, 0, SPLIT_MEDIA_CATALOG_LIMIT + 1);
    if ($catalogAfterValidation === false || !hash_equals(hash('sha256', $catalogBytes), hash('sha256', $catalogAfterValidation))) {
        throw new RuntimeException('Der Medienkatalog wurde während der Prüfung geändert.');
    }
    if (!is_array($catalog) || !is_array($catalog['versions'] ?? null)
        || !array_is_list($catalog['versions']) || count($catalog['versions']) > 20000
        || !is_array($catalog['source'] ?? null) || !is_array($catalog['summary'] ?? null)) {
        throw new RuntimeException('Die Versions- oder Quelleninformationen im Medienkatalog sind ungültig.');
    }
    verifyMediaCatalogSources($root, $catalog['source']);
    $records = prepareMediaImport($root, $assets, $catalog['versions'], $catalog['summary']);
    $database = splitContentDatabase();
    ensureMediaImportTablesEmpty($database);
    $counts = [
        'assets' => count($records['assets']),
        'files' => count($records['files']),
        'sources' => count($records['sources']),
        'versions' => count($records['versions']),
        'usages' => 0,
    ];

    if ($mode === '--apply') {
        $stateDirectory = splitMediaPath($root, 'private/state');
        $lockPath = $stateDirectory . DIRECTORY_SEPARATOR . '.media-catalog-import.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Die Import-Sperrdatei darf kein symbolischer Link sein.');
        }
        $lock = fopen($lockPath, 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Der Medienimport konnte nicht gesperrt werden.');
        }
        try {
            $database->beginTransaction();
            try {
                ensureMediaImportTablesEmpty($database);
                insertMediaImport($database, $site['site_id'], $records);
                if ($database->query('PRAGMA foreign_key_check')->fetch() !== false) {
                    throw new RuntimeException('Der Medienimport würde ungültige Fremdschlüssel erzeugen.');
                }
                $database->commit();
            } catch (Throwable $error) {
                if ($database->inTransaction()) {
                    $database->rollBack();
                }
                throw $error;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    $result = ['mode' => $mode === '--apply' ? 'applied' : 'dry-run', 'site_id' => $site['site_id']] + $counts;
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Medienimport abgebrochen: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}

function verifyMediaCatalogSources(string $root, array $source): void
{
    $expectedPaths = [
        'backup_path' => 'content/cms/native/backup.json',
        'manifest_path' => 'content/cms/native/manifest.json',
    ];
    foreach ($expectedPaths as $key => $expectedPath) {
        if (($source[$key] ?? null) !== $expectedPath) {
            throw new RuntimeException('Der Medienkatalog verweist auf eine unerwartete Quelldatei.');
        }
        $checksumKey = str_replace('_path', '_sha256', $key);
        $expectedChecksum = $source[$checksumKey] ?? null;
        if (!is_string($expectedChecksum) || preg_match('/\A[a-f0-9]{64}\z/D', $expectedChecksum) !== 1) {
            throw new RuntimeException('Eine Quellprüfsumme im Medienkatalog ist ungültig.');
        }
        $path = splitMediaPath($root, 'content-data/' . $expectedPath);
        $actualChecksum = hash_file('sha256', $path);
        if (!is_string($actualChecksum) || !hash_equals($expectedChecksum, $actualChecksum)) {
            throw new RuntimeException('Eine native Quelldatei stimmt nicht mehr mit dem Medienkatalog überein.');
        }
    }
}

function prepareMediaImport(string $root, array $assets, array $versions, array $summary): array
{
    $assetsByLegacyId = [];
    $storageKeys = [];
    $preparedAssets = [];
    $preparedFiles = [];
    $preparedSources = [];
    foreach ($assets as $asset) {
        $legacyId = $asset['legacy_media_id'];
        $record = $asset['legacy_record'];
        $storageKey = $record['storageKey'] ?? null;
        $createdAt = $record['createdAt'] ?? null;
        if (!is_string($storageKey) || trim($storageKey) === '' || strlen($storageKey) > 500
            || !mb_check_encoding($storageKey, 'UTF-8') || isset($storageKeys[$storageKey])
            || (!is_string($createdAt) && !is_int($createdAt))) {
            throw new RuntimeException('Ein Legacy-Medium hat keine eindeutige Storage-ID oder keinen Erstellungszeitpunkt.');
        }
        $storageKeys[$storageKey] = true;
        $assetsByLegacyId[$legacyId] = $asset['asset_key'];
        $mimeType = $record['mimeType'] ?? ($asset['files'][0]['mime_type'] ?? 'application/octet-stream');
        if (!is_string($mimeType) || preg_match('~\A[a-z0-9.+-]+/[a-z0-9.+-]+\z~iD', $mimeType) !== 1) {
            throw new RuntimeException('Ein Legacy-Medium enthält keinen gültigen MIME-Typ.');
        }
        $mediaType = match (true) {
            str_starts_with($mimeType, 'image/') => 'image',
            str_starts_with($mimeType, 'audio/') => 'audio',
            str_starts_with($mimeType, 'video/') => 'video',
            str_starts_with($mimeType, 'text/') || $mimeType === 'application/pdf' => 'document',
            default => 'other',
        };
        $deleted = $asset['deleted'];
        $deletedAt = $record['deletedAt'] ?? null;
        if ($deletedAt !== null && !is_string($deletedAt) && !is_int($deletedAt)) {
            throw new RuntimeException('Ein Löschzeitpunkt im Medienbestand ist ungültig.');
        }
        $preparedAssets[] = [
            'media_id' => $asset['asset_key'],
            'storage_key' => $storageKey,
            'media_type' => $mediaType,
            'mime_type' => $mimeType,
            'checksum' => null,
            'title' => is_string($record['title'] ?? null) ? $record['title'] : null,
            'alt_text' => is_string($record['altText'] ?? null) ? $record['altText'] : null,
            'creator' => is_string($record['creator'] ?? null) ? $record['creator'] : null,
            'license' => is_string($record['license'] ?? null) ? $record['license'] : null,
            'rights_status' => 'unverified',
            'source_url' => is_string($record['sourceUrl'] ?? null) ? $record['sourceUrl'] : null,
            'created_at' => (string) $createdAt,
            'status' => $deleted ? 'deleted' : 'active',
            'deleted' => $deleted ? 1 : 0,
            'deleted_at' => $deletedAt === null ? null : (string) $deletedAt,
            'metadata_json' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
        $preparedSources[] = [
            'media_id' => $asset['asset_key'],
            'source_system' => splitLegacyNamespace(),
            'legacy_id' => $legacyId,
            'source_path' => 'content/cms/native/backup.json#/data/media_state/items/' . $legacyId,
        ];
        foreach ($asset['files'] as $index => $file) {
            $path = splitMediaPath($root, 'content-data/content/cms/native/' . $file['path']);
            if (!is_file($path) || !is_readable($path)) {
                throw new RuntimeException('Eine Mediendatei fehlt oder ist nicht lesbar.');
            }
            $size = filesize($path);
            $checksum = hash_file('sha256', $path);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
            if (!is_int($size) || $size !== $file['byte_size']
                || !is_string($checksum) || !hash_equals($file['sha256'], $checksum)
                || !is_string($mime) || $mime !== $file['mime_type']) {
                throw new RuntimeException('Eine Mediendatei stimmt nicht mit Größe, Prüfsumme oder MIME-Typ überein.');
            }
            $filename = basename($file['path']);
            $variantKey = pathinfo($filename, PATHINFO_FILENAME);
            if ($variantKey === '') {
                throw new RuntimeException('Eine Mediendatei hat keinen gültigen Variantenschlüssel.');
            }
            $preparedFiles[] = [
                'file_id' => hash('sha256', $asset['asset_key'] . "\0" . $file['path']),
                'media_id' => $asset['asset_key'],
                'variant_key' => $variantKey,
                'storage_key' => $file['path'],
                'mime_type' => $file['mime_type'],
                'byte_size' => $file['byte_size'],
                'checksum' => $file['sha256'],
            ];
        }
    }

    $seenLegacyVersions = [];
    $seenVersionNumbers = [];
    $preparedVersions = [];
    foreach ($versions as $version) {
        if (!is_array($version) || (!is_int($version['media_id'] ?? null) && !is_string($version['media_id'] ?? null))
            || (!is_int($version['id'] ?? null) && !is_string($version['id'] ?? null))
            || !is_int($version['version_number'] ?? null) || $version['version_number'] < 1
            || (!is_string($version['created_at'] ?? null) && !is_int($version['created_at'] ?? null))
            || !is_array($version['snapshot'] ?? null)) {
            throw new RuntimeException('Ein historischer Medien-Snapshot ist ungültig.');
        }
        $legacyMediaId = (string) $version['media_id'];
        $legacyVersionId = (string) $version['id'];
        if (!isset($assetsByLegacyId[$legacyMediaId]) || isset($seenLegacyVersions[$legacyVersionId])) {
            throw new RuntimeException('Ein historischer Medien-Snapshot ist unbekannt oder doppelt.');
        }
        $mediaId = $assetsByLegacyId[$legacyMediaId];
        $versionKey = $mediaId . ':' . $version['version_number'];
        if (isset($seenVersionNumbers[$versionKey])) {
            throw new RuntimeException('Ein Medium enthält doppelte historische Versionsnummern.');
        }
        $seenLegacyVersions[$legacyVersionId] = true;
        $seenVersionNumbers[$versionKey] = true;
        $preparedVersions[] = [
            'media_version_id' => hash('sha256', splitSiteConfig()['site_key'] . '-media-version' . "\0" . $legacyVersionId),
            'media_id' => $mediaId,
            'legacy_version_id' => $legacyVersionId,
            'version_no' => $version['version_number'],
            'created_at' => (string) $version['created_at'],
            'change_summary' => is_string($version['change_summary'] ?? null) ? $version['change_summary'] : null,
            'snapshot_json' => json_encode($version['snapshot'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    $assetsWithoutFiles = count(array_filter($assets, static fn(array $asset): bool => $asset['files'] === []));
    $deletedWithoutFiles = count(array_filter(
        $assets,
        static fn(array $asset): bool => $asset['deleted'] && $asset['files'] === []
    ));
    $expectedCounts = [
        'asset_count' => count($preparedAssets),
        'version_count' => count($preparedVersions),
        'file_count' => count($preparedFiles),
        'unassigned_file_count' => 0,
        'assets_without_files_count' => $assetsWithoutFiles,
        'deleted_assets_without_files_count' => $deletedWithoutFiles,
    ];
    foreach ($expectedCounts as $key => $count) {
        if (($summary[$key] ?? null) !== $count) {
            throw new RuntimeException('Die Medienkatalog-Zusammenfassung stimmt nicht mit den Datensätzen überein.');
        }
    }
    return [
        'assets' => $preparedAssets,
        'files' => $preparedFiles,
        'sources' => $preparedSources,
        'versions' => $preparedVersions,
    ];
}

function ensureMediaImportTablesEmpty(PDO $database): void
{
    foreach (['media_assets', 'media_files', 'media_asset_sources', 'media_asset_versions', 'content_media_usages'] as $table) {
        if ((int) $database->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
            throw new RuntimeException('Der Medienimport erfordert leere Medientabellen; vorhandene Daten bleiben unangetastet.');
        }
    }
}

function insertMediaImport(PDO $database, string $siteId, array $records): void
{
    $statements = [
        'assets' => $database->prepare(
            'INSERT INTO media_assets '
            . '(site_id, media_id, storage_key, media_type, mime_type, checksum, title, alt_text, creator, license, '
            . 'rights_status, source_url, created_at, status, deleted, deleted_at, metadata_json) '
            . 'VALUES (:site_id, :media_id, :storage_key, :media_type, :mime_type, :checksum, :title, :alt_text, :creator, '
            . ':license, :rights_status, :source_url, :created_at, :status, :deleted, :deleted_at, :metadata_json)'
        ),
        'files' => $database->prepare(
            'INSERT INTO media_files '
            . '(site_id, file_id, media_id, variant_key, storage_key, mime_type, byte_size, checksum) '
            . 'VALUES (:site_id, :file_id, :media_id, :variant_key, :storage_key, :mime_type, :byte_size, :checksum)'
        ),
        'sources' => $database->prepare(
            'INSERT INTO media_asset_sources (site_id, media_id, source_system, legacy_id, source_path) '
            . 'VALUES (:site_id, :media_id, :source_system, :legacy_id, :source_path)'
        ),
        'versions' => $database->prepare(
            'INSERT INTO media_asset_versions '
            . '(site_id, media_version_id, media_id, legacy_version_id, version_no, created_at, change_summary, snapshot_json) '
            . 'VALUES (:site_id, :media_version_id, :media_id, :legacy_version_id, :version_no, :created_at, :change_summary, :snapshot_json)'
        ),
    ];
    foreach (['assets', 'files', 'sources', 'versions'] as $table) {
        foreach ($records[$table] as $record) {
            $statements[$table]->execute(['site_id' => $siteId] + $record);
        }
    }
}
