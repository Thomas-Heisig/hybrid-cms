<?php
declare(strict_types=1);

require_once __DIR__ . '/calculator.php';
require_once __DIR__ . '/editorial-access.php';

/**
 * Shared administration shell. The public website keeps its own layout;
 * the backend uses a dedicated sidebar, top bar and component stylesheet.
 */

function adminNavItems(): array
{
    $items = [
        'uebersicht' => ['Übersicht', 'admin.php', 'dashboard'],
        'inhalte' => ['Seiten & Beiträge', 'admin.php?bereich=inhalte&ansicht=liste', 'pages'],
        'struktur' => ['Strukturierte Inhalte', 'admin.php?bereich=struktur', 'structure'],
        'medien' => ['Medienbibliothek', 'admin.php?bereich=medien', 'media'],
        'kontakt' => ['Kontakt-Eingang', 'admin-contact.php', 'contact'],
        'ki' => ['KI- und Redaktionsvorschläge', 'admin-ai-proposal.php', 'pages'],
        'design-presets' => ['Gestaltung', 'admin-design.php', 'design'],
        'weiterleitungen' => ['Weiterleitungen', 'admin.php?bereich=weiterleitungen', 'redirects'],
        'sicherung' => ['Sicherung', 'admin.php?bereich=sicherung', 'backup'],
        'erweiterungen' => ['Erweiterungen', 'admin.php?bereich=erweiterungen', 'plugins'],
        'updates' => ['Updates', 'admin.php?bereich=updates', 'verify'],
        'inhaltsupdate' => ['Inhaltsupdates', 'admin.php?bereich=inhaltsupdate#inhaltsupdates', 'pages'],
        'pruefung' => ['Website prüfen', 'verify-sites.php', 'verify'],
        'link-audit' => ['Linkprüfung', 'admin-link-audit.php', 'verify'],
        'portfolio' => ['Website-Portfolio', 'site-portfolio.php', 'verify'],
    ];
    if (\HybridCms\Calculator\enabled()) {
        $items['rechner'] = ['Rechner und Tabellen', 'admin.php?bereich=rechner', 'structure'];
    }
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['admin'])
        && function_exists('starterAuthenticated') && \HybridCms\EditorialAccess\neutralAvailable()
        && starterAuthenticated()) {
        $items['cms15'] = ['Lokale Rollen und Audit', 'admin-roles.php', 'pages'];
    }
    if (function_exists('hybridCmsSiteAdminNavItems')) {
        $items = hybridCmsSiteAdminNavItems($items);
    }
    if (is_file(dirname(__DIR__) . '/config/workshop-tasks.json') && function_exists('starterAuthenticated') && starterAuthenticated()) {
        $items['workshop'] = ['Themenwerkstatt', 'admin-workshop.php', 'structure'];
    }
    return $items;
}

/** Assign every permitted navigation entry exactly once. Site hooks still own permissions and URLs. */
function adminNavGroups(array $items): array
{
    $groups = [
        'Start' => ['uebersicht'],
        'Redaktion' => ['inhalte', 'struktur', 'medien', 'rechte', 'kontakt', 'workshop', 'ki', 'ki-local'],
        'Website' => ['design-presets', 'design', 'website-elements', 'weiterleitungen', 'rechner', 'portfolio', 'analytics'],
        'Betrieb & Sicherheit' => ['betrieb', 'updates', 'inhaltsupdate', 'sicherung', 'pruefung', 'link-audit'],
        'Zugänge & Erweiterungen' => ['cms15', 'dot-zugang', 'erweiterungen'],
    ];
    $result = [];
    foreach ($groups as $title => $keys) {
        foreach ($keys as $key) {
            if (isset($items[$key])) {
                $result[$title][$key] = $items[$key];
                unset($items[$key]);
            }
        }
    }
    if ($items !== []) {
        $result['Weitere Arbeitsbereiche'] = $items;
    }
    return $result;
}

