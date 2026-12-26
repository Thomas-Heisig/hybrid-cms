<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-private-config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'verification.php';

function splitThemePrivateJson(string $name): ?array
{
    $path = splitPrivateConfigFile($name);
    if ($path === null) {
        return null;
    }
    $bytes = file_get_contents($path, false, null, 0, 16385);
    if ($bytes === false || strlen($bytes) > 16384) {
        throw new SplitRuntimeException('Die private Theme-Verbindungskonfiguration ist nicht lesbar.');
    }
    $data = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($data) || ($data['schema'] ?? null) !== 1) {
        throw new SplitRuntimeException('Die private Theme-Verbindungskonfiguration ist ungültig.');
    }
    return $data;
}

function splitThemePeers(): array
{
    $data = splitThemePrivateJson('theme-peers.json');
    if ($data === null) {
        return [];
    }
    if (!is_array($data['sites'] ?? null) || count($data['sites']) > 50) {
        throw new SplitRuntimeException('Die Theme-Verbindungen sind ungültig.');
    }
    foreach ($data['sites'] as $id => $peer) {
        if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $id) !== 1
            || !is_array($peer) || count($peer) !== 2 || !is_string($peer['site_id'] ?? null)
            || preg_match('/\A[a-z0-9][a-z0-9._-]{0,62}\z/D', $peer['site_id']) !== 1
            || !is_string($peer['token'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $peer['token']) !== 1) {
            throw new SplitRuntimeException('Eine Theme-Verbindung ist ungültig.');
        }
    }
    return $data['sites'];
}

function splitThemeStatusAuthorized(?string $header): bool
{
    $config = splitThemePrivateJson('theme-status.json');
    if ($config === null) {
        return false;
    }
    if (!is_array($config['tokens'] ?? null) || !array_is_list($config['tokens'])
        || count($config['tokens']) > 50) {
        throw new SplitRuntimeException('Die Theme-Statusfreigabe ist ungültig.');
    }
    foreach ($config['tokens'] as $token) {
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
            throw new SplitRuntimeException('Ein Theme-Statustoken ist ungültig.');
        }
    }
    if ($header === null || preg_match('/\ABearer ([a-f0-9]{64})\z/D', $header, $match) !== 1) {
        return false;
    }
    foreach ($config['tokens'] as $token) {
        if (hash_equals($token, $match[1])) {
            return true;
        }
    }
    return false;
}

function splitThemeKnownSiteCounts(string $localSiteId, ?string $localTheme, ?string $localVersion, array $observed): array
{
    $known = [$localSiteId => ['theme' => $localTheme ?? '', 'version' => $localVersion]];
    $conflicts = [];
    foreach ($observed as $entry) {
        if ($entry['error'] !== null) {
            continue;
        }
        $siteId = $entry['site_id'];
        $theme = ['theme' => $entry['theme_id'] ?? '', 'version' => $entry['version']];
        if (isset($conflicts[$siteId])) {
            continue;
        }
        if (array_key_exists($siteId, $known) && $known[$siteId] !== $theme) {
            unset($known[$siteId]);
            $conflicts[$siteId] = true;
        } else {
            $known[$siteId] = $theme;
        }
    }
    return ['counts' => array_count_values(array_column($known, 'theme')), 'conflicts' => array_keys($conflicts)];
}

function splitThemePeerRequest(string $url, string $token): array
{
    if (preg_match('/\A[a-f0-9]{64}\z/D', $token) !== 1) {
        throw new InvalidArgumentException('Das Theme-Verbindungstoken ist ungültig.');
    }
    if (!extension_loaded('curl')) {
        throw new SplitRuntimeException('Die PHP-Erweiterung cURL fehlt.');
    }
    $parts = \HybridCms\Verification\httpsUrl($url);
    if ($parts === null || isset($parts['query'])) {
        throw new SplitRuntimeException('Die Theme-Gegenstelle benötigt eine gültige HTTPS-Adresse.');
    }
    $resolved = \HybridCms\Verification\resolvePublicHost(strtolower($parts['host']));
    if (isset($resolved['error'])) {
        throw new SplitRuntimeException($resolved['error']);
    }
    $curl = curl_init($url);
    if ($curl === false) {
        throw new SplitRuntimeException('Die Theme-Abfrage konnte nicht initialisiert werden.');
    }
    $body = '';
    $location = null;
    $tooLarge = false;
    try {
        $options = \HybridCms\Verification\verificationCurlOptions($resolved['resolve'], $body, $location, $tooLarge);
        $options[CURLOPT_HTTPHEADER] = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        if (!curl_setopt_array($curl, $options)) {
            throw new SplitRuntimeException('Die Theme-Abfrage konnte nicht sicher konfiguriert werden.');
        }
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok === false || $tooLarge || strlen($body) > 16384 || $status !== 200 || $location !== null) {
            throw new SplitRuntimeException('Die Theme-Gegenstelle ist nicht erreichbar oder hat die Abfrage abgelehnt.');
        }
    } finally {
        curl_close($curl);
    }
    $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_string($data['site_id'] ?? null)
        || !array_key_exists('theme_id', $data) || !array_key_exists('theme_version', $data)
        || ($data['theme_id'] !== null && (!is_string($data['theme_id'])
            || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $data['theme_id']) !== 1))
        || ($data['theme_version'] !== null && (!is_string($data['theme_version'])
            || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $data['theme_version']) !== 1))
        || (($data['theme_id'] === null) !== ($data['theme_version'] === null))) {
        throw new SplitRuntimeException('Die Theme-Gegenstelle lieferte ungültige Daten.');
    }
    return $data;
}
