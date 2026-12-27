<?php
declare(strict_types=1);

function splitContentTrashDatabase(bool $create): ?PDO
{
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $path = $state . DIRECTORY_SEPARATOR . 'content-trash.sqlite';
    if (is_link($state) || !is_dir($state) || is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new SplitRuntimeException('Der Inhaltspapierkorb ist nicht verfügbar.');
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
                    throw new SplitRuntimeException('Die Datenbank des Inhaltspapierkorbs ist ungültig.');
                }
                $db->exec('CREATE TABLE content_trash (site_id TEXT NOT NULL, content_id TEXT NOT NULL, '
                    . 'version_id TEXT NOT NULL, deleted_at TEXT NOT NULL, deleted_by TEXT NOT NULL, '
                    . 'PRIMARY KEY (site_id, content_id)); PRAGMA user_version = 1');
                $version = 1;
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    if ($version !== 1) {
        throw new SplitRuntimeException('Die Version des Inhaltspapierkorbs wird nicht unterstützt.');
    }
    return $db;
}

function splitAttachContentTrash(PDO $db, bool $create = true): bool
{
    $path = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state'
        . DIRECTORY_SEPARATOR . 'content-trash.sqlite';
    $attached = false;
    foreach ($db->query('PRAGMA database_list')->fetchAll() as $database) {
        if ($database['name'] === 'content_trash_db') {
            $attached = true;
            break;
        }
    }
    if (!$attached) {
        $trash = splitContentTrashDatabase($create);
        if ($trash === null) {
            return false;
        }
        $trash = null;
        $statement = $db->prepare('ATTACH DATABASE :path AS content_trash_db');
        $statement->execute(['path' => $path]);
    }
    $mainMode = strtolower((string) $db->query('PRAGMA main.journal_mode')->fetchColumn());
    $trashMode = strtolower((string) $db->query('PRAGMA content_trash_db.journal_mode')->fetchColumn());
    if (!in_array($mainMode, ['delete', 'truncate', 'persist'], true)
        || !in_array($trashMode, ['delete', 'truncate', 'persist'], true)) {
        throw new SplitRuntimeException('Der Inhaltspapierkorb benötigt transaktionale SQLite-Journaldateien ohne WAL.');
    }
    return true;
}

function splitSetContentTrash(string $contentId, int $expectedVersion, string $actor, bool $trash): void
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || $expectedVersion < 1 || $expectedVersion > ($trash ? 2147483646 : 2147483647)) {
        throw new InvalidArgumentException('Inhaltskennung oder Fassung ist ungültig.');
    }
    $site = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site, $actor);
    $db = splitContentDatabase();
    splitAttachContentTrash($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $query = $db->prepare('SELECT v.version_id, v.version_no, v.lifecycle, i.deleted_at, t.version_id AS trash_version, '
            . 't.deleted_at AS trash_time FROM content_items i JOIN content_versions v '
            . 'ON v.site_id = i.site_id AND v.content_id = i.content_id '
            . 'LEFT JOIN content_trash_db.content_trash t ON t.site_id = i.site_id AND t.content_id = i.content_id '
            . 'WHERE i.site_id = :site AND i.content_id = :content ORDER BY v.version_no DESC LIMIT 1');
        $query->execute(['site' => $site, 'content' => $contentId]);
        $latest = $query->fetch();
        $query->closeCursor();
        if (!is_array($latest) || (int) $latest['version_no'] !== $expectedVersion
            || ($trash && ($latest['deleted_at'] !== null || $latest['trash_version'] !== null
                || !in_array($latest['lifecycle'], ['draft', 'published', 'archived'], true)))
            || (!$trash && ($latest['deleted_at'] === null || $latest['trash_version'] !== $latest['version_id']
                || $latest['trash_time'] !== $latest['deleted_at'] || $latest['lifecycle'] !== 'archived'))) {
            throw new InvalidArgumentException('Der Inhalt wurde geändert oder ist nicht im erwarteten Zustand. Bitte neu laden.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $action = $trash ? 'content.trash' : 'content.restore_from_trash';
        $details = ['base_version_id' => $latest['version_id'], 'version_no' => $expectedVersion];
        splitRecordAudit($cms, $site, $actor, $action . '_requested', 'content', $contentId, $details, $now);
        if ($trash) {
            $versionId = bin2hex(random_bytes(16));
            splitInsertArchivedVersion($db, $site, $contentId, $latest['version_id'], $versionId,
                $expectedVersion + 1, $actor, $now);
            $insert = $db->prepare('INSERT INTO content_trash_db.content_trash '
                . '(site_id, content_id, version_id, deleted_at, deleted_by) VALUES (:site, :content, :version, :deleted, :actor)');
            $insert->execute(['site' => $site, 'content' => $contentId, 'version' => $versionId,
                'deleted' => $now, 'actor' => $actor]);
            $update = $db->prepare('UPDATE content_items SET deleted_at = :deleted '
                . 'WHERE site_id = :site AND content_id = :content AND deleted_at IS NULL');
            $update->execute(['deleted' => $now, 'site' => $site, 'content' => $contentId]);
        } else {
            $update = $db->prepare('UPDATE content_items SET deleted_at = NULL '
                . 'WHERE site_id = :site AND content_id = :content AND deleted_at = :deleted');
            $update->execute(['deleted' => $latest['deleted_at'], 'site' => $site, 'content' => $contentId]);
            $delete = $db->prepare('DELETE FROM content_trash_db.content_trash '
                . 'WHERE site_id = :site AND content_id = :content AND version_id = :version');
            $delete->execute(['site' => $site, 'content' => $contentId, 'version' => $latest['version_id']]);
            if ($delete->rowCount() !== 1) {
                throw new SplitRuntimeException('Die Papierkorbmarkierung konnte nicht entfernt werden.');
            }
        }
        if ($update->rowCount() !== 1) {
            throw new SplitRuntimeException('Der Inhaltsstatus konnte nicht geändert werden.');
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
    splitRecordAudit($cms, $site, $actor, $action, 'content', $contentId, $details, gmdate('Y-m-d\TH:i:s\Z'));
}
