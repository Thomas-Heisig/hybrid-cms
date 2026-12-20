<?php
declare(strict_types=1);

require __DIR__ . '/../app/preview.php';

session_name('STARTERCMS');

try {
    $authorized = isPreviewAuthorized(['method' => $_SERVER['REQUEST_METHOD'] ?? '']);
    starter_headers(true);
    if (!$authorized) {
        http_response_code(404);
        exit('Nicht gefunden.');
    }

    $pageId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $version = filter_var($_GET['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($pageId === false || $version === false || count($_GET) !== 2 ||
        !array_key_exists('id', $_GET) || !array_key_exists('version', $_GET)) {
        http_response_code(404);
        exit('Nicht gefunden.');
    }

    $draft = loadDraft($pageId, $version);
    if ($draft === null) {
        http_response_code(404);
        exit('Nicht gefunden.');
    }
    renderPreview($pageId, $draft);
} catch (Throwable $error) {
    starter_headers(true);
    starter_error($error);
}
