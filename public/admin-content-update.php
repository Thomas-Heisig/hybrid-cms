<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/content-update.php';
require_once __DIR__ . '/../app/admin-layout.php';

use HybridCms\ContentUpdate\ContentUpdateException;
use const HybridCms\ContentUpdate\MAX_BYTES;

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
session_name('STARTERCMS');
$authenticated = starterAuthenticated();
header('Cache-Control: no-store');
if (!$authenticated) {
    http_response_code(403);
    exit('Bitte zuerst in der CMS-Redaktion anmelden.');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
function starter_action(string $action): void
{
    echo '<input type="hidden" name="csrf" value="' . h(csrfToken())
        . '"><input type="hidden" name="action" value="' . h($action) . '">';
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
        $action = $_POST['action'] ?? null;
        if ($action === 'apply-github' || $action === 'apply-staged') {
            $expected = $_POST['expected'] ?? null;
            if (!is_string($expected) || preg_match('/\A[a-f0-9]{32}(?:[a-f0-9]{32})?\z/D', $expected) !== 1) {
                throw new ContentUpdateException('Die Paketkennung fehlt. Bitte die Seite neu laden.');
            }
            $result = $action === 'apply-github'
                ? \HybridCms\ContentUpdate\applyGitHub(starterStorage(), $expected)
                : \HybridCms\ContentUpdate\applyStaged(starterStorage(), $expected);
            $_SESSION['content_update_applied'] = $result;
        } else {
            [$kind, $upload] = contentUpdateKind($action, $_FILES['package'] ?? null);
            \HybridCms\ContentUpdate\stage(starterStorage(), $kind, $upload);
            $_SESSION['content_update_staged'] = true;
        }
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
$applied = is_array($_SESSION['content_update_applied'] ?? null) ? $_SESSION['content_update_applied'] : null;
unset($_SESSION['content_update_applied']);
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
$source = null;
try {
    $source = \HybridCms\ContentUpdate\configuredSource();
} catch (Throwable $error) {
    // Invalid configuration must not enable an outbound request.
}
$recent = $applied;
try {
    $appliedFile = starterPrivateFile('content-update-last-apply.json');
    if ($recent === null && is_file($appliedFile)) {
        $recent = starterReadJson($appliedFile, 2 * MAX_BYTES);
    }
} catch (Throwable $error) {
    $problem = $problem ?: 'Der letzte Übernahmebericht ist nicht lesbar.';
}

adminShellStart('Inhaltsupdates', 'inhaltsupdate', starterStorage()->name());
adminPageHeader('Inhaltsupdates',
    'Neue Beiträge prüfen und als Entwürfe anlegen. Bestehende Inhalte bleiben unverändert.',
    '<a class="admin-button" href="admin.php?bereich=sicherung">Betrieb &amp; Sicherung</a>');
?>
<div class="admin-stack">
<p class="admin-field-help">Dieses Formular übernimmt Inhaltspakete bis 1 MiB. Programmupdates und vollständige Sicherungen gehören in Betrieb &amp; Sicherung.</p>
<?php if ($problem !== ''): ?><p role="alert"><?= h($problem) ?> Ein früherer Prüfbericht wurde nicht ersetzt.</p><?php endif; ?>
<?php if ($completed): ?><p role="status">Inhaltspaket geprüft und privat vorbereitet. Nichts übernommen oder veröffentlicht.</p><?php endif; ?>
<section class="admin-card" aria-labelledby="github-quelle"><header class="admin-card-header"><h2 id="github-quelle">Freigegebene GitHub-Quelle</h2></header><div class="admin-card-body">
<?php if ($source === null): ?><p>Es ist noch keine gültige Quelle eingerichtet.</p><?php endif; ?>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<button type="submit" name="action" value="github"<?= $source === null ? ' disabled' : '' ?>>Nur prüfen</button>
<?php if ($source !== null): ?>
<input type="hidden" name="expected" value="<?= h($source['sha256']) ?>">
<button type="submit" name="action" value="apply-github">Neue Beiträge als Entwürfe anlegen</button>
<?php endif; ?>
</form></div></section>
<section class="admin-card" aria-labelledby="manuelle-quelle"><header class="admin-card-header"><h2 id="manuelle-quelle">JSON-Paket manuell prüfen</h2></header><div class="admin-card-body">
<form method="post" class="admin-form" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<label for="package">Inhaltspaket (JSON, bis 1 MiB)</label>
<input id="package" type="file" name="package" accept=".json,application/json" required>
<button type="submit" name="action" value="manual">Datei prüfen</button>
</form></div></section>
<?php if ($plan !== null): ?>
<section class="admin-card" aria-labelledby="pruefbericht"><header class="admin-card-header"><h2 id="pruefbericht">Letzter erfolgreicher Prüfbericht</h2></header><div class="admin-card-body">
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
<p>Der Bericht ist eine Momentaufnahme. Die Übernahme prüft den aktuellen Stand erneut.</p>
<?php if (($plan['kind'] ?? '') === 'manual' && is_string($plan['generation'] ?? null)): ?>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<input type="hidden" name="expected" value="<?= h($plan['generation']) ?>">
<button type="submit" name="action" value="apply-staged">Neue Beiträge aus dieser Datei als Entwürfe anlegen</button>
</form>
<?php endif; ?>
</div></section>
<?php endif; ?>
<?php if ($recent !== null): ?>
<section class="admin-card" aria-labelledby="uebernahme"><header class="admin-card-header"><h2 id="uebernahme">Letzte Übernahme</h2></header><div class="admin-card-body">
<p<?= $applied !== null ? ' role="status"' : '' ?>><?= count($recent['created']) ?> Entwürfe angelegt. <?= count($recent['skipped']) ?> bestehende oder reservierte Adressen übersprungen. Nichts veröffentlicht.</p>
<?php if (($recent['log_failed'] ?? false) === true): ?>
<p role="alert">Die Übernahme war erfolgreich, der Bericht konnte aber nicht dauerhaft gespeichert werden.</p>
<?php endif; ?>
<p><?= h($recent['applied_at']) ?> · SHA-256: <code><?= h($recent['sha256']) ?></code></p>
<details><summary>Adressen einsehen</summary><ul>
<?php foreach ($recent['created'] as $slug): ?><li>Angelegt: <?= h($slug) ?></li><?php endforeach; ?>
<?php foreach ($recent['skipped'] as $slug): ?><li>Übersprungen: <?= h($slug) ?></li><?php endforeach; ?>
</ul></details></div></section>
<?php endif; ?>
</div>
<?php adminShellEnd();
