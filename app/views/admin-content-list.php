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
$listBase = array_values(array_filter($contentRows, static function (array $row) use ($listType, $listPattern): bool {
    return ($listType === '' || $row['type'] === $listType)
        && ($listPattern === null || preg_match($listPattern, (string) $row['title']) === 1);
}));
$listMatches = array_values(array_filter($listBase, static fn(array $row): bool => match ($listState) {
    '' => true,
    'published' => $contentIsOnline($row),
    default => $row['status'] === $listState,
}));
$listSort = is_string($_GET['liste_sort'] ?? null) ? $_GET['liste_sort'] : 'recent';
$listSortOptions = ['recent'=>'Neu angelegt zuerst', 'az'=>'Titel A–Z', 'za'=>'Titel Z–A'];
$listSort = isset($listSortOptions[$listSort]) ? $listSort : 'recent';
if ($listSort !== 'recent') {
    // Stable order over the complete result set, not just the visible 25 rows.
    $fold = static fn(string $title): string => strtr(mb_strtolower($title, 'UTF-8'),
        ['ä'=>'a', 'ö'=>'o', 'ü'=>'u', 'ß'=>'ss']);
    usort($listMatches, static function (array $left, array $right) use ($listSort, $fold): int {
        $order = strnatcmp($fold((string)$left['title']), $fold((string)$right['title']));
        return $order === 0 ? (int)$right['id'] <=> (int)$left['id'] : ($listSort === 'za' ? -$order : $order);
    });
}
$listSize = 25;
$listPages = max(1, (int) ceil(count($listMatches) / $listSize));
$listPage = filter_var($_GET['liste_seite'] ?? null, FILTER_VALIDATE_INT);
$listPage = min($listPages, max(1, (int) $listPage));
$listUrl = static function (int $page) use ($listQuery, $listType, $listState, $listSort): string {
    return 'admin.php?' . http_build_query([
        'bereich' => 'inhalte', 'ansicht' => 'liste', 'liste_sort' => $listSort, 'liste_q' => $listQuery,
        'liste_typ' => $listType, 'liste_status' => $listState, 'liste_seite' => $page,
    ], '', '&', PHP_QUERY_RFC3986) . '#content-list-title';
};
$chipUrl = static function (string $state) use ($listQuery, $listType, $listSort): string {
    return 'admin.php?' . http_build_query([
        'bereich' => 'inhalte', 'ansicht' => 'liste', 'liste_sort' => $listSort, 'liste_q' => $listQuery,
        'liste_typ' => $listType, 'liste_status' => $state,
    ], '', '&', PHP_QUERY_RFC3986) . '#content-list-title';
};
$chipCounts = ['all' => count($listBase), 'draft' => 0, 'published' => 0, 'withdrawn' => 0];
foreach ($listBase as $chipRow) {
    if ($contentIsOnline($chipRow)) { $chipCounts['published']++; }
    $chipState = (string) ($chipRow['status'] ?? '');
    if (in_array($chipState, ['draft', 'withdrawn'], true)) { $chipCounts[$chipState]++; }
}
$chips = [
    '' => ['Alle', $chipCounts['all']],
    'draft' => ['Entwurf', $chipCounts['draft']],
    'published' => ['Online', $chipCounts['published']],
    'withdrawn' => ['Zurückgezogen', $chipCounts['withdrawn']],
];
?>
<section class="admin-card admin-mt-1" aria-labelledby="content-list-title" data-content-filter>
<header class="admin-card-header"><h2 id="content-list-title">Alle Inhalte</h2><span class="admin-badge admin-badge--neutral"><?= count($listMatches) ?> / <?= count($contentRows) ?></span></header>
<div class="admin-card-body">
<nav class="admin-chip-row" aria-label="Statusfilter">
<?php foreach ($chips as $chipState => [$chipLabel, $chipCount]): ?>
<a class="admin-chip" href="<?= h($chipUrl($chipState)) ?>"<?= $listState === $chipState ? ' aria-current="true"' : '' ?>><?= h($chipLabel) ?> <span class="admin-chip-count"><?= (int) $chipCount ?></span></a>
<?php endforeach; ?>
</nav>
<p class="admin-field-help">„Online“ schließt veröffentlichte Inhalte mit einem zusätzlichen Arbeitsentwurf ein. Diese können auch unter „Entwurf“ erscheinen.</p>
<form class="admin-form" method="get" action="admin.php#content-list-title" aria-label="Inhalte filtern">
<input type="hidden" name="bereich" value="inhalte">
<input type="hidden" name="ansicht" value="liste">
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
<label class="admin-field"><span>Sortierung aller Treffer</span><select name="liste_sort">
<?php foreach ($listSortOptions as $key => $label): ?>
<option value="<?= h($key) ?>"<?= $listSort === $key ? ' selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></label>
</div>
<div class="admin-form-actions">
<button type="submit" class="admin-button admin-button--primary">Inhalte finden</button>
<a class="admin-button" href="admin.php?bereich=inhalte&amp;ansicht=liste#content-list-title">Filter zurücksetzen</a>
</div>
</form>
<?php if ($listMatches === []): ?>
<p><?= $contentRows === [] ? 'Noch keine Inhalte. Lege über „Neuer Entwurf“ den ersten Inhalt an.' : 'Keine Treffer. Passe die Suche oder die Filter an.' ?></p>
<?php else: ?>
<div class="admin-content-list-toolbar" data-content-list-toolbar hidden>
<label class="admin-field"><span>Nur diese Ergebnisse filtern</span><input type="search" data-content-search placeholder="Sichtbare Liste filtern"></label>
</div>
<ul class="admin-content-list admin-content-list--compact">
<?php foreach (array_slice($listMatches, ($listPage - 1) * $listSize, $listSize) as $row): ?>
<li class="admin-content-row">
<a href="admin.php?bearbeiten=<?= (int) $row['id'] ?>"><span class="admin-content-title"><?= h($row['title'] !== '' ? $row['title'] : 'Ohne Titel') ?></span></a>
<span class="admin-content-meta"><span class="admin-field-help"><?= h($contentTypes[$row['type']] ?? 'Inhalt') ?></span>
<span class="admin-content-state admin-content-state--<?= $row['status'] === 'published' ? 'success' : ($row['status'] === 'draft' ? 'warning' : 'neutral') ?>"><?= h($row['status'] === 'draft' && $contentIsOnline($row) ? 'Online und Arbeitsentwurf' : ($contentStates[$row['status']] ?? (string) $row['status'])) ?></span></span>
</li>
<?php endforeach; ?>
</ul>
<p data-content-no-match hidden>Kein Eintrag in der aktuellen Ansicht.</p>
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
