<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-media-catalog.php';

function splitWorkshopKey(mixed $value): bool
{
    return is_string($value) && strlen($value) <= 100
        && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $value) === 1;
}

function splitWorkshopCatalog(): ?array
{
    $root = splitRuntimeRoot();
    $path = $root . DIRECTORY_SEPARATOR . 'content-data' . DIRECTORY_SEPARATOR . 'config'
        . DIRECTORY_SEPARATOR . 'workshop-tasks.json';
    if (!file_exists($path) && !is_link($path)) {
        return null;
    }
    $path = splitMediaPath($root, 'content-data/config/workshop-tasks.json');
    if (!is_file($path) || !is_readable($path)) {
        throw new SplitRuntimeException('Der Werkstattkatalog ist nicht lesbar.');
    }
    $bytes = file_get_contents($path, false, null, 0, 1048577);
    if ($bytes === false || strlen($bytes) > 1048576) {
        throw new SplitRuntimeException('Der Werkstattkatalog ist nicht lesbar oder zu groß.');
    }
    $data = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !splitWorkshopKey($data['page_slug'] ?? null)
        || !is_string($data['title'] ?? null) || !is_string($data['intro'] ?? null)
        || strlen($data['title']) > 4000 || strlen($data['intro']) > 12000
        || !mb_check_encoding($data['title'] . $data['intro'], 'UTF-8')
        || !is_array($data['tasks'] ?? null) || !array_is_list($data['tasks']) || count($data['tasks']) > 1000) {
        throw new SplitRuntimeException('Der Werkstattkatalog ist ungültig.');
    }
    $routeRegion = $data['route_region'] ?? '';
    if (!is_string($routeRegion) || strlen($routeRegion) > 160 || !mb_check_encoding($routeRegion, 'UTF-8')
        || preg_match('/[\x00-\x1f\x7f]/', $routeRegion)) {
        throw new SplitRuntimeException('Die Werkstatt-Routenregion ist ungültig.');
    }
    $tasks = [];
    foreach ($data['tasks'] as $task) {
        if (!is_array($task) || !splitWorkshopKey($task['id'] ?? null) || isset($tasks[$task['id']])) {
            throw new SplitRuntimeException('Der Werkstattkatalog enthält eine ungültige oder doppelte Aufgabenkennung.');
        }
        foreach (['title', 'location', 'group', 'kind', 'source', 'note'] as $field) {
            if (!is_string($task[$field] ?? null) || strlen($task[$field]) > 4000
                || !mb_check_encoding($task[$field], 'UTF-8')
                || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $task[$field])) {
                throw new SplitRuntimeException('Der Werkstattkatalog enthält eine ungültige Aufgabenbeschreibung.');
            }
        }
        if ($task['source'] !== '' && (!filter_var($task['source'], FILTER_VALIDATE_URL)
            || parse_url($task['source'], PHP_URL_SCHEME) !== 'https')) {
            throw new SplitRuntimeException('Der Werkstattkatalog enthält eine ungültige Quellenadresse.');
        }
        if (array_key_exists('related_content_id', $task)
            && (!is_string($task['related_content_id']) || preg_match('/\A[a-f0-9]{32}\z/D', $task['related_content_id']) !== 1)) {
            throw new SplitRuntimeException('Die Inhaltskennung der Werkstattaufgabe ist ungültig.');
        }
        $tasks[$task['id']] = $task;
    }
    return ['page_slug' => $data['page_slug'], 'title' => $data['title'], 'intro' => $data['intro'],
        'tasks' => $tasks, 'route_region' => trim($routeRegion), 'revision' => hash('sha256', $bytes)];
}

