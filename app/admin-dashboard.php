<?php
declare(strict_types=1);

/** A common dashboard for project and starter installations. */
function adminDashboardWorkspace(array $query = []): void
{
    $store = starterStorage();
    $contents = $store->editorContents();
    $structured = $store->structuredItems(false);
    $status = ['draft' => 0, 'published' => 0, 'withdrawn' => 0];
    foreach ($contents as $row) {
        $key = (string)($row['status'] ?? 'draft');
        if (isset($status[$key])) { $status[$key]++; }
    }
    foreach ($structured as $item) {
        $key = $item->status->value;
        if (isset($status[$key])) { $status[$key]++; }
    }
    $backup = $store->backupStatus();
    $counts = $backup['counts'] ?? [];
    $total = count($contents) + count($structured);
    $published = count(array_filter($contents, static fn(array $row): bool => (int)($row['published_version_id'] ?? 0) > 0 || ($row['status'] ?? '') === 'published'))
        + count(array_filter($structured, static fn($item): bool => $item->publishedVersionId !== null || $item->status->value === 'published'));
    $drafts = $status['draft'];
    $withdrawn = $status['withdrawn'];
    $redirectCount = (int)($counts['redirects'] ?? 0);
    $versionCount = (int)($counts['versions'] ?? 0);

    $recentStatus = is_string($query['recent_status'] ?? null) ? $query['recent_status'] : '';
    if (!in_array($recentStatus, ['', 'draft', 'published', 'withdrawn'], true)) {
        $recentStatus = '';
    }
    $recentSearch = is_string($query['recent_q'] ?? null) && mb_check_encoding($query['recent_q'], 'UTF-8')
        ? trim(mb_substr($query['recent_q'], 0, 120)) : '';
    $recentContents = array_values(array_filter($contents, static function (array $row) use ($recentStatus, $recentSearch): bool {
        if ($recentStatus !== '' && ($row['status'] ?? '') !== $recentStatus) { return false; }
        return $recentSearch === '' || mb_stripos((string)($row['title'] ?? ''), $recentSearch) !== false;
    }));
    $mediaCount = (int)($counts['media'] ?? 0);

    adminPageHeader(
        'Guten Tag in der Redaktion',
        'Verwalte Inhalte, Veröffentlichungen und die technische Basis deiner Website.',
        '<a class="admin-button admin-button--primary" href="admin.php?bereich=inhalte#inhalt-bearbeiten">Neuer Inhalt</a>'
    );
    ?>
<section class="admin-stats" aria-label="Kennzahlen">
<article class="admin-stat"><span class="admin-stat-label">Inhalte gesamt</span><strong class="admin-stat-value"><?= $total ?></strong><span class="admin-stat-hint">Seiten und verknüpfte Datensätze</span></article>
<article class="admin-stat admin-stat--success"><span class="admin-stat-label">Veröffentlichungsstand</span><strong class="admin-stat-value"><?= $published ?></strong><span class="admin-stat-hint">Publikationsfassung vorhanden</span></article>
<article class="admin-stat admin-stat--warning"><span class="admin-stat-label">Entwürfe</span><strong class="admin-stat-value"><?= $drafts ?></strong><span class="admin-stat-hint">Arbeitsfassungen, ggf. bereits online</span></article>
<article class="admin-stat"><span class="admin-stat-label">Fassungen</span><strong class="admin-stat-value"><?= $versionCount ?></strong><span class="admin-stat-hint">Unveränderliche Stände</span></article>
</section>
<div class="admin-dashboard-grid">
<section class="admin-card admin-card--span-2">
<header class="admin-card-header"><h2>Schnellzugriff</h2></header>
<div class="admin-card-body">
<?php adminQuickAccess(); ?>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Status</h2></header>
<div class="admin-card-body">
<dl class="admin-status-list">
<div><dt>Aktiver Speicher</dt><dd><?= h($store->backupStorageName()) ?></dd></div>
<div><dt>Weiterleitungen</dt><dd><?= $redirectCount ?></dd></div>
<div><dt>Zurückgezogen</dt><dd><?= $withdrawn ?></dd></div>
<div><dt>Strukturierte Datensätze</dt><dd><?= count($structured) ?></dd></div>
<div><dt>Medien</dt><dd><?= $mediaCount ?></dd></div>
</dl>
</div>
</section>
<section class="admin-card admin-card--span-2">
<header class="admin-card-header"><h2>Neu angelegt und Arbeitsstände</h2></header>
<div class="admin-card-body">
<form method="get" action="admin.php" class="admin-form admin-recent-filter">
<label class="admin-field"><span>Suche</span><input type="search" name="recent_q" value="<?= h($recentSearch) ?>" maxlength="120" placeholder="Titel"></label>
<label class="admin-field"><span>Status</span><select name="recent_status">
<option value="">Alle Status</option>
<option value="draft"<?= $recentStatus === 'draft' ? ' selected' : '' ?>>Entwurf</option>
<option value="published"<?= $recentStatus === 'published' ? ' selected' : '' ?>>Veröffentlicht</option>
<option value="withdrawn"<?= $recentStatus === 'withdrawn' ? ' selected' : '' ?>>Zurückgezogen</option>
</select></label>
<div class="admin-form-actions"><button class="admin-button admin-button--primary">Filtern</button><a class="admin-button" href="admin.php">Zurücksetzen</a></div>
</form>
<p class="admin-field-help"><?= count($recentContents) ?> von <?= count($contents) ?> klassischen Inhalten · maximal 10 angezeigt. <a href="admin.php?bereich=inhalte&amp;ansicht=liste#content-list-title">Alle Inhalte durchsuchen</a></p>
<?php if ($contents === []): ?>
<?php adminEmptyState('Noch keine Inhalte', 'Lege den ersten Entwurf an, um mit der Redaktion zu starten.', '<a class="admin-button admin-button--primary" href="admin.php?bereich=inhalte#inhalt-bearbeiten">Ersten Entwurf anlegen</a>'); ?>
<?php elseif ($recentContents === []): ?>
<?php adminEmptyState('Keine passenden Inhalte', 'Ändere die Suche oder den Statusfilter.'); ?>
<?php else: ?>
<ul class="admin-recent-list">
<?php foreach (array_slice($recentContents, 0, 10) as $row): ?>
<li><a href="admin.php?bearbeiten=<?= (int)$row['id'] ?>"><span class="admin-recent-title"><?= h($row['title'] !== '' ? $row['title'] : 'Ohne Titel') ?></span><?= adminStatusBadge((string)$row['status']) ?></a></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Redaktioneller Hinweis</h2></header>
<div class="admin-card-body">
<p class="admin-note">Entwürfe sind öffentlich nicht erreichbar. Erst das Veröffentlichen macht eine Fassung sichtbar. Beim Veröffentlichen prüft der Freigabecheck die aktuellen Eingaben.</p>
<p class="admin-note">Arbeitsfassungen und Publikationsfassungen werden getrennt verwaltet. Beziehungen bleiben über die zugehörigen Datensatz-IDs erhalten. Zeitgesteuerte Sichtbarkeit kann vom Veröffentlichungsstand abweichen.</p>
</div>
</section>

</div>
<?php
}
