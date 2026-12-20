<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
starter_headers();

try {
    $store = starter_storage();
    $slug = $_GET['seite'] ?? null;
    $requestUri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
    $requestPath = parse_url($requestUri, PHP_URL_PATH);
    $requestPath = is_string($requestPath) ? $requestPath : '/';
    if (is_string($slug) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug)) {
        $redirectPath = \HybridCms\Redirects\oldPathForSlug($slug);
    } else {
        $redirectPath = $requestPath;
    }
    $redirect = $store->resolveRedirect($redirectPath);
    if ($redirect !== null) {
        $targetSlug = \HybridCms\Redirects\targetSlug((string)$redirect['target']);
        if ($targetSlug !== null) {
            header('Location: index.php?seite=' . rawurlencode($targetSlug), true, 301);
            exit;
        }
    }
    if ($store->redirectExists($redirectPath)) {
        http_response_code(404);
        starter_page('Nicht gefunden');
        echo '<h1>Nicht gefunden</h1><p>Diese Seite ist nicht verfügbar.</p>';
        starter_end();
        exit;
    }
    if ($slug !== null) {
        $page = false;
        if (is_string($slug) && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) && strlen($slug) <= 100) {
            $page = $store->publicPage($slug);
        }
        if (!$page) {
            http_response_code(404);
            starter_page('Nicht gefunden');
            echo '<h1>Nicht gefunden</h1><p>Diese Seite ist nicht verfügbar.</p>';
        } else {
            starter_page($page['title'], schemaContent: $page);
            starter_article($page);
        }
    } else {
        $pages = $store->contents(true);
        starter_page('Willkommen', schemaHome: true);
        echo '<h1>' . h($store->name()) . '</h1><h2>Inhalte</h2>';
        if (!$pages) { echo '<p>Hier erscheinen veröffentlichte Inhalte.</p>'; }
        else {
            echo '<ul class="starter-list">';
            foreach ($pages as $page) {
                echo '<li><a href="index.php?seite=' . rawurlencode($page['slug']) . '">' . h($page['title']) . '</a>';
                if ($page['excerpt'] !== '') { echo '<p>' . h($page['excerpt']) . '</p>'; }
                echo '</li>';
            }
            echo '</ul>';
        }
        $structured = $store->structuredItems(true);
        $topics = array_values(array_filter(
            $structured,
            static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type === \HybridCms\Content\StructuredType::topic,
        ));
        $structured = array_values(array_filter(
            $structured,
            static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type !== \HybridCms\Content\StructuredType::topic,
        ));
        if ($structured) {
            echo '<h2>Weitere Inhalte</h2><ul class="starter-list">';
            foreach ($structured as $item) {
                echo '<li><a href="structured.php?slug=' . rawurlencode($item->slug) . '">' . h($item->title) . '</a>';
                if ($item->summary !== '') { echo '<p>' . h($item->summary) . '</p>'; }
                echo '</li>';
            }
            echo '</ul>';
        }
        if ($topics) { echo '<p><a href="topics.php">Themen durchsuchen (' . count($topics) . ')</a></p>'; }
    }
    starter_end();
} catch (Throwable $error) {
    starter_error($error);
}
