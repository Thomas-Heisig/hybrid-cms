<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    splitSecurityHeaders();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $site = splitSiteInstance();
    $search = $_GET['q'] ?? '';
    $page = $_GET['page'] ?? '1';
    if (!is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $page) !== 1 || (int) $page > 20001) {
        http_response_code(400);
        exit('Die Suche ist ungültig.');
    }
    $search = trim($search);
    $skip = ((int) $page - 1) * 24;
    $seen = [];
    $items = [];
    $offset = 0;
    do {
        $pages = splitPublishedPages(null, 100, $offset);
        $offset += count($pages);
        foreach ($pages as $source) {
            foreach ($source['public_media'] as $media) {
                if (isset($seen[$media['media_id']])) {
                    continue;
                }
                $text = implode(' ', array_filter(
                    [$media['title'], $media['alt_text'], $media['creator'], $source['title']],
                    'is_string'
                ));
                if ($search !== '' && mb_stripos($text, $search, 0, 'UTF-8') === false) {
                    continue;
                }
                $seen[$media['media_id']] = true;
                if ($skip > 0) {
                    $skip--;
                    continue;
                }
                $items[] = ['media' => $media, 'title' => $source['title'], 'slug' => $source['slug']];
                if (count($items) === 25) {
                    break 2;
                }
            }
        }
    } while (count($pages) === 100);
    $hasMore = count($items) > 24;
    if ($hasMore) {
        array_pop($items);
    }
    splitHtmlStart($site, 'Bildarchiv');
    echo '<h1>Bildarchiv</h1><p>Freigegebene Bilder aus aktuell veröffentlichten Inhalten.</p>'
        . '<form class="public-search" method="get" role="search"><label for="gallery-search">Bilder suchen</label> '
        . '<input id="gallery-search" name="q" maxlength="128" value="' . h($search) . '"> '
        . '<button>Suchen</button></form>';
    if ($items === []) {
        echo '<p>Keine passenden freigegebenen Bilder gefunden.</p>';
    } else {
        echo '<ul class="public-gallery">';
        foreach ($items as $item) {
            echo '<li><article>' . splitRenderPublicMedia($item['media'])
                . '<p><a href="index.php?seite=' . rawurlencode($item['slug']) . '">'
                . h($item['title']) . '</a></p></article></li>';
        }
        echo '</ul>';
    }
    echo '<nav aria-label="Bildarchivseiten">';
    if ((int) $page > 1) {
        echo '<a href="?' . h(http_build_query(['q' => $search, 'page' => (int) $page - 1])) . '">Zurück</a> ';
    }
    echo 'Seite ' . (int) $page;
    if ($hasMore && (int) $page < 20001) {
        echo ' <a href="?' . h(http_build_query(['q' => $search, 'page' => (int) $page + 1])) . '">Weiter</a>';
    } elseif ($hasMore) {
        echo ' · Weitere Ergebnisse vorhanden; bitte die Suche verfeinern.';
    }
    echo '</nav>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
