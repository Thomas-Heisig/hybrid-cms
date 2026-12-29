<?php
declare(strict_types=1);

require_once __DIR__ . '/split-project-catalog.php';
require_once __DIR__ . '/split-cms-version.php';
require_once __DIR__ . '/split-search-metadata.php';

/** An operator-owned, private registry. The CMS editor never supplies an executable path or URL. */
function splitApplicationRegistry(): array
{
    try { $path = dirname(splitProjectPrivatePath('registry')) . DIRECTORY_SEPARATOR . 'application-routes.json'; }
    catch (SplitRuntimeException) { return []; }
    $data = splitProjectReadJson($path);
    if ($data === null) return [];
    if (count($data) !== 3 || ($data['schema_version'] ?? null) !== 1 || ($data['site_id'] ?? null) !== splitSiteConfig()['site_id']
        || !is_array($data['applications'] ?? null) || !array_is_list($data['applications']) || count($data['applications']) > 32) {
        throw new InvalidArgumentException('Ungültige lokale Anwendungsregistrierung.');
    }
    $result = [];
    $validLabel = static fn(mixed $label): bool => is_string($label) && trim($label) !== '' && strlen($label) <= 120
        && mb_check_encoding($label, 'UTF-8') && preg_match('/[\p{C}<>]/u', $label) === 0;
    foreach ($data['applications'] as $entry) {
        if (!is_array($entry) || !splitProjectId($entry['key'] ?? null) || isset($result[$entry['key']])
            || !$validLabel($entry['label'] ?? null) || !is_bool($entry['public'] ?? null)) {
            throw new InvalidArgumentException('Ungültige Anwendungsfreigabe.');
        }
        $labels = $entry['labels'] ?? [];
        if (!is_array($labels) || count($labels) > 8) throw new InvalidArgumentException('Ungültige Anwendungsbeschriftungen.');
        foreach ($labels as $locale => $label) {
            if (!is_string($locale) || splitLocaleNormalize($locale) !== $locale || !$validLabel($label)) {
                throw new InvalidArgumentException('Ungültige Anwendungsbeschriftung.');
            }
        }
        $common = ['key','label','labels','kind','public'];
        if (($entry['kind'] ?? null) === 'adapter') {
            if (array_diff(array_keys($entry), [...$common,'route','sha256']) !== []
                || !is_string($entry['route'] ?? null) || !splitProjectSha256($entry['sha256'] ?? null)
                || preg_match('~\A/[a-z][a-z0-9-]{0,62}\.php\z~D', $entry['route']) !== 1
                // Core/administrative, credential, upload, update and other protected entry points are never application links.
                || preg_match('~\A/(?:admin|api|auth|login|logout|mcp|setup|password|token|credential|private|backup|restore|cache|diagnose|health|live|preview|theme|media|oauth|bootstrap|index|robots|sitemap|search-metadata|callback|session|config|secret|owner|internal|protected|debug|cron|update|delete|download|upload|webhook|billing|payment)(?:-|\.)~D', $entry['route']) === 1) {
                throw new InvalidArgumentException('Unzulässiger Adapterbezug.');
            }
        } elseif (($entry['kind'] ?? null) === 'project') {
            if (array_diff(array_keys($entry), [...$common,'project_id']) !== [] || !splitProjectId($entry['project_id'] ?? null)) {
                throw new InvalidArgumentException('Ungültiger Projektbezug.');
            }
        } else throw new InvalidArgumentException('Unbekannte Anwendungsart.');
        $entry['labels'] = $labels;
        $result[$entry['key']] = $entry;
    }
    ksort($result, SORT_STRING);
    return $result;
}

/** A valid installed program pin distinguishes site-owned wrappers from managed CMS routes.
 * This is not a signature or a complete safety audit of an operator-owned application. */
function splitApplicationManagedPaths(): ?array
{
    if (splitCmsVersionIdentity() === null) return null;
    $path = splitRuntimeRoot() . '/split-program-manifest.json';
    clearstatcache(true, $path);
    if (is_link($path) || !is_file($path) || !is_readable($path) || filesize($path) > 2097152) return null;
    $raw = file_get_contents($path, false, null, 0, 2097153);
    if (!is_string($raw) || strlen($raw) > 2097152) return null;
    $manifest = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    if (($manifest['format'] ?? null) !== 'hybrid-cms-split-program' || ($manifest['schema_version'] ?? null) !== 5
        || ($manifest['source_commit'] ?? null) !== splitCmsVersionIdentity()['commit'] || !is_array($manifest['files'] ?? null)
        || count($manifest['files']) > 4000 || !isset($manifest['files']['public/index.php'])) return null;
    return array_fill_keys(array_keys($manifest['files']), true);
}

/** Verify only registered wrapper bytes, not its execution. No include, proxy, fetch or authentication change. */
function splitApplicationAdapterHref(array $entry, array $managed, int &$total): ?string
{
    $route = $entry['route'];
    $relative = 'public' . $route;
    if (isset($managed[$relative]) || in_array($route, ['/bilderbibliothek.php','/calculator.php','/captions.php','/chronologie.php','/contact.php','/gallery.php','/projects.php','/suche.php','/workshop.php'], true)) return null;
    $root = splitRuntimeRoot(); $public = $root . DIRECTORY_SEPARATOR . 'public';
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    clearstatcache(true, $path);
    if (is_link($public) || realpath($public) !== $public || is_link($path) || realpath($path) !== $path
        || !is_file($path) || !is_readable($path)) return null;
    $bytes = @filesize($path);
    if (!is_int($bytes) || $bytes < 1 || $bytes > 1048576 || ($total += $bytes) > 4194304) return null;
    $hash = @hash_file('sha256', $path);
    if (!is_string($hash) || !hash_equals($entry['sha256'], $hash)) return null;
    $base = splitPublicBaseUrl();
    $mount = $base === null ? '/' : (parse_url($base, PHP_URL_PATH) ?: '/');
    return $mount . ltrim($route, '/');
}

/** Public target projection: only explicitly registered public entry points which are
 * still verified. Unknown/retracted/tampered entries disappear, not turn into raw links. */
function splitApplicationPublicTargets(): array
{
    try { $registry = splitApplicationRegistry(); }
    catch (Throwable) { error_log('Application navigation registry invalid; application links unavailable.'); return []; }
    if ($registry === []) return [];
    $managed = null; $projects = null; $total = 0; $result = [];
    foreach ($registry as $key => $entry) {
        if (!$entry['public']) continue;
        try {
            if ($entry['kind'] === 'adapter') {
                $managed ??= splitApplicationManagedPaths() ?? [];
                $href = $managed === [] ? null : splitApplicationAdapterHref($entry, $managed, $total);
            } else {
                if ($projects === null) {
                    $projects = [];
                    $registrations = splitProjectRegistry();
                    foreach (splitProjectPublicCards($registrations, splitProjectCatalogState()) as $card) {
                        if (($registrations[$card['id']]['source_type'] ?? '') !== 'external') $projects[$card['id']] = $card;
                    }
                }
                $project = $projects[$entry['project_id']] ?? null;
                // The existing project registry has already verified the exact canonical local path.
                $href = is_array($project) ? '/projekte/' . $entry['project_id'] . '/' : null;
            }
        } catch (Throwable) { $href = null; }
        if ($href !== null) $result['app:' . $key] = ['href'=>$href,'label'=>$entry['label'],'labels'=>$entry['labels']];
    }
    return $result;
}

function splitApplicationLabel(array $application, string $locale): string
{
    return $application['labels'][$locale] ?? $application['labels'][substr($locale,0,2)] ?? $application['label'];
}
