<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/search.php';
starterHeaders();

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
    echo '<nav class="public-collection-links" aria-label="Direkte Nachschlagewege"><a href="topics.php">Themen</a><a href="structured.php">Sammlungen</a><a href="structured.php?type=chapter">Bibliothek</a><a href="chronologie.php">Chronologie</a></nav>';
    echo '<h1>Suche</h1><form action="suche" method="get" class="public-search">';
    echo '<label for="search-query">Suchbegriff</label><input id="search-query" type="search" name="q" maxlength="500" value="' . h($query) . '">';
    echo '<label for="search-topic">Thema</label><select id="search-topic" name="topic"><option value="">Alle Themen</option>';
    foreach ($search['facets'] as $facet) {
        $selected = $facet['slug'] === $topic ? ' selected' : '';
        echo '<option value="' . h($facet['slug']) . '"' . $selected . '>' . h($facet['title']) . ' (' . $facet['count'] . ')</option>';
    }
    echo '</select><button type="submit">Suchen</button></form>';
    if ($search['message'] !== '') {
        echo '<p class="public-empty" role="status"><strong>' . h($search['message']) . '</strong></p>';
    } else {
        echo '<p class="public-filter-count">' . count($search['results']) . ' Treffer</p><ul class="public-card-grid">';
        foreach ($search['results'] as $item) {
            echo '<li><a href="' . h($item['url']) . '"><span class="public-card-title">' . h($item['title']) . '</span>';
            if ($item['topics']) {
                echo '<p class="public-card-excerpt">' . h(implode(', ', array_column($item['topics'], 'title'))) . '</p>';
            }
            echo '<span class="public-card-link">Inhalt ansehen →</span></a></li>';
        }
        echo '</ul>';
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
