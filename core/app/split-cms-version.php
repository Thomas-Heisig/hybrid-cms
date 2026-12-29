<?php
declare(strict_types=1);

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
            || ($version !== null && (!is_string($version) || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $version) !== 1))
            || ($release['coreSourceRepository'] ?? null) !== 'https://github.com/Thomas-Heisig/hybrid-cms'
            || ($release['schemaVersion'] ?? null) !== 5 || ($program['schema_version'] ?? null) !== 5
            || ($program['format'] ?? null) !== 'hybrid-cms-split-program' || ($program['source_commit'] ?? null) !== $commit
            || !is_array($program['files'] ?? null) || count($program['files']) < 1 || count($program['files']) > 4000) return null;
        // Bound and verify the rendering identity itself; no full installation hash scan per page.
        foreach (['core/app/split-cms-version.php','core/app/split-runtime.php','public/index.php','public/admin.php'] as $name) {
            $entry = $program['files'][$name] ?? null;
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
            if (!is_array($entry) || !is_string($entry['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D',$entry['sha256']) !== 1
                || !is_int($entry['bytes'] ?? null) || $entry['bytes'] < 0 || $entry['bytes'] > 1048576
                || is_link($path) || !is_file($path) || @filesize($path) !== $entry['bytes']) return null;
            $hash = @hash_file('sha256', $path);
            if (!is_string($hash) || !hash_equals($entry['sha256'], $hash)) return null;
        }
        return $identity = ['commit' => $commit, 'version' => $version, 'label' => $version === null ? substr($commit, 0, 12) : 'v' . $version];
    } catch (Throwable) { return null; }
}

function splitCmsVersionAdminBadge(): string
{
    $identity = splitCmsVersionIdentity();
    $label = $identity === null ? 'CMS · Lokal / nicht bestätigt' : 'CMS · Core ' . $identity['label'];
    $title = $identity === null ? 'Keine bestätigte lokale Release-Identität verfügbar.'
        : 'Installierter Manifest-Stand: ' . $identity['commit'] . ' · Keine vollständige Integritätsprüfung';
    return '<small class="cms-version-badge" title="' . h($title) . '">' . h($label) . '</small>';
}

function splitCmsVersionPublicBadge(): string
{
    require_once __DIR__ . '/split-website-elements.php';
    try {
        if (!(splitWebsiteElements()['public_cms_version'] ?? false)) return '';
    } catch (Throwable) { return ''; }
    $identity = splitCmsVersionIdentity();
    return $identity === null ? '' : '<small class="cms-public-version">Hybrid CMS ' . h($identity['label']) . '</small>';
}
