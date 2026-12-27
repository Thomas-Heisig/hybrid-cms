<?php
declare(strict_types=1);

function splitAtlasPlaces(array $pages): array
{
    $buildingTopics = [];
    foreach ($pages as $page) {
        if ($page['role_key'] === 'topic' && $page['slug'] === 'orte') {
            $buildingTopics[] = $page['content_id'];
        }
    }
    return array_values(array_filter($pages, static fn(array $page): bool =>
        $page['role_key'] === 'place'
        || ($page['role_key'] === 'post' && array_intersect($page['topic_ids'], $buildingTopics) !== [])));
}

function splitAtlasPlaceField(array $page, string $key): mixed
{
    foreach ($page['public_fields'] as $field) {
        if ($field['field_key'] === $key) {
            return $field['value'];
        }
    }
    return null;
}

function splitAtlasPlaceCategory(array $page): string
{
    $category = splitAtlasPlaceField($page, 'ortskategorie');
    return is_string($category) && trim($category) !== '' && strlen($category) <= 120
        && mb_check_encoding($category, 'UTF-8')
        ? trim($category) : ($page['role_key'] === 'place' ? 'Ortsteile' : 'Gebäude und Einzelorte');
}

function splitAtlasPlaceCoordinates(array $page): ?array
{
    $latitude = splitAtlasPlaceField($page, 'latitude');
    $longitude = splitAtlasPlaceField($page, 'longitude');
    if ($latitude === null && $longitude === null && in_array($page['role_key'] ?? '', ['place', 'post'], true)
        && isset($page['body_json'], $page['body_format'])) {
        $body = splitPlainBody($page['body_json'], 200000);
        $latPattern = '/^[ \t]*(?:[-*][ \t]*)?\**(?:Breite|Breitengrad|latitude)\**[ \t]*[:=][ \t]*\**[ \t]*([+-]?\d{1,2}[.,]\d+)\**[ \t]*(?:°)?[ \t]*$/imu';
        $lonPattern = '/^[ \t]*(?:[-*][ \t]*)?\**(?:Länge|Längengrad|longitude)\**[ \t]*[:=][ \t]*\**[ \t]*([+-]?\d{1,3}[.,]\d+)\**[ \t]*(?:°)?[ \t]*$/imu';
        if (preg_match_all($latPattern, $body, $latMatches) === 1
            && preg_match_all($lonPattern, $body, $lonMatches) === 1) {
            $latitude = str_replace(',', '.', $latMatches[1][0]);
            $longitude = str_replace(',', '.', $lonMatches[1][0]);
        }
    }
    if ((!is_string($latitude) && !is_int($latitude) && !is_float($latitude))
        || (!is_string($longitude) && !is_int($longitude) && !is_float($longitude))
        || !is_numeric($latitude) || !is_numeric($longitude)) {
        return null;
    }
    $latitude = (float) $latitude;
    $longitude = (float) $longitude;
    return is_finite($latitude) && is_finite($longitude)
        && abs($latitude) <= 90 && abs($longitude) <= 180 ? [$latitude, $longitude] : null;
}

function splitAtlasPlacesCategoriesValid(array $pages, mixed $selected): bool
{
    if (!is_array($selected) || !array_is_list($selected) || count($selected) > 30) {
        return false;
    }
    $available = array_fill_keys(array_map('splitAtlasPlaceCategory', splitAtlasPlaces($pages)), true);
    $seen = [];
    foreach ($selected as $category) {
        if (!is_string($category) || !isset($available[$category]) || isset($seen[$category])) {
            return false;
        }
        $seen[$category] = true;
    }
    return true;
}

function splitAtlasPlacesHref(
    ?string $language, string $query, string $sort, string $topic, array $categories, int $page,
    string $display, string $anchor = 'orte-ergebnisse'
): string {
    $params = ['ansicht' => 'orte', 'sort' => $sort, 'page' => $page, 'darstellung' => $display];
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        $params['sprache'] = $language ?? '';
    }
    if ($query !== '') {
        $params['q'] = $query;
    }
    if ($topic !== '') {
        $params['thema'] = $topic;
    }
    if ($categories !== []) {
        $params['kategorie'] = $categories;
    }
    return 'index.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) . '#' . $anchor;
}

