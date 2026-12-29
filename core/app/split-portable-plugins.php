<?php
declare(strict_types=1);

require_once __DIR__ . '/plugins.php';
require_once __DIR__ . '/split-site-config.php';

const SPLIT_PORTABLE_PLUGIN_MAX_JSON = 65536;
const SPLIT_PORTABLE_PLUGIN_MAX_ARCHIVE = 16777216;
const SPLIT_PORTABLE_PLUGIN_MAX_ARCHIVE_ENTRIES = 4096;
const SPLIT_PORTABLE_PLUGIN_MAX_RELEASES = 128;
const SPLIT_PORTABLE_PLUGIN_MAX_REGISTRY = 1048576;
const SPLIT_PORTABLE_PLUGIN_SYSTEMS = ['wordpress', 'drupal', 'joomla', 'hugo', 'generic'];

function splitPortablePluginSource(mixed $source): array
{
    if (!is_array($source) || array_is_list($source)
        || array_diff(array_keys($source), ['system', 'slug', 'version', 'url', 'license', 'archive_sha256']) !== []
        || !is_string($source['system'] ?? null) || !in_array($source['system'], SPLIT_PORTABLE_PLUGIN_SYSTEMS, true)
        || !is_string($source['slug'] ?? null) || preg_match('/\A[a-z0-9][a-z0-9-]{1,39}\z/D', $source['slug']) !== 1) {
        throw new InvalidArgumentException('Das externe Ursprungssystem oder seine Plugin-Kennung ist ungültig.');
    }
    $version = \HybridCms\Plugins\settingText($source['version'] ?? null, 80);
    $license = \HybridCms\Plugins\settingText($source['license'] ?? null, 120);
    $url = \HybridCms\Plugins\settingHttpsUrl($source['url'] ?? null, 2048);
    // Source addresses are informational, never fetched. Reject query/fragment to
    // discourage inadvertently preserving signed URLs or access tokens.
    if ($version === null || $license === null || $url === null
        || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null) {
        throw new InvalidArgumentException('Quellversion, Lizenz und öffentliche HTTPS-Quelladresse ohne Zugangsdaten sind erforderlich.');
    }
    $result = ['system' => $source['system'], 'slug' => $source['slug'], 'version' => $version,
        'url' => $url, 'license' => $license];
    if (array_key_exists('archive_sha256', $source)) {
        if (!is_string($source['archive_sha256']) || preg_match('/\A[a-f0-9]{64}\z/D', $source['archive_sha256']) !== 1) {
            throw new InvalidArgumentException('Der SHA-256-Wert des Originalarchivs ist ungültig.');
        }
        $result['archive_sha256'] = $source['archive_sha256'];
    }
    return $result;
}

function splitPortablePluginPackageDigest(string $path, int $maxBytes): string
{
    clearstatcache(true, $path);
    $size = is_file($path) && !is_link($path) && is_readable($path) ? filesize($path) : false;
    if (!is_int($size) || $size < 1 || $size > $maxBytes) {
        throw new InvalidArgumentException('Die Paketdatei fehlt oder überschreitet die zulässige Größe.');
    }
    $hash = hash_file('sha256', $path);
    if (!is_string($hash)) {
        throw new InvalidArgumentException('Die Paketdatei konnte nicht vollständig geprüft werden.');
    }
    return $hash;
}

function splitPortablePluginReadAdapter(string $path): string
{
    splitPortablePluginPackageDigest($path, SPLIT_PORTABLE_PLUGIN_MAX_JSON);
    $bytes = file_get_contents($path, false, null, 0, SPLIT_PORTABLE_PLUGIN_MAX_JSON + 1);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > SPLIT_PORTABLE_PLUGIN_MAX_JSON) {
        throw new InvalidArgumentException('Das portable JSON-Manifest konnte nicht gelesen werden.');
    }
    return $bytes;
}

/**
 * Inspect only the bounded adapter declaration inside a ZIP. Never extract
 * an archive member, load a native plugin, or execute a supplied script.
 */
