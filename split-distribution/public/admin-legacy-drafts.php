<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-legacy-drafts.php';

try {
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit('Nur Admins dürfen Legacy-Arbeitsentwürfe einsehen.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $page = $_GET['seite'] ?? $_POST['seite'] ?? '1';
    $draftId = $_GET['entwurf'] ?? $_POST['entwurf'] ?? null;
    $search = $_GET['suche'] ?? '';
    $status = $_GET['status'] ?? 'open';
    if (!is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1
        || !is_string($search) || !is_string($status)
        || ($draftId !== null && (!is_string($draftId) || preg_match('/\A[a-f0-9]{32}\z/D', $draftId) !== 1))) {
        http_response_code(400);
        exit('Ungültige Eingabe.');
    }
    $error = '';
    if ($method === 'POST') {
        checkCsrf();
        $expected = $_POST['expected_version'] ?? null;
        if ($draftId === null || !is_string($expected) || ($_POST['acknowledge'] ?? null) !== '1') {
            http_response_code(400);
            exit('Bitte die Übernahmebedingungen bestätigen.');
        }
        try {
            $contentId = splitRecoverLegacyDraft($draftId, $expected, $user['user_id']);
            redirect('admin.php?bearbeiten=' . rawurlencode($contentId));
        } catch (InvalidArgumentException $exception) {
            http_response_code(400);
            $error = $exception->getMessage();
        }
    }
    $database = splitContentDatabase();
    $pageNumber = (int) $page;
    try {
        $listing = splitListLegacyDrafts($database, $site['site_id'], $search, $status, $pageNumber);
        $pageNumber = $listing['page'];
    } catch (InvalidArgumentException $exception) {
        http_response_code(400);
        exit(h($exception->getMessage()));
    }
    $selected = null;
    if ($draftId !== null) {
        $selected = splitLegacyDraftDetail($database, $site['site_id'], $draftId);
        if (!is_array($selected)) {
            http_response_code(404);
            exit('Arbeitsentwurf nicht gefunden.');
        }
        $snapshot = json_decode($selected['snapshot_json'], true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($snapshot) || array_is_list($snapshot)) {
            throw new SplitRuntimeException('Der Altentwurf enthält keinen gültigen Snapshot.');
        }
        $snapshotText = json_encode(
            $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
        );
    }

    splitSecurityHeaders(true);
    splitHtmlStart($site, 'Legacy-Arbeitsentwürfe', true);
    echo '<h1>Legacy-Arbeitsentwürfe</h1><p><a href="admin.php">Zur Redaktion</a></p>'
        . '<p>Standardmäßig erscheinen nur offene oder nicht nachvollziehbar übernommene Altentwürfe. '
        . 'Abgeschlossene Altstände bleiben im Fassungsverlauf und in dieser Übersicht erhalten.</p>';
    $counts = $listing['counts'];
    echo '<div class="admin-compact-filters" aria-label="Gesamtbestand der Arbeitsentwürfe">';
    foreach (['open' => 'Offen / zu prüfen', 'recovered' => 'Übernommen', 'archive' => 'Archiv', 'all' => 'Alle'] as $key => $label) {
        echo '<a href="admin-legacy-drafts.php?' . h(http_build_query(['status' => $key, 'suche' => $search]))
            . '"' . ($status === $key || ($status === '' && $key === 'all') ? ' aria-current="page"' : '')
            . '>' . h($label) . ' (' . $counts[$key] . ')</a> ';
    }
    echo '</div><p><small>Gesamtbestand, unabhängig vom Suchbegriff: '
        . $counts['all'] . ' gesicherte Arbeitsentwürfe. Es werden keine Datensätze gelöscht oder automatisch ummarkiert.</small></p>';
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Arbeitsentwürfe">';
    if (is_array($selected)) {
        echo '<section data-cms-tab="Arbeitsentwurf" data-cms-tab-active><h2>Arbeitsentwurf ' . h($selected['legacy_namespace']) . ' / '
            . h($selected['legacy_source_id']) . '</h2><p>Status: ' . h(splitLegacyDraftStatusLabel($selected))
            . ' · Stand: ' . h($selected['updated_at']) . '</p>';
        if ($selected['target_exists'] !== null && $selected['target_deleted_at'] === null) {
            echo '<p><a href="admin.php?' . ($selected['target_lifecycle'] === 'archived' ? 'versionen=' : 'bearbeiten=')
                . rawurlencode($selected['content_id']) . '">' . ($selected['target_lifecycle'] === 'archived'
                    ? 'Archivierten Fassungsverlauf öffnen' : 'Aktuellen Inhalt öffnen') . '</a></p>';
        }
        echo '<details class="admin-compact-create"><summary>Gesicherte Daten anzeigen</summary><pre>' . h($snapshotText) . '</pre></details>';
        $unmapped = array_diff(array_keys($snapshot), ['title', 'slug', 'excerpt', 'body', 'body_format', 'type', 'status']);
        if ($selected['review_group'] !== 'open') {
            echo '<p>Die Übernahme ist durch eine zu diesem Arbeitsentwurf und seiner Basis passende Fassung nachgewiesen. '
                . 'Dieser unveränderte Altstand bleibt zur Dokumentation erhalten.</p>';
        } elseif ($selected['resolution_status'] === 'pending-review') {
            echo '<p>Nur Titel, Adresse, Kurztext, Text und Format werden bei einer Übernahme in eine neue Entwurfsfassung übernommen. '
                . 'Weitere Altangaben bleiben im Snapshot erhalten und werden nicht automatisch zugeordnet: '
                . h(implode(', ', $unmapped)) . '. Vorhandene strukturierte Felder und Medien der Basisfassung '
                . 'werden übernommen und müssen auf ihre Richtigkeit geprüft werden.</p>';
        } elseif ($selected['resolution_status'] === 'merge-review') {
            echo '<p>Die gesicherten Angaben mit der aktuellen Fassung im Editor vergleichen und dort den manuellen Abgleich abschließen.</p>';
        } else {
            echo '<p role="alert">Der aufgezeichnete Status allein belegt keine vollständige Übernahme. Bitte prüfen; es wird nichts automatisch geändert.</p>';
        }
        if ($selected['legacy_namespace'] === 'classic' && $selected['resolution_status'] === 'pending-review'
            && $selected['target_exists'] !== null && $selected['target_deleted_at'] === null
            && in_array($selected['target_lifecycle'], ['draft', 'published'], true)
            && $selected['base_version_id'] === $selected['latest_version_id']
            && ($selected['conflict_marker'] === null || $selected['conflict_marker'] === '')) {
            echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                . '<input type="hidden" name="seite" value="' . $pageNumber . '">'
                . '<input type="hidden" name="entwurf" value="' . h($draftId) . '">'
                . '<input type="hidden" name="expected_version" value="' . h($selected['latest_version_id']) . '">'
                . '<label><input type="checkbox" name="acknowledge" value="1" required> '
                . 'Ich werde die nicht zugeordneten Angaben, Felder und Medien manuell prüfen.</label>'
                . '<button type="submit">Als neuen Entwurf übernehmen</button></form>';
        } elseif ($selected['resolution_status'] === 'pending-review' && $selected['legacy_namespace'] !== 'classic') {
            echo '<p role="alert">Dieser Entwurfstyp kann noch nicht automatisch übernommen werden.</p>';
        } elseif ($selected['resolution_status'] === 'pending-review') {
            echo '<p role="alert">Die Basisfassung ist veraltet oder der Altentwurf enthält einen Konfliktmarker. '
                . 'Eine automatische Übernahme ist nicht möglich.</p>';
        }
        echo '</section>';
    }
    echo '<section data-cms-tab="Übersicht"><h2>Übersicht</h2><form class="admin-compact-filters" method="get" action="admin-legacy-drafts.php">'
        . '<div><label for="draft-search">Titel, Legacy-ID oder gesicherte Angaben suchen</label>'
        . '<input id="draft-search" name="suche" maxlength="128" value="' . h($search) . '">'
        . '</div><div><label for="draft-status">Status</label><select id="draft-status" name="status">'
        . '<option value="open"' . ($status === 'open' ? ' selected' : '') . '>Offen / zu prüfen</option>'
        . '<option value="recovered"' . ($status === 'recovered' ? ' selected' : '') . '>Übernommen</option>'
        . '<option value="archive"' . ($status === 'archive' ? ' selected' : '') . '>Archiv</option>'
        . '<option value="all"' . (in_array($status, ['', 'all'], true) ? ' selected' : '') . '>Alle</option>'
        . '<option value="pending-review"' . ($status === 'pending-review' ? ' selected' : '') . '>Nur zur Prüfung</option>'
        . '<option value="merge-review"' . ($status === 'merge-review' ? ' selected' : '') . '>Nur manueller Abgleich</option>'
        . '<option value="merge-resolved"' . ($status === 'merge-resolved' ? ' selected' : '') . '>Nur abgeschlossener Abgleich</option></select>'
        . '</div><div class="admin-filter-actions"><button type="submit">Suchen</button>'
        . '<a href="admin-legacy-drafts.php">Zurücksetzen</a></div></form><p>' . $listing['total'] . ' Arbeitsentwürfe</p>'
        . ($listing['items'] === [] ? ($status === 'open' ? '<p>Keine offenen Arbeitsentwürfe gefunden.</p>' : '<p>Keine Arbeitsentwürfe gefunden.</p>') : '')
        . '<ul class="admin-compact-list">';
    foreach ($listing['items'] as $draft) {
        $detailQuery = http_build_query(['entwurf' => $draft['draft_id'], 'seite' => $pageNumber,
            'suche' => $search, 'status' => $status]);
        $draftStatus = splitLegacyDraftStatusLabel($draft);
        echo '<li class="admin-compact-line"><a href="admin-legacy-drafts.php?' . h($detailQuery) . '"><strong>'
            . h($draft['title']) . '</strong></a><p>' . h($draft['legacy_namespace']) . ' / '
            . h($draft['legacy_source_id']) . ' · ' . h($draftStatus) . '</p></li>';
    }
    echo '</ul><nav aria-label="Arbeitsentwurfsseiten">';
    if ($pageNumber > 1) {
        echo '<a href="admin-legacy-drafts.php?'
            . h(http_build_query(['seite' => $pageNumber - 1, 'suche' => $search, 'status' => $status])) . '">Zurück</a> ';
    }
    echo 'Seite ' . $pageNumber . ' von ' . $listing['pages'];
    if ($pageNumber < $listing['pages']) {
        echo ' <a href="admin-legacy-drafts.php?'
            . h(http_build_query(['seite' => $pageNumber + 1, 'suche' => $search, 'status' => $status])) . '">Weiter</a>';
    }
    echo '</nav></section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
