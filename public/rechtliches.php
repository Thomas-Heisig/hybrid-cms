<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
starterHeaders();

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        header('Allow: GET, HEAD');
        http_response_code(405);
        starterPage('Methode nicht erlaubt');
        echo '<h1>Methode nicht erlaubt</h1>';
        starterEnd();
        exit;
    }
    $siteOverview = function_exists('hybridCmsSiteLegalOverviewUrl') ? hybridCmsSiteLegalOverviewUrl() : null;
    if (is_string($siteOverview) && preg_match('/\Aindex\.php\?seite=[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $siteOverview)) {
        header('Location: ' . $siteOverview, true, 301);
        exit;
    }
    $pages = starterLegalPages(starterStorage());
    if ($pages === []) {
        http_response_code(404);
        starterPage('Nicht gefunden');
        echo '<h1>Nicht gefunden</h1>';
    } else {
        starterPage('Rechtliches');
        starterBreadcrumb([['label'=>'Startseite','href'=>'index.php'], ['label'=>'Rechtliches']]);
        echo '<h1>Rechtliches</h1><nav aria-label="Rechtliche Dokumente"><ul>';
        foreach ($pages as $slug => $page) {
            echo '<li><a href="index.php?seite=' . rawurlencode($slug) . '">' . h($page['title']) . '</a></li>';
        }
        echo '</ul></nav>';
    }
    starterEnd();
} catch (Throwable $error) {
    starterError($error);
}