function splitAtlasCoordinateIsTentative(array $page): bool
{
    $source = splitAtlasPlaceField($page, 'map_source');
    return splitAtlasPlaceField($page, 'latitude') === null
        || splitAtlasPlaceField($page, 'longitude') === null
        || (is_string($source) && str_contains($source, 'noch nicht unabhängig'));
}

function splitRenderAtlasMapPoints(array $points, string $languageQuery): void
{
    $lats = array_column($points, 'lat');
    $lons = array_column($points, 'lon');
    $minLat = min($lats);
    $maxLat = max($lats);
    $minLon = min($lons);
    $maxLon = max($lons);
    echo '<svg viewBox="0 0 800 320" role="group" aria-label="Schematische Lageübersicht">'
        . '<rect x="0" y="0" width="800" height="320" class="atlas-places-map-background"/>';
    foreach ($points as $point) {
        $x = $minLon === $maxLon ? 400 : 35 + 730 * ($point['lon'] - $minLon) / ($maxLon - $minLon);
        $y = $minLat === $maxLat ? 160 : 285 - 250 * ($point['lat'] - $minLat) / ($maxLat - $minLat);
        echo '<a href="index.php?seite=' . rawurlencode($point['page']['slug']) . $languageQuery . '" aria-label="'
            . h($point['page']['title']) . '"><title>' . h($point['page']['title']) . '</title><circle cx="'
            . number_format($x, 2, '.', '') . '" cy="' . number_format($y, 2, '.', '') . '" r="8"/></a>';
    }
    echo '</svg>';
}

function splitRenderAtlasPlacesMap(array $items, string $languageQuery = ''): void
{
    $points = [];
    $tentative = [];
    foreach ($items as $item) {
        $coordinates = splitAtlasPlaceCoordinates($item);
        if ($coordinates !== null) {
            $point = ['page' => $item, 'lat' => $coordinates[0], 'lon' => $coordinates[1]];
            if (splitAtlasCoordinateIsTentative($item)) {
                $tentative[] = $point;
            } else {
                $points[] = $point;
            }
        }
    }
    echo '<div id="orte-karte" class="atlas-places-map">';
    if ($points === []) {
        echo '<div class="atlas-places-map-empty"><strong>Noch keine Kartenpunkte verfügbar</strong>'
            . '<span>Für diese Auswahl sind keine gesicherten öffentlichen Koordinaten hinterlegt.</span></div>';
    } else {
        splitRenderAtlasMapPoints($points, $languageQuery);
    }
    echo '<p class="atlas-places-map-note">'
        . ($points === [] ? 'Alle Einträge sind in der Liste verfügbar.'
            : 'Schematische Lageübersicht ohne Kartengrundlage. ' . count($points) . ' von ' . count($items)
                . ' Einträgen mit veröffentlichten Koordinaten; alle stehen in der Liste.')
        . '</p>';
    if ($tentative !== []) {
        echo '<details class="atlas-tentative-map"><summary>' . count($tentative)
            . ' ungeprüfte Koordinaten aus Beiträgen anzeigen</summary>'
            . '<p>Diese Angaben sind Recherchehinweise, keine bestätigten Objektlagen. Bitte nicht zur Navigation verwenden.</p>';
        splitRenderAtlasMapPoints($tentative, $languageQuery);
        echo '</details>';
    }
    echo '</div>';
}

