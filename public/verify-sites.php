<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/verification.php';
starterHeaders(true);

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
    starterPage('Veröffentlichten Stand prüfen');
    ?>
    <h1>CMS-07 · Veröffentlichten Stand prüfen</h1>
    <p>Nur die öffentliche Ausgabe der jeweiligen Site wird geprüft. CI, die neutrale Demo oder Nachbarprojekte ersetzen diese Prüfung nicht. Es werden keine Inhalte freigegeben oder geändert.</p>
    <p><a href="admin.php">Zurück zur Redaktion</a></p>
    <?php if ($error !== ''): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($sites === []): ?>
    <section aria-labelledby="verification-setup">
        <h2 id="verification-setup">Prüfung vorbereiten</h2>
        <p>Trage die HTTPS-Adresse, den kanonischen Host, den erwarteten Titel oder Inhaltsmarker der Startseite und die Detailseiten in <code>config/sites.json</code> außerhalb des Webordners ein.</p>
        <p>Für einen konkreten Release-Nachweis zusätzlich die erwartete Release-ID und die exakten Titel der Detailseiten angeben. Ohne diese Angaben ist noch keine Site geprüft.</p>
    </section>
    <?php endif; ?>
    <?php foreach ($sites as $id => $site): ?>
    <section>
        <h2><?= h($id) ?></h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="site" value="<?= h($id) ?>">
            <button type="submit" name="mode" value="now">Jetzt prüfen</button>
            <button type="submit" name="mode" value="after-deploy">Nach Deployment prüfen</button>
        </form>
        <?php if (!isset($results[$id])): ?>
        <p>In dieser Anfrage noch nicht geprüft.</p>
        <?php else: ?>
        <?php $summary = $results[$id]['summary']; ?>
        <?php if ($results[$id]['mode'] === 'after-deploy'): ?>
        <p>Prüfmodus: Nach Deployment (manuell ausgelöst).</p>
        <?php endif; ?>
        <p><strong><?= h($summary['verdict']) ?></strong>: <?= h($summary['message']) ?></p>
        <p>Prüfung abgeschlossen: <time datetime="<?= h($summary['checkedAt']) ?>"><?= h($summary['checkedAt']) ?></time> (UTC)</p>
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
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <?php
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
