<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-search-metadata.php';

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }
    $document = $_GET['document'] ?? null;
    if (!in_array($document, ['robots', 'sitemap'], true)) {
        http_response_code(404);
        exit;
    }
    splitSiteInstance();
    $base = splitPublicBaseUrl();
    if ($base === null) {
        http_response_code(404);
        exit;
    }
    $body = $document === 'robots' ? splitRobotsText($base) : splitSitemapXml($base);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('Content-Type: ' . ($document === 'robots' ? 'text/plain' : 'application/xml') . '; charset=UTF-8');
    if ($method === 'GET') {
        echo $body;
    }
} catch (Throwable $error) {
    splitHttpError($error);
}