function splitRenderAtlasPlaces(array $pages, ?string $language): void
{
    $settings = splitThemeEffectiveSettings('heimatatlas');
    $query = trim($_GET['q'] ?? '');
    $sort = $_GET['sort'] ?? 'relevance';
    $topic = $_GET['thema'] ?? '';
    $categories = $_GET['kategorie'] ?? [];
    $display = $_GET['darstellung'] ?? 'karte';
    $requestedPage = (int) ($_GET['page'] ?? '1');
    $places = splitAtlasPlaces($pages);
    $topics = [];
    foreach ($pages as $item) {
        if ($item['role_key'] === 'topic') {
            $topics[$item['content_id']] = $item['title'];
        }
    }
    $categoryCounts = [];
    foreach ($places as $item) {
        $categoryCounts[splitAtlasPlaceCategory($item)] = 0;
    }
    $matching = array_values(array_filter($places, static function (array $item) use ($query, $topic): bool {
        if ($topic !== '' && !in_array($topic, $item['topic_ids'], true)) {
            return false;
        }
        $text = $item['title'] . ' ' . ($item['summary'] ?? '');
        foreach (['ortsteil', 'adresse'] as $key) {
            $value = splitAtlasPlaceField($item, $key);
            if (is_string($value)) {
                $text .= ' ' . $value;
            }
        }
        return $query === '' || mb_stripos($text, $query, 0, 'UTF-8') !== false;
    }));
    foreach ($matching as $item) {
        $categoryCounts[splitAtlasPlaceCategory($item)]++;
    }
    uksort($categoryCounts, static fn(string $a, string $b): int =>
        strcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8')));
    $items = array_values(array_filter($matching, static fn(array $item): bool =>
        $categories === [] || in_array(splitAtlasPlaceCategory($item), $categories, true)));
    if ($sort === 'title') {
        usort($items, static fn(array $a, array $b): int =>
            strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'))
            ?: strcmp($a['content_id'], $b['content_id']));
    } elseif ($sort === 'oldest') {
        $items = array_reverse($items);
    } elseif ($sort === 'relevance' && $query !== '') {
        usort($items, static function (array $a, array $b) use ($query): int {
            $rank = static function (array $item) use ($query): int {
                if (mb_strtolower($item['title'], 'UTF-8') === mb_strtolower($query, 'UTF-8')) {
                    return 0;
                }
                $position = mb_stripos($item['title'], $query, 0, 'UTF-8');
                return $position === 0 ? 1 : ($position === false ? 3 : 2);
            };
            return $rank($a) <=> $rank($b) ?: strcmp($a['title'], $b['title']);
        });
    }
    $languageQuery = $language === null ? (array_key_exists('sprache', $_GET) ? '&amp;sprache=' : '') : '&amp;sprache=' . rawurlencode($language);
    $countLabel = count($items) . (count($items) === 1 ? ' Ort oder Bauwerk' : ' Orte und Bauwerke');

    echo '<section class="atlas-places"><form method="get" action="index.php">'
        . '<input type="hidden" name="ansicht" value="orte">';
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    echo '<input type="hidden" name="darstellung" value="' . h($display) . '">'
        . '<header class="atlas-places-hero"><p class="atlas-eyebrow">Geschichte entdecken</p><h1>'
        . h($settings['places_title'] ?? 'Orte entdecken') . '</h1>'
        . '<p>Ortsteile, Bauwerke und weitere Orte mit Geschichte und Quellen entdecken.</p>'
        . '<div class="atlas-places-search"><label class="atlas-sr-only" for="places-search">Ort oder Bauwerk suchen</label>'
        . '<input id="places-search" type="search" name="q" maxlength="128" value="' . h($query)
        . '" placeholder="Ort oder Bauwerk suchen"><button type="submit">Suchen</button></div></header>'
        . '<h2 class="atlas-section-title atlas-places-count">' . $countLabel . '</h2>'
        . '<div class="atlas-places-layout' . ($display === 'liste' ? ' atlas-places-list-mode' : '')
        . '"><aside class="atlas-places-filters"><fieldset><legend>Orte filtern</legend>'
        . '<p>Ohne Auswahl werden alle Kategorien angezeigt.</p>';
    foreach ($categoryCounts as $category => $count) {
        $category = (string) $category;
        echo '<label><input type="checkbox" name="kategorie[]" value="' . h($category) . '"'
            . (in_array($category, $categories, true) ? ' checked' : '') . '><span>' . h($category)
            . '</span><small>' . $count . '</small></label>';
    }
    echo '</fieldset>';
    if ($topics !== []) {
        echo '<label class="atlas-places-topic">Thema <select name="thema"><option value="">Alle Themen</option>';
        foreach ($topics as $id => $label) {
            echo '<option value="' . h($id) . '"' . ($topic === $id ? ' selected' : '') . '>' . h($label) . '</option>';
        }
        echo '</select></label>';
    }
    echo '<button type="submit">Filter anwenden</button> <a href="'
        . h(splitAtlasPlacesHref($language, '', 'relevance', '', [], 1, 'karte', 'orte-ansicht')) . '">Zurücksetzen</a></aside>'
        . '<div id="orte-ansicht"><nav class="atlas-places-navigation" aria-label="Orte auf Karte oder in Liste">';
    foreach (['karte' => 'Karte', 'liste' => 'Liste'] as $value => $label) {
        echo '<a href="' . h(splitAtlasPlacesHref($language, $query, $sort, $topic, $categories, $requestedPage,
            $value, 'orte-ansicht')) . '"' . ($display === $value ? ' aria-current="page"' : '') . '>' . h($label) . '</a>';
    }
    echo '</nav>';
    if ($display === 'karte') {
        splitRenderAtlasPlacesMap($items, $languageQuery);
    }
    echo '</div></div><div class="atlas-places-results-header" id="orte-ergebnisse"><h2>Orte und Bauwerke</h2>'
        . '<label for="places-sort">Sortieren</label><select id="places-sort" name="sort">';
    foreach (['relevance' => 'Relevanz', 'recent' => 'Neueste zuerst', 'oldest' => 'Älteste zuerst', 'title' => 'Titel A–Z'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($sort === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select><button type="submit">Anwenden</button></div></form>';
    if ($items === []) {
        echo '<p>Keine passenden veröffentlichten Orte oder Bauwerke gefunden.</p></section>';
        return;
    }
    $pageSize = 24;
    $lastPage = (int) ceil(count($items) / $pageSize);
    if ($requestedPage > $lastPage) {
        echo '<p>Diese Ergebnisseite ist nicht verfügbar. <a href="'
            . h(splitAtlasPlacesHref($language, $query, $sort, $topic, $categories, 1, $display))
            . '">Zur ersten Seite</a></p></section>';
        return;
    }
    echo '<ul class="content-list atlas-listing-results atlas-places-results">';
    foreach (array_slice($items, ($requestedPage - 1) * $pageSize, $pageSize) as $item) {
        echo '<li><article lang="' . h($item['language']) . '" dir="auto">';
        if (isset($item['public_media'][0])) {
            echo splitRenderPublicMedia($item['public_media'][0], compactCredit: true, previewHref: splitAtlasLinkHref('index.php?seite=' . rawurlencode($item['slug']), $languageQuery));
        } else {
            echo splitAtlasCardPlaceholder(splitAtlasLinkHref('index.php?seite=' . rawurlencode($item['slug']), $languageQuery));
        }
        echo '<div><p class="atlas-places-badge">' . h(splitAtlasPlaceCategory($item)) . '</p><h3><a href="index.php?seite='
            . rawurlencode($item['slug']) . $languageQuery . '">' . h($item['title']) . '</a></h3>';
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        $location = [];
        foreach (['ortsteil' => 'Ortsteil: ', 'adresse' => ''] as $key => $prefix) {
            $value = splitAtlasPlaceField($item, $key);
            if (is_string($value) && trim($value) !== '') {
                $location[] = $prefix . trim($value);
            }
        }
        if ($location !== []) {
            echo '<p class="atlas-places-location">' . h(implode(' · ', $location)) . '</p>';
        }
        echo '</div></article></li>';
    }
    echo '</ul>';
    if ($lastPage > 1) {
        echo '<nav class="atlas-pagination" aria-label="Ergebnisseiten">';
        if ($requestedPage > 1) {
            echo '<a href="' . h(splitAtlasPlacesHref($language, $query, $sort, $topic, $categories, $requestedPage - 1, $display)) . '">← Zurück</a>';
        }
        echo '<span>Seite ' . $requestedPage . ' von ' . $lastPage . '</span>';
        if ($requestedPage < $lastPage) {
            echo '<a href="' . h(splitAtlasPlacesHref($language, $query, $sort, $topic, $categories, $requestedPage + 1, $display)) . '">Weiter →</a>';
        }
        echo '</nav>';
    }
    echo '</section>';
}
