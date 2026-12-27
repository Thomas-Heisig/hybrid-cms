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
    $items = $search === '' ? [] : splitPublishedPages(null, 51, ((int) $page - 1) * 50, $search);
    $hasMore = count($items) > 50;
    if ($hasMore) {
        array_pop($items);
    }
    splitHtmlStart($site, 'Suche');
    echo '<h1>Suche</h1><form method="get"><label for="q">Titel, Adresse oder Kurztext</label>'
        . '<input id="q" name="q" maxlength="128" value="' . h($search) . '"><button>Suchen</button></form>';
    if ($search === '') {
        echo '<p>Bitte einen Suchbegriff eingeben.</p>';
    } elseif ($items === []) {
        echo '<p>Keine veröffentlichten Inhalte gefunden.</p>';
    } else {
        echo '<ul class="content-list">';
        foreach ($items as $item) {
            echo '<li><article lang="' . h($item['language']) . '" dir="auto"><h2><a href="index.php?seite=' . rawurlencode($item['slug']) . '">'
                . h($item['title']) . '</a></h2>';
            if (is_string($item['summary']) && $item['summary'] !== '') {
                echo '<p>' . h($item['summary']) . '</p>';
            }
            echo '</article></li>';
        }
        echo '</ul>';
    }
    if ($search !== '') {
        echo '<nav aria-label="Suchergebnisse">';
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
    }
    splitHtmlEnd();
} catch (Throwable $error) {
    splitHttpError($error);
}
