<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$cmsDataDirectory = $argv[1] ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'content-data'
    . DIRECTORY_SEPARATOR . 'content' . DIRECTORY_SEPARATOR . 'cms';
$outputPath = $argv[2] ?? $cmsDataDirectory . DIRECTORY_SEPARATOR . 'media-catalog.json';
// Import fixtures or a different instance explicitly; otherwise read the owning instance's site config.
$siteKey = $argv[3] ?? null;
$format = $argv[4] ?? null;
if ($siteKey === null) {
    $siteConfig = readJsonObject(dirname($cmsDataDirectory, 2) . DIRECTORY_SEPARATOR . 'site-config' . DIRECTORY_SEPARATOR . 'site.json');
    $siteKey = $siteConfig['site_key'] ?? null;
    $format = $siteConfig['media_catalog_format'] ?? 'hybrid-cms-media-catalog';
}
$format ??= 'hybrid-cms-media-catalog';
if (!is_string($siteKey) || preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D', $siteKey) !== 1
    || !is_string($format) || preg_match('/\A[a-z0-9][a-z0-9.-]{0,80}\z/D', $format) !== 1) {
    throw new RuntimeException('Website-Kennung oder Medienkatalogformat fehlt oder ist ungültig.');
}
$nativeDirectory = realpath($cmsDataDirectory . DIRECTORY_SEPARATOR . 'native');
if ($nativeDirectory === false || !is_dir($nativeDirectory)) {
    throw new RuntimeException('Das native Inhaltsverzeichnis ist ungültig.');
}

$backupPath = $nativeDirectory . DIRECTORY_SEPARATOR . 'backup.json';
$manifestPath = $nativeDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
$backup = readJsonObject($backupPath);
$manifest = readJsonObject($manifestPath);
$items = $backup['data']['media_state']['items'] ?? null;
$versions = $backup['data']['media_state']['versions'] ?? null;
$manifestFiles = $manifest['files'] ?? null;
if (!is_array($items) || !array_is_list($items) || !is_array($versions) || !array_is_list($versions)
    || !is_array($manifestFiles) || !array_is_list($manifestFiles)) {
    throw new RuntimeException('Die Sicherung oder das native Medienmanifest hat ein ungültiges Format.');
}

$assetsByLegacyId = [];
$assetsByStorageKey = [];
foreach ($items as $item) {
    if (!is_array($item) || !isset($item['id'], $item['storageKey'])
        || (!is_int($item['id']) && !is_string($item['id']))
        || !is_string($item['storageKey']) || $item['storageKey'] === '') {
        throw new RuntimeException('Ein Medien-Datensatz enthält keine gültige Legacy-ID oder Storage-ID.');
    }
    $legacyId = (string) $item['id'];
    if (isset($assetsByLegacyId[$legacyId]) || isset($assetsByStorageKey[$item['storageKey']])) {
        throw new RuntimeException('Doppelte Medien- oder Storage-ID in der Sicherung.');
    }
    $assetsByLegacyId[$legacyId] = $item;
    $assetsByStorageKey[$item['storageKey']] = $legacyId;
}

$nativePrefix = rtrim($nativeDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
$filesByStorageKey = [];
$unassignedFiles = [];
$fileCount = 0;
foreach ($manifestFiles as $entry) {
    if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
        throw new RuntimeException('Ein Eintrag im nativen Medienmanifest ist ungültig.');
    }
    $relativePath = str_replace('\\', '/', $entry['path']);
    if (!str_starts_with($relativePath, 'media/')) {
        continue;
    }
    $parts = explode('/', $relativePath);
    if (count($parts) < 3 || in_array('..', $parts, true) || $parts[0] !== 'media'
        || !isset($entry['size'], $entry['sha256']) || !is_int($entry['size'])
        || $entry['size'] < 0 || !is_string($entry['sha256'])) {
        throw new RuntimeException('Ein Medien-Dateieintrag im nativen Manifest ist ungültig.');
    }

    $absolutePath = $nativeDirectory . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    $realPath = realpath($absolutePath);
    if ($realPath === false || !is_file($realPath) || is_link($absolutePath)
        || !str_starts_with(strtolower($realPath), strtolower($nativePrefix))) {
        throw new RuntimeException('Eine im Medienmanifest genannte Datei fehlt oder liegt außerhalb des Datenbestands: '
            . $relativePath);
    }
    $size = filesize($realPath);
    $checksum = hash_file('sha256', $realPath);
    $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($realPath);
    if (!is_int($size) || !is_string($checksum) || !is_string($mimeType)
        || $size !== $entry['size'] || !hash_equals(strtolower($entry['sha256']), $checksum)) {
        throw new RuntimeException('Größe oder SHA-256 einer Mediendatei weicht vom nativen Manifest ab: '
            . $relativePath);
    }

    $file = [
        'path' => $relativePath,
        'mime_type' => $mimeType,
        'byte_size' => $size,
        'sha256' => $checksum,
    ];
    $storageKey = $parts[1];
    if (isset($assetsByStorageKey[$storageKey])) {
        $filesByStorageKey[$storageKey][] = $file;
    } else {
        $unassignedFiles[] = $file;
    }
    $fileCount++;
}

