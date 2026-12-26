<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-editor-autosave.php';

try {
    splitSecurityHeaders(true);
    header('Cache-Control: no-store');
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null || !in_array($user['role_key'], ['admin', 'editor'], true)) {
        http_response_code(403);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit;
    }
    checkCsrf();
    $action = $_POST['action'] ?? null;
    $content = $_POST['content_id'] ?? null;
    $revision = $_POST['revision'] ?? '';
    $snapshot = $_POST['snapshot'] ?? '';
    $version = $_POST['version_no'] ?? null;
    if (!is_string($action) || !is_string($content) || !is_string($revision) || !is_string($snapshot)
        || ($action === 'save' && (!is_string($version)
            || preg_match('/\A[1-9][0-9]{0,9}\z/D', $version) !== 1 || (int) $version > 2147483647))) {
        throw new InvalidArgumentException('Ungültige Eingabe für die Editor-Sicherung.');
    }
    $result = splitEditorAutosave($content, $user, $action, $action === 'save' ? (int) $version : null,
        $snapshot, $revision);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['data' => $result], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['error' => $error->getMessage()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('Serverseitige Editor-Sicherung fehlgeschlagen: ' . $error->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['error' => 'Die Editor-Sicherung wurde nicht bestätigt. Bitte den Stand vor einem erneuten Versuch prüfen.'],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
