<?php
declare(strict_types=1);

namespace HybridCms\Verification;

const CONFIG_FILE = __DIR__ . '/../config/sites.json';
const MAX_BYTES = 2097152;

function loadSites(): array
{
    if (!is_file(CONFIG_FILE) || !is_readable(CONFIG_FILE)) {
        throw new \RuntimeException('Site-Konfiguration fehlt oder ist nicht lesbar.');
    }
    $raw = @file_get_contents(CONFIG_FILE, false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) {
        throw new \RuntimeException('Site-Konfiguration ist nicht lesbar oder überschreitet 1 MiB.');
    }
    try {
        $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        throw new \RuntimeException('Site-Konfiguration enthält ungültiges JSON.');
    }
    if (!is_array($data) || ($data['version'] ?? null) !== 1 ||
        !isset($data['sites']) || !is_array($data['sites']) || !array_is_list($data['sites'])) {
        throw new \RuntimeException('Site-Konfiguration benötigt Version 1 und eine Sites-Liste.');
    }
    $sites = [];
    foreach ($data['sites'] as $site) {
        if (!is_array($site) || !is_string($site['id'] ?? null) ||
            !preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $site['id']) || isset($sites[$site['id']])) {
            throw new \RuntimeException('Site-ID fehlt, ist ungültig oder doppelt.');
        }
        $sites[$site['id']] = $site;
    }
    return $sites;
}

function httpsUrl(string $url): ?array
{
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) ||
        filter_var($url, FILTER_VALIDATE_URL) === false) {
        return null;
    }
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
        (isset($parts['port']) && $parts['port'] !== 443)) {
        return null;
    }
    $host = strtolower($parts['host'] ?? '');
    if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
        !preg_match('/\.[a-z][a-z0-9-]*\z/D', $host) ||
        str_ends_with($host, '.local') || str_ends_with($host, '.localhost')) {
        return null;
    }
    return $parts;
}

function publicIp(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    $packed = inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    if (strlen($packed) === 16) {
        return (ord($packed[0]) & 0xe0) === 0x20 &&
            substr($packed, 0, 4) !== "\x20\x01\x0d\xb8" &&
            substr($packed, 0, 4) !== "\x20\x01\x00\x00" &&
            substr($packed, 0, 2) !== "\x20\x02";
    }
    $first = ord($packed[0]);
    $second = ord($packed[1]);
    return !($first === 0 || $first >= 224 || ($first === 100 && $second >= 64 && $second <= 127) ||
        ($first === 192 && ($second === 0 || ($second === 88 && ord($packed[2]) === 99))) ||
        ($first === 198 && ($second === 18 || $second === 19)));
}

