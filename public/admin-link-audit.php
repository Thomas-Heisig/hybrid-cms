<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/admin-layout.php';
require_once __DIR__ . '/../app/link-audit.php';
starterHeaders(true);

try {
    session_name('STARTERCMS');
    if (!starterAuthenticated()) {
        http_response_code(403);
        exit('Bitte zuerst als Administrator in der Redaktion anmelden.');
    }
    header('Cache-Control: no-store');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET','HEAD','POST'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD, POST');
        exit;
    }
    $report = null;
    $problem = false;
    $store = starterStorage();
    if ($method === 'POST') {
        checkCsrf();
        if (($_POST['action'] ?? '') !== 'audit-public-links') {
            http_response_code(422);
            $problem = true;
        } else {
            try {
                $report = \HybridCms\LinkAudit\audit($store);
            } catch (Throwable $error) {
                error_log('Q-03 link audit failed: ' . get_class($error));
                http_response_code(503);
                $problem = true;
            }
        }
    }

    adminShellStart('Linkprüfung', 'link-audit', $store->name(), 'Q-03 · Lokale öffentliche Ziele und Weiterleitungen');
    adminPageHeader('Öffentliche Links prüfen',
        'Prüft veröffentlichte CMS-Inhalte und gespeicherte Redirects dieser Installation. Keine Netzwerkabfragen und keine Änderungen.',
        '<a class="admin-button" href="admin.php?bereich=weiterleitungen">Weiterleitungen bearbeiten</a>');
    ?>
<section class="admin-card">
<header class="admin-card-header"><h2>Prüfumfang</h2></header>
<div class="admin-card-body">
<p>Die Prüfung verwendet nur öffentlich freigegebene Inhaltsfassungen. Externe Links, statische Dateien, Byte-Erreichbarkeit von Medien und nicht registrierte Site-Routen werden nicht abgerufen. Der öffentliche Release-Nachweis bleibt unter „Website prüfen“.</p>
<p>Ungeprüfte und externe Ziele zählen separat. Fehlerhinweise nennen die öffentliche Ausgangsseite und Linkposition oder die Kennung einer Weiterleitung; unbearbeitete Linkadressen, private Zielnamen und Anmeldeparameter werden nicht in den Bericht übernommen.</p>
<form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<input type="hidden" name="action" value="audit-public-links">
<div class="admin-form-actions"><button type="submit" class="admin-button admin-button--primary">Lokale Linkprüfung starten</button></div>
</form>
</div></section>
<?php if ($problem): ?>
<?php adminAlert('Die Linkprüfung konnte nicht abgeschlossen werden. Speicher, öffentliche Ausgabe und PHP-DOM prüfen. Es wurde nichts geändert.'); ?>
<?php endif; ?>
<?php if ($report !== null): ?>
<?php
$labels = [
    'public_sources'=>'Öffentliche Quellen', 'links'=>'Geprüfte Links', 'redirects'=>'Weiterleitungsregeln',
    'ok'=>'Gültig', 'redirect'=>'Gültige Weiterleitung', 'broken'=>'Defekt', 'cycle'=>'Schleifen',
    'restricted'=>'Geschützte Ziele', 'skipped'=>'Nicht bewertet', 'render_errors'=>'Nicht lesbare öffentliche Quellen',
];
$hasProblems = \HybridCms\LinkAudit\hasProblems($report);
?>
<section class="admin-card admin-mt-1" aria-labelledby="audit-results">
<header class="admin-card-header"><h2 id="audit-results">Prüfergebnis</h2></header>
<div class="admin-card-body">
<p><strong><?= $hasProblems ? 'Handlungsbedarf oder unvollständige Prüfung' : 'Keine Defekte im geprüften lokalen Umfang' ?></strong></p>
<p>Site: <?= h($report['site'] ?? 'Lokale Installation (keine öffentliche Basisadresse eingerichtet)') ?></p>
<dl class="admin-status-list">
<?php foreach ($labels as $key => $label): ?>
<div><dt><?= h($label) ?></dt><dd><?= (int)$report['counts'][$key] ?></dd></div>
<?php endforeach; ?>
</dl>
<?php if (!$report['complete']): ?><p role="alert">Teilprüfung: Das Schutzlimit für Quellen, Links oder Regeln wurde erreicht. Nicht alle Ziele sind bewertet.</p><?php endif; ?>
<?php if ($report['findings_truncated']): ?><p>Nur die ersten <?= \HybridCms\LinkAudit\MAX_FINDINGS ?> Befunde werden angezeigt. Die Zähler umfassen alle geprüften Befunde.</p><?php endif; ?>
<?php if ($report['findings'] === []): ?>
<p>Keine konkreten Fehler oder Weiterleitungsbefunde. Nicht bewertete Ziele bleiben unbestätigt.</p>
<?php else: ?>
<div class="admin-table-wrap">
<table class="admin-table">
<thead><tr><th>Ausgang</th><th>Befund</th><th>Hinweis</th></tr></thead>
<tbody>
<?php foreach ($report['findings'] as $entry): ?>
<tr>
<td>
<?php if (isset($entry['source'])): ?>
<a href="<?= h(ltrim($entry['source'], '/')) ?>" target="_blank" rel="noopener"><?= h($entry['source']) ?></a>
<?php if (isset($entry['link'])): ?> · Link <?= (int)$entry['link'] ?><?php endif; ?>
<?php else: ?>
<a href="admin.php?redirect=<?= (int)$entry['redirect_id'] ?>">Weiterleitung #<?= (int)$entry['redirect_id'] ?></a>
<?php endif; ?>
</td>
<td><?= h($labels[$entry['status']] ?? $entry['status']) ?></td>
<td><?= h($entry['hint']) ?>
<?php if (isset($entry['target'])): ?>
<a href="<?= h(ltrim($entry['target'], '/')) ?>" target="_blank" rel="noopener"><?= h($entry['target']) ?></a>
<?php endif; ?>
<?php if (isset($entry['redirect_ids'])): ?>
<span>Regeln: <?= h(implode(', ', array_map('strval', $entry['redirect_ids']))) ?></span>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</div></section>
<?php endif; ?>
<?php
    adminShellEnd();
} catch (Throwable $error) {
    starterError($error);
}
