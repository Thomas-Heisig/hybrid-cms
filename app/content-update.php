<?php
declare(strict_types=1);

namespace HybridCms\ContentUpdate;

require_once __DIR__ . '/classic-topics.php';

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
    if ($package['format'] !== FORMAT || !is_array($package['entries'])) {
        throw new ContentUpdateException('Format des Inhaltspakets ist nicht zugelassen.');
    }
    return validatedEntries($package['entries']);
}

/** Both storage implementations validate the entire batch before touching any row. */
function validatedEntries(array $proposals): array
{
    if (!array_is_list($proposals) || count($proposals) === 0 || count($proposals) > MAX_ENTRIES) {
        throw new ContentUpdateException('Anzahl der Beiträge im Inhaltspaket ist nicht zugelassen.');
    }
    $entries = [];
    foreach ($proposals as $proposal) {
        $item = entry($proposal);
        if (isset($entries[$item['slug']])) {
            throw new ContentUpdateException('Eine Adresse kommt im Inhaltspaket mehrfach vor.');
        }
        $entries[$item['slug']] = $item;
    }
    ksort($entries, SORT_STRING);
    if (strlen(canonicalEntries(array_values($entries))) > MAX_BYTES) {
        throw new ContentUpdateException('Die Beiträge überschreiten zusammen 1 MiB.');
    }
    return array_values($entries);
}

function validatedTopicAssignments(array $entries, array $assignments): array
{
    $slugs = array_fill_keys(array_column($entries, 'slug'), true);
    foreach ($assignments as $slug => $assignment) {
        $validated = \HybridCms\ClassicTopics\assignment(['classic_topics'=>$assignment]);
        if (!is_string($slug) || !isset($slugs[$slug]) || $validated === null) {
            throw new ContentUpdateException('Ungültige Themenzuordnung für den Entwurfsimport.');
        }
        $assignments[$slug] = $validated;
    }
    return $assignments;
}

function canonicalEntries(array $entries): string
{
    return json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || strlen($value) > $limit || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) === 1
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
            'generation'=>bin2hex(random_bytes(16)), 'entries_sha256'=>hash('sha256', canonicalEntries($entries)),
        ];
        \starterAtomicJson(\starterPrivateFile('content-update-plan.json'), $result);
        return $result;
    });
}

/** Addresses below belong to this installation but are never updated or reused by the importer. */
function occupiedSlugs(array $rowGroups, array $working, array $redirects): array
{
    $reserved = [];
    foreach ($rowGroups as $rows) {
        foreach ($rows as $row) {
            if (is_string($row['slug'] ?? null)) {
                $reserved[$row['slug']] = true;
            }
        }
    }
    foreach ($working as $row) {
        $snapshot = $row['snapshot'] ?? null;
        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true, 12, JSON_THROW_ON_ERROR);
        }
        if (is_array($snapshot) && is_string($snapshot['slug'] ?? null)) {
            $reserved[$snapshot['slug']] = true;
        }
    }
    foreach ($redirects as $row) {
        $old = $row['old_path'] ?? '';
        if (!is_string($old)) {
            continue;
        }
        $slug = \HybridCms\Redirects\targetSlug($old);
        if ($slug === null && preg_match('~\A/\?seite=([a-z0-9]+(?:-[a-z0-9]+)*)\z~D', $old, $m)) {
            $slug = $m[1];
        }
        if ($slug !== null) {
            $reserved[$slug] = true;
        }
    }
    return $reserved;
}

/** Only the filesystem/database adapter provides this callback, inside its native transaction. */
function createOnly(array $drafts, array $occupied, Closure $insert): array
{
    $result = ['created'=>[], 'skipped'=>[]];
    foreach ($drafts as $proposal) {
        $slug = $proposal['slug'];
        if (isset($occupied[$slug])) {
            $result['skipped'][] = $slug;
        } else {
            // Status is not a package field, even when supplied via a direct backend call.
            $insert($proposal + ['status'=>'draft']);
            $result['created'][] = $slug;
        }
    }
    return $result;
}

function applyGitHub(StarterStorage $store, string $expectedSha, ?Closure $transport = null): array
{
    return \starterLocked('content-update.lock', LOCK_EX | LOCK_NB, static function () use ($store, $expectedSha, $transport): array {
        $config = configuredSource();
        if (!hash_equals($config['sha256'], $expectedSha)) {
            throw new ContentUpdateException('Die freigegebene Quelle wurde geändert. Bitte die Seite neu laden.');
        }
        $bytes = pull($config, $transport);
        if (configuredSource() !== $config) {
            throw new ContentUpdateException('Die Quellenkonfiguration änderte sich beim Abruf. Nichts wurde übernommen.');
        }
        return applyAndRecord($store, decode($bytes), $config['sha256'], 'github');
    });
}

function applyStaged(StarterStorage $store, string $generation): array
{
    return \starterLocked('content-update.lock', LOCK_EX | LOCK_NB, static function () use ($store, $generation): array {
        $plan = \starterReadJson(\starterPrivateFile('content-update-plan.json'), 2 * MAX_BYTES);
        if (($plan['kind'] ?? '') !== 'manual' || !is_string($plan['generation'] ?? null)
            || !hash_equals($plan['generation'], $generation) || !is_string($plan['sha256'] ?? null)
            || !is_array($plan['plan'] ?? null) || !is_string($plan['entries_sha256'] ?? null)) {
            throw new ContentUpdateException('Der manuelle Prüfbericht ist veraltet. Datei erneut prüfen.');
        }
        $entries = validatedEntries(array_column($plan['plan'], 'entry'));
        if (count($entries) !== count($plan['plan'])
            || !hash_equals($plan['entries_sha256'], hash('sha256', canonicalEntries($entries)))) {
            throw new ContentUpdateException('Der vorbereitete Inhalt stimmt nicht mit dem Prüfbericht überein.');
        }
        return applyAndRecord($store, $entries, $plan['sha256'], 'manual');
    });
}

function applyAndRecord(StarterStorage $store, array $entries, string $sha256, string $kind): array
{
    $result = $store->createNewContentDrafts($entries) + ['sha256'=>$sha256, 'kind'=>$kind, 'applied_at'=>gmdate('c')];
    try {
        \starterAtomicJson(\starterPrivateFile('content-update-last-apply.json'), $result);
    } catch (Throwable $error) {
        // The database commit has already succeeded. Never claim that it did not occur.
        $result['log_failed'] = true;
        error_log('CMS content update draft import log unavailable: ' . get_class($error));
    }
    return $result;
}