/** Explicit HTTPS map handoffs: no device location or external request until a visitor chooses a link. */
function splitWorkshopRouteLinks(array $task, string $region): array
{
    $location = trim((string) ($task['location'] ?? ''));
    $source = $task['source'] ?? null;
    $hasSource = is_string($source) && filter_var($source, FILTER_VALIDATE_URL) !== false
        && parse_url($source, PHP_URL_SCHEME) === 'https';
    $lat = $task['latitude'] ?? null;
    $lon = $task['longitude'] ?? null;
    $verifiedPoint = ($task['route_coordinates_verified'] ?? false) === true && $hasSource
        && is_numeric($lat) && is_numeric($lon) && is_finite((float) $lat) && is_finite((float) $lon)
        && abs((float) $lat) <= 90 && abs((float) $lon) <= 180;
    if ($location === '' && !$verifiedPoint) {
        return [];
    }
    $query = $location . ($region !== '' && !str_contains(mb_strtolower($location), mb_strtolower($region)) ? ', ' . $region : '');
    // Catalog addresses with a recorded source and house number are useful destination suggestions.
    // Vague locations, incomplete addresses and missing sources remain searches rather than directions.
    $address = $hasSource && $region !== '' && preg_match('/\A[\p{L}][\p{L}\p{M} .\x{2019}\-]*\s+\d{1,4}[a-zA-Z]?(?:\s*[-\/]\s*\d{1,4}[a-zA-Z]?)?\z/uD', $location) === 1;
    $directions = $verifiedPoint || $address;
    if ($verifiedPoint) {
        $query = number_format((float) $lat, 7, '.', '') . ',' . number_format((float) $lon, 7, '.', '');
    } elseif (!$directions && trim((string) ($task['title'] ?? '')) !== '') {
        $query = trim((string) $task['title']) . ', ' . $query;
    }
    $encoded = rawurlencode($query);
    $google = $directions
        ? 'https://www.google.com/maps/dir/?api=1&destination=' . $encoded
        : 'https://www.google.com/maps/search/?api=1&query=' . $encoded;
    $apple = 'https://maps.apple.com/?' . ($directions ? 'daddr=' : 'q=') . $encoded;
    return [
        'map' => 'https://www.openstreetmap.org/search?query=' . $encoded,
        'route' => $google,
        'google' => $google,
        'apple' => $apple,
        'directions' => $directions,
    ];
}
function splitWorkshopState(string $siteId): array
{
    $stateDirectory = splitMediaPath(splitRuntimeRoot(), 'private/state');
    $path = $stateDirectory . DIRECTORY_SEPARATOR . 'workshop-status.json';
    if (!file_exists($path) && !is_link($path)) {
        $query = splitCmsDatabase()->prepare(
            "SELECT 1 FROM cms_audit_events WHERE site_id = :site AND action = 'workshop.task.update_requested' LIMIT 1"
        );
        $query->execute(['site' => $siteId]);
        if ($query->fetchColumn() !== false) {
            throw new SplitRuntimeException('Der protokollierte Werkstattstatus fehlt.');
        }
        return ['schema' => 1, 'site_id' => $siteId, 'statuses' => [], 'links' => []];
    }
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new SplitRuntimeException('Der Werkstattstatus ist nicht lesbar.');
    }
    $bytes = file_get_contents($path, false, null, 0, 1048577);
    if ($bytes === false || strlen($bytes) > 1048576) {
        throw new SplitRuntimeException('Der Werkstattstatus ist nicht lesbar oder zu groß.');
    }
    $state = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($state) || ($state['schema'] ?? null) !== 1 || ($state['site_id'] ?? null) !== $siteId
        || !is_array($state['statuses'] ?? null) || !is_array($state['links'] ?? null)
        || count($state['statuses']) > 1000 || count($state['links']) > 1000) {
        throw new SplitRuntimeException('Der Werkstattstatus ist ungültig.');
    }
    foreach ($state['statuses'] as $id => $status) {
        if (!splitWorkshopKey((string) $id) || !in_array($status, ['open', 'review', 'done'], true)) {
            throw new SplitRuntimeException('Ein Werkstattstatus ist ungültig.');
        }
    }
    foreach ($state['links'] as $id => $contentId) {
        if (!splitWorkshopKey((string) $id) || !is_string($contentId)
            || preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1) {
            throw new SplitRuntimeException('Eine Werkstattzuordnung ist ungültig.');
        }
    }
    return $state;
}

