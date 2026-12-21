<?php
declare(strict_types=1);

namespace HybridCms\ContentUpdate;

use Closure;
use JsonException;
use RuntimeException;
use StarterStorage;
use Throwable;

const MAX_BYTES = 1_048_576;
const MAX_ENTRIES = 250;
const FORMAT = 'hybrid-cms-content-update-v1';
const FIELD_LIMITS = ['slug'=>100, 'title'=>180, 'excerpt'=>1000, 'body'=>65536, 'type'=>10, 'body_format'=>10];

final class ContentUpdateException extends RuntimeException {}

/** Fixed GitHub host, immutable commit and an independent locally configured digest. */
function source(array $config): array
{
    requireKeys($config, ['repository','commit','path','sha256'], 'Quellenkonfiguration');
    foreach ($config as $value) {
        if (!is_string($value)) {
            throw new ContentUpdateException('Die Quellenkonfiguration muss Textwerte enthalten.');
        }
    }
    if (!preg_match('~\A[A-Za-z0-9][A-Za-z0-9-]{0,38}/[A-Za-z0-9_][A-Za-z0-9_.-]{0,99}\z~D', $config['repository'])
        || str_contains($config['repository'], '..') || str_ends_with($config['repository'], '.')
        || !preg_match('/\A[a-f0-9]{40}\z/D', $config['commit'])
        || !preg_match('/\A[a-f0-9]{64}\z/D', $config['sha256'])
        || strlen($config['path']) > 240
        || !preg_match('~\A(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\.json\z~D', $config['path'])
        || str_contains($config['path'], '..')) {
        throw new ContentUpdateException('GitHub-Repository, vollständiger Commit, JSON-Pfad oder SHA-256 sind ungültig.');
    }
    return $config;
}

function configuredSource(): array
{
    return source(\starterReadJson(\starterPrivateFile('content-update-source.json'), 4096));
}

function requireKeys(array $object, array $keys, string $kind): void
{
    if (array_diff(array_keys($object), $keys) !== [] || array_diff($keys, array_keys($object)) !== []) {
        throw new ContentUpdateException($kind . ': Die erwarteten Felder stimmen nicht überein.');
    }
}

function githubUrl(array $config): string
{
    $config = source($config);
    return 'https://raw.githubusercontent.com/' . $config['repository'] . '/'
        . $config['commit'] . '/' . $config['path'];
}

function fetchGitHubJson(string $url, int $limit): string
{
    if (!function_exists('curl_init')) {
        throw new ContentUpdateException('Für den GitHub-Abruf fehlt die PHP-cURL-Erweiterung.');
    }
    // Defense in depth: this helper must never fetch a user-supplied host or a redirect.
    if (!str_starts_with($url, 'https://raw.githubusercontent.com/')) {
        throw new ContentUpdateException('Nicht erlaubte Abrufadresse.');
    }
    $handle = curl_init($url);
    if ($handle === false) {
        throw new ContentUpdateException('GitHub-Abruf konnte nicht vorbereitet werden.');
    }
    $bytes = '';
    if (!curl_setopt_array($handle, [
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_PROXY=>'',
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT=>4,
        CURLOPT_TIMEOUT=>12,
        CURLOPT_MAXFILESIZE=>$limit,
        CURLOPT_USERAGENT=>'Hybrid-CMS Inhaltsupdate',
        CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$bytes, $limit): int {
            if (strlen($chunk) > $limit - strlen($bytes)) {
                return 0;
            }
            $bytes .= $chunk;
            return strlen($chunk);
        },
    ])) {
        throw new ContentUpdateException('GitHub-Abruf konnte nicht sicher konfiguriert werden.');
    }
    if (curl_exec($handle) !== true || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
        throw new ContentUpdateException('GitHub lieferte kein zulässiges Paket; Adresse, Freigabe und Größenlimit prüfen.');
    }
    return $bytes;
}

function pull(array $config, ?Closure $transport = null): string
{
    $config = source($config);
    $read = $transport ?? fetchGitHubJson(...);
    $bytes = $read(githubUrl($config), MAX_BYTES);
    if (strlen($bytes) > MAX_BYTES || !hash_equals($config['sha256'], hash('sha256', $bytes))) {
        throw new ContentUpdateException('Die Paket-Prüfsumme stimmt nicht mit der freigegebenen Quelle überein.');
    }
    return $bytes;
}

