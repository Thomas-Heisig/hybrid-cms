<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-trash.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Der Inhaltspapierkorb ist Admins vorbehalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    if ($method === 'POST') {
        checkCsrf();
        $id = $_POST['content_id'] ?? null;
        $version = $_POST['version_no'] ?? null;
        if (($_POST['action'] ?? null) !== 'restore' || ($_POST['confirm'] ?? null) !== '1'
            || !is_string($id) || !is_string($version)
            || preg_match('/\A[1-9][0-9]{0,9}\z/D', $version) !== 1 || (int) $version > 2147483647) {
            http_response_code(400);
            exit('Inhalt, Fassung oder Bestätigung ist ungültig.');
        }
        try {
            splitSetContentTrash($id, (int) $version, $user['user_id'], false);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            exit(h($error->getMessage()));
        } catch (Throwable $error) {
            error_log('Wiederherstellung aus Inhaltspapierkorb nicht bestätigt: ' . $error->getMessage());
            http_response_code(503);
            exit('Die Wiederherstellung wurde nicht bestätigt. Bitte den tatsächlichen Stand und das Audit prüfen.');
        }
        redirect('admin.php?versionen=' . rawurlencode($id));
    }
    $page = $_GET['page'] ?? '1';
    if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $page) !== 1) {
        http_response_code(400);
        exit('Ungültige Seite.');
    }
    $number = (int) $page;
    $type = $_GET['typ'] ?? '';
    if (!is_string($type) || ($type !== '' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1)) {
        http_response_code(400);
        exit('Ungültiger Inhaltstyp.');
    }
    $db = splitContentDatabase();
    $rows = [];
    if (splitAttachContentTrash($db, false)) {
        $query = $db->prepare('SELECT t.content_id, t.version_id, t.deleted_at AS trash_time, '
            . 'i.deleted_at, v.title, v.version_no, v.lifecycle, '
            . '(SELECT MAX(v2.version_no) FROM content_versions v2 '
            . 'WHERE v2.site_id = t.site_id AND v2.content_id = t.content_id) AS latest_no '
            . 'FROM content_trash_db.content_trash t LEFT JOIN content_items i '
            . 'ON i.site_id = t.site_id AND i.content_id = t.content_id '
            . 'LEFT JOIN content_versions v ON v.site_id = t.site_id AND v.content_id = t.content_id AND v.version_id = t.version_id '
            . 'WHERE t.site_id = :site' . ($type === '' ? '' : ' AND v.role_key = :type')
            . ' ORDER BY t.deleted_at DESC, t.content_id LIMIT 51 OFFSET :offset');
        $query->bindValue(':site', $site['site_id'], PDO::PARAM_STR);
        if ($type !== '') {
            $query->bindValue(':type', $type, PDO::PARAM_STR);
        }
        $query->bindValue(':offset', ($number - 1) * 50, PDO::PARAM_INT);
        $query->execute();
        $rows = $query->fetchAll();
    }
    $hasMore = count($rows) > 50;
    if ($hasMore) {
        array_pop($rows);
    }
    splitHtmlStart($site, 'Inhaltspapierkorb', true);
    echo '<h1>Inhaltspapierkorb' . ($type === '' ? '' : ' · ' . h(splitContentTypeLabel($type))) . '</h1>'
        . '<nav aria-label="Papierkorb nach Inhaltstyp"><a href="admin-content-trash.php">Alle Inhalte</a> · '
        . '<a href="admin-content-trash.php?typ=post">Beiträge</a> · '
        . '<a href="admin-content-trash.php?typ=topic">Themen</a></nav>'
        . '<p><a href="admin-content.php' . ($type === '' ? '' : '?typ=' . rawurlencode($type)) . '">Zur Inhaltsliste</a></p>'
        . '<p>Wiederhergestellte Inhalte sind archiviert und bleiben unveröffentlicht. '
        . 'Frühere oder geplante Veröffentlichungen werden nicht reaktiviert. Endgültiges Löschen ist nicht verfügbar.</p>';
    if ($rows === []) {
        echo '<p>Auf dieser Seite befinden sich keine Inhalte im Papierkorb.</p>';
    }
    foreach ($rows as $row) {
        $valid = is_string($row['title']) && $row['deleted_at'] === $row['trash_time']
            && $row['deleted_at'] !== null && $row['lifecycle'] === 'archived'
            && (int) $row['version_no'] === (int) $row['latest_no'];
        echo '<article><h2>' . h($valid ? $row['title'] : 'Inhalt nicht verfügbar') . '</h2>'
            . '<p>Inhaltskennung: ' . h($row['content_id']) . ' · Verschoben: ' . h($row['trash_time']) . '</p>';
        if ($valid) {
            echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="action" value="restore"><input type="hidden" name="content_id" value="'
                . h($row['content_id']) . '"><input type="hidden" name="version_no" value="' . (int) $row['version_no'] . '">'
                . '<label><input type="checkbox" name="confirm" value="1" required> Wiederherstellung bestätigen</label> '
                . '<button type="submit">Als archivierten Inhalt wiederherstellen</button></form>';
        } else {
            echo '<p role="alert">Papierkorb und Inhaltsdaten stimmen nicht überein. Bitte die Daten prüfen.</p>';
        }
        echo '</article>';
    }
    echo '<nav aria-label="Papierkorbseiten">';
    if ($number > 1) {
        echo '<a href="?' . h(http_build_query(['page' => $number - 1, 'typ' => $type])) . '">Zurück</a> ';
    }
    echo 'Seite ' . $number;
    if ($hasMore) {
        echo ' <a href="?' . h(http_build_query(['page' => $number + 1, 'typ' => $type])) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
