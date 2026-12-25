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
        'save', 'release-check', 'restore-version', 'duplicate' => 'inhalte',
        'save-structured', 'restore-structured-version', 'publish-structured', 'withdraw-structured' => 'struktur',
        'upload-media', 'create-youtube-media', 'attach-youtube-original', 'save-media', 'publish-media', 'withdraw-media', 'delete-media', 'bulk-update-media' => 'medien',
        'save-calculator', 'preview-calculator', 'delete-calculator' => \HybridCms\Calculator\enabled() ? 'rechner' : null,
        'save-redirect', 'delete-redirect', 'import-redirects' => 'weiterleitungen',
        'export-backup', 'export-editorial-recovery', 'export-media-recovery', 'validate-backup', 'restore-backup',
        'export-zip-backup', 'validate-zip-backup', 'validate-received-archive', 'restore-zip-backup',
        'download-restore-rollback', 'git-sync-baseline', 'git-sync-export', 'git-sync-plan', 'git-sync-retire' => 'sicherung',
        'install-plugin', 'enable-plugin', 'disable-plugin', 'remove-plugin' => 'erweiterungen',
        'check-update', 'plan-core-patch', 'plan-program-package', 'apply-core-patch', 'rollback-core-patch' => 'updates',
        'stage-content-update-github', 'stage-content-update-manual', 'apply-content-update-github', 'apply-content-update-staged', 'github', 'manual', 'apply-github', 'apply-staged' => 'inhaltsupdate',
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
    return in_array($fromLink, ['inhalte','struktur','medien','weiterleitungen','sicherung','erweiterungen','updates','inhaltsupdate'], true) ? $fromLink : 'uebersicht';
}

function adminWorkspaceNavigation(string $active): void
{
    // Kept for compatibility with existing callers; the sidebar is rendered by adminShellStart().
}

require_once __DIR__ . '/admin-dashboard.php';

function adminWorkspaceOverview(array $query = []): void
{
    adminDashboardWorkspace($query);
    $store = starterStorage();
    ?>
<?php if (starterDemoDataIsAvailable($store)): ?>
<section class="admin-card admin-mt-1">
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
<?php
}
