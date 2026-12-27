<?php
declare(strict_types=1);

namespace HybridCms\Verification;

const MAX_BYTES = 2097152;

final class SiteVerificationConfigurationException extends \RuntimeException {}

function loadSites(?string $configFile = null): array
{
    $configFile ??= \starterPrivateConfigFile('sites.json');
    if (is_link($configFile) || !is_file($configFile) || !is_readable($configFile)) {
        throw new SiteVerificationConfigurationException('Site-Konfiguration fehlt oder ist nicht lesbar.');
    }
    $raw = @file_get_contents($configFile, false, null, 0, 1048577);
    if ($raw === false || strlen($raw) > 1048576) {
        throw new SiteVerificationConfigurationException('Site-Konfiguration ist nicht lesbar oder überschreitet 1 MiB.');
    }
    try {
        $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        throw new SiteVerificationConfigurationException('Site-Konfiguration enthält ungültiges JSON.');
    }
    if (!is_array($data) || ($data['version'] ?? null) !== 1 ||
        !isset($data['sites']) || !is_array($data['sites']) || !array_is_list($data['sites'])) {
        throw new SiteVerificationConfigurationException('Site-Konfiguration benötigt Version 1 und eine Sites-Liste.');
    }
    $sites = [];
    $problems = [];
    foreach ($data['sites'] as $site) {
        if (!is_array($site) || !is_string($site['id'] ?? null) ||
            !preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $site['id']) || isset($sites[$site['id']])) {
            throw new SiteVerificationConfigurationException('Site-ID fehlt, ist ungültig oder doppelt.');
        }
        $sites[$site['id']] = $site;
        $baseUrl = is_string($site['base_url'] ?? null) ? $site['base_url'] : '';
        foreach (verificationInput($site, $baseUrl)['problems'] as $problem) {
            $problems[] = $site['id'] . ': ' . $problem;
        }
    }
    if ($problems !== []) {
        throw new SiteVerificationConfigurationException(implode("\n", $problems));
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
    return is_array($parts) && allowedHttpsParts($parts) ? $parts : null;
}

function allowedHttpsParts(array $parts): bool
{
    if (strtolower($parts['scheme'] ?? '') !== 'https' ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) ||
        (isset($parts['port']) && $parts['port'] !== 443)) {
        return false;
    }
    $host = strtolower($parts['host'] ?? '');
    return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false &&
        preg_match('/\.[a-z][a-z0-9-]*\z/D', $host) === 1 &&
        !str_ends_with($host, '.local') && !str_ends_with($host, '.localhost');
}

function publicIp(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return false;
    }
    $packed = inet_pton($ip);
    if ($packed === false) { return false; }
    return strlen($packed) === 16 ? publicIpv6($packed) : publicIpv4($packed);
}

function publicIpv6(string $packed): bool
{
    return (ord($packed[0]) & 0xe0) === 0x20 &&
        substr($packed, 0, 4) !== "\x20\x01\x0d\xb8" &&
        substr($packed, 0, 4) !== "\x20\x01\x00\x00" &&
        substr($packed, 0, 2) !== "\x20\x02";
}

function publicIpv4(string $packed): bool
{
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
    $resolved = resolvePublicHost(strtolower($parts['host']));
    return isset($resolved['error']) ? $resolved : performBoundedRequest($url, $resolved['resolve']);
}

function resolvePublicHost(string $host): array
{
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
    $resolved = array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, array_unique($addresses));
    return $resolved === [] ? ['error' => 'Der Host hat keine verwendbare öffentliche Adresse.'] :
        ['resolve' => $host . ':443:' . implode(',', $resolved)];
}

function performBoundedRequest(string $url, string $resolve): array
{
    $curl = curl_init($url);
    if ($curl === false) {
        return ['error' => 'Die HTTP-Anfrage konnte nicht initialisiert werden.'];
    }
    $body = '';
    $location = null;
    $tooLarge = false;
    try {
        if (!curl_setopt_array($curl, verificationCurlOptions($resolve, $body, $location, $tooLarge))) {
            return ['error' => 'Die HTTPS-Anfrage konnte nicht sicher konfiguriert werden.'];
        }
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        return verificationResponse($ok !== false, $status, $body, $location, $tooLarge);
    } finally {
        curl_close($curl);
    }
}

