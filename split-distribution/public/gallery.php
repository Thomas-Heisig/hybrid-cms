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
    $slug = $_GET['seite'] ?? null;
    $search = $_GET['q'] ?? '';
    $page = $_GET['page'] ?? '1';
    if (!is_string($slug) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $slug) !== 1
        || !is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,4}\z/D', $page) !== 1) {
        http_response_code(400);
        exit('Die Galerieadresse ist ungültig.');
    }
    $site = splitSiteInstance();
    $pages = splitPublishedPages($slug, includeUnlisted: true);
    if (count($pages) !== 1) {
        http_response_code(404);
        exit('Diese Seite ist nicht verfügbar.');
    }
    $source = $pages[0];
    $inline = splitInlineLegacyMedia(splitContentDatabase(), $site['site_id'], $source['body_json'],
        $source['body_format'], $source['public_media']);
    $items = splitInlineGalleryItems($source['body_json'], $source['body_format'], $inline);
    $search = trim($search);
    if ($search !== '') {
        $items = array_values(array_filter($items, static function (array $media) use ($search): bool {
            $text = implode(' ', array_filter([$media['title'], $media['alt_text'], $media['creator'], $media['license']], 'is_string'));
            return mb_stripos($text, $search, 0, 'UTF-8') !== false;
        }));
    }
    $number = (int) $page;
    $pagesCount = max(1, (int) ceil(count($items) / 24));
    if ($number > $pagesCount) {
        http_response_code(404);
        exit('Diese Galerieseite ist nicht verfügbar.');
    }
    $unlisted = !empty($source['public_unlisted']);
    if ($unlisted) {
        header('X-Robots-Tag: noindex, nofollow');
    }
    splitHtmlStart($site, 'Bilder: ' . $source['title'], noindex: $unlisted);
    echo '<h1>Bilder: ' . h($source['title']) . '</h1><p><a href="index.php?seite='
        . rawurlencode($slug) . '">Zurück zum Inhalt</a></p>'
        . '<form method="get" role="search"><input type="hidden" name="seite" value="' . h($slug) . '">'
        . '<label for="gallery-search">Bilder suchen</label> <input id="gallery-search" name="q" maxlength="128" value="'
        . h($search) . '"> <button>Suchen</button></form>';
    if ($items === []) {
        echo '<p>Keine passenden freigegebenen Bilder gefunden.</p>';
    } else {
        echo '<ul class="public-gallery">';
        foreach (array_slice($items, ($number - 1) * 24, 24) as $media) {
            echo '<li>' . splitRenderPublicMedia($media, $media['inline_url'])
                . '<p class="media-credit"><a href="bilderbibliothek.php?id='
                . rawurlencode($media['media_id']) . '&amp;file=' . rawurlencode($media['file_id'])
                . '">Bilddetails und Quellenangaben</a></p></li>';
        }
        echo '</ul>';
    }
    echo '<nav aria-label="Galerieseiten">';
    if ($number > 1) {
        echo '<a href="?' . h(http_build_query(['seite' => $slug, 'q' => $search, 'page' => $number - 1]))
            . '">Zurück</a> ';
    }
    echo 'Seite ' . $number . ' von ' . $pagesCount;
    if ($number < $pagesCount) {
        echo ' <a href="?' . h(http_build_query(['seite' => $slug, 'q' => $search, 'page' => $number + 1]))
            . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
