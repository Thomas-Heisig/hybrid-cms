<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-content-list.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-editorial-workflow.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-overview.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $search = $_GET['suche'] ?? '';
    $page = $_GET['seite'] ?? '1';
    $reviewPage = $_GET['review_page'] ?? '1';
    if (!is_string($search) || !is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1
        || !is_string($reviewPage) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $reviewPage) !== 1) {
        http_response_code(400);
        exit('Suche oder Seitennummer ist ungültig.');
    }
    try {
        $list = splitListContent(splitContentDatabase(), $site['site_id'], $search, (int) $page);
    } catch (InvalidArgumentException $error) {
        http_response_code(400);
        exit(h($error->getMessage()));
    }
    splitHtmlStart($site, 'Inhalte prüfen', true);
    echo '<h1>Inhalte prüfen</h1><p>Lesender Zugang zu gespeicherten Fassungen. '
        . 'Bearbeiten, Freigeben und Originalmedien sind hier nicht verfügbar.</p>';
    try {
        $queue = splitWorkflowQueue($site['site_id'], $user, 5, ((int) $reviewPage - 1) * 5);
        $total = splitWorkflowQueueCount($site['site_id'], $user);
    } catch (PDOException | SplitRuntimeException $error) {
        error_log('Prüfanfragen nicht verfügbar: ' . $error->getMessage());
        $queue = [];
        $total = null;
    }
    echo '<section><h2>Offene Prüfanfragen' . ($total === null ? '' : ' (' . $total . ')') . '</h2>';
    if ($total === null) {
        echo '<p role="alert">Die Prüfanfragen konnten nicht geladen werden. '
            . '<a href="admin-review.php">Erneut laden</a></p>';
    } elseif ($queue === []) {
        echo '<p>Keine offenen Prüfanfragen.</p>';
    } else {
        echo '<ul>';
        foreach ($queue as $review) {
            $stale = $review['deleted_at'] !== null || $review['latest_id'] !== $review['version_id']
                || $review['title'] === null || $review['lifecycle'] !== 'draft';
            echo '<li>';
            if ($stale) {
                echo 'Fassung nicht mehr aktuell oder Inhalt nicht verfügbar';
            } else {
                echo '<a href="preview.php?inhalt=' . rawurlencode($review['content_id']) . '&amp;fassung='
                    . rawurlencode($review['version_id']) . '">' . h($review['title']) . '</a>';
            }
            echo ' · ' . splitOverviewTime($review['requested_at']) . '</li>';
        }
        echo '</ul>';
    }
    echo '<p>Entscheidungen treffen Admins.</p>';
    if ($total !== null) {
        echo '<nav aria-label="Prüfanfragenseiten">';
        $reviewUrl = static fn(int $number): string => '?' . http_build_query([
            'suche' => $search, 'seite' => $page, 'review_page' => $number,
        ]);
        if ((int) $reviewPage > 1) {
            echo '<a href="' . h($reviewUrl((int) $reviewPage - 1)) . '">Zurück</a>';
        }
        echo 'Seite ' . (int) $reviewPage . ' von ' . max(1, (int) ceil($total / 5));
        if ((int) $reviewPage * 5 < $total) {
            echo '<a href="' . h($reviewUrl((int) $reviewPage + 1)) . '">Weiter</a>';
        }
        echo '</nav>';
    }
    echo '</section>'
        . '<form method="get" role="search"><label for="review-search">Inhalte suchen</label>'
        . '<input id="review-search" name="suche" maxlength="128" value="' . h($search) . '">'
        . '<button>Suchen</button></form>';
    if ($list['items'] === []) {
        echo '<p>Keine passenden Inhalte gefunden.</p>';
    } else {
        echo '<ul class="content-list" data-cms-server-paginated>';
        foreach ($list['items'] as $item) {
            echo '<li><article><h2>' . h($item['title']) . '</h2><p>'
                . h($item['slug']) . ' · Fassung ' . (int) $item['version_no']
                . ' · ' . h($item['lifecycle']) . '</p><a href="preview.php?inhalt='
                . rawurlencode($item['content_id']) . '&amp;fassung=' . rawurlencode($item['version_id'])
                . '">Gespeicherte Fassung ansehen</a></article></li>';
        }
        echo '</ul>';
    }
    echo '<nav aria-label="Seiten">';
    if ($list['page'] > 1) {
        echo '<a href="?suche=' . rawurlencode($search) . '&amp;seite=' . ($list['page'] - 1) . '">Zurück</a> ';
    }
    echo 'Seite ' . $list['page'] . ' von ' . $list['pages'];
    if ($list['page'] < $list['pages']) {
        echo ' <a href="?suche=' . rawurlencode($search) . '&amp;seite=' . ($list['page'] + 1) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
