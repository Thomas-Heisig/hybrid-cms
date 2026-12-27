<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'content-update.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-private-config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'redirects.php';

function splitContentUpdateSource(): ?array
{
    $path = splitPrivateConfigFile('content-update-source.json');
    if ($path === null) {
        return null;
    }
    $bytes = file_get_contents($path, false, null, 0, 4097);
    if (!is_string($bytes) || strlen($bytes) > 4096) {
        throw new InvalidArgumentException('Die Inhaltsupdate-Quelle ist nicht lesbar oder zu groß.');
    }
    try {
        $source = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new InvalidArgumentException('Die Inhaltsupdate-Quelle enthält ungültiges JSON.', 0, $error);
    }
    if (!is_array($source)) {
        throw new InvalidArgumentException('Die Inhaltsupdate-Quelle ist ungültig.');
    }
    return \HybridCms\ContentUpdate\source($source);
}

function splitContentUpdateEntries(string $bytes, PDO $database, string $siteId): array
{
    $entries = \HybridCms\ContentUpdate\decode($bytes);
    $roles = splitContentRoles($database, $siteId);
    foreach ($entries as $entry) {
        if (strlen(trim($entry['excerpt'])) > 500) {
            throw new InvalidArgumentException('Ein Kurztext überschreitet die Grenze von 500 Bytes.');
        }
        if (!in_array($entry['type'], $roles, true)) {
            throw new InvalidArgumentException('Ein Inhaltstyp ist in dieser Website nicht verfügbar: ' . $entry['type']);
        }
    }
    return $entries;
}

function splitContentUpdateReservedSlugs(PDO $database, string $siteId): array
{
    $reserved = [];
    $query = $database->prepare('SELECT slug FROM content_versions WHERE site_id = :site');
    $query->execute(['site' => $siteId]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $slug) {
        if (is_string($slug)) {
            $reserved[strtolower(trim($slug))] = true;
        }
    }
    $query = $database->prepare('SELECT snapshot_json FROM content_working_drafts WHERE site_id = :site');
    $query->execute(['site' => $siteId]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $snapshot) {
        $decoded = json_decode($snapshot, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new SplitRuntimeException('Ein Altentwurf kann nicht auf reservierte Adressen geprüft werden.');
        }
        if (is_string($decoded['slug'] ?? null) && $decoded['slug'] !== '') {
            $reserved[strtolower(trim($decoded['slug']))] = true;
        }
    }
    $query = $database->prepare('SELECT old_path FROM content_redirects WHERE site_id = :site');
    $query->execute(['site' => $siteId]);
    foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $path) {
        if (is_string($path)) {
            $source = \HybridCms\Redirects\sourceKey($path);
            if (preg_match('~\A/(?:\?seite=)?([a-z0-9]+(?:-[a-z0-9]+)*)\z~D', $source, $match) === 1) {
                $reserved[$match[1]] = true;
            }
        }
    }
    return $reserved;
}

