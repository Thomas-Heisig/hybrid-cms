<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/verification.php';

use function HybridCms\Verification\fetchPage;
use function HybridCms\Verification\publicIp;
use function HybridCms\Verification\resolveLocation;
use function HybridCms\Verification\verifySiteWithRequester;
use function HybridCms\Verification\verificationResponse;
use function HybridCms\Verification\verificationSummary;

function checkCms07(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL CMS-07: $message\n");
        exit(1);
    }
}

$site = [
    'id' => 'example',
    'canonical_host' => 'www.example.test',
    'expected_title' => 'Start · Beispiel',
    'detail_pages' => ['index.php?seite=detail'],
];
$base = 'https://www.example.test/';
$home = '<!doctype html><html><head><title>Start · Beispiel</title><link rel="alternate canonical" href="https://www.example.test/"></head><body>Willkommen</body></html>';
$detail = '<html><body><h1>Öffentlicher Detailinhalt</h1></body></html>';
$routes = [
    $base => ['status' => 200, 'body' => $home],
    $base . 'index.php?seite=detail' => ['status' => 200, 'body' => $detail],
];
$requester = static function (string $url) use (&$routes): array {
    return $routes[$url] ?? ['status' => 404, 'body' => ''];
};
$verify = static fn(array $config): array => verifySiteWithRequester($config, $base, $requester);
$statuses = static fn(array $result): array => array_column($result, 'status', 'check');
$allOk = static fn(array $result): bool => !in_array('FEHLER', array_column($result, 'status'), true);

checkCms07($allOk($verify($site)), 'Gültige Site mit öffentlicher Detailseite.');
$routes[$base]['body'] = str_replace('Start · Beispiel', 'Falscher Titel', $home);
checkCms07($statuses($verify($site))['home_identity'] === 'FEHLER', 'Falscher Titel.');
$markerSite = $site;
unset($markerSite['expected_title']);
$markerSite['content_marker'] = 'Willkommen';
checkCms07($allOk($verify($markerSite)), 'Marker kann Titel ersetzen.');
$markerSite['content_marker'] = 'Nicht vorhanden';
checkCms07($statuses($verify($markerSite))['home_identity'] === 'FEHLER', 'Fehlender Marker.');
$routes[$base]['body'] = '<html><head><title>Default hosting page</title></head><body>Server ready</body></html>';
$defaultResults = $verify($site);
checkCms07($statuses($defaultResults)['home_status'] === 'OK' &&
    $statuses($defaultResults)['home_identity'] === 'FEHLER' &&
    $statuses($defaultResults)['canonical_host'] === 'FEHLER' &&
    str_contains($defaultResults[1]['message'], 'Hosting-Standardseite'), 'HTTP-200-Hosting-Standardseite.');
$routes[$base]['body'] = str_replace('<link rel="alternate canonical" href="https://www.example.test/">', '', $home);
checkCms07($statuses($verify($site))['canonical_host'] === 'FEHLER', 'Fehlender Canonical-Link.');
$routes[$base]['body'] = str_replace('https://www.example.test/', 'http://www.example.test/', $home);
checkCms07($statuses($verify($site))['canonical_host'] === 'FEHLER', 'HTTP ist kein kanonischer HTTPS-Host.');
$routes[$base]['body'] = $home;
$routes[$base . 'index.php?seite=detail'] = ['status' => 404, 'body' => 'Nicht gefunden'];
checkCms07($statuses($verify($site))['detail_1'] === 'FEHLER', 'Detailseite nicht erreichbar.');
$routes[$base . 'index.php?seite=detail'] = ['status' => 200, 'body' => '<body><script>Kein sichtbarer Inhalt</script></body>'];
checkCms07($statuses($verify($site))['detail_1'] === 'FEHLER', 'Detailseite ohne sichtbaren Inhalt.');
$routes[$base . 'index.php?seite=detail'] = ['status' => 200, 'body' => $home];
checkCms07($statuses($verify($site))['detail_1'] === 'FEHLER', 'Startseiteninhalt ist kein Detailseiten-Nachweis.');
$routes[$base . 'index.php?seite=detail'] = ['status' => 302, 'location' => '/', 'body' => ''];
checkCms07($statuses($verify($site))['detail_1'] === 'FEHLER', 'Detailseite darf nicht auf die Startseite umleiten.');
$routes[$base . 'index.php?seite=detail'] = ['status' => 301, 'location' => '/neu', 'body' => ''];
$routes[$base . 'neu'] = ['status' => 200, 'body' => $detail];
checkCms07($allOk($verify($site)), 'Redirect zur veröffentlichten Detailseite.');
$routes[$base . 'neu'] = ['status' => 302, 'location' => '/index.php?seite=detail', 'body' => ''];
checkCms07($statuses($verify($site))['detail_1'] === 'FEHLER', 'Redirect-Schleife.');
$calls = 0;
$external = static function (string $url) use (&$calls): array {
    $calls++;
    return ['status' => 302, 'location' => 'https://other.example.test/', 'body' => ''];
};
checkCms07(isset(fetchPage($base, ['www.example.test'], $external)['error']) && $calls === 1,
    'Redirect auf fremden Host wird vor der Anfrage abgewiesen.');
