<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-overview.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-editorial-workflow.php';
require_once dirname(__DIR__) . '/core/app/split-page-metrics.php';
require_once dirname(__DIR__) . '/core/app/split-rights-requests.php';
require_once dirname(__DIR__) . '/core/app/split-legacy-drafts.php';
require_once dirname(__DIR__) . '/core/app/split-audit-log.php';
function splitDashboardKpi(string $label, string|int $value, string $detail, ?string $href = null): string
{
    $inner='<span>'.h($label).'</span><strong>'.h((string)$value).'</strong><small>'.h($detail).'</small>';
    return $href===null?'<article>'.$inner.'</article>':'<article class="dashboard-kpi-clickable"><a class="dashboard-kpi-link" href="'.h($href).'">'.$inner.'</a></article>';
}

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (!in_array($user['role_key'], ['admin', 'editor', 'reviewer'], true)) {
        http_response_code(403);
        exit('Dieser Bereich ist nicht freigegeben.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $allowedCards = splitDashboardCards($user['role_key']);
    if ($method === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? null;
        if ($action === 'preferences') {
            splitDashboardSavePreferences($site['site_id'], $user['user_id'], $allowedCards,
                $_POST['position'] ?? null, $_POST['visible'] ?? []);
        } elseif ($action === 'reset_preferences') {
            splitDashboardResetPreferences($site['site_id'], $user['user_id']);
        } elseif ($action === 'role_preferences') {
            $role = $_POST['role'] ?? null;
            if (!is_string($role)) {
                throw new InvalidArgumentException('Die Rolle für die Dashboard-Vorgabe ist ungültig.');
            }
            splitDashboardSaveRolePreferences($site['site_id'], $user['user_id'], $role,
                $_POST['position'] ?? null, $_POST['visible'] ?? []);
        } else {
            throw new InvalidArgumentException('Die Dashboard-Aktion ist ungültig.');
        }
        redirect('admin-dashboard.php?preferences=saved');
    }
    $workflowAvailable = true;
    $workflowIssue = null;
    $roleDefaults = [];
    try {
        $preferences = splitDashboardPreferences($site['site_id'], $user['user_id'], $user['role_key'], $allowedCards);
        $queue = splitWorkflowQueue($site['site_id'], $user, 5);
        $queueCount = splitWorkflowQueueCount($site['site_id'], $user);
        $assignedCount = $user['role_key'] === 'admin'
            ? splitWorkflowQueueCount($site['site_id'], $user, true) : null;
        if ($user['role_key'] === 'admin') {
            foreach (['admin', 'editor'] as $role) {
                $roleDefaults[$role] = splitDashboardRolePreferences($site['site_id'], $role, splitDashboardCards($role));
            }
        }
    } catch (PDOException | SplitRuntimeException | JsonException $error) {
        error_log('Dashboard-Redaktionsablauf nicht verfügbar: ' . $error->getMessage());
        $workflowAvailable = false;
        if ($user['role_key'] === 'admin') {
            $workflowIssue = splitWorkflowDiagnostic($error);
        }
        $preferences = ['order' => array_keys($allowedCards), 'visible' => array_keys($allowedCards)];
        $queue = [];
        $queueCount = null;
        $assignedCount = null;
    }
    $cms = splitCmsDatabase();
    $content = splitContentDatabase();
    $counts = $content->prepare(
        'SELECT ' . splitOverviewStatusExpression() . ' AS lifecycle, COUNT(*) AS amount '
        . 'FROM (SELECT site_id, content_id, MAX(version_no) AS latest_version FROM content_versions '
        . 'WHERE site_id = :site GROUP BY site_id, content_id) latest '
        . 'JOIN content_versions v ON v.site_id = latest.site_id AND v.content_id = latest.content_id '
        . 'AND v.version_no = latest.latest_version JOIN content_items i ON i.site_id = v.site_id '
        . 'AND i.content_id = v.content_id AND i.deleted_at IS NULL GROUP BY 1'
    );
    $counts->execute(['site' => $site['site_id']]);
    $totals = array_fill_keys(['draft', 'scheduled', 'published', 'archived'], 0);
    foreach ($counts->fetchAll() as $row) {
        $totals[$row['lifecycle']] = (int) $row['amount'];
    }
    $publicContent = splitDashboardPublicContent($content, $site['site_id']);
    $publicListed = count(array_filter($publicContent, static fn(array $p): bool => !(bool) $p['unlisted']));
    $publicUnlisted = count($publicContent) - $publicListed;
    // The historic corpus is evidence of a finished migration, not an ordinary draft backlog.
    // Count only unresolved entries according to the same evidence classification as the migration screen.
    $pendingDrafts = null;
    if ($user['role_key'] === 'admin') {
        try {
            $draftQuery = $content->prepare(splitLegacyDraftClassificationSql() . " SELECT COUNT(*) FROM classified WHERE review_group='open'");
            $draftQuery->execute(['site_id' => $site['site_id']]);
            $pendingDrafts = (int) $draftQuery->fetchColumn();
        } catch (PDOException $error) {
            // Missing historical migration data is not a fabricated work item.
        }
    }
    $metricsDays = ($_GET['metrics_days'] ?? null) === '7' ? 7 : 30;
    $metrics = $user['role_key'] === 'admin' && in_array('metrics', $preferences['visible'], true)
        ? splitDashboardPageMetrics($site['site_id'], $publicContent, $metricsDays) : null;
    $recent = [];
    $scheduled = [];
    $names = [];
    if ($user['role_key'] !== 'reviewer') {
        $query = $content->prepare(
            'SELECT v.content_id, v.version_id, v.title, ' . splitOverviewStatusExpression() . ' AS lifecycle, v.version_no, m.changed_at '
            . 'FROM (SELECT site_id, content_id, MAX(version_no) AS latest_version FROM content_versions '
            . 'WHERE site_id = :site GROUP BY site_id, content_id) latest '
            . 'JOIN content_versions v ON v.site_id = latest.site_id AND v.content_id = latest.content_id '
            . 'AND v.version_no = latest.latest_version JOIN content_items i ON i.site_id = v.site_id '
            . 'AND i.content_id = v.content_id AND i.deleted_at IS NULL '
            . 'JOIN (SELECT content_id, MAX(created_at) AS changed_at FROM content_versions '
            . 'WHERE site_id = :site_mine AND created_by = :actor GROUP BY content_id) m ON m.content_id = v.content_id '
            . 'ORDER BY m.changed_at DESC, v.content_id ASC LIMIT 5'
        );
        $query->execute(['site_mine' => $site['site_id'], 'actor' => $user['user_id'], 'site' => $site['site_id']]);
        $recent = $query->fetchAll();
        $query = $content->prepare(
            'SELECT p.scheduled_at, v.title, v.content_id, v.created_by, v.language FROM content_publications p '
            . 'JOIN content_versions v ON v.site_id = p.site_id AND v.version_id = p.version_id '
            . 'AND v.content_id = p.content_id AND v.lifecycle = :published '
            . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id AND i.deleted_at IS NULL '
            . 'WHERE p.site_id = :site AND p.published_at IS NULL AND p.scheduled_at > :now '
            . 'AND p.scheduled_at <= :end AND (p.expires_at IS NULL OR p.expires_at > p.scheduled_at) '
            . ($user['role_key'] === 'editor' ? 'AND v.created_by = :actor ' : '')
            . 'ORDER BY p.scheduled_at, p.content_id, p.version_id LIMIT 20'
        );
        $now = time();
        $scheduleParams = ['site' => $site['site_id'], 'published' => 'published',
            'now' => gmdate('Y-m-d\TH:i:s\Z', $now), 'end' => gmdate('Y-m-d\TH:i:s\Z', $now + 7 * 86400)];
        if ($user['role_key'] === 'editor') {
            $scheduleParams['actor'] = $user['user_id'];
        }
        $query->execute($scheduleParams);
        $scheduled = $query->fetchAll();
        if ($scheduled !== []) {
            $names = splitOverviewUserNames($cms, $site['site_id']);
        }
    }
    $tasks = [];
    $events = [];
    $syncStatus = null;
    if ($user['role_key'] === 'admin') {
        $query = $content->prepare(
            'SELECT t.task_id, t.content_id, t.field_key, t.status, v.title, COUNT(*) OVER() AS total '
            . 'FROM editorial_tasks t '
            . 'LEFT JOIN content_items i ON i.site_id = t.site_id AND i.content_id = t.content_id AND i.deleted_at IS NULL '
            . 'LEFT JOIN content_versions v ON v.site_id = i.site_id AND v.content_id = i.content_id '
            . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
            . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) '
            . "WHERE t.site_id = :site AND t.assigned_to = :actor AND t.status IN ('pending', 'in_progress') "
            . "AND t.task_type = 'complete_field' ORDER BY t.created_at, t.task_id LIMIT 8"
        );
        $query->execute(['site' => $site['site_id'], 'actor' => $user['user_id']]);
        $tasks = $query->fetchAll();
        $query = $cms->prepare(
            'SELECT e.event_id, e.action, e.created_at, u.display_name FROM cms_audit_events e LEFT JOIN cms_users u '
            . 'ON u.site_id = e.site_id AND u.user_id = e.actor_id WHERE e.site_id = :site '
            . 'ORDER BY e.created_at DESC, e.event_id DESC LIMIT 10'
        );
        $query->execute(['site' => $site['site_id']]);
        $events = $query->fetchAll();
        $query = $cms->prepare('SELECT sync_status FROM cms_instance WHERE site_id = :site');
        $query->execute(['site' => $site['site_id']]);
        $syncStatus = $query->fetchColumn();
    }
    if ($queue !== [] && $names === []) {
        $names = splitOverviewUserNames($cms, $site['site_id']);
    }
    splitHtmlStart($site, 'Dashboard', true);
    $hour = (int) date('G');
    $greeting = $hour < 10 ? 'Guten Morgen' : ($hour < 18 ? 'Guten Tag' : 'Guten Abend');
    $roleLabel = $user['role_key'] === 'admin' ? 'Administration' : 'Redaktion';
    echo '<header class="cms-content-header cms-dashboard-header"><div><h1>Dashboard</h1><p>'
        . h($greeting) . ', ' . h($user['display_name']) . ' · <span class="cms-content-status">'
        . h($roleLabel) . '</span></p><p><time datetime="' . h(date('Y-m-d')) . '">'
        . h(date('d.m.Y')) . '</time></p></div>';
    if ($user['role_key'] !== 'reviewer') {
        echo '<a class="cms-action-link" href="admin.php#neuer-entwurf">Neuer Entwurf</a>';
    }
    echo '</header>';
    echo '<section class="dashboard-overview" aria-label="Aktuelle Kennzahlen">'
        . splitDashboardKpi('Öffentlich gelistet', $publicListed,
            'Öffentliche Übersicht öffnen' . ($publicUnlisted > 0 ? ' · zusätzlich ' . $publicUnlisted . ' nur Direktlink' : ''), 'index.php?ansicht=alle')
        . splitDashboardKpi('Entwürfe', $totals['draft'], 'Offene Fassungen anzeigen', $user['role_key'] !== 'reviewer' ? 'admin-content.php?status=draft' : null)
        . splitDashboardKpi('Geplant', $totals['scheduled'], 'Fassungen mit Termin', $user['role_key'] !== 'reviewer' ? 'admin-content.php?status=scheduled' : null)
        . splitDashboardKpi('Prüfanfragen', $queueCount ?? '–', $queueCount === null ? 'Derzeit nicht verfügbar' : 'Offene Entscheidungen prüfen',
            $queueCount === null ? null : ($user['role_key'] === 'reviewer' ? 'admin-review.php' : 'admin-workflow.php'));
    if ($pendingDrafts !== null && $pendingDrafts > 0) {
        echo splitDashboardKpi('Altimport zu prüfen', $pendingDrafts, 'Offene Altentwürfe klären', 'admin-legacy-drafts.php?status=open');
    }
    echo '</section><p><small>Stand beim Laden: <time datetime="' . h(gmdate('Y-m-d\TH:i:s\Z')) . '">' . h(gmdate('d.m.Y H:i'))
        . ' UTC</time> · Direkt aus der aktuellen Datenbank. <a href="admin-dashboard.php">Aktualisieren</a></small></p>';
    if (($_GET['preferences'] ?? null) === 'saved') {
        echo '<p role="status">Dashboard-Einstellungen gespeichert.</p>';
    }
    if (!$workflowAvailable) {
        echo '<p role="alert">Prüfanfragen und Dashboard-Einstellungen sind nicht verfügbar. '
            . 'Die Karten werden in der Standardreihenfolge angezeigt. <a href="admin-dashboard.php">Erneut laden</a></p>';
        if ($workflowIssue !== null) {
            echo '<section class="cms-dashboard-card" aria-label="Workflow-Diagnose"><h3>Workflow-Diagnose (Administration)</h3>'
                . '<p><strong>Fehlerklasse:</strong> <code>' . h($workflowIssue['code']) . '</code></p>'
                . '<p><strong>Datenbankschema:</strong> ' . h($workflowIssue['version'] === null ? 'Nicht lesbar' : (string) $workflowIssue['version'])
                . ' · <strong>Core erwartet:</strong> ' . (int) $workflowIssue['expected'] . '</p>'
                . '<p>' . h($workflowIssue['message']) . '</p><p><strong>Nächster Schritt:</strong> ' . h($workflowIssue['action'])
                . '</p><p><a href="admin-dashboard.php">Diagnose erneut prüfen</a></p></section>';
        }
    }
    if ($user['role_key'] === 'admin' && in_array($syncStatus, ['failed', 'error'], true)) {
        echo '<p role="alert"><strong>Systemhinweise:</strong> Der Synchronisationsstatus meldet einen Fehler. '
            . '<a href="admin-audit.php">Auditprotokoll prüfen</a></p>';
    }
    $cards = [];
    if ($user['role_key'] === 'admin') {
        ob_start();
        echo '<article class="cms-dashboard-card"><h3>Meine Feldaufgaben'
            . ($tasks === [] ? '' : ' (' . (int) $tasks[0]['total'] . ')') . '</h3>';
        if ($tasks === []) {
            echo '<p>Keine zugewiesenen offenen Feldaufgaben.</p>';
        } else {
            echo '<ul class="cms-dashboard-items">';
            foreach ($tasks as $task) {
                echo '<li>';
                if ($task['title'] !== null && is_string($task['content_id'])) {
                    echo '<a href="admin.php?bearbeiten=' . rawurlencode($task['content_id']) . '">'
                        . h($task['title']) . '</a>';
                } else {
                    echo 'Inhalt nicht verfügbar';
                }
                echo ' · ' . h($task['field_key'] ?? 'Feldaufgabe') . ' · '
                    . ($task['status'] === 'pending' ? 'Offen' : 'In Bearbeitung') . '</li>';
            }
            echo '</ul>';
        }
        echo '<p><a href="admin-tasks.php">Alle Feldaufgaben öffnen</a></p></article>';
        $cards['tasks'] = ob_get_clean();
    }
    ob_start();
    echo '<article class="cms-dashboard-card"><h3>'
        . ($user['role_key'] === 'admin' ? 'Freigabe-Queue' : 'Meine Prüfanfragen')
        . ($queueCount === null ? '' : ' (' . $queueCount . ')')
        . '</h3><p>Prüfentscheidungen veröffentlichen nichts. '
        . ($site['require_review_before_publish']
            ? 'Die aktuelle Fassung muss vor Veröffentlichung freigegeben sein.'
            : 'Eine Freigabe vor Veröffentlichung ist derzeit nicht verpflichtend.') . '</p>';
    if (!$workflowAvailable) {
        echo '<p>Die Prüfliste konnte nicht geladen werden.</p>';
    } elseif ($queue === []) {
        echo '<p>Keine offenen Prüfanfragen.</p>';
    } else {
        echo '<ul class="cms-dashboard-items">';
        foreach ($queue as $review) {
            $stale = $review['deleted_at'] !== null || $review['latest_id'] !== $review['version_id']
                || $review['title'] === null || $review['lifecycle'] !== 'draft';
            echo '<li>';
            if ($stale) {
                echo h($review['title'] ?? 'Inhalt nicht verfügbar') . ' · Fassung nicht mehr aktuell';
            } else {
                echo '<a href="preview.php?inhalt=' . rawurlencode($review['content_id']) . '&amp;fassung='
                    . rawurlencode($review['version_id']) . '">' . h($review['title']) . '</a>';
            }
            echo ' · ' . h($names[$review['requested_by']] ?? 'Unbekannt') . ' · '
                . splitWorkflowWait($review['requested_at']);
            echo splitWorkflowActionForms($review, $user, $stale, false);
            echo '</li>';
        }
        echo '</ul>';
    }
    if ($assignedCount !== null) {
        echo '<p><a href="admin-workflow.php?assigned=1">Mir zugewiesene Prüfungen (' . $assignedCount . ')</a></p>';
    }
    echo '<p><a href="admin-workflow.php">Prüfanfragen und Entscheidungen öffnen</a></p></article>';
    $cards['queue'] = ob_get_clean();
    if ($user['role_key'] !== 'reviewer') {
        ob_start();
        echo '<article class="cms-dashboard-card"><h3>Zuletzt von mir bearbeitet</h3>'
            . '<p>Aktueller Titel und Status; Zeitpunkt meiner letzten gespeicherten Fassung.</p>';
        if ($recent === []) {
            echo '<p>Keine eigenen gespeicherten Bearbeitungen gefunden.</p>';
        } else {
            echo '<ul class="cms-dashboard-items">';
            foreach ($recent as $item) {
                echo '<li><a href="admin.php?bearbeiten=' . rawurlencode($item['content_id']) . '">'
                    . h($item['title']) . '</a> · ' . splitOverviewBadge($item['lifecycle'])
                    . ' · ' . splitOverviewTime($item['changed_at']) . '</li>';
            }
            echo '</ul>';
        }
        echo '<p><a href="admin-content.php?meine=1">Meine letzten Fassungen anzeigen</a></p></article>';
        $cards['recent'] = ob_get_clean();
    }
    ob_start();
    echo '<article class="cms-dashboard-card"><h3>Schnellzugriff</h3><p><a href="admin-content.php">Inhaltsliste öffnen</a>';
    if ($user['role_key'] !== 'reviewer') {
        echo ' · <a href="admin.php">Zur Redaktion</a> · <a href="admin-media.php">Medienkatalog öffnen</a>'
            . ' · <a href="admin-media.php?alt=missing">Medien ohne Alternativtext prüfen</a>';
    }
    if ($user['role_key'] === 'admin') {
        echo ' · <a href="admin-mail-inbox.php">E-Mail-Eingang öffnen</a>';
    }
    echo '</p></article>';
    $cards['quick'] = ob_get_clean();
    if ($user['role_key'] !== 'reviewer') {
        ob_start();
        echo '<article class="cms-dashboard-card"><h3>Gespeicherte Veröffentlichungstermine</h3>'
            . '<p>Die nächsten sieben Tage'
            . ($user['role_key'] === 'editor' ? '; angezeigt werden von Ihnen gespeicherte Fassungen' : '')
            . '. Termine können im Editor angelegt und im Kalender zurückgenommen werden.</p>';
        if ($scheduled === []) {
            echo '<p>Keine gespeicherten Termine in diesem Zeitraum.</p>';
        } else {
            echo '<ul>';
            foreach ($scheduled as $item) {
                $timestamp = strtotime($item['scheduled_at']);
                $when = $timestamp === false ? $item['scheduled_at'] : date('d.m.Y H:i T', $timestamp);
                echo '<li><a href="admin.php?bearbeiten=' . rawurlencode($item['content_id']) . '">'
                    . h($item['title']) . '</a> · <time datetime="' . h($item['scheduled_at']) . '">'
                    . h($when) . '</time> · ' . h($item['language']) . ' · Fassung gespeichert von '
                    . h($names[$item['created_by']] ?? 'Unbekannt') . '</li>';
            }
            echo '</ul>';
        }
        echo '<p><a href="admin-calendar.php">Redaktionskalender öffnen</a></p></article>';
        $cards['schedule'] = ob_get_clean();
    }
    ob_start();
    echo '<article class="cms-dashboard-card"><h3>Fassungsstatus</h3>'
        . '<p>Gezählt wird die neueste gespeicherte Fassung pro Inhalt; ältere Veröffentlichungen können weiter öffentlich sein.</p>'
        . '<ul class="cms-dashboard-counts">';
    foreach ($totals as $status => $total) {
        echo '<li><a href="admin-content.php?status=' . rawurlencode($status) . '">'
            . splitOverviewBadge($status) . '<strong>' . $total . '</strong><span>Inhalte anzeigen</span></a></li>';
    }
    echo '</ul></article>';
    $cards['status'] = ob_get_clean();
    if ($user['role_key'] === 'admin') {
        ob_start();
        echo '<article class="cms-dashboard-card"><h3>Letzte Aktivitäten</h3>';
        if ($events === []) {
            echo '<p>Keine protokollierten Aktivitäten.</p>';
        } else {
            echo '<ul class="cms-dashboard-items">';
            foreach ($events as $event) {
                echo '<li>' . h($event['display_name'] ?? 'System / unbekannt') . ' · '
                    . '<a href="admin-audit.php?event=' . rawurlencode($event['event_id']) . '">' . h(splitAuditActionLabel($event['action'])) . '</a> · ' . splitOverviewTime($event['created_at']) . '</li>';
            }
            echo '</ul>';
        }
        echo '<p><a href="admin-audit.php">Auditprotokoll öffnen</a></p>';
        echo '</article>';
        $cards['activity'] = ob_get_clean();
    }
    if ($metrics !== null) {
        ob_start();
        echo '<article class="cms-dashboard-card" aria-label="Seitenaufrufe"><h3>Seitenaufrufe</h3>';
        if ($metrics['status'] === 'ready') {
            echo '<div class="cms-dashboard-metrics-summary" aria-label="Zeitraum der Rangliste">';
            foreach ([7,30] as $days) {
                echo '<a href="admin-dashboard.php?metrics_days=' . $days . '"' . ($metricsDays === $days ? ' aria-current="page"' : '')
                    . '><span>Letzte ' . $days . ' Tage</span><strong>' . (int)$metrics['periods'][$days] . '</strong><small>Aufrufe</small></a>';
            }
            echo '</div><h4>Top-Beiträge · ' . $metricsDays . ' Tage</h4>';
            if ($metrics['top_posts'] === []) {
                echo '<p>Keine erfassten Aufrufe aktuell gelisteter Beiträge in diesem Zeitraum.</p>';
            } else {
                echo '<ol class="cms-dashboard-items cms-dashboard-metrics-top">';
                foreach ($metrics['top_posts'] as $item) {
                    echo '<li><a href="index.php?seite=' . rawurlencode($item['slug']) . '">' . h($item['title']) . '</a><strong>' . (int)$item['hits'] . '</strong></li>';
                }
                echo '</ol>';
            }
            echo '<p><small>Erfassung seit ' . h($metrics['first_day']) . ', zuletzt ' . h($metrics['last_day']) . ' (UTC). '
                . 'Zeitfenster können bei neuer Erfassung noch unvollständig sein.</small></p>';
        } else {
            echo '<p>' . h(match ($metrics['status']) {
                'disabled' => 'Die lokale Erfassung ist deaktiviert.',
                'empty' => 'Noch keine Seitenaufrufe erfasst.',
                default => 'Statistik derzeit nicht verfügbar.',
            }) . '</p>';
        }
        echo '<p><small>Aggregierte Inhaltsaufrufe, keine Besucherprofile, IP-Adressen oder Cookies; wiederholte Aufrufe und Bots können enthalten sein. Keine rückwirkenden Schätzungen.</small></p></article>';
        $cards['metrics'] = ob_get_clean();
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Dashboard">'
        . '<section data-cms-tab="Arbeitsvorrat" data-cms-tab-active><h2>Arbeitsvorrat</h2>'
        . '<div class="cms-dashboard-grid">';
    foreach ($preferences['order'] as $key) {
        if (in_array($key, $preferences['visible'], true) && isset($cards[$key])) {
            echo $cards[$key];
        }
    }
    if ($user['role_key'] === 'admin') {
        echo '<article class="cms-dashboard-card"><h3>Rechteanfragen</h3>';
        try {
            $rights = splitRightsSummary(splitRightsRead());
            echo '<p>' . (int)$rights['total'] . ' Anfragen · ' . (int)$rights['pending']
                . ' offen · ' . (int)$rights['requested'] . ' angefragt · ' . (int)$rights['due'] . ' fällig.</p>';
        } catch (Throwable $rightsError) {
            echo '<p role="alert">Rechteanfragen konnten derzeit nicht gelesen werden.</p>';
        }
        echo '<p><a href="admin-rights.php">Rechteanfragen verwalten</a> · '
            . '<a href="admin-rights.php?create=1#new-rights">Neue Anfrage</a></p></article>';
    }
    echo '</div></section><section data-cms-tab="Anpassen"><h2>Dashboard anpassen</h2>';
    if (!$workflowAvailable) {
        echo '<p role="alert">Die Einstellungen können derzeit nicht geladen oder gespeichert werden.</p>';
    } else {
        echo '<p>Sichtbarkeit und Reihenfolge gelten für Ihr Benutzerkonto. Systemfehler bleiben sichtbar.</p>'
            . '<form method="post" action="admin-dashboard.php"><input type="hidden" name="csrf" value="' . h(csrfToken())
            . '"><input type="hidden" name="action" value="preferences">';
        $renderPreferenceFields = static function (array $values, array $allowed): void {
            foreach ($values['order'] as $index => $key) {
                echo '<fieldset><legend>' . h($allowed[$key]) . '</legend>'
                    . '<label><input type="checkbox" name="visible[]" value="' . h($key) . '"'
                    . (in_array($key, $values['visible'], true) ? ' checked' : '') . '> Anzeigen</label>'
                    . '<label>Position <select name="position[' . h($key) . ']">';
                for ($position = 1; $position <= count($allowed); $position++) {
                    echo '<option value="' . $position . '"' . ($position === $index + 1 ? ' selected' : '')
                        . '>' . $position . '</option>';
                }
                echo '</select></label></fieldset>';
            }
        };
        $renderPreferenceFields($preferences, $allowedCards);
        echo '<button>Dashboard-Einstellungen speichern</button></form>'
            . '<form method="post" action="admin-dashboard.php"><input type="hidden" name="csrf" value="' . h(csrfToken())
            . '"><button name="action" value="reset_preferences">Auf Rollenvorgabe zurücksetzen</button></form>';
        if ($user['role_key'] === 'admin') {
            echo '<h3>Organisationsvorgaben</h3><p>Diese Vorgaben gelten für Konten ohne eigene Einstellungen.</p>';
            foreach (['admin' => 'Administration', 'editor' => 'Redaktion'] as $role => $label) {
                $roleCards = splitDashboardCards($role);
                echo '<details><summary>' . h($label) . '</summary><form method="post" action="admin-dashboard.php">'
                    . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                    . '<input type="hidden" name="action" value="role_preferences">'
                    . '<input type="hidden" name="role" value="' . h($role) . '">';
                $renderPreferenceFields($roleDefaults[$role], $roleCards);
                echo '<button>Rollenvorgabe speichern</button></form></details>';
            }
        }
    }
    echo '</section></div>';
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit(h($error->getMessage()));
} catch (Throwable $error) {
    splitHttpError($error);
}
