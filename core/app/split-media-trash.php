<?php
declare(strict_types=1);

function splitSetUploadedMediaTrash(PDO $db, string $site, array $asset, string $actor, bool $trash): void
{
    $mediaId = $asset['asset_key'] ?? null;
    if ($site !== splitSiteConfig()['site_id'] || !is_string($mediaId)
        || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
        || ($asset['origin'] ?? null) !== 'upload' || ($asset['deleted'] ?? null) !== false) {
        throw new InvalidArgumentException('Nur reguläre Uploads können in den Medienpapierkorb verschoben werden.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $actor);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT status, deleted FROM media_assets WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $mediaId]);
        $current = $query->fetch();
        $query->closeCursor();
        if (!is_array($current) || $current['status'] !== ($trash ? 'active' : 'trashed')
            || (int) $current['deleted'] !== ($trash ? 0 : 1)) {
            throw new InvalidArgumentException('Der Medienstatus wurde geändert oder kann nicht bearbeitet werden.');
        }
        if ($trash) {
            $query = $db->prepare('SELECT 1 FROM content_media_usages WHERE site_id = :site AND media_id = :media LIMIT 1');
            $query->execute(['site' => $site, 'media' => $mediaId]);
            $used = $query->fetchColumn() !== false;
            $query->closeCursor();
            if ($used) {
                throw new InvalidArgumentException('Das Medium ist einer Fassung zugeordnet und kann nicht verschoben werden.');
            }
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $action = $trash ? 'media.trash' : 'media.restore';
        splitRecordAudit($cms, $site, $actor, $action . '_requested', 'media_asset', $mediaId, [], $now);
        $update = $db->prepare('UPDATE media_assets SET status = :status, deleted = :deleted, deleted_at = :deleted_at '
            . 'WHERE site_id = :site AND media_id = :media AND status = :previous AND deleted = :previous_deleted');
        $update->execute(['status' => $trash ? 'trashed' : 'active', 'deleted' => $trash ? 1 : 0,
            'deleted_at' => $trash ? $now : null, 'site' => $site, 'media' => $mediaId,
            'previous' => $trash ? 'active' : 'trashed', 'previous_deleted' => $trash ? 0 : 1]);
        if ($update->rowCount() !== 1) {
            throw new InvalidArgumentException('Der Medienstatus wurde zwischenzeitlich geändert.');
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $site, $actor, $action, 'media_asset', $mediaId, [], gmdate('Y-m-d\TH:i:s\Z'));
}
