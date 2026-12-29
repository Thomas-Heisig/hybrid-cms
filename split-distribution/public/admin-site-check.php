<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-site-verification.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Websites prüfen.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $sites = [];
    $configurationError = '';
    try {
        $sites = splitVerificationSites();
    } catch (\HybridCms\Verification\SiteVerificationConfigurationException $error) {
        $configurationError = $error->getMessage();
    }
    $result = null;
    if ($method === 'POST') {
        checkCsrf();
        $id = $_POST['site'] ?? null;
        if (!is_string($id) || !isset($sites[$id])) {
            http_response_code(400);
            $configurationError = 'Die ausgewählte Website ist nicht konfiguriert.';
        } else {
            $findings = \HybridCms\Verification\verifySite($sites[$id]);
            $result = ['id' => $id, 'findings' => $findings,
                'summary' => \HybridCms\Verification\verificationSummary($findings)];
        }
    }
    splitHtmlStart($site, 'Website prüfen', true);
    $compatibility = splitThemeCompatibility(splitPublishedPages(), splitContentDatabase(), $site['site_id']);
    $compatibilityOk = $compatibility === [];
    echo '<header class="site-check-header"><div><h1>Website prüfen</h1>'
        . '<p>Veröffentlichten Stand, Theme-Kompatibilität und erreichbare Detailseiten prüfen.</p></div>'
        . '<a class="cms-secondary-action" href="admin-background-jobs.php">Hintergrundaufträge</a> '
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></header>';
    echo '<section class="site-check-notice"><strong>Geprüfter Umfang</strong>'
        . '<p>Nur auf ausdrücklichen Start werden die konfigurierte HTTPS-Adresse und Detailseiten abgerufen. '
        . 'CMS-Inhalte werden dabei nicht geändert. Die Prüfung ersetzt keine vollständige Sicherheits- oder Barrierefreiheitsprüfung.</p></section>';
    echo '<section class="site-check-compatibility"><div class="site-check-section-heading">'
        . '<div><h2>Theme-Kompatibilität</h2><p>Veröffentlichte strukturierte Texte und definierte Pflichtfelder.</p></div>'
        . '<span class="site-check-status ' . ($compatibilityOk ? 'is-ok' : 'is-error') . '">'
        . ($compatibilityOk ? 'Kompatibel' : 'Prüfung nötig') . '</span></div>'
        . splitThemeCompatibilityHtml($compatibility) . '</section>';
    if ($configurationError !== '') {
        echo '<div class="site-check-alert site-check-alert--error" role="alert">' . h($configurationError) . '</div>';
    }
    if ($sites === []) {
        echo '<div class="site-check-empty"><strong>Keine Websites konfiguriert</strong>'
            . '<p>Admins können Ziele in <code>private/config/sites.json</code> hinterlegen.</p></div>';
    }
    echo '<section class="site-check-sites"><div class="site-check-section-heading">'
        . '<div><h2>Konfigurierte Websites</h2><p>' . count($sites) . ' geprüftes Ziel' . (count($sites) === 1 ? '' : 'e') . '</p></div></div>';
    foreach ($sites as $id => $configuration) {
        echo '<article class="site-check-card"><header><div><span class="site-check-monogram" aria-hidden="true">'
            . h(mb_strtoupper(mb_substr($id, 0, 1))) . '</span><div><h3>' . h($id) . '</h3>'
            . '<span>Externe HTTPS-Prüfung</span></div></div><span class="site-check-status is-neutral">Bereit</span></header>'
            . '<dl class="site-check-meta"><div><dt>Startadresse</dt><dd><code>' . h($configuration['base_url'])
            . '</code></dd></div><div><dt>Kanonischer Host</dt><dd><code>' . h($configuration['canonical_host'])
            . '</code></dd></div></dl><form method="post">'
            . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="site" value="' . h($id) . '">'
            . '<button type="submit" class="site-check-run-button">Website jetzt prüfen</button></form></article>';
    }
    echo '</section>';
    if (is_array($result)) {
        $resultOk = $result['summary']['verdict'] !== 'FAIL';
        echo '<section class="site-check-result"><div class="site-check-result-heading"><div><h2>Prüfergebnis: '
            . h($result['id']) . '</h2><p>' . h($result['summary']['message']) . '</p></div>'
            . '<span class="site-check-status ' . ($resultOk ? 'is-ok' : 'is-error') . '">'
            . h($result['summary']['verdict']) . '</span></div>'
            . '<div class="site-check-result-time">Geprüft am ' . h($result['summary']['checkedAt']) . ' UTC</div>'
            . '<ul class="site-check-findings">';
        foreach ($result['findings'] as $finding) {
            $findingStatus = strtolower((string) $finding['status']);
            $tone = in_array($findingStatus, ['fail', 'error', 'broken'], true) ? 'is-error'
                : (in_array($findingStatus, ['pass', 'ok'], true) ? 'is-ok' : 'is-neutral');
            echo '<li class="' . $tone . '"><span class="site-check-finding-status">'
                . h($finding['status']) . '</span><div><strong>' . h($finding['check']) . '</strong><p>'
                . h($finding['message']);
            if ($finding['fixHint'] !== '') {
                echo '<br><span>' . h($finding['fixHint']) . '</span>';
            }
            if (isset($finding['expectedRelease'])) {
                echo ' Erwartet: ' . h($finding['expectedRelease']) . '; beobachtet: '
                    . h($finding['observedRelease'] ?? 'kein eindeutiger Marker') . '.';
            }
            echo '</p></div></li>';
        }
        echo '</ul></section>';
    }
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
