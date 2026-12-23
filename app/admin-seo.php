<?php
declare(strict_types=1);

namespace HybridCms\AdminSeo;

/** Editor-only aid. No SEO shadow record or public exposure of working fields. */
function classicPublished(\StarterStorage $store, ?array $saved): ?array
{
    $pointer = (int)($saved['published_version_id'] ?? 0);
    if ($saved === null || $pointer < 1) {
        return null;
    }
    $version = $store->getVersion((int)$saved['id'], $pointer);
    $slug = $version['snapshot']['slug'] ?? null;
    $projection = is_string($slug) ? $store->publicPage($slug) : null;
    return $projection !== null && (int)$projection['id'] === (int)$saved['id'] ? $projection : null;
}

function relativeAddress(array $working, bool $structured): string
{
    $slug = $working['slug'] ?? '';
    if (!is_string($slug) || strlen($slug) > 100 || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)) {
        return '';
    }
    if ($structured) {
        return ($working['type'] === 'topic' ? 'topics.php' : 'structured.php') . '?slug=' . rawurlencode($slug);
    }
    return 'index.php?seite=' . rawurlencode($slug);
}

function lengthHint(string $value, int $recommended, string $missing): string
{
    $length = mb_strlen(trim($value), 'UTF-8');
    if ($length === 0) {
        return $missing;
    }
    return $length . ' Zeichen' . ($length > $recommended ? ' · Kürzung prüfen (Orientierung: ' . $recommended . ').' : ' · im Orientierungsbereich.');
}

function render(array $working, ?array $published, bool $structured): void
{
    $base = \starterPublicBaseUrl();
    $title = (string)($working['title'] ?? '');
    $description = (string)($working[$structured ? 'summary' : 'excerpt'] ?? '');
    $route = relativeAddress($working, $structured);
    $plannedAddress = $route === '' ? 'Noch keine gültige Adresse.' : ($base ?? '') . $route;
    $publishedMeta = $published !== null && $base !== null
        ? \starterContentMetadata($base, $published) : null;
    require __DIR__ . '/views/admin-seo-preview.php';
}