checkCms07(resolveLocation($base . 'dir/old', '../neu/?x=1') === $base . 'neu/?x=1',
    'Relative Redirects bewahren Pfad und Query.');
checkCms07(resolveLocation($base . 'dir/old', '?x=2') === $base . 'dir/old?x=2' &&
    resolveLocation($base, '//www.example.test/new') === $base . 'new',
    'Query-only und netz-relative Redirects behalten ihre HTTPS-Semantik.');
$hops = 0;
$bounded = static function (string $url) use (&$hops): array {
    $hops++;
    return ['status' => 302, 'location' => '/hop-' . $hops, 'body' => ''];
};
checkCms07(fetchPage($base, ['www.example.test'], $bounded) === ['error' => 'Zu viele Redirects.'] && $hops === 6,
    'Redirect-Grenze bleibt unverändert.');
checkCms07(
    verificationResponse(false, 0, '', null, true) === ['error' => 'Die Antwort überschreitet 2 MiB.'] &&
    verificationResponse(false, 0, '', null, false) === ['error' => 'HTTPS-Anfrage oder TLS-Prüfung fehlgeschlagen.'],
    'Transport- und Größenfehler bleiben unterscheidbar.'
);
checkCms07(!publicIp('127.0.0.1') && !publicIp('10.0.0.1') && !publicIp('100.64.0.1') &&
    !publicIp('::1') && !publicIp('::ffff:127.0.0.1') && !publicIp('2002:7f00:1::') &&
    publicIp('8.8.8.8'), 'Nur öffentliche Zieladressen.');
$bad = $site;
unset($bad['detail_pages'], $bad['canonical_host'], $bad['expected_title']);
checkCms07(count($verify($bad)) === 3 && !$allOk($verify($bad)), 'Fehlende Pflichtangaben sind einzelne Fehler.');
$bad = $site;
$bad['canonical_host'] = 'www.example.test/path';
checkCms07(!$allOk($verify($bad)), 'Canonical-Host darf keinen Pfad enthalten.');
$neverContacted = static function (): never {
    throw new LogicException('Bei ungültiger Konfiguration darf keine Anfrage erfolgen.');
};
$invalid = verifySiteWithRequester([], 'http://www.example.test/', $neverContacted);
checkCms07(count($invalid) === 5 && array_column($invalid, 'check') === array_fill(0, 5, 'configuration'),
    'Ungültige Eingaben liefern alle fünf Konfigurationsfehler vor Netzwerkzugriff.');
$failurePage = static fn(string $url): array => ['error' => 'synthetischer Transportfehler'];
$transport = verifySiteWithRequester($site, $base, $failurePage);
checkCms07($statuses($transport) === [
    'home_status' => 'FEHLER', 'home_identity' => 'FEHLER', 'canonical_host' => 'FEHLER', 'detail_1' => 'FEHLER',
] && str_contains($transport[3]['message'], 'synthetischer Transportfehler'),
    'Fehlgeschlagene Start- und Detailanfragen bleiben getrennte Findings.');
$routes[$base]['body'] = '<html><head><title>Default</title></head><body>Default</body></html>';
$site['github_action'] = 'green';
$site['neighbor_project'] = 'green';
$site['demo'] = 'green';
checkCms07(!$allOk($verify($site)), 'Grüne CI oder Nachbarprojekt überdecken Site-Fehler nicht.');