function adminNavDescription(string $key): string
{
    return match ($key) {
        'uebersicht' => 'Dashboard, Arbeitsstand und Schnellzugriff',
        'inhalte' => 'Artikel, Seiten, Beiträge und Projekte bearbeiten',
        'struktur' => 'Themen, Kapitel, Quellen und Beziehungen pflegen',
        'medien' => 'Bilder, Dokumente, Audio und Video verwalten',
        'rechte' => 'Urheber-, Lizenz- und Rechteanfragen intern dokumentieren',
        'analytics' => 'Semantische Suche, Segmente, Experimente und Analytics verwalten',
        'kontakt' => 'Kontakt-Nachrichten und Formular verwalten',
        'workshop' => 'Rechercheaufgaben, geschützte Einsendungen und Export',
        'ki' => 'Redaktionelle Vorschläge prüfen',
        'ki-local' => 'Lokale Vorschläge erzeugen',
        'design', 'design-presets' => 'Themes, Farben und Typografie einstellen',
        'website-elements' => 'Navigation, Startseite und Website-Bausteine pflegen',
        'weiterleitungen' => 'Alte Adressen und Redirects verwalten',
        'rechner' => 'Rechner und Tabellen bearbeiten',
        'portfolio' => 'Konfigurierte Websites getrennt einsehen',
        'betrieb' => 'Programm- und Inhaltsupdates, Sicherung und Wiederherstellung',
        'updates' => 'Programmstand prüfen, aktualisieren oder zurücknehmen',
        'inhaltsupdate' => 'Inhaltspakete prüfen und neue Entwürfe übernehmen',
        'sicherung' => 'Backups prüfen, exportieren und wiederherstellen',
        'pruefung' => 'Erreichbarkeit und Veröffentlichungsstand prüfen',
        'link-audit' => 'Öffentliche Links, alte Adressen und Redirect-Schleifen prüfen',
        'cms15' => 'Benutzer, Rollen und Protokoll verwalten',
        'dot-zugang' => 'Redaktionszugänge verwalten',
        'erweiterungen' => 'Geprüfte Erweiterungen verwalten',
        default => 'Arbeitsbereich öffnen',
    };
}

/** Dashboard cards and sidebar use the same permission-filtered registry. */
function adminQuickAccess(array $keys = []): void
{
    $items = adminNavItems();
    unset($items['uebersicht']);
    if ($keys !== []) {
        $items = array_intersect_key($items, array_flip($keys));
    }
    echo '<div class="admin-quick-grid">';
    foreach (adminNavGroups($items) as $group => $entries) {
        echo '<h3 class="admin-quick-group">' . h($group) . '</h3>';
        foreach ($entries as $key => [$label, $url, $icon]) {
            ?>
<div class="admin-quick-option">
<a class="admin-quick" href="<?= h($url) ?>">
<span class="admin-quick-icon"><?= adminNavIcon($icon) ?></span>
<span class="admin-quick-copy"><strong><?= h($label) ?></strong><span><?= h(adminNavDescription($key)) ?></span></span>
<span class="admin-quick-arrow" aria-hidden="true">→</span>
</a>
<button class="admin-button admin-quick-actions" type="button" hidden data-admin-quick-actions data-url="<?= h($url) ?>" data-label="<?= h($label) ?>" data-description="<?= h(adminNavDescription($key)) ?>" aria-haspopup="dialog" aria-label="<?= h($label . ': Öffnungsoptionen') ?>">⋯</button>
</div>
<?php
        }
    }
    echo '</div>';
    ?>
<dialog class="admin-quick-dialog" id="admin-quick-dialog" aria-labelledby="admin-quick-dialog-title">
<div class="admin-quick-dialog__inner">
<header class="admin-quick-dialog__header"><h2 id="admin-quick-dialog-title">Arbeitsbereich</h2>
<form method="dialog"><button class="admin-button">Schließen</button></form></header>
<p id="admin-quick-dialog-description"></p>
<div class="admin-form-actions">
<a class="admin-button admin-button--primary" id="admin-quick-open" href="admin.php">Arbeitsbereich öffnen</a>
<a class="admin-button" id="admin-quick-open-tab" href="admin.php" target="_blank" rel="noopener">In neuem Tab öffnen</a>
</div>
</div>
</dialog>
<?php
}

function adminNavIcon(string $icon): string
{
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
        'pages' => '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6"/><path d="M9 13h7M9 17h7"/>',
        'structure' => '<circle cx="6" cy="6" r="3"/><circle cx="18" cy="6" r="3"/><circle cx="12" cy="18" r="3"/><path d="M8.5 7.5l2.7 8M15.5 7.5l-2.7 8M9 6h6"/>',
        'media' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.5"/><path d="m21 15-5-5L5 20"/>',
        'rights' => '<path d="M12 3l8 4v5c0 5-3.4 8-8 9-4.6-1-8-4-8-9V7z"/><path d="M9 12l2 2 4-5"/>',
        'analytics' => '<path d="M4 20V4m0 16h16M8 16v-4m4 4V8m4 8V5"/>',
        'contact' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
        'redirects' => '<path d="M4 7h11l-3-3M20 17H9l3 3"/><path d="M15 4l3 3-3 3M9 14l-3 3 3 3"/>',
        'backup' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
        'verify' => '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3M8 11l2.5 2.5L15 9"/>',
        'plugins' => '<path d="M9 3h6v4h4v6h-4v4H9v-4H5V7h4z"/>',
        'design' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 9v11"/>',
        'copy' => '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h2"/>',
        'publish' => '<path d="M12 16V4m-4 4 4-4 4 4"/><path d="M4 16v4h16v-4"/>',
        'withdraw' => '<path d="M12 4v12m-4-4 4 4 4-4"/><path d="M4 20h16"/>',
        'details' => '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
    ];
    return '<svg class="admin-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' .
        ($paths[$icon] ?? $paths['pages']) . '</svg>';
}

