<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/relations.php';
starterHeaders();

try {
    $store = starterStorage();
    $slug = $_GET['slug'] ?? null;
    if ($slug !== null) {
        $topic = is_string($slug) && strlen($slug) <= 100 &&
            preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)
            ? $store->structuredItemBySlug($slug, true) : null;
        if ($topic === null || $topic->type !== \HybridCms\Content\StructuredType::topic) {
            http_response_code(404);
            starterPage('Thema nicht gefunden');
            echo '<h1>Thema nicht gefunden</h1><p class="public-empty"><strong>Dieses Thema ist nicht verfügbar.</strong>Das Thema wurde zurückgezogen oder die Adresse ist falsch.</p>';
        } else {
            starterPage($topic->title, schemaContent: $topic->toArray());
            starterBreadcrumb([
            ['label' => 'Startseite', 'href' => 'index.php'],
            ['label' => 'Themen', 'href' => 'topics.php'],
            ['label' => $topic->title],
        ]);
            echo '<article><h1>' . h($topic->title) . '</h1>';
            if ($topic->summary !== '') { echo '<p class="lead">' . h($topic->summary) . '</p>'; }
            if ($topic->body !== '') { echo '<div class="article-body">' . renderBody($topic->body, 'plain') . '</div>'; }
            $items = \HybridCms\Content\getItemsForTopic($topic);
            echo '<section class="public-section" aria-labelledby="topic-items-heading"><h2 id="topic-items-heading">Inhalte zu diesem Thema</h2>';
            $members = \HybridCms\ClassicTopics\publicMembers($store, \HybridCms\ClassicTopics\topicKey($topic));
            if (!$items && !$members->valid()) { echo '<p>Derzeit sind keine veröffentlichten Inhalte zugeordnet.</p>'; }
            else {
                echo '<ul class="public-card-grid">';
                foreach ($items as $item) {
                    echo '<li><a href="structured.php?slug=' . rawurlencode($item->slug) . '"><p class="eyebrow">' . h($item->type->label()) . '</p><span class="public-card-title">' . h($item->title) . '</span>';
                    if ($item->summary !== '') { echo '<p class="public-card-excerpt">' . h($item->summary) . '</p>'; }
                    echo '<span class="public-card-link">Inhalt ansehen →</span></a></li>';
                }
                foreach ($members as $page) {
                    echo '<li><a href="index.php?seite=' . rawurlencode($page['slug']) . '"><p class="eyebrow">'
                        . ($page['is_primary_topic'] ? 'Hauptthema' : 'Weiteres Thema')
                        . '</p><span class="public-card-title">' . h($page['title']) . '</span>';
                    if ($page['excerpt'] !== '') { echo '<p class="public-card-excerpt">' . h($page['excerpt']) . '</p>'; }
                    echo '<span class="public-card-link">Inhalt ansehen →</span></a></li>';
                }
                echo '</ul>';
            }
            echo '</section>';
            echo \HybridCms\ArticleFeedback\renderLink('topic', $topic->slug);
            echo '</article>';
        }
    } else {
        $topics = $store->structuredItems(true, \HybridCms\Content\StructuredType::topic);
        starterPage('Themen');
        starterBreadcrumb([
            ['label' => 'Startseite', 'href' => 'index.php'],
            ['label' => 'Themen'],
        ]);
        echo '<h1>Themen</h1>';
        if (!$topics) { echo '<p class="public-empty"><strong>Keine Themen veröffentlicht</strong>Hier erscheinen veröffentlichte Themen.</p>'; }
        else {
            echo '<ul class="public-card-grid">';
            foreach ($topics as $topic) {
                echo '<li><a href="topics.php?slug=' . rawurlencode($topic->slug) . '"><span class="public-card-title">' . h($topic->title) . '</span>';
                if ($topic->summary !== '') { echo '<p class="public-card-excerpt">' . h($topic->summary) . '</p>'; }
                echo '<span class="public-card-link">Thema ansehen →</span></a></li>';
            }
            echo '</ul>';
        }
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
