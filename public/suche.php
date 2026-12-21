<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/search.php';
starterHeaders();

/** Public links are built-in routes or checked, site-selected public classic pages. */
function starterSearchLinks(bool $featured): array
{
    $links = $featured ? ['Themen'=>'topics.php', 'Bibliothek'=>'structured.php?type=chapter',
        'Chronologie'=>'chronologie.php'] : ['Themen'=>'topics.php', 'Sammlungen'=>'structured.php',
        'Bibliothek'=>'structured.php?type=chapter', 'Chronologie'=>'chronologie.php'];
    if (!function_exists('hybridCmsSiteSearchLinks')) {
        return $links;
    }
    foreach (array_slice(hybridCmsSiteSearchLinks($featured), 0, 12, true) as $label => $url) {
        if (!is_string($label) || !is_string($url) || strlen($url) > 160) { continue; }
        if (preg_match('/\Aindex\.php\?seite=([a-z0-9]+(?:-[a-z0-9]+)*)\z/D', $url, $parts)) {
            if (starterStorage()->publicPage($parts[1]) !== null) { $links[$label] = $url; }
        } elseif (preg_match('/\A[a-z0-9][a-z0-9-]{0,80}\.php\z/D', $url)
                  && function_exists('hybridCmsSiteSitemapRoutes')
                  && in_array($url, hybridCmsSiteSitemapRoutes(), true)) {
            $links[$label] = $url;
        }
    }
    return $links;
}

try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        starterPage('Methode nicht erlaubt');
        echo '<h1>Methode nicht erlaubt</h1>';
        starterEnd();
        return;
    }
    $query = $_GET['q'] ?? '';
    $topic = $_GET['topic'] ?? '';
    $valid = is_string($query) && is_string($topic) && mb_check_encoding($query, 'UTF-8')
        && strlen($query) <= 500 && strlen($topic) <= 100;
    if (!$valid) {
        http_response_code(400);
        $query = '';
        $topic = '';
        $search = ['results' => [], 'facets' => [], 'message' => 'Bitte gültige Suchparameter eingeben.'];
    } elseif (trim($query) === '' && $topic !== '') {
        $search = \HybridCms\Search\searchByTopic($topic);
    } else {
        $search = \HybridCms\Search\searchContent($query, ['topic' => $topic]);
        if (trim($query) === '' && $topic === '') {
            $search['facets'] = \HybridCms\Search\searchIndex('', [], false)['facets'];
        }
    }
    if ($topic !== '' && !in_array($topic, array_column($search['facets'], 'slug'), true)
        && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $topic)) {
        $selectedTopic = starterStorage()->structuredItemBySlug($topic, true);
        if ($selectedTopic !== null && $selectedTopic->type === \HybridCms\Content\StructuredType::topic
            && \HybridCms\Content\isPubliclyVisible($selectedTopic->toArray())) {
            $search['facets'][] = ['slug' => $selectedTopic->slug, 'title' => $selectedTopic->title, 'count' => 0];
        }
    }
    starterPage('Suche');
    starterBreadcrumb([
        ['label' => 'Startseite', 'href' => 'index.php'],
        ['label' => 'Suche'],
    ]);
    echo '<article class="public-site-search-page">';
    echo '<header class="public-site-search-header">';
    echo '<p class="eyebrow">Volltextsuche</p><h1>Suche</h1>';
    echo '<p class="lead">Finde Seiten, Beiträge, Themen, Kapitel und Quellen.</p>';
    echo '</header>';
    echo '<form action="suche" method="get" class="public-site-search-form public-search">';
    echo '<label for="search-query">Suchbegriff</label>';
    echo '<div class="public-site-search-field"><input id="search-query" type="search" name="q" maxlength="500" value="' . h($query) . '" placeholder="Name, Ort, Thema oder Stichwort"><button type="submit">Suchen</button></div>';
    echo '<label for="search-topic">Thema eingrenzen</label><select id="search-topic" name="topic"><option value="">Alle Themen</option>';
    foreach ($search['facets'] as $facet) {
        $selected = $facet['slug'] === $topic ? ' selected' : '';
        echo '<option value="' . h($facet['slug']) . '"' . $selected . '>' . h($facet['title']) . ' (' . $facet['count'] . ')</option>';
    }
    echo '</select></form>';
    echo '<nav class="public-collection-links" aria-label="Direkte Nachschlagewege">';
    foreach (starterSearchLinks(false) as $label => $url) {
        echo '<a href="' . h($url) . '">' . h($label) . '</a>';
    }
    echo '</nav>';
    if ($search['message'] !== '') {
        echo '<p class="public-empty" role="status"><strong>' . h($search['message']) . '</strong></p>';
        if (trim($query) === '' && $topic === '') {
            echo '<section class="public-site-search-start" aria-labelledby="search-start-heading">';
            echo '<header><p class="eyebrow">Beliebte Einstiegspunkte</p><h2 id="search-start-heading">Wohin möchtest du?</h2></header>';
            echo '<div class="public-site-search-start-grid">';
            foreach (starterSearchLinks(true) as $label => $url) {
                echo '<a href="' . h($url) . '"><strong>' . h($label) . '</strong><span>Direkt öffnen →</span></a>';
            }
            echo '</div></section>';
        }
    } else {
        $groups = [
            'post' => ['Beiträge', []],
            'page' => ['Seiten', []],
            'chapter' => ['Kapitel & Bibliothek', []],
            'source' => ['Quellen', []],
            'reference' => ['Referenzen', []],
            'project' => ['Projekte', []],
            'service' => ['Leistungen', []],
            'topic' => ['Themen', []],
        ];
        foreach ($search['results'] as $item) {
            $type = $item['type'];
            if (!isset($groups[$type])) { $groups[$type] = ['Weitere Inhalte', []]; }
            $groups[$type][1][] = $item;
        }
        echo '<section class="public-site-search-results" aria-labelledby="search-results-heading">';
        echo '<header><h2 id="search-results-heading">' . count($search['results']) . ' Treffer</h2>';
        if (trim($query) !== '') echo '<p>Ergebnisse für „' . h($query) . '“</p>';
        echo '</header>';
        foreach ($groups as $group) {
            [$label, $items] = $group;
            if ($items === []) continue;
            echo '<section class="public-site-search-group" aria-label="' . h($label) . '">';
            echo '<h3>' . h($label) . ' <span>' . count($items) . '</span></h3><ul class="public-site-search-grid">';
            foreach ($items as $item) {
                echo '<li><a href="' . h($item['url']) . '"><span class="eyebrow">' . h($groups[$item['type']][0] ?? 'Inhalt') . '</span>';
                echo '<strong class="public-site-search-title">' . h($item['title']) . '</strong>';
            if ($item['topics']) {
                    echo '<span class="public-site-search-topic">' . h(implode(' · ', array_column($item['topics'], 'title'))) . '</span>';
            }
                echo '<span class="public-site-search-action">Inhalt öffnen →</span></a></li>';
            }
            echo '</ul></section>';
        }
        echo '</section>';
    }
    echo '</article>';
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
