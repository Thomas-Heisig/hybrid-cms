<?php
declare(strict_types=1);

require_once __DIR__ . '/split-runtime.php';

/** All grants stay outside the instance, its Git tree, and full-instance backups. */
function cmsMcpGrantPath(): ?string
{
    $path = getenv('CMS_MCP_GRANT_FILE');
    if ($path === false || $path === '') {
        return null;
    }
    $directory = dirname($path);
    $resolved = realpath($directory);
    $root = splitRuntimeRoot();
    $normalize = static fn(string $value): string => PHP_OS_FAMILY === 'Windows'
        ? strtolower(str_replace('/', '\\', rtrim($value, '/\\'))) : rtrim($value, '/');
    if ($resolved === false || !is_dir($resolved) || is_link($directory)
        || $normalize($directory) !== $normalize($resolved)
        || basename($path) !== '.env.cms-mcp-grant') {
        throw new RuntimeException('MCP grant location is not configured securely.');
    }
    $parent = $normalize($resolved);
    $instance = $normalize($root);
    if ($parent === $instance || str_starts_with($parent, $instance . DIRECTORY_SEPARATOR)
        || (PHP_OS_FAMILY !== 'Windows' && (fileperms($resolved) & 0077) !== 0)) {
        throw new RuntimeException('MCP grant directory must be private and outside the instance.');
    }
    return $resolved . DIRECTORY_SEPARATOR . basename($path);
}

function cmsMcpScopes(): array
{
    return ['content:read', 'content:draft', 'content:review', 'content:publish', 'media:read', 'maintenance:read', 'mail:read'];
}

function cmsMcpValidateScopes(array $scopes): void
{
    if (!array_is_list($scopes) || $scopes === [] || count($scopes) > count(cmsMcpScopes())
        || count(array_unique(array_filter($scopes, 'is_string'))) !== count($scopes)
        || array_diff($scopes, cmsMcpScopes()) !== []
        || (in_array('content:publish', $scopes, true) && !in_array('content:read', $scopes, true))) {
        throw new InvalidArgumentException('Invalid MCP scope list.');
    }
}

/** Delegation is to an existing, dedicated, active editor, never an administrator. */
function cmsMcpEditorPasswordVersion(string $site, string $actor): ?string
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $actor) !== 1) {
        return null;
    }
    $query = splitCmsDatabase()->prepare(
        "SELECT u.password_hash FROM cms_users u JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id "
        . "WHERE u.site_id = :site AND u.user_id = :actor AND u.status = 'active' AND r.role_key = 'editor' "
        . "AND NOT EXISTS (SELECT 1 FROM cms_user_roles a WHERE a.site_id = u.site_id AND a.user_id = u.user_id AND a.role_key = 'admin')"
    );
    $query->execute(['site' => $site, 'actor' => $actor]);
    $hash = $query->fetchColumn();
    return is_string($hash) ? hash('sha256', $hash) : null;
}

function cmsMcpReadGrant(): ?array
{
    $path = cmsMcpGrantPath();
    if ($path === null || (!file_exists($path) && !is_link($path))) {
        return null;
    }
    if (is_link($path) || !is_file($path) || !is_readable($path)
        || (PHP_OS_FAMILY !== 'Windows' && (fileperms($path) & 0077) !== 0)) {
        throw new RuntimeException('MCP grant is not securely readable.');
    }
    $bytes = file_get_contents($path, false, null, 0, 4097);
    if (!is_string($bytes) || strlen($bytes) > 4096) {
        throw new RuntimeException('MCP grant is not readable.');
    }
    $grant = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR);
    $keys = ['schema', 'site_id', 'actor', 'password_version', 'token_hash', 'scopes', 'issued', 'expires'];
    if (!is_array($grant) || array_diff(array_keys($grant), $keys) !== []
        || array_diff($keys, array_keys($grant)) !== [] || $grant['schema'] !== 1
        || !is_string($grant['site_id']) || !is_string($grant['actor'])
        || preg_match('/\A[a-f0-9]{32}\z/D', $grant['actor']) !== 1
        || !is_string($grant['password_version']) || !is_string($grant['token_hash'])
        || preg_match('/\A[a-f0-9]{64}\z/D', $grant['password_version']) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $grant['token_hash']) !== 1
        || !is_int($grant['issued']) || !is_int($grant['expires'])
        || $grant['issued'] > time() || $grant['expires'] <= $grant['issued']
        || $grant['expires'] - $grant['issued'] > 90 * 86400 || !is_array($grant['scopes'])) {
        throw new RuntimeException('MCP grant is invalid.');
    }
    cmsMcpValidateScopes($grant['scopes']);
    return $grant;
}

