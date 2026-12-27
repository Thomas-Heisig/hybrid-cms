<?php
declare(strict_types=1);

function splitContentApiResponse(string $method, array $parameters, ?callable $queryObserver = null): array
{
    if ($method !== 'GET') {
        return [405, ['error' => ['code' => 'method_not_allowed', 'message' => 'Nur GET wird unterstützt.']]];
    }
    if (array_diff(array_keys($parameters), ['slug', 'limit', 'offset', 'q', 'type', 'sort', 'fields', 'language']) !== []) {
        return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Unbekannter Abfrageparameter.']]];
    }
    $slug = $parameters['slug'] ?? null;
    if (array_key_exists('slug', $parameters) && (!is_string($slug) || strlen($slug) > 200
        || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1)) {
        return [400, ['error' => ['code' => 'invalid_slug', 'message' => 'Ungültige Inhaltsadresse.']]];
    }
    $search = $parameters['q'] ?? null;
    if (array_key_exists('q', $parameters) && (!is_string($search) || strlen($search) > 128
        || !mb_check_encoding($search, 'UTF-8'))) {
        return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Ungültige Suche.']]];
    }
    $type = $parameters['type'] ?? null;
    if (array_key_exists('type', $parameters) && (!is_string($type)
        || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1)) {
        return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Ungültiger Inhaltstyp.']]];
    }
    $language = $parameters['language'] ?? null;
    if (array_key_exists('language', $parameters) && (!is_string($language)
        || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $language) !== 1)) {
        return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Ungültige Inhaltssprache.']]];
    }
    $sort = array_key_exists('sort', $parameters) ? $parameters['sort'] : 'published_desc';
    if (!is_string($sort) || !in_array($sort, ['published_desc', 'published_asc', 'title_asc', 'title_desc'], true)) {
        return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Ungültige Sortierung.']]];
    }
    $selectedFields = null;
    if (array_key_exists('fields', $parameters)) {
        $rawFields = $parameters['fields'];
        $allowedFields = ['id', 'version', 'type', 'title', 'slug', 'summary', 'body', 'published_at', 'language',
            'fields', 'media', 'evidence'];
        if (!is_string($rawFields) || $rawFields === '' || strlen($rawFields) > 200) {
            return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Ungültige Feldauswahl.']]];
        }
        $selectedFields = explode(',', $rawFields);
        if (array_diff($selectedFields, $allowedFields) !== []
            || count(array_unique($selectedFields)) !== count($selectedFields)) {
            return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Ungültige Feldauswahl.']]];
        }
    }
    $paginated = array_key_exists('limit', $parameters) || array_key_exists('offset', $parameters)
        || array_key_exists('q', $parameters) || array_key_exists('type', $parameters)
        || array_key_exists('sort', $parameters) || ($language !== null && $slug === null);
    if ($paginated && $slug !== null) {
        return [400, ['error' => ['code' => 'invalid_request', 'message' => 'Seitennavigation ist nur für Listen verfügbar.']]];
    }
    $pagination = ['limit' => 50, 'offset' => 0];
    foreach (['limit' => [1, 100], 'offset' => [0, 1000000]] as $key => [$min, $max]) {
        if (!array_key_exists($key, $parameters)) {
            continue;
        }
        $value = $parameters[$key];
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,6})\z/D', $value) !== 1
            || (int) $value < $min || (int) $value > $max) {
            return [400, ['error' => ['code' => 'invalid_pagination', 'message' => 'Ungültige Seitennavigation.']]];
        }
        $pagination[$key] = (int) $value;
    }

    splitSiteInstance();
    $limit = $pagination['limit'];
    $offset = $pagination['offset'];
    $pages = splitPublishedPages($slug, $paginated ? $limit + 1 : null, $offset, $search, $type, $sort, $language,
        $queryObserver);
    $hasMore = $paginated && count($pages) > $limit;
    if ($hasMore) {
        array_pop($pages);
    }
    $items = [];
    foreach ($pages as $page) {
        $media = [];
        foreach ($page['public_media'] as $image) {
            $media[] = [
                'url' => 'media.php?id=' . rawurlencode($image['media_id'])
                    . '&file=' . rawurlencode($image['file_id']),
                'title' => $image['title'],
                'alt_text' => $image['alt_text'],
                'creator' => $image['creator'],
                'license' => $image['license'],
            ];
        }
        $evidence = [];
        foreach ($page['public_evidence'] as $source) {
            $evidence[] = [
                'title' => $source['source_title'],
                'slug' => $source['source_slug'],
                'block_id' => $source['block_id'],
                'relation_type' => $source['relation_type'],
                'locator' => $source['locator'],
            ];
        }
        $item = [
            'id' => $page['content_id'],
            'version' => (int) $page['version_no'],
            'type' => $page['role_key'],
            'title' => $page['title'],
            'slug' => $page['slug'],
            'language' => $page['language'],
            'summary' => $page['summary'],
            'body' => splitPlainBody($page['body_json'], 200000),
            'published_at' => $page['published_at'],
            'fields' => $page['public_fields'],
            'media' => $media,
            'evidence' => $evidence,
        ];
        $items[] = $selectedFields === null ? $item : array_intersect_key($item, array_flip($selectedFields));
    }
    if ($slug !== null && $items === []) {
        return [404, ['error' => ['code' => 'not_found', 'message' => 'Inhalt nicht gefunden.']]];
    }
    $response = ['data' => $slug === null ? $items : $items[0]];
    if ($paginated) {
        $response['meta'] = ['limit' => $limit, 'offset' => $offset, 'has_more' => $hasMore];
    }
    return [200, $response];
}
