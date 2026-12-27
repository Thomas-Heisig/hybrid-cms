<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-redirects.php';

try {
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Weiterleitungen verwalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $page = $_GET['seite'] ?? $_POST['seite'] ?? '1';
    if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1) {
        http_response_code(400);
        exit('Ungültige Seitennummer.');
    }
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        $id = $_POST['redirect_id'] ?? null;
        $target = $_POST['target_id'] ?? null;
        $expectedStatus = $_POST['expected_status'] ?? null;
        $expectedTarget = $_POST['expected_target'] ?? null;
        if (!is_string($id) || !is_string($target) || !is_string($expectedStatus) || !is_string($expectedTarget)) {
            http_response_code(400);
            exit('Ungültige Weiterleitungsangaben.');
        }
        try {
            splitSetRedirectTarget($id, $target === '' ? null : $target, $expectedStatus,
                $expectedTarget === '' ? null : $expectedTarget, $user['user_id']);
            redirect('admin-redirects.php?seite=' . $page . '&saved=1');
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $database = splitContentDatabase();
    $statusFilter = $_GET['status'] ?? 'all';
    if (!is_string($statusFilter) || !in_array($statusFilter, ['all', 'resolved', 'unresolved'], true)) {
        $statusFilter = 'all';
    }
    $searchFilter = $_GET['suche'] ?? '';
    if (!is_string($searchFilter)) {
        $searchFilter = '';
    }
    $searchFilter = trim($searchFilter);
    if (strlen($searchFilter) > 128) {
        $searchFilter = substr($searchFilter, 0, 128);
    }

    $count = $database->prepare(
        "SELECT COUNT(*) FROM content_redirects WHERE site_id = :site "
        . "AND (:status = 'all' OR resolution_status = :status)"
        . " AND (:search = '' OR old_path LIKE :search_like OR new_path LIKE :search_like)"
    );
    $count->execute([
        'site' => $site['site_id'],
        'status' => $statusFilter,
        'search' => $searchFilter,
        'search_like' => '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchFilter) . '%',
    ]);
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / 50));
    $pageNumber = (int) $page;
    if ($pageNumber > $pages) {
        $pageNumber = $pages;
    }
    $query = $database->prepare(
        'SELECT redirect_id, old_path, new_path, legacy_namespace, legacy_source_id, '
        . 'target_content_id, resolution_status FROM content_redirects WHERE site_id = :site '
        . "AND (:status = 'all' OR resolution_status = :status)"
        . " AND (:search = '' OR old_path LIKE :search_like OR new_path LIKE :search_like)"
        . 'ORDER BY old_path, redirect_id LIMIT 50 OFFSET :offset'
    );
    $query->bindValue(':site', $site['site_id']);
    $query->bindValue(':status', $statusFilter);
    $query->bindValue(':search', $searchFilter);
    $query->bindValue(':search_like', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchFilter) . '%');
    $query->bindValue(':offset', ($pageNumber - 1) * 50, PDO::PARAM_INT);
    $query->execute();
    $resolvedCount = (int) $database->query(
        "SELECT COUNT(*) FROM content_redirects WHERE site_id = " . $database->quote($site['site_id'])
        . " AND resolution_status = 'resolved'"
    )->fetchColumn();
    $unresolvedCount = $total >= 0
        ? (int) $database->query(
            "SELECT COUNT(*) FROM content_redirects WHERE site_id = " . $database->quote($site['site_id'])
            . " AND resolution_status = 'unresolved'"
        )->fetchColumn()
        : 0;
    $publishedPages = splitPublishedPages(null, 101, 0, null, null, 'title_asc');
    $targetOptions = [];
    foreach ($publishedPages as $published) {
        $targetOptions[$published['content_id']] = trim(($published['title'] ?? '') !== '' ? $published['title'] : $published['slug']);
    }
    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Alte Adressen', true);
    echo '<header class="cms-page-header"><div><h1>Alte Adressen</h1>'
        . '<p>Importierte alte Pfade auf veröffentlichte Inhalte der Website verbinden.</p></div>'
        . '<div class="cms-page-actions"><a class="cms-secondary-action" href="admin-link-audit.php">Linkprüfung öffnen</a>'
        . '<a class="cms-primary-action" href="admin.php">Zur Redaktion</a></div></header>';
    echo '<section class="redirect-stats" aria-label="Weiterleitungsübersicht">'
        . '<article><span>Alle Adressen</span><strong>' . ($resolvedCount + $unresolvedCount) . '</strong></article>'
        . '<article><span>Aktive Zuordnungen</span><strong>' . $resolvedCount . '</strong></article>'
        . '<article><span>Offene Zuordnungen</span><strong>' . $unresolvedCount . '</strong></article>'
        . '<article><span>Gefundene Treffer</span><strong>' . $total . '</strong></article></section>';
    if ($error !== '') {
        echo '<div class="redirect-alert redirect-alert--error" role="alert">' . h($error) . '</div>';
    } elseif (($_GET['saved'] ?? null) === '1') {
        echo '<div class="redirect-alert redirect-alert--success" role="status">Zuordnung gespeichert.</div>';
    }
    echo '<form class="redirect-filters" method="get" role="search">'
        . '<div><label for="redirect-search">Adresse suchen</label>'
        . '<input id="redirect-search" name="suche" type="search" maxlength="128" value="' . h($searchFilter) . '" '
        . 'placeholder="Alte oder importierte Adresse"></div>'
        . '<div><label for="redirect-status">Status</label><select id="redirect-status" name="status">'
        . '<option value="all"' . ($statusFilter === 'all' ? ' selected' : '') . '>Alle Status</option>'
        . '<option value="resolved"' . ($statusFilter === 'resolved' ? ' selected' : '') . '>Aktiv</option>'
        . '<option value="unresolved"' . ($statusFilter === 'unresolved' ? ' selected' : '') . '>Offen</option>'
        . '</select></div><div class="redirect-filter-actions"><button type="submit">Filtern</button>'
        . '<a href="admin-redirects.php">Zurücksetzen</a></div></form>';
    echo '<section class="redirect-list" aria-label="Importierte Adressen">';
    if ($query->rowCount() === 0) {
        echo '<div class="redirect-empty"><strong>Keine Adressen gefunden</strong>'
            . '<p>Ändern Sie den Suchbegriff oder setzen Sie die Filter zurück.</p></div>';
    }
    if ($targetOptions !== []) {
        echo '<datalist id="redirect-published-targets">';
        foreach ($targetOptions as $targetId => $targetTitle) {
            echo '<option value="' . h($targetId) . '" label="' . h($targetTitle) . '"></option>';
        }
        echo '</datalist>';
    }
    foreach ($query->fetchAll() as $entry) {
        $inputId = 'target-' . $entry['redirect_id'];
        $isResolved = $entry['resolution_status'] === 'resolved';
        echo '<article class="redirect-card">'
            . '<header><div><span class="redirect-status redirect-status--' . ($isResolved ? 'resolved' : 'open') . '">'
            . ($isResolved ? 'Aktiv' : 'Offen') . '</span><h2>' . h($entry['old_path']) . '</h2></div>'
            . '<code>' . h($entry['redirect_id']) . '</code></header>'
            . '<dl class="redirect-meta"><div><dt>Importiertes Ziel</dt><dd>' . h($entry['new_path']) . '</dd></div>'
            . '<div><dt>Quelle</dt><dd>' . h($entry['legacy_namespace']) . ' / ' . h($entry['legacy_source_id']) . '</dd></div></dl>'
            . '<form method="post" class="redirect-form"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="seite" value="' . $pageNumber . '">'
            . '<input type="hidden" name="redirect_id" value="' . h($entry['redirect_id']) . '">'
            . '<input type="hidden" name="expected_status" value="' . h($entry['resolution_status']) . '">'
            . '<input type="hidden" name="expected_target" value="' . h($entry['target_content_id'] ?? '') . '">'
            . '<div class="redirect-target-field"><label for="' . h($inputId) . '">Ziel-Inhalts-ID</label>'
            . '<input id="' . h($inputId) . '" name="target_id" maxlength="32" '
            . 'pattern="[a-f0-9]{32}" list="redirect-published-targets" value="' . h($entry['target_content_id'] ?? '') . '" '
            . 'placeholder="Inhalts-ID auswählen oder eintragen"></div>'
            . '<div class="redirect-form-actions"><button type="submit">Zuordnung speichern</button>';
        if (is_string($entry['target_content_id'])) {
            echo '<a href="admin.php?bearbeiten=' . rawurlencode($entry['target_content_id']) . '">Zielinhalt öffnen</a>';
        }
        echo '</div></form></article>';
    }
    echo '</section><nav class="redirect-pagination" aria-label="Adressseiten">';
    if ($pageNumber > 1) {
        echo '<a class="cms-secondary-action" href="admin-redirects.php?seite=' . ($pageNumber - 1)
            . '&amp;status=' . rawurlencode($statusFilter) . '&amp;suche=' . rawurlencode($searchFilter) . '">Zurück</a>';
    }
    echo '<span>Seite ' . $pageNumber . ' von ' . $pages . '</span>';
    if ($pageNumber < $pages) {
        echo '<a class="cms-secondary-action" href="admin-redirects.php?seite=' . ($pageNumber + 1)
            . '&amp;status=' . rawurlencode($statusFilter) . '&amp;suche=' . rawurlencode($searchFilter) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
