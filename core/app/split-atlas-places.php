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
        || !is_string($source) || trim($source) === ''
        || str_contains(mb_strtolower($source, 'UTF-8'), 'noch nicht unabhängig')
        || str_contains(mb_strtolower($source, 'UTF-8'), 'ungeprüft');
}

/** Locally supplied, site-specific public map data; no remote requests from visitors. */
function splitAtlasMapConfig(): ?array
{
    try {
        $path = splitSiteConfigFile('atlas-map.json');
        if (is_link($path) || !is_readable($path) || !is_file($path)) {
            return null;
        }
        $json = file_get_contents($path, false, null, 0, 1000001);
        if (!is_string($json) || strlen($json) > 1000000) {
            return null;
        }
        $config = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        return is_array($config) && splitAtlasMapConfigValid($config) ? $config : null;
    } catch (Throwable) {
        return null;
    }
}

function splitAtlasMapCoordinateValid(mixed $value): bool
{
    return is_array($value) && array_is_list($value) && count($value) === 2
        && (is_float($value[0]) || is_int($value[0])) && (is_float($value[1]) || is_int($value[1]))
        && is_finite((float) $value[0]) && is_finite((float) $value[1])
        && abs($value[0]) <= 180 && abs($value[1]) <= 90;
}

function splitAtlasMapSourceValid(mixed $source): bool
{
    return is_array($source) && is_string($source['title'] ?? null) && trim($source['title']) !== ''
        && strlen($source['title']) <= 600 && is_string($source['url'] ?? null)
        && strlen($source['url']) <= 1000 && filter_var($source['url'], FILTER_VALIDATE_URL) !== false
        && parse_url($source['url'], PHP_URL_SCHEME) === 'https';
}

function splitAtlasMapConfigValid(array $config): bool
{
    $bounds = $config['bounds'] ?? null;
    $regions = $config['regions'] ?? null;
    if (($config['schema_version'] ?? null) !== 1 || !is_array($bounds) || !array_is_list($bounds)
        || count($bounds) !== 4 || !splitAtlasMapCoordinateValid(array_slice($bounds, 0, 2))
        || !splitAtlasMapCoordinateValid(array_slice($bounds, 2, 2)) || $bounds[0] >= $bounds[2]
        || $bounds[1] >= $bounds[3] || !is_string($config['image'] ?? null)
        || preg_match('/\Aatlas-map-[a-z0-9-]+\.(?:png|webp|jpg)\z/D', $config['image']) !== 1
        || !is_array($regions) || !array_is_list($regions) || count($regions) > 50
        || !splitAtlasMapSourceValid($config['image_source'] ?? null)
        || !splitAtlasMapSourceValid($config['boundary_source'] ?? null)) {
        return false;
    }
    $vertices = 0;
    foreach ($regions as $region) {
        if (!is_array($region) || !is_string($region['name'] ?? null) || trim($region['name']) === ''
            || strlen($region['name']) > 120 || !splitAtlasMapCoordinateValid($region['label'] ?? null)
            || !is_array($region['polygons'] ?? null) || !array_is_list($region['polygons'])
            || $region['polygons'] === []) {
            return false;
        }
        foreach ($region['polygons'] as $polygon) {
            if (!is_array($polygon) || !array_is_list($polygon) || $polygon === []) {
                return false;
            }
            foreach ($polygon as $ring) {
                if (!is_array($ring) || !array_is_list($ring) || count($ring) < 4
                    || $ring[0] !== $ring[count($ring) - 1]) {
                    return false;
                }
                $vertices += count($ring);
                if ($vertices > 20000) {
                    return false;
                }
                foreach ($ring as $coordinate) {
                    if (!splitAtlasMapCoordinateValid($coordinate)
                        || $coordinate[0] < $bounds[0] || $coordinate[0] > $bounds[2]
                        || $coordinate[1] < $bounds[1] || $coordinate[1] > $bounds[3]) {
                        return false;
                    }
                }
            }
        }
    }
    return true;
}

function splitAtlasMapExtent(array $points, ?array $config): array
{
    $lats = array_column($points, 'lat');
    $lons = array_column($points, 'lon');
    if ($config !== null) {
        [$west, $south, $east, $north] = $config['bounds'];
        $lats = array_merge($lats, [$south, $north]);
        $lons = array_merge($lons, [$west, $east]);
    }
    $west = min($lons);
    $east = max($lons);
    $south = min($lats);
    $north = max($lats);
    if ($config === null || [$west, $south, $east, $north] !== $config['bounds']) {
        $padLon = max(.001, ($east - $west) * .04);
        $padLat = max(.001, ($north - $south) * .04);
        $west -= $padLon;
        $east += $padLon;
        $south -= $padLat;
        $north += $padLat;
    }
    return [$west, $south, $east, $north];
}

