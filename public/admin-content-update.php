<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/admin-content-update.php';

starterHeaders(true);
header('Content-Type: text/html; charset=UTF-8');
session_name('STARTERCMS');
header('Cache-Control: no-store');
if (!starterAuthenticated()) {
    http_response_code(403);
    exit('Bitte zuerst in der CMS-Redaktion anmelden.');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'GET' || $method === 'HEAD') {
    redirect(\HybridCms\AdminContentUpdate\target());
}
if ($method !== 'POST') {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

checkCsrf();
try {
    \HybridCms\AdminContentUpdate\handle(
        starterStorage(),
        is_string($_POST['action'] ?? null) ? $_POST['action'] : '',
        $_POST,
        $_FILES,
    );
} catch (Throwable $error) {
    if ($error instanceof \HybridCms\ContentUpdate\ContentUpdateException) {
        $_SESSION['content_update_problem'] = $error->getMessage();
    } else {
        error_log('CMS content update action failed: ' . get_class($error));
        $_SESSION['content_update_problem'] =
            'Prüfung nicht möglich: Private Konfiguration, Speicher und Schreibrechte der Zwischenablage prüfen.';
    }
}
redirect(\HybridCms\AdminContentUpdate\target());
