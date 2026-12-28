<?php
declare(strict_types=1);

/** Read-only, site-scoped selection. Unavailable submitted IDs remain visible, never silently dropped. */
function splitMediaPickerPage(PDO $db, string $siteId, string $search = '', int $page = 1, array $selected = [], string $cover = ''): array
{
    if (strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8') || $page < 1 || $page > 9999
        || !array_is_list($selected) || count($selected) > 500) {
        throw new InvalidArgumentException('Ungültige Mediensuche oder zu viele ausgewählte Medien.');
    }
    $selection = [];
    foreach ($selected as $id) {
        if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/D', $id) !== 1 || isset($selection[$id])) {
            throw new InvalidArgumentException('Ungültige oder doppelte Medienkennung.');
        }
        $selection[$id] = true;
    }
    $ids = array_keys($selection);
    if (preg_match('/\A[a-f0-9]{32}\z/D', $cover) === 1 && !isset($selection[$cover])) {
        $ids[] = $cover;
    }
    $base = " FROM media_assets a WHERE a.site_id = ? AND a.status = 'active' AND a.deleted = 0"
        . ' AND EXISTS (SELECT 1 FROM media_files f WHERE f.site_id = a.site_id AND f.media_id = a.media_id)';
    $columns = 'SELECT a.media_id, a.title, a.alt_text, a.mime_type, a.rights_status, '
        . '(SELECT COUNT(*) FROM media_files f WHERE f.site_id = a.site_id AND f.media_id = a.media_id) AS file_count, '
        . 'EXISTS (SELECT 1 FROM media_files f WHERE f.site_id = a.site_id AND f.media_id = a.media_id '
        . "AND f.variant_key = 'original' AND f.mime_type IN ('image/jpeg','image/png','image/gif','image/webp') "
        . 'AND f.byte_size BETWEEN 1 AND ' . SPLIT_PUBLIC_MEDIA_LIMIT . ') AS can_cover';
    $filter = '';
    $params = [$siteId];
    if (trim($search) !== '') {
        $term = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($search)) . '%';
        $filter = " AND (a.title LIKE ? ESCAPE '!' OR a.alt_text LIKE ? ESCAPE '!' OR a.media_id LIKE ? ESCAPE '!')";
        array_push($params, $term, $term, $term);
    }
    $count = $db->prepare('SELECT COUNT(*)' . $base . $filter);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $limit = 50;
    $pages = max(1, (int) ceil($total / $limit));
    $page = min($page, $pages);
    $query = $db->prepare($columns . $base . $filter . ' ORDER BY a.title COLLATE NOCASE, a.media_id LIMIT ? OFFSET ?');
    foreach ($params as $i => $value) {
        $query->bindValue($i + 1, $value, PDO::PARAM_STR);
    }
    $query->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
    $query->bindValue(count($params) + 2, ($page - 1) * $limit, PDO::PARAM_INT);
    $query->execute();
    $pageRows = $query->fetchAll(PDO::FETCH_ASSOC);
    $rows = [];
    if ($ids !== []) {
        $known = $db->prepare($columns . $base . ' AND a.media_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $known->execute([$siteId, ...$ids]);
        $found = array_column($known->fetchAll(PDO::FETCH_ASSOC), null, 'media_id');
        foreach ($ids as $id) {
            $rows[$id] = $found[$id] ?? [
                'media_id' => $id, 'title' => 'Nicht mehr verfügbares Medium (' . $id . ')',
                'mime_type' => '', 'rights_status' => '', 'file_count' => 0, 'can_cover' => 0,
            ];
        }
    }
    foreach ($pageRows as $row) {
        $rows[$row['media_id']] = $row;
    }
    return ['rows' => array_values($rows), 'total' => $total, 'pages' => $pages, 'page' => $page,
        'selected' => array_keys($selection), 'search' => $search, 'page_count' => count($pageRows)];
}

function splitMediaPickerInput(?array $input): array
{
    $search = $input['media_search'] ?? '';
    $page = $input['media_browse'] ?? $input['media_page'] ?? '1';
    if (!is_string($search) || !is_string($page) || preg_match('/\A[1-9][0-9]{0,3}\z/D', $page) !== 1
        || strlen($search) > 128 || !mb_check_encoding($search, 'UTF-8')) {
        throw new InvalidArgumentException('Ungültige Mediensuche.');
    }
    return [$search, (int) $page];
}

