<?php
declare(strict_types=1);

namespace HybridCms\AdminContentUpdate;

use HybridCms\ContentUpdate\ContentUpdateException;
use StarterStorage;
use Throwable;
use const HybridCms\ContentUpdate\MAX_BYTES;

require_once __DIR__ . '/content-update.php';

const ACTIONS = [
    'stage-content-update-github', 'stage-content-update-manual',
    'apply-content-update-github', 'apply-content-update-staged',
    'github', 'manual', 'apply-github', 'apply-staged',
];

function isAction(mixed $action): bool
{
    return is_string($action) && in_array($action, ACTIONS, true);
}

function upload(mixed $file): string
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

function handle(StarterStorage $store, string $action, array $post, array $files): void
{
    if (in_array($action, ['apply-content-update-github', 'apply-content-update-staged', 'apply-github', 'apply-staged'], true)) {
        $expected = $post['expected'] ?? null;
        if (!is_string($expected) || preg_match('/\A[a-f0-9]{32}(?:[a-f0-9]{32})?\z/D', $expected) !== 1) {
            throw new ContentUpdateException('Die Paketkennung fehlt. Bitte die Seite neu laden.');
        }
        $result = in_array($action, ['apply-content-update-github', 'apply-github'], true)
            ? \HybridCms\ContentUpdate\applyGitHub($store, $expected)
            : \HybridCms\ContentUpdate\applyStaged($store, $expected);
        $_SESSION['content_update_applied'] = $result;
        return;
    }

    $kind = match ($action) {
        'stage-content-update-github', 'github' => 'github',
        'stage-content-update-manual', 'manual' => 'manual',
        default => throw new ContentUpdateException('Bitte eine zulässige Inhaltsquelle auswählen.'),
    };
    \HybridCms\ContentUpdate\stage($store, $kind, $kind === 'manual' ? upload($files['package'] ?? null) : null);
    $_SESSION['content_update_staged'] = true;
}

/** Site adapters may group the view in their operating area, without changing its actions. */
function target(): string
{
    return function_exists('hybridCmsSiteContentUpdateTarget')
        ? \hybridCmsSiteContentUpdateTarget()
        : 'admin.php?bereich=inhaltsupdate#inhaltsupdates';
}

