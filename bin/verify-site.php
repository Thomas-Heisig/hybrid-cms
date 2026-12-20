<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/verification.php';

use HybridCms\Verification\SiteVerificationConfigurationException;
use function HybridCms\Verification\loadSites;
use function HybridCms\Verification\verifySite;

if ($argc !== 2 || $argv[1] === '') {
    fwrite(STDERR, "Aufruf: php bin/verify-site.php <site-id|--all>\n");
    exit(1);
}
try {
    $sites = loadSites();
    if ($sites === []) {
        throw new SiteVerificationConfigurationException('Keine Sites konfiguriert.');
    }
    if ($argv[1] !== '--all') {
        if (!isset($sites[$argv[1]])) {
            throw new SiteVerificationConfigurationException('Site-ID nicht konfiguriert.');
        }
        $sites = [$argv[1] => $sites[$argv[1]]];
    }
    $failed = false;
    foreach ($sites as $site) {
        $baseUrl = is_string($site['base_url'] ?? null) ? $site['base_url'] : '';
        foreach (verifySite($site, $baseUrl) as $result) {
            fwrite(STDOUT, sprintf("[%s] %s / %s: %s\n", $result['status'], $result['site'], $result['check'], $result['message']));
            if ($result['fixHint'] !== '') {
                fwrite(STDOUT, "  Hinweis: {$result['fixHint']}\n");
            }
            $failed = $failed || $result['status'] === 'FEHLER';
        }
    }
    exit($failed ? 1 : 0);
} catch (SiteVerificationConfigurationException $error) {
    fwrite(STDERR, 'CMS-07 FEHLER: ' . $error->getMessage() . "\n");
    exit(1);
}
