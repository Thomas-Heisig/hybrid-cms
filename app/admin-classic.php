<?php
declare(strict_types=1);

/** Duplicate the explicitly selected saved working revision as a private draft.
 * Authentication, permissions, CSRF and site audit recording stay in the caller.
 */
function adminDuplicateClassicContent(StarterStorage $store, mixed $rawId, mixed $rawVersion, string $actor = 'admin'): int
{
    $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $version = filter_var($rawVersion, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $source = $id !== false ? $store->editorPage($id) : null;
    if ($source === null) {
        throw new InvalidArgumentException('Der zu duplizierende Inhalt wurde nicht gefunden.');
    }
    if ($version === false || (int)$source['version'] !== $version) {
        throw new InvalidArgumentException('Die Arbeitsfassung hat sich geändert. Bitte den aktuellen Inhalt neu öffnen.');
    }
    $base = (string)$source['slug'];
    $suffixTitle = ' (Kopie)';
    $draft = [
        'title' => mb_substr((string)$source['title'], 0, 180 - mb_strlen($suffixTitle, 'UTF-8'), 'UTF-8') . $suffixTitle,
        'excerpt' => (string)$source['excerpt'],
        'body' => (string)$source['body'],
        'type' => (string)$source['type'],
        'status' => 'draft',
        'body_format' => (string)($source['body_format'] ?? 'plain'),
    ];
    foreach (['classic_topics', 'classic_parent_pages'] as $field) {
        if (array_key_exists($field, $source)) {
            $draft[$field] = $source[$field];
        }
    }
    for ($attempt = 1; $attempt <= 50; $attempt++) {
        $suffix = $attempt === 1 ? '-kopie' : '-kopie-' . $attempt;
        $draft['slug'] = rtrim(substr($base, 0, 100 - strlen($suffix)), '-') . $suffix;
        try {
            // The native save operation checks address conflicts under its write lock.
            return $store->save(0, 1, $draft, $actor);
        } catch (InvalidArgumentException $problem) {
            if ($problem->getMessage() !== STORAGE_ADDRESS_CONFLICT) {
                throw $problem;
            }
        }
    }
    throw new InvalidArgumentException('Für die Kopie konnte keine freie Adresse gefunden werden.');
}
