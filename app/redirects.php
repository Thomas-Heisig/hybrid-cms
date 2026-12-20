<?php
declare(strict_types=1);

namespace HybridCms\Redirects;

function normalizePath(string $path): string
{
    $path = trim($path);
    if ($path === '' || strlen($path) > 255 || preg_match('/[\x00-\x20\x7f\\\\#]/', $path) ||
        preg_match('~\A[a-z][a-z0-9+.-]*:~i', $path)) {
        return '';
    }
    $path = '/' . ltrim($path, '/');
    $path = preg_replace('~/+~', '/', $path) ?? $path;
    $parts = parse_url($path);
    $pathname = is_array($parts) ? (string)($parts['path'] ?? '/') : $path;
    $query = is_array($parts) && isset($parts['query']) ? '?' . $parts['query'] : '';
    $pathname = rtrim($pathname, '/') ?: '/';
    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $pathname)) { return ''; }
    return strtolower($pathname) . $query;
}

function targetSlug(string $target): ?string
{
    $target = normalizePath($target);
    $canonicalPrefix = '/index.php?seite=';
    $slug = str_starts_with($target, $canonicalPrefix)
        ? substr($target, strlen($canonicalPrefix))
        : substr($target, 1);
    return strlen($slug) <= 100 && preg_match('~\A[a-z0-9]+(?:-[a-z0-9]+)*\z~D', $slug)
        ? $slug
        : null;
}

function sourceKey(string $path): string
{
    $path = normalizePath($path);
    if (str_starts_with($path, '/index.php?seite=')) {
        $slug = targetSlug($path);
        if ($slug !== null) { return oldPathForSlug($slug); }
    }
    return $path;
}

/** Never use the incoming host or forwarding headers to construct Location. */
function mountPath(): string
{
    $configured = \starter_public_base_url();
    $directory = '';
    if ($configured !== null) {
        $path = parse_url($configured, PHP_URL_PATH);
        $directory = is_string($path) && $path !== '' ? $path : '/';
    } else {
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        if (is_string($script) && preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*index\.php\z~D', $script)) {
            $directory = substr($script, 0, -strlen('index.php'));
        }
    }
    return is_string($directory) && preg_match('~\A/(?:[A-Za-z0-9_.-]+/)*\z~D', $directory) &&
        !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $directory) ? $directory : '/';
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
    $old = is_string($input['old_path'] ?? null) ? sourceKey($input['old_path']) : '';
    $slug = is_string($input['new_path'] ?? null) ? targetSlug($input['new_path']) : null;
    $source = $input['source'] ?? 'manual';
    if ($old === '' || in_array($old, ['/', '/index.php'], true) || $slug === null) {
        throw new \InvalidArgumentException('Ein alter, nicht reservierter Pfad und ein internes Inhaltsziel sind erforderlich.');
    }
    if ($old === oldPathForSlug($slug)) {
        throw new \InvalidArgumentException('Ein Redirect darf nicht auf sich selbst zeigen.');
    }
    $new = newPathForSlug($slug);
    if (!in_array($source, ['manual', 'wordpress', 'slug_change'], true)) {
        throw new \InvalidArgumentException('Ungültige Redirect-Quelle.');
    }
    return [
        'old_path' => $old,
        'new_path' => $new,
        'source' => $source,
    ];
}
