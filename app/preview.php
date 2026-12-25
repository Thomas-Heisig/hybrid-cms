<?php
declare(strict_types=1);

require_once __DIR__ . '/starter.php';
require_once __DIR__ . '/classic-metadata.php';

/**
 * Validate the request method and the same password-versioned editor session
 * used by the administration routes. The request data comes from the server.
 *
 * @param array<string, mixed> $request
 */
function isPreviewAuthorized(array $request): bool
{
    if (!in_array($request['method'] ?? null, ['GET','POST'], true)) {
        return false;
    }
    if (starterAuthenticated()) { return true; }

    // Only installed program code may opt in to an additional preview realm.
    // No request value, content, plugin setting or uploaded file chooses it.
    $adapter = __DIR__ . DIRECTORY_SEPARATOR . 'site' . DIRECTORY_SEPARATOR . 'preview-auth.php';
    if (!starterRegularLocalFile($adapter)) { return false; }
    require_once $adapter;
    return function_exists('hybridCmsSitePreviewAuthorized') && hybridCmsSitePreviewAuthorized() === true;
}

/**
 * Load one exact stored draft revision without changing content or publication state.
 *
 * @return array<string, mixed>|null
 */
function loadDraft(int $pageId, int $version): ?array
{
    if ($pageId < 1 || $version < 1) {
        return null;
    }
    $draft = starterStorage()->editorPage($pageId);
    if ($draft === null || ($draft['status'] ?? null) !== 'draft' ||
        (int)($draft['version'] ?? 0) !== $version) {
        return null;
    }
    return $draft;
}

/**
 * Render a draft through the same page shell and content renderer as the public site.
 *
 * @param array<string, mixed> $draft
 */
function renderPreview(int $pageId, array $draft): void
{
    if ((int)($draft['id'] ?? 0) !== $pageId || ($draft['status'] ?? null) !== 'draft' ||
        !is_string($draft['title'] ?? null) || !is_string($draft['body'] ?? null) ||
        !is_string($draft['excerpt'] ?? null)) {
        throw new InvalidArgumentException('Ungültiger Entwurf für die Vorschau.');
    }

    renderPreviewArticle($draft);
}

/** Only display fields participate; an optional slug can select site rendering, not publication state. */
function previewInputs(array $input): array
{
    $title = starterText($input, 'title', 180);
    $format = $input['body_format'] ?? 'plain';
    if (!in_array($format, ['plain','structured'], true)) {
        throw new InvalidArgumentException('Ungültiges Textformat für die Vorschau.');
    }
    $article = [
        'title' => $title === '' ? 'Ohne Titel' : $title,
        'excerpt' => starterText($input, 'excerpt', 1000),
        'body' => starterText($input, 'body', 65536),
        'body_format' => $format,
    ];
    $article += \HybridCms\ClassicMetadata\submitted($input, []);
    if (function_exists('hybridCmsSiteRenderPreviewArticle')) {
        $slug = $input['slug'] ?? '';
        if (is_string($slug) && strlen($slug) <= 100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)) {
            $article['slug'] = $slug;
        }
    }
    return $article;
}

function renderPreviewArticle(array $article, bool $unsaved = false): void
{
    starterPage($article['title'], isPreview: true);
    if ($unsaved) {
        echo '<p class="lead">Ungespeicherte Eingaben. Die gespeicherte Fassung bleibt unverändert.</p>';
    }
    if (!function_exists('hybridCmsSiteRenderPreviewArticle') || !hybridCmsSiteRenderPreviewArticle($article)) {
        starterArticle($article);
    }
    starterEnd();
}
