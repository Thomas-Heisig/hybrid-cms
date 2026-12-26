<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit('{"error":{"code":"method_not_allowed","message":"Nur GET wird unterstützt."}}');
}
try {
    splitSiteInstance();
    splitContentDatabase()->query(
        'SELECT v.content_id FROM content_versions v JOIN content_publications p '
        . 'ON p.site_id = v.site_id AND p.version_id = v.version_id LIMIT 0'
    );
    echo '{"status":"ok"}';
} catch (Throwable $error) {
    error_log('CMS health check failed: ' . get_class($error) . ': ' . $error->getMessage());
    http_response_code(503);
    echo '{"status":"unavailable"}';
}
