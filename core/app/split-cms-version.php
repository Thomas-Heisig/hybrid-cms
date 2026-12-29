<?php
declare(strict_types=1);

function splitCmsReleaseVersionValid(mixed $value): bool
{
    return is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,2})\.(?:0|[1-9][0-9]{0,2})\.(?:0|[1-9][0-9]{0,2})(?:-(?:alpha|beta|rc)\.(?:0|[1-9][0-9]{0,3}))?\z/D', $value) === 1;
}

function splitCmsReleaseMetadataMatches(mixed $meta, mixed $version): bool
{
    return is_array($meta) && count($meta) === 2 && ($meta['schema_version'] ?? null) === 1
        && splitCmsReleaseVersionValid($meta['version'] ?? null) && $version === $meta['version'];
}

/** Read only the installed manifests; never infer a running version from Git or network data. */
function splitCmsVersionIdentity(): ?array
{
    static $loaded = false, $identity = null;
    if ($loaded) return $identity;
    $loaded = true;
    try {
        $root = splitRuntimeRoot();
        $read = static function (string $name, int $limit) use ($root): array {
            $path = $root . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || !is_file($path) || !is_readable($path)) throw new RuntimeException('Manifest nicht verfügbar.');
            $raw = @file_get_contents($path, false, null, 0, $limit + 1);
            if ($raw === false || strlen($raw) > $limit) throw new RuntimeException('Ungültiges Manifest.');
            $data = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
            if (!is_array($data)) throw new RuntimeException('Ungültiges Manifest.');
            return $data;
        };
        $release = $read('release-manifest.json', 16384);
        $program = $read('split-program-manifest.json', 2097152);
        $commit = $release['coreSourceCommit'] ?? null;
        $version = $release['coreVersion'] ?? null;
        if (!array_key_exists('coreVersion', $release) || !is_string($commit) || preg_match('/\A[a-f0-9]{40}\z/D', $commit) !== 1
            || ($version !== null && !splitCmsReleaseVersionValid($version))
            || ($release['coreSourceRepository'] ?? null) !== 'https://github.com/Thomas-Heisig/hybrid-cms'
            || ($release['schemaVersion'] ?? null) !== 5 || ($program['schema_version'] ?? null) !== 5
            || ($program['format'] ?? null) !== 'hybrid-cms-split-program' || ($program['source_commit'] ?? null) !== $commit
            || !is_array($program['files'] ?? null) || count($program['files']) < 1 || count($program['files']) > 4000) return null;
        $metadataPath = 'core/config/core-release.json';
        $source = null;
        $versionFile = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $metadataPath);
        $files = ['core/app/split-cms-version.php','core/app/split-runtime.php','public/index.php','public/admin.php'];
        if (isset($program['files'][$metadataPath]) || file_exists($versionFile) || is_link($versionFile)) {
            $meta = $read($metadataPath, 1024);
            if (!splitCmsReleaseMetadataMatches($meta, $version)) return null;
            $source = $meta['version'];
            $files[] = $metadataPath;
        }
        // Bound and verify the rendering identity itself; no full installation hash scan per page.
        foreach ($files as $name) {
            $entry = $program['files'][$name] ?? null;
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
            if (!is_array($entry) || !is_string($entry['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D',$entry['sha256']) !== 1
                || !is_int($entry['bytes'] ?? null) || $entry['bytes'] < 0 || $entry['bytes'] > 1048576
                || is_link($path) || !is_file($path) || @filesize($path) !== $entry['bytes']) return null;
            $hash = @hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals($entry['sha256'], $hash)) return null;
        }
        return $identity = ['commit' => $commit, 'version' => $source, 'label' => $source === null ? 'Entwicklungsstand' : 'v' . $source];
    } catch (Throwable) { return null; }
}

function splitCmsVersionAdminBadge(): string
{
    $identity = splitCmsVersionIdentity();
    $label = $identity === null ? 'Lokal / nicht bestätigt' : $identity['label'];
    $pin = $identity === null ? '' : 'Core ' . substr($identity['commit'], 0, 12);
    $title = $identity === null ? 'Keine bestätigte lokale Release-Identität verfügbar.'
        : 'Installierter Manifest-Stand: ' . $identity['commit'] . ' · Keine vollständige Integritätsprüfung';
    return '<div class="cms-version-badge" title="' . h($title) . '"><small>Hybrid CMS · ' . h($label) . '</small>'
        . ($pin === '' ? '' : '<small>' . h($pin) . '</small>') . '</div>';
}

function splitCmsVersionPublicBadge(): string
{
    require_once __DIR__ . '/split-website-elements.php';
    try {
        if (!(splitWebsiteElements()['public_cms_version'] ?? false)) return '';
    } catch (Throwable) { return ''; }
    $identity = splitCmsVersionIdentity();
    return $identity === null ? '' : '<small class="cms-public-version">Hybrid CMS ' . h($identity['label']) . ' · Core ' . h(substr($identity['commit'], 0, 12)) . '</small>';
}
