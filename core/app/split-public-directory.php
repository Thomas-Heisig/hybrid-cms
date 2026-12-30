<?php
declare(strict_types=1);

/** Prepare a bounded window from the already-authorized public projection.
 * Never infer publication or media rights from a list of IDs or a raw table.
 */
function splitPublicDirectoryWindow(array $items, array $parameters, bool $showDate = false): array
{
    $size = 24;
    $rawPage = $parameters['page'] ?? '1';
    $query = $parameters['q'] ?? '';
    $rawSort = $parameters['sort'] ?? '';
    if (!is_string($rawPage) || preg_match('/\\A[1-9][0-9]{0,4}\\z/D', $rawPage) !== 1
        || !is_string($query) || strlen($query) > 128 || !mb_check_encoding($query, 'UTF-8')
        || preg_match('/[\\x00-\\x1f\\x7f]/', $query) === 1
        || !is_string($rawSort) || strlen($rawSort) > 32
        || preg_match('/\\A[a-z_]*\\z/D', $rawSort) !== 1
        || (!$showDate && !in_array($rawSort, ['', 'title', 'title_desc', 'recent'], true))) {
        throw new InvalidArgumentException('Ungültige Verzeichnisparameter.');
    }
    $query = trim($query);
    $catalog = count($items) > 100 && count(array_filter($items, static fn(array $item): bool =>
        in_array($item['role_key'] ?? '', ['post', 'chronology'], true))) < count($items) / 2;
    $sort = $showDate ? $rawSort : ($rawSort === '' ? ($catalog ? 'title' : 'recent') : $rawSort);
    if ($query !== '') {
        $items = array_values(array_filter($items, static fn(array $item): bool =>
            mb_stripos(implode(' ', array_filter([$item['title'] ?? null, $item['summary'] ?? null], 'is_string')),
                $query, 0, 'UTF-8') !== false));
    }
    if (!$showDate && $sort !== 'recent') {
        usort($items, static function(array $a, array $b) use ($sort): int {
            $value = strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'));
            return ($sort === 'title_desc' ? -$value : $value) ?: strcmp($a['content_id'], $b['content_id']);
        });
    }
    $total = count($items);
    $last = max(1, (int) ceil($total / $size));
    $page = min((int) $rawPage, $last);
    return ['items'=>array_slice($items, ($page - 1) * $size, $size), 'total'=>$total,
        'page'=>$page, 'last'=>$last, 'size'=>$size, 'query'=>$query, 'sort'=>$sort];
}

/** Preserve only validated public navigation parameters; never forward secrets,
 * POST data or arbitrary URL destinations. Query values are encoded once.
 */
function splitPublicDirectoryHref(array $parameters, int $page, string $query, string $sort): string
{
    $route = [];
    foreach (['seite', 'ansicht', 'sprache', 'vorgeschichte', 'art', 'darstellung'] as $name) {
        if (isset($parameters[$name]) && is_string($parameters[$name])
            && preg_match('/\\A[a-zA-Z0-9_-]{0,100}\\z/D', $parameters[$name]) === 1) {
            $route[$name] = $parameters[$name];
        }
    }
    if ($query !== '') $route['q'] = $query;
    if ($sort !== '') $route['sort'] = $sort;
    if ($page > 1) $route['page'] = $page;
    return 'index.php' . ($route === [] ? '' : '?' . http_build_query($route, '', '&', PHP_QUERY_RFC3986));
}
