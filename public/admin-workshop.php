<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/workshop.php';
require_once __DIR__ . '/../app/admin-layout.php';
use HybridCms\Workshop;

starterHeaders(true);
header('Referrer-Policy: no-referrer');
try {
    session_name('STARTERCMS');
    Workshop\requireOwner();
    header('Cache-Control: no-store');
    $catalog = Workshop\catalog();
    if ($catalog === null) { http_response_code(404); exit('Keine Themenwerkstatt konfiguriert.'); }
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method,['GET','HEAD','POST'],true)) {
        header('Allow: GET, HEAD, POST'); http_response_code(405); exit('Methode nicht erlaubt.');
    }
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        try { Workshop\change($catalog,$_POST); redirect('admin-workshop.php'); }
        catch (InvalidArgumentException $problem) { $error = $problem->getMessage(); http_response_code(422); }
    } elseif (isset($_GET['download'])) {
        if (!is_string($_GET['id'] ?? null) || !is_string($_GET['download'])) { http_response_code(400); exit('Ungültiger Download.'); }
        try { Workshop\download($_GET['id'],$_GET['download']); }
        catch (InvalidArgumentException $problem) { http_response_code(404); exit('Einsendung nicht gefunden.'); }
    }
    $state = Workshop\state();
    $token = csrfToken();
    $entries = array_reverse($state['entries']);
    adminShellStart('Themenwerkstatt','workshop',starterStorage()->name());
    adminPageHeader('Themenwerkstatt','Öffentliche Rechercheaufgaben, geschützter Eingang und Export zur privaten Bearbeitung.');
    ?>
<?php if ($error !== ''): ?><p role="alert" class="admin-alert admin-alert--error"><?= h($error) ?></p><?php endif; ?>
<div class="admin-stack">
<section class="admin-card"><header class="admin-card-header"><h2>Einsendungen (<?= count($entries) ?>)</h2></header>
<div class="admin-card-body">
<p>Einsendungen niemals ungeprüft öffnen oder veröffentlichen. Originaldateien sind Quarantänedateien, keine freigegebenen Medien. Vor lokaler Bearbeitung mit Sicherheitssoftware prüfen. Download löscht nichts. Keine privaten Einsendungen ins Git-Repository übernehmen.</p>
<form method="post" class="admin-form"><input type="hidden" name="csrf" value="<?= h($token) ?>"><input type="hidden" name="action" value="settings">
<label class="admin-checkbox"><input type="checkbox" name="enabled" value="1" <?= $state['enabled'] ? 'checked' : '' ?>> Neue öffentliche Einsendungen annehmen</label>
<button class="admin-button">Speichern</button></form>
<p><a href="workshop.php">Öffentliche Aufgaben ansehen</a></p>
<?php foreach ($entries as $entry): ?>
<article class="admin-card"><header class="admin-card-header"><h3><?= h($entry['task']['title']) ?> · <?= h($entry['task']['id']) ?></h3><span><?= $entry['processed'] ? 'Bearbeitet' : 'Neu' ?></span></header>
<div class="admin-card-body">
<p><?= h($entry['received_at']) ?> · <?= h($entry['name'] ?: 'Anonym') ?> <?= h($entry['email']) ?></p>
<p><?= nl2br(h($entry['message']),false) ?></p>
<p><strong>Herkunft:</strong> <?= nl2br(h($entry['source']),false) ?><br><strong>Rechte:</strong> <?= h(Workshop\RIGHTS[$entry['rights']] ?? 'Ungeklärt') ?></p>
<?php if ($entry['file'] !== null): ?><p>Original: <?= h($entry['file']['name']) ?> · <?= (int)$entry['file']['size'] ?> Bytes · ungeprüft</p><?php endif; ?>
<p><a href="admin-workshop.php?download=json&amp;id=<?= h($entry['id']) ?>">Metadaten und Hinweis (JSON)</a>
<?php if ($entry['file'] !== null): ?> · <a href="admin-workshop.php?download=file&amp;id=<?= h($entry['id']) ?>">Original herunterladen</a><?php endif; ?>
<?php if (class_exists(ZipArchive::class)): ?> · <a href="admin-workshop.php?download=zip&amp;id=<?= h($entry['id']) ?>">Komplette Einsendung als ZIP</a><?php endif; ?></p>
<form method="post" class="admin-form"><input type="hidden" name="csrf" value="<?= h($token) ?>"><input type="hidden" name="action" value="processed"><input type="hidden" name="id" value="<?= h($entry['id']) ?>"><input type="hidden" name="processed" value="<?= $entry['processed'] ? '0' : '1' ?>"><button class="admin-button"><?= $entry['processed'] ? 'Wieder öffnen' : 'Als bearbeitet markieren' ?></button></form>
<form method="post" class="admin-form"><input type="hidden" name="csrf" value="<?= h($token) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($entry['id']) ?>"><label class="admin-checkbox"><input type="checkbox" name="confirm" value="1" required> Einsendung und Datei endgültig löschen</label><button class="admin-button admin-button--danger">Löschen</button></form>
</div></article>
<?php endforeach; ?>
<?php if ($entries === []): ?><p>Keine Einsendungen vorhanden.</p><?php endif; ?></div></section>
<section class="admin-card"><header class="admin-card-header"><h2>Aufgabenstatus (<?= count($catalog['tasks']) ?>)</h2></header><div class="admin-card-body">
<p>Der Status erscheint öffentlich, niemals der Inhalt der Einsendungen. Erst nach fachlicher Prüfung auf „Erledigt“ setzen.</p>
<?php $groups=[]; foreach ($catalog['tasks'] as $task) { $groups[$task['group']][]=$task; } foreach ($groups as $group=>$items): ?>
<details><summary><?= h($group) ?> (<?= count($items) ?>)</summary>
<?php foreach ($items as $task): ?><form method="post" class="admin-form">
<input type="hidden" name="csrf" value="<?= h($token) ?>"><input type="hidden" name="action" value="status"><input type="hidden" name="task" value="<?= h($task['id']) ?>">
<label for="status-<?= h($task['id']) ?>"><?= h($task['title']) ?> · <?= h($task['location']) ?> · <?= h($task['id']) ?></label>
<select id="status-<?= h($task['id']) ?>" name="status"><?php foreach (Workshop\STATUSES as $key=>$label): ?><option value="<?= h($key) ?>" <?= ($state['status'][$task['id']] ?? 'open') === $key ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select><button class="admin-button">Status speichern</button>
</form><?php endforeach; ?></details>
<?php endforeach; ?></div></section>
</div>
<?php adminShellEnd();
} catch (Throwable $problem) {
    error_log('CMS workshop administration failed: ' . get_class($problem));
    http_response_code(503); exit('Der Werkstatteingang ist vorübergehend nicht verfügbar.');
}
