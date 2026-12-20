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
    return in_array($request['method'] ?? null, ['GET','POST'], true) && starter_authenticated();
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

    renderPreviewArticle($draft);
}

/** Extract only display fields; ID, version, slug and publish status do not participate. */
function previewInputs(array $input): array
{
    $title = starter_text($input, 'title', 180);
    $format = $input['body_format'] ?? 'plain';
    if (!in_array($format, ['plain','structured'], true)) {
        throw new InvalidArgumentException('Ungültiges Textformat für die Vorschau.');
    }
    return [
        'title' => $title === '' ? 'Ohne Titel' : $title,
        'excerpt' => starter_text($input, 'excerpt', 1000),
        'body' => starter_text($input, 'body', 65536),
        'body_format' => $format,
    ];
}

function renderPreviewArticle(array $article, bool $unsaved = false): void
{
    starter_page($article['title'], isPreview: true);
    if ($unsaved) {
        echo '<p class="lead">Ungespeicherte Eingaben. Die gespeicherte Fassung bleibt unverändert.</p>';
    }
    starter_article($article);
    starter_end();
}