function verificationResponse(bool $success, int $status, string $body, ?string $location, bool $tooLarge): array
{
    if (!$success) {
        return ['error' => $tooLarge ? 'Die Antwort überschreitet 2 MiB.' : 'HTTPS-Anfrage oder TLS-Prüfung fehlgeschlagen.'];
    }
    return ['status' => $status, 'body' => $body, 'location' => $location];
}

function verificationCurlOptions(string $resolve, string &$body, ?string &$location, bool &$tooLarge): array
{
    return [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',
        CURLOPT_RESOLVE => [$resolve],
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
    ];
}

function resolveLocation(string $url, string $location): ?string
{
    if ($location === '' || preg_match('/[\x00-\x20\x7f\\\\#]/', $location)) {
        return null;
    }
    $networkPath = str_starts_with($location, '//');
    if ($networkPath || preg_match('~\A[a-z][a-z0-9+.-]*:~i', $location)) {
        return $networkPath ? 'https:' . $location : $location;
    }
    return resolveRelativeLocation($url, $location);
}

function resolveRelativeLocation(string $url, string $location): ?string
{
    $parts = parse_url($url);
    if (!is_array($parts)) { return null; }
    $origin = 'https://' . $parts['host'];
    $basePath = $parts['path'] ?? '/';
    if (str_starts_with($location, '?')) { return $origin . $basePath . $location; }
    $path = str_starts_with($location, '/') ? $location :
        substr($basePath, 0, (int)strrpos($basePath, '/') + 1) . $location;
    return $origin . normalizeLocationPath($path);
}

function normalizeLocationPath(string $path): string
{
    [$pathOnly, $query] = array_pad(explode('?', $path, 2), 2, null);
    $trailingSlash = str_ends_with($pathOnly, '/');
    $segments = [];
    foreach (explode('/', $pathOnly) as $segment) {
        if ($segment === '..') { array_pop($segments); }
        elseif ($segment !== '' && $segment !== '.') { $segments[] = $segment; }
    }
    $pathOnly = '/' . implode('/', $segments);
    if ($trailingSlash && $pathOnly !== '/') { $pathOnly .= '/'; }
    return $pathOnly . ($query === null ? '' : '?' . $query);
}

function redirectFailure(string $url, array $allowedHosts, array $seen): ?string
{
    $parts = httpsUrl($url);
    if ($parts === null || !in_array(strtolower($parts['host']), $allowedHosts, true)) {
        return 'Redirect oder Ziel liegt außerhalb der erlaubten HTTPS-Hosts.';
    }
    return isset($seen[$url]) ? 'Redirect-Schleife erkannt.' : null;
}

