<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/content-update.php';

use HybridCms\ContentUpdate\ContentUpdateException;
use const HybridCms\ContentUpdate\MAX_BYTES;

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
session_name('STARTERCMS');
if (!starterAuthenticated()) {
    http_response_code(403);
    exit('Bitte zuerst in der CMS-Redaktion anmelden.');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
$problem = '';
$completed = false;

function contentUpdateUpload(mixed $file): string
{
    if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
        || !is_uploaded_file($file['tmp_name']) || !is_int($file['size'] ?? null) || $file['size'] > MAX_BYTES) {
        throw new ContentUpdateException('Bitte eine JSON-Paketdatei bis 1 MiB auswählen. Das ist kein Sicherungsupload.');
    }
    $bytes = file_get_contents($file['tmp_name'], false, null, 0, MAX_BYTES + 1);
    if ($bytes === false) {
        throw new ContentUpdateException('Die Paketdatei konnte nicht gelesen werden.');
    }
    return $bytes;
}

function contentUpdateKind(mixed $kind, mixed $file): array
{
    return match ($kind) {
        'github' => ['github',null],
        'manual' => ['manual',contentUpdateUpload($file)],
        default => throw new ContentUpdateException('Bitte eine zulässige Inhaltsquelle auswählen.'),
    };
}

if ($method === 'POST') {
    checkCsrf();
    try {
        [$kind, $upload] = contentUpdateKind($_POST['action'] ?? null, $_FILES['package'] ?? null);
        \HybridCms\ContentUpdate\stage(starterStorage(), $kind, $upload);
        $_SESSION['content_update_staged'] = true;
        redirect('admin-content-update.php');
    } catch (ContentUpdateException $error) {
        http_response_code(422);
        // Only fixed messages from our own validators can reach this handler.
        $problem = $error->getMessage();
    } catch (Throwable $error) {
        http_response_code(422);
        $problem = 'Prüfung nicht möglich: Private Konfiguration, Speicher und Schreibrechte der Zwischenablage prüfen.';
        error_log('CMS content update staging failed: ' . get_class($error));
    }
}
$completed = ($_SESSION['content_update_staged'] ?? false) === true;
unset($_SESSION['content_update_staged']);
$csrf = csrfToken();
$plan = null;
try {
    $planFile = starterPrivateFile('content-update-plan.json');
    if (is_file($planFile)) {
        $plan = starterReadJson($planFile, 2 * MAX_BYTES);
    }
} catch (Throwable $error) {
    $problem = $problem ?: 'Der letzte Prüfbericht ist nicht lesbar.';
}
$sourceReady = false;
try {
    $sourceReady = \HybridCms\ContentUpdate\configuredSource() !== [];
} catch (Throwable $error) {
    // Invalid configuration must not enable an outbound request.
}

?><!doctype html>
<html lang="de">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Inhaltsupdates · Redaktion</title><link rel="stylesheet" href="assets/admin.css"></head>
<body><main id="inhalt"><h1>Inhaltsupdates</h1>
<p><a href="admin.php">Zur Redaktion</a></p>
<p>Ein Klick prüft das freigegebene Paket und bereitet es privat vor. Bestehende Beiträge, Zugangsdaten und Website-Dateien bleiben unverändert.</p>
<?php if ($problem !== ''): ?><p role="alert"><?= h($problem) ?> Ein früherer Prüfbericht wurde nicht ersetzt.</p><?php endif; ?>
<?php if ($completed): ?><p role="status">Inhaltspaket geprüft und privat vorbereitet. Nichts übernommen oder veröffentlicht.</p><?php endif; ?>
<section aria-labelledby="github-quelle"><h2 id="github-quelle">Freigegebene GitHub-Quelle</h2>
<?php if (!$sourceReady): ?><p>Es ist noch keine gültige Quelle eingerichtet.</p><?php endif; ?>
<form method="post">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<button type="submit" name="action" value="github"<?= !$sourceReady ? ' disabled' : '' ?>>Inhaltsupdate prüfen</button>
</form></section>
<section aria-labelledby="manuelle-quelle"><h2 id="manuelle-quelle">JSON-Paket manuell prüfen</h2>
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<label for="package">Inhaltspaket (JSON, bis 1 MiB)</label>
<input id="package" type="file" name="package" accept=".json,application/json" required>
<button type="submit" name="action" value="manual">Datei prüfen</button>
</form></section>
<?php if ($plan !== null): ?>
<section aria-labelledby="pruefbericht"><h2 id="pruefbericht">Letzter erfolgreicher Prüfbericht</h2>
<p><?= h($plan['checked_at']) ?> · <?= $plan['kind'] === 'github' ? 'Freigegebene GitHub-Quelle' : 'Manuelle Datei' ?></p>
<p>SHA-256: <code><?= h($plan['sha256']) ?></code></p>
<?php $labels = ['new'=>'Neu','changed'=>'Abweichend','identical'=>'Identisch','conflict'=>'Konflikt']; ?>
<ul><?php foreach ($labels as $key => $label): ?>
<li><?= h($label) ?>: <?= (int)($plan['counts'][$key] ?? 0) ?></li>
<?php endforeach; ?></ul>
<details><summary>Geprüfte Beitragsadressen anzeigen</summary><ul>
<?php foreach ($plan['plan'] as $candidate): ?>
<li><?= h($candidate['entry']['slug']) ?>: <?= h($labels[$candidate['state']] ?? '') ?></li>
<?php endforeach; ?></ul></details>
<p>Der Bericht ist eine Momentaufnahme. Er übernimmt keine Änderungen; Konflikte bleiben unangetastet.</p>
</section>
<?php endif; ?>
</main></body></html>
