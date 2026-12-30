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

function splitRenderTypeListing(array $items, bool $showDate = false): void
{
    if ($items === []) {
        echo '<p>' . splitL('content.empty') . '</p>';
        return;
    }
    $isDirectory = count($items) > 24 || isset($_GET['page']) || isset($_GET['q']) || (!$showDate && isset($_GET['sort']));
    if ($isDirectory) {
        try {
            $window = splitPublicDirectoryWindow($items, $_GET, $showDate);
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            echo '<p role="alert">' . splitL('directory.invalid') . '</p>';
            return;
        }
        $items = $window['items'];
        $base = splitPublicDirectoryHref($_GET, 1, '', '');
        $baseQuery = parse_url($base, PHP_URL_QUERY);
        parse_str(is_string($baseQuery) ? $baseQuery : '', $hidden);
        echo '<form method="get" action="index.php" role="search" class="public-search public-search-form public-directory-filter" aria-label="' . splitL('directory.filter') . '">';
        foreach ($hidden as $key => $value) echo '<input type="hidden" name="' . h($key) . '" value="' . h($value) . '">';
        echo '<div class="public-search-field public-search-field--query"><label for="directory-query">' . splitL('directory.query') . '</label>'
            . '<input type="search" id="directory-query" name="q" maxlength="128" value="' . h($window['query']) . '"></div>';
        if (!$showDate) {
            echo '<div class="public-search-field"><label for="directory-sort">' . splitL('directory.sort') . '</label><select name="sort" id="directory-sort">';
            foreach (['title'=>'directory.title_asc', 'title_desc'=>'directory.title_desc', 'recent'=>'directory.recent'] as $value => $label) {
                echo '<option value="' . $value . '"' . ($window['sort'] === $value ? ' selected' : '') . '>' . splitL($label) . '</option>';
            }
            echo '</select></div>';
        } elseif ($window['sort'] !== '') {
            echo '<input type="hidden" name="sort" value="' . h($window['sort']) . '">';
        }
        echo '<button>' . splitL('directory.submit') . '</button></form>';
        echo '<p class="directory-count">' . splitL('directory.total', ['count'=>$window['total']])
            . ($window['total'] > 0 ? ' · ' . splitL('directory.page', ['page'=>$window['page'],'last'=>$window['last']]) : '') . '</p>';
        if ($items === []) {
            echo '<p>' . splitL('content.empty') . '</p>';
            return;
        }
    }
    echo '<ul class="content-list">';
    foreach ($items as $item) {
        echo '<li><article lang="' . h($item['language']) . '" dir="auto">';
        if ($showDate) {
            echo '<p>' . h($item['event_date'] === '' ? splitLocaleText('content.no_date') : $item['event_date']) . '</p>';
        }
        echo '<h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">' . h($item['title']) . '</a></h2>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        echo '</article></li>';
    }
    echo '</ul>';
    if ($isDirectory && $window['last'] > 1) {
        echo '<nav class="atlas-pagination public-directory-pagination" aria-label="' . splitL('directory.pagination') . '">';
        if ($window['page'] > 1) {
            echo '<a rel="prev" href="' . h(splitPublicDirectoryHref($_GET, $window['page'] - 1, $window['query'], $window['sort'])) . '">' . splitL('directory.previous') . '</a> ';
        }
        echo '<span aria-current="page">' . splitL('directory.page', ['page'=>$window['page'],'last'=>$window['last']]) . '</span>';
        if ($window['page'] < $window['last']) {
            echo ' <a rel="next" href="' . h(splitPublicDirectoryHref($_GET, $window['page'] + 1, $window['query'], $window['sort'])) . '">' . splitL('directory.next') . '</a>';
            if ($window['page'] + 1 < $window['last']) echo ' <a href="' . h(splitPublicDirectoryHref($_GET, $window['last'], $window['query'], $window['sort'])) . '">' . splitL('directory.last') . '</a>';
        }
        echo '</nav>';
    }
}
