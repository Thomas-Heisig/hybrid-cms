<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-editor-autosave.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (!in_array($user['role_key'], ['admin', 'editor'], true)) {
        http_response_code(403);
        exit('Dieser Bereich ist der Redaktion vorbehalten.');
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
        $revision = $_POST['revision'] ?? null;
        if (($_POST['confirm'] ?? null) !== '1' || !is_string($id) || !is_string($revision)) {
            http_response_code(400);
            exit('Sicherung oder Bestätigung ist ungültig.');
        }
        try {
            splitEditorAutosave($id, $user, 'delete', null, '', $revision);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            exit(h($error->getMessage()));
        } catch (Throwable $error) {
            error_log('Löschen der Editor-Sicherung nicht bestätigt: ' . $error->getMessage());
            http_response_code(503);
            exit('Das Löschen wurde nicht bestätigt. Bitte den tatsächlichen Stand prüfen.');
        }
        redirect('admin-editor-saves.php');
    }
    $db = splitEditorAutosaveDatabase(false);
    $rows = [];
    if ($db !== null) {
        $query = $db->prepare('SELECT content_id, version_no, updated_at, revision FROM editor_autosaves '
            . 'WHERE site_id = :site AND user_id = :user AND role_key = :role ORDER BY updated_at DESC, content_id');
        $query->execute(['site' => $site['site_id'], 'user' => $user['user_id'], 'role' => $user['role_key']]);
        $rows = $query->fetchAll();
    }
    splitHtmlStart($site, 'Meine Server-Sicherungen', true);
    echo '<h1>Meine Server-Sicherungen</h1><p><a href="admin-content.php">Zur Inhaltsliste</a></p>'
        . '<p>Diese unverschlüsselten Sicherungen gehören zu Ihrem Konto und Ihrer aktuellen Rolle. '
        . 'Sie sind keine gespeicherten Fassungen. Im Editor können passende Sicherungen angesehen und übernommen werden.</p>';
    if ($rows === []) {
        echo '<p>Keine Server-Sicherungen vorhanden.</p>';
    }
    foreach ($rows as $row) {
        echo '<article><h2>Inhalt ' . h($row['content_id']) . '</h2><p>Fassung ' . (int) $row['version_no']
            . ' · gesichert ' . h($row['updated_at']) . '</p><p><a href="admin.php?bearbeiten='
            . rawurlencode($row['content_id']) . '">Im Editor öffnen</a></p>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="content_id" value="' . h($row['content_id']) . '">'
            . '<input type="hidden" name="revision" value="' . h($row['revision']) . '">'
            . '<label><input type="checkbox" name="confirm" value="1" required> Löschen bestätigen</label> '
            . '<button type="submit">Sicherung löschen</button></form></article>';
    }
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
