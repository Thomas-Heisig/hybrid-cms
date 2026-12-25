<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/relations.php';
starterHeaders();
if (function_exists('canonicalTestGuard') && canonicalTestGuard()) {
    try { canonicalHttpPublic(starterStorage(), 'topics.php'); }
    catch (Throwable $problem) { starterError($problem); }
}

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
                    echo '<li>' . cmsCardLink('structured.php?slug=' . rawurlencode($item->slug), $item->title, $item->summary,
                        $item->type->label(), cmsCardStructuredImage($item)) . '</li>';
                }
                foreach ($members as $page) {
                    $full = $store->publicPage($page['slug']) ?? $page;
                    echo '<li>' . cmsCardLink('index.php?seite=' . rawurlencode($page['slug']), $page['title'], $page['excerpt'],
                        $page['is_primary_topic'] ? 'Hauptthema' : 'Weiteres Thema', cmsCardClassicImage($full)) . '</li>';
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
                echo '<li>' . cmsCardLink('topics.php?slug=' . rawurlencode($topic->slug), $topic->title, $topic->summary,
                    '', cmsCardStructuredImage($topic), 'Thema ansehen →') . '</li>';
            }
            echo '</ul>';
        }
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