/** Performs one bounded request, with DNS pinned to a public address and TLS verification enabled. */
function request(string $url): array
{
    if (!extension_loaded('curl')) {
        return ['error' => 'Die PHP-Erweiterung cURL fehlt.'];
    }
    $parts = httpsUrl($url);
    if ($parts === null) {
        return ['error' => 'Die Zieladresse ist keine zulässige HTTPS-Adresse.'];
    }
    $host = strtolower($parts['host']);
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records) || $records === []) {
        return ['error' => 'Der Host konnte nicht aufgelöst werden.'];
    }
    $addresses = [];
    foreach ($records as $record) {
        $ip = $record['ip'] ?? $record['ipv6'] ?? null;
        if (!is_string($ip) || !publicIp($ip)) {
            return ['error' => 'Der Host verweist auf eine nicht öffentliche Netzwerkadresse.'];
        }
        $addresses[] = $ip;
    }
    if ($addresses === []) {
        return ['error' => 'Der Host hat keine verwendbare öffentliche Adresse.'];
    }
    $resolved = array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, array_unique($addresses));
    $body = '';
    $location = null;
    $tooLarge = false;
    $curl = curl_init($url);
    if ($curl === false) {
        return ['error' => 'Die HTTP-Anfrage konnte nicht initialisiert werden.'];
    }
    $configured = curl_setopt_array($curl, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',
        CURLOPT_RESOLVE => [$host . ':443:' . implode(',', $resolved)],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'HybridCMS-SiteVerification/1.0',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
            if (preg_match('/^Location:\s*(.*?)\s*$/i', $line, $match)) {
                $location = $match[1];
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
            if (strlen($body) + strlen($chunk) > MAX_BYTES) {
                $tooLarge = true;
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (!$configured) {
        curl_close($curl);
        return ['error' => 'Die HTTPS-Anfrage konnte nicht sicher konfiguriert werden.'];
    }
    $ok = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($ok === false) {
        return ['error' => $tooLarge ? 'Die Antwort überschreitet 2 MiB.' : 'HTTPS-Anfrage oder TLS-Prüfung fehlgeschlagen.'];
    }
    return ['status' => $status, 'body' => $body, 'location' => $location];
}

function resolveLocation(string $url, string $location): ?string
{
    if ($location === '' || preg_match('/[\x00-\x20\x7f\\\\#]/', $location)) {
        return null;
    }
    if (preg_match('~\A[a-z][a-z0-9+.-]*:~i', $location)) {
        return $location;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return null;
    }
    if (str_starts_with($location, '//')) {
        return 'https:' . $location;
    }
    $origin = 'https://' . $parts['host'];
    if (str_starts_with($location, '?')) {
        return $origin . ($parts['path'] ?? '/') . $location;
    }
    $path = str_starts_with($location, '/') ? $location :
        substr($parts['path'] ?? '/', 0, (int)strrpos($parts['path'] ?? '/', '/') + 1) . $location;
    [$pathOnly, $query] = array_pad(explode('?', $path, 2), 2, null);
    $trailingSlash = str_ends_with($pathOnly, '/');
    $segments = [];
    foreach (explode('/', $pathOnly) as $segment) {
        if ($segment === '..') { array_pop($segments); }
        elseif ($segment !== '' && $segment !== '.') { $segments[] = $segment; }
    }
    $pathOnly = '/' . implode('/', $segments);
    if ($trailingSlash && $pathOnly !== '/') { $pathOnly .= '/'; }
    return $origin . $pathOnly . ($query === null ? '' : '?' . $query);
}

/** The requester is injectable for deterministic tests; production always uses request(). */
function fetchPage(string $url, array $allowedHosts, callable $requester): array
{
    $seen = [];
    for ($i = 0; $i <= 5; $i++) {
        $parts = httpsUrl($url);
        if ($parts === null || !in_array(strtolower($parts['host']), $allowedHosts, true)) {
            return ['error' => 'Redirect oder Ziel liegt außerhalb der erlaubten HTTPS-Hosts.'];
        }
        if (isset($seen[$url])) {
            return ['error' => 'Redirect-Schleife erkannt.'];
        }
        $seen[$url] = true;
        $response = $requester($url);
        if (isset($response['error'])) { return $response; }
        if (!in_array($response['status'], [301, 302, 303, 307, 308], true)) {
            $response['url'] = $url;
            return $response;
        }
        $next = is_string($response['location'] ?? null) ? resolveLocation($url, $response['location']) : null;
        if ($next === null) { return ['error' => 'Redirect-Ziel fehlt oder ist ungültig.']; }
        $url = $next;
    }
    return ['error' => 'Zu viele Redirects.'];
}

function document(string $html): \DOMDocument
{
    $dom = new \DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return $dom;
}

function bodyText(\DOMDocument $dom): string
{
    foreach (['script', 'style', 'noscript', 'template'] as $tag) {
        while (($node = $dom->getElementsByTagName($tag)->item(0)) !== null) {
            $node->parentNode->removeChild($node);
        }
    }
    return trim($dom->getElementsByTagName('body')->item(0)?->textContent ?? '');
}

function finding(string $site, string $check, bool $ok, string $message, string $fixHint = ''): array
{
    return ['site' => $site, 'check' => $check, 'status' => $ok ? 'OK' : 'FEHLER',
        'message' => $message, 'fixHint' => $fixHint];
}

function verifySite(array $siteConfig, string $baseUrl): array
{
    return verifySiteWithRequester($siteConfig, $baseUrl, __NAMESPACE__ . '\\request');
}

function verifySiteWithRequester(array $siteConfig, string $baseUrl, callable $requester): array
{
    $id = is_string($siteConfig['id'] ?? null) && preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $siteConfig['id'])
        ? $siteConfig['id'] : '(ungültige Site-ID)';
    $problems = [];
    $base = httpsUrl($baseUrl);
    $canonical = $siteConfig['canonical_host'] ?? null;
    $title = $siteConfig['expected_title'] ?? null;
    $marker = $siteConfig['content_marker'] ?? null;
    $details = $siteConfig['detail_pages'] ?? null;
    if ($id === '(ungültige Site-ID)') { $problems[] = 'Eine gültige Site-ID fehlt.'; }
    if ($base === null || isset($base['query']) || !isset($base['path']) || !str_ends_with($base['path'], '/')) {
        $problems[] = 'base_url muss eine HTTPS-Basisadresse ohne Query mit abschließendem / sein.';
    }
    if (!is_string($canonical) || $canonical !== strtolower($canonical) ||
        !preg_match('/\A[a-z0-9.-]+\z/D', $canonical) ||
        httpsUrl('https://' . $canonical . '/') === null) {
        $problems[] = 'canonical_host muss ein gültiger HTTPS-Hostname ohne Port sein.';
    }
    if (($title !== null && (!is_string($title) || trim($title) === '')) ||
        ($marker !== null && (!is_string($marker) || trim($marker) === '')) ||
        ($title === null && $marker === null)) {
        $problems[] = 'expected_title oder content_marker muss nicht leer sein.';
    }
    if (!is_array($details) || !array_is_list($details) || $details === []) {
        $problems[] = 'Mindestens eine Detailseite fehlt.';
    } else {
        foreach ($details as $path) {
            if (!is_string($path) || $path === '' || str_starts_with($path, '//') ||
                preg_match('~\A[a-z][a-z0-9+.-]*:~i', $path) ||
                $base === null || ($url = resolveLocation($baseUrl, $path)) === null ||
                httpsUrl($url) === null || $url === $baseUrl) {
                $problems[] = 'Ein Detailseitenpfad ist ungültig oder bezeichnet die Startseite.';
                break;
            }
        }
    }
    if ($problems !== []) {
        return array_map(static fn(string $problem): array => finding($id, 'configuration', false, $problem, 'Site-Konfiguration korrigieren.'), $problems);
    }
    if (!class_exists(\DOMDocument::class)) {
        return [finding($id, 'configuration', false, 'Die PHP-Erweiterung DOM fehlt.', 'DOM für PHP aktivieren.')];
    }
    $hosts = array_unique([strtolower($base['host']), $canonical]);
    $findings = [];
    $home = fetchPage($baseUrl, $hosts, $requester);
    $homeOk = !isset($home['error']) && $home['status'] === 200;
    $findings[] = finding($id, 'home_status', $homeOk,
        $homeOk ? 'Startseite liefert HTTP 200.' : 'Startseite nicht erreichbar oder kein HTTP 200' . (isset($home['error']) ? ': ' . $home['error'] : ' (HTTP ' . $home['status'] . ').'),
        $homeOk ? '' : 'HTTPS-Erreichbarkeit, Hosting und Redirects prüfen.');
    $homeText = null;
    if ($homeOk) {
        $dom = document($home['body']);
        $actualTitle = trim($dom->getElementsByTagName('title')->item(0)?->textContent ?? '');
        $text = bodyText($dom);
        $homeText = $text;
        $identity = ($title !== null && $actualTitle === $title) || ($marker !== null && str_contains($text, $marker));
        $findings[] = finding($id, 'home_identity', $identity,
            $identity ? 'Erwarteter Titel oder Inhaltsmarker gefunden.' : 'HTTP 200 ohne erwarteten Titel oder Inhaltsmarker: mögliche Hosting-Standardseite.',
            $identity ? '' : 'Domain-Zuordnung, Deployment und erwarteten Titel oder Marker prüfen.');
        $canonicalLinks = [];
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (in_array('canonical', preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [], true)) {
                $canonicalLinks[] = httpsUrl($link->getAttribute('href'));
            }
        }
        $final = httpsUrl($home['url']);
        $hostOk = count($canonicalLinks) === 1 && $canonicalLinks[0] !== null &&
            strtolower($canonicalLinks[0]['host']) === $canonical && $final !== null &&
            strtolower($final['host']) === $canonical;
        $findings[] = finding($id, 'canonical_host', $hostOk,
            $hostOk ? 'Kanonischer HTTPS-Host und aufgelöstes Ziel stimmen.' : 'Kanonischer HTTPS-Host fehlt oder stimmt nicht: mögliche Hosting-Standardseite.',
            $hostOk ? '' : 'HTTPS-Ziel und genau einen passenden absoluten Canonical-Link konfigurieren.');
    } else {
        $findings[] = finding($id, 'home_identity', false, 'Titel oder Marker konnte nicht geprüft werden.', 'Zuerst die Startseite erreichbar machen.');
        $findings[] = finding($id, 'canonical_host', false, 'Kanonischer Host konnte nicht geprüft werden.', 'Zuerst die Startseite erreichbar machen.');
    }
    foreach ($details as $index => $path) {
        $page = fetchPage(resolveLocation($baseUrl, $path), $hosts, $requester);
        $detailText = !isset($page['error']) && $page['status'] === 200 ? bodyText(document($page['body'])) : '';
        $ok = !isset($page['error']) && $page['status'] === 200 &&
            (!isset($home['url']) || $page['url'] !== $home['url']) &&
            strtolower(httpsUrl($page['url'])['host']) === $canonical &&
            $detailText !== '' && ($homeText === null || $detailText !== $homeText);
        $message = $ok ? 'Detailseite ' . ($index + 1) . ' liefert HTTP 200 und Inhalt.' :
            'Detailseite ' . ($index + 1) . ' nicht erreichbar, leer, wie die Startseite oder auf ein falsches Ziel umgeleitet' .
            (isset($page['error']) ? ': ' . $page['error'] : (isset($page['status']) ? ' (HTTP ' . $page['status'] . ').' : '.'));
        $findings[] = finding($id, 'detail_' . ($index + 1), $ok, $message,
            $ok ? '' : 'Veröffentlichten Detailseitenpfad, HTTPS-Ziel und Redirects prüfen.');
    }
    return $findings;
}
