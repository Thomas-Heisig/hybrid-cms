<?php
declare(strict_types=1);

/** Login names use a fixed ASCII alphabet. Preserve the exact spelling for legacy accounts. */
function splitLoginIdentity(mixed $value): ?array
{
    if (!is_string($value) || strlen($value) > 64) return null;
    $name = trim($value);
    if (preg_match('/\A[a-zA-Z0-9._-]{1,64}\z/D', $name) !== 1) return null;
    return ['exact' => $name, 'canonical' => strtolower($name)];
}

/**
 * Exact identity takes precedence, including an inactive exact account (no fallback).
 * Existing mixed-case accounts may coexist in older SQLite instances. Only use a
 * case-insensitive alternative when exactly one identity exists in the same site,
 * regardless of status. Never try another account after password verification fails.
 */
function splitFindLoginUser(PDO $cms, string $siteId, array $identity): ?array
{
    $fields = 'SELECT user_id, login_name, display_name, password_hash, status FROM cms_users ';
    $query = $cms->prepare($fields . 'WHERE site_id = :site_id AND login_name = :exact COLLATE BINARY');
    $query->execute(['site_id' => $siteId, 'exact' => $identity['exact']]);
    $exact = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    if (is_array($exact)) return $exact['status'] === 'active' ? $exact : null;

    $query = $cms->prepare($fields . 'WHERE site_id = :site_id AND lower(login_name) = :canonical LIMIT 2');
    $query->execute(['site_id' => $siteId, 'canonical' => $identity['canonical']]);
    $matches = $query->fetchAll(PDO::FETCH_ASSOC);
    $query->closeCursor();
    return count($matches) === 1 && $matches[0]['status'] === 'active' ? $matches[0] : null;
}
