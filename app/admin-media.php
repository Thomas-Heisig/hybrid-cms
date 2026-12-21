<?php
declare(strict_types=1);

namespace HybridCms\AdminMedia;

use InvalidArgumentException;
use StarterStorage;
use StorageValidationException;

const ACTIONS = ['upload-media','save-media','publish-media','withdraw-media','delete-media','bulk-update-media'];

function isAction(mixed $action): bool
{
    return in_array($action, ACTIONS, true);
}

function handleAction(StarterStorage $store, string $action, array $post, array $files): array
{
    $result = ['error'=>''];
    try {
        if ($action === 'save-media' && ($post['publish'] ?? null) === '1') {
            $action = 'save-publish-media';
        }
        if ($action === 'upload-media') {
            $upload = $files['media_file'] ?? [];
            if (!is_array($upload)) { throw new InvalidArgumentException('Bitte eine Datei auswählen.'); }
            \HybridCms\Media\upload($store, $upload, $post);
        } elseif ($action === 'bulk-update-media') {
            \HybridCms\Media\bulkUpdate($store, $post);
        } elseif (in_array($action, ['save-media','publish-media','save-publish-media','withdraw-media','delete-media'], true)) {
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

function rightsNeedReview(array $item): bool
{
    return trim($item['creator']) === '' || trim($item['license']) === '' ||
        \HybridCms\Media\unresolvedArchiveRights($item['creator'], $item['license']);
}

function renderCategoryOptions(string $selected): void
{
    foreach (\HybridCms\Media\MEDIA_CATEGORIES as $value => $label) {
        echo '<option value="' . \h($value) . '"' . ($selected === $value ? ' selected' : '')
            . '>' . \h($label) . '</option>';
    }
}

function matchesMediaFilter(array $item, string $type, string $status, string $category, string $rights, string $search): bool
{
    $itemType = $item['mimeType'] === 'application/pdf' ? 'pdf' : 'image';
    if (($type !== '' && $type !== $itemType) || ($status !== '' && $status !== $item['status']) ||
        ($category !== '' && $category !== ($item['category'] ?? 'uncategorized'))) {
        return false;
    }
    $rightsStatus = rightsNeedReview($item) ? 'unknown' : 'known';
    if ($rights !== '' && $rights !== $rightsStatus) {
        return false;
    }
    $searchable = implode(' ', [$item['originalName'], $item['title'] ?? '', $item['description'] ?? '',
        $item['altText'], $item['creator'], $item['license']]);
    return $search === '' || mb_stripos($searchable, $search) !== false;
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
    $categoryFilter = is_string($query['media_category'] ?? null) ? $query['media_category'] : '';
    $rightsFilter = is_string($query['media_rights'] ?? null) ? $query['media_rights'] : '';
    $search = is_string($query['media_search'] ?? null) ? trim(mb_substr($query['media_search'], 0, 120)) : '';
    $filtered = array_values(array_filter($all, static fn(array $item): bool =>
        matchesMediaFilter($item, $typeFilter, $statusFilter, $categoryFilter, $rightsFilter, $search)));
    $sort = is_string($query['media_sort'] ?? null) ? $query['media_sort'] : 'updated';
    $sortLabels = ['updated'=>'Zuletzt geändert', 'newest'=>'Neueste zuerst', 'oldest'=>'Älteste zuerst', 'title'=>'Titel A–Z'];
    $sort = isset($sortLabels[$sort]) ? $sort : 'updated';
    $view = ($query['media_view'] ?? null) === 'list' ? 'list' : 'grid';
    usort($filtered, static function (array $a, array $b) use ($sort): int {
        $difference = match ($sort) {
            'title' => strcmp(
                mb_strtolower(($a['title'] ?? '') ?: $a['originalName'], 'UTF-8'),
                mb_strtolower(($b['title'] ?? '') ?: $b['originalName'], 'UTF-8'),
            ),
            'oldest' => strcmp($a['createdAt'], $b['createdAt']),
            'newest' => strcmp($b['createdAt'], $a['createdAt']),
            default => strcmp($b['updatedAt'], $a['updatedAt']),
        };
        return $difference ?: ($a['id'] <=> $b['id']);
    });
    $counts = ['Gesamt' => count($all), 'Veröffentlicht' => 0, 'Entwürfe' => 0, 'Rechte prüfen' => 0];
    foreach ($all as $item) {
        $counts[$item['status'] === 'published' ? 'Veröffentlicht' : 'Entwürfe']++;
        $counts['Rechte prüfen'] += (int)rightsNeedReview($item);
    }
    ?>
<dl class="admin-media-summary" aria-label="Medienübersicht">
<?php foreach ($counts as $label => $count): ?>
<div><dt><?= \h($label) ?></dt><dd><?= $count ?></dd></div>
<?php endforeach; ?>
</dl>
<details class="admin-details admin-media-disclosure"<?= ($result['error'] ?? null) !== null ? ' open' : '' ?>>
<summary>Medium hochladen</summary>
<div class="admin-card-body">
<p class="admin-field-help">JPEG, PNG, GIF, WebP und PDF bis 8 MiB. Bilder benötigen Alt-Text, Urheber und Nutzungsrecht. Originale und Varianten liegen außerhalb des öffentlichen Dokumentenstamms. Bibliothekslimit: <?= intdiv(\HybridCms\Media\libraryLimit(), 1024 * 1024) ?> MiB einschließlich Varianten.</p>
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php \starter_action('upload-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<label class="admin-field"><span>Datei</span><input type="file" name="media_file" accept="image/jpeg,image/png,image/gif,image/webp,application/pdf" required></label>
<div class="admin-form-grid">
<label class="admin-field"><span>Titel</span><input name="title" maxlength="180"></label>
<label class="admin-field"><span>Kategorie</span><select name="category"><?php renderCategoryOptions('uncategorized'); ?></select></label>
<label class="admin-field admin-field--full"><span>Beschreibung</span><textarea name="description" maxlength="1000"></textarea></label>
<label class="admin-field"><span>Alt-Text (Bilder)</span><input name="alt_text" maxlength="500"></label>
<label class="admin-field"><span>Urheber (Bilder)</span><input name="creator" maxlength="180"></label>
<label class="admin-field admin-field--full"><span>Nutzungsrecht (Bilder)</span><input name="license" maxlength="240"></label>
</div>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Als Entwurf hochladen</button></div>
</form>
</div>
</details>
<section class="admin-card">
<header class="admin-card-header"><h2>Medien (<?= count($filtered) ?> von <?= count($all) ?>)</h2></header>
<div class="admin-card-body">
<form method="get" class="admin-form" action="admin.php">
<input type="hidden" name="bereich" value="medien">
<div class="admin-form-grid">
<label class="admin-field"><span>Typ</span><select name="media_type"><option value="">Alle</option><option value="image"<?= $typeFilter === 'image' ? ' selected' : '' ?>>Bilder</option><option value="pdf"<?= $typeFilter === 'pdf' ? ' selected' : '' ?>>PDFs</option></select></label>
<label class="admin-field"><span>Status</span><select name="media_status"><option value="">Alle</option><option value="draft"<?= $statusFilter === 'draft' ? ' selected' : '' ?>>Entwurf</option><option value="published"<?= $statusFilter === 'published' ? ' selected' : '' ?>>Veröffentlicht</option></select></label>
<label class="admin-field"><span>Kategorie</span><select name="media_category"><option value="">Alle</option><?php renderCategoryOptions($categoryFilter); ?></select></label>
<label class="admin-field"><span>Rechte</span><select name="media_rights"><option value="">Alle</option><option value="unknown"<?= $rightsFilter === 'unknown' ? ' selected' : '' ?>>Unbekannt / prüfen</option><option value="known"<?= $rightsFilter === 'known' ? ' selected' : '' ?>>Angaben vorhanden</option></select></label>
<label class="admin-field"><span>Medien durchsuchen</span><input type="search" name="media_search" value="<?= \h($search) ?>" maxlength="120"></label>
<label class="admin-field"><span>Sortierung</span><select name="media_sort">
<?php foreach ($sortLabels as $key => $label): ?>
<option value="<?= \h($key) ?>"<?= $key === $sort ? ' selected' : '' ?>><?= \h($label) ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field"><span>Darstellung</span><select name="media_view">
<option value="grid"<?= $view === 'grid' ? ' selected' : '' ?>>Raster</option>
<option value="list"<?= $view === 'list' ? ' selected' : '' ?>>Liste</option>
</select></label>
</div>
<div class="admin-form-actions"><button class="admin-button">Filtern</button></div>
</form>
<?php if ($filtered === []): ?>
<?php \adminEmptyState($all === [] ? 'Noch keine Medien' : 'Keine Treffer', $all === [] ? 'Lade ein Bild oder PDF hoch, um es hier zu verwalten.' : 'Passe die Filter an.'); ?>
<?php else: ?>
<form method="post" class="admin-form" id="media-bulk">
<?php \starter_action('bulk-update-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<p class="admin-field-help">Bis zu <?= \HybridCms\Media\MAX_BULK_MEDIA ?> Medien gemeinsam bearbeiten. Leere Felder und die Sichtbarkeit bleiben unverändert.</p>
<div class="admin-form-grid">
<label class="admin-field"><span>Urheber</span><input name="creator" maxlength="180"></label>
<label class="admin-field"><span>Nutzungsrecht</span><input name="license" maxlength="240"></label>
<label class="admin-field"><span>Kategorie</span><select name="category"><option value="">Unverändert</option><?php renderCategoryOptions(''); ?></select></label>
</div>
<button class="admin-button" data-confirm="Metadaten der Auswahl ändern? Bereits veröffentlichte Urheber- und Rechteangaben können dadurch öffentlich aktualisiert werden.">Ausgewählte Medien aktualisieren</button>
</form>
<div class="admin-media-grid" data-view="<?= \h($view) ?>">
<?php foreach ($filtered as $item):
    $displayTitle = ($item['title'] ?? '') !== '' ? $item['title'] : $item['originalName'];
    $category = $item['category'] ?? 'uncategorized';
?>
<article class="admin-media-card">
<label class="admin-field"><span><input form="media-bulk" type="checkbox" name="media_ids[]" value="<?= (int)$item['id'] ?>"> Auswählen: <?= \h($displayTitle) ?></span></label>
<?php if (str_starts_with($item['mimeType'], 'image/')): ?>
<img src="media.php?id=<?= (int)$item['id'] ?>&amp;variant=thumbnail&amp;preview=1" alt="<?= \h($item['altText']) ?>" loading="lazy">
<?php else: ?>
<div class="admin-media-pdf" aria-hidden="true">PDF</div>
<?php endif; ?>
<div class="admin-media-copy">
<h3><?= \h($displayTitle) ?></h3>
<p class="admin-field-help"><?= \h(\HybridCms\Media\MEDIA_CATEGORIES[$category]) ?><?= $displayTitle !== $item['originalName'] ? ' · ' . \h($item['originalName']) : '' ?></p>
<?php if (rightsNeedReview($item)): ?><p class="admin-field-help">Rechte: Angaben prüfen</p><?php endif; ?>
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
<label class="admin-field"><span>Titel</span><input name="title" value="<?= \h($item['title'] ?? '') ?>" maxlength="180"></label>
<label class="admin-field"><span>Kategorie</span><select name="category"><?php renderCategoryOptions($category); ?></select></label>
<label class="admin-field"><span>Beschreibung</span><textarea name="description" maxlength="1000"><?= \h($item['description'] ?? '') ?></textarea></label>
<label class="admin-field"><span>Alt-Text</span><input name="alt_text" value="<?= \h($item['altText']) ?>" maxlength="500"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Urheber</span><input name="creator" value="<?= \h($item['creator']) ?>" maxlength="180"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Nutzungsrecht</span><input name="license" value="<?= \h($item['license']) ?>" maxlength="240"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<button class="admin-button">Metadaten speichern</button>
<?php if ($item['status'] === 'draft'): ?>
<button class="admin-button admin-button--primary" name="publish" value="1" data-confirm="Dieses Medium einschließlich der erforderlichen Angaben veröffentlichen?">Speichern und veröffentlichen</button>
<?php endif; ?>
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
<?php if ($item['status'] === 'published'): ?>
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
