<?php
declare(strict_types=1);

namespace HybridCms\AdminMedia;

use InvalidArgumentException;
use StarterStorage;
use StorageValidationException;

const ACTIONS = ['upload-media','create-youtube-media','attach-youtube-original','save-media','publish-media','withdraw-media','delete-media','bulk-update-media'];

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
        } elseif ($action === 'create-youtube-media') {
            \HybridCms\Media\createYoutubeVideo($store, $post);
        } elseif ($action === 'attach-youtube-original') {
            $upload = $files['media_file'] ?? [];
            if (!is_array($upload)) { throw new InvalidArgumentException('Bitte eine Videodatei auswählen.'); }
            \HybridCms\Media\attachYoutubeOriginal($store, $post, $upload);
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

const MEDIA_TYPE_OPTIONS = [
    'image'=>'Bilder', 'pdf'=>'PDFs', 'audio'=>'Audio', 'video'=>'Video', 'document'=>'Dokumente',
];

function mediaFilterType(string $mime): string
{
    return match (true) {
        str_starts_with($mime, 'image/') => 'image',
        $mime === 'application/pdf' => 'pdf',
        str_starts_with($mime, 'audio/') => 'audio',
        str_starts_with($mime, 'video/') => 'video',
        default => 'document',
    };
}

function matchesMediaFilter(array $item, string $type, string $status, string $category, string $rights, string $search): bool
{
    $itemType = mediaFilterType($item['mimeType']);
    if (($type !== '' && $type !== $itemType) || ($status !== '' && $status !== $item['status']) ||
        ($category !== '' && $category !== ($item['category'] ?? 'uncategorized'))) {
        return false;
    }
    $rightsStatus = rightsNeedReview($item) ? 'unknown' : 'known';
    if ($rights !== '' && $rights !== $rightsStatus) {
        return false;
    }
    $searchable = implode(' ', [$item['originalName'], $item['title'] ?? '', $item['description'] ?? '',
        $item['altText'], $item['creator'], $item['license'], $item['target_url'] ?? '']);
    return $search === '' || mb_stripos($searchable, $search) !== false;
}

function historicalMediaOptions(array $state, string $field): array
{
    $values = [];
    foreach ($state['items'] as $entry) {
        $value = $entry[$field] ?? '';
        if ($value !== '' && !\HybridCms\Media\unresolvedArchiveRights($value, $value)) {
            $values[$value] = true;
        }
    }
    foreach ($state['versions'] as $entry) {
        $value = $entry['snapshot'][$field] ?? '';
        if ($value !== '' && !\HybridCms\Media\unresolvedArchiveRights($value, $value)) {
            $values[$value] = true;
        }
    }
    $options = array_map('strval', array_keys($values));
    natcasesort($options);
    return $options;
}

function renderMediaInspector(int $id, string $alt): void
{
    $metadataUrl = 'admin-media-metadata.php?id=' . $id;
    $original = \HybridCms\Media\url($id) . '&preview=1';
    $thumbnail = \HybridCms\Media\url($id, 'thumbnail') . '&preview=1';
    ?>
<section aria-label="Technische Bilddaten" data-media-inspector="<?= \h($metadataUrl) ?>">
<a href="<?= \h($original) ?>" target="_blank" rel="noopener" data-media-zoom aria-label="Bildvorschau vergrößern">
<img src="<?= \h($thumbnail) ?>" class="admin-media-modal-image" alt="<?= \h($alt) ?>" width="160" height="120" loading="lazy">
</a>
<h4>Technische Bilddaten</h4>
<button type="button" class="admin-button" data-media-inspect-load hidden>Bilddaten lesen</button>
<noscript><a href="<?= \h($metadataUrl) ?>" target="_blank" rel="noopener">Private Bilddaten öffnen</a></noscript>
<p data-media-inspect-status role="status"></p>
<dl data-media-inspect-list></dl>
<button type="button" class="admin-button" data-media-inspect-apply hidden>Aufnahmedaten übernehmen</button>
</section>
<?php
}

function editor(StarterStorage $store, array $query, array $result): void
{
    \adminPageHeader('Medienbibliothek', 'Medien verwalten; unveröffentlichte Bibliotheksdateien bleiben privat.');
    $state = $store->mediaState();
    if (function_exists('hybridCmsSiteRenderMediaTools')) {
        \hybridCmsSiteRenderMediaTools($store, $query);
    }
    if ($state === null) {
        echo '<div class="admin-alert admin-alert--info" role="status"><span>Die Medienbibliothek ist noch nicht eingerichtet. Bitte zuerst <code>php bin/migrate-cms09.php</code> ausführen.</span></div>';
        return;
    }
    $all = \HybridCms\Media\items($store);
    $historyById = [];
    foreach ($state['versions'] as $entry) {
        $historyById[$entry['media_id']][] = $entry;
    }
    foreach ($historyById as &$history) {
        usort($history, static fn(array $a, array $b): int => $b['version_number'] <=> $a['version_number']);
    }
    unset($history);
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
    $viewQuery = array_filter([
        'bereich'=>'medien', 'media_type'=>$typeFilter, 'media_status'=>$statusFilter,
        'media_category'=>$categoryFilter, 'media_rights'=>$rightsFilter,
        'media_search'=>$search, 'media_sort'=>$sort,
    ], static fn(string $value): bool => $value !== '');
    $counts = ['Gesamt' => count($all), 'Veröffentlicht' => 0, 'Entwürfe' => 0, 'Rechte prüfen' => 0];
    foreach ($all as $item) {
        $counts[$item['status'] === 'published' ? 'Veröffentlicht' : 'Entwürfe']++;
        $counts['Rechte prüfen'] += (int)rightsNeedReview($item);
    }
    ?>
<?php foreach (['creator'=>'media-creators','license'=>'media-licenses'] as $field => $listId): ?>
<datalist id="<?= $listId ?>">
<?php foreach (historicalMediaOptions($state, $field) as $value): ?>
<option value="<?= \h($value) ?>"><?= \h($value) ?></option>
<?php endforeach; ?>
</datalist>
<?php endforeach; ?>
<dl class="admin-media-summary" aria-label="Medienübersicht">
<?php foreach ($counts as $label => $count): ?>
<div><dt><?= \h($label) ?></dt><dd><?= $count ?></dd></div>
<?php endforeach; ?>
</dl>
<details class="admin-details admin-media-disclosure"<?= ($result['error'] ?? null) !== null ? ' open' : '' ?>>
<summary>Medium hochladen</summary>
<div class="admin-card-body">
<p class="admin-field-help">JPEG, PNG, GIF, WebP, PDF, MP3, WAV, OGG, MP4, WebM, DOCX, XLSX, PPTX, TXT und CSV. Bilder maximal 8 MiB, andere Dateien maximal <?= intdiv(\HybridCms\Media\uploadLimit(), 1024 * 1024) ?> MiB. Größere Archivdokumente benötigen ausreichend PHP-Arbeitsspeicher. Bilder benötigen Alt-Text, Urheber und Nutzungsrecht. Originale und Varianten liegen außerhalb des öffentlichen Dokumentenstamms. Bibliothekslimit: <?= intdiv(\HybridCms\Media\libraryLimit(), 1024 * 1024) ?> MiB einschließlich Varianten.</p>
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php \starter_action('upload-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<label class="admin-field"><span>Datei</span><input type="file" name="media_file" accept=".jpeg,<?= \h(implode(',', array_map(static fn(string $extension): string => '.' . $extension, array_filter(\HybridCms\Media\MEDIA_FILE_TYPES, static fn(string $extension): bool => $extension !== 'youtube')))) ?>" required></label>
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
<details class="admin-details admin-media-disclosure">
<summary>YouTube-Video einbetten</summary>
<div class="admin-card-body">
<p class="admin-field-help">Speichert den YouTube-Link als privaten Medienentwurf. Die Einbettung verwendet youtube-nocookie.com; es wird kein Video heruntergeladen. Eine lokale MP4- oder WebM-Originaldatei kann später beim Medieneintrag ergänzt werden.</p>
<form method="post" class="admin-form">
<?php \starter_action('create-youtube-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<label class="admin-field"><span>YouTube-Adresse</span><input type="url" name="video_url" maxlength="2048" required placeholder="https://www.youtube.com/watch?v=…"></label>
<label class="admin-field"><span>Titel</span><input name="title" maxlength="180" required></label>
<label class="admin-field"><span>Beschreibung</span><textarea name="description" maxlength="1000"></textarea></label>
<label class="admin-field"><span>Kategorie</span><select name="category"><?php renderCategoryOptions('uncategorized'); ?></select></label>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Als Entwurf speichern</button></div>
</form>
</div>
</details>
<section class="admin-card" data-core-media-library>
<header class="admin-card-header">
<h2>Medien (<?= count($filtered) ?> von <?= count($all) ?>)</h2>
<div class="admin-media-view-switch" role="group" aria-label="Mediendarstellung">
<?php foreach (['grid'=>'Raster', 'list'=>'Liste'] as $mode => $label): ?>
<a href="<?= \h('admin.php?' . http_build_query($viewQuery + ['media_view'=>$mode], '', '&', PHP_QUERY_RFC3986)) ?>" class="admin-button admin-media-view-button" data-media-view="<?= $mode ?>"<?= $view === $mode ? ' aria-current="true"' : '' ?>><?= $label ?></a>
<?php endforeach; ?>
</div>
</header>
<div class="admin-card-body">
<form method="get" class="admin-form" action="admin.php" data-core-media-filters>
<input type="hidden" name="bereich" value="medien">
<div class="admin-form-grid">
<label class="admin-field"><span>Typ</span><select name="media_type"><option value="">Alle</option>
<?php foreach (MEDIA_TYPE_OPTIONS as $value => $label): ?>
<option value="<?= \h($value) ?>"<?= $typeFilter === $value ? ' selected' : '' ?>><?= \h($label) ?></option>
<?php endforeach; ?>
</select></label>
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
<?php \adminEmptyState($all === [] ? 'Noch keine Medien' : 'Keine Treffer', $all === [] ? 'Lade ein Medium hoch, um es hier zu verwalten.' : 'Passe die Filter an.'); ?>
<?php else: ?>
<details class="admin-details admin-media-bulk">
<summary>Mehrfachbearbeitung</summary>
<form method="post" class="admin-form admin-details-body" id="media-bulk" data-media-cap="<?= \HybridCms\Media\MAX_BULK_MEDIA ?>">
<?php \starter_action('bulk-update-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<p class="admin-field-help">Bis zu <?= \HybridCms\Media\MAX_BULK_MEDIA ?> Medien gemeinsam bearbeiten. Leere Felder und die Sichtbarkeit bleiben unverändert.</p>
<div class="admin-media-selection" data-core-media-selection hidden>
<label><input type="checkbox" data-select-visible-media> Sichtbare Medien auswählen</label>
<p role="status" data-media-selection-count></p>
</div>
<div class="admin-form-grid">
<label class="admin-field"><span>Urheber</span><input name="creator" maxlength="180"></label>
<label class="admin-field"><span>Nutzungsrecht</span><input name="license" maxlength="240"></label>
<label class="admin-field"><span>Kategorie</span><select name="category"><option value="">Unverändert</option><?php renderCategoryOptions(''); ?></select></label>
</div>
<button class="admin-button" data-confirm="Metadaten der Auswahl ändern? Bereits veröffentlichte Urheber- und Rechteangaben können dadurch öffentlich aktualisiert werden.">Ausgewählte Medien aktualisieren</button>
</form>
</details>
<div class="admin-media-grid" data-media-grid data-view="<?= \h($view) ?>">
<?php foreach ($filtered as $item):
    $displayTitle = ($item['title'] ?? '') !== '' ? $item['title'] : $item['originalName'];
    $category = $item['category'] ?? 'uncategorized';
    $history = $historyById[$item['id']] ?? [];
?>
<article class="admin-media-card" data-media-search="<?= \h(mb_strtolower(implode(' ', [
    $displayTitle, $item['originalName'], $item['description'] ?? '', $item['target_url'] ?? '', $item['altText'],
    $item['creator'], $item['license'],
]), 'UTF-8')) ?>">
<label class="admin-field"><span><input form="media-bulk" type="checkbox" name="media_ids[]" value="<?= (int)$item['id'] ?>"> Auswählen: <?= \h($displayTitle) ?></span></label>
<?php if (str_starts_with($item['mimeType'], 'image/')): ?>
<img src="media.php?id=<?= (int)$item['id'] ?>&amp;variant=thumbnail&amp;preview=1" alt="<?= \h($item['altText']) ?>" loading="lazy">
<?php else: ?>
<div class="admin-media-pdf" aria-hidden="true"><?= \h(strtoupper(pathinfo($item['filename'], PATHINFO_EXTENSION))) ?></div>
<?php endif; ?>
<div class="admin-media-copy">
<h3><?= \h($displayTitle) ?></h3>
<?php if (function_exists('hybridCmsSiteRenderMediaCardNotes')) {
    \hybridCmsSiteRenderMediaCardNotes($store, $item);
} ?>
<p class="admin-field-help"><?= \h(\HybridCms\Media\MEDIA_CATEGORIES[$category]) ?><?= $displayTitle !== $item['originalName'] ? ' · ' . \h($item['originalName']) : '' ?></p>
<?php if (rightsNeedReview($item)): ?><p class="admin-field-help">Rechte: Angaben prüfen</p><?php endif; ?>
<p><?= \h($item['mimeType']) ?> · <?= number_format($item['size'] / 1024, 1, ',', '.') ?> KiB · <?= \adminStatusBadge($item['status']) ?></p>
<p class="admin-field-help" data-core-media-reference data-copy-reference="media:<?= (int)$item['id'] ?>">Referenz: <code>media:<?= (int)$item['id'] ?></code>
<button type="button" class="admin-button admin-button--small" data-core-media-copy hidden>Referenz kopieren</button>
<span role="status"></span></p>
<?php if ($item['variants'] !== []): ?>
<p class="admin-field-help">Vorschau: <?php foreach ($item['variants'] as $variant): ?><a href="media.php?id=<?= (int)$item['id'] ?>&amp;variant=<?= \h($variant['name']) ?>&amp;preview=1" target="_blank" rel="noopener"><?= \h($variant['name']) ?> <?= (int)$variant['width'] ?>×<?= (int)$variant['height'] ?></a><?= $variant === end($item['variants']) ? '' : ' · ' ?><?php endforeach; ?></p>
<?php endif; ?>
<div class="admin-table-actions">
<form method="post" class="admin-form" data-confirm="<?= $item['status'] === 'published' ? 'Das Medium sofort öffentlich unzugänglich machen?' : 'Dieses Medium veröffentlichen?' ?>">
<?php \starter_action($item['status'] === 'published' ? 'withdraw-media' : 'publish-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>"><input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<button class="admin-button"><?= $item['status'] === 'published' ? 'Zurückziehen' : 'Veröffentlichen' ?></button>
</form>
</div>
<details class="admin-details">
<summary>Informationen und Metadaten</summary>
<div class="admin-details-body">
<?php if (str_starts_with($item['mimeType'], 'image/')) {
    renderMediaInspector((int)$item['id'], $item['altText']);
} elseif (($embedUrl = \HybridCms\Media\youtubeEmbedUrl($item)) !== null) { ?>
<p class="admin-field-help">Externer Player: Beim Laden wird eine Verbindung zu YouTube hergestellt.</p>
<iframe class="admin-media-video-embed" src="<?= \h($embedUrl) ?>" title="<?= \h($displayTitle) ?>" loading="lazy" referrerpolicy="no-referrer" allow="encrypted-media; picture-in-picture" allowfullscreen></iframe>
<?php } ?>
<?php if ($item['mimeType'] === 'video/youtube' && $item['status'] === 'draft'): ?>
<form method="post" class="admin-form" enctype="multipart/form-data">
<?php \starter_action('attach-youtube-original'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>">
<input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<label class="admin-field"><span>Optionale Originaldatei (MP4/WebM)</span><input type="file" name="media_file" accept=".mp4,.webm" required></label>
<button class="admin-button">Originaldatei dazuladen</button>
</form>
<?php endif; ?>
<form method="post" class="admin-form">
<?php \starter_action('save-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>">
<input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>">
<input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<label class="admin-field"><span>Titel</span><input name="title" value="<?= \h($item['title'] ?? '') ?>" maxlength="180"></label>
<label class="admin-field"><span>Kategorie</span><select name="category"><?php renderCategoryOptions($category); ?></select></label>
<label class="admin-field"><span>Beschreibung</span><textarea name="description" maxlength="1000"><?= \h($item['description'] ?? '') ?></textarea></label>
<label class="admin-field"><span>Alt-Text</span><input name="alt_text" value="<?= \h($item['altText']) ?>" maxlength="500"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Urheber</span><input name="creator" list="media-creators" value="<?= \h($item['creator']) ?>" maxlength="180"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Nutzungsrecht</span><input name="license" list="media-licenses" value="<?= \h($item['license']) ?>" maxlength="240"<?= str_starts_with($item['mimeType'], 'image/') ? ' required' : '' ?>></label>
<label class="admin-field"><span>Aufnahmeort</span><input name="location" value="<?= \h($item['location'] ?? '') ?>" maxlength="180"></label>
<label class="admin-field"><span>Breitengrad</span><input name="latitude" inputmode="decimal" value="<?= \h($item['latitude'] ?? '') ?>" maxlength="16"></label>
<label class="admin-field"><span>Längengrad</span><input name="longitude" inputmode="decimal" value="<?= \h($item['longitude'] ?? '') ?>" maxlength="16"></label>
<label class="admin-field"><span>Aufnahmedatum</span><input name="captured_at" value="<?= \h($item['captured_at'] ?? '') ?>" maxlength="40"></label>
<label class="admin-field"><span>Herkunftswebseite</span><input type="url" name="source_url" value="<?= \h($item['source_url'] ?? '') ?>" maxlength="2048"></label>
<label class="admin-field"><span>Zieladresse</span><input type="url" name="target_url" value="<?= \h($item['target_url'] ?? '') ?>" maxlength="2048"></label>
<p class="admin-field-help">Aufnahmeort und Adressen bleiben privat. Bilddaten werden nur auf Wunsch übernommen und erst beim Speichern hinterlegt.</p>
<button class="admin-button">Metadaten speichern</button>
<?php if ($item['status'] === 'draft'): ?>
<button class="admin-button admin-button--primary" name="publish" value="1" data-confirm="Dieses Medium einschließlich der erforderlichen Angaben veröffentlichen?">Speichern und veröffentlichen</button>
<?php endif; ?>
</form>
<details class="admin-details">
<summary>Fassungsverlauf (<?= count($history) ?>)</summary>
<ol class="admin-version-list">
<?php foreach ($history as $version): ?>
<li><strong>Fassung <?= (int)$version['version_number'] ?></strong> · <?= \h($version['created_at']) ?><br><?= \h($version['change_summary']) ?></li>
<?php endforeach; ?>
</ol>
</details>
<form method="post" class="admin-form" data-confirm="Medium und Dateien endgültig löschen? Die Versionsmetadaten bleiben nachvollziehbar.">
<?php \starter_action('delete-media'); ?>
<input type="hidden" name="revision" value="<?= (int)$state['revision'] ?>"><input type="hidden" name="media_id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="media_version" value="<?= (int)$item['version'] ?>">
<button class="admin-button admin-button--danger">Löschen</button>
</form>
</div>
</details>
</div>
</article>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div>
</section>
<?php
}
