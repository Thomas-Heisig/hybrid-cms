<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-editorial-workflow.php';

function splitAdminNavigation(array $user): string
{
    $groups = [
        'Redaktion' => [
            ['Dashboard', 'admin-dashboard.php', 'overview', false],
            ['Inhalte', 'admin-content.php', 'content', false],
            ['Prüfungen', 'admin-workflow.php', 'tasks', false],
            ['Redaktionskalender', 'admin-calendar.php', 'tasks', false],
            ['Vorschläge prüfen', 'admin-proposal.php', 'content', false],
            ['Medien', 'admin-media.php', 'media', false],
            ['Redaktionsaufgaben', 'admin-tasks.php', 'tasks', true],
            ['Themenwerkstatt', 'admin-workshop.php', 'workshop', true],
        ],
        'Website' => [
            ['Website-Bausteine', 'admin-website.php', 'fields', true],
            ['Themes', 'admin-theme.php', 'theme', true],
            ['Seitenvorlagen', 'admin-templates.php', 'fields', true],
            ['Gestaltungsverlauf', 'admin-design-history.php', 'history', true],
            ['Weiterleitungen', 'admin-redirects.php', 'redirect', true],
            ['Plugins', 'admin-plugins.php', 'plugin', true],
            ['Website-Diagnose', 'admin-site-check.php', 'search', true],
            ['Website-Portfolio', 'admin-site-portfolio.php', 'overview', true],
            ['Rechner und Tabellen', 'admin-calculators.php', 'fields', true],
            ['Kontakt-Eingang', 'admin-contact.php', 'contact', true],
        ],
        'Verwaltung' => [
            ['Benutzer', 'admin.php#benutzer', 'users', true],
            ['Felddefinitionen', 'admin.php#felddefinitionen', 'fields', true],
            ['E-Mail', 'admin-mail-inbox.php', 'contact', true],
            ['Auditprotokoll', 'admin-audit.php', 'audit', true],
            ['Inhaltspakete importieren', 'admin-content-update.php', 'content', true],
            ['Nicht überführte Altentwürfe', 'admin-legacy-drafts.php', 'history', true],
            ['Sicherung und Wiederherstellung', 'admin-backup.php', 'audit', true],
        ],
    ];
    // Admins may inspect and configure an empty catalog without publishing any projects.
    if (is_file(ROOT . '/public/admin-projects.php') && !is_link(ROOT . '/public/admin-projects.php')) {
        $groups['Website'][] = ['Projektkatalog', 'admin-projects.php', 'overview', true];
    }
    if (is_file(ROOT . '/public/admin-git-editorial.php') && !is_link(ROOT . '/public/admin-git-editorial.php')) {
        $groups['Redaktion'][] = ['Git-Redaktion (optional)', 'admin-git-editorial.php', 'content', true];
    }
    // Maintenance access is only shown when its optional core endpoint is installed.
    if (is_file(ROOT . '/public/admin-mcp.php') && !is_link(ROOT . '/public/admin-mcp.php')) {
        $groups['Verwaltung'][] = ['MCP-Zugang', 'admin-mcp.php', 'rights', true];
    }
    if ($user['role_key'] === 'reviewer') {
        $groups = ['Prüfung' => [['Inhalte prüfen', 'admin-review.php', 'content', false]]];
    }
    $icons = [
        'overview' => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>',
        'content' => '<path d="M6 3h8l4 4v14H6zM14 3v5h4M9 12h6M9 16h6"/>',
        'media' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8" cy="9" r="1.5"/><path d="m4 18 5-5 3 3 4-5 4 6"/>',
        'tasks' => '<path d="M9 6h12M9 12h12M9 18h12M3 6l1 1 2-2M3 12l1 1 2-2M3 18l1 1 2-2"/>',
        'workshop' => '<path d="M4 20h16M6 17l8-8M12 5l3-2 4 4-2 3z"/>',
        'history' => '<path d="M3 12a9 9 0 1 0 3-6M3 4v5h5M12 7v5l3 2"/>',
        'theme' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 9v11"/>',
        'redirect' => '<path d="M4 7h13l-3-3M17 7l-3 3M20 17H7l3-3M7 17l3 3"/>',
        'plugin' => '<path d="M9 3h6v4h4v6h-4v4H9v-4H5V7h4z"/>',
        'search' => '<circle cx="10" cy="10" r="6"/><path d="m15 15 5 5"/>',
        'users' => '<circle cx="9" cy="8" r="3"/><path d="M3 20v-2a6 6 0 0 1 12 0v2M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 5"/>',
        'fields' => '<path d="M4 5h16M4 12h16M4 19h16M8 3v4M16 10v4M10 17v4"/>',
        'rights' => '<path d="M12 3 4 6v5c0 5 3 8 8 10 5-2 8-5 8-10V6zM9 12l2 2 4-4"/>',
        'contact' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
        'audit' => '<path d="M6 3h12v18H6zM9 8h6M9 12h6M9 16h4"/>',
    ];
    $script = basename(is_string($_SERVER['SCRIPT_NAME'] ?? null) ? $_SERVER['SCRIPT_NAME'] : '');
    $html = '';
    foreach ($groups as $heading => $items) {
        $links = '';
        $groupCurrent = false;
        foreach ($items as [$label, $href, $icon, $adminOnly]) {
            if ($adminOnly && $user['role_key'] !== 'admin') {
                continue;
            }
            $isMailPage = $href === 'admin-mail-inbox.php' && in_array($script, ['admin-mail-inbox.php','admin-mail.php','admin-mail-compose.php','admin-mail-settings.php','admin-rights.php'], true);
            $isContentPage = $href === 'admin-content.php' && in_array($script, ['admin.php','admin-content.php','admin-content-trash.php','admin-content-action.php','admin-content-bulk.php','admin-editor-saves.php'], true);
            $isDiagnosisPage = $href === 'admin-site-check.php' && in_array($script, ['admin-link-audit.php','admin-site-check.php','admin-performance.php','admin-background-jobs.php','admin-inventory.php'], true);
            $current = $script === $href || $isMailPage || $isContentPage || $isDiagnosisPage ? ' aria-current="page"' : '';
            $groupCurrent = $groupCurrent || $current !== '';
            $links .= '<li><a href="' . h($href) . '"' . $current . '>'
                . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" '
                . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $icons[$icon] . '</svg>'
                . '<span>' . h($label) . '</span></a></li>';
        }
        if ($links !== '') {
            $html .= '<div class="cms-nav-group" data-cms-tab="' . h($heading) . '"'
                . ($groupCurrent ? ' data-cms-tab-active' : '') . '><p>' . h($heading) . '</p><ul>' . $links . '</ul></div>';
        }
    }
    return $html;
}