function adminBrandMark(): string
{
    return '<svg class="admin-brand-mark" viewBox="0 0 32 32" fill="none" aria-hidden="true">' .
        '<rect x="2" y="2" width="28" height="28" rx="7" fill="currentColor" opacity=".16"/>' .
        '<path d="M9 22V10h4v12H9zm6 0V6h4v16h-4zm6 0v-8h4v8h-4z" fill="currentColor"/></svg>';
}

function adminInitials(string $name): string
{
    $words = preg_split('/\s+/u', trim($name)) ?: [];
    $initials = '';
    foreach (array_slice($words, 0, 2) as $word) {
        $initials .= mb_strtoupper(mb_substr($word, 0, 1));
    }
    return $initials !== '' ? $initials : 'CMS';
}

function adminAssetUrl(string $asset): string
{
    $relative = ltrim($asset, '/');
    $path = dirname(__DIR__) . '/public/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $version = is_file($path) ? filemtime($path) : false;
    $suffix = $version !== false ? dechex((int)$version) : '1';
    return $relative . '?v=' . $suffix;
}

function adminNavActiveKey(array $items, string $active): string
{
    return $active === 'struktur' && !isset($items['struktur']) && isset($items['inhalte'])
        ? 'inhalte' : $active;
}

function adminShellStart(string $title, string $active, string $siteName, ?string $subtitle = null, string $bodyClass = ''): void
{
    $nav = adminNavItems();
    $groups = adminNavGroups($nav);
    $activeNav = adminNavActiveKey($nav, $active);
    ?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title . ' · ' . $siteName) ?></title>
