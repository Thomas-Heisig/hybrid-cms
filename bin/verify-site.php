<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/app/verification.php';

use HybridCms\Verification\SiteVerificationConfigurationException;
use function HybridCms\Verification\loadSites;
use function HybridCms\Verification\validReleaseMarker;
use function HybridCms\Verification\verifySite;
use function HybridCms\Verification\verificationSummary;

$strict = $argc === 4 && $argv[1] === '--require-release';
$afterDeploy = $strict || ($argc === 3 && $argv[1] === '--after-deploy');
$selection = $afterDeploy ? $argv[2] : ($argc === 2 ? $argv[1] : '');
$expectedRelease = $strict ? $argv[3] : null;
if (($afterDeploy && $selection === '--all') ||
    ($selection !== '--all' && !preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $selection))) {
    fwrite(STDERR, "Aufruf: php bin/verify-site.php <site-id|--all> | --after-deploy <site-id> | --require-release <site-id> <paket-release-id>\n");
    exit(1);
}
try {
    if ($strict && !validReleaseMarker($expectedRelease)) {
        throw new SiteVerificationConfigurationException('Eine gültige erwartete Paket-Release-ID ist erforderlich.');
    }
    $sites = loadSites();
    if ($sites === []) {
        throw new SiteVerificationConfigurationException(
            'Keine Sites konfiguriert. HTTPS-Ziel, kanonischen Host und Testseiten in config/sites.json eintragen.'
        );
    }
    if ($selection !== '--all') {
        if (!isset($sites[$selection])) {
            throw new SiteVerificationConfigurationException('Site-ID nicht konfiguriert.');
        }
        $sites = [$selection => $sites[$selection]];
    }
    $failed = false;
    foreach ($sites as $site) {
        if ($strict) {
            // Use the independently supplied package identity, never an observed page marker.
            $site['expected_release'] = $expectedRelease;
        }
        $findings = verifySite($site);
        $summary = verificationSummary($findings);
        if ($strict) {
            fwrite(STDOUT, "Prüfmodus: Verbindlicher Nachweis der angegebenen Paket-Release-ID.\n");
        } elseif ($afterDeploy) {
            fwrite(STDOUT, "Prüfmodus: Nach Deployment (manuell ausgelöst).\n");
        }
        fwrite(STDOUT, sprintf("%s [%s] %s: %s\n", $summary['checkedAt'], $summary['verdict'], $site['id'], $summary['message']));
        foreach ($findings as $result) {
            fwrite(STDOUT, sprintf("[%s] %s / %s: %s\n", $result['status'], $result['site'], $result['check'], $result['message']));
            if (isset($result['expectedRelease'])) {
                fwrite(STDOUT, sprintf("  Erwartet: %s; beobachtet: %s\n",
                    $result['expectedRelease'], $result['observedRelease'] ?? 'kein eindeutiger Marker'));
            }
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
