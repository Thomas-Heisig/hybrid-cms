<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';

starterHeaders(true);
header('Content-Type: text/css; charset=UTF-8');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET','HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
$preview = null;
if (array_key_exists('vorschau', $_GET)) {
    session_name('STARTERCMS');
    if (!starterAuthenticated()) {
        http_response_code(403);
        exit;
    }
    $preview = \HybridCms\Design\validKey($_GET['vorschau'], \HybridCms\Design\presets());
    if ($preview === null) {
        http_response_code(404);
        exit;
    }
}
$preset = \HybridCms\Design\activeExpert($preview);
if ($preset !== null) {
    echo \HybridCms\DesignExpert\renderCss($preset);
}
