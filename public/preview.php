<?php
declare(strict_types=1);

require __DIR__ . '/../app/preview.php';

session_name('STARTERCMS');

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $authorized = isPreviewAuthorized(['method' => $method]);
    starter_headers(true);
    header('Referrer-Policy: no-referrer');
    if (!$authorized) {
        http_response_code(404);
        exit('Nicht gefunden.');
    }

    if ($method === 'POST') {
        if ($_GET !== [] || ($_POST['preview'] ?? null) !== 'inputs') {
            http_response_code(404);
            exit('Nicht gefunden.');
        }
        check_csrf();
        try {
            $article = previewInputs($_POST);
        } catch (InvalidArgumentException $invalid) {
            http_response_code(422);
            exit('Bitte Titel, Kurztext, Text und Format für die Vorschau prüfen.');
        }
        renderPreviewArticle($article, true);
        exit;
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
    header('Referrer-Policy: no-referrer');
    starter_error($error);
}
