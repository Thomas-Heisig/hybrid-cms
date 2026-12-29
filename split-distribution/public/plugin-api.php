<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-plugins.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('{"error":{"code":"method_not_allowed","message":"Nur GET wird unterstützt."}}');
}
$id = $_GET['plugin'] ?? null;
if (array_diff(array_keys($_GET), ['plugin']) !== [] || !is_string($id)
    || preg_match('/\A[a-z0-9][a-z0-9-]{1,63}\z/D', $id) !== 1) {
    http_response_code(400);
    exit('{"error":{"code":"invalid_request","message":"Ungültige Plugin-Anfrage."}}');
}

try {
    splitSiteInstance();
    $information = splitPluginPublicApi(splitActivePlugins(true), $id);
    if ($information === null) {
        http_response_code(404);
        exit('{"error":{"code":"not_found","message":"Plugin-Information nicht verfügbar."}}');
    }
    echo json_encode(['data' => $information], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    error_log('Plugin API request failed: ' . get_class($error) . ': ' . $error->getMessage());
    http_response_code(503);
    echo '{"error":{"code":"service_unavailable","message":"Die Plugin-API ist vorübergehend nicht verfügbar."}}';
}
