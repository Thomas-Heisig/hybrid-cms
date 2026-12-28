<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-workshop.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-workshop-inbox.php';

function workshopFilteredTasks(array $catalog, array $state, string $search, string $status, string $group): array
{
    return array_values(array_filter($catalog['tasks'], static function (array $task) use (
        $state, $search, $status, $group
    ): bool {
        return ($status === 'all' || ($state['statuses'][$task['id']] ?? 'open') === $status)
            && ($group === '' || $task['group'] === $group)
            && ($search === '' || mb_stripos(implode(' ', [
                $task['id'], $task['title'], $task['location'], $task['group'], $task['kind'], $task['note'], $task['source'],
            ]), $search, 0, 'UTF-8') !== false);
    }));
}

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if ($user['role_key'] !== 'admin') {
        http_response_code(403);
        exit;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $catalog = splitWorkshopCatalog();
    if ($catalog === null) {
        http_response_code(404);
        exit('Kein Werkstattkatalog konfiguriert.');
    }
    $search = $_GET['q'] ?? '';
    $page = $_GET['page'] ?? '1';
    $statusFilter = $_GET['status_filter'] ?? 'all';
    $groupFilter = $_GET['gruppe'] ?? '';
    $groups = array_values(array_unique(array_filter(array_column($catalog['tasks'], 'group'), static fn(string $group): bool => $group !== '')));
    natcasesort($groups);
    if (!is_string($search) || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')
        || !is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $page) !== 1
        || !is_string($statusFilter) || !in_array($statusFilter, ['all', 'open', 'review', 'done'], true)
        || !is_string($groupFilter) || ($groupFilter !== '' && !in_array($groupFilter, $groups, true))) {
        http_response_code(400);
        exit('Der Werkstattfilter ist ungültig.');
    }
    $search = trim($search);
    $pageNumber = (int) $page;
    if ($method === 'POST') {
        checkCsrf();
        try {
            $action = $_POST['action'] ?? 'task';
            if ($action === 'task') {
                splitUpdateWorkshopTask(
                    $site['site_id'], splitText($_POST, 'task_id', 100), splitText($_POST, 'status', 16),
                    splitText($_POST, 'content_id', 32), splitText($_POST, 'state_revision', 64),
                    splitText($_POST, 'catalog_revision', 64), $user['user_id']
                );
            } elseif ($action === 'settings') {
                $enabled = $_POST['enabled'] ?? null;
                $expected = $_POST['expected'] ?? null;
                if (!in_array($enabled, ['0', '1'], true) || !in_array($expected, ['0', '1'], true)) {
                    throw new InvalidArgumentException('Die Werkstatteinstellung ist ungültig.');
                }
                splitWorkshopInboxSetEnabled($enabled === '1', $expected === '1', $user['user_id']);
            } elseif ($action === 'processed') {
                $id = $_POST['entry_id'] ?? null;
                $processed = $_POST['processed'] ?? null;
                $expected = $_POST['expected'] ?? null;
                $inbox = splitWorkshopInbox(false);
                if (!is_string($id) || !in_array($processed, ['0', '1'], true)
                    || !in_array($expected, ['0', '1'], true) || $inbox === null) {
                    throw new InvalidArgumentException('Die Einsendung ist ungültig.');
                }
                splitWorkshopSetProcessed($inbox, $site['site_id'], $id, $processed === '1', $expected === '1', $user['user_id']);
            } elseif ($action === 'delete') {
                $id = $_POST['entry_id'] ?? null;
                $inbox = splitWorkshopInbox(false);
                if (!is_string($id) || ($_POST['confirm'] ?? null) !== '1' || $inbox === null) {
                    throw new InvalidArgumentException('Bitte die Löschung ausdrücklich bestätigen.');
                }
                splitWorkshopDelete($inbox, $site['site_id'], $id, $user['user_id']);
            } else {
                throw new InvalidArgumentException('Die Werkstattaktion ist ungültig.');
            }
        } catch (InvalidArgumentException $error) {
            http_response_code(400);
            exit(h($error->getMessage()));
        }
        if ($action === 'task') {
            $updatedState = splitWorkshopState($site['site_id']);
            $filteredCount = count(workshopFilteredTasks($catalog, $updatedState, $search, $statusFilter, $groupFilter));
            $pageNumber = min($pageNumber, max(1, (int) ceil($filteredCount / 25)));
        }
        $returnQuery = http_build_query(['q' => $search, 'status_filter' => $statusFilter,
            'gruppe' => $groupFilter, 'page' => $pageNumber, 'saved' => '1']);
        redirect('admin-workshop.php?' . $returnQuery . '#' . ($action === 'task' ? 'werkstatt-aufgaben' : 'werkstatt-eingang'));
    }
    $inbox = splitWorkshopInbox(false);
    if (array_key_exists('download', $_GET)) {
        try {
            $id = $_GET['download'];
            if (!is_string($id) || $inbox === null) {
                throw new InvalidArgumentException('Die Quarantänedatei wurde nicht gefunden.');
            }
            $bytes = splitWorkshopAttachmentBytes($inbox, $site['site_id'], $id, $user['user_id']);
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="einsendung.bin"');
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
        } catch (InvalidArgumentException) {
            http_response_code(404);
        }
        exit;
    }
    $state = splitWorkshopState($site['site_id']);
    $tasks = workshopFilteredTasks($catalog, $state, $search, $statusFilter, $groupFilter);
    $pages = max(1, (int) ceil(count($tasks) / 25));
    if ($pageNumber > $pages) {
        http_response_code(404);
        exit;
    }
    $enabled = splitWorkshopInboxEnabled($inbox, $site['site_id']);
    $entries = $inbox === null ? [] : splitWorkshopEntries($inbox, $site['site_id'], $user['user_id']);
    $orphans = splitWorkshopOrphanCount($inbox, $site['site_id']);
    $revision = splitWorkshopRevision($state);
    $labels = ['open' => 'Offen', 'review' => 'In Prüfung', 'done' => 'Erledigt'];
    $visibleTasks = array_slice($tasks, ($pageNumber - 1) * 25, 25);
    $linkedIds = [];
    foreach ($visibleTasks as $task) {
        if (isset($state['links'][$task['id']])) {
            $linkedIds[] = $state['links'][$task['id']];
        }
    }
    $activeLinks = [];
    if ($linkedIds !== []) {
        $linkedIds = array_values(array_unique($linkedIds));
        $query = splitContentDatabase()->prepare(
            'SELECT content_id FROM content_items WHERE site_id = ? AND deleted_at IS NULL AND content_id IN ('
            . implode(',', array_fill(0, count($linkedIds), '?')) . ')'
        );
        $query->execute([$site['site_id'], ...$linkedIds]);
        $activeLinks = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
        $query->closeCursor();
    }
    $counts = ['open' => 0, 'review' => 0, 'done' => 0];
    foreach ($catalog['tasks'] as $task) {
        $counts[$state['statuses'][$task['id']] ?? 'open']++;
    }
    $unprocessed = count(array_filter($entries, static fn(array $entry): bool => (int) $entry['processed'] === 0));
    $targetOptions = splitPublishedPages(null, 101, 0, null, null, 'title_asc');
    $filterQuery = ['q' => $search, 'status_filter' => $statusFilter, 'gruppe' => $groupFilter];
    splitHtmlStart($site, 'Themenwerkstatt', true);
    echo '<header class="workshop-heading"><h1>Themenwerkstatt</h1><p>' . h($catalog['title']) . '</p></header>'
        . '<details class="workshop-intro"><summary>Hinweise zur Themenreise</summary><p>'
        . nl2br(h($catalog['intro']), false) . '</p></details>'
        . '<p class="workshop-safety">Zugang, Rechte und Denkmalschutz für jedes Objekt einzeln prüfen.</p>'
        . '<div class="workshop-overview" aria-label="Aufgabenübersicht"><span>Gesamt <strong>' . count($catalog['tasks']) . '</strong></span>';
    foreach ($labels as $value => $label) {
        echo '<span>' . h($label) . ' <strong>' . $counts[$value] . '</strong></span>';
    }
    echo '<span>Eingang <strong>' . $unprocessed . ' unbearbeitet</strong></span></div>';
    if (($_GET['saved'] ?? null) === '1') {
        echo '<p role="status">Änderung gespeichert.</p>';
    }
    echo '<div class="cms-tab-container" data-cms-tabs="Themenwerkstatt"><section id="werkstatt-eingang" data-cms-tab="Eingang">'
        . '<div class="workshop-section-heading"><div><h2>Privater Werkstatteingang</h2>'
        . '<p>Vor der Aktivierung Datenschutzinformationen und Löschabläufe festlegen. '
        . 'Einsendungen und Dateien werden nicht automatisch veröffentlicht.</p></div>'
        . '<span class="workshop-badge">' . ($enabled ? 'Aktiv' : 'Deaktiviert') . '</span></div>';
    if ($orphans > 0) {
        echo '<p role="alert">' . $orphans . ' nicht zugeordnete Quarantäneverzeichnisse müssen geprüft werden.</p>';
    }
    echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="settings"><input type="hidden" name="expected" value="'
        . ($enabled ? '1' : '0') . '"><input type="hidden" name="enabled" value="' . ($enabled ? '0' : '1') . '">'
        . '<button>Eingang '
        . ($enabled ? 'deaktivieren' : 'aktivieren') . '</button></form>';
    if ($enabled) {
        echo '<p><a href="workshop.php">Öffentliche Werkstatt öffnen</a> (nur bei veröffentlichter Werkstattseite).</p>';
    }
    echo '<h3>Einsendungen (' . count($entries) . ' · ' . $unprocessed . ' unbearbeitet)</h3>';
    if ($entries === []) {
        echo '<p class="workshop-empty">Noch keine Einsendungen vorhanden.</p>';
    }
    echo '<div class="workshop-entries" data-cms-paginate data-cms-page-size="10">';
    foreach ($entries as $entry) {
        $task = json_decode($entry['task_json'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($task) || !is_string($task['title'] ?? null)) {
            throw new SplitRuntimeException('Ein Werkstatt-Einsendungsnachweis ist ungültig.');
        }
        echo '<details class="workshop-entry"><summary><strong>' . h($task['title']) . '</strong>'
            . '<span>' . ((int) $entry['processed'] === 1 ? 'Bearbeitet' : 'Unbearbeitet') . ' · '
            . h($entry['received_at']) . '</span></summary><div class="workshop-entry-body"><p>'
            . 'Aufgabe: ' . h($entry['task_id']) . ' · '
            . h($entry['received_at']) . ' · ' . h($entry['name']) . ' · ' . h($entry['email']) . '</p><p>'
            . nl2br(h($entry['message']), false) . '</p><p>Herkunft: ' . nl2br(h($entry['source']), false)
            . ' · Rechte: ' . h($entry['rights']) . '</p>';
        $policy = $task['submission_policy'] ?? null;
        if (is_array($policy) && ($policy['version'] ?? null) === 1) {
            $creditLabels = ['named' => 'Namensnennung', 'anonymous' => 'Keine Namensnennung gewünscht', 'undecided' => 'Noch ungeklärt'];
            $credit = $creditLabels[$policy['credit_preference'] ?? ''] ?? 'Ungeklärt';
            echo '<p><strong>Urhebernennung:</strong> ' . h($credit);
            if (($policy['credit_preference'] ?? '') === 'named') {
                echo ' – ' . h((string) ($policy['credit_name'] ?? ''));
            }
            echo '</p><p><strong>Nutzungsfreigabe:</strong> '
                . (($policy['publication_permission'] ?? false) === true ? 'Ausdrücklich erteilt; Rechte und Inhalt vor Veröffentlichung prüfen.' : 'Nicht erteilt; nicht allein aufgrund der Einsendung veröffentlichen.')
                . ' <small>Erfasst: ' . h((string) ($policy['accepted_at'] ?? '')) . '</small></p>';
        } else {
            echo '<p><strong>Nutzungsfreigabe:</strong> Keine ausdrückliche Nutzungsfreigabe erfasst (ältere Einsendung).</p>';
        }
        $location = $task['photo_location'] ?? null;
        if (is_array($location) && ($location['version'] ?? null) === 1) {
            echo '<p><strong>Privater Aufnahmeort (ungeprüft):</strong> Keine automatische Veröffentlichung.</p>';
            foreach (['browser' => 'Gerätestandort bei Einsendung', 'exif' => 'GPS im JPEG-Foto'] as $kind => $label) {
                $point = $location[$kind] ?? null;
                if (!is_array($point) || !is_numeric($point['latitude'] ?? null) || !is_numeric($point['longitude'] ?? null)) {
                    continue;
                }
                echo '<p>' . h($label) . ': ' . h((string) $point['latitude']) . ', ' . h((string) $point['longitude']);
                if ($kind === 'browser' && is_numeric($point['accuracy_m'] ?? null)) {
                    echo ' (ca. ' . h((string) $point['accuracy_m']) . ' m Genauigkeit)';
                }
                echo '</p>';
            }
            echo '<p><small>Standorteinwilligung: ' . h((string) ($location['accepted_at'] ?? '')) . '</small></p>';
        }
        if ($entry['file_name'] !== null) {
            echo '<p>Ungeprüfte Quarantänedatei: ' . h($entry['file_name']) . ' · '
                . (int) $entry['file_size'] . ' Bytes. Vor dem Öffnen gesondert prüfen. '
                . '<a href="?download=' . rawurlencode($entry['entry_id']) . '">Datei herunterladen</a></p>';
        }
        echo '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="processed"><input type="hidden" name="entry_id" value="'
            . h($entry['entry_id']) . '"><input type="hidden" name="expected" value="' . (int) $entry['processed']
            . '"><input type="hidden" name="processed" value="' . ((int) $entry['processed'] === 1 ? '0' : '1') . '">'
            . '<button>' . ((int) $entry['processed'] === 1 ? 'Wieder öffnen' : 'Als bearbeitet markieren') . '</button></form>'
            . '<form method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="entry_id" value="'
            . h($entry['entry_id']) . '"><label><input type="checkbox" name="confirm" value="1" required>'
            . ' Einsendung und Datei endgültig löschen</label><button>Löschen</button></form></div></details>';
    }
    echo '</div></section><section id="werkstatt-aufgaben" data-cms-tab="Aufgaben" data-cms-tab-active>'
        . '<form class="workshop-filters" method="get" action="admin-workshop.php#werkstatt-aufgaben" role="search">'
        . '<div><label for="q">Aufgaben suchen</label><input type="search" id="q" name="q" maxlength="128" value="'
        . h($search) . '" placeholder="Titel, Ort oder Kennung"></div>'
        . '<div><label for="workshop-status-filter">Status</label><select id="workshop-status-filter" name="status_filter">'
        . '<option value="all"' . ($statusFilter === 'all' ? ' selected' : '') . '>Alle Status</option>';
    foreach ($labels as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($statusFilter === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></div><div><label for="workshop-group-filter">Gruppe</label>'
        . '<select id="workshop-group-filter" name="gruppe"><option value="">Alle Gruppen</option>';
    foreach ($groups as $group) {
        echo '<option value="' . h($group) . '"' . ($groupFilter === $group ? ' selected' : '') . '>' . h($group) . '</option>';
    }
    echo '</select></div><div class="workshop-filter-actions"><button type="submit">Filtern</button>'
        . '<a href="admin-workshop.php#werkstatt-aufgaben">Zurücksetzen</a></div></form>'
        . '<p class="workshop-result-count">' . count($tasks) . ' von ' . count($catalog['tasks'])
        . ' Aufgaben gefunden. Änderungen bitte für jede Aufgabe einzeln speichern.</p>';
    if ($tasks === []) {
        echo '<p class="workshop-empty">Keine Aufgaben gefunden. Passen Sie die Filter an.</p>';
    }
    if ($targetOptions !== []) {
        echo '<datalist id="workshop-content-targets">';
        foreach ($targetOptions as $target) {
            echo '<option value="' . h($target['content_id']) . '" label="' . h($target['title'] ?: $target['slug']) . '"></option>';
        }
        echo '</datalist>';
    }
    echo '<div class="workshop-tasks">';
    foreach ($visibleTasks as $task) {
        $id = $task['id'];
        $status = $state['statuses'][$id] ?? 'open';
        $contentId = $state['links'][$id] ?? '';
        $catalogTarget = $contentId === '' ? splitWorkshopTargetId($task, $state) : '';
        echo '<details class="workshop-task"><summary><span class="workshop-task-title"><strong>' . h($task['title'])
            . '</strong><small>' . h($task['location']) . ' · ' . h($task['kind']) . ' · ' . h($task['group'])
            . '</small></span><span class="workshop-badge workshop-badge--' . h($status) . '">'
            . h($labels[$status]) . '</span></summary><div class="workshop-task-body">'
            . '<p><strong>Kennung:</strong> ' . h($id) . '</p><p>' . nl2br(h($task['note']), false) . '</p>';
        if ($task['source'] !== '') {
            echo '<p>Quelle: <a href="' . h($task['source']) . '" target="_blank" rel="noopener noreferrer">'
                . h($task['source']) . '</a></p>';
        }
        if ($contentId !== '' && isset($activeLinks[$contentId])) {
            echo '<p><a href="admin.php?bearbeiten=' . rawurlencode($contentId) . '">Zugeordneten Inhalt öffnen</a></p>';
        } elseif ($contentId !== '') {
            echo '<p role="alert">Der zugeordnete Inhalt ist nicht mehr verfügbar.</p>';
        } elseif ($catalogTarget !== '') {
            echo '<p>Katalogverweis: <a href="admin.php?bearbeiten=' . rawurlencode($catalogTarget)
                . '">Vorhandenen Inhalt prüfen</a>. Die Zuordnung ist noch nicht redaktionell bestätigt.</p>';
        }
        echo '<form class="workshop-task-form" method="post"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
            . '<input type="hidden" name="action" value="task">'
            . '<input type="hidden" name="task_id" value="' . h($id) . '">'
            . '<input type="hidden" name="state_revision" value="' . h($revision) . '">'
            . '<input type="hidden" name="catalog_revision" value="' . h($catalog['revision']) . '">'
            . '<div><label for="status-' . h($id) . '">Status</label><select id="status-' . h($id) . '" name="status">';
        foreach ($labels as $value => $label) {
            echo '<option value="' . h($value) . '"' . ($status === $value ? ' selected' : '') . '>'
                . h($label) . '</option>';
        }
        echo '</select></div><div><label for="content-' . h($id) . '">Inhalts-ID (optional)</label><input id="content-'
            . h($id) . '" name="content_id" maxlength="32" pattern="[a-f0-9]{32}" list="workshop-content-targets" value="'
            . h($contentId !== '' ? $contentId : $catalogTarget) . '" placeholder="ID auswählen oder eintragen"></div>'
            . '<button>Aufgabe speichern</button></form>'
            . '<p class="workshop-form-help">Bis zu 101 veröffentlichte Inhalte werden vorgeschlagen; '
            . 'andere vorhandene Inhalte können per ID zugeordnet werden. '
            . 'Für erledigte Aufgaben sind öffentliche Einsendungen geschlossen.</p>'
            . '</div></details>';
    }
    echo '</div><nav aria-label="Seiten">';
    if ($pageNumber > 1) {
        echo '<a href="?' . h(http_build_query($filterQuery + ['page' => $pageNumber - 1])) . '#werkstatt-aufgaben">Zurück</a> ';
    }
    echo 'Seite ' . $pageNumber . ' von ' . $pages;
    if ($pageNumber < $pages) {
        echo ' <a href="?' . h(http_build_query($filterQuery + ['page' => $pageNumber + 1])) . '#werkstatt-aufgaben">Weiter</a>';
    }
    echo '</nav></section></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
