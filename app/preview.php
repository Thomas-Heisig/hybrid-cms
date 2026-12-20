<?php
declare(strict_types=1);

require_once __DIR__ . '/starter.php';

/**
 * Validate the request method and the same password-versioned editor session
 * used by the administration routes. The request data comes from the server.
 *
 * @param array<string, mixed> $request
 */
function isPreviewAuthorized(array $request): bool
{
    return ($request['method'] ?? null) === 'GET' && starter_authenticated();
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
    $draft = starter_storage()->editorPage($pageId);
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

    starter_page($draft['title'], isPreview: true);
    echo '<article><h1>' . h($draft['title']) . '</h1>';
    if ($draft['excerpt'] !== '') {
        echo '<p class="lead">' . h($draft['excerpt']) . '</p>';
    }
    echo '<div class="article-body">' . render_body($draft['body'], $draft['body_format'] ?? 'plain') . '</div></article>';
    starter_end();
}
