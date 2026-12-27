<?php
declare(strict_types=1);

function splitMediaOrganizationDatabase(bool $create): ?PDO
{
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $path = $state . DIRECTORY_SEPARATOR . 'media-organization.sqlite';
    if (is_link($state) || !is_dir($state) || is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new SplitRuntimeException('Die Datenbank für die Medienorganisation ist nicht verfügbar.');
    }
    if (!file_exists($path) && !$create) {
        return null;
    }
    $mask = umask(0077);
    try {
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } finally {
        umask($mask);
    }
    $db->exec('PRAGMA busy_timeout = 5000');
    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version === 0 && $create) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
            if ($version === 0) {
                if ((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn() !== 0) {
                    throw new SplitRuntimeException('Die Datenbank für die Medienorganisation ist ungültig.');
                }
                $db->exec('CREATE TABLE media_organization (site_id TEXT NOT NULL, media_id TEXT NOT NULL, '
                    . 'folder TEXT NOT NULL, tags_json TEXT NOT NULL, revision TEXT NOT NULL, '
                    . 'PRIMARY KEY (site_id, media_id)); PRAGMA user_version = 1');
                $version = 1;
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    if ($version === 1 && $create) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
            if ($version === 1) {
                $db->exec('CREATE TABLE media_archive (site_id TEXT NOT NULL, media_id TEXT NOT NULL, '
                    . 'archived_at TEXT NOT NULL, archived_by TEXT NOT NULL, PRIMARY KEY (site_id, media_id)); '
                    . 'PRAGMA user_version = 2');
                $version = 2;
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    if (!in_array($version, [1, 2], true)) {
        throw new SplitRuntimeException('Die Version der Medienorganisation wird nicht unterstützt.');
    }
    return $db;
}

function splitArchivedMediaIds(string $site): array
{
    $db = splitMediaOrganizationDatabase(false);
    if ($db === null || (int) $db->query('PRAGMA user_version')->fetchColumn() === 1) {
        return [];
    }
    $query = $db->prepare('SELECT media_id FROM media_archive WHERE site_id = :site');
    $query->execute(['site' => $site]);
    return array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
}

function splitSetMediaArchived(PDO $content, string $site, array $asset, string $actor, bool $archive): void
{
    $id = $asset['asset_key'] ?? null;
    if ($site !== splitSiteConfig()['site_id'] || !is_string($id)
        || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1 || ($asset['deleted'] ?? null) !== false) {
        throw new InvalidArgumentException('Das Medium ist nicht verfügbar.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $actor);
    $db = splitMediaOrganizationDatabase(true);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $content->prepare('SELECT status, deleted FROM media_assets WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $id]);
        $current = $query->fetch();
        $query->closeCursor();
        $active = is_array($current) && $current['status'] === 'active' && (int) $current['deleted'] === 0;
        $trashed = is_array($current) && $current['status'] === 'trashed' && (int) $current['deleted'] === 1;
        if (!$active && !(!$archive && $trashed)) {
            throw new InvalidArgumentException('Der Medienstatus erlaubt diese Archivänderung nicht.');
        }
        $query = $db->prepare('SELECT 1 FROM media_archive WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $id]);
        $isArchived = $query->fetchColumn() !== false;
        $query->closeCursor();
        if ($isArchived === $archive) {
            throw new InvalidArgumentException('Der Archivstatus wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $action = $archive ? 'media.archive' : 'media.unarchive';
        splitRecordAudit($cms, $site, $actor, $action . '_requested', 'media_asset', $id, [], $now);
        if ($archive) {
            $query = $db->prepare('INSERT INTO media_archive (site_id, media_id, archived_at, archived_by) '
                . 'VALUES (:site, :media, :time, :actor)');
            $query->execute(['site' => $site, 'media' => $id, 'time' => $now, 'actor' => $actor]);
        } else {
            $query = $db->prepare('DELETE FROM media_archive WHERE site_id = :site AND media_id = :media');
            $query->execute(['site' => $site, 'media' => $id]);
        }
        if ($query->rowCount() !== 1) {
            throw new SplitRuntimeException('Der Archivstatus konnte nicht geändert werden.');
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $site, $actor, $action, 'media_asset', $id, [], gmdate('Y-m-d\TH:i:s\Z'));
}

function splitMediaOrganizations(string $site): array
{
    $db = splitMediaOrganizationDatabase(false);
    if ($db === null) {
        return [];
    }
    $query = $db->prepare('SELECT media_id, folder, tags_json, revision FROM media_organization WHERE site_id = :site');
    $query->execute(['site' => $site]);
    $items = [];
    foreach ($query->fetchAll() as $row) {
        $tags = json_decode($row['tags_json'], true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($tags) || !array_is_list($tags) || count($tags) > 10
            || array_filter($tags, static fn ($tag): bool => !is_string($tag)) !== []) {
            throw new SplitRuntimeException('Die Schlagwörter eines Mediums sind ungültig.');
        }
        $items[$row['media_id']] = ['folder' => $row['folder'], 'tags' => $tags, 'revision' => $row['revision']];
    }
    return $items;
}

function splitSaveMediaOrganization(string $site, string $mediaId, string $folder, string $tagText,
    string $expectedRevision, string $actor): void
{
    if ($site !== splitSiteConfig()['site_id'] || preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1
        || ($expectedRevision !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $expectedRevision) !== 1)
        || strlen($folder) > 128 || strlen($tagText) > 1000
        || !mb_check_encoding($folder . $tagText, 'UTF-8')) {
        throw new InvalidArgumentException('Medienorganisation oder erwarteter Stand ist ungültig.');
    }
    $folder = trim($folder);
    if (mb_strlen($folder, 'UTF-8') > 64 || preg_match('/[\x00-\x1f\x7f]/', $folder) === 1) {
        throw new InvalidArgumentException('Der Ordnername ist ungültig oder zu lang.');
    }
    $tags = [];
    foreach (explode(',', $tagText) as $tag) {
        $tag = trim($tag);
        if ($tag === '') {
            continue;
        }
        if (mb_strlen($tag, 'UTF-8') > 64 || preg_match('/[\x00-\x1f\x7f]/', $tag) === 1) {
            throw new InvalidArgumentException('Ein Schlagwort ist ungültig oder zu lang.');
        }
        $tags[mb_strtolower($tag, 'UTF-8')] = $tag;
    }
    if (count($tags) > 10) {
        throw new InvalidArgumentException('Ein Medium darf höchstens zehn Schlagwörter haben.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $actor);
    $db = splitMediaOrganizationDatabase(true);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT revision FROM media_organization WHERE site_id = :site AND media_id = :media');
        $query->execute(['site' => $site, 'media' => $mediaId]);
        $current = $query->fetchColumn();
        $query->closeCursor();
        if (($current === false ? '' : $current) !== $expectedRevision) {
            throw new InvalidArgumentException('Die Medienorganisation wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        $details = ['folder' => $folder, 'tags' => array_values($tags)];
        splitRecordAudit($cms, $site, $actor, 'media.organization_requested', 'media', $mediaId,
            $details, gmdate('Y-m-d\TH:i:s\Z'));
        $save = $db->prepare('INSERT INTO media_organization (site_id, media_id, folder, tags_json, revision) '
            . 'VALUES (:site, :media, :folder, :tags, :revision) ON CONFLICT(site_id, media_id) '
            . 'DO UPDATE SET folder = excluded.folder, tags_json = excluded.tags_json, revision = excluded.revision');
        $save->execute(['site' => $site, 'media' => $mediaId, 'folder' => $folder,
            'tags' => json_encode(array_values($tags), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'revision' => bin2hex(random_bytes(16))]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $site, $actor, 'media.organization_changed', 'media', $mediaId,
        $details, gmdate('Y-m-d\TH:i:s\Z'));
}
