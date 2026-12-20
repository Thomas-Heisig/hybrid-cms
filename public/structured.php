<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/relations.php';
starter_headers();

try {
    $store = starter_storage();
    $slug = $_GET['slug'] ?? null;
    if ($slug !== null) {
        $item = is_string($slug) && strlen($slug) <= 100 &&
            preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)
            ? $store->structuredItemBySlug($slug, true) : null;
        if ($item === null || $item->type === \HybridCms\Content\StructuredType::topic) {
            http_response_code(404);
            starter_page('Nicht gefunden');
            echo '<h1>Nicht gefunden</h1><p>Dieser Inhalt ist nicht verfügbar.</p>';
        } else {
            starter_page($item->title, schemaContent: $item->toArray());
            echo '<article><p class="eyebrow">' . h($item->type->value) . '</p><h1>' . h($item->title) . '</h1>';
            if ($item->summary !== '') { echo '<p class="lead">' . h($item->summary) . '</p>'; }
            if ($item->body !== '') { echo '<div class="article-body">' . render_body($item->body, 'plain') . '</div>'; }
            $topics = \HybridCms\Content\getTopicsFor($item);
            if ($topics) {
                echo '<section aria-labelledby="topics-heading"><h2 id="topics-heading">Themen</h2><ul>';
                foreach ($topics as $topic) {
                    echo '<li><a href="topics.php?slug=' . rawurlencode($topic->slug) . '">' . h($topic->title) . '</a></li>';
                }
                echo '</ul></section>';
            }
            $related = [];
            foreach ([\HybridCms\Content\RelationType::references, \HybridCms\Content\RelationType::partOf,
                \HybridCms\Content\RelationType::cites, \HybridCms\Content\RelationType::relatedTo] as $relationType) {
                foreach (\HybridCms\Content\getRelated($item->id, $relationType) as $target) {
                    $related[$target->id] = $target;
                }
            }
            if ($related) {
                echo '<section aria-labelledby="related-heading"><h2 id="related-heading">Verknüpfte Inhalte</h2><ul>';
                foreach ($related as $target) {
                    echo '<li><a href="structured.php?slug=' . rawurlencode($target->slug) . '">' . h($target->title) . '</a></li>';
                }
                echo '</ul></section>';
            }
            echo '</article>';
        }
    } else {
        $typeName = $_GET['type'] ?? null;
        $type = $typeName === null ? null : (is_string($typeName) ? \HybridCms\Content\StructuredType::tryFrom($typeName) : null);
        if ($typeName !== null && $type === null) {
            http_response_code(400);
            starter_page('Ungültige Auswahl');
            echo '<h1>Ungültige Auswahl</h1><p>Der Inhaltstyp ist nicht verfügbar.</p>';
        } else {
            $items = array_values(array_filter(
                $store->structuredItems(true, $type),
                static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type !== \HybridCms\Content\StructuredType::topic,
            ));
            starter_page('Inhalte');
            echo '<h1>Inhalte</h1>';
            if (!$items) { echo '<p>Hier erscheinen veröffentlichte strukturierte Inhalte.</p>'; }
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
            echo '<p><a href="topics.php">Themen anzeigen</a></p>';
        }
    }
    starter_end();
} catch (Throwable $error) {
    starter_error($error);
}