function splitApplyContentUpdate(string $bytes, string $actorId): array
{
    $site = splitSiteConfig();
    $database = splitContentDatabase();
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $site['site_id'], $actorId);
    $entries = splitContentUpdateEntries($bytes, $database, $site['site_id']);
    $digest = hash('sha256', $bytes);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    splitRecordAudit($cms, $site['site_id'], $actorId, 'content_update.apply_requested',
        'content_update', $digest, ['entries' => count($entries)], $now);
    $database->beginTransaction();
    try {
        $reserved = splitContentUpdateReservedSlugs($database, $site['site_id']);
        $item = $database->prepare(
            'INSERT INTO content_items (site_id, content_id, created_at, created_by) '
            . 'VALUES (:site, :content, :created, :actor)'
        );
        $version = $database->prepare(
            'INSERT INTO content_versions (site_id, version_id, content_id, version_no, role_key, template_key, '
            . 'title, slug, summary, language, body_format, body_json, metadata_json, lifecycle, schema_version, '
            . 'created_by, created_at) VALUES (:site, :version, :content, 1, :role, :template, :title, :slug, '
            . ':summary, :language, :format, :body, :metadata, :lifecycle, 1, :actor, :created)'
        );
        $created = [];
        $skipped = [];
        foreach ($entries as $entry) {
            if (isset($reserved[$entry['slug']])) {
                $skipped[] = $entry['slug'];
                continue;
            }
            $contentId = bin2hex(random_bytes(16));
            $versionId = bin2hex(random_bytes(16));
            $item->execute(['site' => $site['site_id'], 'content' => $contentId,
                'created' => $now, 'actor' => $actorId]);
            $summary = trim($entry['excerpt']);
            $version->execute([
                'site' => $site['site_id'], 'version' => $versionId, 'content' => $contentId,
                'role' => $entry['type'], 'template' => 'default', 'title' => trim($entry['title']),
                'slug' => $entry['slug'], 'summary' => $summary === '' ? null : $summary,
                'language' => $site['language'], 'format' => $entry['body_format'],
                'body' => json_encode($entry['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'metadata' => '{}', 'lifecycle' => 'draft', 'actor' => $actorId, 'created' => $now,
            ]);
            splitStoreContentFieldValues($database, $site['site_id'], $contentId, $versionId, $entry['type'], []);
            $created[] = $entry['slug'];
            $reserved[$entry['slug']] = true;
        }
        $database->commit();
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
    $reportSaved = true;
    try {
        splitRecordAudit($cms, $site['site_id'], $actorId, 'content_update.applied', 'content_update', $digest,
            ['created' => $created, 'skipped' => $skipped], gmdate('Y-m-d\TH:i:s\Z'));
    } catch (PDOException $error) {
        error_log('Content update completed but audit report could not be saved: ' . $error->getMessage());
        $reportSaved = false;
    }
    return ['created' => $created, 'skipped' => $skipped, 'report_saved' => $reportSaved];
}

function splitLastContentUpdateReport(): ?array
{
    $query = splitCmsDatabase()->prepare(
        "SELECT object_id, created_at, details_json FROM cms_audit_events "
        . "WHERE site_id = :site AND action = 'content_update.applied' ORDER BY rowid DESC LIMIT 1"
    );
    $query->execute(['site' => splitSiteConfig()['site_id']]);
    $row = $query->fetch();
    if (!is_array($row)) {
        return null;
    }
    $details = json_decode($row['details_json'], true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($details) || !is_string($row['object_id'])
        || preg_match('/\A[a-f0-9]{64}\z/D', $row['object_id']) !== 1) {
        throw new SplitRuntimeException('Der gespeicherte Inhaltsupdate-Bericht ist ungültig.');
    }
    if (is_int($details['created'] ?? null) && is_int($details['skipped'] ?? null)
        && $details['created'] >= 0 && $details['skipped'] >= 0) {
        return ['digest' => $row['object_id'], 'created_at' => $row['created_at'],
            'created_count' => $details['created'], 'skipped_count' => $details['skipped'],
            'created' => null, 'skipped' => null];
    }
    if (!is_array($details['created'] ?? null) || !array_is_list($details['created'])
        || !is_array($details['skipped'] ?? null) || !array_is_list($details['skipped'])) {
        throw new SplitRuntimeException('Der gespeicherte Inhaltsupdate-Bericht ist ungültig.');
    }
    foreach (array_merge($details['created'], $details['skipped']) as $slug) {
        if (!is_string($slug) || strlen($slug) > 100
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1) {
            throw new SplitRuntimeException('Der gespeicherte Inhaltsupdate-Bericht enthält ungültige Adressen.');
        }
    }
    return ['digest' => $row['object_id'], 'created_at' => $row['created_at'],
        'created_count' => count($details['created']), 'skipped_count' => count($details['skipped']),
        'created' => $details['created'], 'skipped' => $details['skipped']];
}