function decode(string $bytes): array
{
    if ($bytes === '' || strlen($bytes) > MAX_BYTES) {
        throw new ContentUpdateException('Nur JSON-Inhaltspakete bis 1 MiB sind zugelassen.');
    }
    try {
        $package = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ContentUpdateException('Das Inhaltspaket ist kein gültiges UTF-8-JSON.');
    }
    if (!is_array($package)) {
        throw new ContentUpdateException('Das Inhaltspaket enthält kein Objekt.');
    }
    requireKeys($package, ['format','entries'], 'Inhaltspaket');
    if ($package['format'] !== FORMAT || !is_array($package['entries']) || !array_is_list($package['entries'])
        || count($package['entries']) === 0 || count($package['entries']) > MAX_ENTRIES) {
        throw new ContentUpdateException('Format oder Anzahl der Beiträge im Inhaltspaket ist nicht zugelassen.');
    }
    $entries = [];
    foreach ($package['entries'] as $entry) {
        $item = entry($entry);
        if (isset($entries[$item['slug']])) {
            throw new ContentUpdateException('Eine Adresse kommt im Inhaltspaket mehrfach vor.');
        }
        $entries[$item['slug']] = $item;
    }
    ksort($entries, SORT_STRING);
    return array_values($entries);
}

function entry(mixed $entry): array
{
    if (!is_array($entry)) {
        throw new ContentUpdateException('Ein Beitrag ist kein gültiges Objekt.');
    }
    requireKeys($entry, array_keys(FIELD_LIMITS), 'Beitrag');
    $result = [];
    foreach (FIELD_LIMITS as $field => $limit) {
        $value = $entry[$field];
        if (!is_string($value) || mb_strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1
            || (in_array($field, ['title','slug'], true) && preg_match('/[\r\n\t]/', $value) === 1)) {
            throw new ContentUpdateException('Ein Beitragsfeld ist ungültig oder zu lang.');
        }
        $result[$field] = $value;
    }
    if (!preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $result['slug']) || trim($result['title']) === ''
        || !in_array($result['type'], ['page','post','project'], true)
        || !in_array($result['body_format'], ['plain','structured'], true)) {
        throw new ContentUpdateException('Beitragsadresse, Titel, Typ oder Textformat ist ungültig.');
    }
    return $result;
}

/** Never copy internal history or identifiers into the plan. */
function sameFields(array $a, array $b): bool
{
    foreach (FIELD_LIMITS as $field => $limit) {
        $fallback = $field === 'body_format' ? 'plain' : null;
        if (($a[$field] ?? $fallback) !== ($b[$field] ?? $fallback)) {
            return false;
        }
    }
    return true;
}

function compare(array $entries, array $site): array
{
    $current = [];
    $reserved = [];
    foreach ($site['content'] as $row) {
        $current[$row['slug']] = $row;
    }
    foreach ($site['structured_content'] as $row) {
        $reserved[$row['slug']] = true;
    }
    foreach (['working_drafts','structured_versions'] as $key) {
        foreach ($site[$key] ?? [] as $row) {
            $snapshot = $row['snapshot'] ?? null;
            if (is_string($snapshot)) {
                $snapshot = json_decode($snapshot, true);
            }
            if (!is_array($snapshot) || !is_string($snapshot['slug'] ?? null)) {
                continue;
            }
            $slug = $snapshot['slug'];
            $saved = $current[$slug] ?? null;
            if ($key === 'structured_versions' || $saved === null || (int)$saved['id'] !== (int)$row['content_id']
                || !sameFields($saved, $snapshot)) {
                $reserved[$slug] = true;
            }
        }
    }
    foreach ($site['redirects'] as $row) {
        $old = $row['old_path'] ?? '';
        if (preg_match('~\A/(?:index\.php\?seite=)?([a-z0-9]+(?:-[a-z0-9]+)*)(?:/)?\z~D', $old, $m)) {
            $reserved[$m[1]] = true;
        }
    }
    $counts = ['new'=>0,'changed'=>0,'identical'=>0,'conflict'=>0];
    $plan = [];
    foreach ($entries as $item) {
        $slug = $item['slug'];
        $existing = $current[$slug] ?? null;
        $same = $existing !== null && sameFields($existing, $item);
        $state = match (true) {
            isset($reserved[$slug]) || ($existing !== null && $existing['status'] !== 'published') => 'conflict',
            $same => 'identical',
            $existing !== null => 'changed',
            default => 'new',
        };
        $counts[$state]++;
        $plan[] = ['state'=>$state,'entry'=>$item];
    }
    return ['counts'=>$counts,'plan'=>$plan];
}

function stage(StarterStorage $store, string $kind, ?string $upload = null): array
{
    if (!in_array($kind, ['github','manual'], true)) {
        throw new ContentUpdateException('Unbekannte Inhaltsquelle.');
    }
    return \starterLocked('content-update.lock', LOCK_EX | LOCK_NB, static function () use ($store, $kind, $upload): array {
        $config = $kind === 'github' ? configuredSource() : null;
        $bytes = $config === null ? ($upload ?? '') : pull($config);
        $entries = decode($bytes);
        $result = compare($entries, $store->exportSnapshot()) + [
            'kind'=>$kind, 'commit'=>$config['commit'] ?? null, 'sha256'=>hash('sha256', $bytes), 'checked_at'=>gmdate('c'),
        ];
        \starterAtomicJson(\starterPrivateFile('content-update-plan.json'), $result);
        return $result;
    });
}
