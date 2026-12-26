<?php
declare(strict_types=1);

namespace HybridCms\LinkAudit;

function markupLinks(string $html): array
{
    if ($html === '') { return ['links'=>[], 'anchors'=>[]]; }
    $document = new \DOMDocument();
    if (!$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new \RuntimeException('Öffentliche Links konnten nicht gelesen werden.');
    }
    $links = [];
    foreach ($document->getElementsByTagName('a') as $anchor) {
        if ($anchor->hasAttribute('href')) { $links[] = $anchor->getAttribute('href'); }
    }
    $anchors = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element->hasAttribute('id')) { $anchors[$element->getAttribute('id')] = true; }
    }
    return ['links'=>$links, 'anchors'=>$anchors];
}

function localAddress(string $address, string $source, ?string $base): ?array
{
    if ($address === '' || strlen($address) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $address)) {
        return null;
    }
    $url = parse_url($address);
    if (!is_array($url) || isset($url['user']) || isset($url['pass'])) { return null; }
    $absolute = isset($url['scheme']) || isset($url['host']) || str_starts_with($address, '//');
    $origin = $base === null ? null : parse_url($base);
    $mount = $origin === null ? '' : rtrim($origin['path'] ?? '', '/');
    if ($absolute && ($origin === null || !isset($url['host'])
        || ($url['scheme'] ?? 'https') !== 'https'
        || strcasecmp($url['host'], $origin['host']) !== 0
        || ($url['port'] ?? 443) !== ($origin['port'] ?? 443))) {
        return null;
    }
    $path = $url['path'] ?? '';
    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|%(?:2f|5c|00|2e)~i', $path)) { return null; }
    $query = $url['query'] ?? null;
    if (!$absolute && $path === '') {
        $current = parse_url($source);
        $path = $current['path'] ?? '/index.php';
        $query ??= $current['query'] ?? null;
    } elseif ($absolute || str_starts_with($path, '/')) {
        $path = $path ?: '/';
        if ($mount !== '') {
            if ($path !== $mount && !str_starts_with($path, $mount . '/')) { return null; }
            $path = substr($path, strlen($mount)) ?: '/';
        }
    } else {
        $path = '/' . ltrim($path, '/');
    }
    return ['address'=>$path . ($query === null ? '' : '?' . $query), 'fragment'=>$url['fragment'] ?? null];
}
