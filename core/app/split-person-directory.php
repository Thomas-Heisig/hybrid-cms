<?php
declare(strict_types=1);

/** Only public, current CMS projections may enter this directory. */
function splitPersonField(array $page, string $key): string
{
    foreach ($page['public_fields'] ?? [] as $field) {
        if (($field['field_key'] ?? '') === $key && is_string($field['value'] ?? null)) {
            return trim($field['value']);
        }
    }
    return '';
}

/** Only explicitly assigned, public portraits are used, not arbitrary photographs. */
function splitPersonPortrait(array $page): ?array
{
    if (($page['role_key'] ?? '') !== 'person') {
        return null;
    }
    $name = trim((string) ($page['title'] ?? ''));
    foreach ($page['public_media'] ?? [] as $media) {
        if (($media['usage_role'] ?? '') !== 'cover' || splitPublicMediaAiIllustration($media)
            || preg_match('/\bKI[-\s]+(?:generiert|gestützt)/iu', (string) ($media['creator'] ?? '')) === 1) {
            continue;
        }
        $title = trim((string) ($media['title'] ?? ''));
        $alt = (string) ($media['alt_text'] ?? '');
        if (preg_match('/\b(?:Denkmal|Gedenkstein|Gruppenfoto|Gruppenaufnahme|Familienfoto|Familienaufnahme)\b/iu', $title . ' ' . $alt) === 1) {
            continue;
        }
        if (($name !== '' && strcasecmp($title, $name) === 0)
            || preg_match('/\b(?:Porträt|Portrait|Bildnis|Kopfporträt|Kopfportrait)\b/iu', $title . ' ' . $alt) === 1) {
            return $media;
        }
    }
    return null;
}

function splitRenderPersonPortrait(array $page, ?string $previewHref = null): string
{
    $media = splitPersonPortrait($page);
    $class = 'person-portrait' . ($previewHref === null ? ' person-portrait--detail' : ' person-portrait--card');
    $html = '<div class="' . $class . '">';
    if ($media === null) {
        return $html . '<div class="person-portrait-empty"><svg aria-hidden="true" viewBox="0 0 64 64" width="48" height="48" fill="none" stroke="currentColor" stroke-width="2"><circle cx="32" cy="21" r="11"/><path d="M12 52c0-11 9-17 20-17s20 6 20 17"/></svg><span>Kein freigegebenes Porträt</span></div></div>';
    }
    return $html . splitRenderPublicMedia($media, compactCredit: true, readingImage: $previewHref === null,
        previewHref: $previewHref) . '</div>';
}

