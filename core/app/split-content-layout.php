<?php
declare(strict_types=1);

/**
 * Layout is a facet of a content version, not a site-wide setting.
 * Only the layouts with defined, portable rendering semantics are selectable.
 * Other historical layout types and extra fields remain in the version JSON.
 */
const SPLIT_CONTENT_LAYOUT_KEY = 'native_page_layout';
const SPLIT_CONTENT_LAYOUT_TYPES = [
    'standard' => 'Standardseite',
    'artikel' => 'Leseseite / Beitrag',
    'uebersicht' => 'Übersicht mit Inhaltsverzeichnis',
    'bibliografie' => 'Bibliografie',
];

function splitContentLayoutRaw(string $metadataJson): ?stdClass
{
    $metadata = json_decode($metadataJson, false, 64, JSON_THROW_ON_ERROR);
    if (!$metadata instanceof stdClass) {
        throw new InvalidArgumentException('Die Inhaltsmetadaten sind nicht verlustfrei bearbeitbar.');
    }
    if (!property_exists($metadata, SPLIT_CONTENT_LAYOUT_KEY)) {
        return null;
    }
    $layout = $metadata->{SPLIT_CONTENT_LAYOUT_KEY};
    if (!$layout instanceof stdClass) {
        throw new InvalidArgumentException('Die gespeicherten Layoutangaben haben ein nicht unterstütztes Format.');
    }
    return $layout;
}

function splitContentLayoutIntroIsValid(mixed $intro): bool
{
    return is_string($intro) && strlen($intro) <= 1000 && mb_check_encoding($intro, 'UTF-8')
        && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $intro) !== 1;
}

function splitContentLayoutValues(?stdClass $layout): array
{
    if ($layout === null) {
        return ['type' => 'standard', 'intro' => '', 'search' => false, 'letters' => false,
            'abbreviations' => false];
    }
    $type = property_exists($layout, 'type') ? $layout->type : 'standard';
    $intro = property_exists($layout, 'intro') ? $layout->intro : '';
    if (!is_string($type) || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/D', $type) !== 1
        || !splitContentLayoutIntroIsValid($intro)) {
        throw new InvalidArgumentException('Die gespeicherten Layoutangaben sind ungültig.');
    }
    $values = ['type' => $type, 'intro' => $intro];
    foreach (['search', 'letters', 'abbreviations'] as $key) {
        if (property_exists($layout, $key) && !is_bool($layout->{$key})) {
            throw new InvalidArgumentException('Eine gespeicherte Layoutoption ist ungültig.');
        }
        // Old incomplete records keep the historical bibliography default on.
        $values[$key] = $layout->{$key} ?? ($type === 'bibliografie');
    }
    return $values;
}

/** Only known, safe presentation fields may leave the public version reader. */
function splitContentLayoutPublic(string $metadataJson): ?array
{
    try {
        $raw = splitContentLayoutRaw($metadataJson);
        if ($raw === null) {
            return null;
        }
        $values = splitContentLayoutValues($raw);
        if (!isset(SPLIT_CONTENT_LAYOUT_TYPES[$values['type']])) {
            $values['type'] = 'standard';
        }
        return $values;
    } catch (InvalidArgumentException | JsonException) {
        // Preserve invalid/imported metadata, but never render it as raw markup.
        error_log('Ungültige Layoutangabe: sichere Standarddarstellung verwendet.');
        return null;
    }
}

