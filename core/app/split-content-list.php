<?php
declare(strict_types=1);

const SPLIT_CONTENT_PAGE_SIZE = 50;

function splitListContent(PDO $database, string $siteId, string $search, int $page, string $role = ''): array
{
    if (strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8') || $page < 1 || $page > 1000000
        || ($role !== '' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $role) !== 1)) {
        throw new InvalidArgumentException('Suche oder Seitennummer ist ungültig.');
    }
    $search = trim($search);
    $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    $from = ' FROM (SELECT site_id, content_id, MAX(version_no) AS latest_version FROM content_versions '
        . 'WHERE site_id = :site_id GROUP BY site_id, content_id) latest '
        . 'JOIN content_versions v ON v.site_id = latest.site_id AND v.content_id = latest.content_id '
        . 'AND v.version_no = latest.latest_version JOIN content_items i ON i.site_id = v.site_id '
        . 'AND i.content_id = v.content_id WHERE i.deleted_at IS NULL '
        . "AND (v.title LIKE :term1 ESCAPE '!' OR v.slug LIKE :term2 ESCAPE '!' "
        . "OR i.legacy_id LIKE :term3 ESCAPE '!' OR i.legacy_source_id LIKE :term4 ESCAPE '!')";
    $parameters = [
        'site_id' => $siteId, 'term1' => $term, 'term2' => $term, 'term3' => $term, 'term4' => $term,
    ];
    if ($role !== '') {
        $from .= ' AND v.role_key = :role';
        $parameters['role'] = $role;
    }
    $count = $database->prepare('SELECT COUNT(*)' . $from);
    $count->execute($parameters);
    $total = (int) $count->fetchColumn();
    $query = $database->prepare(
        'SELECT v.content_id, v.version_id, v.role_key, v.version_no, v.title, v.slug, v.lifecycle, v.created_at, '
        . '(SELECT p.scheduled_at FROM content_publications p WHERE p.site_id = v.site_id '
        . 'AND p.content_id = v.content_id AND p.version_id = v.version_id AND p.published_at IS NULL '
        . "AND p.scheduled_at > strftime('%Y-%m-%dT%H:%M:%SZ', 'now')) AS scheduled_at, "
        . 'i.legacy_namespace, i.legacy_source_id' . $from
        . ' ORDER BY v.created_at DESC, v.content_id ASC LIMIT :limit OFFSET :offset'
    );
    foreach ($parameters as $key => $value) {
        $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }
    $query->bindValue(':limit', SPLIT_CONTENT_PAGE_SIZE, PDO::PARAM_INT);
    $query->bindValue(':offset', ($page - 1) * SPLIT_CONTENT_PAGE_SIZE, PDO::PARAM_INT);
    $query->execute();
    return ['items' => $query->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / SPLIT_CONTENT_PAGE_SIZE))];
}
