<?php
declare(strict_types=1);

function adminWorkspaceLinks(): array
{
    return [
        'uebersicht' => ['Übersicht', 'admin.php', 'Direkt zum passenden Arbeitsbereich.'],
        'inhalte' => ['Seiten und Beiträge', 'admin.php?bereich=inhalte', 'Klassische Seiten, Beiträge und Projekte mit Vorschau, Freigabe und Fassungsverlauf.'],
        'struktur' => ['Strukturierte Inhalte', 'admin.php?bereich=struktur', 'Themen, Referenzen, Quellen und weitere verknüpfte Datensätze bearbeiten.'],
        'weiterleitungen' => ['Weiterleitungen', 'admin.php?bereich=weiterleitungen', 'Alte Adressen pflegen und WordPress-Weiterleitungen importieren.'],
        'sicherung' => ['Sicherung', 'admin.php?bereich=sicherung', 'Backups exportieren, prüfen und in einer leeren Instanz wiederherstellen.'],
        'pruefung' => ['Website prüfen', 'verify-sites.php', 'Die veröffentlichte Website anhand ihrer Zielkonfiguration prüfen.'],
    ];
}

function adminWorkspaceSection(array $query, mixed $action): string
{
    $fromAction = match ($action) {
        'save', 'release-check', 'restore-version' => 'inhalte',
        'save-structured', 'restore-structured-version', 'publish-structured', 'withdraw-structured' => 'struktur',
        'save-redirect', 'delete-redirect', 'import-redirects' => 'weiterleitungen',
        'export-backup', 'validate-backup', 'restore-backup' => 'sicherung',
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
    return in_array($fromLink, ['inhalte','struktur','weiterleitungen','sicherung'], true) ? $fromLink : 'uebersicht';
}

function adminWorkspaceNavigation(string $active): void
{
    echo '<nav class="admin-workspace-nav" aria-label="Redaktionsbereiche"><ul>';
    foreach (adminWorkspaceLinks() as $key => [$title,$url]) {
        $current = $key === $active ? ' aria-current="page"' : '';
        echo '<li><a href="' . h($url) . '"' . $current . '>' . h($title) . '</a></li>';
    }
    echo '</ul></nav><form method="post" action="admin.php" class="admin-logout">';
    starter_action('logout');
    echo '<button>Abmelden</button></form>';
}

function adminWorkspaceOverview(): void
{
    echo '<section aria-labelledby="admin-workspace-heading"><h2 id="admin-workspace-heading">Was möchtest du tun?</h2>';
    echo '<ul class="admin-workspace-grid">';
    foreach (adminWorkspaceLinks() as $key => [$title,$url,$description]) {
        if ($key === 'uebersicht') {
            continue;
        }
        echo '<li><a href="' . h($url) . '"><strong>' . h($title) . '</strong><span>' . h($description) . '</span></a></li>';
    }
    echo '</ul></section>';
}
