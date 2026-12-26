<?php
declare(strict_types=1);

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $files = [
        'css' => ['admin.css', 'text/css; charset=UTF-8'],
        'js' => ['admin.js', 'application/javascript; charset=UTF-8'],
    ];
    $key = $_GET['file'] ?? null;
    if (!is_string($key) || !isset($files[$key]) || count($_GET) !== 1) {
        http_response_code(404);
        exit;
    }
    [$file, $type] = $files[$key];
    $path = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'admin'
        . DIRECTORY_SEPARATOR . $file;
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Die Admin-Ressource fehlt.');
    }
    $content = file_get_contents($path, false, null, 0, 131073);
    if ($content === false || strlen($content) > 131072) {
        throw new RuntimeException('Die Admin-Ressource ist nicht lesbar oder zu groß.');
    }
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $content;
} catch (Throwable $error) {
    error_log('Admin asset failed: ' . get_class($error) . ': ' . $error->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Die Admin-Ressource ist vorübergehend nicht verfügbar.');
}
