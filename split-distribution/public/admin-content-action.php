<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Archivieren und Verschieben in den Papierkorb sind Admins vorbehalten.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $action = $_GET['action'] ?? null;
    $id = $_GET['id'] ?? null;
    $version = $_GET['version'] ?? null;
    if (!is_string($action) || !in_array($action, ['archive', 'trash'], true)
        || !is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1
        || !is_string($version) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $version) !== 1
        || (int) $version > 2147483646) {
        http_response_code(400);
        exit('Aktion, Inhalt oder Fassung ist ungültig.');
    }
    $query = splitContentDatabase()->prepare(
        'SELECT v.title, v.role_key, v.version_no, v.lifecycle FROM content_versions v '
        . 'JOIN content_items i ON i.site_id = v.site_id AND i.content_id = v.content_id '
        . 'WHERE v.site_id = :site AND v.content_id = :content AND i.deleted_at IS NULL '
        . 'ORDER BY v.version_no DESC LIMIT 1'
    );
    $query->execute(['site' => $site['site_id'], 'content' => $id]);
    $item = $query->fetch();
    if (!is_array($item)) {
        http_response_code(404);
        exit('Der Inhalt ist nicht verfügbar.');
    }
    if ((int) $item['version_no'] !== (int) $version
        || !in_array($item['lifecycle'], $action === 'archive' ? ['draft', 'published'] : ['draft', 'published', 'archived'], true)) {
        http_response_code(409);
        exit('Der Inhalt wurde geändert oder kann nicht so bearbeitet werden. Bitte die Inhaltsliste neu laden.');
    }
    $title = $action === 'archive' ? 'Inhalt archivieren' : 'In den Papierkorb verschieben';
    splitHtmlStart($site, $title, true);
    echo '<h1>' . h($title) . '</h1><p>' . h(splitContentTypeLabel($item['role_key'])) . ': <strong>'
        . h($item['title']) . '</strong> · Fassung ' . (int) $item['version_no'] . '</p>'
        . '<p>Alle Veröffentlichungen werden beendet und geplante Termine zurückgenommen. '
        . 'Offene Prüfanfragen müssen separat zurückgezogen werden.</p>'
        . '<p>' . ($action === 'archive'
            ? 'Der Inhalt bleibt im Archiv und kann später als Entwurf wiederhergestellt werden.'
            : 'Der Inhalt kann aus dem Papierkorb als archivierter Inhalt wiederhergestellt werden. '
                . 'Er wird nicht endgültig gelöscht.') . '</p>'
        . '<form method="post" action="admin-content-bulk.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="content[]" value="' . h($id) . ':' . (int) $version . '">'
        . '<label><input type="checkbox" name="confirm" value="1" required> Aktion bestätigen</label> '
        . '<button type="submit">' . h($title) . '</button></form>'
        . '<p><a href="admin-content.php?typ=' . rawurlencode($item['role_key']) . '">Zur Inhaltsliste</a></p>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
