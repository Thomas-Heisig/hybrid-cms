<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-overview.php';
require_once dirname(__DIR__) . '/core/app/split-editorial-workflow.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (!in_array($user['role_key'], ['admin', 'editor'], true)) {
        http_response_code(403);
        exit('Dieser Bereich ist nicht freigegeben.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    if ($method === 'POST') {
        checkCsrf();
        $action = $_POST['action'] ?? null;
        if ($action === 'request') {
            $content = $_POST['content'] ?? null;
            $version = $_POST['version'] ?? null;
            $assignee = $_POST['assignee'] ?? '';
            if (!is_string($content) || !is_string($version) || !is_string($assignee)) {
                throw new InvalidArgumentException('Inhalt oder Fassung ist ungültig.');
            }
            splitWorkflowRequest($site['site_id'], $content, $version, $user['user_id'], $assignee === '' ? null : $assignee);
        } elseif (in_array($action, ['approved', 'changes_requested', 'withdrawn'], true)) {
            $id = $_POST['review'] ?? null;
            $comment = $_POST['comment'] ?? '';
            if (!is_string($id) || !is_string($comment)) {
                throw new InvalidArgumentException('Prüfentscheidung oder Kommentar ist ungültig.');
            }
            splitWorkflowDecide($site['site_id'], $id, $action, $comment, $user);
        } elseif ($action === 'read') {
            $id = $_POST['notification'] ?? null;
            if (!is_string($id)) {
                throw new InvalidArgumentException('Die Benachrichtigung ist ungültig.');
            }
            splitWorkflowMarkRead($site['site_id'], $user, $id);
        } else {
            throw new InvalidArgumentException('Die Aktion ist ungültig.');
        }
        redirect('admin-workflow.php' . ($action === 'read' ? '#benachrichtigungen' : ''));
    }
    $page = $_GET['page'] ?? '1';
    if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1) {
        throw new InvalidArgumentException('Die Seitennummer ist ungültig.');
    }
    $notificationPage = $_GET['notification_page'] ?? '1';
    $historyPage = $_GET['history_page'] ?? '1';
    if (!is_string($notificationPage) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $notificationPage) !== 1
        || !is_string($historyPage) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $historyPage) !== 1) {
        throw new InvalidArgumentException('Die Seitennummer ist ungültig.');
    }
    $content = $_GET['content'] ?? '';
    $version = $_GET['version'] ?? '';
    if (!is_string($content) || !is_string($version)
        || (($content !== '' || $version !== '') && (!splitWorkflowId($content) || !splitWorkflowId($version)))) {
        throw new InvalidArgumentException('Inhalt oder Fassung ist ungültig.');
    }
    $assigned = $_GET['assigned'] ?? '';
    if (!is_string($assigned) || !in_array($assigned, ['', '1'], true)
        || ($assigned === '1' && $user['role_key'] !== 'admin')) {
        throw new InvalidArgumentException('Der Filter für zugewiesene Prüfungen ist ungültig.');
    }
    $onlyAssigned = $assigned === '1';
    $queue = splitWorkflowQueue($site['site_id'], $user, 50, ((int) $page - 1) * 50, $onlyAssigned);
    $count = splitWorkflowQueueCount($site['site_id'], $user, $onlyAssigned);
    $notifications = splitWorkflowNotifications($site['site_id'], $user, 50, ((int) $notificationPage - 1) * 50);
    $notificationCount = splitWorkflowNotificationCount($site['site_id'], $user);
    $history = splitWorkflowHistory($site['site_id'], $user, ((int) $historyPage - 1) * 50);
    $historyCount = splitWorkflowHistoryCount($site['site_id'], $user);
    $names = splitOverviewUserNames(splitCmsDatabase(), $site['site_id']);
    $token = h(csrfToken());
    $selectedReview = $_GET['review'] ?? '';
    if (!is_string($selectedReview)) {
        throw new InvalidArgumentException('Die Prüfanfrage ist ungültig.');
    }
    $detail = $selectedReview === '' ? null : splitWorkflowReview($site['site_id'], $user, $selectedReview);
    if ($selectedReview !== '' && $detail === null) {
        http_response_code(404);
        exit('Die Prüfanfrage wurde nicht gefunden.');
    }
    $candidate = null;
    if ($content !== '') {
        $query = splitContentDatabase()->prepare('SELECT v.title, v.version_no FROM content_versions v '
            . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
            . 'WHERE v.site_id = :site AND v.content_id = :content AND v.version_id = :version '
            . 'AND i.deleted_at IS NULL');
        $query->execute(['site' => $site['site_id'], 'content' => $content, 'version' => $version]);
        $candidate = $query->fetch();
        if (!is_array($candidate)) {
            throw new InvalidArgumentException('Die Fassung wurde nicht gefunden.');
        }
    }
    splitHtmlStart($site, 'Prüfungen und Benachrichtigungen', true);
    echo '<header class="workflow-page-header"><div><h1>Prüfungen und Benachrichtigungen</h1>'
        . '<p>Offene Freigaben, Entscheidungen und Benachrichtigungen zentral verwalten.</p></div>'
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></header>'
        . '<section class="workflow-stats" aria-label="Prüfübersicht">'
        . '<article><span>Offene Prüfungen</span><strong>' . $count . '</strong></article>'
        . '<article><span>Benachrichtigungen</span><strong>' . $notificationCount . '</strong></article>'
        . '<article><span>Abgeschlossene</span><strong>' . $historyCount . '</strong></article>'
        . '<article><span>Freigabepflicht</span><strong>' . ($site['require_review_before_publish'] ? 'Aktiv' : 'Aus') . '</strong></article>'
        . '</section>'
        . '<div class="workflow-info"><strong>Prüfhinweis</strong><p>Eine Prüfentscheidung bezieht sich auf die '
        . 'angefragte gespeicherte Fassung und veröffentlicht nichts. '
        . ($site['require_review_before_publish']
            ? 'Vor der Veröffentlichung ist die Freigabe der aktuellen Fassung erforderlich.'
            : 'Eine Freigabe vor Veröffentlichung ist derzeit nicht verpflichtend.')
        . ($site['require_separate_reviewer']
            ? ' Die Freigabe muss durch eine andere Person als Erstellung und Prüfanfrage erfolgen.' : '') . '</p></div>';
    $labels = ['requested' => 'Prüfung angefragt', 'assigned' => 'Prüfung zugewiesen', 'mentioned' => 'In Prüfung erwähnt',
        'pending' => 'Prüfung ausstehend', 'approved' => 'Fassung freigegeben',
        'changes_requested' => 'Änderungen angefordert', 'withdrawn' => 'Prüfung zurückgezogen'];
    if ($detail !== null) {
        echo '<section id="ausgewaehlte-pruefung"><h2>Prüfanfrage</h2><p>'
            . h($detail['title'] ?? 'Inhalt nicht verfügbar') . ' · ' . h($labels[$detail['status']])
            . ($detail['version_no'] === null ? '' : ' · Fassung ' . (int) $detail['version_no'])
            . ($detail['assigned_to'] === null ? '' : ' · Zugewiesen an ' . h($names[$detail['assigned_to']] ?? 'Unbekannt')) . '</p>';
        if ($detail['title'] !== null) {
            echo '<p><a href="preview.php?inhalt=' . rawurlencode($detail['content_id']) . '&amp;fassung='
                . rawurlencode($detail['version_id']) . '">Angefragte Fassung ansehen</a></p>';
        }
        if ($detail['comment'] !== '') {
            echo '<p>' . nl2br(h($detail['comment'])) . '</p>';
        }
        if ($detail['status'] === 'pending') {
            $stale = $detail['title'] === null || $detail['latest_id'] !== $detail['version_id']
                || $detail['lifecycle'] !== 'draft';
            if ($stale) {
                echo '<p role="alert">Diese Fassung ist nicht mehr aktuell oder der Inhalt ist nicht verfügbar.</p>';
            }
            echo splitWorkflowActionForms($detail, $user, $stale);
        }
        echo '<p><a href="admin-workflow.php">Zur Prüfliste</a></p></section>';
    }
    if ($candidate !== null) {
        $adminQuery = splitCmsDatabase()->prepare("SELECT DISTINCT u.user_id, u.display_name FROM cms_users u "
            . "JOIN cms_user_roles r ON r.site_id = u.site_id AND r.user_id = u.user_id "
            . "WHERE u.site_id = :site AND u.status = 'active' AND r.role_key = 'admin' "
            . "ORDER BY u.display_name, u.user_id");
        $adminQuery->execute(['site' => $site['site_id']]);
        echo '<section><h2>Prüfung anfragen</h2><p>' . h($candidate['title']) . ' · Fassung '
            . (int) $candidate['version_no'] . '</p><form method="post" action="admin-workflow.php">'
            . '<input type="hidden" name="csrf" value="' . $token . '"><input type="hidden" name="action" value="request">'
            . '<input type="hidden" name="content" value="' . h($content) . '"><input type="hidden" name="version" value="'
            . h($version) . '"><label>Prüfung zuweisen (optional)<select name="assignee">'
            . '<option value="">Nicht zugewiesen</option>';
        foreach ($adminQuery->fetchAll() as $admin) {
            echo '<option value="' . h($admin['user_id']) . '">' . h($admin['display_name']) . '</option>';
        }
        echo '</select></label><p>Andere Admins können die Anfrage weiterhin bearbeiten.</p>'
            . '<button>Prüfung für diese gespeicherte Fassung anfragen</button></form></section>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Prüfungen"><section data-cms-tab="Offen" data-cms-tab-active>'
        . '<h2>' . ($onlyAssigned ? 'Mir zugewiesene Prüfungen'
            : ($user['role_key'] === 'admin' ? 'Freigabe-Queue' : 'Meine Prüfanfragen'))
        . ' (' . $count . ')</h2>';
    if ($user['role_key'] === 'admin') {
        echo $onlyAssigned ? '<p><a href="admin-workflow.php">Alle offenen Prüfungen</a></p>'
            : '<p><a href="admin-workflow.php?assigned=1">Mir zugewiesene Prüfungen</a></p>';
    }
    if ($queue === []) {
        echo '<p>Keine offenen Prüfanfragen auf dieser Seite.</p>';
    }
    foreach ($queue as $review) {
        $stale = $review['deleted_at'] !== null || $review['latest_id'] !== $review['version_id']
            || $review['title'] === null || $review['lifecycle'] !== 'draft';
        echo '<article class="workflow-card"><header><div><span class="workflow-card-kicker">'
            . ($review['version_no'] === null ? 'Gespeicherte Fassung' : 'Fassung ' . (int) $review['version_no']) . '</span>'
            . '<h3>' . h($review['title'] ?? 'Inhalt nicht verfügbar') . '</h3></div>'
            . '<span class="workflow-status ' . ($stale ? 'is-error' : 'is-pending') . '">'
            . ($stale ? 'Nicht aktuell' : 'Offen') . '</span></header>'
            . '<dl class="workflow-meta"><div><dt>Angefragt von</dt><dd>' . h($names[$review['requested_by']] ?? 'Unbekannt') . '</dd></div>'
            . '<div><dt>Zeitpunkt</dt><dd>' . splitWorkflowWait($review['requested_at']) . '</dd></div>'
            . '<div><dt>Zugewiesen an</dt><dd>' . h($review['assigned_to'] === null ? 'Nicht zugewiesen'
                : ($names[$review['assigned_to']] ?? 'Unbekannt')) . '</dd></div></dl>';
        if ($stale) {
            echo '<p role="alert">Diese Fassung ist nicht mehr aktuell oder der Inhalt ist nicht verfügbar. '
                . 'Bitte die Anfrage zurückziehen und gegebenenfalls erneut anfragen.</p>';
        } else {
            echo '<p><a href="preview.php?inhalt=' . rawurlencode($review['content_id']) . '&amp;fassung='
                . rawurlencode($review['version_id']) . '">Gespeicherte Fassung ansehen</a></p>';
        }
        echo splitWorkflowActionForms($review, $user, $stale);
        echo '</article>';
    }
    echo '<nav aria-label="Prüfseiten">';
    if ((int) $page > 1) {
        echo '<a href="?page=' . ((int) $page - 1) . ($onlyAssigned ? '&amp;assigned=1' : '') . '">Zurück</a>';
    }
    echo 'Seite ' . (int) $page . ' von ' . max(1, (int) ceil($count / 50));
    if ((int) $page * 50 < $count) {
        echo '<a href="?page=' . ((int) $page + 1) . ($onlyAssigned ? '&amp;assigned=1' : '') . '">Weiter</a>';
    }
    echo '</nav></section><section id="benachrichtigungen" data-cms-tab="Benachrichtigungen"><h2>Benachrichtigungen</h2>';
    if ($notifications === []) {
        echo '<p>Keine Benachrichtigungen.</p>';
    }
    foreach ($notifications as $notification) {
        echo '<article class="workflow-notification"><header><div><span class="workflow-card-kicker">'
            . h($labels[$notification['kind']] ?? $notification['kind']) . '</span>'
            . '<h3>' . h($notification['title'] ?? 'Inhalt nicht verfügbar') . '</h3></div>'
            . '<span class="workflow-status ' . ($notification['read_at'] === null ? 'is-pending' : 'is-read') . '">'
            . ($notification['read_at'] === null ? 'Ungelesen' : 'Gelesen') . '</span></header>'
            . '<p>' . splitOverviewTime($notification['created_at']) . '</p>'
            . '<div class="workflow-card-actions"><a class="cms-secondary-action" href="?review='
            . rawurlencode($notification['review_id']) . '#ausgewaehlte-pruefung">Prüfanfrage ansehen</a>';
        if ($notification['read_at'] === null) {
            echo '<form method="post" action="admin-workflow.php"><input type="hidden" name="csrf" value="' . $token
                . '"><input type="hidden" name="notification" value="' . h($notification['notification_id']) . '">'
                . '<button name="action" value="read">Als gelesen markieren</button></form>';
        }
        echo '</div></article>';
    }
    echo '<nav aria-label="Benachrichtigungsseiten">';
    if ((int) $notificationPage > 1) {
        echo '<a href="?notification_page=' . ((int) $notificationPage - 1) . '#benachrichtigungen">Zurück</a>';
    }
    echo 'Seite ' . (int) $notificationPage . ' von ' . max(1, (int) ceil($notificationCount / 50));
    if ((int) $notificationPage * 50 < $notificationCount) {
        echo '<a href="?notification_page=' . ((int) $notificationPage + 1) . '#benachrichtigungen">Weiter</a>';
    }
    echo '</nav></section><section id="verlauf" data-cms-tab="Verlauf"><h2>Prüfentscheidungen</h2>';
    if ($history === []) {
        echo '<p>Keine abgeschlossenen Prüfanfragen.</p>';
    }
    foreach ($history as $review) {
        echo '<article class="workflow-history"><header><div><span class="workflow-card-kicker">Abgeschlossene Prüfung</span>'
            . '<h3>' . h($review['title'] ?? 'Inhalt nicht verfügbar') . '</h3></div>'
            . '<span class="workflow-status ' . ($review['status'] === 'approved' ? 'is-approved'
                : ($review['status'] === 'changes_requested' ? 'is-error' : 'is-read')) . '">'
            . h($labels[$review['status']] ?? $review['status']) . '</span></header>'
            . '<p>' . h($names[$review['decided_by']] ?? 'Unbekannt') . ' · '
            . splitOverviewTime($review['decided_at']) . '</p>'
            . ($review['comment'] === '' ? '' : '<div class="workflow-comment">' . nl2br(h($review['comment'])) . '</div>')
            . '</article>';
    }
    echo '<nav aria-label="Verlaufsseiten">';
    if ((int) $historyPage > 1) {
        echo '<a href="?history_page=' . ((int) $historyPage - 1) . '#verlauf">Zurück</a>';
    }
    echo 'Seite ' . (int) $historyPage . ' von ' . max(1, (int) ceil($historyCount / 50));
    if ((int) $historyPage * 50 < $historyCount) {
        echo '<a href="?history_page=' . ((int) $historyPage + 1) . '#verlauf">Weiter</a>';
    }
    echo '</nav></section></div>';
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit(h($error->getMessage()));
} catch (Throwable $error) {
    splitHttpError($error);
}