$assets = [];
$assetsWithoutFiles = 0;
$deletedWithoutFiles = 0;
foreach ($assetsByStorageKey as $storageKey => $legacyId) {
    $item = $assetsByLegacyId[$legacyId];
    $files = $filesByStorageKey[$storageKey] ?? [];
    usort($files, static fn(array $left, array $right): int => strcmp($left['path'], $right['path']));
    $deleted = ($item['deleted'] ?? false) === true;
    if ($files === []) {
        $assetsWithoutFiles++;
        if ($deleted) {
            $deletedWithoutFiles++;
        }
    }
    $assets[] = [
        'asset_key' => $storageKey,
        'legacy_media_id' => $legacyId,
        'deleted' => $deleted,
        'files' => $files,
        'legacy_record' => $item,
    ];
}
usort($assets, static fn(array $left, array $right): int => strnatcmp($left['legacy_media_id'], $right['legacy_media_id']));
usort($unassignedFiles, static fn(array $left, array $right): int => strcmp($left['path'], $right['path']));

$knownLegacyIds = array_fill_keys(array_keys($assetsByLegacyId), true);
foreach ($versions as $version) {
    if (!is_array($version) || !isset($version['media_id'])
        || !isset($knownLegacyIds[(string) $version['media_id']])) {
        throw new RuntimeException('Ein Medienversionsdatensatz verweist auf keine bekannte Medien-ID.');
    }
}
usort($versions, static function (array $left, array $right): int {
    $mediaOrder = strnatcmp((string) $left['media_id'], (string) $right['media_id']);
    return $mediaOrder !== 0
        ? $mediaOrder
        : ((int) ($left['version_number'] ?? 0) <=> (int) ($right['version_number'] ?? 0));
});

$backupChecksum = hash_file('sha256', $backupPath);
$manifestChecksum = hash_file('sha256', $manifestPath);
if (!is_string($backupChecksum) || !is_string($manifestChecksum)) {
    throw new RuntimeException('Die Quellprüfsummen des Medienkatalogs konnten nicht berechnet werden.');
}

$catalog = [
    'format' => $format,
    'schema_version' => 1,
    'site_key' => $siteKey,
    'source' => [
        'backup_path' => 'content/cms/native/backup.json',
        'backup_sha256' => $backupChecksum,
        'manifest_path' => 'content/cms/native/manifest.json',
        'manifest_sha256' => $manifestChecksum,
    ],
    'summary' => [
        'asset_count' => count($assets),
        'version_count' => count($versions),
        'file_count' => $fileCount,
        'unassigned_file_count' => count($unassignedFiles),
        'assets_without_files_count' => $assetsWithoutFiles,
        'deleted_assets_without_files_count' => $deletedWithoutFiles,
    ],
    'assets' => $assets,
    'versions' => $versions,
    'unassigned_files' => $unassignedFiles,
];
$json = json_encode(
    $catalog,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
) . "\n";
$outputDirectory = dirname($outputPath);
if (!is_dir($outputDirectory) || !is_writable($outputDirectory)) {
    throw new RuntimeException('Das Ausgabeverzeichnis ist nicht verfügbar oder nicht beschreibbar.');
}
if (is_link($outputPath)) {
    throw new RuntimeException('Die Katalogdatei darf kein symbolischer Link sein.');
}
$temporaryPath = $outputPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
try {
    $written = file_put_contents($temporaryPath, $json, LOCK_EX);
    if ($written !== strlen($json) || !rename($temporaryPath, $outputPath)) {
        throw new RuntimeException('Der Medienkatalog konnte nicht vollständig und sicher gespeichert werden.');
    }
} finally {
    if (is_file($temporaryPath)) {
        unlink($temporaryPath);
    }
}

fwrite(STDOUT, sprintf(
    "Medienkatalog erstellt: %d Datensätze, %d Versionen, %d Dateien, %d nicht zugeordnete Dateien.\n",
    count($assets),
    count($versions),
    $fileCount,
    count($unassignedFiles)
));

function readJsonObject(string $path): array
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Eine erforderliche Quelldatei konnte nicht gelesen werden.');
    }
    $value = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($value)) {
        throw new RuntimeException('Eine erforderliche JSON-Quelldatei hat ein ungültiges Format.');
    }
    return $value;
}
