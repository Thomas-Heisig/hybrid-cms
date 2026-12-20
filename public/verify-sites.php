<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/verification.php';
starter_headers(true);

try {
    session_name('STARTERCMS');
    if (!starter_authenticated()) {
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
            if (!is_string($id) || !isset($sites[$id])) {
                http_response_code(422);
                $error = 'Die ausgewählte Site ist nicht konfiguriert.';
            } else {
                $site = $sites[$id];
                $results[$id] = \HybridCms\Verification\verifySite(
                    $site,
                    is_string($site['base_url'] ?? null) ? $site['base_url'] : ''
                );
            }
        }
    } catch (RuntimeException $problem) {
        $error = $problem->getMessage();
        http_response_code(503);
    }
    starter_page('Veröffentlichten Stand prüfen');
    ?>
    <h1>CMS-07 · Veröffentlichten Stand prüfen</h1>
    <p>Nur die öffentliche Ausgabe der jeweiligen Site wird geprüft. CI oder Nachbarprojekte ersetzen diese Prüfung nicht. Es werden keine Inhalte freigegeben oder geändert.</p>
    <p><a href="admin.php">Zurück zur Redaktion</a></p>
    <?php if ($error !== ''): ?><p role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php foreach ($sites as $id => $site): ?>
    <section>
        <h2><?= h($id) ?></h2>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
            <input type="hidden" name="site" value="<?= h($id) ?>">
            <button type="submit">Jetzt prüfen</button>
        </form>
        <?php if (!isset($results[$id])): ?>
        <p>In dieser Anfrage noch nicht geprüft.</p>
        <?php else: ?>
        <ul>
            <?php foreach ($results[$id] as $result): ?>
            <li><strong><?= h($result['status']) ?> · <?= h($result['check']) ?>:</strong>
                <?= h($result['message']) ?>
                <?php if ($result['fixHint'] !== ''): ?><p>Hinweis: <?= h($result['fixHint']) ?></p><?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <?php
    starter_end();
} catch (Throwable $error) {
    starter_error($error);
}
