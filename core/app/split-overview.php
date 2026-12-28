<?php
declare(strict_types=1);

function splitOverviewStatusLabel(string $status): string
{
    return match ($status) {
        'draft' => 'Entwurf',
        'published' => 'Veröffentlicht',
        'scheduled' => 'Geplant',
        'archived' => 'Archiviert',
        'review' => 'In Prüfung',
        default => $status,
    };
}

function splitOverviewBadge(string $status): string
{
    $class = in_array($status, ['draft', 'published', 'scheduled', 'archived', 'review'], true) ? $status : 'other';
    $symbol = match ($status) {
        'archived' => '○',
        'review' => '◐',
        default => '●',
    };
    return '<span class="cms-content-status cms-content-status--' . h($class) . '">'
        . '<span aria-hidden="true">' . $symbol . '</span> ' . h(splitOverviewStatusLabel($status)) . '</span>';
}

function splitOverviewStatusExpression(): string
{
    return "CASE WHEN v.lifecycle = 'published' AND EXISTS (SELECT 1 FROM content_publications scheduled "
        . 'WHERE scheduled.site_id = v.site_id AND scheduled.content_id = v.content_id '
        . 'AND scheduled.version_id = v.version_id AND scheduled.published_at IS NULL '
        . "AND scheduled.scheduled_at > strftime('%Y-%m-%dT%H:%M:%SZ', 'now') "
        . "AND (scheduled.expires_at IS NULL OR scheduled.expires_at > scheduled.scheduled_at)) "
        . "THEN 'scheduled' ELSE v.lifecycle END";
}

function splitOverviewContent(PDO $content, PDO $cms, string $siteId, array $filters): array
{
    $from = ' FROM (SELECT site_id, content_id, MAX(version_no) AS latest_version FROM content_versions '
        . 'WHERE site_id = :site GROUP BY site_id, content_id) latest '
        . 'JOIN content_versions v ON v.site_id = latest.site_id AND v.content_id = latest.content_id '
        . 'AND v.version_no = latest.latest_version JOIN content_items i ON i.site_id = v.site_id '
        . 'AND i.content_id = v.content_id AND i.deleted_at IS NULL WHERE 1 = 1';
    $params = ['site' => $siteId];
    if ($filters['search'] !== '') {
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']) . '%';
        $names = $cms->prepare("SELECT user_id FROM cms_users WHERE site_id = :site AND display_name LIKE :term ESCAPE '!'");
        $names->execute(['site' => $siteId, 'term' => $term]);
        $ids = $names->fetchAll(PDO::FETCH_COLUMN);
        $conditions = ["v.title LIKE :title ESCAPE '!'", "v.slug LIKE :slug ESCAPE '!'"];
        $params['title'] = $term;
        $params['slug'] = $term;
        $conditions[] = 'v.created_by IN (SELECT value FROM json_each(:author_ids))';
        $params['author_ids'] = json_encode($ids, JSON_THROW_ON_ERROR);
        $from .= ' AND (' . implode(' OR ', $conditions) . ')';
    }
    foreach (['type' => 'role_key', 'status' => 'lifecycle', 'language' => 'language', 'author' => 'created_by'] as $key => $column) {
        if ($filters[$key] !== '') {
            $from .= ' AND ' . ($key === 'status' ? '(' . splitOverviewStatusExpression() . ')' : 'v.' . $column)
                . ' = :' . $key;
            $params[$key] = $filters[$key];
        }
        if ($filters['mine'] !== '') {
            $from .= ' AND v.created_by = :mine';
            $params['mine'] = $filters['mine'];
        }
    }
    if ($filters['from'] !== '') {
        $from .= ' AND julianday(v.created_at) >= julianday(:date_from)';
        $params['date_from'] = (new DateTimeImmutable($filters['from']))->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }
    if ($filters['to'] !== '') {
        $from .= ' AND julianday(v.created_at) < julianday(:date_to)';
        $params['date_to'] = (new DateTimeImmutable($filters['to']))->modify('+1 day')
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
    $count = $content->prepare('SELECT COUNT(*)' . $from);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $columns = ['date' => 'v.created_at', 'title' => 'v.title COLLATE NOCASE', 'status' => splitOverviewStatusExpression()];
    $order = $columns[$filters['sort']] . ($filters['direction'] === 'asc' ? ' ASC' : ' DESC');
    $query = $content->prepare(
        'SELECT v.content_id, v.version_id, v.version_no, v.role_key, v.title, v.slug, '
        . splitOverviewStatusExpression() . ' AS lifecycle, v.language, v.created_by, v.created_at' . $from
        . ' ORDER BY ' . $order . ', v.content_id ASC LIMIT :limit OFFSET :offset'
    );
    foreach ($params as $key => $value) {
        $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }
    $query->bindValue(':limit', $filters['limit'], PDO::PARAM_INT);
    $query->bindValue(':offset', ($filters['page'] - 1) * $filters['limit'], PDO::PARAM_INT);
    $query->execute();
    return ['items' => $query->fetchAll(), 'total' => $total,
        'pages' => max(1, (int) ceil($total / $filters['limit']))];
}

function splitOverviewUserNames(PDO $cms, string $siteId): array
{
    $query = $cms->prepare('SELECT user_id, display_name FROM cms_users WHERE site_id = :site ORDER BY display_name, user_id');
    $query->execute(['site' => $siteId]);
    $names = [];
    foreach ($query->fetchAll() as $user) {
        $names[$user['user_id']] = $user['display_name'];
    }
    return $names;
}

function splitOverviewTime(string $value): string
{
    $timestamp = strtotime($value);
    if ($timestamp === false) {
        return h($value);
    }
    $seconds = time() - $timestamp;
    if ($seconds < 0) {
        $relative = 'in der Zukunft';
    } elseif ($seconds < 60) {
        $relative = 'gerade eben';
    } elseif ($seconds < 3600) {
        $relative = 'vor ' . (int) floor($seconds / 60) . ' Min.';
    } elseif ($seconds < 86400) {
        $relative = 'vor ' . (int) floor($seconds / 3600) . ' Std.';
    } else {
        $relative = 'vor ' . (int) floor($seconds / 86400) . ' Tagen';
    }
    return '<time datetime="' . h($value) . '" title="' . h(date('d.m.Y H:i', $timestamp)) . '">'
        . h($relative) . '</time>';
}