/** A catalog link only proposes an existing identity; an explicit editorial assignment takes precedence. */
function splitWorkshopTargetId(array $task, array $state): string
{
    $id = $state['links'][$task['id']] ?? $task['related_content_id'] ?? '';
    return is_string($id) && preg_match('/\A[a-f0-9]{32}\z/D', $id) === 1 ? $id : '';
}

/** Use the same public projection as normal pages, including withdrawal, embargo and unlisted guards. */
function splitWorkshopPublishedTarget(array $task, array $state, ?callable $readPublished = null): ?array
{
    $id = splitWorkshopTargetId($task, $state);
    if ($id === '') {
        return null;
    }
    $readPublished ??= static fn(string $identity): array => splitPublishedPages(contentIds: [$identity]);
    $rows = $readPublished($id);
    if (count($rows) !== 1 || ($rows[0]['content_id'] ?? '') !== $id
        || !splitWorkshopKey($rows[0]['slug'] ?? null)) {
        return null;
    }
    return ['content_id' => $id, 'slug' => $rows[0]['slug'], 'title' => $rows[0]['title']];
}

function splitWorkshopRevision(array $state): string
{
    return hash('sha256', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function splitUpdateWorkshopTask(
    string $siteId,
    string $taskId,
    string $status,
    string $contentId,
    string $expectedState,
    string $expectedCatalog,
    string $actorId
): void {
    if ($siteId !== splitSiteConfig()['site_id'] || !splitWorkshopKey($taskId)
        || !in_array($status, ['open', 'review', 'done'], true)
        || ($contentId !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1)
        || preg_match('/\A[a-f0-9]{64}\z/D', $expectedState) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $expectedCatalog) !== 1) {
        throw new InvalidArgumentException('Ungültige Werkstattänderung.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $path = splitMediaPath(splitRuntimeRoot(), 'private/state') . DIRECTORY_SEPARATOR . 'workshop-status.json';
    $oldMask = umask(0077);
    try {
        splitAtomicSiteConfigUpdate($path, 'workshop-status', static function () use (
            $siteId, $taskId, $status, $contentId, $expectedState, $expectedCatalog, $actorId, $cms
        ): string {
            $catalog = splitWorkshopCatalog();
            $state = splitWorkshopState($siteId);
            if ($catalog === null || !hash_equals($expectedCatalog, $catalog['revision'])
                || !isset($catalog['tasks'][$taskId]) || !hash_equals($expectedState, splitWorkshopRevision($state))) {
                throw new InvalidArgumentException('Aufgabe oder Werkstattstatus wurde geändert. Bitte neu laden.');
            }
            if ($contentId !== '') {
                $query = splitContentDatabase()->prepare(
                    'SELECT 1 FROM content_items WHERE site_id = :site AND content_id = :id AND deleted_at IS NULL'
                );
                $query->execute(['site' => $siteId, 'id' => $contentId]);
                if ($query->fetchColumn() === false) {
                    throw new InvalidArgumentException('Der ausgewählte Inhalt wurde nicht gefunden oder ist gelöscht.');
                }
            }
            $state['statuses'][$taskId] = $status;
            if ($contentId === '') {
                unset($state['links'][$taskId]);
            } else {
                $state['links'][$taskId] = $contentId;
            }
            splitRecordAudit($cms, $siteId, $actorId, 'workshop.task.update_requested', 'workshop_task', $taskId,
                ['status' => $status, 'content_id' => $contentId === '' ? null : $contentId],
                gmdate('Y-m-d\TH:i:s\Z'));
            return json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        }, static function () use ($cms, $siteId, $taskId, $status, $contentId, $actorId): void {
            splitRecordAudit($cms, $siteId, $actorId, 'workshop.task.updated', 'workshop_task', $taskId,
                ['status' => $status, 'content_id' => $contentId === '' ? null : $contentId],
                gmdate('Y-m-d\TH:i:s\Z'));
        });
    } finally {
        umask($oldMask);
    }
}
