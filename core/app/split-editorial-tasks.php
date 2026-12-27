<?php
declare(strict_types=1);

function splitEditorialTasks(PDO $database, string $siteId, string $status, int $page): array
{
    if (!in_array($status, ['pending', 'in_progress'], true) || $page < 1 || $page > 999999) {
        throw new InvalidArgumentException('Der Aufgabenfilter ist ungültig.');
    }
    $query = $database->prepare(
        'SELECT t.task_id, t.content_id, t.field_key, t.task_type, t.status, t.created_at, '
        . 'i.deleted_at, v.title, d.label FROM editorial_tasks t '
        . 'LEFT JOIN content_items i ON i.site_id = t.site_id AND i.content_id = t.content_id '
        . 'LEFT JOIN content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = i.site_id AND v2.content_id = i.content_id) '
        . 'LEFT JOIN content_field_definitions d ON d.site_id = v.site_id '
        . 'AND d.role_key = v.role_key AND d.field_key = t.field_key '
        . "WHERE t.site_id = :site AND t.status = :status AND t.task_type = 'complete_field' "
        . 'ORDER BY t.created_at, t.task_id LIMIT 51 OFFSET :offset'
    );
    $query->bindValue(':site', $siteId);
    $query->bindValue(':status', $status);
    $query->bindValue(':offset', ($page - 1) * 50, PDO::PARAM_INT);
    $query->execute();
    $tasks = $query->fetchAll();
    $hasMore = count($tasks) > 50;
    if ($hasMore) {
        array_pop($tasks);
    }
    return ['items' => $tasks, 'page' => $page, 'has_more' => $hasMore];
}

function splitEditorialTaskStatus(string $siteId, string $taskId, string $expected, string $status, string $actorId): void
{
    if ($siteId !== splitSiteConfig()['site_id'] || preg_match('/\A[a-f0-9]{32}\z/D', $taskId) !== 1
        || !in_array($expected, ['pending', 'in_progress'], true)
        || !in_array($status, ['pending', 'in_progress'], true) || $status === $expected) {
        throw new InvalidArgumentException('Die Aufgabenänderung ist ungültig.');
    }
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    splitRecordAudit($cms, $siteId, $actorId, 'editorial.task.status_requested', 'editorial_task', $taskId,
        ['from' => $expected, 'to' => $status], gmdate('Y-m-d\TH:i:s\Z'));
    $query = splitContentDatabase()->prepare(
        "UPDATE editorial_tasks SET status = :status WHERE site_id = :site AND task_id = :task "
        . "AND status = :expected AND task_type = 'complete_field'"
    );
    $query->execute(['status' => $status, 'site' => $siteId, 'task' => $taskId, 'expected' => $expected]);
    if ($query->rowCount() !== 1) {
        throw new InvalidArgumentException('Die Aufgabe wurde geändert oder ist nicht mehr offen.');
    }
    splitRecordAudit($cms, $siteId, $actorId, 'editorial.task.status_changed', 'editorial_task', $taskId,
        ['from' => $expected, 'to' => $status], gmdate('Y-m-d\TH:i:s\Z'));
}