/** Accessible page links: URL and history remain stable without JavaScript. */
function splitMailAdminTabs(string $active): void
{
    $tabs = ['inbox'=>['Posteingang','admin-mail-inbox.php'], 'compose'=>['Schreiben','admin-mail-compose.php'],
        'outbox'=>['Ausgang','admin-mail.php'], 'rights'=>['Rechteanfragen','admin-rights.php'],
        'settings'=>['Einstellungen','admin-mail-settings.php']];
    echo '<nav class="cms-tabs cms-page-tabs cms-mail-tabs" aria-label="E-Mail-Verwaltung">';
    foreach ($tabs as $id=>[$label,$href]) {
        if(function_exists('splitMailAccountUrl')&&$id!=='rights')$href=splitMailAccountUrl($href);
        if(function_exists('splitMailAccountId')&&$id==='rights'&&splitMailAccountId()!==SPLIT_MAIL_PRIMARY_ACCOUNT)$label.=' (Hauptkonto)';
        echo '<a href="' . h($href) . '"' . ($active === $id ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    echo '</nav>';
    if(function_exists('splitMailAccountNav'))splitMailAccountNav($active);
}

/** One diagnosis navigation, existing routes and their own permission/method/CSRF checks. */
function splitWebsiteDiagnosisTabs(string $active): void
{
    $tabs = [
        'website' => ['Öffentliche Website', 'admin-site-check.php'],
        'links' => ['Linkprüfung', 'admin-link-audit.php'],
        'inventory' => ['Bestandsvergleich', 'admin-inventory.php'],
        'host' => ['Hosting und Release', 'admin-performance.php'],
        'jobs' => ['Hintergrundprüfungen', 'admin-background-jobs.php'],
        'backup' => ['Sicherung und Wiederherstellung', 'admin-backup.php'],
    ];
    echo '<nav class="cms-tabs cms-page-tabs cms-diagnosis-tabs" aria-label="Website-Diagnose">';
    foreach ($tabs as $id => [$label, $href]) {
        if (!is_file(ROOT . '/public/' . $href) || is_link(ROOT . '/public/' . $href)) {
            continue;
        }
        echo '<a href="' . h($href) . '"' . ($active === $id ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    echo '</nav>';
}

/** Shared, non-overlapping information footer for both desktop and mobile administration. */
function splitAdminInformationFooter(array $site,array $user): string
{
    require_once __DIR__.'/split-cms-version.php';
    $links='<a class="cms-website-link" href="index.php"><span aria-hidden="true">↗</span> <span>Website ansehen</span></a>';
    if(($user['role_key']??null)==='admin' && is_file(ROOT.'/public/admin-site-check.php') && !is_link(ROOT.'/public/admin-site-check.php'))
        $links.='<a href="admin-site-check.php">Website-Diagnose</a>';
    return '<footer class="cms-admin-info" aria-label="CMS-Informationen"><div class="cms-info-site"><small>Aktuelle Website</small><strong>'
        .h($site['site_name']).'</strong></div>'.splitCmsVersionAdminBadge().'<div class="cms-info-links">'.$links.'</div></footer>';
}

function splitAdminHtmlStart(array $site, string $title, ?array $user): void
{
    $faviconHtml = '';
    try {
        $theme = splitThemeSelection();
        if ($theme !== null) {
            $value = splitThemeEffectiveSettings($theme)['favicon'] ?? '';
            if ($value !== '' && $value !== 'none') {
                $pages = str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:')
                    ? [] : splitPublishedPages();
                $url = splitThemeMediaUrl($value, $pages);
                if ($url !== null) { $faviconHtml = '<link rel="icon" href="' . h($url) . '">'; }
            }
        }
    } catch (Throwable $error) {
        // A missing theme asset must never prevent access to the administration.
        error_log('Favicon nicht verfügbar: ' . $error->getMessage());
    }
    echo '<!doctype html><html lang="' . h($site['language']) . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="color-scheme" content="light dark">'
        . '<title>' . h($title . ' · ' . $site['site_name']) . '</title>'
        . $faviconHtml . '<link rel="stylesheet" href="admin-assets.php?file=css">'
        . ($title === 'Themes' && $user !== null ? '<link rel="stylesheet" href="assets/admin-themes.css">' : '')
        . '<link rel="stylesheet" href="assets/ux-interactions.css"><script src="assets/ux-interactions.js" defer></script>'
        . '<script src="admin-assets.php?file=js" defer></script>'
        . ($user === null ? '' : '<script src="assets/admin-experience.js" defer></script>') . '</head>'
        . '<body class="cms-admin' . ($user === null ? ' cms-guest' : '') . '">'
        . '<a class="cms-skip" href="#inhalt">Zum Inhalt springen</a>';
    if ($user === null) {
        echo '<main id="inhalt" class="cms-login">';
        return;
    }
    $informationFooter=splitAdminInformationFooter($site,$user);
    $navigation = splitAdminNavigation($user);
    $reviewer = $user['role_key'] === 'reviewer';
    $overview = $reviewer ? 'admin-review.php' : 'admin-dashboard.php';
    $search = $reviewer ? 'admin-review.php' : 'admin-content.php';
    $notifications = '';
    if (!$reviewer) {
        try {
            $unread = splitWorkflowNotificationCount($site['site_id'], $user, true);
            $notifications = '<a class="cms-notifications-link" href="admin-workflow.php#benachrichtigungen">Prüfbenachrichtigungen'
                . ($unread > 0 ? ' (' . $unread . ' ungelesen)' : '') . '</a>';
        } catch (PDOException | SplitRuntimeException $error) {
            error_log('Redaktionsbenachrichtigungen nicht verfügbar: ' . $error->getMessage());
            $notifications = '<span role="alert">Benachrichtigungen nicht verfügbar</span>';
        }
    }
    echo '<div class="cms-shell"><aside class="cms-sidebar" aria-label="Seitenleiste">'
        . '<div class="cms-brand"><span class="cms-brand-logo">'
        . '<span class="cms-brand-mark" aria-hidden="true">H</span>'
        . '<button type="button" class="cms-sidebar-toggle" aria-label="Seitenleiste einklappen" '
        . 'aria-pressed="false" hidden><span class="cms-logo-letter" aria-hidden="true">H</span>'
        . '<span class="cms-logo-menu" aria-hidden="true">☰</span></button></span>'
        . '<a class="cms-brand-copy" href="' . $overview . '"><strong>Hybrid CMS</strong><small>'
        . ($reviewer ? 'Prüfung' : 'Redaktion') . '</small></a></div>'
        . '<nav class="cms-sidebar-nav" aria-label="Redaktionsnavigation" data-cms-tabs="Navigationsbereiche">' . $navigation . '</nav>'
        . $informationFooter
        . '</aside><div class="cms-frame"><header class="cms-topbar">'
        . '<details class="cms-mobile-menu"><summary>Menü</summary>'
        . '<div class="cms-mobile-menu-panel"><nav aria-label="Redaktionsnavigation mobil" data-cms-tabs="Navigationsbereiche">' . $navigation . '</nav>' . $informationFooter . '</div></details>'
        . '<div class="cms-breadcrumb"><span>Redaktion</span><strong>' . h($title) . '</strong></div>'
        . '<form class="cms-top-search" action="' . $search . '" method="get" role="search">'
        . '<label class="cms-visually-hidden" for="cms-top-search">Inhalte suchen</label>'
        . '<input id="cms-top-search" name="suche" maxlength="128" placeholder="Inhalte suchen">'
        . '<button>Suchen</button></form>'
        . $notifications . '<button type="button" class="cms-theme-toggle" hidden>Darstellung</button>'
        . '<details class="cms-user-menu"><summary>' . h($user['display_name']) . '</summary>'
        . '<div><span>' . ($user['role_key'] === 'admin' ? 'Administrator' : ($reviewer ? 'Prüfung' : 'Redaktion')) . '</span>'
        . '<label for="cms-experience">Bedienungsmodus</label><select hidden id="cms-experience" data-preference-key="' . h(hash('sha256',$site['site_id'].':'.$user['user_id'])) . '">'
        . '<option value="standard">Standard</option><option value="guided">Einsteiger: Schritt für Schritt</option><option value="expert">Experte: erweiterte Angaben</option></select>'
        . '<form method="post" action="logout.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<button>Abmelden</button></form></div></details></header>'
        . '<main id="inhalt" class="cms-main"><p hidden data-cms-guidance role="note">Einsteigermodus: Nutzen Sie zuerst die empfohlenen Standardwerte und die klar benannten Schritte. Technische Details lassen sich bei Bedarf jederzeit aufklappen. Speichern oder veröffentlichen erfolgt nur nach Ihrer Auswahl.</p>';
}