function splitAtlasMapLayerControl(string $key, string $label, bool $checked = true): string
{
    return '<label><input type="checkbox" data-atlas-layer="' . h($key) . '"'
        . ($checked ? ' checked' : '') . '> ' . h($label) . '</label>';
}

function splitRenderAtlasMapRegions(array $regions, callable $project): void
{
    echo '<g data-map-layer="regions" class="atlas-map-regions">';
    foreach ($regions as $region) {
        echo '<g><title>Amtliche Gemarkung: ' . h($region['name']) . '</title>';
        foreach ($region['polygons'] as $polygon) {
            $segments = [];
            foreach ($polygon as $ring) {
                $segments[] = 'M' . implode(' L', array_map(static fn(array $coordinate): string =>
                    implode(' ', $project((float) $coordinate[0], (float) $coordinate[1])), $ring)) . ' Z';
            }
            echo '<path fill-rule="evenodd" d="' . h(implode(' ', $segments)) . '"/>';
        }
        [$x, $y] = $project((float) $region['label'][0], (float) $region['label'][1]);
        echo '<text x="' . $x . '" y="' . $y . '" text-anchor="middle" class="atlas-map-region-label">'
            . h($region['name']) . '</text></g>';
    }
    echo '</g>';
}

function splitRenderAtlasMapPoints(array $points, string $languageQuery, callable $project, string $layer): void
{
    echo '<g data-map-layer="' . h($layer) . '" class="atlas-map-points atlas-map-' . h($layer) . '">';
    foreach ($points as $point) {
        [$x, $y] = $project($point['lon'], $point['lat']);
        $page = $point['page'];
        $label = $page['title'] . ($layer === 'tentative' ? ' – ungeprüfte Lage' : ' – Lage mit Quellenangabe');
        $source = splitAtlasPlaceField($page, 'map_source');
        $title = $label . (is_string($source) && $source !== '' ? ' · ' . $source : '');
        echo '<a href="index.php?seite=' . rawurlencode($page['slug']) . $languageQuery . '" aria-label="'
            . h($label) . '"><title>' . h($title) . '</title><g transform="translate(' . $x . ' ' . $y . ')">';
        if ($layer === 'tentative') {
            echo '<path class="atlas-map-marker" d="M0 -7 L7 0 L0 7 L-7 0 Z"/>';
        } elseif ($page['role_key'] === 'place') {
            echo '<circle class="atlas-map-marker" cx="0" cy="0" r="5"/>';
        } else {
            echo '<rect class="atlas-map-marker" x="-7" y="-7" width="14" height="14" rx="2"/>';
        }
        if ($layer !== 'tentative') {
            echo '<text class="atlas-map-point-label" x="9" y="-4">' . h($page['title']) . '</text>';
        }
        echo '</g></a>';
    }
    echo '</g>';
}

