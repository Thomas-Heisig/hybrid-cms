<?php
declare(strict_types=1);

require __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/workshop.php';
starterHeaders();
if (function_exists('canonicalTestGuard') && canonicalTestGuard()) {
    try {
        if (canonicalRealRenderRequested()) canonicalActivateRealPublicRender(starterStorage());
        else canonicalHttpPublic(starterStorage(), 'index.php');
    }
    catch (Throwable $problem) { starterError($problem); }
}

/** Display only published posts and pages from the stored public revision. */
function starterClassicPageLinks(StarterStorage $store, array $content): void
{
    $links = [];
    if ($content['type'] === 'post') {
        foreach (\HybridCms\ClassicPages\selection($content) ?? [] as $id) {
            $page = $store->publicContentSummary($id);
            if ($page !== null && $page['type'] === 'page') {
                $links[] = $page;
            }
        }
        $heading = 'Zugehörige Seiten';
    } elseif ($content['type'] === 'page') {
        $after = 0;
        do {
            $window = $store->publicContentWindow($after, 50, 'post');
            foreach ($window as $post) {
                $after = (int)$post['id'];
                if (in_array((int)$content['id'], \HybridCms\ClassicPages\selection($post) ?? [], true)) {
                    $links[] = $post;
                }
            }
        } while (count($window) === 50);
        usort($links, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']) ?: $a['id'] <=> $b['id']);
        $heading = 'Beiträge zu dieser Seite';
    } else {
        return;
    }
    if ($links === []) { return; }
    echo '<section class="public-section" aria-labelledby="classic-page-links"><h2 id="classic-page-links">'
        . h($heading) . '</h2><ul class="public-card-grid">';
    foreach ($links as $link) {
        echo '<li><a href="index.php?seite=' . rawurlencode($link['slug']) . '"><span class="public-card-title">'
            . h($link['title']) . '</span></a></li>';
    }
    echo '</ul></section>';
}

try {
    $store = starterStorage();
    $slug = $_GET['seite'] ?? null;
    $validSlug = is_string($slug) && strlen($slug) <= 100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug);
    $page = $validSlug ? $store->publicPage($slug) : null;
    $mount = \HybridCms\Redirects\mountPath();
    $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
    $requestPath = parse_url($uri, PHP_URL_PATH);
    $requestPath = is_string($requestPath) ? $requestPath : '/';
    $prefix = rtrim($mount, '/');
    if ($prefix !== '' && ($requestPath === $prefix || str_starts_with($requestPath, $mount))) {
        $requestPath = substr($requestPath, strlen($prefix)) ?: '/';
    }
    if ($requestPath === '/suche') {
        require __DIR__ . '/suche.php';
        exit;
    }
    $query = parse_url($uri, PHP_URL_QUERY);
    $isHome = $slug === null && in_array($requestPath, ['/', '/index.php'], true);
    if ($page === null && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true) &&
        (!$isHome || (is_string($query) && $query !== ''))) {
        $path = $validSlug ? \HybridCms\Redirects\oldPathForSlug($slug) :
            $requestPath . (is_string($query) && $query !== '' ? '?' . $query : '');
        $target = $store->resolveRedirect($path);
        $legacyQueryAlias = $isHome && $requestPath === '/index.php' ? '/?' . $query : null;
        if ($target === null && $legacyQueryAlias !== null) {
            $target = $store->resolveRedirect($legacyQueryAlias);
        }
        if ($target !== null) {
            $targetSlug = \HybridCms\Redirects\targetSlug($target['target']);
            if ($targetSlug !== null) {
                header('Location: ' . $mount . 'index.php?seite=' . rawurlencode($targetSlug), true, 301);
                exit;
            }
        }
        if ($isHome && ($store->redirectExists($path) ||
            ($legacyQueryAlias !== null && $store->redirectExists($legacyQueryAlias)))) { $isHome = false; }
    }
    if (!$isHome) {
        if (!$page) {
            http_response_code(404);
            starterPage('Nicht gefunden');
            echo '<h1>Nicht gefunden</h1><p class="public-empty"><strong>Diese Seite ist nicht verfügbar.</strong>Der Inhalt wurde zurückgezogen oder die Adresse ist falsch.</p>';
        } else {
            starterPage($page['title'], schemaContent: $page);
            starterBreadcrumb([
            ['label' => 'Startseite', 'href' => 'index.php'],
            ['label' => $page['title']],
        ]);
            starterArticle($page);
            \HybridCms\ClassicTopics\renderPublishedTopics($store, $page);
            starterClassicPageLinks($store, $page);
            \HybridCms\Workshop\renderForPage($page['slug']);
            echo \HybridCms\ArticleFeedback\renderLink('classic', $page['slug']);
        }
    } else {
        $pages = $store->contents(true);
        $structured = $store->structuredItems(true);
        $topics = array_values(array_filter(
            $structured,
            static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type === \HybridCms\Content\StructuredType::topic,
        ));
        $structured = array_values(array_filter(
            $structured,
            static fn(\HybridCms\Content\StructuredItem $item): bool => $item->type !== \HybridCms\Content\StructuredType::topic,
        ));
        starterPage('Willkommen', schemaHome: true);
        if (\HybridCms\Heimatatlas\active()) {
            \HybridCms\Heimatatlas\neutralHome($store, $pages, $structured, $topics);
            starterEnd();
            return;
        }
        if (\HybridCms\Zeitspuren\active()) {
            \HybridCms\Zeitspuren\neutralHome($store, $pages, $structured, $topics);
            starterEnd();
            return;
        }
        echo '<section class="public-hero"><p class="eyebrow">Willkommen</p><h1>' . h($store->name()) . '</h1>';
        echo '<p>Veröffentlichte Seiten, Beiträge und strukturierte Inhalte dieser Website.</p>';
        echo '<div class="public-hero-meta"><span>' . count($pages) . ' klassische Inhalte</span>';
        echo '<span>' . count($structured) . ' strukturierte Inhalte</span>';
        echo '<span>' . count($topics) . ' Themen</span></div></section>';
        echo '<h2>Inhalte</h2>';
        if (!$pages) { echo '<p class="public-empty"><strong>Keine Inhalte veröffentlicht</strong>Hier erscheinen veröffentlichte Inhalte.</p>'; }
        else {
            echo '<ul class="public-card-grid">';
            foreach ($pages as $page) {
                $full = $store->publicPage($page['slug']) ?? $page;
                echo '<li>' . cmsCardLink('index.php?seite=' . rawurlencode($page['slug']), $page['title'], $page['excerpt'], '', cmsCardClassicImage($full)) . '</li>';
            }
            echo '</ul>';
        }
        if ($structured) {
            echo '<h2>Weitere Inhalte</h2><ul class="public-card-grid">';
            foreach ($structured as $item) {
                echo '<li>' . cmsCardLink('structured.php?slug=' . rawurlencode($item->slug), $item->title, $item->summary,
                    $item->type->label(), cmsCardStructuredImage($item)) . '</li>';
            }
            echo '</ul>';
        }
        if ($topics) { echo '<p><a class="public-button" href="topics.php">Themen durchsuchen (' . count($topics) . ')</a></p>'; }
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
