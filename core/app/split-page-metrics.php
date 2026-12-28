<?php
declare(strict_types=1);

/** A site-local aggregate only: day, fixed internal content identifier, and count. */
function splitPageMetricsDatabase(bool $create): ?PDO
{
    if (getenv('CMS_PAGE_METRICS_DISABLE') === '1') {
        return null;
    }
    $state = splitRuntimeRoot() . '/private/state';
    $directory = realpath($state);
    if ($directory === false || !is_dir($directory) || is_link($state)) {
        throw new RuntimeException('Statistikverzeichnis nicht verfügbar.');
    }
    $file = $directory . DIRECTORY_SEPARATOR . 'page-metrics.sqlite';
    if (is_link($file) || (file_exists($file) && !is_file($file))) {
        throw new RuntimeException('Statistikdatei ungültig.');
    }
    $new = !is_file($file);
    if ($new && !$create) {
        return null;
    }
    $db = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 15');
    if ($create && ($new || (int) $db->query('PRAGMA user_version')->fetchColumn() === 0)) {
        $db->exec('CREATE TABLE IF NOT EXISTS page_hits (site_id TEXT NOT NULL, day TEXT NOT NULL, '
            . 'content_id TEXT NOT NULL, hits INTEGER NOT NULL CHECK(hits > 0), '
            . 'PRIMARY KEY (site_id, day, content_id)) WITHOUT ROWID');
        $db->exec('PRAGMA user_version = 1');
    }
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 1) {
        throw new RuntimeException('Statistikdatenbank-Schema ungültig.');
    }
    return $db;
}

/** The caller supplies only the resolved published page, never request URLs or visitor data. */
function splitRecordPageHit(string $siteId, string $method, int $status, ?array $page, bool $isPreview): void
{
    if ($method !== 'GET' || $status !== 200 || $page === null || $isPreview
        || !empty($page['public_unlisted']) || !is_string($page['content_id'] ?? null)
        || preg_match('/\A[a-f0-9]{32}\z/D', $page['content_id']) !== 1
        || preg_match('/\A[a-z0-9][a-z0-9._-]{0,62}\z/D', $siteId) !== 1) {
        return;
    }
    try {
        $db = splitPageMetricsDatabase(true);
        if ($db === null) {
            return;
        }
        $query = $db->prepare('INSERT INTO page_hits(site_id, day, content_id, hits) VALUES(:site, :day, :id, 1) '
            . 'ON CONFLICT(site_id, day, content_id) DO UPDATE SET hits = hits + 1');
        $query->execute(['site' => $siteId, 'day' => gmdate('Y-m-d'), 'id' => $page['content_id']]);
    } catch (Throwable $error) {
        // Statistics are best effort; a lock or filesystem error cannot affect page delivery.
    }
}

/** Lightweight projection matching the public renderer; no body, media, or hydration. */
function splitDashboardPublicContent(PDO $content, string $siteId): array
{
    $query = $content->prepare(<<<'SQL'
WITH visible AS (
    SELECT v.content_id, v.title, v.slug, v.role_key, v.metadata_json,
        ROW_NUMBER() OVER (PARTITION BY p.content_id ORDER BY COALESCE(p.published_at, p.scheduled_at) DESC, v.version_no DESC) AS position
    FROM content_publications p
    JOIN content_versions v ON v.site_id = p.site_id AND v.version_id = p.version_id AND v.content_id = p.content_id
    JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id AND i.deleted_at IS NULL
    WHERE p.site_id = :site AND v.lifecycle = 'published'
        AND COALESCE(p.published_at, p.scheduled_at) <= :now
        AND (p.expires_at IS NULL OR p.expires_at > :now)
)
SELECT content_id, title, slug, role_key, COALESCE(json_type(metadata_json, '$.public_unlisted'), '') = 'true' AS unlisted
FROM visible WHERE position = 1
SQL);
    $query->execute(['site' => $siteId, 'now' => gmdate('Y-m-d\TH:i:s\Z')]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function splitDashboardPageMetrics(string $siteId, array $published, int $days = 30): array
{
    if (!in_array($days, [7, 30], true)) {
        throw new InvalidArgumentException('Ungültiger Statistikzeitraum.');
    }
    if (getenv('CMS_PAGE_METRICS_DISABLE') === '1') {
        return ['status' => 'disabled'];
    }
    try {
        $db = splitPageMetricsDatabase(false);
        if ($db === null) {
            return ['status' => 'empty'];
        }
        $today = gmdate('Y-m-d');
        $query = $db->prepare('SELECT MIN(day) AS first_day, MAX(day) AS last_day FROM page_hits WHERE site_id = :site AND day <= :today');
        $query->execute(['site' => $siteId, 'today' => $today]);
        $dates = $query->fetch();
        if ($dates['first_day'] === null) {
            return ['status' => 'empty'];
        }
        $since7 = gmdate('Y-m-d', time() - 6 * 86400);
        $since30 = gmdate('Y-m-d', time() - 29 * 86400);
        // Both totals and the selected ranking come from the same bounded 30-day aggregate query.
        $selectedColumn = $days === 7 ? 'hits7' : 'hits30';
        $query = $db->prepare('SELECT content_id, SUM(CASE WHEN day >= :since7 THEN hits ELSE 0 END) AS hits7, '
            . 'SUM(hits) AS hits30 FROM page_hits WHERE site_id = :site AND day >= :since30 AND day <= :today '
            . 'GROUP BY content_id ORDER BY ' . $selectedColumn . ' DESC, content_id');
        $query->execute(['site' => $siteId, 'since7' => $since7, 'since30' => $since30, 'today' => $today]);
        $items = array_column(array_filter($published, static fn(array $p): bool => !(bool) $p['unlisted']), null, 'content_id');
        $periods = [7 => 0, 30 => 0];
        $top = [];
        $topPosts = [];
        foreach ($query as $row) {
            $periods[7] += (int) $row['hits7'];
            $periods[30] += (int) $row['hits30'];
            $hits = (int) $row[$selectedColumn];
            if ($hits < 1 || !isset($items[$row['content_id']])) {
                continue;
            }
            $item = $items[$row['content_id']] + ['hits' => $hits];
            if (count($top) < 10) {
                $top[] = $item;
            }
            if ($item['role_key'] === 'post' && count($topPosts) < 5) {
                $topPosts[] = $item;
            }
        }
        return ['status' => 'ready', 'first_day' => $dates['first_day'], 'last_day' => $dates['last_day'],
            'since' => $days === 7 ? $since7 : $since30, 'days' => $days, 'total' => $periods[$days],
            'periods' => $periods, 'top' => $top, 'top_posts' => $topPosts];
    } catch (Throwable $error) {
        return ['status' => 'unavailable'];
    }
}
