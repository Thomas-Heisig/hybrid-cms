<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-overview.php';

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (!in_array($user['role_key'], ['admin', 'editor', 'reviewer'], true)) {
        http_response_code(403);
        exit('Dieser Bereich ist nicht freigegeben.');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $defaults = ['suche' => '', 'typ' => '', 'status' => '', 'sprache' => '', 'autor' => '',
        'meine' => '', 'von' => '', 'bis' => '', 'sortierung' => 'date', 'richtung' => 'desc',
        'ansicht' => 'tabelle', 'anzahl' => '50', 'seite' => '1'];
    $input = [];
    foreach ($defaults as $key => $default) {
        $input[$key] = $_GET[$key] ?? $default;
        if (!is_string($input[$key]) || strlen($input[$key]) > 128 || !mb_check_encoding($input[$key], 'UTF-8')) {
            throw new InvalidArgumentException('Ein Listenfilter ist ungültig.');
        }
    }
    $input['suche'] = trim($input['suche']);
    if (($input['typ'] !== '' && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $input['typ']) !== 1)
        || ($input['sprache'] !== '' && preg_match('/\A[a-zA-Z0-9-]{1,35}\z/D', $input['sprache']) !== 1)
        || ($input['autor'] !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $input['autor']) !== 1)
        || !in_array($input['meine'], ['', '1'], true)
        || !in_array($input['sortierung'], ['date', 'title', 'status'], true)
        || !in_array($input['richtung'], ['asc', 'desc'], true)
        || !in_array($input['ansicht'], ['tabelle', 'karten'], true)
        || !in_array($input['anzahl'], ['25', '50', '100'], true)
        || preg_match('/\A[1-9][0-9]{0,5}\z/D', $input['seite']) !== 1) {
        throw new InvalidArgumentException('Ein Listenfilter ist ungültig.');
    }
    foreach (['von', 'bis'] as $date) {
        if ($input[$date] !== '') {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $input[$date]);
            if ($parsed === false || $parsed->format('Y-m-d') !== $input[$date]) {
                throw new InvalidArgumentException('Das Filterdatum ist ungültig.');
            }
        }
    }
    if ($input['von'] !== '' && $input['bis'] !== '' && $input['von'] > $input['bis']) {
        throw new InvalidArgumentException('Das Anfangsdatum liegt nach dem Enddatum.');
    }
    $cms = splitCmsDatabase();
    $content = splitContentDatabase();
    $names = splitOverviewUserNames($cms, $site['site_id']);
    $statusQuery = $content->prepare(
        'SELECT DISTINCT v.lifecycle FROM content_versions v JOIN content_items i ON i.site_id = v.site_id '
        . 'AND i.content_id = v.content_id AND i.deleted_at IS NULL WHERE v.site_id = :site '
        . 'AND v.version_no = (SELECT MAX(v2.version_no) FROM content_versions v2 '
        . 'WHERE v2.site_id = v.site_id AND v2.content_id = v.content_id) ORDER BY v.lifecycle'
    );
    $statusQuery->execute(['site' => $site['site_id']]);
    $statuses = array_values(array_unique(array_merge(['draft', 'scheduled', 'published', 'archived'], $statusQuery->fetchAll(PDO::FETCH_COLUMN))));
    $result = splitOverviewContent($content, $cms, $site['site_id'], [
        'search' => $input['suche'], 'type' => $input['typ'], 'status' => $input['status'],
        'language' => $input['sprache'], 'author' => $input['autor'],
        'mine' => $input['meine'] === '1' ? $user['user_id'] : '',
        'from' => $input['von'], 'to' => $input['bis'], 'sort' => $input['sortierung'],
        'direction' => $input['richtung'], 'limit' => (int) $input['anzahl'], 'page' => (int) $input['seite'],
    ]);
    $coverUrls = splitOverviewCoverUrls($content, $site, $result['items']);
    $themePlaceholder = splitOverviewThemePlaceholder($content, $site);
    $url = static function (array $changes) use ($input): string {
        return 'admin-content.php?' . http_build_query(array_merge($input, $changes), '', '&', PHP_QUERY_RFC3986);
    };
    $sortLink = static function (string $key, string $label) use ($input, $url): string {
        $direction = $input['sortierung'] === $key && $input['richtung'] === 'asc' ? 'desc' : 'asc';
        $arrow = $input['sortierung'] === $key ? ($input['richtung'] === 'asc' ? ' ↑' : ' ↓') : '';
        return '<a href="' . h($url(['sortierung' => $key, 'richtung' => $direction, 'seite' => '1']))
            . '">' . h($label . $arrow) . '</a>';
    };
    $sortAttribute = static function (string $key) use ($input): string {
        if ($input['sortierung'] !== $key) {
            return '';
        }
        return ' aria-sort="' . ($input['richtung'] === 'asc' ? 'ascending' : 'descending') . '"';
    };
    $singleActions = static function (array $item) use ($user): string {
        if ($user['role_key'] !== 'admin' || (int) $item['version_no'] > 2147483646
            || !in_array($item['lifecycle'], ['draft', 'published', 'scheduled', 'archived'], true)) {
            return '';
        }
        $params = ['id' => $item['content_id'], 'version' => (int) $item['version_no']];
        $links = '';
        foreach (['archive' => 'Archivieren', 'trash' => 'In Papierkorb'] as $action => $label) {
            if ($action === 'archive' && $item['lifecycle'] === 'archived') {
                continue;
            }
            $href = 'admin-content-action.php?' . http_build_query(['action' => $action] + $params, '', '&', PHP_QUERY_RFC3986);
            $links .= ' · <a href="' . h($href) . '" aria-label="' . h($item['title'] . ': ' . $label) . '">'
                . h($label) . '</a>';
        }
        return $links;
    };
    $filterLabels = [
        'suche' => 'Suche: ' . $input['suche'],
        'typ' => 'Typ: ' . splitContentTypeLabel($input['typ']),
        'status' => 'Status: ' . splitOverviewStatusLabel($input['status']),
        'sprache' => 'Sprache: ' . $input['sprache'],
        'autor' => 'Bearbeiter: ' . ($names[$input['autor']] ?? 'Unbekannt'),
        'meine' => 'Nur meine letzten Fassungen',
        'von' => 'Ab: ' . $input['von'],
        'bis' => 'Bis: ' . $input['bis'],
    ];
    $activeFilters = array_filter($filterLabels, static fn(string $key): bool => $input[$key] !== '', ARRAY_FILTER_USE_KEY);
    $preset = array_merge($defaults, ['typ' => $input['typ'], 'ansicht' => $input['ansicht'], 'anzahl' => $input['anzahl']]);
    $presetUrl = static fn(array $changes): string =>
        'admin-content.php?' . http_build_query(array_merge($preset, $changes), '', '&', PHP_QUERY_RFC3986);
    $weekStart = (new DateTimeImmutable('monday this week'))->format('Y-m-d');
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $publicViews = array_flip(array_diff_key(splitPublicOverviewTypes(), ['sagen' => true]));
    $publicQuery = isset($publicViews[$input['typ']]) ? ['ansicht' => $publicViews[$input['typ']]] : null;
    if ($publicQuery !== null && ($input['sprache'] === ''
        || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D', $input['sprache']) === 1)) {
        $publicQuery['sprache'] = $input['sprache'];
    }
    splitHtmlStart($site, 'Inhalte', true);
    echo '<header class="cms-content-header"><div><h1>Inhalte'
        . ($input['typ'] === '' ? '' : ' · ' . h(splitContentTypeLabel($input['typ']))) . '</h1>'
        . '<p>Inhalte öffnen, bearbeiten, recherchieren und Fassungen verwalten. Die Statusangabe bezieht sich auf die neueste gespeicherte Fassung. '
        . 'Ein Entwurf kann eine ältere veröffentlichte Fassung haben.</p></div>';
    if ($user['role_key'] !== 'reviewer') {
        echo '<a class="cms-action-link" href="admin.php#neuer-entwurf">Neuer Entwurf</a>';
    }
    echo '</header>';
    echo '<section class="content-list-stats" aria-label="Listenübersicht">'
        . '<article><span>Gefundene Inhalte</span><strong>' . $result['total'] . '</strong></article>'
        . '<article><span>Aktive Filter</span><strong>' . count($activeFilters) . '</strong></article>'
        . '<article><span>Seite</span><strong>' . (int) $input['seite'] . ' / ' . $result['pages'] . '</strong></article>'
        . '<article><span>Darstellung</span><strong>' . ($input['ansicht'] === 'karten' ? 'Karten' : 'Tabelle') . '</strong></article>'
        . '</section>';
    echo '<nav class="cms-overview-presets" aria-label="Inhaltsbereiche">'
        . '<a href="admin-content.php">Alle Inhalte</a>'
        . '<a href="admin-content.php?typ=post">Beiträge</a>'
        . '<a href="admin-content.php?typ=chronology">Chronik</a>'
        . '<a href="admin-content.php?typ=place">Orte</a>'
        . '<a href="admin-content.php?typ=topic">Themen</a>'
        . '<a href="' . h($presetUrl(['status' => 'archived'])) . '">Archiv'
        . ($input['typ'] === '' ? '' : ' · ' . h(splitContentTypeLabel($input['typ']))) . '</a>'
        . ($user['role_key'] === 'admin' ? '<a href="admin-content-trash.php'
            . ($input['typ'] === '' ? '' : '?typ=' . rawurlencode($input['typ'])) . '">Papierkorb'
            . ($input['typ'] === '' ? '' : ' · ' . h(splitContentTypeLabel($input['typ']))) . '</a>' : '')
        . '</nav>'
        . ($publicQuery === null ? '' : '<p><a href="index.php?'
            . h(http_build_query($publicQuery, '', '&', PHP_QUERY_RFC3986))
            . '">Passende öffentliche Übersicht öffnen</a> (zeigt nur veröffentlichte Inhalte).</p>')
        . ($user['role_key'] !== 'reviewer'
        ? '<p><a href="admin-editor-saves.php">Meine Server-Sicherungen</a></p>' : '')
        . ($user['role_key'] === 'admin'
            ? '<p>Inhalte können einzeln über ihre Aktionen oder gemeinsam durch Auswahl, '
                . 'Aktion unter der Liste und Bestätigung archiviert oder in den Papierkorb verschoben werden.</p>' : '')
        . ($user['role_key'] !== 'reviewer'
            ? '<p>Die Korrektur gleichrangiger Überschriften erstellt eine neue Entwurfsfassung. '
                . 'Sie verändert nur Überschriften auf derselben zu tiefen Ebene und veröffentlicht nichts; '
                . 'andere Fälle bleiben zur redaktionellen Prüfung unverändert.</p>' : '')
        . ($input['status'] === 'archived' && $user['role_key'] !== 'reviewer'
            ? '<p>Zum Wiederherstellen eines archivierten Inhalts die Versionsnummer öffnen '
                . 'und eine Fassung als neuen Entwurf wiederherstellen.</p>' : '')
        . '<nav class="cms-overview-presets" aria-label="Schnellfilter">'
        . '<a href="' . h($presetUrl(['meine' => '1', 'status' => 'draft'])) . '">Meine zuletzt gespeicherten Entwürfe</a>'
        . '<a href="' . h($presetUrl(['meine' => '1'])) . '">Nur meine letzten Fassungen</a>'
        . '<a href="' . h($presetUrl(['von' => $weekStart, 'bis' => $today])) . '">Diese Woche geändert</a></nav>'
        . '<form class="cms-content-filters" method="get" action="admin-content.php">'
        . '<div class="cms-filter-field"><label for="overview-search">Titel, Slug oder Bearbeiter suchen</label>'
        . '<input type="search" id="overview-search" name="suche" maxlength="128" value="' . h($input['suche']) . '">'
        . '</div><div class="cms-filter-field"><label for="overview-type">Inhaltstyp</label>'
        . '<select id="overview-type" name="typ"><option value="">Alle Typen</option>';
    foreach (splitContentRoles($content, $site['site_id']) as $type) {
        echo '<option value="' . h($type) . '"' . ($input['typ'] === $type ? ' selected' : '') . '>'
            . h(splitContentTypeLabel($type)) . '</option>';
    }
    echo '</select></div><div class="cms-filter-field"><label for="overview-status">Fassungsstatus</label>'
        . '<select id="overview-status" name="status">'
        . '<option value="">Alle Status</option>';
    foreach ($statuses as $status) {
        echo '<option value="' . h($status) . '"' . ($input['status'] === $status ? ' selected' : '') . '>'
            . h(splitOverviewStatusLabel($status)) . '</option>';
    }
    echo '</select></div><div class="cms-filter-field"><label for="overview-language">Sprache</label><input id="overview-language" name="sprache" '
        . 'maxlength="35" value="' . h($input['sprache']) . '" placeholder="z. B. de">'
        . '</div><div class="cms-filter-field"><label for="overview-author">Letzte Fassung gespeichert von</label>'
        . '<select id="overview-author" name="autor">'
        . '<option value="">Alle Bearbeiter</option>';
    foreach ($names as $id => $name) {
        echo '<option value="' . h($id) . '"' . ($input['autor'] === $id ? ' selected' : '') . '>' . h($name) . '</option>';
    }
    echo '</select></div><div class="cms-filter-field"><label for="overview-from">Geändert ab</label>'
        . '<input type="date" id="overview-from" name="von" value="' . h($input['von']) . '"></div>'
        . '<div class="cms-filter-field"><label for="overview-to">Geändert bis</label>'
        . '<input type="date" id="overview-to" name="bis" value="' . h($input['bis']) . '"></div>'
        . '<div class="cms-filter-field"><label for="overview-limit">Pro Seite</label>'
        . '<select id="overview-limit" name="anzahl">';
    foreach (['25', '50', '100'] as $limit) {
        echo '<option' . ($input['anzahl'] === $limit ? ' selected' : '') . '>' . $limit . '</option>';
    }
    echo '</select></div><label class="cms-filter-check"><input type="checkbox" name="meine" value="1"'
        . ($input['meine'] === '1' ? ' checked' : '') . '> Nur meine letzten Fassungen</label>'
        . '<input type="hidden" name="sortierung" value="' . h($input['sortierung']) . '">'
        . '<input type="hidden" name="richtung" value="' . h($input['richtung']) . '">'
        . '<input type="hidden" name="ansicht" value="' . h($input['ansicht']) . '">'
        . '<div class="cms-filter-actions"><button>Filter anwenden</button>'
        . '<a href="admin-content.php">Filter zurücksetzen</a></div></form>';
    if ($activeFilters !== []) {
        echo '<nav class="cms-filter-chips" aria-label="Aktive Filter"><span>Aktiv:</span>';
        foreach ($activeFilters as $key => $label) {
            echo '<a href="' . h($url([$key => '', 'seite' => '1'])) . '" aria-label="'
                . h($label . ' entfernen') . '">' . h($label) . ' <span aria-hidden="true">×</span></a>';
        }
        echo '</nav>';
    }
    echo '<div class="content-result-toolbar"><div><strong>' . $result['total'] . ' Inhalte</strong>'
        . '<span>Seite ' . (int) $input['seite'] . ' von ' . $result['pages'] . '</span></div>'
        . '<nav aria-label="Darstellung"><a class="content-view-link'
        . ($input['ansicht'] === 'tabelle' ? ' is-active' : '') . '"'
        . ($input['ansicht'] === 'tabelle' ? ' aria-current="page"' : '') . ' href="'
        . h($url(['ansicht' => 'tabelle'])) . '">Tabelle</a><a class="content-view-link'
        . ($input['ansicht'] === 'karten' ? ' is-active' : '') . '"'
        . ($input['ansicht'] === 'karten' ? ' aria-current="page"' : '') . ' href="'
        . h($url(['ansicht' => 'karten'])) . '">Karten</a></nav></div>';
    if ($input['suche'] !== '' && $result['total'] > 50) {
        echo '<p>Mehr als 50 Treffer – bitte die Suche bei Bedarf verfeinern.</p>';
    }
    if ($result['items'] === []) {
        $filtered = $input['suche'] !== '' || $input['typ'] !== '' || $input['status'] !== ''
            || $input['sprache'] !== '' || $input['autor'] !== '' || $input['meine'] !== ''
            || $input['von'] !== '' || $input['bis'] !== '';
        if ((int) $input['seite'] > 1 && $result['total'] > 0) {
            echo '<p>Auf dieser Seite gibt es keine Inhalte. <a href="' . h($url(['seite' => '1']))
                . '">Zur ersten Seite</a></p>';
        } elseif (count($activeFilters) === 1 && isset($activeFilters['typ'])) {
            echo '<p>Noch keine Inhalte dieses Typs vorhanden.'
                . ($user['role_key'] === 'reviewer' ? '' : ' <a href="admin.php#neuer-entwurf">Neuen Entwurf erstellen</a>') . '</p>';
        } elseif ($filtered) {
            echo '<p>Keine Ergebnisse für diese Filter. <a href="admin-content.php">Filter zurücksetzen</a></p>';
        } else {
            echo '<p>Noch keine Inhalte vorhanden.'
                . ($user['role_key'] === 'reviewer' ? '' : ' <a href="admin.php#neuer-entwurf">Ersten Entwurf erstellen</a>') . '</p>';
        }
    } elseif ($input['ansicht'] === 'tabelle') {
        if ($user['role_key'] !== 'reviewer') {
            echo '<form method="post" action="admin-content-bulk.php"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '">';
        }
        echo '<div class="cms-table-wrap cms-content-table-scroll" role="region" aria-label="Inhaltsliste – horizontal scrollbar" tabindex="0"><table class="cms-content-table"><thead><tr><th' . $sortAttribute('title') . '>'
            . $sortLink('title', 'Titel') . '</th><th' . $sortAttribute('status') . '>'
            . $sortLink('status', 'Fassungsstatus') . '</th><th>Bearbeiter</th><th' . $sortAttribute('date') . '>'
            . $sortLink('date', 'Zuletzt geändert') . '</th><th>Sprache</th><th>Version</th><th>Aktionen</th></tr></thead><tbody>';
        foreach ($result['items'] as $item) {
            $edit = 'admin.php?bearbeiten=' . rawurlencode($item['content_id']);
            $preview = 'preview.php?inhalt=' . rawurlencode($item['content_id']) . '&fassung=' . rawurlencode($item['version_id']);
            $history = 'admin.php?versionen=' . rawurlencode($item['content_id']);
            $target = $user['role_key'] === 'reviewer' ? $preview : ($item['lifecycle'] === 'archived' ? $history : $edit);
            echo '<tr><td>'
                . ($user['role_key'] !== 'reviewer' && ($item['lifecycle'] === 'draft'
                    || ($user['role_key'] === 'admin' && in_array($item['lifecycle'], ['published', 'scheduled', 'archived'], true)))
                    ? '<label><input type="checkbox" name="content[]" value="' . h($item['content_id'])
                        . ':' . (int) $item['version_no'] . '"> <span class="cms-visually-hidden">Entwurf auswählen: '
                        . h($item['title']) . '</span></label> ' : '')
                . splitOverviewThumbnailHtml($coverUrls[$item['version_id']] ?? null, $themePlaceholder)
                . '<a href="' . h($target) . '">' . h($item['title']) . '</a><br><small>'
                . h(splitContentTypeLabel($item['role_key'])) . ' · ' . h($item['slug']) . '</small></td>'
                . '<td>' . splitOverviewBadge($item['lifecycle']) . '</td><td>'
                . h($names[$item['created_by']] ?? 'Unbekannt') . '</td><td>' . splitOverviewTime($item['created_at'])
                . '</td><td>' . h($item['language']) . '</td><td>'
                . ($user['role_key'] === 'reviewer' ? (string) (int) $item['version_no']
                    : '<a href="' . h($history) . '">' . (int) $item['version_no'] . '</a>')
                . '</td><td><a href="' . h($preview) . '">Vorschau</a>'
                . ($user['role_key'] === 'reviewer' || $item['lifecycle'] === 'archived'
                    ? '' : ' · <a href="' . h($edit) . '">Bearbeiten</a>')
                . ($user['role_key'] !== 'reviewer' && $item['lifecycle'] === 'draft'
                    ? ' · <a href="admin-workflow.php?content=' . rawurlencode($item['content_id'])
                        . '&amp;version=' . rawurlencode($item['version_id']) . '">Prüfung anfragen</a>' : '')
                . $singleActions($item)
                . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($user['role_key'] !== 'reviewer') {
            echo '<label><input type="checkbox" name="confirm" value="1" required> '
                . 'Ich bestätige die gewählte Aktion für die ausgewählten Inhalte.</label>'
                . '<label>Aktion <select name="action" required><option value="">Bitte wählen</option>'
                . '<option value="publish">Veröffentlichen</option><option value="repair-headings">Gleichrangige Überschriften korrigieren</option>'
                . '<option value="language">Sprache zuweisen</option>'
                . ($user['role_key'] === 'admin'
                    ? '<option value="archive">Archivieren</option><option value="trash">In Papierkorb verschieben</option>' : '') . '</select></label> '
                . '<label>Sprache (z. B. de oder en-US) <input name="language" maxlength="5" pattern="[a-z]{2}(-[A-Z]{2})?"></label> '
                . '<button type="submit">Aktion ausführen</button>'
                . '<p>Eine Sprachzuweisung erstellt eine neue Entwurfsfassung; sie übersetzt den Inhalt nicht.'
                . ($user['role_key'] === 'admin' ? ' Archivieren und Löschen beenden alle Veröffentlichungen und geplanten Termine. '
                    . 'Offene Prüfanfragen müssen separat zurückgezogen werden. <a href="admin-content-trash.php">Inhaltspapierkorb</a>.' : '') . '</p></form>';
        }
    } else {
        if ($user['role_key'] !== 'reviewer') {
            echo '<form method="post" action="admin-content-bulk.php"><input type="hidden" name="csrf" value="'
                . h(csrfToken()) . '">';
        }
        echo '<p>Sortieren: ' . $sortLink('title', 'Titel') . ' · ' . $sortLink('status', 'Status')
            . ' · ' . $sortLink('date', 'Datum') . '</p><div class="cms-content-cards">';
        foreach ($result['items'] as $item) {
            $preview = 'preview.php?inhalt=' . rawurlencode($item['content_id']) . '&fassung=' . rawurlencode($item['version_id']);
            $history = 'admin.php?versionen=' . rawurlencode($item['content_id']);
            $target = $user['role_key'] === 'reviewer'
                ? $preview
                : 'admin.php?' . ($item['lifecycle'] === 'archived' ? 'versionen=' : 'bearbeiten=') . rawurlencode($item['content_id']);
            echo '<article><h2>'
                . ($user['role_key'] !== 'reviewer' && ($item['lifecycle'] === 'draft'
                    || ($user['role_key'] === 'admin' && in_array($item['lifecycle'], ['published', 'scheduled', 'archived'], true)))
                    ? '<label><input type="checkbox" name="content[]" value="' . h($item['content_id'])
                        . ':' . (int) $item['version_no'] . '"> <span class="cms-visually-hidden">Entwurf auswählen: '
                        . h($item['title']) . '</span></label> ' : '')
                . splitOverviewThumbnailHtml($coverUrls[$item['version_id']] ?? null, $themePlaceholder)
                . '<a href="' . h($target) . '">' . h($item['title']) . '</a></h2><p>'
                . splitOverviewBadge($item['lifecycle']) . ' · ' . h(splitContentTypeLabel($item['role_key']))
                . ' · ' . h($item['language']) . '</p><p>' . h($names[$item['created_by']] ?? 'Unbekannt')
                . ' · ' . splitOverviewTime($item['created_at']) . ' · Fassung '
                . ($user['role_key'] === 'reviewer' ? (string) (int) $item['version_no']
                    : '<a href="' . h($history) . '">' . (int) $item['version_no'] . '</a>')
                . '</p><p><a href="' . h($preview) . '">Vorschau</a>'
                . ($user['role_key'] !== 'reviewer' && $item['lifecycle'] === 'draft'
                    ? ' · <a href="admin-workflow.php?content=' . rawurlencode($item['content_id'])
                        . '&amp;version=' . rawurlencode($item['version_id']) . '">Prüfung anfragen</a>' : '')
                . $singleActions($item)
                . '</p></article>';
        }
        echo '</div>';
        if ($user['role_key'] !== 'reviewer') {
            echo '<label><input type="checkbox" name="confirm" value="1" required> '
                . 'Ich bestätige die gewählte Aktion für die ausgewählten Inhalte.</label>'
                . '<label>Aktion <select name="action" required><option value="">Bitte wählen</option>'
                . '<option value="publish">Veröffentlichen</option><option value="repair-headings">Gleichrangige Überschriften korrigieren</option>'
                . '<option value="language">Sprache zuweisen</option>'
                . ($user['role_key'] === 'admin'
                    ? '<option value="archive">Archivieren</option><option value="trash">In Papierkorb verschieben</option>' : '') . '</select></label> '
                . '<label>Sprache (z. B. de oder en-US) <input name="language" maxlength="5" pattern="[a-z]{2}(-[A-Z]{2})?"></label> '
                . '<button type="submit">Aktion ausführen</button>'
                . '<p>Eine Sprachzuweisung erstellt eine neue Entwurfsfassung; sie übersetzt den Inhalt nicht.'
                . ($user['role_key'] === 'admin' ? ' Archivieren und Löschen beenden alle Veröffentlichungen und geplanten Termine. '
                    . 'Offene Prüfanfragen müssen separat zurückgezogen werden. <a href="admin-content-trash.php">Inhaltspapierkorb</a>.' : '') . '</p></form>';
        }
    }
    echo '<nav aria-label="Inhaltsseiten">';
    if ((int) $input['seite'] > 1) {
        echo '<a href="' . h($url(['seite' => (string) ((int) $input['seite'] - 1)])) . '">Zurück</a>';
    }
    echo 'Seite ' . (int) $input['seite'] . ' von ' . $result['pages'];
    if ((int) $input['seite'] < $result['pages']) {
        echo '<a href="' . h($url(['seite' => (string) ((int) $input['seite'] + 1)])) . '">Weiter</a>';
    }
    echo '</nav>';
    splitHtmlEnd('', true);
} catch (InvalidArgumentException $error) {
    http_response_code(400);
    exit(h($error->getMessage()));
} catch (Throwable $error) {
    splitHttpError($error);
}