/** The requester is injectable for deterministic tests; production always uses request(). */
function fetchPage(string $url, array $allowedHosts, callable $requester): array
{
    $seen = [];
    $failure = 'Zu viele Redirects.';
    for ($i = 0; $i <= 5; $i++) {
        $routeError = redirectFailure($url, $allowedHosts, $seen);
        if ($routeError !== null) { $failure = $routeError; break; }
        $seen[$url] = true;
        $response = $requester($url);
        if (isset($response['error'])) { return $response; }
        if (!in_array($response['status'], [301, 302, 303, 307, 308], true)) {
            $response['url'] = $url;
            return $response;
        }
        $next = is_string($response['location'] ?? null) ? resolveLocation($url, $response['location']) : null;
        if ($next === null) { $failure = 'Redirect-Ziel fehlt oder ist ungültig.'; break; }
        $url = $next;
    }
    return ['error' => $failure];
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

function verifySite(array $siteConfig, ?string $baseUrl = null): array
{
    $baseUrl ??= is_string($siteConfig['base_url'] ?? null) ? $siteConfig['base_url'] : '';
    return verifySiteWithRequester($siteConfig, $baseUrl, __NAMESPACE__ . '\\request');
}

function verifySiteWithRequester(array $siteConfig, string $baseUrl, callable $requester): array
{
    $config = verificationInput($siteConfig, $baseUrl);
    $id = $config['id'];
    if ($config['problems'] !== []) {
        return array_map(static fn(string $problem): array =>
            finding($id, 'configuration', false, $problem, 'Site-Konfiguration korrigieren.'), $config['problems']);
    }
    if (!class_exists(\DOMDocument::class)) {
        return [finding($id, 'configuration', false, 'Die PHP-Erweiterung DOM fehlt.', 'DOM für PHP aktivieren.')];
    }

    $canonical = $config['canonical'];
    $hosts = array_unique([$config['baseHost'], $canonical]);
    $home = fetchPage($baseUrl, $hosts, $requester);
    $homeDom = responseOk($home) ? document($home['body']) : null;
    [$findings, $homeText] = verifyHomePage($id, $home, $canonical, $config['title'], $config['marker'], $homeDom);
    $expectedRelease = $config['release'];
    if ($expectedRelease !== null) {
        $findings[] = verifyRelease($id, 'release_home', 'Startseite', $homeDom, $expectedRelease);
    }
    foreach ($config['details'] as $index => $detail) {
        $page = fetchPage($detail['url'], $hosts, $requester);
        $dom = responseOk($page) ? document($page['body']) : null;
        $number = $index + 1;
        $findings[] = verifyDetailPage($id, $number, $page, $home, $homeText, $canonical, $dom, $detail);
        if ($expectedRelease !== null) {
            $findings[] = verifyRelease($id, 'release_detail_' . $number, 'Detailseite ' . $number, $dom, $expectedRelease);
        }
    }
    return $findings;
}

function verificationInput(array $config, string $baseUrl): array
{
    $rawId = $config['id'] ?? null;
    $validId = is_string($rawId) && preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $rawId) === 1;
    $id = $validId ? $rawId : '(ungültige Site-ID)';
    $base = httpsUrl($baseUrl);
    $canonical = $config['canonical_host'] ?? null;
    $title = $config['expected_title'] ?? null;
    $marker = $config['content_marker'] ?? null;
    $problems = [];
    if (!$validId) { $problems[] = 'Eine gültige Site-ID fehlt.'; }
    if (!verificationBaseValid($base)) {
        $problems[] = 'base_url muss eine HTTPS-Basisadresse ohne Query mit abschließendem / sein.';
    }
    if (!verificationCanonicalValid($canonical)) {
        $problems[] = 'canonical_host muss ein gültiger HTTPS-Hostname ohne Port sein.';
    }
    if (!verificationIdentityValid($title, $marker)) {
        $problems[] = 'expected_title oder content_marker muss nicht leer sein.';
    }
    $release = $config['expected_release'] ?? null;
    if (array_key_exists('expected_release', $config) && !validReleaseMarker($release)) {
        $problems[] = 'expected_release muss eine unveränderliche öffentliche Release-ID sein (1 bis 80 Zeichen: A–Z, a–z, 0–9, Punkt, Unterstrich, Bindestrich).';
    }
    [$details, $detailProblem] = verificationDetails($config['detail_pages'] ?? null, $baseUrl, $base, $release !== null);
    if ($detailProblem !== null) { $problems[] = $detailProblem; }
    return [
        'id' => $id,
        'baseHost' => strtolower($base['host'] ?? ''),
        'canonical' => $canonical,
        'title' => $title,
        'marker' => $marker,
        'details' => $details,
        'release' => $release,
        'problems' => $problems,
    ];
}

function verificationBaseValid(?array $base): bool
{
    return $base !== null && !isset($base['query']) && isset($base['path']) && str_ends_with($base['path'], '/');
}

function verificationCanonicalValid(mixed $canonical): bool
{
    return is_string($canonical) && $canonical === strtolower($canonical) &&
        preg_match('/\A[a-z0-9.-]+\z/D', $canonical) === 1 && httpsUrl('https://' . $canonical . '/') !== null;
}

function verificationIdentityValid(mixed $title, mixed $marker): bool
{
    return ($title === null || (is_string($title) && trim($title) !== '')) &&
        ($marker === null || (is_string($marker) && trim($marker) !== '')) &&
        !($title === null && $marker === null);
}

function validReleaseMarker(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,79}\z/D', $value) === 1;
}