function splitPersonSortName(array $page): string
{
    $name = splitPersonField($page, 'person_sort_name') ?: $page['title'];
    return strtr(mb_strtolower($name, 'UTF-8'), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
}

function splitPersonDirectoryParametersValid(array $pages): bool
{
    $query = $_GET['q'] ?? '';
    $sort = $_GET['sort'] ?? 'title';
    $page = $_GET['page'] ?? '1';
    $topic = $_GET['thema'] ?? '';
    $ids = array_column(array_filter($pages, static fn(array $p): bool => $p['role_key'] === 'topic'), 'content_id');
    return is_string($query) && strlen($query) <= 128 && mb_check_encoding($query, 'UTF-8')
        && is_string($sort) && in_array($sort, ['title', 'title_desc'], true)
        && is_string($page) && preg_match('/\A[1-9][0-9]{0,4}\z/D', $page) === 1 && (int) $page <= 20001
        && is_string($topic) && ($topic === '' || in_array($topic, $ids, true));
}

function splitPersonDirectoryEntries(array $pages, string $query = '', bool $descending = false, string $topic = ''): array
{
    $entries = array_values(array_filter($pages, static function (array $page) use ($query, $topic): bool {
        if ($page['role_key'] !== 'person' || !empty($page['public_unlisted'])
            || ($topic !== '' && !in_array($topic, $page['topic_ids'], true))) {
            return false;
        }
        $text = implode(' ', [$page['title'], $page['summary'] ?? '', splitPersonField($page, 'person_sort_name'),
            splitPersonField($page, 'person_life_dates'), splitPersonField($page, 'person_role'),
            splitPersonField($page, 'person_place')]);
        return $query === '' || mb_stripos($text, $query, 0, 'UTF-8') !== false;
    }));
    usort($entries, static function (array $a, array $b) use ($descending): int {
        $cmp = strnatcmp(splitPersonSortName($a), splitPersonSortName($b))
            ?: strcmp($a['content_id'], $b['content_id']);
        return $descending ? -$cmp : $cmp;
    });
    return $entries;
}

function splitRenderPersonDirectory(array $pages, ?string $language): void
{
    if (!splitPersonDirectoryParametersValid($pages)) {
        http_response_code(400);
        echo '<h1>Ungültige Personenübersicht</h1><p>Bitte Suchbegriff oder Filter prüfen.</p>';
        return;
    }
    $query = trim($_GET['q'] ?? '');
    $sort = $_GET['sort'] ?? 'title';
    $topic = $_GET['thema'] ?? '';
    $page = (int) ($_GET['page'] ?? 1);
    $entries = splitPersonDirectoryEntries($pages, $query, $sort === 'title_desc', $topic);
    $lang = $language === null ? '' : '&amp;sprache=' . rawurlencode($language);
    echo '<section class="atlas-listing atlas-person-directory"><header class="atlas-catalog-hero">'
        . '<p class="atlas-eyebrow">Menschen und ihre Spuren</p><h1>Personenverzeichnis</h1>'
        . '<p>Belegte Namen, Lebenswege, Ortsbezüge und Verbindungen zu den veröffentlichten Inhalten. Das Register enthält keine privaten Kontakt- oder Familienangaben lebender Personen.</p></header>'
        . '<form class="atlas-listing-filter" action="index.php" method="get" role="search">'
        . '<input type="hidden" name="ansicht" value="personen">';
    if ($language !== null) {
        echo '<input type="hidden" name="sprache" value="' . h($language) . '">';
    }
    if ($topic !== '') {
        echo '<input type="hidden" name="thema" value="' . h($topic) . '">';
    }
    echo '<label>Person suchen <input type="search" name="q" maxlength="128" value="' . h($query)
        . '" placeholder="Name, Beruf oder Ort"></label><label>Sortierung <select name="sort">'
        . '<option value="title"' . ($sort === 'title' ? ' selected' : '') . '>Name A–Z</option>'
        . '<option value="title_desc"' . ($sort === 'title_desc' ? ' selected' : '') . '>Name Z–A</option></select></label>'
        . '<button type="submit">Suchen</button><a href="index.php?ansicht=personen' . $lang . '">Alle Personen</a></form>'
        . '<p class="atlas-listing-count">' . count($entries) . ' ' . (count($entries) === 1 ? 'Person' : 'Personen') . '</p>';
    $maxPage = max(1, (int) ceil(count($entries) / 24));
    if ($page > $maxPage || $entries === []) {
        echo '<p>Keine passenden Personen vorhanden.</p></section>';
        return;
    }
    echo '<ul class="content-list atlas-listing-results">';
    foreach (array_slice($entries, ($page - 1) * 24, 24) as $entry) {
        $url = 'index.php?seite=' . rawurlencode($entry['slug']) . $lang;
        echo '<li><article lang="' . h($entry['language']) . '" dir="auto">';
        echo splitRenderPersonPortrait($entry, html_entity_decode($url, ENT_QUOTES, 'UTF-8'));
        echo '<div><h2><a href="' . $url . '">' . h($entry['title']) . '</a></h2>';
        $details = array_filter([splitPersonField($entry, 'person_life_dates'), splitPersonField($entry, 'person_role'),
            splitPersonField($entry, 'person_place')], static fn(string $text): bool => $text !== '');
        if ($details !== []) {
            echo '<p class="atlas-entry-meta">' . h(implode(' · ', $details)) . '</p>';
        }
        if (is_string($entry['summary']) && $entry['summary'] !== '') {
            echo '<p>' . h($entry['summary']) . '</p>';
        }
        echo '</div></article></li>';
    }
    echo '</ul>';
    if ($maxPage > 1) {
        echo '<nav aria-label="Personenverzeichnis: Seiten">';
        foreach (array_unique([max(1,$page-1),$page,min($maxPage,$page+1)]) as $number) {
            $params = ['ansicht'=>'personen','sort'=>$sort,'q'=>$query,'page'=>$number,'thema'=>$topic];
            if ($language !== null) { $params['sprache'] = $language; }
            echo '<a href="index.php?' . h(http_build_query($params, '', '&', PHP_QUERY_RFC3986)) . '"'
                . ($number === $page ? ' aria-current="page"' : '') . '>' . $number . '</a> ';
        }
        echo '</nav>';
    }
    echo '</section>';
}
