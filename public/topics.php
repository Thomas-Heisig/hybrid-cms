<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/relations.php';
starter_headers();

try {
    $store = starter_storage();
    $slug = $_GET['slug'] ?? null;
    if ($slug !== null) {
        $topic = is_string($slug) && strlen($slug) <= 100 &&
            preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)
            ? $store->structuredItemBySlug($slug, true) : null;
        if ($topic === null || $topic->type !== \HybridCms\Content\StructuredType::topic) {
            http_response_code(404);
            starter_page('Thema nicht gefunden');
            echo '<h1>Thema nicht gefunden</h1><p>Dieses Thema ist nicht verfügbar.</p>';
        } else {
            starter_page($topic->title, schemaContent: $topic->toArray());
            echo '<article><h1>' . h($topic->title) . '</h1>';
            if ($topic->summary !== '') { echo '<p class="lead">' . h($topic->summary) . '</p>'; }
            if ($topic->body !== '') { echo '<div class="article-body">' . render_body($topic->body, 'plain') . '</div>'; }
            $items = \HybridCms\Content\getItemsForTopic($topic);
            echo '<section aria-labelledby="topic-items-heading"><h2 id="topic-items-heading">Inhalte zu diesem Thema</h2>';
            if (!$items) { echo '<p>Derzeit sind keine veröffentlichten Inhalte zugeordnet.</p>'; }
            else {
                echo '<ul class="starter-list">';
                foreach ($items as $item) {
                    echo '<li><p class="eyebrow">' . h($item->type->value) . '</p><a href="structured.php?slug=' .
                        rawurlencode($item->slug) . '">' . h($item->title) . '</a>';
                    if ($item->summary !== '') { echo '<p>' . h($item->summary) . '</p>'; }
                    echo '</li>';
                }
                echo '</ul>';
            }
            echo '</section></article>';
        }
    } else {
        $topics = $store->structuredItems(true, \HybridCms\Content\StructuredType::topic);
        starter_page('Themen');
        echo '<h1>Themen</h1>';
        if (!$topics) { echo '<p>Hier erscheinen veröffentlichte Themen.</p>'; }
        else {
            echo '<ul class="starter-list">';
            foreach ($topics as $topic) {
                echo '<li><a href="topics.php?slug=' . rawurlencode($topic->slug) . '">' . h($topic->title) . '</a>';
                if ($topic->summary !== '') { echo '<p>' . h($topic->summary) . '</p>'; }
                echo '</li>';
            }
            echo '</ul>';
        }
    }
    starter_end();
} catch (Throwable $error) {
    starter_error($error);
}
