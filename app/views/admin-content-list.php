<?php
$contentRows = $store->editorContents();
$contentTypes = ['page' => 'Seiten', 'post' => 'Beiträge', 'project' => 'Projekte'];
$contentStates = ['draft' => 'Entwurf', 'published' => 'Veröffentlicht', 'withdrawn' => 'Zurückgezogen'];
$listQuery = is_string($_GET['liste_q'] ?? null) ? trim($_GET['liste_q']) : '';
if (strlen($listQuery) > 400 || preg_match('//u', $listQuery) !== 1) {
    $listQuery = '';
}
$listType = is_string($_GET['liste_typ'] ?? null) ? $_GET['liste_typ'] : '';
$listState = is_string($_GET['liste_status'] ?? null) ? $_GET['liste_status'] : '';
$listType = isset($contentTypes[$listType]) ? $listType : '';
$listState = isset($contentStates[$listState]) ? $listState : '';
$contentIsOnline = static fn(array $row): bool => (int) ($row['published_version_id'] ?? 0) > 0;
$listPattern = $listQuery === '' ? null : '/' . preg_quote($listQuery, '/') . '/iu';
$listMatches = array_values(array_filter($contentRows, static function (array $row) use ($listType, $listState, $listPattern, $contentIsOnline): bool {
    return ($listType === '' || $row['type'] === $listType)
        && match ($listState) {
            '' => true,
            'published' => $contentIsOnline($row),
            default => $row['status'] === $listState,
        }
        && ($listPattern === null || preg_match($listPattern, (string) $row['title']) === 1);
}));
$listSize = 25;
$listPages = max(1, (int) ceil(count($listMatches) / $listSize));
$listPage = filter_var($_GET['liste_seite'] ?? null, FILTER_VALIDATE_INT);
$listPage = min($listPages, max(1, (int) $listPage));
$listUrl = static function (int $page) use ($listQuery, $listType, $listState): string {
    return 'admin.php?' . http_build_query([
        'bereich' => 'inhalte', 'liste_q' => $listQuery,
        'liste_typ' => $listType, 'liste_status' => $listState, 'liste_seite' => $page,
    ], '', '&', PHP_QUERY_RFC3986) . '#content-list-title';
};
?>
<section class="admin-card admin-mt-1" aria-labelledby="content-list-title">
<header class="admin-card-header"><h2 id="content-list-title">Alle Inhalte</h2><span class="admin-badge admin-badge--neutral"><?= count($listMatches) ?> / <?= count($contentRows) ?></span></header>
<div class="admin-card-body">
<form class="admin-form" method="get" action="admin.php#content-list-title" aria-label="Inhalte filtern">
<input type="hidden" name="bereich" value="inhalte">
<div class="admin-form-grid">
<label class="admin-field admin-field--full"><span>Im Titel suchen</span><input type="search" name="liste_q" maxlength="100" value="<?= h($listQuery) ?>"></label>
<label class="admin-field"><span>Inhaltstyp filtern</span><select name="liste_typ">
<option value="">Alle Typen</option>
<?php foreach ($contentTypes as $key => $label): ?>
<option value="<?= h($key) ?>"<?= $listType === $key ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
<label class="admin-field"><span>Status filtern</span><select name="liste_status">
<option value="">Alle Status</option>
<?php foreach ($contentStates as $key => $label): ?>
<option value="<?= h($key) ?>"<?= $listState === $key ? ' selected' : '' ?>><?= h($key === 'published' ? 'Online (auch mit Entwurf)' : $label) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<div class="admin-form-actions">
<button type="submit" class="admin-button admin-button--primary">Inhalte finden</button>
<a class="admin-button" href="admin.php?bereich=inhalte#content-list-title">Filter zurücksetzen</a>
</div>
</form>
<?php if ($listMatches === []): ?>
<p><?= $contentRows === [] ? 'Noch keine Inhalte. Lege oben den ersten Entwurf an.' : 'Keine Treffer. Passe die Suche oder die Filter an.' ?></p>
<?php else: ?>
<ul class="admin-content-list">
<?php foreach (array_slice($listMatches, ($listPage - 1) * $listSize, $listSize) as $row): ?>
<li class="admin-content-row">
<a href="admin.php?bearbeiten=<?= (int) $row['id'] ?>"><span class="admin-content-title"><?= h($row['title'] !== '' ? $row['title'] : 'Ohne Titel') ?></span></a> <span class="admin-field-help"><?= h($contentTypes[$row['type']] ?? 'Inhalt') ?></span> (<?= h($row['status'] === 'draft' && $contentIsOnline($row) ? 'Online und Arbeitsentwurf' : ($contentStates[$row['status']] ?? (string) $row['status'])) ?>)</li>
<?php endforeach; ?>
</ul>
<?php if ($listPages > 1): ?>
<nav class="admin-form-actions" aria-label="Seiten der Trefferliste">
<?php if ($listPage > 1): ?><a class="admin-button" href="<?= h($listUrl($listPage - 1)) ?>">Vorherige Treffer</a><?php endif; ?>
<span>Seite <?= $listPage ?> von <?= $listPages ?></span>
<?php if ($listPage < $listPages): ?><a class="admin-button" href="<?= h($listUrl($listPage + 1)) ?>">Weitere Treffer</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
</div>
</section>