/** Update only known input keys. Unknown metadata and legacy fields retain their JSON values. */
function splitContentLayoutMetadata(string $metadataJson, array $input): string
{
    $allowed = ['type', 'intro', 'search', 'letters', 'abbreviations'];
    if (array_diff(array_keys($input), $allowed) !== [] || array_diff($allowed, array_keys($input)) !== []) {
        throw new InvalidArgumentException('Die Layoutauswahl enthält überzählige oder fehlende Angaben.');
    }
    $raw = splitContentLayoutRaw($metadataJson);
    $previous = splitContentLayoutValues($raw);
    $type = $input['type'];
    if ($type === '__legacy' && !isset(SPLIT_CONTENT_LAYOUT_TYPES[$previous['type']])) {
        $type = $previous['type'];
    } elseif (!is_string($type) || !isset(SPLIT_CONTENT_LAYOUT_TYPES[$type])) {
        throw new InvalidArgumentException('Bitte eine unterstützte Seitendarstellung auswählen.');
    }
    if (!splitContentLayoutIntroIsValid($input['intro'])) {
        throw new InvalidArgumentException('Die Layouteinleitung ist ungültig oder zu lang.');
    }
    $next = ['type' => $type, 'intro' => trim($input['intro'])];
    foreach (['search', 'letters', 'abbreviations'] as $key) {
        if (!in_array($input[$key], ['0', '1'], true)) {
            throw new InvalidArgumentException('Bitte jede Layoutoption ausdrücklich auswählen.');
        }
        $next[$key] = $input[$key] === '1';
    }
    // A genuine no-op must not write a revision or normalize old payloads.
    if ($next === $previous) {
        return $metadataJson;
    }
    $metadata = json_decode($metadataJson, false, 64, JSON_THROW_ON_ERROR);
    $layout = $raw === null ? new stdClass() : clone $raw;
    foreach ($next as $key => $value) {
        $layout->{$key} = $value;
    }
    $metadata->{SPLIT_CONTENT_LAYOUT_KEY} = $layout;
    return json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Same content identity, optimistic copy-on-write, ordinary publish/review flow. */
function splitSaveContentLayoutDraft(string $contentId, int $expectedVersion, array $input, string $actor): int
{
    require_once __DIR__ . '/split-child-content.php';
    return splitSaveContentMetadataDraft($contentId,$expectedVersion,$actor,
        static fn(string $metadata):string=>splitChildArticleOwnLayout(splitContentLayoutMetadata($metadata,$input)),'content.layout_change_requested','content.layout_changed');
}

/** Internal code-owned metadata edit; never a callable/action name supplied by an HTTP client. */
function splitSaveContentMetadataDraft(string $contentId,int $expectedVersion,string $actor,callable $change,string $requestedAction,string $completedAction):int
{
    if (preg_match('/\A[a-f0-9]{32}\z/D', $contentId) !== 1
        || $expectedVersion < 1 || $expectedVersion > 2147483646) {
        throw new InvalidArgumentException('Inhaltskennung oder Fassung ist ungültig.');
    }
    $site = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertContentActor($cms, $site, $actor);
    $database = splitContentDatabase();
    $database->beginTransaction();
    try {
        $query = $database->prepare('SELECT v.version_id, v.version_no, v.metadata_json, v.lifecycle FROM content_versions v '
            . 'JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL '
            . 'WHERE v.site_id=:site AND v.content_id=:id ORDER BY v.version_no DESC LIMIT 1');
        $query->execute(['site' => $site, 'id' => $contentId]);
        $latest = $query->fetch();
        $query->closeCursor();
        if (!is_array($latest) || (int) $latest['version_no'] !== $expectedVersion
            || !in_array($latest['lifecycle'], ['draft', 'published'], true)) {
            throw new InvalidArgumentException('Der Inhalt wurde geändert oder kann nicht bearbeitet werden. Bitte neu laden.');
        }
        $metadata = $change($latest['metadata_json']);
        if ($metadata === $latest['metadata_json']) {
            $database->commit();
            return $expectedVersion;
        }
        $version = bin2hex(random_bytes(16));
        $number = $expectedVersion + 1;
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $details = ['version_id' => $version, 'version_no' => $number, 'base_version_id' => $latest['version_id']];
        splitRecordAudit($cms, $site, $actor, $requestedAction, 'content', $contentId, $details, $now);
        $insert = $database->prepare('INSERT INTO content_versions '
            . '(site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,'
            . 'body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) '
            . 'SELECT site_id,:new,content_id,:number,role_key,template_key,title,slug,summary,language,'
            . "body_format,body_json,:metadata,'draft',schema_version,:actor,:created "
            . 'FROM content_versions WHERE site_id=:site AND version_id=:base AND content_id=:id');
        $insert->execute(['new' => $version, 'number' => $number, 'metadata' => $metadata, 'actor' => $actor,
            'created' => $now, 'site' => $site, 'base' => $latest['version_id'], 'id' => $contentId]);
        if ($insert->rowCount() !== 1) {
            throw new RuntimeException('Fassungsanlage fehlgeschlagen.');
        }
        splitCopyContentFieldValues($database, $site, $latest['version_id'], $version);
        splitCopyContentMediaUsagesExactly($database, $site, $contentId, $latest['version_id'], $version);
        $database->commit();
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
    splitRecordAudit($cms, $site, $actor, $completedAction, 'content', $contentId, $details, $now);
    return $number;
}

function splitContentLayoutForm(array $editing, bool $open = false): string
{
    try {
        $raw = splitContentLayoutRaw($editing['metadata_json']);
        $values = splitContentLayoutValues($raw);
    } catch (InvalidArgumentException | JsonException) {
        return '<details><summary>Seitendarstellung</summary><p role="alert">Die gespeicherten Layoutangaben '
            . 'sind nicht sicher bearbeitbar. Die Originaldaten bleiben unverändert.</p></details>';
    }
    $html = '<details id="page-layout"' . ($open ? ' open' : '') . '><summary>Seitendarstellung</summary>'
        . ($open ? '<p role="status">Darstellungsangaben gespeichert bzw. unverändert. Prüfen Sie die Fassung vor der Veröffentlichung.</p>' : '')
        . '<p>Die Darstellung gehört zu dieser Inhaltsfassung. Speichern Sie zuerst Ihre Texteingaben. '
        . 'Layoutänderungen erzeugen einen Entwurf; die veröffentlichte Seite bleibt bis zur Freigabe unverändert. Bei einem Kindartikel schaltet dieses Formular ausdrücklich auf die eigene Darstellung um.</p>'
        . '<form method="post" action="admin.php?bearbeiten=' . rawurlencode($editing['content_id']) . '#page-layout" '
        . 'data-confirm="Bitte zuerst ungespeicherte Texteingaben sichern. Seitendarstellung als Entwurf speichern?">'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="save-page-layout">'
        . '<input type="hidden" name="content_id" value="' . h($editing['content_id']) . '">'
        . '<input type="hidden" name="version_no" value="' . (int) $editing['version_no'] . '">'
        . '<label for="layout-type">Darstellung</label><select id="layout-type" name="layout[type]">';
    if (!isset(SPLIT_CONTENT_LAYOUT_TYPES[$values['type']])) {
        $html .= '<option value="__legacy" selected>Alte Darstellung beibehalten (' . h($values['type']) . ')</option>';
    }
    foreach (SPLIT_CONTENT_LAYOUT_TYPES as $key => $label) {
        $html .= '<option value="' . h($key) . '"' . ($values['type'] === $key ? ' selected' : '')
            . '>' . h($label) . '</option>';
    }
    $html .= '</select><label for="layout-intro">Einleitung (anstelle des Kurztexts)</label>'
        . '<textarea id="layout-intro" name="layout[intro]" maxlength="1000" rows="3">' . h($values['intro']) . '</textarea>'
        . '<p>Leer lässt den Kurztext unverändert erscheinen. Bibliografie-Optionen gelten nur für diese Darstellungsart.</p>';
    foreach (['search' => 'Literatursuche', 'letters' => 'Alphabetisches Register',
        'abbreviations' => 'Vorhandene Abkürzungserklärungen'] as $key => $label) {
        $html .= '<label for="layout-' . $key . '">' . h($label) . '</label><select id="layout-' . $key
            . '" name="layout[' . $key . ']"><option value="1"' . ($values[$key] ? ' selected' : '')
            . '>Anzeigen</option><option value="0"' . (!$values[$key] ? ' selected' : '') . '>Ausblenden</option></select>';
    }
    if ($raw !== null && array_diff(array_keys(get_object_vars($raw)), array_keys($values)) !== []) {
        $html .= '<p>Weitere importierte Layoutfelder bleiben unverändert erhalten.</p>';
    }
    return $html . '<button type="submit">Darstellung als Entwurf speichern</button></form></details>';
}

function splitContentLayoutLead(?string $summary, ?array $layout): string
{
    return trim((string) ($layout['intro'] ?? '')) !== '' ? $layout['intro'] : ($summary ?? '');
}

/** Numbered historical bibliography syntax; preserve all nonempty text, including source notes. */
function splitBibliographyParse(string $body): array
{
    $preamble = [];
    $entries = [];
    $current = null;
    foreach (preg_split('/\R/u', $body) ?: [$body] as $line) {
        if (preg_match('/\A\s*\[([0-9]{1,4})\]\s*\z/D', $line, $match) === 1) {
            if ($current !== null) {
                $entries[] = $current;
            }
            $current = ['number' => $match[1], 'lines' => []];
        } elseif ($current === null) {
            $preamble[] = $line;
        } else {
            $current['lines'][] = $line;
        }
    }
    if ($current !== null) {
        $entries[] = $current;
    }
    return ['preamble' => $preamble, 'entries' => $entries];
}

function splitBibliographyLetter(array $entry): string
{
    $first = '';
    foreach ($entry['lines'] as $line) {
        if (trim($line) !== '' && !str_starts_with(ltrim($line), '//')) {
            $first = trim($line);
            break;
        }
    }
    $first = preg_replace('/\A(?:Hrsg\.:\s*)?(?:[\p{Lu}]\.\s*(?:-[\p{Lu}]\.\s*)?)*/u', '', $first) ?? $first;
    $letter = mb_strtoupper(mb_substr($first, 0, 1, 'UTF-8'), 'UTF-8');
    return preg_match('/\A\p{L}\z/u', $letter) === 1 ? $letter : '#';
}

function splitBibliographyAbbreviationLine(string $line): bool
{
    return preg_match('/\A(?:[\p{Lu}\d]{2,14}(?:-[\p{L}\d.-]{1,24})?\s+(?:ist die Abkürzung für|steht für)\s+|[\p{Lu}\d]{2,14}-[\p{L}\d.-]{1,24}:\s+).+\z/u',
        trim($line)) === 1;
}

function splitBibliographyRenderText(string $text, string $format, array $inlineMedia): string
{
    return splitRenderBody(json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $format, $inlineMedia);
}

function splitBibliographyRenderEntry(array $entry, string $format, array $inlineMedia): string
{
    $html = '<li data-bibliography-entry><strong>[' . h($entry['number']) . ']</strong>';
    $buffer = [];
    $flush = static function () use (&$buffer, &$html, $format, $inlineMedia): void {
        if (trim(implode("\n", $buffer)) !== '') {
            $html .= splitBibliographyRenderText(implode("\n", $buffer), $format, $inlineMedia);
        }
        $buffer = [];
    };
    foreach ($entry['lines'] as $line) {
        if (str_starts_with(ltrim($line), '//')) {
            $flush();
            $html .= '<div class="bibliography-holding"><strong>Nachweis:</strong>'
                . splitBibliographyRenderText(trim(substr(ltrim($line), 2)), $format, $inlineMedia) . '</div>';
        } else {
            $buffer[] = $line;
        }
    }
    $flush();
    return $html . '</li>';
}

function splitBibliographyRender(array $parsed, array $layout, string $format, array $inlineMedia): string
{
    $notes = [];
    $intro = [];
    foreach ($parsed['preamble'] as $line) {
        if (splitBibliographyAbbreviationLine($line)) {
            $notes[] = $line;
        } elseif ($layout['intro'] === '' || trim($line) !== trim($layout['intro'])) {
            $intro[] = $line;
        }
    }
    $html = '<section class="content-bibliography" data-content-bibliography>'
        . splitBibliographyRenderText(implode("\n", $intro), $format, $inlineMedia)
        . '<h2>Literatur und Nachweise</h2><p>' . count($parsed['entries']) . ' Einträge</p>';
    if ($layout['abbreviations'] && $notes !== []) {
        $html .= '<aside aria-label="Abkürzungen"><h3>Abkürzungserklärungen</h3>'
            . splitBibliographyRenderText(implode("\n\n", $notes), $format, $inlineMedia) . '</aside>';
    }
    if ($layout['search']) {
        $html .= '<div data-bibliography-controls hidden><label for="bibliography-search">Bibliografie durchsuchen</label>'
            . '<input type="search" id="bibliography-search" data-bibliography-search>'
            . '<button type="button" data-bibliography-reset>Filter zurücksetzen</button>'
            . '<p role="status" aria-live="polite" data-bibliography-status></p></div>'
            . '<script src="assets/content-layout.js" defer></script>';
    }
    $groups = [];
    foreach ($parsed['entries'] as $entry) {
        $groups[splitBibliographyLetter($entry)][] = $entry;
    }
    ksort($groups, SORT_STRING);
    if ($layout['letters']) {
        $html .= '<nav class="bibliography-index" aria-label="Alphabetisches Register"><ul>';
        foreach (array_keys($groups) as $letter) {
            $id = 'bibliography-letter-' . substr(hash('sha256', $letter), 0, 12);
            $html .= '<li><a href="#' . $id . '">' . h($letter) . '</a></li>';
        }
        $html .= '</ul></nav>';
    }
    foreach ($groups as $letter => $entries) {
        $id = 'bibliography-letter-' . substr(hash('sha256', $letter), 0, 12);
        $html .= '<section id="' . $id . '" data-bibliography-group><h3>' . h($letter) . '</h3><ul class="content-list">';
        foreach ($entries as $entry) {
            $html .= splitBibliographyRenderEntry($entry, $format, $inlineMedia);
        }
        $html .= '</ul></section>';
    }
    return $html . '</section>';
}

/** Layout affects the active published/saved body only; fallback never drops body text. */
function splitRenderContentLayoutBody(string $bodyJson, string $format, ?array $layout, array $inlineMedia = []): string
{
    if ($layout === null) {
        return splitRenderBody($bodyJson, $format, $inlineMedia);
    }
    $body = splitPlainBody($bodyJson, 200000);
    if ($layout['type'] === 'bibliografie') {
        $parsed = splitBibliographyParse($body);
        if ($parsed['entries'] !== []) {
            return splitBibliographyRender($parsed, $layout, $format, $inlineMedia);
        }
    }
    $prefix = '';
    if ($layout['type'] === 'uebersicht' && $format === 'structured') {
        require_once __DIR__ . '/format.php';
        $headings = array_filter(documentBlocks($body, false), static fn(array $block): bool => $block['kind'] === 'heading');
        if ($headings !== []) {
            $prefix = '<nav class="contents-nav" aria-label="Inhaltsverzeichnis"><strong>Auf dieser Seite</strong><ol>';
            foreach ($headings as $heading) {
                $prefix .= '<li><a href="#' . h($heading['anchor']) . '">' . h($heading['text']) . '</a></li>';
            }
            $prefix .= '</ol></nav>';
        }
    }
    return $prefix . splitRenderBody($bodyJson, $format, $inlineMedia);
}