/** Never accept cookies, query credentials, forwarded TLS headers or client-provided actor IDs. */
function cmsMcpAuthenticate(string $authorization): ?array
{
    if (preg_match('/\ABearer (hcms_[a-f0-9]{64})\z/D', $authorization, $match) !== 1) {
        return null;
    }
    $grant = cmsMcpReadGrant();
    if ($grant === null || time() >= $grant['expires']
        || !hash_equals($grant['token_hash'], hash('sha256', $match[1]))) {
        return null;
    }
    $site = splitSiteInstance();
    if ($grant['site_id'] !== $site['site_id']) {
        return null;
    }
    $version = cmsMcpEditorPasswordVersion($site['site_id'], $grant['actor']);
    if ($version === null || !hash_equals($grant['password_version'], $version)) {
        return null;
    }
    return ['site' => $site['site_id'], 'actor' => $grant['actor'], 'scopes' => $grant['scopes']];
}

/** Called only by CLI or an authenticated admin's CSRF-protected action. */
function cmsMcpIssueGrant(string $actor, int $days, array $scopes): string
{
    cmsMcpValidateScopes($scopes);
    if (in_array('mail:read', $scopes, true)) throw new InvalidArgumentException('E-Mail-Lesen erfordert neue OAuth-Freigabe mit Postfachauswahl.');
    if ($days < 1 || $days > 90) {
        throw new InvalidArgumentException('Grant lifetime must be 1–90 days.');
    }
    $path = cmsMcpGrantPath();
    if ($path === null || is_link($path) || (file_exists($path) && !is_file($path))) {
        throw new RuntimeException('MCP grant location is not available.');
    }
    $site = splitSiteInstance()['site_id'];
    $passwordVersion = cmsMcpEditorPasswordVersion($site, $actor);
    if ($passwordVersion === null) {
        throw new InvalidArgumentException('An active editor account without administrator role is required.');
    }
    $token = 'hcms_' . bin2hex(random_bytes(32));
    $now = time();
    $grant = ['schema' => 1, 'site_id' => $site, 'actor' => $actor,
        'password_version' => $passwordVersion, 'token_hash' => hash('sha256', $token),
        'scopes' => $scopes, 'issued' => $now, 'expires' => $now + 86400 * $days];
    $json = json_encode($grant, JSON_THROW_ON_ERROR);
    $mask = umask(0077);
    $temporary = null;
    try {
        $temporary = tempnam(dirname($path), '.env.cms-mcp-');
        if (!is_string($temporary) || realpath(dirname($temporary)) !== realpath(dirname($path))
            || !chmod($temporary, 0600) || file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
            || !rename($temporary, $path)) {
            throw new RuntimeException('MCP grant could not be saved atomically.');
        }
    } finally {
        if (is_string($temporary) && is_file($temporary)) {
            unlink($temporary);
        }
        umask($mask);
    }
    return $token;
}

function cmsMcpRevokeGrant(): void
{
    $path = cmsMcpGrantPath();
    if ($path === null || is_link($path) || (file_exists($path) && (!is_file($path) || !unlink($path)))) {
        throw new RuntimeException('MCP grant could not be revoked.');
    }
}