function splitRenderAtlasMapStreetLabels(array $points, callable $project): void
{
    echo '<g data-map-layer="streets" class="atlas-map-street-labels">';
    foreach ($points as $point) {
        $address = splitAtlasPlaceField($point['page'], 'adresse');
        if (is_string($address) && trim($address) !== '' && strlen($address) <= 120) {
            [$x, $y] = $project($point['lon'], $point['lat']);
            echo '<text x="' . $x . '" y="' . $y . '" dx="9" dy="12">' . h(trim($address)) . '</text>';
        }
    }
    echo '</g>';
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
    $allPoints = array_merge($points, $tentative);
    $config = splitAtlasMapConfig();
    echo '<link rel="stylesheet" href="assets/atlas-places-map.css">'
        . '<div id="orte-karte" class="atlas-places-map">';
    if ($allPoints === [] && $config === null) {
        echo '<div class="atlas-places-map-empty"><strong>Noch keine Kartenpunkte verfügbar</strong>'
            . '<span>Für diese Auswahl sind keine öffentlichen Koordinaten hinterlegt.</span></div>';
    } else {
        [$west, $south, $east, $north] = splitAtlasMapExtent($allPoints, $config);
        $height = $config === null ? 400 : max(320, min(1200, (int) round(800 * ($north - $south) / (($east - $west) * max(.15, cos(deg2rad(($south + $north) / 2)))))));
        $project = static fn(float $lon, float $lat): array => [
            number_format(800 * ($lon - $west) / ($east - $west), 2, '.', ''),
            number_format($height * ($north - $lat) / ($north - $south), 2, '.', ''),
        ];
        echo '<div class="atlas-map-controls" role="group" aria-label="Kartenebenen">'
            . splitAtlasMapLayerControl('verified', 'Quellengeprüfte Orte und Landmarken')
            . splitAtlasMapLayerControl('tentative', 'Ungeprüfte Recherchepunkte')
            . splitAtlasMapLayerControl('streets', 'Zusätzliche öffentliche Adressbeschriftungen', false);
        if ($config !== null) {
            echo splitAtlasMapLayerControl('regions', 'Amtliche Gemarkungen')
                . splitAtlasMapLayerControl('base', 'Topografische Karte mit Straßen und Beschriftung');
        }
        echo '</div><div class="atlas-map-legend" aria-label="Zeichenerklärung">'
            . '<span><i class="atlas-map-key atlas-map-key-verified"></i> Ortsnamenspunkt</span>'
            . '<span><i class="atlas-map-key atlas-map-key-landmark"></i> Landmarke mit Quelle</span>'
            . '<span><i class="atlas-map-key atlas-map-key-tentative"></i> Lage ungeprüft</span></div>'
            . '<div class="atlas-map-tools" hidden aria-label="Kartenausschnitt">'
            . '<button type="button" data-map-action="in" aria-label="Karte vergrößern">+</button>'
            . '<button type="button" data-map-action="out" aria-label="Karte verkleinern">−</button>'
            . '<button type="button" data-map-action="left" aria-label="Nach Westen">←</button>'
            . '<button type="button" data-map-action="up" aria-label="Nach Norden">↑</button>'
            . '<button type="button" data-map-action="down" aria-label="Nach Süden">↓</button>'
            . '<button type="button" data-map-action="right" aria-label="Nach Osten">→</button>'
            . '<button type="button" data-map-action="reset">Gesamtansicht</button></div>'
            . '<svg data-atlas-map viewBox="0 0 800 ' . $height . '" role="group" aria-label="Gemeinsame Ortskarte mit Ebenen">'
            . '<rect x="0" y="0" width="800" height="' . $height . '" class="atlas-places-map-background"/>';
        if ($config !== null) {
            [$left, $top] = $project((float) $config['bounds'][0], (float) $config['bounds'][3]);
            [$right, $bottom] = $project((float) $config['bounds'][2], (float) $config['bounds'][1]);
            echo '<g data-map-layer="base"><image href="assets/' . h($config['image']) . '" x="' . $left
                . '" y="' . $top . '" width="' . ($right - $left) . '" height="' . ($bottom - $top)
                . '" preserveAspectRatio="none"/></g>';
            splitRenderAtlasMapRegions($config['regions'], $project);
        }
        splitRenderAtlasMapPoints($tentative, $languageQuery, $project, 'tentative');
        splitRenderAtlasMapPoints($points, $languageQuery, $project, 'verified');
        splitRenderAtlasMapStreetLabels($points, $project);
        echo '</svg><p class="atlas-map-hint">Markierungen öffnen den jeweiligen Beitrag. Ungeprüfte Angaben sind keine Navigationsziele; amtliche Ortsnamenspunkte sind keine Gebäude- oder Katastervermessung.</p>';
        if ($config !== null) {
            echo '<p class="atlas-map-attribution"><a href="' . h($config['image_source']['url'])
                . '" target="_blank" rel="noopener noreferrer">' . h($config['image_source']['title']) . '</a> · '
                . '<a href="' . h($config['boundary_source']['url']) . '" target="_blank" rel="noopener noreferrer">'
                . h($config['boundary_source']['title']) . '</a> · <a href="https://creativecommons.org/licenses/by/4.0/" target="_blank" rel="noopener noreferrer">Lizenz CC BY 4.0</a>. '
                . 'Kartengrundlage und integrierte Straßenbeschriftungen sind gemeinsam umschaltbar; keine externen Kartenabfragen.</p>';
        }
        if ($allPoints !== []) {
            echo '<details class="atlas-map-index"><summary>Alle Kartenpunkte als Liste (' . count($allPoints) . ')</summary><ul>';
            foreach ($allPoints as $point) {
                $page = $point['page'];
                echo '<li><a href="index.php?seite=' . rawurlencode($page['slug']) . $languageQuery . '">'
                    . h($page['title']) . '</a> · ' . (splitAtlasCoordinateIsTentative($page) ? 'Lage ungeprüft' : 'Lage mit Quelle') . '</li>';
            }
            echo '</ul></details>';
        }
        echo '<script src="assets/atlas-places-map.js" defer></script>';
    }
    echo '<p class="atlas-places-map-note">'
        . ($allPoints === [] ? 'Alle Einträge sind in der Liste verfügbar.' : count($allPoints) . ' von ' . count($items)
            . ' Einträgen mit veröffentlichten Koordinaten: ' . count($points) . ' mit Quellenangabe, ' . count($tentative)
            . ' ungeprüft; alle stehen in der Liste.') . '</p></div>';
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
