<?php
declare(strict_types=1);

namespace HybridCms\Redirects;

function normalizePath(string $path): string
{
    $path = trim($path);
    if ($path === '') {
        return '';
    }
    $path = '/' . ltrim($path, '/');
    $path = preg_replace('~/+~', '/', $path) ?? $path;
    $parts = parse_url($path);
    $pathname = is_array($parts) ? (string)($parts['path'] ?? '/') : $path;
    $query = is_array($parts) && isset($parts['query']) ? '?' . $parts['query'] : '';
    $pathname = rtrim($pathname, '/') ?: '/';
    return strtolower($pathname) . $query;
}

function targetSlug(string $target): ?string
{
    $target = normalizePath($target);
    $query = parse_url($target, PHP_URL_QUERY);
    if (is_string($query) && preg_match('/(?:^|&)seite=([^&]+)/', $query, $matches)) {
        $slug = rawurldecode($matches[1]);
    } else {
        $slug = trim($target, '/');
        if ($slug === '' || str_contains($slug, '/')) {
            return null;
        }
    }
    return preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) ? $slug : null;
}

function oldPathForSlug(string $slug): string
{
    return '/' . strtolower(trim($slug, '/'));
}

function newPathForSlug(string $slug): string
{
    return '/index.php?seite=' . rawurlencode(strtolower(trim($slug, '/')));
}

function validateRedirect(array $input): array
{
    $old = normalizePath((string)($input['old_path'] ?? ''));
    $new = normalizePath((string)($input['new_path'] ?? ''));
    $source = (string)($input['source'] ?? 'manual');
    if ($old === '' || $new === '' || !str_starts_with($old, '/') || !str_starts_with($new, '/')) {
        throw new \InvalidArgumentException('Alter und neuer Pfad sind erforderlich.');
    }
    if (!in_array($source, ['manual', 'wordpress', 'slug_change'], true)) {
        throw new \InvalidArgumentException('Ungültige Redirect-Quelle.');
    }
    return [
        'old_path' => $old,
        'new_path' => $new,
        'source' => $source,
    ];
}