function verificationDetails(mixed $details, string $baseUrl, ?array $base, bool $releaseProof): array
{
    if (!is_array($details) || !array_is_list($details) || $details === []) {
        return [[], 'Mindestens eine Detailseite fehlt.'];
    }
    $targets = [];
    foreach ($details as $detail) {
        $path = is_array($detail) ? ($detail['path'] ?? null) : $detail;
        if (!is_string($path) || $path === '' || str_starts_with($path, '//') ||
            preg_match('~\A[a-z][a-z0-9+.-]*:~i', $path) ||
            $base === null || ($url = resolveLocation($baseUrl, $path)) === null ||
            httpsUrl($url) === null || $url === $baseUrl) {
            return [[], 'Ein Detailseitenpfad ist ungültig oder bezeichnet die Startseite.'];
        }
        $title = is_array($detail) ? ($detail['expected_title'] ?? null) : null;
        $marker = is_array($detail) ? ($detail['content_marker'] ?? null) : null;
        // Exact titles are mandatory evidence when asserting a version, not for legacy checks.
        if (($releaseProof && $title === null) ||
            (is_array($detail) && !verificationIdentityValid($title, $marker))) {
            return [[], 'Für jede Detailseite einen nicht leeren erwarteten Titel oder Inhaltsmarker eintragen. Der Release-Nachweis benötigt immer den exakten Titel.'];
        }
        $targets[] = ['url' => $url, 'title' => $title, 'marker' => $marker];
    }
    return [$targets, null];
}

function responseOk(array $response): bool
{
    return !isset($response['error']) && ($response['status'] ?? null) === 200;
}

function failureSuffix(array $response): string
{
    if (isset($response['error'])) { return ': ' . $response['error']; }
    if (isset($response['status'])) { return ' (HTTP ' . $response['status'] . ').'; }
    return '.';
}

function verifyHomePage(
    string $id, array $response, string $canonical, ?string $title, ?string $marker, ?\DOMDocument $dom
): array {
    $ok = $dom !== null;
    $findings = [finding($id, 'home_status', $ok,
        $ok ? 'Startseite liefert HTTP 200.' : 'Startseite nicht erreichbar oder kein HTTP 200' . failureSuffix($response),
        $ok ? '' : 'HTTPS-Erreichbarkeit, Hosting und Redirects prüfen.')];
    if (!$ok) {
        $findings[] = finding($id, 'home_identity', false, 'Titel oder Marker konnte nicht geprüft werden.', 'Zuerst die Startseite erreichbar machen.');
        $findings[] = finding($id, 'canonical_host', false, 'Kanonischer Host konnte nicht geprüft werden.', 'Zuerst die Startseite erreichbar machen.');
        return [$findings, null];
    }
    $actualTitle = pageTitle($dom);
    $text = bodyText($dom);
    $identity = ($title !== null && $actualTitle === $title) || ($marker !== null && str_contains($text, $marker));
    $findings[] = finding($id, 'home_identity', $identity,
        $identity ? 'Erwarteter Titel oder Inhaltsmarker gefunden.' : 'HTTP 200 ohne erwarteten Titel oder Inhaltsmarker: mögliche Hosting-Standardseite.',
        $identity ? '' : 'Domain-Zuordnung, Deployment und erwarteten Titel oder Marker prüfen.');
    $hostOk = canonicalHostMatches($dom, $response['url'], $canonical);
    $findings[] = finding($id, 'canonical_host', $hostOk,
        $hostOk ? 'Kanonischer HTTPS-Host und aufgelöstes Ziel stimmen.' : 'Kanonischer HTTPS-Host fehlt oder stimmt nicht: mögliche Hosting-Standardseite.',
        $hostOk ? '' : 'HTTPS-Ziel und genau einen passenden absoluten Canonical-Link konfigurieren.');
    return [$findings, $text];
}

function matchesHttpsHost(string $url, string $expectedHost): bool
{
    $parts = httpsUrl($url);
    return $parts !== null && strtolower($parts['host']) === $expectedHost;
}

function canonicalHostMatches(\DOMDocument $dom, string $finalUrl, string $canonical): bool
{
    $links = [];
    foreach ($dom->getElementsByTagName('link') as $link) {
        if (in_array('canonical', preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [], true)) {
            $links[] = $link->getAttribute('href');
        }
    }
    return count($links) === 1 && matchesHttpsHost($links[0], $canonical) && matchesHttpsHost($finalUrl, $canonical);
}

