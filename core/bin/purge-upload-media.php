<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$id = $argv[2] ?? null;
$mode = $argv[3] ?? null;
if (count($argv) !== 6 || $root === false || !is_dir($root) || is_link($argv[1])
    || !is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1
    || !in_array($mode, ['--dry-run', '--apply'], true)
    || $argv[4] !== '--confirm-stopped' || $argv[5] !== '--confirm-independent-backup') {
    fwrite(STDERR, "Aufruf: php core/bin/purge-upload-media.php <Instanz-Root> <Upload-ID> "
        . "--dry-run|--apply --confirm-stopped --confirm-independent-backup\n");
    exit(2);
}

$previousRoot = getenv('CMS_INSTANCE_ROOT');
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once __DIR__ . '/../app/split-runtime.php';
require_once __DIR__ . '/../app/split-media-metadata.php';
require_once __DIR__ . '/../app/split-media-organization.php';
require_once __DIR__ . '/../app/split-rights-requests.php';

function purgeAuditExists(PDO $cms, string $site, string $id, string $action): bool
{
    $query = $cms->prepare('SELECT 1 FROM cms_audit_events WHERE site_id = :site AND object_type = :type '
        . 'AND object_id = :id AND action = :action LIMIT 1');
    $query->execute(['site' => $site, 'type' => 'media_asset', 'id' => $id, 'action' => $action]);
    return $query->fetchColumn() !== false;
}

