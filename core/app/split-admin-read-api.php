<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-content-list.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-content-history.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-editorial-tasks.php';

function splitAdminReadApi(array $parameters, string $siteId, bool $includeSensitive): array
{
    $invalid = static fn(string $message): array => [400, ['error' => [
        'code' => 'invalid_request', 'message' => $message,
    ]]];
    $resource = $parameters['resource'] ?? null;
    if (!is_string($resource)
        || !in_array($resource, ['contents', 'versions', 'version', 'comparison', 'relations', 'evidence', 'tasks'], true)) {
        return $invalid('Die Ressource ist ungültig.');
    }
    $allowed = match ($resource) {
        'contents' => ['resource', 'q', 'page'],
        'versions' => ['resource', 'content_id', 'page'],
        'version' => ['resource', 'content_id', 'version_id'],
        'comparison' => ['resource', 'content_id', 'before_id', 'after_id'],
        'relations', 'evidence' => ['resource', 'content_id', 'page'],
        'tasks' => ['resource', 'status', 'page'],
    };
    if (array_diff(array_keys($parameters), $allowed) !== []) {
        return $invalid('Die Anfrage enthält unbekannte Parameter.');
    }
    $page = $parameters['page'] ?? '1';
    if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1) {
        return $invalid('Die Seitennummer ist ungültig.');
    }
    $database = splitContentDatabase();
    if ($resource === 'tasks') {
        if (!$includeSensitive) {
            return [403, ['error' => ['code' => 'forbidden', 'message' => 'Nur Admins dürfen Aufgaben lesen.']]];
        }
        $status = $parameters['status'] ?? 'pending';
        if (!is_string($status) || !in_array($status, ['pending', 'in_progress'], true)) {
            return $invalid('Der Aufgabenstatus ist ungültig.');
        }
        $result = splitEditorialTasks($database, $siteId, $status, (int) $page);
        return [200, ['data' => $result['items'], 'meta' => [
            'page' => $result['page'], 'page_size' => 50, 'has_more' => $result['has_more'],
        ]]];
    }
    if ($resource === 'contents') {
        $search = $parameters['q'] ?? '';
        if (!is_string($search)) {
            return $invalid('Die Suche ist ungültig.');
        }
        try {
            $result = splitListContent($database, $siteId, $search, (int) $page);
        } catch (InvalidArgumentException $error) {
            return $invalid($error->getMessage());
        }
        return [200, ['data' => $result['items'], 'meta' => [
            'page' => $result['page'], 'pages' => $result['pages'], 'total' => $result['total'], 'page_size' => 50,
        ]]];
    }
    $contentId = $parameters['content_id'] ?? null;
    $versionId = $parameters['version_id'] ?? null;
    if (!is_string($contentId) || preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || ($versionId !== null && (!is_string($versionId) || preg_match('/\A[a-f0-9]{32}\z/D', $versionId) !== 1))) {
        return $invalid('Die Inhalts- oder Fassungskennung ist ungültig.');
    }
    $item = $database->prepare('SELECT 1 FROM content_items WHERE site_id = :site AND content_id = :content AND deleted_at IS NULL');
    $item->execute(['site' => $siteId, 'content' => $contentId]);
    $exists = $item->fetchColumn() !== false;
    $item->closeCursor();
    if (!$exists) {
        return [404, ['error' => ['code' => 'not_found', 'message' => 'Inhalt nicht gefunden.']]];
    }
    if ($resource === 'relations' || $resource === 'evidence') {
        $offset = ((int) $page - 1) * 50;
        $items = $resource === 'relations'
            ? splitContentRelations($database, $siteId, $contentId, 51, $offset)
            : splitEvidenceLinks($database, $siteId, $contentId, 51, $offset);
        $hasMore = count($items) > 50;
        if ($hasMore) {
            array_pop($items);
        }
        return [200, ['data' => $items, 'meta' => [
            'page' => (int) $page, 'page_size' => 50, 'has_more' => $hasMore,
        ]]];
    }
    if ($resource === 'comparison') {
        $before = $parameters['before_id'] ?? null;
        $after = $parameters['after_id'] ?? null;
        if (!is_string($before) || !is_string($after)) {
            return $invalid('Die Fassungskennungen sind ungültig.');
        }
        try {
            $comparison = splitCompareContentVersions($database, $siteId, $contentId, $before, $after, $includeSensitive);
        } catch (InvalidArgumentException $error) {
            return $invalid($error->getMessage());
        }
        return [200, ['data' => $comparison]];
    }
    if ($resource === 'versions') {
        $count = $database->prepare('SELECT COUNT(*) FROM content_versions WHERE site_id = :site AND content_id = :content');
        $count->execute(['site' => $siteId, 'content' => $contentId]);
        $total = (int) $count->fetchColumn();
        $count->closeCursor();
        $query = $database->prepare(
            'SELECT version_id, version_no, title, slug, lifecycle, created_at FROM content_versions '
            . 'WHERE site_id = :site AND content_id = :content ORDER BY version_no DESC LIMIT 50 OFFSET :offset'
        );
        $query->bindValue(':site', $siteId);
        $query->bindValue(':content', $contentId);
        $query->bindValue(':offset', ((int) $page - 1) * 50, PDO::PARAM_INT);
        $query->execute();
        return [200, ['data' => $query->fetchAll(), 'meta' => [
            'page' => (int) $page, 'pages' => max(1, (int) ceil($total / 50)), 'total' => $total, 'page_size' => 50,
        ]]];
    }
    $sql = 'SELECT content_id, version_id, version_no, role_key, title, slug, summary, language, '
        . 'body_format, body_json, lifecycle, created_at FROM content_versions '
        . 'WHERE site_id = :site AND content_id = :content';
    $arguments = ['site' => $siteId, 'content' => $contentId];
    if ($versionId !== null) {
        $sql .= ' AND version_id = :version';
        $arguments['version'] = $versionId;
    }
    $query = $database->prepare($sql . ' ORDER BY version_no DESC LIMIT 1');
    $query->execute($arguments);
    $version = $query->fetch();
    if (!is_array($version)) {
        return [404, ['error' => ['code' => 'not_found', 'message' => 'Fassung nicht gefunden.']]];
    }
    try {
        $version['body'] = splitEditableBody($version['body_json']);
        $version['body_editable'] = true;
    } catch (InvalidArgumentException) {
        $version['body'] = null;
        $version['body_editable'] = false;
    }
    unset($version['body_json']);
    $version['version_no'] = (int) $version['version_no'];
    return [200, ['data' => $version]];
}