function pageTitle(\DOMDocument $dom): string
{
    return trim($dom->getElementsByTagName('title')->item(0)?->textContent ?? '');
}

function verifyDetailPage(
    string $id, int $number, array $page, array $home, ?string $homeText, string $canonical,
    ?\DOMDocument $dom, array $expected
): array {
    $detailText = $dom !== null ? bodyText($dom) : '';
    $ok = $dom !== null && (!isset($home['url']) || $page['url'] !== $home['url']) &&
        matchesHttpsHost($page['url'], $canonical) && $detailText !== '' && ($homeText === null || $detailText !== $homeText);
    $label = 'Detailseite ' . $number;
    if (!$ok) {
        return finding($id, 'detail_' . $number, false,
            $label . ' nicht erreichbar, leer, wie die Startseite oder auf ein falsches Ziel umgeleitet' . failureSuffix($page),
            'Veröffentlichten Detailseitenpfad, HTTPS-Ziel und Redirects prüfen.');
    }
    if (($expected['title'] !== null && $expected['title'] !== pageTitle($dom)) ||
        ($expected['marker'] !== null && !str_contains($detailText, $expected['marker']))) {
        return finding($id, 'detail_' . $number, false, $label . ' liefert HTTP 200, aber nicht die erwartete Identität.',
            'Exakten Detailseitentitel und gegebenenfalls den sichtbaren Inhaltsmarker prüfen.');
    }
    $identified = $expected['title'] !== null || $expected['marker'] !== null;
    return finding($id, 'detail_' . $number, true,
        $label . ($identified ? ' liefert HTTP 200 und die erwartete Identität.' : ' liefert HTTP 200 und Inhalt.'));
}

/** One direct head marker only; no body, scripts, headers or query values can declare the release. */
function verifyRelease(string $id, string $check, string $label, ?\DOMDocument $dom, string $expected): array
{
    $markers = [];
    foreach ($dom?->getElementsByTagName('head')->item(0)?->childNodes ?? [] as $node) {
        if ($node instanceof \DOMElement && $node->tagName === 'meta' &&
            strtolower($node->getAttribute('name')) === 'cms-release') {
            $markers[] = $node->getAttribute('content');
        }
    }
    $observed = count($markers) === 1 && validReleaseMarker($markers[0]) ? $markers[0] : null;
    $ok = $expected === $observed;
    $message = match (true) {
        $dom === null => 'kein auswertbares HTTP-200-Dokument',
        count($markers) !== 1 => 'nicht genau ein Release-Marker im HTML-Head',
        $observed === null => 'ungültiger Release-Marker',
        !$ok => 'anderer Release-Marker als erwartet',
        default => 'erwarteter Release-Marker gefunden',
    };
    return finding($id, $check, $ok, $label . ': ' . $message . '.',
        $ok ? '' : 'Deployten Stand und Zwischenspeicher der Seite prüfen; öffentlichen Release-Marker nicht manuell vortäuschen.')
        + ['expectedRelease' => $expected, 'observedRelease' => $observed];
}

/** @return array{checkedAt:string, verdict:string, message:string} */
function verificationSummary(array $findings, ?\DateTimeImmutable $completedAt = null): array
{
    $checkedAt = ($completedAt ?? new \DateTimeImmutable())
        ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    if ($findings === [] || in_array('FEHLER', array_column($findings, 'status'), true)) {
        return ['checkedAt' => $checkedAt, 'verdict' => 'FEHLER', 'message' => 'Öffentlicher Stand nicht bestätigt.'];
    }
    if (in_array('release_home', array_column($findings, 'check'), true)) {
        return ['checkedAt' => $checkedAt, 'verdict' => 'RELEASE BESTÄTIGT',
            'message' => 'Erwarteter Release-Marker auf der Startseite und allen konfigurierten Detailseiten beobachtet.'];
    }
    return ['checkedAt' => $checkedAt, 'verdict' => 'ERREICHBAR',
        'message' => 'Öffentliche Seiten geprüft; keine konkrete Release-Fassung nachgewiesen.'];
}
