<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('Dieses Werkzeug darf nur über die Kommandozeile ausgeführt werden.');
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$mode = $argv[2] ?? null;
if (count($argv) !== 3 || $root === false || !is_dir($root) || is_link($argv[1])
    || !in_array($mode, ['--dry-run', '--apply'], true)) {
    fwrite(STDERR, "Aufruf: php core/bin/recover-upload-media.php <Instanz-Root> --dry-run|--apply\n");
    exit(2);
}
$previousRoot = getenv('CMS_INSTANCE_ROOT');
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    $site = splitSiteInstance();
    $cms = splitCmsDatabase();
    $database = splitContentDatabase();
    $pendingPurges = $database->prepare("SELECT COUNT(*) FROM media_assets WHERE site_id = :site AND status = 'purging'");
    $pendingPurges->execute(['site' => $site['site_id']]);
    if ((int) $pendingPurges->fetchColumn() > 0 || splitPendingMediaPurgeCount($root) > 0) {
        throw new SplitMediaIntegrityException('Eine Medienlöschung ist unvollständig und muss zuerst geprüft werden.');
    }
    $assets = splitUploadedMediaAssets($root, $site['site_id']);
    $byId = array_column($assets, null, 'asset_key');
    $completed = $cms->prepare(
        "SELECT DISTINCT object_id FROM cms_audit_events WHERE site_id = :site AND object_type = 'media_asset' "
        . "AND action = 'media.upload.completed'"
    );
    $completed->execute(['site' => $site['site_id']]);
    $removed = $cms->prepare(
        "SELECT 1 FROM cms_audit_events WHERE site_id = :site AND object_type = 'media_asset' "
        . "AND object_id = :media AND action = 'media.purge.files_removed' LIMIT 1"
    );
    $remaining = $database->prepare('SELECT 1 FROM media_assets WHERE site_id = :site AND media_id = :media '
        . 'UNION ALL SELECT 1 FROM media_files WHERE site_id = :site_files AND media_id = :media_files LIMIT 1');
    foreach ($completed->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (!is_string($id)) {
            throw new SplitMediaIntegrityException('Ein protokollierter Upload oder seine Metadaten fehlen.');
        }
        $removed->execute(['site' => $site['site_id'], 'media' => $id]);
        $purged = $removed->fetchColumn() !== false;
        $removed->closeCursor();
        if ($purged) {
            $remaining->execute(['site' => $site['site_id'], 'media' => $id,
                'site_files' => $site['site_id'], 'media_files' => $id]);
            $hasRecord = $remaining->fetchColumn() !== false;
            $remaining->closeCursor();
            if (isset($byId[$id]) || $hasRecord) {
                throw new SplitMediaIntegrityException('Ein gelöschter Upload ist weiterhin vorhanden.');
            }
        } elseif (!isset($byId[$id])) {
            throw new SplitMediaIntegrityException('Ein protokollierter Upload oder seine Metadaten fehlen.');
        }
    }
    $completed->closeCursor();
    if ($mode === '--apply') {
        splitRecordAudit($cms, $site['site_id'], null, 'media.upload_recovery.requested', 'media_recovery',
            $site['site_id'], ['origin' => 'cli'], gmdate('Y-m-d\TH:i:s\Z'));
        $database->beginTransaction();
    }
    try {
        $existing = $database->prepare(
            'SELECT storage_key, media_type, mime_type,source_url,metadata_json FROM media_assets WHERE site_id = :site AND media_id = :media'
        );
        $files = $database->prepare(
            "SELECT file_id, storage_key, mime_type, byte_size, checksum FROM media_files "
            . "WHERE site_id = :site AND media_id = :media AND variant_key = 'original'"
        );
        $update = $database->prepare(
            'UPDATE media_assets SET title = :title, alt_text = :alt_text, creator = :creator, license = :license '
            . 'WHERE site_id = :site AND media_id = :media'
        );
        $restoreProvenance=$database->prepare('UPDATE media_assets SET source_url=:source,metadata_json=:metadata '
            .'WHERE site_id=:site AND media_id=:media');
        $counts = [
            'uploads' => count($assets), 'restore' => 0, 'already_present' => 0,
            'pending' => splitPendingMediaUploadCount($root),
        ];
        foreach ($assets as $asset) {
            $id = $asset['asset_key'];
            $file = $asset['files'][0];
            $bytes = splitReadVerifiedMediaFile($root, $file);
            if (splitValidateUploadedMedia($bytes) !== $file['mime_type']) {
                throw new SplitMediaIntegrityException('Der Dateityp eines Uploads stimmt nicht überein.');
            }
            $review = splitMediaReview($site['site_id'], $id);
            if ($review === null && splitMediaReviewWasRequested($site['site_id'], $id)) {
                throw new SplitMediaIntegrityException('Ein protokollierter Rechteprüfstand fehlt.');
            }
            if ($review !== null && $review['catalog_snapshot'] !== $asset) {
                throw new SplitMediaIntegrityException('Ein Rechteprüfstand stimmt nicht mit dem Upload überein.');
            }
            $existing->execute(['site' => $site['site_id'], 'media' => $id]);
            $row = $existing->fetch(PDO::FETCH_ASSOC);
            $existing->closeCursor();
            $files->execute(['site' => $site['site_id'], 'media' => $id]);
            $fileRows = $files->fetchAll(PDO::FETCH_ASSOC);
            $files->closeCursor();
            if (is_array($row)) {
                if ($row['storage_key'] !== $id || $row['media_type'] !== splitUploadMediaType($file['mime_type']) || $row['mime_type'] !== $file['mime_type']
                    || count($fileRows) !== 1 || $fileRows[0]['storage_key'] !== $file['path']
                    || $fileRows[0]['file_id'] !== hash('sha256', $id . "\0" . $file['path'])
                    || $fileRows[0]['mime_type'] !== $file['mime_type']
                    || (int) $fileRows[0]['byte_size'] !== $file['byte_size']
                    || $fileRows[0]['checksum'] !== $file['sha256']) {
                    throw new SplitMediaIntegrityException('Ein vorhandener Upload widerspricht der Datenbank.');
                }
                if(!splitMediaExtendedMetadataMatches($review['editorial_provenance']??null,$row))
                    throw new SplitMediaIntegrityException('Vorhandener redaktioneller Quellenprüfstand stimmt nicht mit der Datenbank überein.');
                $counts['already_present']++;
                continue;
            }
            if ($fileRows !== []) {
                throw new SplitMediaIntegrityException('Eine Upload-Datei besitzt keinen zugehörigen Mediendatensatz.');
            }
            if ($mode === '--apply') {
                splitInsertUploadedMedia($database, $site['site_id'], $asset);
                if ($review !== null && isset($review['editorial_metadata'])) {
                    $update->execute($review['editorial_metadata'] + ['site' => $site['site_id'], 'media' => $id]);
                    if ($update->rowCount() !== 1) {
                        throw new SplitMediaIntegrityException('Redaktionelle Upload-Metadaten konnten nicht wiederhergestellt werden.');
                    }
                }
                if(isset($review['editorial_provenance'])){
                    $provenance=$review['editorial_provenance'];
                    $original=json_encode($asset['legacy_record'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                    $restoreProvenance->execute(['source'=>$provenance['source_url'],
                        'metadata'=>splitMediaDescriptionJson($original,$provenance['description']),
                        'site'=>$site['site_id'],'media'=>$id]);
                    if($restoreProvenance->rowCount()!==1)
                        throw new SplitMediaIntegrityException('Redaktionelle Quellenangaben konnten nicht wiederhergestellt werden.');
                }
            }
            $counts['restore']++;
        }
        foreach ($assets as $asset) {
            $id = $asset['asset_key'];
            $file = $asset['files'][0];
            if (splitUploadedMediaAsset($root, $site['site_id'], $id) !== $asset
                || !hash_equals($file['sha256'], hash_file('sha256', splitMediaFilePath($root, $file['path'])) ?: '')) {
                throw new SplitMediaIntegrityException('Ein Upload wurde während der Prüfung verändert.');
            }
        }
        if ($mode === '--apply') {
            $database->commit();
        }
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
    if ($mode === '--apply') {
        splitRecordAudit($cms, $site['site_id'], null, 'media.upload_recovery.completed', 'media_recovery',
            $site['site_id'], ['origin' => 'cli'] + $counts, gmdate('Y-m-d\TH:i:s\Z'));
    }
    fwrite(STDOUT, json_encode(['mode' => $mode === '--apply' ? 'applied' : 'dry-run'] + $counts,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, 'Upload-Wiederherstellung abgebrochen: ' . $error->getMessage() . "\n");
    exit(1);
} finally {
    putenv($previousRoot === false ? 'CMS_INSTANCE_ROOT' : 'CMS_INSTANCE_ROOT=' . $previousRoot);
}