function splitPortablePluginZipAdapter(string $path): ?string
{
    if (!class_exists(ZipArchive::class)) {
        throw new InvalidArgumentException('ZIP-Import benötigt die PHP-ZIP-Erweiterung. Portable JSON-Pakete sind weiterhin möglich.');
    }
    $archive = new ZipArchive();
    if ($archive->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
        throw new InvalidArgumentException('Das ZIP-Paket ist ungültig.');
    }
    try {
        if ($archive->numFiles < 1 || $archive->numFiles > SPLIT_PORTABLE_PLUGIN_MAX_ARCHIVE_ENTRIES) {
            throw new InvalidArgumentException('Das ZIP-Paket enthält zu viele oder keine Einträge.');
        }
        $adapter = null;
        $seen = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            $name = $stat['name'] ?? null;
            if (!is_array($stat) || !is_string($name) || $name === '' || strlen($name) > 1024
                || preg_match('/[\x00-\x1F\x7F\\\\]/', $name) === 1 || str_starts_with($name, '/')
                || str_contains($name, ':')
                || in_array('..', explode('/', $name), true)
                || in_array('.', explode('/', $name), true)
                || str_contains($name, '//') || isset($seen[strtolower(rtrim($name, '/'))])) {
                throw new InvalidArgumentException('Das ZIP-Paket enthält einen ungültigen oder doppelt belegten Eintrag.');
            }
            $seen[strtolower(rtrim($name, '/'))] = true;
            if (preg_match('~\A(?:[A-Za-z0-9][A-Za-z0-9._-]{0,127}/)?hybrid-plugin\.json\z~D', $name) !== 1) {
                continue;
            }
            // Only a regular, non-encrypted file may be parsed as the adapter.
            $opsys = $attributes = 0;
            if ($adapter !== null || !is_int($stat['size'] ?? null) || $stat['size'] < 1
                || $stat['size'] > SPLIT_PORTABLE_PLUGIN_MAX_JSON
                || ($stat['encryption_method'] ?? 0) !== 0
                || !$archive->getExternalAttributesIndex($i, $opsys, $attributes)
                || ($opsys === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) !== 0
                    && (($attributes >> 16) & 0170000) !== 0100000)) {
                throw new InvalidArgumentException('Das ZIP-Paket enthält kein eindeutiges reguläres Adaptermanifest.');
            }
            $bytes = $archive->getFromIndex($i, SPLIT_PORTABLE_PLUGIN_MAX_JSON + 1);
            if (!is_string($bytes) || strlen($bytes) !== $stat['size']) {
                throw new InvalidArgumentException('Das Adaptermanifest konnte nicht vollständig gelesen werden.');
            }
            $adapter = $bytes;
        }
        return $adapter;
    } finally {
        $archive->close();
    }
}

