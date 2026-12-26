<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'redirects.php';

function splitRedirectPublishedSlugIsSafe(mixed $slug): bool
{
    return is_string($slug) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) === 1;
}

function splitRedirectSource(string $path): string
{
    $normalized = \HybridCms\Redirects\sourceKey($path);
    if ($normalized === '' || in_array($normalized, ['/', '/index.php'], true)
        || preg_match('~\A/(?:assets|admin|login|logout|media|api|health|theme)(?:/|\.|$)~i', $normalized) === 1) {
        throw new InvalidArgumentException('Die alte Adresse ist ungültig oder reserviert.');
    }
    return $normalized;
}

function splitSetRedirectTarget(
    string $redirectId,
    ?string $targetId,
    string $expectedStatus,
    ?string $expectedTarget,
    string $actorId
): void {
    if (preg_match('/\A[a-f0-9]{32}\z/D', $redirectId) !== 1
        || ($targetId !== null && preg_match('/\A[a-f0-9]{32}\z/D', $targetId) !== 1)
        || !in_array($expectedStatus, ['unresolved', 'resolved'], true)
        || ($expectedTarget !== null && preg_match('/\A[a-f0-9]{32}\z/D', $expectedTarget) !== 1)) {
        throw new InvalidArgumentException('Ungültige Weiterleitungsangaben.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $database = splitContentDatabase();
    $database->beginTransaction();
    try {
        $query = $database->prepare(
            'SELECT old_path, resolution_status, target_content_id FROM content_redirects '
            . 'WHERE site_id = :site AND redirect_id = :id'
        );
        $query->execute(['site' => $siteId, 'id' => $redirectId]);
        $entry = $query->fetch();
        if (!is_array($entry)) {
            throw new InvalidArgumentException('Die Weiterleitung wurde nicht gefunden.');
        }
        if ($entry['resolution_status'] !== $expectedStatus || $entry['target_content_id'] !== $expectedTarget) {
            throw new InvalidArgumentException('Die Weiterleitung wurde geändert. Bitte neu laden.');
        }
        if ($targetId !== null) {
            $source = splitRedirectSource($entry['old_path']);
            $target = $database->prepare(
                'SELECT 1 FROM content_items WHERE site_id = :site AND content_id = :id AND deleted_at IS NULL'
            );
            $target->execute(['site' => $siteId, 'id' => $targetId]);
            if ($target->fetchColumn() === false) {
                throw new InvalidArgumentException('Der Zielinhalt wurde nicht gefunden.');
            }
            $other = $database->prepare(
                "SELECT redirect_id, old_path FROM content_redirects WHERE site_id = :site "
                . "AND resolution_status = 'resolved' AND redirect_id <> :id"
            );
            $other->execute(['site' => $siteId, 'id' => $redirectId]);
            foreach ($other->fetchAll() as $row) {
                if (splitRedirectSource($row['old_path']) === $source) {
                    throw new InvalidArgumentException('Für diese alte Adresse existiert bereits eine aktive Zuordnung.');
                }
            }
        }
        $newStatus = $targetId === null ? 'unresolved' : 'resolved';
        if ($entry['resolution_status'] === $newStatus && $entry['target_content_id'] === $targetId) {
            $database->commit();
            return;
        }
        splitRecordAudit($cms, $siteId, $actorId, 'redirect.change_requested', 'content_redirect', $redirectId,
            ['target_content_id' => $targetId], gmdate('Y-m-d\TH:i:s\Z'));
        $update = $database->prepare(
            'UPDATE content_redirects SET resolution_status = :status, target_content_id = :target '
            . 'WHERE site_id = :site AND redirect_id = :id'
        );
        $update->execute(['status' => $newStatus, 'target' => $targetId, 'site' => $siteId, 'id' => $redirectId]);
        $database->commit();
        splitRecordAudit($cms, $siteId, $actorId, 'redirect.changed', 'content_redirect', $redirectId,
            ['target_content_id' => $targetId], gmdate('Y-m-d\TH:i:s\Z'));
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}

function splitRedirectTarget(string $requestPath): ?string
{
    try {
        $source = splitRedirectSource($requestPath);
    } catch (InvalidArgumentException) {
        return null;
    }
    $database = splitContentDatabase();
    $query = $database->prepare(
        "SELECT r.old_path, r.target_content_id FROM content_redirects r "
        . "JOIN content_items i ON i.site_id = r.site_id AND i.content_id = r.target_content_id "
        . "WHERE r.site_id = :site AND r.resolution_status = 'resolved' AND i.deleted_at IS NULL"
    );
    $query->execute(['site' => splitSiteConfig()['site_id']]);
    $targetId = null;
    foreach ($query->fetchAll() as $row) {
        if (splitRedirectSource($row['old_path']) === $source) {
            if ($targetId !== null) {
                throw new SplitRuntimeException('Mehrdeutige aktive Weiterleitung.');
            }
            $targetId = $row['target_content_id'];
        }
    }
    if ($targetId === null) {
        return null;
    }
    $pages = splitPublishedPages();
    $slug = null;
    foreach ($pages as $page) {
        if ($page['content_id'] === $targetId) {
            $slug = $page['slug'];
        }
    }
    if (!splitRedirectPublishedSlugIsSafe($slug)) {
        return null;
    }
    foreach ($pages as $page) {
        if ($page['slug'] === $slug && $page['content_id'] !== $targetId) {
            throw new SplitRuntimeException('Mehrdeutige öffentliche Zieladresse.');
        }
    }
    return $slug;
}
