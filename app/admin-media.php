<?php
declare(strict_types=1);

namespace HybridCms\AdminMedia;

use InvalidArgumentException;
use StarterStorage;
use StorageValidationException;

const ACTIONS = ['upload-media','save-media','publish-media','withdraw-media','delete-media'];

function isAction(mixed $action): bool
{
    return in_array($action, ACTIONS, true);
}

function handleAction(StarterStorage $store, string $action, array $post, array $files): array
{
    $result = ['error'=>''];
    try {
        if ($action === 'upload-media') {
            $upload = $files['media_file'] ?? [];
            if (!is_array($upload)) { throw new InvalidArgumentException('Bitte eine Datei auswählen.'); }
            \HybridCms\Media\upload($store, $upload, $post);
        } elseif (in_array($action, ['save-media','publish-media','withdraw-media','delete-media'], true)) {
            \HybridCms\Media\update($store, $post, $action);
        } else {
            throw new InvalidArgumentException('Diese Medienaktion ist nicht verfügbar.');
        }
        \redirect('admin.php?bereich=medien');
    } catch (InvalidArgumentException $problem) {
        $conflict = $problem->getMessage() === \STORAGE_RECORD_REVISION_CONFLICT;
        http_response_code($conflict ? 409 : 422);
        $result['error'] = $conflict
            ? 'Die Medienbibliothek wurde inzwischen geändert. Bitte neu laden.'
            : $problem->getMessage();
    }
    return $result;
}