// Release checks have fully synthetic responses; no configured host is contacted.
$legacy = $site;
$routes[$base]['body'] = $home;
$firstPath = 'index.php?seite=detail';
$secondPath = 'zweite-detailseite';
$release = 'test-release.2026-12-20';
$meta = '<meta name="cms-release" content="' . $release . '">';
$homeProof = str_replace('</head>', $meta . '</head>', $home);
$firstProof = '<html><head><title>Leistungen · Beispiel</title>' . $meta . '</head><body>Stabile Detailkennung</body></html>';
$secondProof = '<html><head><title>Referenzen · Beispiel</title>' . $meta . '</head><body>Veröffentlichte Referenz</body></html>';
$routes[$base . $firstPath] = ['status' => 200, 'body' => $firstProof];
$routes[$base . $secondPath] = ['status' => 200, 'body' => $secondProof];
$clock = new DateTimeImmutable('2026-12-20T14:00:00+01:00');
$legacyReport = verificationSummary($verify($legacy), $clock);
checkCms07($legacyReport['verdict'] === 'ERREICHBAR' && $legacyReport['checkedAt'] === '2026-12-20T13:00:00Z' &&
    str_contains($legacyReport['message'], 'keine konkrete Release-Fassung'), 'Legacy configuration must not prove a release.');
$proof = $legacy;
$proof['expected_release'] = $release;
$proof['detail_pages'] = [
    ['path' => $firstPath, 'expected_title' => 'Leistungen · Beispiel', 'content_marker' => 'Stabile Detailkennung'],
    ['path' => $secondPath, 'expected_title' => 'Referenzen · Beispiel'],
];
$routes[$base]['body'] = $homeProof;
$valid = $verify($proof);
$byCheck = array_column($valid, null, 'check');
checkCms07($allOk($valid) && verificationSummary($valid, $clock)['verdict'] === 'RELEASE BESTÄTIGT' &&
    $byCheck['release_home']['observedRelease'] === $release &&
    $byCheck['release_detail_1']['observedRelease'] === $release &&
    $byCheck['release_detail_2']['observedRelease'] === $release, 'All configured pages show the exact release and identity.');

$routes[$base . $firstPath]['body'] = str_replace('Leistungen · Beispiel', 'Unbeteiligte Seite', $firstProof);
checkCms07($statuses($verify($proof))['detail_1'] === 'FEHLER', 'Wrong detail page cannot prove the expected deployment.');
$routes[$base . $firstPath]['body'] = str_replace('Stabile Detailkennung', 'Anderer Inhalt', $firstProof);
checkCms07($statuses($verify($proof))['detail_1'] === 'FEHLER', 'Configured detail marker is additional to its exact title.');
$routes[$base . $firstPath]['body'] = $firstProof;
$routes[$base . $secondPath]['body'] = str_replace($release, 'old-synthetic-release', $secondProof);
$mismatch = $verify($proof);
$stale = array_column($mismatch, null, 'check')['release_detail_2'];
checkCms07($stale['status'] === 'FEHLER' && $stale['observedRelease'] === 'old-synthetic-release' &&
    $stale['expectedRelease'] === $release && verificationSummary($mismatch, $clock)['verdict'] === 'FEHLER',
    'An older cached detail page cannot prove the new release.');

foreach ([
    str_replace($meta, '', $secondProof),
    str_replace($meta, $meta . $meta, $secondProof),
    str_replace($meta, '', str_replace('<body>', '<body>' . $meta, $secondProof)),
    str_replace($meta, '<meta name="cms-release" content="ungültiges Beispiel">', $secondProof),
] as $wrong) {
    $routes[$base . $secondPath]['body'] = $wrong;
    $result = array_column($verify($proof), null, 'check')['release_detail_2'];
    checkCms07($result['status'] === 'FEHLER' && $result['observedRelease'] === null,
        'Missing, duplicate, non-head and malformed release markers are rejected.');
}
$routes[$base . $secondPath]['body'] = $secondProof;
$routes[$base]['body'] = str_replace($release, strtoupper($release), $homeProof);
checkCms07($statuses($verify($proof))['release_home'] === 'FEHLER', 'The release marker is matched exactly and is case-sensitive.');

$invalidProof = $proof;
$invalidProof['detail_pages'] = [$firstPath];
checkCms07(!$allOk(verifySiteWithRequester($invalidProof, $base, $neverContacted)), 'Legacy detail paths are not release identities.');
$invalidProof = $proof;
$invalidProof['expected_release'] = 'release with spaces';
checkCms07(!$allOk(verifySiteWithRequester($invalidProof, $base, $neverContacted)), 'Malformed release config fails before transport.');