function purgeAssertNoReferences(PDO $database, string $site, string $id): void
{
    foreach (['content_media_usages', 'media_asset_sources', 'media_asset_versions'] as $table) {
        $query = $database->prepare("SELECT 1 FROM $table WHERE site_id = :site AND media_id = :media LIMIT 1");
        $query->execute(['site' => $site, 'media' => $id]);
        if ($query->fetchColumn() !== false) {
            throw new SplitMediaIntegrityException('Das Medium besitzt Inhalts-, Herkunfts- oder Versionsreferenzen.');
        }
    }
    // A surviving image edit keeps its original even when the edited copy is still private or trashed.
    $query = $database->prepare("SELECT 1 FROM media_assets WHERE site_id=:site AND "
        . "CASE WHEN json_valid(metadata_json) THEN json_extract(metadata_json, '$.imageEdit.source_media_id') END = :media LIMIT 1");
    $query->execute(['site'=>$site, 'media'=>$id]);
    if ($query->fetchColumn() !== false) {
        throw new SplitMediaIntegrityException('Eine digitale Bildbearbeitung verweist auf dieses Original.');
    }
    foreach (splitUploadedMediaAssets(splitRuntimeRoot(), $site) as $candidate) {
        if ((splitImageEditProvenance($candidate)['source_media_id'] ?? null) === $id) {
            throw new SplitMediaIntegrityException('Eine digitale Bildbearbeitung verweist auf dieses Original.');
        }
    }
    $rights = splitRightsRead();
    foreach ($rights['requests'] ?? [] as $request) {
        if (($request['linked_media_id'] ?? '') === $id) {
            throw new SplitMediaIntegrityException('Eine Rechteanfrage verweist auf das Medium.');
        }
    }
    $organization = splitMediaOrganizationDatabase(false);
    if ($organization !== null) {
        $query = $organization->prepare('SELECT 1 FROM media_organization WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $id]);
        if ($query->fetchColumn() !== false) {
            throw new SplitMediaIntegrityException('Für das Medium bestehen Organisationsdaten.');
        }
        if ((int) $organization->query('PRAGMA user_version')->fetchColumn() === 2) {
            $query = $organization->prepare('SELECT 1 FROM media_archive WHERE site_id = :site AND media_id = :media');
            $query->execute(['site' => $site, 'media' => $id]);
            if ($query->fetchColumn() !== false) {
                throw new SplitMediaIntegrityException('Das Medium besitzt eine Archivmarkierung.');
            }
        }
    }
    if (splitMediaReview($site, $id) !== null || splitMediaReviewWasRequested($site, $id)) {
        throw new SplitMediaIntegrityException('Für das Medium besteht ein Rechte- oder Metadatenprüfstand.');
    }
}

function purgeCheckedFile(string $directory, string $name): string
{
    $path = $directory . DIRECTORY_SEPARATOR . $name;
    clearstatcache(true, $path);
    $resolved = realpath($path);
    if (is_link($path) || $resolved === false || !is_file($path) || !is_readable($path)
        || (PHP_OS_FAMILY === 'Windows' ? strcasecmp($resolved, $path) !== 0 : $resolved !== $path)) {
        throw new SplitMediaIntegrityException('Eine Löschdatei ist nicht lesbar oder eine Verknüpfung.');
    }
    $stat = stat($path);
    if ($stat === false || (isset($stat['nlink']) && $stat['nlink'] > 1)) {
        throw new SplitMediaIntegrityException('Eine Löschdatei besitzt weitere Verknüpfungen oder ist nicht prüfbar.');
    }
    return $path;
}

$lock = null;
$oldMask = umask(0077);
try {
    $site = splitSiteInstance()['site_id'];
    $cms = splitCmsDatabase();
    $database = splitContentDatabase();
    $state = splitMediaPath($root, 'private/state');
    $lockPath = $state . DIRECTORY_SEPARATOR . 'media-purge-' . $id . '.lock';
    if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) {
        throw new SplitMediaIntegrityException('Die Löschsperre ist ungültig.');
    }
    $lock = fopen($lockPath, 'c+b');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new SplitMediaIntegrityException('Eine Löschung dieses Mediums läuft bereits.');
    }
    $uploads = splitMediaPath($root, 'content-data/content/cms/uploads');
    $normal = $uploads . DIRECTORY_SEPARATOR . $id;
    $staged = $uploads . DIRECTORY_SEPARATOR . '.purge-' . $id;
    $normalExists = file_exists($normal) || is_link($normal);
    $stagedExists = file_exists($staged) || is_link($staged);
    if (($normalExists && (is_link($normal) || !is_dir($normal)))
        || ($stagedExists && (is_link($staged) || !is_dir($staged))) || ($normalExists && $stagedExists)) {
        throw new SplitMediaIntegrityException('Das Upload- oder Löschverzeichnis ist ungültig.');
    }

    $query = $database->prepare('SELECT status, deleted, storage_key, media_type, mime_type, checksum FROM media_assets '
        . 'WHERE site_id = :site AND media_id = :media');
    $query->execute(['site' => $site, 'media' => $id]);
    $row = $query->fetch();
    $query->closeCursor();
    $removed = purgeAuditExists($cms, $site, $id, 'media.purge.files_removed');
    if (!is_array($row)) {
        if (!$removed || $normalExists || $stagedExists
            || !purgeAuditExists($cms, $site, $id, 'media.upload.completed')
            || !purgeAuditExists($cms, $site, $id, 'media.purge.requested')) {
            throw new SplitMediaIntegrityException('Der Löschstand ist nicht eindeutig oder das Medium fehlt.');
        }
        purgeAssertNoReferences($database, $site, $id);
        $query = $database->prepare('SELECT 1 FROM media_files WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $id]);
        if ($query->fetchColumn() !== false) {
            throw new SplitMediaIntegrityException('Für das gelöschte Medium bestehen noch Dateidatensätze.');
        }
        if ($mode === '--apply' && !purgeAuditExists($cms, $site, $id, 'media.purge.completed')) {
            splitRecordAudit($cms, $site, null, 'media.purge.completed', 'media_asset', $id,
                ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
        }
        echo json_encode(['status' => 'already_removed', 'media_id' => $id], JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
    if (!in_array($row['status'], ['trashed', 'purging'], true) || (int) $row['deleted'] !== 1
        || $row['storage_key'] !== $id || !purgeAuditExists($cms, $site, $id, 'media.upload.completed')) {
        throw new SplitMediaIntegrityException('Nur protokollierte Uploads im Papierkorb können endgültig gelöscht werden.');
    }
    if (($stagedExists && $row['status'] !== 'purging')
        || ($removed && $normalExists)
        || (!$normalExists && !$stagedExists && ($row['status'] !== 'purging' || !$removed))
        || ($row['status'] === 'purging' && !purgeAuditExists($cms, $site, $id, 'media.purge.requested'))) {
        throw new SplitMediaIntegrityException('Der Löschstand ist unvollständig oder widersprüchlich.');
    }
    purgeAssertNoReferences($database, $site, $id);
    $query = $database->prepare('SELECT file_id, variant_key, storage_key, mime_type, byte_size, checksum '
        . 'FROM media_files WHERE site_id = :site AND media_id = :media');
    $query->execute(['site' => $site, 'media' => $id]);
    $files = $query->fetchAll();
    $query->closeCursor();
    $extensions = splitUploadMediaExtensions();
    if (count($files) !== 1 || !isset($extensions[$row['mime_type']])
        || $row['media_type'] !== splitUploadMediaType($row['mime_type'])) {
        throw new SplitMediaIntegrityException('Der Upload besitzt unerwartete oder fehlende Dateidatensätze.');
    }
    $file = $files[0];
    $name = 'original.' . $extensions[$row['mime_type']];
    $storage = 'uploads/' . $id . '/' . $name;
    if ($file['variant_key'] !== 'original' || $file['storage_key'] !== $storage
        || $file['file_id'] !== hash('sha256', $id . "\0" . $storage)
        || $file['mime_type'] !== $row['mime_type'] || $file['checksum'] !== $row['checksum']
        || preg_match('/\A[a-f0-9]{64}\z/D', $file['checksum']) !== 1
        || (int) $file['byte_size'] < 1 || (int) $file['byte_size'] > SPLIT_MEDIA_PREVIEW_LIMIT) {
        throw new SplitMediaIntegrityException('Die Upload-Dateidaten sind widersprüchlich.');
    }
    $directory = $normalExists ? $normal : ($stagedExists ? $staged : null);
    if ($directory !== null) {
        $directory = splitMediaPath($root, 'content-data/content/cms/uploads/'
            . ($stagedExists ? '.purge-' : '') . $id);
        $entries = scandir($directory);
        if ($entries === false || array_diff($entries, ['.', '..', 'asset.json', $name]) !== []) {
            throw new SplitMediaIntegrityException('Das Upload-Verzeichnis enthält unerwartete Dateien.');
        }
        $hasMetadata = in_array('asset.json', $entries, true);
        $hasOriginal = in_array($name, $entries, true);
        if (($normalExists && (!$hasMetadata || !$hasOriginal)) || ($hasOriginal && !$hasMetadata)) {
            throw new SplitMediaIntegrityException('Die Upload-Dateien sind unvollständig.');
        }
        if ($removed && ($hasMetadata || $hasOriginal)) {
            throw new SplitMediaIntegrityException('Protokollierte Löschung und Upload-Dateien widersprechen sich.');
        }
        if ($hasMetadata) {
            purgeCheckedFile($directory, 'asset.json');
            $asset = splitUploadedMediaAssetFromDirectory($root, $site, $id, $stagedExists);
            $original = $asset['files'][0];
            if ($original['path'] !== $storage || $original['mime_type'] !== $file['mime_type']
                || $original['byte_size'] !== (int) $file['byte_size'] || $original['sha256'] !== $file['checksum']) {
                throw new SplitMediaIntegrityException('Upload-Metadaten und Datenbank widersprechen sich.');
            }
        }
        if ($hasOriginal) {
            $path = purgeCheckedFile($directory, $name);
            if (filesize($path) !== (int) $file['byte_size']
                || !hash_equals($file['checksum'], hash_file('sha256', $path) ?: '')) {
                throw new SplitMediaIntegrityException('Die Upload-Datei stimmt nicht mit ihrem Prüfwert überein.');
            }
        }
    }
    if ($mode === '--dry-run') {
        echo json_encode(['status' => 'eligible', 'media_id' => $id, 'resume' => $row['status'] === 'purging'],
            JSON_THROW_ON_ERROR) . "\n";
        exit(0);
    }
    if ($row['status'] === 'trashed') {
        $database->exec('BEGIN IMMEDIATE');
        try {
            purgeAssertNoReferences($database, $site, $id);
            splitRecordAudit($cms, $site, null, 'media.purge.requested', 'media_asset', $id,
                ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
            $query = $database->prepare("UPDATE media_assets SET status = 'purging' "
                . "WHERE site_id = :site AND media_id = :media AND status = 'trashed' AND deleted = 1");
            $query->execute(['site' => $site, 'media' => $id]);
            if ($query->rowCount() !== 1) {
                throw new SplitMediaIntegrityException('Der Medienstatus wurde zwischenzeitlich geändert.');
            }
            $database->exec('COMMIT');
        } catch (Throwable $error) {
            $database->exec('ROLLBACK');
            throw $error;
        }
    }
    if ($normalExists) {
        if (!rename($normal, $staged)) {
            throw new SplitMediaIntegrityException('Das Upload-Verzeichnis konnte nicht für die Löschung vorgemerkt werden.');
        }
        $stagedExists = true;
    }
    if ($stagedExists) {
        $directory = splitMediaPath($root, 'content-data/content/cms/uploads/.purge-' . $id);
        foreach ([$name, 'asset.json'] as $entry) {
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            if (file_exists($path) || is_link($path)) {
                purgeCheckedFile($directory, $entry);
                if (!unlink($path)) {
                    throw new SplitMediaIntegrityException('Eine Upload-Datei konnte nicht gelöscht werden.');
                }
            }
        }
        $entries = scandir($directory);
        if ($entries === false || array_diff($entries, ['.', '..']) !== []) {
            throw new SplitMediaIntegrityException('Das Löschverzeichnis ist nicht leer.');
        }
        if (!$removed) {
            splitRecordAudit($cms, $site, null, 'media.purge.files_removed', 'media_asset', $id,
                ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
        }
        if (!rmdir($directory)) {
            throw new SplitMediaIntegrityException('Das leere Löschverzeichnis konnte nicht entfernt werden.');
        }
    }
    $database->exec('BEGIN IMMEDIATE');
    try {
        purgeAssertNoReferences($database, $site, $id);
        $query = $database->prepare('DELETE FROM media_files WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $id]);
        if ($query->rowCount() !== 1) {
            throw new SplitMediaIntegrityException('Der Upload-Dateidatensatz wurde zwischenzeitlich geändert.');
        }
        $query = $database->prepare("DELETE FROM media_assets WHERE site_id = :site AND media_id = :media "
            . "AND status = 'purging' AND deleted = 1");
        $query->execute(['site' => $site, 'media' => $id]);
        if ($query->rowCount() !== 1) {
            throw new SplitMediaIntegrityException('Der Medienstatus wurde zwischenzeitlich geändert.');
        }
        $database->exec('COMMIT');
    } catch (Throwable $error) {
        $database->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $site, null, 'media.purge.completed', 'media_asset', $id,
        ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
    echo json_encode(['status' => 'removed', 'media_id' => $id], JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Medienlöschung abgebrochen: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    if (is_resource($lock)) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    umask($oldMask);
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}