function editor(StarterStorage $store, array $query, array $result): void
{
    \adminPageHeader('Medienbibliothek', 'Bilder und PDFs verwalten; unveröffentlichte Dateien bleiben privat.');
    $state = $store->mediaState();
    if ($state === null) {
        echo '<div class="admin-alert admin-alert--info" role="status"><span>Die Medienbibliothek ist noch nicht eingerichtet. Bitte zuerst <code>php bin/migrate-cms09.php</code> ausführen.</span></div>';
        return;
    }
    $all = \HybridCms\Media\items($store);
    $typeFilter = is_string($query['media_type'] ?? null) ? $query['media_type'] : '';
    $statusFilter = is_string($query['media_status'] ?? null) ? $query['media_status'] : '';
    $search = is_string($query['media_search'] ?? null) ? trim(substr($query['media_search'], 0, 120)) : '';
    $filtered = array_values(array_filter($all, static function(array $item) use ($typeFilter, $statusFilter, $search): bool {
        $isImage = str_starts_with($item['mimeType'], 'image/');
        return ($typeFilter === '' || ($typeFilter === 'image' && $isImage) || ($typeFilter === 'pdf' && !$isImage)) &&
            ($statusFilter === '' || $item['status'] === $statusFilter) &&
            ($search === '' || mb_stripos($item['originalName'] . ' ' . $item['creator'] . ' ' . $item['license'], $search) !== false);
    }));
    ?>
<section class="admin-card">
<header class="admin-card-header"><h2>Medium hochladen</h2></header>
<div class="admin-card-body">
<p class="admin-field-help">JPEG, PNG, GIF, WebP und PDF bis 8 MiB. Bilder benötigen Alt-Text, Urheber und Nutzungsrecht. Originale und Varianten liegen außerhalb des öffentlichen Dokumentenstamms. Bibliothekslimit: <?= intdiv(\HybridCms\Media\libraryLimit(), 1024 * 1024) ?> MiB einschließlich Varianten.</p>
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php \starter_action('upload-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<label class="admin-field"><span>Datei</span><input type="file" name="media_file" accept="image/jpeg,image/png,image/gif,image/webp,application/pdf" required></label>
<div class="admin-form-grid">
<label class="admin-field"><span>Alt-Text (Bilder)</span><input name="alt_text" maxlength="500"></label>
<label class="admin-field"><span>Urheber (Bilder)</span><input name="creator" maxlength="180"></label>
<label class="admin-field admin-field--full"><span>Nutzungsrecht (Bilder)</span><input name="license" maxlength="240"></label>
</div>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Als Entwurf hochladen</button></div>
</form>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Medien (<?= count($filtered) ?> von <?= count($all) ?>)</h2></header>
<div class="admin-card-body">
<form method="get" class="admin-form" action="admin.php">
<input type="hidden" name="bereich" value="medien">
<div class="admin-form-grid">
<label class="admin-field"><span>Typ</span><select name="media_type"><option value="">Alle</option><option value="image"<?= $typeFilter === 'image' ? ' selected' : '' ?>>Bilder</option><option value="pdf"<?= $typeFilter === 'pdf' ? ' selected' : '' ?>>PDFs</option></select></label>
<label class="admin-field"><span>Status</span><select name="media_status"><option value="">Alle</option><option value="draft"<?= $statusFilter === 'draft' ? ' selected' : '' ?>>Entwurf</option><option value="published"<?= $statusFilter === 'published' ? ' selected' : '' ?>>Veröffentlicht</option></select></label>
<label class="admin-field"><span>Name oder Urheber suchen</span><input type="search" name="media_search" value="<?= \h($search) ?>" maxlength="120"></label>
</div>
<div class="admin-form-actions"><button class="admin-button">Filtern</button></div>
</form>
<?php if ($filtered === []): ?>
<?php \adminEmptyState($all === [] ? 'Noch keine Medien' : 'Keine Treffer', $all === [] ? 'Lade ein Bild oder PDF hoch, um es hier zu verwalten.' : 'Passe die Filter an.'); ?>
<?php else: ?>
<div class="admin-media-grid">
<?php foreach ($filtered as $item): ?>
<article class="admin-media-card">
<?php if (str_starts_with($item['mimeType'], 'image/')): ?>
<img src="media.php?id=<?= (int)$item['id'] ?>&amp;variant=thumbnail&amp;preview=1" alt="<?= \h($item['altText']) ?>" loading="lazy">
<?php else: ?>
<div class="admin-media-pdf" aria-hidden="true">PDF</div>
<?php endif; ?>
<div class="admin-media-copy">
<h3><?= \h($item['originalName']) ?></h3>
<p><?= \h($item['mimeType']) ?> · <?= number_format($item['size'] / 1024, 1, ',', '.') ?> KiB · <?= \adminStatusBadge($item['status']) ?></p>
<p class="admin-field-help">Referenz: <code>media:<?= (int)$item['id'] ?></code></p>
<?php if ($item['variants'] !== []): ?>
<p class="admin-field-help">Vorschau: <?php foreach ($item['variants'] as $variant): ?><a href="media.php?id=<?= (int)$item['id'] ?>&amp;variant=<?= \h($variant['name']) ?>&amp;preview=1" target="_blank" rel="noopener"><?= \h($variant['name']) ?> <?= (int)$variant['width'] ?>×<?= (int)$variant['height'] ?></a><?= $variant === end($item['variants']) ? '' : ' · ' ?><?php endforeach; ?></p>
<?php endif; ?>
<details class="admin-details">
<summary>Metadaten und Verlauf</summary>
<div class="admin-details-body">
<form method="post" class="admin-form">
<?php \starter_action('save-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>">
<input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<label class="admin-field"><span>Alt-Text</span><input name="alt_text" value="<?= \h($item['altText']) ?>" maxlength="500"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Urheber</span><input name="creator" value="<?= \h($item['creator']) ?>" maxlength="180"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Nutzungsrecht</span><input name="license" value="<?= \h($item['license']) ?>" maxlength="240"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<button class="admin-button">Metadaten speichern</button>
</form>
<h4>Fassungsverlauf</h4>
<ol class="admin-version-list">
<?php foreach (\HybridCms\Media\history($store, $item['id']) as $version): ?>
<li><strong>Fassung <?= (int)$version['version_number'] ?></strong> · <?= \h($version['created_at']) ?><br><?= \h($version['change_summary']) ?></li>
<?php endforeach; ?>
</ol>
</div>
</details>
<div class="admin-table-actions">
<?php if ($item['status'] === 'draft'): ?>
<form method="post" class="admin-form" data-confirm="Dieses Medium einschließlich Metadaten öffentlich bereitstellen?">
<?php \starter_action('publish-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>"><input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<button class="admin-button admin-button--primary">Veröffentlichen</button>
</form>
<?php else: ?>
<form method="post" class="admin-form" data-confirm="Das Medium sofort öffentlich unzugänglich machen?">
<?php \starter_action('withdraw-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>"><input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<button class="admin-button">Zurückziehen</button>
</form>
<?php endif; ?>
<form method="post" class="admin-form" data-confirm="Medium und Dateien endgültig löschen? Die Versionsmetadaten bleiben nachvollziehbar.">
<?php \starter_action('delete-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>"><input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<button class="admin-button admin-button--danger">Löschen</button>
</form>
</div>
</div>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div>
</section>
<?php
}