$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cms07-' . bin2hex(random_bytes(12));
if (!mkdir($fixture, 0700) || !mkdir($fixture . '/app') || !mkdir($fixture . '/bin') || !mkdir($fixture . '/config')) {
    throw new RuntimeException('CLI-Testverzeichnis konnte nicht erstellt werden.');
}
try {
    if (!copy(dirname(__DIR__) . '/app/verification.php', $fixture . '/app/verification.php') ||
        !copy(dirname(__DIR__) . '/bin/verify-site.php', $fixture . '/bin/verify-site.php')) {
        throw new RuntimeException('CLI-Testdateien konnten nicht kopiert werden.');
    }
    $runCli = static function (string ...$arguments) use ($fixture): array {
        $process = proc_open([PHP_BINARY, $fixture . '/bin/verify-site.php', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) { throw new RuntimeException('CLI-Testprozess konnte nicht starten.'); }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    };
    file_put_contents($fixture . '/config/sites.json', '{"version":1,"sites":[]}');
    $emptyCli = $runCli('--all');
    file_put_contents($fixture . '/config/sites.json', '{"version":1,"sites":[{"id":"a"},{"id":"b"}]}');
    $allCli = $runCli('--all');
    $afterInvalidCli = $runCli('--after-deploy', 'a');
    $badOptionCli = $runCli('--after-deploy', '--all');
    $config = [
        'version' => 1,
        'sites' => [
            ['id' => 'good', 'base_url' => 'https://good.example.test/', 'canonical_host' => 'good.example.test',
                'expected_title' => 'Beispiel', 'detail_pages' => ['detail']],
            ['id' => 'bad', 'base_url' => 'https://bad.example.test/', 'canonical_host' => 'bad.example.test',
                'expected_title' => 'Beispiel', 'detail_pages' => ['detail'],
                'github_action' => 'green', 'demo' => 'green'],
        ],
    ];
    file_put_contents($fixture . '/config/sites.json', json_encode($config, JSON_THROW_ON_ERROR));
    $unknownCli = $runCli('unknown');
    $source = file_get_contents($fixture . '/app/verification.php');
    if ($source === false) { throw new RuntimeException('CLI-Testdatei konnte nicht gelesen werden.'); }
    $stub = <<<'PHP'
function request(string $url): array
{
    $parts = parse_url($url);
    if (($parts['path'] ?? '') === '/detail') {
        $release = getenv('CMS07_TEST_DETAIL_RELEASE') ?: 'new-package';
        return ['status' => 200, 'body' => '<html><head><title>Detailtitel</title>'
            . '<meta name="cms-release" content="' . $release . '"></head><body>Detailseite</body></html>'];
    }
    $host = $parts['host'];
    $title = $host === 'good.example.test' ? 'Beispiel' : 'Hosting Default';
    return ['status' => 200, 'body' => '<html><head><title>' . $title . '</title><meta name="cms-release" content="' . (getenv('CMS07_TEST_HOME_RELEASE') ?: 'new-package') . '"><link rel="canonical" href="https://' . $host . '/"></head><body>Startseite</body></html>'];
}
function fixtureUnusedRequest(string $url): array
PHP;
    $source = str_replace('function request(string $url): array', $stub, $source, $replacements);
    if ($replacements !== 1 || file_put_contents($fixture . '/app/verification.php', $source) === false) {
        throw new RuntimeException('CLI-Testtransport konnte nicht eingerichtet werden.');
    }
    $normalCli = $runCli('good');
    $afterCli = $runCli('--after-deploy', 'good');
    $allCheckedCli = $runCli('--all');
    $badAfterCli = $runCli('--after-deploy', 'bad');
    $missingStrictId = $runCli('--require-release', 'good');
    $badStrictId = $runCli('--require-release', 'good', 'bad id');
    $missingDetailTitle = $runCli('--require-release', 'good', 'new-package');
    $config['sites'][0]['detail_pages'] = [['path' => 'detail', 'expected_title' => 'Detailtitel']];
    file_put_contents($fixture . '/config/sites.json', json_encode($config, JSON_THROW_ON_ERROR));
    $strictOk = $runCli('--require-release', 'good', 'new-package');
    putenv('CMS07_TEST_HOME_RELEASE=old-package');
    putenv('CMS07_TEST_DETAIL_RELEASE=old-package');
    $staleBoth = $runCli('--require-release', 'good', 'new-package');
    putenv('CMS07_TEST_HOME_RELEASE');
    $staleDetail = $runCli('--require-release', 'good', 'new-package');
    putenv('CMS07_TEST_DETAIL_RELEASE');
    file_put_contents($fixture . '/config/sites.json', '{');
    $badJsonCli = $runCli('--all');
} finally {
    foreach (['/config/sites.json', '/app/verification.php', '/bin/verify-site.php'] as $file) {
        if (is_file($fixture . $file)) { unlink($fixture . $file); }
    }
    rmdir($fixture . '/config');
    rmdir($fixture . '/app');
    rmdir($fixture . '/bin');
    rmdir($fixture);
}
checkCms07($emptyCli[0] === 1 && str_contains($emptyCli[2], 'Keine Sites'), 'Leere Konfiguration scheitert in der CLI.');
checkCms07($allCli[0] === 1 && str_contains($allCli[2], 'a:') &&
    str_contains($allCli[2], 'b:') && str_contains($allCli[2], 'canonical_host') && $allCli[1] === '',
    'Ungültige Sites werden beim Laden einzeln gemeldet und vor Netzwerkzugriff abgewiesen.');
checkCms07($afterInvalidCli[0] === 1 && str_contains($afterInvalidCli[2], 'base_url') &&
    $badOptionCli[0] === 1 && str_contains($badOptionCli[2], 'Aufruf'),
    'Ungültige Konfiguration und after-deploy ohne konkrete Site scheitern.');
checkCms07($unknownCli[0] === 1 && str_contains($unknownCli[2], 'FEHLER'), 'Unbekannte Site scheitert in der CLI.');
checkCms07($normalCli[0] === 0 && $afterCli[0] === 0 &&
    str_contains($afterCli[1], 'Prüfmodus: Nach Deployment') &&
    preg_match('/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z \[ERREICHBAR\] good/', $afterCli[1]) === 1 &&
    preg_match_all('/\[OK\] good \/ ([a-z0-9_]+)/', $normalCli[1], $normalChecks) === 4 &&
    preg_match_all('/\[OK\] good \/ ([a-z0-9_]+)/', $afterCli[1], $afterChecks) === 4 &&
    $normalChecks[1] === $afterChecks[1] && str_contains($afterCli[1], 'keine konkrete Release-Fassung'),
    'After-deploy prüft dieselben Kriterien und nennt den UTC-Prüfzeitpunkt ohne falschen Release-Nachweis.');
checkCms07($allCheckedCli[0] === 1 && str_contains($allCheckedCli[1], '[ERREICHBAR] good') &&
    str_contains($allCheckedCli[1], '[FEHLER] bad') && str_contains($allCheckedCli[1], 'Hosting-Standardseite') &&
    $badAfterCli[0] === 1 && str_contains($badAfterCli[1], 'home_identity'),
    'Fehler einer Site bleiben trotz erfolgreicher anderer Site, grüner CI und Demo sichtbar.');
checkCms07($badJsonCli[0] === 1 && str_contains($badJsonCli[2], 'CMS-07 FEHLER') &&
    str_contains($badJsonCli[2], 'ungültiges JSON') && $badJsonCli[1] === '',
    'Die CLI meldet fehlerhafte Konfiguration ohne PHP-Stacktrace.');

checkCms07($missingStrictId[0] === 1 && str_contains($missingStrictId[2], 'Aufruf') &&
    $badStrictId[0] === 1 && str_contains($badStrictId[2], 'Paket-Release-ID') &&
    $missingDetailTitle[0] === 1 && str_contains($missingDetailTitle[1], 'exakten Titel'),
    'Strict verification requires an explicit valid package ID and exact detail identity.');
checkCms07($strictOk[0] === 0 && str_contains($strictOk[1], '[OK] good / release_home') &&
    str_contains($strictOk[1], '[OK] good / release_detail_1'),
    'Strict verification confirms the exact package on both pages.');
checkCms07($staleBoth[0] === 1 && str_contains($staleBoth[1], '[FEHLER] good / release_home') &&
    str_contains($staleBoth[1], '[FEHLER] good / release_detail_1') &&
    $staleDetail[0] === 1 && str_contains($staleDetail[1], '[OK] good / release_home') &&
    str_contains($staleDetail[1], '[FEHLER] good / release_detail_1'),
    'An older healthy deployment or one stale detail never passes strict verification.');

fwrite(STDOUT, "PASS CMS-07: site verification\n");
