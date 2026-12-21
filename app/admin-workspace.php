<?php
declare(strict_types=1);

require_once __DIR__ . '/demo-data.php';

require_once __DIR__ . '/calculator.php';

function adminWorkspaceLinks(): array
{
    return [
        'uebersicht' => ['Übersicht', 'admin.php', 'Direkt zum passenden Arbeitsbereich.'],
        'inhalte' => ['Seiten und Beiträge', 'admin.php?bereich=inhalte', 'Klassische Seiten, Beiträge und Projekte mit Vorschau, Freigabe und Fassungsverlauf.'],
        'struktur' => ['Strukturierte Inhalte', 'admin.php?bereich=struktur', 'Themen, Referenzen, Quellen und weitere verknüpfte Datensätze bearbeiten.'],
        'weiterleitungen' => ['Weiterleitungen', 'admin.php?bereich=weiterleitungen', 'Alte Adressen pflegen und WordPress-Weiterleitungen importieren.'],
        'sicherung' => ['Sicherung', 'admin.php?bereich=sicherung', 'Backups exportieren, prüfen und in einer leeren Instanz wiederherstellen.'],
        'erweiterungen' => ['Erweiterungen', 'admin.php?bereich=erweiterungen', 'Geprüfte Erweiterungen installieren, aktivieren und entfernen.'],
        'updates' => ['Updates', 'admin.php?bereich=updates', 'Die konfigurierte Update-Quelle prüfen.'],
        'pruefung' => ['Website prüfen', 'verify-sites.php', 'Die veröffentlichte Website anhand ihrer Zielkonfiguration prüfen.'],
    ];
}

function adminWorkspaceSection(array $query, mixed $action): string
{
    $fromAction = match ($action) {
        'load-demo-data' => 'uebersicht',
        'save', 'release-check', 'restore-version' => 'inhalte',
        'save-structured', 'restore-structured-version', 'publish-structured', 'withdraw-structured' => 'struktur',
        'upload-media', 'save-media', 'publish-media', 'withdraw-media', 'delete-media', 'bulk-update-media' => 'medien',
        'save-calculator', 'preview-calculator', 'delete-calculator' => \HybridCms\Calculator\enabled() ? 'rechner' : null,
        'save-redirect', 'delete-redirect', 'import-redirects' => 'weiterleitungen',
        'export-backup', 'validate-backup', 'restore-backup',
        'export-zip-backup', 'validate-zip-backup', 'validate-received-archive', 'restore-zip-backup',
        'download-restore-rollback' => 'sicherung',
        'install-plugin', 'enable-plugin', 'disable-plugin', 'remove-plugin' => 'erweiterungen',
        'check-update', 'apply-core-patch', 'rollback-core-patch' => 'updates',
        default => null,
    };
    if ($fromAction !== null) {
        return $fromAction;
    }

    $fromLink = match (true) {
        array_key_exists('bearbeiten', $query) => 'inhalte',
        array_key_exists('strukturiert', $query) => 'struktur',
        array_key_exists('redirect', $query) => 'weiterleitungen',
        default => $query['bereich'] ?? null,
    };
    if ($fromLink === 'rechner' && \HybridCms\Calculator\enabled()) { return 'rechner'; }
    return in_array($fromLink, ['inhalte','struktur','medien','weiterleitungen','sicherung','erweiterungen','updates'], true) ? $fromLink : 'uebersicht';
}

function adminWorkspaceNavigation(string $active): void
{
    // Kept for compatibility with existing callers; the sidebar is rendered by adminShellStart().
}

