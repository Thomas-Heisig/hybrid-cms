<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'redirects.php';

function splitRedirectPublishedSlugIsSafe(mixed $slug): bool
{
    return is_string($slug) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) === 1;
}

/** Exact, bounded, local historical query identities. Native route selectors, extra
 * parameters, duplicate keys, encodings and arbitrary search strings are never aliases.
 * Order-independent unique keys match the same identity, not a prefix or wildcard. */
function splitRedirectQueryAliasSource(string $path): ?string
{
    if ($path === '' || strlen($path) > 255 || str_starts_with($path, '//')
        || preg_match('~[\x00-\x20\x7f\\\\#%]~', $path) === 1) return null;
    if (!str_contains($path, '?')) return null;
    [$pathname, $rawQuery] = explode('?', $path, 2);
    if ($pathname === '') return null;
    $pathname = '/' . ltrim($pathname, '/');
    if (!in_array($pathname, ['/', '/index.php', '/bibliothek.php'], true)) return null;
    $params = [];
    foreach (explode('&', $rawQuery) as $pair) {
        if (preg_match('/\A([a-z_]+)=([a-z0-9][a-z0-9_-]{0,99})\z/D', $pair, $match) !== 1
            || array_key_exists($match[1], $params)) return null;
        $params[$match[1]] = $match[2];
    }
    ksort($params, SORT_STRING);
    $keys = array_keys($params);
    if ($pathname === '/bibliothek.php') {
        if ($keys !== ['kapitel']) return null;
    } elseif (count($params) === 1 && in_array($keys[0] ?? '', ['id', 'p', 'page_id'], true)) {
        if (preg_match('/\A[0-9]{1,20}\z/D', reset($params)) !== 1) return null;
    } elseif ($keys !== ['view'] && $keys !== ['archiv'] && $keys !== ['thema', 'view']
        && $keys !== ['archiv', 'thema']) {
        return null;
    }
    return $pathname . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function splitRedirectSource(string $path): string
{
    if (str_starts_with($path, '//')) throw new InvalidArgumentException('Die alte Adresse ist ungültig oder reserviert.');
    $alias = splitRedirectQueryAliasSource($path);
    if ($alias !== null) return $alias;
    $normalized = \HybridCms\Redirects\sourceKey($path);
    if ($normalized === '' || in_array($normalized, ['/', '/index.php'], true)
        || preg_match('~\A/(?:index\.php|bibliothek\.php)?\?~D', $normalized) === 1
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
                try { $otherSource = splitRedirectSource($row['old_path']); }
                catch (InvalidArgumentException) { continue; }
                if ($otherSource === $source) {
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
        . "WHERE r.site_id = :site AND r.resolution_status = 'resolved'"
    );
    $query->execute(['site' => splitSiteConfig()['site_id']]);
    $targetId = null;
    $matches = 0;
    foreach ($query->fetchAll() as $row) {
        try { $oldSource = splitRedirectSource($row['old_path']); }
        catch (InvalidArgumentException) { continue; }
        if ($oldSource === $source) {
            if (++$matches > 1) {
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

/** Optional per-installation routing of historic overview names to fixed public
 * native routes. No URL, executable code or arbitrary target in the registry. */
function splitLegacyViewRoute(string $localPath, string $rawQuery): ?string
{
    if ($localPath !== '/index.php' || strlen($rawQuery) > 500) return null;
    $params = [];
    foreach (explode('&', $rawQuery) as $pair) {
        if (preg_match('/\A(view|suche)=([^&]*)\z/D', $pair, $match) !== 1
            || array_key_exists($match[1], $params)) return null;
        $params[$match[1]] = $match[2];
    }
    $routes = ['themen'=>'index.php?ansicht=themen','beitraege'=>'index.php?ansicht=beitraege',
        'seiten'=>'index.php?ansicht=alle','galerie'=>'bilderbibliothek.php','suche'=>'suche.php'];
    $view = $params['view'] ?? '';
    if (!isset($routes[$view]) || (isset($params['suche']) && !in_array($view, ['galerie','suche'], true))) return null;
    $search = null;
    if (isset($params['suche'])) {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $params['suche']) === 1) return null;
        $search = urldecode($params['suche']);
        if (strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $search) === 1) return null;
    }
    try {
        $root = splitRuntimeRoot(); $private = $root . DIRECTORY_SEPARATOR . 'private';
        $directory = $private . DIRECTORY_SEPARATOR . 'config';
        if (!is_dir($directory) || is_link($private) || is_link($directory) || realpath($directory) !== $directory) return null;
        require_once __DIR__ . '/split-project-catalog.php';
        $registry = splitProjectReadJson($directory . DIRECTORY_SEPARATOR . 'legacy-view-routes.json');
        $siteId = splitSiteConfig()['site_id'];
        if (!is_array($registry) || count($registry) !== 3 || ($registry['schema_version'] ?? null) !== 1
            || ($registry['site_id'] ?? null) !== $siteId || !is_array($registry['views'] ?? null)
            || !array_is_list($registry['views']) || count($registry['views']) > count($routes)) return null;
        $enabled = [];
        foreach ($registry['views'] as $name) {
            if (!is_string($name) || !isset($routes[$name]) || isset($enabled[$name])) return null;
            $enabled[$name] = true;
        }
        if (!isset($enabled[$view])) return null;
        // An explicitly stored legacy content identity always takes priority,
        // even unresolved, withdrawn/private, or conflicting. Never silently replace it.
        $source = '/index.php?view=' . $view;
        $query = splitContentDatabase()->prepare('SELECT old_path FROM content_redirects WHERE site_id=:site');
        $query->execute(['site'=>$siteId]);
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $oldPath) {
            if (is_string($oldPath) && splitRedirectQueryAliasSource($oldPath) === $source) return null;
        }
        return $routes[$view] . ($search === null || $search === '' ? '' : '?' . http_build_query(['q'=>$search], '', '&', PHP_QUERY_RFC3986));
    } catch (Throwable) {
        return null;
    }
}