function splitMediaPickerHtml(array $result, string $prefix, string $cover = '', ?int $existingCovers = null): string
{
    $html = '<div id="' . h($prefix) . '-media-search-panel" class="cms-media-page">'
        . '<label for="' . h($prefix) . '-media-search">Gesamte Medienbibliothek durchsuchen</label>'
        . '<input type="search" id="' . h($prefix) . '-media-search" name="media_search" data-editor-ui-only="true" maxlength="128" value="'
        . h($result['search']) . '"><input type="hidden" name="media_page" value="' . $result['page'] . '">'
        . '<button type="submit" name="media_browse" value="1" formnovalidate>Suchen</button>'
        . '<p role="status">' . $result['total'] . ' Treffer · Seite ' . $result['page'] . ' von ' . $result['pages']
        . ' · ' . count($result['selected']) . ' ausgewählt. Die Auswahl bleibt beim Blättern erhalten. '
        . 'Suche und Blättern speichern keine Fassung.</p>';
    if ($result['page'] > 1) {
        $html .= '<button type="submit" name="media_browse" value="' . ($result['page'] - 1) . '" formnovalidate>Zurück</button> ';
    }
    if ($result['page'] < $result['pages']) {
        $html .= '<button type="submit" name="media_browse" value="' . ($result['page'] + 1) . '" formnovalidate>Weiter</button>';
    }
    $html .= '<label for="' . h($prefix) . '-media">Medien (Mehrfachauswahl)</label>'
        . '<select id="' . h($prefix) . '-media" name="media_ids[]" multiple size="8">';
    foreach ($result['rows'] as $media) {
        $id = $media['media_id'];
        $thumb = (int) $media['can_cover'] === 1
            ? 'admin-media.php?' . http_build_query(['asset' => $id, 'file' => 'cover', 'thumbnail' => '1']) : '';
        $html .= '<option value="' . h($id) . '"' . (in_array($id, $result['selected'], true) ? ' selected' : '')
            . ($thumb === '' ? '' : ' data-thumb="' . h($thumb) . '"') . '>'
            . h($media['title'] ?: $id) . ' · ' . h($media['mime_type'])
            . ' · ' . h($media['rights_status']) . ' · ' . (int) $media['file_count'] . ' Dateien</option>';
    }
    $html .= '</select>';
    if ($prefix === 'edit') {
        $html .= '<button type="button" data-media-picker-open hidden>Bildauswahl dieser Seite öffnen</button>'
            . '<dialog class="cms-media-picker" data-media-picker aria-labelledby="media-picker-title">'
            . '<h3 id="media-picker-title">Medien auswählen</h3><p>Diese Seite filtern und Auswahl übernehmen. '
            . 'Weitere Treffer finden Sie über die Suche in der gesamten Bibliothek außerhalb dieses Fensters.</p>'
            . '<label for="media-picker-search">Diese Seite filtern</label><input type="search" id="media-picker-search" data-media-picker-search>'
            . '<p role="status" data-media-picker-count></p><div class="cms-media-picker-list" data-media-picker-list></div>'
            . '<div class="cms-media-picker-actions"><button type="button" data-media-picker-apply>Auswahl übernehmen</button>'
            . '<button type="button" data-media-picker-cancel>Abbrechen</button></div></dialog>';
    }
    $html .= '<label for="' . h($prefix) . '-cover">Titelbild für Social Media</label><select id="' . h($prefix)
        . '-cover" name="cover_media_id">';
    if ($existingCovers !== null) {
        $html .= '<option value="__keep"' . ($cover === '__keep' ? ' selected' : '')
            . '>Bestehende Zuordnung beibehalten (' . $existingCovers . ')</option>';
    }
    $html .= '<option value=""' . ($cover === '' ? ' selected' : '') . '>Kein Titelbild</option>';
    foreach ($result['rows'] as $media) {
        $id = $media['media_id'];
        if ((int) $media['can_cover'] === 1 || $cover === $id) {
            $html .= '<option value="' . h($id) . '"' . ($cover === $id ? ' selected' : '') . '>'
                . h($media['title'] ?: $id) . '</option>';
        }
    }
    return $html . '</select><p>Das Titelbild muss oben als Medium ausgewählt sein. '
        . 'Erst Speichern bindet die Auswahl an die Fassung; die öffentliche Ausgabe erfordert weiterhin die Rechtefreigabe.</p></div>';
}
function splitMediaPickerRender(PDO $db, string $siteId, ?array $input, array $selected, string $prefix, string $cover, ?int $existingCovers = null): string
{
    $notice = '';
    try {
        [$search, $page] = splitMediaPickerInput($input);
    } catch (InvalidArgumentException $error) {
        $search = '';
        $page = 1;
        $notice = '<p role="alert">' . h($error->getMessage()) . '</p>';
    }
    // Preserve valid IDs, even if a failed submission contained invalid or duplicate values.
    $safe = array_values(array_unique(array_filter($selected, static fn($id): bool =>
        is_string($id) && preg_match('/\A[a-f0-9]{32}\z/D', $id) === 1)));
    if (count($safe) !== count($selected)) {
        $notice .= '<p role="alert">Ungültige oder doppelte Einträge wurden nicht als Medienauswahl übernommen.</p>';
    }
    if (count($safe) > 100) {
        $notice .= '<p role="alert">Maximal 100 Medien können gespeichert werden. Bitte reduzieren Sie Ihre Auswahl.</p>';
    }
    return $notice . splitMediaPickerHtml(splitMediaPickerPage($db, $siteId, $search, $page, $safe, $cover),
        $prefix, $cover, $existingCovers);
}