<?php if (!function_exists('hybridCmsSiteAdminHead') && is_file(dirname(__DIR__) . '/public/favicon.svg')): ?><link rel="icon" href="favicon.svg" type="image/svg+xml"><?php endif; ?>
<link rel="stylesheet" href="<?= h(adminAssetUrl('assets/admin.css')) ?>">
</head>
<body class="admin-body<?= $bodyClass !== '' ? ' ' . h($bodyClass) : '' ?>">
<a class="admin-skip" href="#admin-main">Zum Arbeitsbereich springen</a>
<div class="admin-shell">
<aside class="admin-sidebar" id="admin-sidebar">
<a class="admin-brand" href="admin.php" aria-label="Zur Übersicht">
<?= adminBrandMark() ?>
<span class="admin-brand-text"><strong><?= h($siteName) ?></strong><small>Redaktion</small></span>
</a>
<button type="button" class="admin-menu-close" data-admin-menu-close hidden>Menü schließen</button>
<nav class="admin-nav" aria-label="Redaktionsbereiche">
<div class="admin-nav-search" data-admin-nav-search hidden>
<label for="admin-workspace-search">Arbeitsbereich suchen</label>
<input id="admin-workspace-search" type="search" placeholder="z. B. Medien oder Sicherung" autocomplete="off">
<p class="admin-sr-only" role="status" data-admin-nav-result></p>
</div>
<?php foreach ($groups as $group => $entries): ?>
<section class="admin-nav-group" data-admin-nav-group>
<h2 class="admin-nav-label"><?= h($group) ?></h2>
<ul>
<?php foreach ($entries as $key => [$label, $url, $icon]): ?>
<li data-admin-nav-entry data-search="<?= h($group . ' ' . $label . ' ' . adminNavDescription($key)) ?>"><a href="<?= h($url) ?>"<?= $key === $activeNav ? ' aria-current="page"' : '' ?>><?= adminNavIcon($icon) ?><span><?= h($label) ?></span></a></li>
<?php endforeach; ?>
</ul>
</section>
<?php endforeach; ?>
<?php $pluginLinks = function_exists('starterAuthenticated') && starterAuthenticated() ? \HybridCms\Plugins\adminNavLinks() : []; ?>
<?php if ($pluginLinks !== []): ?>
<section class="admin-nav-group" data-admin-nav-group>
<h2 class="admin-nav-label">Installierte Erweiterungen</h2>
<ul>
<?php foreach ($pluginLinks as $link): ?>
<li data-admin-nav-entry data-search="<?= h('Erweiterung ' . $link['label']) ?>"><a href="<?= h($link['url']) ?>" target="_blank" rel="noopener noreferrer"><?= adminNavIcon('plugins') ?><span><?= h($link['label']) ?></span></a></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>
</nav>
<div class="admin-sidebar-footer">
<a href="index.php" target="_blank" rel="noopener">Website ansehen <span aria-hidden="true">↗</span></a>
</div>
</aside>
<div class="admin-nav-backdrop" data-admin-nav-backdrop hidden></div>
<div class="admin-frame">
<header class="admin-topbar">
<button type="button" class="admin-menu-toggle" aria-expanded="false" aria-controls="admin-sidebar" hidden>
<span class="admin-menu-bars" aria-hidden="true"></span><span class="admin-sr-only">Menü öffnen</span>
</button>
<div class="admin-topbar-title"><strong><?= h($title) ?></strong><?php if ($subtitle !== null): ?><span><?= h($subtitle) ?></span><?php endif; ?></div>
<div class="admin-topbar-actions">
<?php if (isset($nav['inhalte'])): ?><a class="admin-topbar-add" href="admin.php?bereich=inhalte">+ Neuer Inhalt</a><?php endif; ?>
<span class="admin-avatar" aria-hidden="true"><?= h(adminInitials($siteName)) ?></span>
<form method="post" action="admin.php" class="admin-logout">
<input type="hidden" name="csrf" value="<?= h(csrfToken()) ?>">
<input type="hidden" name="action" value="logout">
<button type="submit">Abmelden</button>
</form>
</div>
</header>
<main id="admin-main" class="admin-main" tabindex="-1">
<?php if ($active !== 'uebersicht' && isset($nav['uebersicht'])): ?>
<nav class="admin-breadcrumb" aria-label="Pfad"><a href="admin.php">Übersicht</a><span aria-hidden="true">›</span><span aria-current="location"><?= h($title) ?></span></nav>
<?php endif; ?>
<?php
}

function adminShellEnd(): void
{
    ?>
</main>
<footer class="admin-footer">
<span>Hybrid CMS · Redaktion</span>
<span>Geschützter Bereich · Änderungen werden versioniert</span>
</footer>
</div>
</div>
<script defer src="<?= h(adminAssetUrl('assets/admin.js')) ?>"></script>
<?php if (function_exists('hybridCmsSiteAdminHead')) { echo hybridCmsSiteAdminHead(); } ?>
</body>
</html>
<?php
}

function adminPageHeader(string $title, string $description = '', string $actions = ''): void
{
    echo '<header class="admin-page-header"><div><h1>' . h($title) . '</h1>';
    if ($description !== '') {
        echo '<p>' . h($description) . '</p>';
    }
    echo '</div>';
    if ($actions !== '') {
        echo '<div class="admin-page-actions">' . $actions . '</div>';
    }
    echo '</header>';
}

function adminAlert(string $message, string $type = 'error'): void
{
    echo '<div class="admin-alert admin-alert--' . h($type) . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">' .
        '<span>' . h($message) . '</span></div>';
}

function adminStatusBadge(string $status, ?string $label = null): string
{
    $map = [
        'published' => ['Veröffentlicht', 'success'],
        'draft' => ['Entwurf', 'warning'],
        'withdrawn' => ['Zurückgezogen', 'neutral'],
    ];
    [$text, $tone] = $map[$status] ?? [$label ?? $status, 'neutral'];
    return '<span class="admin-badge admin-badge--' . h($tone) . '">' . h($label ?? $text) . '</span>';
}

function adminCard(string $title, string $body, string $footer = '', string $class = ''): void
{
    echo '<section class="admin-card' . ($class !== '' ? ' ' . h($class) : '') . '">';
    if ($title !== '') {
        echo '<header class="admin-card-header"><h2>' . h($title) . '</h2></header>';
    }
    echo '<div class="admin-card-body">' . $body . '</div>';
    if ($footer !== '') {
        echo '<footer class="admin-card-footer">' . $footer . '</footer>';
    }
    echo '</section>';
}

function adminEmptyState(string $title, string $text, string $action = ''): void
{
    echo '<div class="admin-empty"><strong>' . h($title) . '</strong><p>' . h($text) . '</p>' . $action . '</div>';
}
