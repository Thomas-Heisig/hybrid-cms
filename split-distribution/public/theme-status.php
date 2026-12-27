<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-theme-peers.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
    if (!splitThemeStatusAuthorized(is_string($header) ? $header : null)) {
        http_response_code(404);
        exit;
    }
    $site = splitSiteInstance();
    $theme = splitThemeSelection();
    $catalog = splitThemeCatalog();
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    echo json_encode(['schema' => 1, 'site_id' => $site['site_id'], 'theme_id' => $theme,
        'theme_version' => $theme === null ? null : $catalog[$theme]['version']], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    splitHttpError($error);
}
