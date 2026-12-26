<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-editorial-tasks.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Dieser Bereich ist Admins vorbehalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    if ($method === 'POST') {
        checkCsrf();
        try {
            $taskId = $_POST['task_id'] ?? null;
            $expected = $_POST['expected'] ?? null;
            $status = $_POST['status'] ?? null;
            if (!is_string($taskId) || !is_string($expected) || !is_string($status)) {
                throw new InvalidArgumentException('Die Aufgabenänderung ist ungültig.');
            }
            splitEditorialTaskStatus($site['site_id'], $taskId, $expected, $status, $user['user_id']);
            redirect('admin-tasks.php?status=' . rawurlencode($status));
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            exit(h($error->getMessage()));
        }
    }
    $status = $_GET['status'] ?? 'pending';
    $page = $_GET['page'] ?? '1';
    if (!is_string($status) || !in_array($status, ['pending', 'in_progress'], true)
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1) {
        http_response_code(400);
        exit('Der Aufgabenfilter ist ungültig.');
    }
    $listing = splitEditorialTasks(splitContentDatabase(), $site['site_id'], $status, (int) $page);
    splitHtmlStart($site, 'Redaktionsaufgaben', true);
    echo '<header class="tasks-heading"><h1>Redaktionsaufgaben</h1>'
        . '<p>Fehlende Angaben sperren keine Veröffentlichung. Erledigt ist eine Aufgabe erst, '
        . 'wenn das Feld ergänzt wurde.</p></header>'
        . '<nav class="cms-tabs cms-page-tabs" aria-label="Aufgabenstatus">'
        . '<a href="?status=pending"' . ($status === 'pending' ? ' aria-current="page"' : '') . '>Offen</a>'
        . '<a href="?status=in_progress"' . ($status === 'in_progress' ? ' aria-current="page"' : '')
        . '>In Bearbeitung</a></nav>';
    if ($listing['items'] === []) {
        echo '<div class="tasks-empty"><strong>Keine Aufgaben auf dieser Seite</strong><p>'
            . ((int) $page > 1 ? 'Auf einer vorherigen Seite können noch Aufgaben stehen.'
                : ($status === 'pending' ? 'Derzeit gibt es keine offenen Aufgaben.'
                    : 'Derzeit sind keine Aufgaben in Bearbeitung.'))
            . '</p></div>';
    }
    echo '<ul class="tasks-list" data-cms-paginate data-cms-page-size="10">';
    foreach ($listing['items'] as $task) {
        $title = $task['title'] ?? 'Inhalt nicht verfügbar';
        $field = $task['label'] ?? $task['field_key'] ?? 'Ohne Feld';
        $editable = is_string($task['content_id']) && $task['deleted_at'] === null && $task['title'] !== null;
        $actionLabel = $status === 'pending' ? 'In Bearbeitung nehmen' : 'Wieder öffnen';
        echo '<li><article class="tasks-row"><div class="tasks-row-content"><h2>';
        if ($editable) {
            echo '<a href="admin.php?bearbeiten=' . rawurlencode($task['content_id']) . '">' . h($title) . '</a>';
        } else {
            echo h($title);
        }
        echo '</h2><p>Feld ergänzen: <strong>' . h($field) . '</strong> · <time datetime="'
            . h($task['created_at']) . '">' . h($task['created_at']) . '</time>'
            . ($task['deleted_at'] !== null ? ' · Inhalt gelöscht' : '') . '</p></div>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="task_id" value="' . h($task['task_id']) . '">'
            . '<input type="hidden" name="expected" value="' . h($status) . '">'
            . '<input type="hidden" name="status" value="' . ($status === 'pending' ? 'in_progress' : 'pending') . '">'
            . '<button aria-label="' . h($actionLabel . ': ' . $title . ' – ' . $field) . '">'
            . h($actionLabel) . '</button></form></article></li>';
    }
    echo '</ul><nav class="tasks-pagination" aria-label="Aufgabenseiten">';
    if ((int) $page > 1) {
        echo '<a href="?' . h(http_build_query(['status' => $status, 'page' => (int) $page - 1])) . '">Zurück</a> ';
    }
    echo 'Seite ' . (int) $page;
    if ($listing['has_more']) {
        echo ' <a href="?' . h(http_build_query(['status' => $status, 'page' => (int) $page + 1])) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
