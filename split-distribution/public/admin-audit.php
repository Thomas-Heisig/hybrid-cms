<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Dieser Bereich ist Admins vorbehalten.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $page = $_GET['page'] ?? '1';
    $search = $_GET['q'] ?? '';
    if (!is_string($page) || preg_match('/\A[1-9]\d{0,5}\z/D', $page) !== 1
        || !is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')) {
        throw new InvalidArgumentException('Suche oder Seitennummer ist ungültig.');
    }
    $search = trim($search);
    $pageNumber = (int) $page;
    $cms = splitCmsDatabase();
    $from = ' FROM cms_audit_events e LEFT JOIN cms_users u '
        . 'ON u.site_id = e.site_id AND u.user_id = e.actor_id WHERE e.site_id = :site';
    $parameters = ['site' => $site['site_id']];
    if ($search !== '') {
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        $clauses = [];
        foreach (['e.action', 'e.object_type', 'e.object_id', 'e.actor_id', 'u.display_name', 'e.details_json'] as $index => $column) {
            $key = 'term' . $index;
            $clauses[] = $column . ' LIKE :' . $key . " ESCAPE '!'";
            $parameters[$key] = $pattern;
        }
        $from .= ' AND (' . implode(' OR ', $clauses) . ')';
    }
    $count = $cms->prepare('SELECT COUNT(*)' . $from);
    $count->execute($parameters);
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / 50));
    if ($pageNumber > $pages) {
        http_response_code(404);
        exit('Diese Protokollseite existiert nicht.');
    }
    $query = $cms->prepare(
        'SELECT e.created_at, e.action, e.actor_id, e.object_type, e.object_id, e.details_json, '
        . 'u.display_name' . $from . ' '
        . 'ORDER BY e.created_at DESC, e.event_id DESC LIMIT :limit OFFSET :offset'
    );
    foreach ($parameters as $key => $value) {
        $query->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }
    $query->bindValue(':limit', 50, PDO::PARAM_INT);
    $query->bindValue(':offset', ($pageNumber - 1) * 50, PDO::PARAM_INT);
    $query->execute();
    $events = $query->fetchAll();
    splitHtmlStart($site, 'Auditprotokoll', true);
    echo '<h1>Auditprotokoll</h1><p>Dieses Protokoll kann personenbezogene Daten enthalten.</p>'
        . '<form class="admin-compact-filters" method="get" role="search"><div>'
        . '<label for="audit-search">Im gesamten Protokoll suchen</label>'
        . '<input type="search" id="audit-search" name="q" maxlength="128" value="' . h($search) . '" '
        . 'placeholder="Aktion, Person, Objekt oder Details"></div>'
        . '<div class="admin-filter-actions"><button type="submit">Suchen</button><a href="admin-audit.php">Zurücksetzen</a></div></form>'
        . '<p>' . $total . ' Ereignisse gefunden.</p>'
        . ($events === [] ? '<p>Keine Ereignisse gefunden.</p>' : '')
        . '<ol class="admin-compact-list">';
    foreach ($events as $event) {
        if (is_string($event['display_name'])) {
            $actor = $event['display_name'];
        } elseif (is_string($event['actor_id'])) {
            $actor = $event['actor_id'];
        } else {
            $actor = 'System / unbekannt';
        }
        echo '<li><details class="admin-compact-item"><summary><span><strong>' . h($event['action'])
            . '</strong><small>' . h($event['created_at']) . ' · ' . h($actor) . '</small></span></summary>'
            . '<div class="admin-compact-body"><p>' . h($event['object_type']);
        if (is_string($event['object_id']) && $event['object_id'] !== '') {
            echo ' · ' . h($event['object_id']);
        }
        echo '</p><pre>' . h($event['details_json']) . '</pre></div></details></li>';
    }
    echo '</ol><nav aria-label="Protokollseiten">';
    if ($pageNumber > 1) {
        echo '<a href="?' . h(http_build_query(['q' => $search, 'page' => $pageNumber - 1])) . '">Zurück</a> ';
    }
    echo 'Seite ' . $pageNumber . ' von ' . $pages;
    if ($pageNumber < $pages) {
        echo ' <a href="?' . h(http_build_query(['q' => $search, 'page' => $pageNumber + 1])) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit(h($error->getMessage()));
} catch (Throwable $error) {
    splitHttpError($error);
}