function adminWorkspaceOverview(): void
{
    $store = starterStorage();
    $contents = $store->contents(false);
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
    $published = $status['published'];
    $drafts = $status['draft'];
    $withdrawn = $status['withdrawn'];
    $redirectCount = (int)($counts['redirects'] ?? 0);
    $versionCount = (int)($counts['versions'] ?? 0);

    adminPageHeader(
        'Guten Tag in der Redaktion',
        'Verwalte Inhalte, Veröffentlichungen und die technische Basis deiner Website.',
        '<a class="admin-button admin-button--primary" href="admin.php?bereich=inhalte#inhalt-bearbeiten">Neuer Inhalt</a>'
    );
    ?>
<section class="admin-stats" aria-label="Kennzahlen">
<article class="admin-stat"><span class="admin-stat-label">Inhalte gesamt</span><strong class="admin-stat-value"><?= $total ?></strong><span class="admin-stat-hint">Klassisch und strukturiert</span></article>
<article class="admin-stat admin-stat--success"><span class="admin-stat-label">Veröffentlicht</span><strong class="admin-stat-value"><?= $published ?></strong><span class="admin-stat-hint">Öffentlich sichtbar</span></article>
<article class="admin-stat admin-stat--warning"><span class="admin-stat-label">Entwürfe</span><strong class="admin-stat-value"><?= $drafts ?></strong><span class="admin-stat-hint">Noch nicht freigegeben</span></article>
<article class="admin-stat"><span class="admin-stat-label">Fassungen</span><strong class="admin-stat-value"><?= $versionCount ?></strong><span class="admin-stat-hint">Unveränderliche Stände</span></article>
</section>
<div class="admin-dashboard-grid">
<section class="admin-card admin-card--span-2">
<header class="admin-card-header"><h2>Schnellzugriff</h2></header>
<div class="admin-card-body">
<div class="admin-quick-grid">
<?php
    $quick = [
        'inhalte' => ['Seiten & Beiträge', 'Texte schreiben, prüfen und veröffentlichen.', 'pages'],
        'struktur' => ['Strukturierte Inhalte', 'Themen, Referenzen und Beziehungen pflegen.', 'structure'],
        'weiterleitungen' => ['Weiterleitungen', 'Alte Adressen auf neue Ziele lenken.', 'redirects'],
        'sicherung' => ['Sicherung', 'Daten exportieren und Wiederherstellung prüfen.', 'backup'],
        'erweiterungen' => ['Erweiterungen', 'Geprüfte Erweiterungen verwalten.', 'plugins'],
        'pruefung' => ['Website prüfen', 'Öffentlichen Release und Erreichbarkeit testen.', 'verify'],
    ];
    foreach ($quick as $key => [$title, $description, $icon]):
        $url = adminWorkspaceLinks()[$key][1];
        ?>
<a class="admin-quick" href="<?= h($url) ?>">
<span class="admin-quick-icon"><?= adminNavIcon($icon) ?></span>
<span class="admin-quick-copy"><strong><?= h($title) ?></strong><span><?= h($description) ?></span></span>
<span class="admin-quick-arrow" aria-hidden="true">→</span>
</a>
<?php endforeach; ?>
</div>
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
</dl>
</div>
</section>
<section class="admin-card">
<header class="admin-card-header"><h2>Zuletzt bearbeitet</h2></header>
<div class="admin-card-body">
<?php if ($contents === []): ?>
<?php adminEmptyState('Noch keine Inhalte', 'Lege den ersten Entwurf an, um mit der Redaktion zu starten.', '<a class="admin-button admin-button--primary" href="admin.php?bereich=inhalte#inhalt-bearbeiten">Ersten Entwurf anlegen</a>'); ?>
<?php else: ?>
<ul class="admin-recent-list">
<?php foreach (array_slice($contents, 0, 6) as $row): ?>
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
<p class="admin-note">Strukturierte Inhalte werden getrennt vom Arbeitsentwurf veröffentlicht. Beziehungen bleiben dabei erhalten.</p>
</div>
</section>
<?php if (starterDemoDataIsAvailable($store)): ?>
<section class="admin-card admin-card--span-2">
<header class="admin-card-header"><h2>Optionale Demo-Daten</h2></header>
<div class="admin-card-body">
<p class="admin-note">Für diese leere Testinstallation können drei eindeutig markierte fiktive Beiträge veröffentlicht werden. Nicht für eine echte Website verwenden.</p>
<form method="post" class="admin-form" action="admin.php">
    <?php starter_action('load-demo-data'); ?>
    <label class="admin-checkbox"><input type="checkbox" name="enable_demo_data" value="1" required> Ich möchte die fiktiven Demo-Inhalte jetzt anlegen und veröffentlichen.</label>
    <button class="admin-button admin-button--primary" type="submit">Demo-Daten anlegen</button>
</form>
</div>
</section>
<?php endif; ?>
</div>
<?php
}
