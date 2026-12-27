<?php
declare(strict_types=1);

function splitEditorAutosaveDatabase(bool $create): ?PDO
{
    $state = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'private' . DIRECTORY_SEPARATOR . 'state';
    $path = $state . DIRECTORY_SEPARATOR . 'editor-autosave.sqlite';
    if (is_link($state) || !is_dir($state) || is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new SplitRuntimeException('Die serverseitige Editor-Sicherung ist nicht verfügbar.');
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
    $schema = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($schema === 0 && $create) {
        $db->exec('BEGIN IMMEDIATE');
        try {
            $schema = (int) $db->query('PRAGMA user_version')->fetchColumn();
            if ($schema === 0) {
                if ((int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn() !== 0) {
                    throw new SplitRuntimeException('Die Datenbank der Editor-Sicherung ist ungültig.');
                }
                $db->exec('CREATE TABLE editor_autosaves (site_id TEXT NOT NULL, user_id TEXT NOT NULL, role_key TEXT NOT NULL, '
                    . 'content_id TEXT NOT NULL, version_no INTEGER NOT NULL, snapshot_json TEXT NOT NULL, '
                    . 'revision TEXT NOT NULL, updated_at TEXT NOT NULL, '
                    . 'PRIMARY KEY (site_id, user_id, role_key, content_id)); PRAGMA user_version = 1');
                $schema = 1;
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    if ($schema !== 1) {
        throw new SplitRuntimeException('Die Version der Editor-Sicherung wird nicht unterstützt.');
    }
    return $db;
}

function splitValidateEditorSnapshot(string $json, int $version): void
{
    if (strlen($json) > 524288 || !mb_check_encoding($json, 'UTF-8')) {
        throw new InvalidArgumentException('Die Editor-Sicherung ist ungültig oder zu groß.');
    }
    try {
        $snapshot = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Die Editor-Sicherung enthält ungültiges JSON.');
    }
    if (!is_array($snapshot) || array_keys($snapshot) !== ['version', 'fields']
        || $snapshot['version'] !== (string) $version || !is_array($snapshot['fields'])
        || !array_is_list($snapshot['fields']) || count($snapshot['fields']) > 500) {
        throw new InvalidArgumentException('Die Editor-Sicherung hat ein ungültiges Format.');
    }
    foreach ($snapshot['fields'] as $field) {
        if (!is_array($field) || array_keys($field) !== ['name', 'kind', 'value']
            || !is_string($field['name']) || strlen($field['name']) > 128
            || preg_match('/\A[a-zA-Z0-9_\[\]-]+\z/D', $field['name']) !== 1
            || !is_string($field['kind'])
            || !in_array($field['kind'], ['text', 'search', 'url', 'number', 'date', 'textarea',
                'select-one', 'multiple', 'checkbox', 'radio'], true)) {
            throw new InvalidArgumentException('Ein Feld der Editor-Sicherung ist ungültig.');
        }
        $value = $field['value'];
        if ($field['kind'] === 'multiple') {
            if (!is_array($value) || !array_is_list($value) || count($value) > 500) {
                throw new InvalidArgumentException('Eine Mehrfachauswahl ist ungültig.');
            }
            foreach ($value as $item) {
                if (!is_string($item) || strlen($item) > 20000) {
                    throw new InvalidArgumentException('Eine Mehrfachauswahl ist ungültig.');
                }
            }
        } elseif (in_array($field['kind'], ['checkbox', 'radio'], true)) {
            if (!is_bool($value)) {
                throw new InvalidArgumentException('Ein Auswahlwert ist ungültig.');
            }
        } elseif (!is_string($value) || strlen($value) > 200000) {
            throw new InvalidArgumentException('Ein Textwert der Editor-Sicherung ist ungültig.');
        }
    }
}

function splitEditorAutosave(string $contentId, array $user, string $action, ?int $version = null,
    string $snapshot = '', string $expectedRevision = ''): ?array
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || !in_array($user['role_key'] ?? null, ['admin', 'editor'], true)
        || !in_array($action, ['read', 'save', 'delete'], true)
        || ($expectedRevision !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $expectedRevision) !== 1)) {
        throw new InvalidArgumentException('Die Editor-Sicherung ist ungültig.');
    }
    $site = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $site, $user['user_id']);
    if ($action !== 'delete') {
        $content = splitContentDatabase();
        $query = $content->prepare('SELECT v.version_no, v.lifecycle FROM content_versions v '
            . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id = :site AND v.content_id = :content ORDER BY v.version_no DESC LIMIT 1');
        $query->execute(['site' => $site, 'content' => $contentId]);
        $latest = $query->fetch();
        $query->closeCursor();
        if (!is_array($latest) || !in_array($latest['lifecycle'], ['draft', 'published'], true)) {
            throw new InvalidArgumentException('Der Inhalt ist nicht für die Editor-Sicherung verfügbar.');
        }
    }
    if ($action === 'save') {
        if ($version === null || $version < 1 || $version > 2147483647 || (int) $latest['version_no'] !== $version) {
            throw new InvalidArgumentException('Die gespeicherte Fassung wurde geändert. Bitte neu laden.');
        }
        splitValidateEditorSnapshot($snapshot, $version);
    }
    $db = splitEditorAutosaveDatabase($action === 'save');
    if ($db === null) {
        return null;
    }
    $parameters = ['site' => $site, 'user' => $user['user_id'], 'role' => $user['role_key'], 'content' => $contentId];
    if ($action === 'read') {
        $read = $db->prepare('SELECT version_no, snapshot_json, revision, updated_at FROM editor_autosaves '
            . 'WHERE site_id = :site AND user_id = :user AND role_key = :role AND content_id = :content');
        $read->execute($parameters);
        $row = $read->fetch();
        return is_array($row) ? $row : null;
    }
    $db->exec('BEGIN IMMEDIATE');
    try {
        $read = $db->prepare('SELECT revision FROM editor_autosaves '
            . 'WHERE site_id = :site AND user_id = :user AND role_key = :role AND content_id = :content');
        $read->execute($parameters);
        $current = $read->fetchColumn();
        $read->closeCursor();
        if (($current === false ? '' : $current) !== $expectedRevision) {
            throw new InvalidArgumentException('Die Editor-Sicherung wurde zwischenzeitlich geändert. Bitte neu laden.');
        }
        if ($action === 'delete') {
            if ($current === false) {
                throw new InvalidArgumentException('Die Editor-Sicherung ist nicht mehr vorhanden.');
            }
            $delete = $db->prepare('DELETE FROM editor_autosaves '
                . 'WHERE site_id = :site AND user_id = :user AND role_key = :role AND content_id = :content');
            $delete->execute($parameters);
            $result = null;
        } else {
            if ($current === false) {
                $count = $db->prepare('SELECT COUNT(*) FROM editor_autosaves WHERE site_id = :site AND user_id = :user AND role_key = :role');
                $count->execute(['site' => $site, 'user' => $user['user_id'], 'role' => $user['role_key']]);
                if ((int) $count->fetchColumn() >= 100) {
                    throw new InvalidArgumentException('Das Limit von 100 Editor-Sicherungen ist erreicht. Bitte vorhandene Sicherungen löschen.');
                }
            }
            $revision = bin2hex(random_bytes(16));
            $now = gmdate('Y-m-d\TH:i:s\Z');
            $save = $db->prepare('INSERT INTO editor_autosaves '
                . '(site_id, user_id, role_key, content_id, version_no, snapshot_json, revision, updated_at) '
                . 'VALUES (:site, :user, :role, :content, :version, :snapshot, :revision, :updated) '
                . 'ON CONFLICT(site_id, user_id, role_key, content_id) DO UPDATE SET '
                . 'version_no = excluded.version_no, snapshot_json = excluded.snapshot_json, '
                . 'revision = excluded.revision, updated_at = excluded.updated_at');
            $save->execute($parameters + ['version' => $version, 'snapshot' => $snapshot,
                'revision' => $revision, 'updated' => $now]);
            $result = ['revision' => $revision, 'updated_at' => $now];
        }
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}
