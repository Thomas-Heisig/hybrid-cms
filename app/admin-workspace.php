<?php
declare(strict_types=1);

// The site may deliberately ship no demo data module.
if (is_file(__DIR__ . '/demo-data.php')) {
    require_once __DIR__ . '/demo-data.php';
}

require_once __DIR__ . '/calculator.php';

/** Fixed site controller adapter. Its output only chooses an existing workspace;
 * the entry controller still authenticates, checks roles and validates CSRF.
 */
function adminWorkspaceSiteAvailable(): bool
{
    $directory = __DIR__ . DIRECTORY_SEPARATOR . 'site';
    $path = $directory . DIRECTORY_SEPARATOR . 'admin-workspace.php';
    if (is_link($directory) || is_link($path)) {
        throw new LogicException('Invalid workspace adapter path.');
    }
    if (!is_file($path)) {
        return false;
    }
    require_once $path;
    if (!function_exists('HybridCms\\Site\\AdminWorkspace\\section')) {
        throw new LogicException('Invalid workspace adapter.');
    }
    return true;
}

/** One presentation registry, not a second editable menu. */
function adminWorkspaceLinks(): array
{
    require_once __DIR__ . '/admin-layout.php';
    $links = [];
    foreach (adminNavItems() as $key => [$label, $url, $icon]) {
        $links[$key] = [$label, $url, adminNavDescription($key)];
    }
    return $links;
}

function adminWorkspaceSection(array $query, mixed $action): string
{
    if (adminWorkspaceSiteAvailable()) {
        $section = \HybridCms\Site\AdminWorkspace\section($query, $action);
        if (!in_array($section, ['uebersicht','inhalte','struktur','medien','weiterleitungen','betrieb','erweiterungen','kontakt','analytics','design','sicherung','updates','inhaltsupdate','rechner'], true)) {
            throw new LogicException('Invalid workspace section.');
        }
        return $section;
    }
    if (function_exists('starterDemoWorkspaceAction') && starterDemoWorkspaceAction($action)) {
        return 'uebersicht';
    }
    $fromAction = match ($action) {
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
    if (adminWorkspaceSiteAvailable() || !function_exists('starterRenderDemoWorkspaceCard')) { return; }
    starterRenderDemoWorkspaceCard(starterStorage());
}