function render(): void
{
    $problem = is_string($_SESSION['content_update_problem'] ?? null) ? $_SESSION['content_update_problem'] : '';
    unset($_SESSION['content_update_problem']);
    $completed = ($_SESSION['content_update_staged'] ?? false) === true;
    unset($_SESSION['content_update_staged']);
    $applied = is_array($_SESSION['content_update_applied'] ?? null) ? $_SESSION['content_update_applied'] : null;
    unset($_SESSION['content_update_applied']);

    $plan = null;
    try {
        $planFile = \starterPrivateFile('content-update-plan.json');
        if (is_file($planFile)) {
            $plan = \starterReadJson($planFile, 2 * MAX_BYTES);
        }
    } catch (Throwable $error) {
        $problem = $problem ?: 'Der letzte Prüfbericht ist nicht lesbar.';
        error_log('CMS content update report unavailable: ' . get_class($error));
    }
    $source = null;
    try {
        $source = \HybridCms\ContentUpdate\configuredSource();
    } catch (Throwable $error) {
        error_log('CMS content update source unavailable: ' . get_class($error));
    }
    $recent = $applied;
    try {
        $appliedFile = \starterPrivateFile('content-update-last-apply.json');
        if ($recent === null && is_file($appliedFile)) {
            $recent = \starterReadJson($appliedFile, 2 * MAX_BYTES);
        }
    } catch (Throwable $error) {
        $problem = $problem ?: 'Der letzte Übernahmebericht ist nicht lesbar.';
        error_log('CMS content update apply report unavailable: ' . get_class($error));
    }
    $csrf = \csrfToken();
    ?>
<div class="admin-stack" id="inhaltsupdates">
<p class="admin-field-help">Geprüfte Inhaltspakete bis 1 MiB übernehmen ausschließlich neue Beiträge als Entwürfe. Programmupdates und vollständige Sicherungen bleiben getrennte Arbeitsabläufe.</p>
<?php if ($problem !== ''): ?><div class="admin-alert admin-alert--error" role="alert"><span><?= \h($problem) ?> Ein früherer Prüfbericht wurde nicht ersetzt.</span></div><?php endif; ?>
<?php if ($completed): ?><div class="admin-alert admin-alert--success" role="status"><span>Inhaltspaket geprüft und privat vorbereitet. Nichts übernommen oder veröffentlicht.</span></div><?php endif; ?>
<section class="admin-card" aria-labelledby="github-quelle"><header class="admin-card-header"><h2 id="github-quelle">Freigegebene GitHub-Quelle</h2></header><div class="admin-card-body">
<?php if ($source === null): ?><p>Es ist noch keine gültige Quelle eingerichtet.</p><?php endif; ?>
<form method="post" action="<?= \h(target()) ?>" class="admin-form">
<input type="hidden" name="csrf" value="<?= \h($csrf) ?>">
<button class="admin-button" type="submit" name="action" value="stage-content-update-github"<?= $source === null ? ' disabled' : '' ?>>Nur prüfen</button>
<?php if ($source !== null): ?>
<input type="hidden" name="expected" value="<?= \h($source['sha256']) ?>">
<button class="admin-button" type="submit" name="action" value="apply-content-update-github">Neue Beiträge als Entwürfe anlegen</button>
<?php endif; ?>
</form></div></section>
<section class="admin-card" aria-labelledby="manuelle-quelle"><header class="admin-card-header"><h2 id="manuelle-quelle">JSON-Paket manuell prüfen</h2></header><div class="admin-card-body">
<form method="post" action="<?= \h(target()) ?>" class="admin-form" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= \h($csrf) ?>">
<label for="package">Inhaltspaket (JSON, bis 1 MiB)</label>
<input id="package" type="file" name="package" accept=".json,application/json" required>
<button class="admin-button" type="submit" name="action" value="stage-content-update-manual">Datei prüfen</button>
</form></div></section>
<?php if ($plan !== null): ?>
<section class="admin-card" aria-labelledby="pruefbericht"><header class="admin-card-header"><h2 id="pruefbericht">Letzter erfolgreicher Prüfbericht</h2></header><div class="admin-card-body">
<p><?= \h($plan['checked_at']) ?> · <?= ($plan['kind'] ?? '') === 'github' ? 'Freigegebene GitHub-Quelle' : 'Manuelle Datei' ?></p>
<p>SHA-256: <code><?= \h($plan['sha256']) ?></code></p>
<?php $labels = ['new'=>'Neu','changed'=>'Abweichend','identical'=>'Identisch','conflict'=>'Konflikt']; ?>
<ul><?php foreach ($labels as $key => $label): ?>
<li><?= \h($label) ?>: <?= (int)($plan['counts'][$key] ?? 0) ?></li>
<?php endforeach; ?></ul>
<details><summary>Geprüfte Beitragsadressen anzeigen</summary><ul>
<?php foreach ($plan['plan'] as $candidate): ?>
<li><?= \h($candidate['entry']['slug']) ?>: <?= \h($labels[$candidate['state']] ?? '') ?></li>
<?php endforeach; ?></ul></details>
<p>Der Bericht ist eine Momentaufnahme. Die Übernahme prüft den aktuellen Stand erneut.</p>
<?php if (($plan['kind'] ?? '') === 'manual' && is_string($plan['generation'] ?? null)): ?>
<form method="post" action="<?= \h(target()) ?>" class="admin-form">
<input type="hidden" name="csrf" value="<?= \h($csrf) ?>">
<input type="hidden" name="expected" value="<?= \h($plan['generation']) ?>">
<button class="admin-button" type="submit" name="action" value="apply-content-update-staged">Neue Beiträge aus dieser Datei als Entwürfe anlegen</button>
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
<p><?= \h($recent['applied_at']) ?> · SHA-256: <code><?= \h($recent['sha256']) ?></code></p>
<details><summary>Adressen einsehen</summary><ul>
<?php foreach ($recent['created'] as $slug): ?><li>Angelegt: <?= \h($slug) ?></li><?php endforeach; ?>
<?php foreach ($recent['skipped'] as $slug): ?><li>Übersprungen: <?= \h($slug) ?></li><?php endforeach; ?>
</ul></details></div></section>
<?php endif; ?>
</div>
<?php
}
