<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/verification.php';
require_once __DIR__ . '/../app/admin-layout.php';
require_once __DIR__ . '/../app/admin-workspace.php';
starterHeaders(true);
if (function_exists('hybridCmsSiteVerificationPath')) {
    $target = hybridCmsSiteVerificationPath();
    if (is_string($target) && preg_match('/\Aadmin\.php\?bereich=[a-z-]+(?:\#[a-z-]+)?\z/D', $target)) {
        header('Location: ' . $target, true, 302);
        exit;
    }
}

function starter_action(string $action): void
{
    echo '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '"><input type="hidden" name="action" value="' . h($action) . '">';
}

try {
    session_name('STARTERCMS');
    if (!starterAuthenticated()) {
        http_response_code(403);
        echo 'Bitte zuerst in der Redaktion anmelden.';
        exit;
    }
    $sites = [];
    $results = [];
    $error = '';
    try {
        $sites = \HybridCms\Verification\loadSites();
        if ($sites === []) {
            $error = 'Keine Sites konfiguriert. Bitte die CMS-07-Konfiguration ergänzen.';
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            checkCsrf();
            $id = $_POST['site'] ?? null;
            $mode = $_POST['mode'] ?? 'now';
            if (!is_string($id) || !isset($sites[$id]) || !in_array($mode, ['now', 'after-deploy'], true)) {
                http_response_code(422);
                $error = 'Die ausgewählte Site oder der Prüfmodus ist ungültig.';
            } else {
                $site = $sites[$id];
                $findings = \HybridCms\Verification\verifySite($site);
                $results[$id] = ['findings' => $findings, 'summary' => \HybridCms\Verification\verificationSummary($findings), 'mode' => $mode];
            }
        }
    } catch (\HybridCms\Verification\SiteVerificationConfigurationException $problem) {
        $error = $problem->getMessage();
        http_response_code(503);
    }
    adminShellStart('Website prüfen', 'pruefung', starterStorage()->name(), 'CMS-07 · Veröffentlichte Sites und Release-Kennungen prüfen.');
    adminPageHeader(
        'Veröffentlichten Stand prüfen',
        'Nur die öffentliche Ausgabe der jeweiligen Site wird geprüft. CI, die neutrale Demo oder Nachbarprojekte ersetzen diese Prüfung nicht. Es werden keine Inhalte freigegeben oder geändert.'
    );
    ?>
    <?php if ($error !== ''): ?><div class="admin-alert admin-alert--error" role="alert"><span><?= h($error) ?></span></div><?php endif; ?>
    <?php if ($sites === []): ?>
    <section class="admin-card" aria-labelledby="verification-setup">
        <header class="admin-card-header"><h2 id="verification-setup">Prüfung vorbereiten</h2></header>
        <div class="admin-card-body">
        <p class="admin-field-help">Trage die HTTPS-Adresse, den kanonischen Host, den erwarteten Titel oder Inhaltsmarker der Startseite und die Detailseiten in <code>config/sites.json</code> außerhalb des Webordners ein.</p>
        <p class="admin-field-help">Für einen konkreten Release-Nachweis zusätzlich die erwartete Release-ID und die exakten Titel der Detailseiten angeben. Ohne diese Angaben ist noch keine Site geprüft.</p>
        </div>
    </section>
    <?php endif; ?>
    <div class="admin-verify-grid">
    <?php foreach ($sites as $id => $site): ?>
    <section class="admin-verify-card">
        <h2><?= h($id) ?></h2>
        <form method="post" class="admin-verify-actions">
            <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="site" value="<?= h($id) ?>">
            <button type="submit" class="admin-button admin-button--primary" name="mode" value="now">Jetzt prüfen</button>
            <button type="submit" class="admin-button" name="mode" value="after-deploy">Nach Deployment prüfen</button>
        </form>
        <?php if (!isset($results[$id])): ?>
        <p class="admin-field-help">In dieser Anfrage noch nicht geprüft.</p>
        <?php else: ?>
        <?php $summary = $results[$id]['summary']; ?>
        <div class="admin-verify-result">
        <?php if ($results[$id]['mode'] === 'after-deploy'): ?>
        <p class="admin-field-help">Prüfmodus: Nach Deployment (manuell ausgelöst).</p>
        <?php endif; ?>
        <p><strong class="admin-verdict"><?= h($summary['verdict']) ?></strong>: <?= h($summary['message']) ?></p>
        <p class="admin-field-help">Prüfung abgeschlossen: <time datetime="<?= h($summary['checkedAt']) ?>"><?= h($summary['checkedAt']) ?></time> (UTC)</p>
        <ul>
            <?php foreach ($results[$id]['findings'] as $result): ?>
            <li><strong><?= h($result['status']) ?> · <?= h($result['check']) ?>:</strong>
                <?= h($result['message']) ?>
                <?php if (isset($result['expectedRelease'])): ?>
                <p>Erwartet: <?= h($result['expectedRelease']) ?>; beobachtet: <?= h($result['observedRelease'] ?? 'kein eindeutiger Marker') ?>.</p>
                <?php endif; ?>
                <?php if ($result['fixHint'] !== ''): ?><p>Hinweis: <?= h($result['fixHint']) ?></p><?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        </div>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    </div>
    <?php
    adminShellEnd();
} catch (Throwable $error) {
    starterError($error);
}