function splitPortablePluginAdapter(string $bytes): array
{
    if (strlen($bytes) > SPLIT_PORTABLE_PLUGIN_MAX_JSON) {
        throw new InvalidArgumentException('Das Adaptermanifest ist zu groß.');
    }
    try {
        $decoded = json_decode($bytes, true, 24, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Das Adaptermanifest enthält ungültiges JSON.');
    }
    if (!is_array($decoded) || array_is_list($decoded) || count($decoded) !== 4
        || ($decoded['format'] ?? null) !== 'hybrid-cms-portable-plugin'
        || ($decoded['schema'] ?? null) !== 1) {
        throw new InvalidArgumentException('Ein portables Hybrid-CMS-Adaptermanifest (Schema 1) ist erforderlich. Ein natives Fremd-Plugin allein kann nicht ausgeführt werden.');
    }
    $source = splitPortablePluginSource($decoded['source'] ?? null);
    $checked = \HybridCms\Plugins\inspectManifest($decoded['manifest'] ?? null, false);
    $manifest = $checked['manifest'];
    if ($manifest === null || $manifest['id'] !== 'ext-' . $source['system'] . '-' . $source['slug']
        || !isset($manifest['license'])) {
        throw new InvalidArgumentException('Das Adaptermanifest muss einen geprüften Funktionsumfang, die passende externe Kennung und eine Adapterlizenz enthalten.');
    }
    return ['source' => $source, 'manifest' => $manifest];
}

/** Parse an upload into a small canonical declaration and receipts, not an installed module. */
function splitInspectPortablePluginPackage(string $packagePath, ?string $detachedAdapterPath = null): array
{
    $packageHash = splitPortablePluginPackageDigest($packagePath, SPLIT_PORTABLE_PLUGIN_MAX_ARCHIVE);
    $magic = file_get_contents($packagePath, false, null, 0, 4);
    if ($magic === "PK\x03\x04" || $magic === "PK\x05\x06" || $magic === "PK\x07\x08") {
        $embedded = splitPortablePluginZipAdapter($packagePath);
        if ($detachedAdapterPath !== null) {
            if ($embedded !== null) {
                throw new InvalidArgumentException('Bitte entweder ein eingebettetes oder ein separates Adaptermanifest bereitstellen.');
            }
            $adapterBytes = splitPortablePluginReadAdapter($detachedAdapterPath);
            $kind = 'zip-detached';
        } else {
            if ($embedded === null) {
                throw new InvalidArgumentException('Das native ZIP-Plugin hat kein hybrides Adaptermanifest. Bitte einen kompatiblen Adapter bereitstellen; fremder Programmcode wird nicht ausgeführt.');
            }
            $adapterBytes = $embedded;
            $kind = 'zip-embedded';
        }
    } else {
        if ($detachedAdapterPath !== null) {
            throw new InvalidArgumentException('Ein separates Adaptermanifest ist nur für ein Original-ZIP zulässig.');
        }
        $adapterBytes = splitPortablePluginReadAdapter($packagePath);
        $kind = 'json';
    }
    if (!hash_equals($packageHash, splitPortablePluginPackageDigest($packagePath, SPLIT_PORTABLE_PLUGIN_MAX_ARCHIVE))) {
        throw new InvalidArgumentException('Die Paketdatei hat sich während der Prüfung geändert.');
    }
    $adapter = splitPortablePluginAdapter($adapterBytes);
    $candidate = ['package_kind' => $kind, 'package_sha256' => $packageHash,
        'adapter_sha256' => hash('sha256', $adapterBytes), 'source' => $adapter['source'],
        'manifest' => $adapter['manifest'],
        'manifest_sha256' => \HybridCms\Plugins\manifestDigest($adapter['manifest'])];
    return splitPortablePluginNormalizeCandidate($candidate);
}

function splitPortablePluginNormalizeCandidate(mixed $candidate): array
{
    if (!is_array($candidate) || count($candidate) !== 6
        || !in_array($candidate['package_kind'] ?? null, ['json', 'zip-embedded', 'zip-detached'], true)) {
        throw new InvalidArgumentException('Die geprüfte Paketdeklaration ist ungültig.');
    }
    foreach (['package_sha256', 'adapter_sha256', 'manifest_sha256'] as $name) {
        if (!is_string($candidate[$name] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $candidate[$name]) !== 1) {
            throw new InvalidArgumentException('Ein Paketprüfwert ist ungültig.');
        }
    }
    $adapter = splitPortablePluginAdapter(json_encode(['format' => 'hybrid-cms-portable-plugin', 'schema' => 1,
        'source' => $candidate['source'] ?? null, 'manifest' => $candidate['manifest'] ?? null],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $kind = $candidate['package_kind'];
    $claimedArchiveHash = $adapter['source']['archive_sha256'] ?? null;
    if (!hash_equals($candidate['manifest_sha256'], \HybridCms\Plugins\manifestDigest($adapter['manifest']))
        || ($kind === 'zip-detached' && ($claimedArchiveHash === null
            || !hash_equals($claimedArchiveHash, $candidate['package_sha256'])))
        || ($kind !== 'zip-detached' && $claimedArchiveHash !== null)
        || ($kind === 'json' && !hash_equals($candidate['package_sha256'], $candidate['adapter_sha256']))) {
        throw new InvalidArgumentException('Adapter, Manifest und Originalpaket stimmen nicht überein.');
    }
    return ['package_kind' => $kind, 'package_sha256' => $candidate['package_sha256'],
        'adapter_sha256' => $candidate['adapter_sha256'], 'source' => $adapter['source'],
        'manifest' => $adapter['manifest'], 'manifest_sha256' => $candidate['manifest_sha256']];
}

function splitPortablePluginReleaseKey(array $manifest): string
{
    return $manifest['id'] . ':' . implode('.', array_map('intval', explode('.', $manifest['version'])));
}

function splitPortablePluginReceiptDigest(array $record): string
{
    return hash('sha256', json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

/** The approved catalog is local installation data and contains no archived foreign code. */
function splitPortablePluginRegistry(): array
{
    $path = splitSiteConfigFile('portable-plugins.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Der externe Plugin-Katalog darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return [];
    }
    $bytes = is_file($path) && is_readable($path)
        ? file_get_contents($path, false, null, 0, SPLIT_PORTABLE_PLUGIN_MAX_REGISTRY + 1) : false;
    if (!is_string($bytes) || strlen($bytes) > SPLIT_PORTABLE_PLUGIN_MAX_REGISTRY) {
        throw new SplitRuntimeException('Der externe Plugin-Katalog ist nicht lesbar oder zu groß.');
    }
    try {
        $registry = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($registry) || count($registry) !== 3 || ($registry['schema_version'] ?? null) !== 1
            || ($registry['site_id'] ?? null) !== splitSiteConfig()['site_id']
            || !is_array($registry['releases'] ?? null) || !array_is_list($registry['releases'])
            || count($registry['releases']) > SPLIT_PORTABLE_PLUGIN_MAX_RELEASES) {
            throw new InvalidArgumentException('Ungültiger externer Katalogzustand.');
        }
        $records = [];
        foreach ($registry['releases'] as $record) {
            if (!is_array($record) || count($record) !== 8 || !is_string($record['approved_at'] ?? null)
                || preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $record['approved_at']) !== 1
                || !is_string($record['approval_sha256'] ?? null)) {
                throw new InvalidArgumentException('Ungültige Freigabe.');
            }
            $canonical = splitPortablePluginNormalizeCandidate(array_diff_key($record, ['approved_at' => true, 'approval_sha256' => true]));
            $canonical['approved_at'] = $record['approved_at'];
            if (!hash_equals(splitPortablePluginReceiptDigest($canonical), $record['approval_sha256'])) {
                throw new InvalidArgumentException('Geänderte Freigabe.');
            }
            $canonical['approval_sha256'] = $record['approval_sha256'];
            $key = splitPortablePluginReleaseKey($canonical['manifest']);
            if (isset($records[$key])) {
                throw new InvalidArgumentException('Doppelte externe Release-Kennung.');
            }
            $records[$key] = $canonical;
        }
        ksort($records);
        return $records;
    } catch (InvalidArgumentException | JsonException) {
        throw new SplitRuntimeException('Der externe Plugin-Katalog ist beschädigt; er wurde nicht verändert.');
    }
}

/** Merge only approved declarative records. Core IDs can never be overridden. */
function splitPortablePluginCatalog(array $coreEntries): array
{
    try {
        $records = splitPortablePluginRegistry();
    } catch (SplitRuntimeException $error) {
        return ['entries' => [], 'problems' => [$error->getMessage()]];
    }
    $nativeIds = array_fill_keys(array_column($coreEntries, 'id'), true);
    $entries = [];
    $problems = [];
    foreach ($records as $record) {
        $manifest = $record['manifest'];
        if (isset($nativeIds[$manifest['id']])) {
            $problems[] = 'Externe Plugin-Kennung kollidiert mit dem Core: ' . $manifest['id'];
            continue;
        }
        $entries[] = [
            'id' => $manifest['id'], 'version' => $manifest['version'], 'name' => $manifest['name'],
            'description' => $manifest['description'] ?? '', 'author' => $manifest['author'] ?? '',
            'homepage' => $manifest['homepage'] ?? null, 'license' => $manifest['license'],
            'capabilities' => $manifest['capabilities'],
            'compatible' => !isset($manifest['requires_php']) || version_compare(PHP_VERSION, $manifest['requires_php'], '>='),
            'file_sha256' => $record['adapter_sha256'], 'manifest' => $manifest,
            'portable_source' => $record['source'], 'package_sha256' => $record['package_sha256'],
        ];
    }
    return ['entries' => $entries, 'problems' => $problems];
}

function splitPortablePluginRegistryJson(array $records): string
{
    ksort($records);
    $json = json_encode(['schema_version' => 1, 'site_id' => splitSiteConfig()['site_id'],
        'releases' => array_values($records)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > SPLIT_PORTABLE_PLUGIN_MAX_REGISTRY) {
        throw new InvalidArgumentException('Der externe Plugin-Katalog ist voll.');
    }
    return $json;
}

/** Add a checked release to the catalog only; activation is deliberately separate. */
function splitApprovePortablePluginPackage(array $candidate, string $actorId, bool $rightsConfirmed): void
{
    if (!$rightsConfirmed) {
        throw new InvalidArgumentException('Die Rechte und der geprüfte Funktionsumfang müssen ausdrücklich bestätigt werden.');
    }
    $candidate = splitPortablePluginNormalizeCandidate($candidate);
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $path = splitSiteConfigFile('portable-plugins.json');
    $manifest = $candidate['manifest'];
    $key = splitPortablePluginReleaseKey($manifest);
    // Same lock as installation/activation so approval/removal cannot race a pin.
    splitAtomicSiteConfigUpdate($path, 'plugin-selection', static function () use (
        $candidate, $key, $manifest, $cms, $siteId, $actorId
    ): ?string {
        $records = splitPortablePluginRegistry();
        $core = \HybridCms\Plugins\loadCatalog(true);
        if ($core['problems'] !== [] || in_array($manifest['id'], array_column($core['entries'], 'id'), true)) {
            throw new InvalidArgumentException('Der Core-Katalog ist fehlerhaft oder die Kennung ist bereits dem Core vorbehalten.');
        }
        if (isset($records[$key])) {
            $existing = array_diff_key($records[$key], ['approved_at' => true, 'approval_sha256' => true]);
            if ($existing === $candidate) {
                return null; // Duplicate upload, no second grant or data change.
            }
            throw new InvalidArgumentException('Diese externe Release-Version ist bereits festgelegt. Eine geänderte Fassung benötigt eine neue Version.');
        }
        if (count($records) >= SPLIT_PORTABLE_PLUGIN_MAX_RELEASES) {
            throw new InvalidArgumentException('Der externe Plugin-Katalog ist voll.');
        }
        $record = $candidate + ['approved_at' => gmdate('Y-m-d\TH:i:s\Z')];
        $record['approval_sha256'] = splitPortablePluginReceiptDigest($record);
        $records[$key] = $record;
        $json = splitPortablePluginRegistryJson($records);
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.portable_approval_requested', 'plugin', $manifest['id'],
            ['version' => $manifest['version'], 'package_sha256' => $candidate['package_sha256'],
                'source_system' => $candidate['source']['system'], 'source_license' => $candidate['source']['license']],
            gmdate('Y-m-d\TH:i:s\Z'));
        return $json;
    }, static function () use ($manifest, $candidate, $cms, $siteId, $actorId): void {
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.portable_approved', 'plugin', $manifest['id'],
            ['version' => $manifest['version'], 'package_sha256' => $candidate['package_sha256']],
            gmdate('Y-m-d\TH:i:s\Z'));
    });
}

/** Remove an approval only after its release is no longer installed. */
function splitRevokePortablePluginPackage(string $releaseKey, string $receiptDigest, string $actorId): void
{
    if (preg_match('/\Aext-[a-z0-9-]{1,60}:\d{1,3}\.\d{1,3}\.\d{1,3}\z/D', $releaseKey) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/D', $receiptDigest) !== 1) {
        throw new InvalidArgumentException('Ungültige externe Release-Kennung.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $path = splitSiteConfigFile('portable-plugins.json');
    splitAtomicSiteConfigUpdate($path, 'plugin-selection', static function () use (
        $releaseKey, $receiptDigest, $cms, $siteId, $actorId
    ): ?string {
        $records = splitPortablePluginRegistry();
        $record = $records[$releaseKey] ?? null;
        if ($record === null || !hash_equals($record['approval_sha256'], $receiptDigest)) {
            throw new InvalidArgumentException('Die externe Paketfreigabe wurde geändert. Bitte neu laden.');
        }
        $state = splitPluginState()[$record['manifest']['id']] ?? null;
        if ($state !== null && hash_equals($state['manifest_sha256'], $record['manifest_sha256'])) {
            throw new InvalidArgumentException('Diese Plugin-Version ist noch installiert. Bitte zuerst die Installation entfernen oder auf eine andere Fassung wechseln.');
        }
        unset($records[$releaseKey]);
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.portable_revocation_requested', 'plugin', $record['manifest']['id'],
            ['version' => $record['manifest']['version'], 'approval_sha256' => $receiptDigest], gmdate('Y-m-d\TH:i:s\Z'));
        return splitPortablePluginRegistryJson($records);
    }, static function () use ($releaseKey, $receiptDigest, $cms, $siteId, $actorId): void {
        splitRecordAudit($cms, $siteId, $actorId, 'plugin.portable_revoked', 'plugin', explode(':', $releaseKey, 2)[0],
            ['release' => $releaseKey, 'approval_sha256' => $receiptDigest], gmdate('Y-m-d\TH:i:s\Z'));
    });
}
