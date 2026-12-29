<?php
declare(strict_types=1);

require_once __DIR__ . '/chronology.php';

/** Compare the historical event date, not the creation, publication or review date. */
function splitAtlasEventDateCompare(array $a, array $b, bool $descending = false): int
{
    return \HybridCms\Chronology\compareEventDates($a['event_date'] ?? '', $b['event_date'] ?? '', $descending ? -1 : 1)
        ?: strcasecmp($a['title'], $b['title']) ?: strcmp($a['content_id'], $b['content_id']);
}

function splitAtlasYearParameter(mixed $value): bool
{
    return is_string($value) && ($value === '' || preg_match('/\A(?:[1-9][0-9]{0,3}|-[1-9][0-9]{0,5})\z/D', $value) === 1);
}

function splitAtlasPageParameter(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[1-9][0-9]{0,4}\z/D', $value) === 1
        && (int) $value <= 20001;
}

/** Preserve a validated filter set; change just the requested result page. */
function splitAtlasOverviewHref(string $view, ?string $language, string $query, string $sort,
    string $topic, string $year, int $page, string $type = ''): string
{
    $params = ['ansicht' => $view, 'sort' => $sort, 'page' => $page];
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        $params['sprache'] = $language ?? '';
    }
    foreach (['q' => $query, 'thema' => $topic, 'jahr' => $year, 'typ' => $type] as $key => $value) {
        if ($value !== '') {
            $params[$key] = $value;
        }
    }
    return 'index.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function splitAtlasChronologyParametersValid(): bool
{
    $from = $_GET['von'] ?? '';
    $to = $_GET['bis'] ?? '';
    $kind = $_GET['art'] ?? '';
    $hide = $_GET['bestaetigt'] ?? '';
    $early = $_GET['vorgeschichte'] ?? '';
    return splitAtlasYearParameter($from) && splitAtlasYearParameter($to)
        && ($from === '' || $to === '' || (int) $from <= (int) $to)
        && is_string($kind) && ($kind === '' || isset(\HybridCms\Chronology\KINDS[$kind]))
        && is_string($hide) && in_array($hide, ['', '1'], true)
        && is_string($early) && in_array($early, ['', '1'], true);
}

/** The beginning of documented history is configured per site, not in the theme. */
function splitChronologyDefaultFrom(): ?int
{
    return splitSiteConfig()['chronology_default_from'] ?? null;
}

function splitChronologyScope(array $events, bool $includeEarly): array
{
    $cutoff = splitChronologyDefaultFrom();
    if ($cutoff === null || $includeEarly) { return $events; }
    return array_values(array_filter($events, static function (array $item) use ($cutoff): bool {
        $years = \HybridCms\Chronology\eventDateYears($item['event_date']);
        return $years === null || $years[0] >= $cutoff;
    }));
}

function splitAtlasYearLabel(int $year): string
{
    return $year < 0 ? abs($year) . ' v. Chr.' : (string)$year;
}

/** Separate GET form resets only the date range when changing chronological scope. */
function splitRenderChronologyScope(?string $language, array $filters, bool $early): void
{
    $cutoff = splitChronologyDefaultFrom();
    if ($cutoff === null) { return; }
    echo '<form method="get" action="index.php" class="atlas-chronicle-scope" data-chronicle-scope>'
        . '<input type="hidden" name="ansicht" value="chronik">';
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    foreach (['q','sort','thema','art','bestaetigt'] as $name) {
        if (($filters[$name] ?? '') !== '') {
            echo '<input type="hidden" name="' . h($name) . '" value="' . h($filters[$name]) . '">';
        }
    }
    echo '<label class="atlas-chronicle-checkbox"><input type="checkbox" name="vorgeschichte" value="1"'
        . ($early ? ' checked' : '') . '> Vorgeschichte und frühe Besiedlungsspuren einbeziehen</label> '
        . '<button type="submit">Übernehmen</button><small> '
        . h($early ? 'Erweiterte Zeitreise ab den frühesten belegten Spuren.' : 'Standard: ab der ersten schriftlichen Nennung (' . $cutoff . ').')
        . ' Beim Umschalten wird der Datumsbereich zurückgesetzt.</small></form>';
}

function splitAtlasChronologyHref(?string $language, array $filters, int $page): string
{
    $params = ['ansicht' => 'chronik', 'page' => $page];
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        $params['sprache'] = $language ?? '';
    }
    foreach ($filters as $key => $value) {
        if ($value !== '') {
            $params[$key] = $value;
        }
    }
    return 'index.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function splitAtlasChronologyDate(string $date): string
{
    if ($date === '') {
        return 'Ohne Datierung';
    }
    if (preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $date, $parts)
        && \HybridCms\Chronology\validEventDate($date)) {
        $months = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August',
            'September', 'Oktober', 'November', 'Dezember'];
        return (int) $parts[3] . '. ' . $months[(int) $parts[2]] . ' ' . (int) $parts[1];
    }
    return $date;
}

function splitAtlasChronologyDetails(array $item): array
{
    $details = $item['chronology_details'];
    foreach ($item['public_fields'] as $field) {
        $key = match ($field['field_key']) {
            'chronology_kind' => 'kind', 'chronology_verification' => 'verification',
            'chronology_place' => 'place', 'chronology_source' => 'source', default => null,
        };
        if ($key === null || !is_string($field['value'])) {
            continue;
        }
        $value = trim($field['value']);
        if (($key === 'kind' && !isset(\HybridCms\Chronology\KINDS[$value]))
            || ($key === 'verification' && !isset(\HybridCms\Chronology\VERIFICATION_STATUSES[$value]))) {
            continue;
        }
        $details[$key] = $value;
    }
    return $details;
}

function splitRenderAtlasChronology(array $pages, ?string $language): void
{
    $events = array_values(array_filter($pages, static fn(array $item): bool => $item['role_key'] === 'chronology'));
    foreach ($events as &$event) {
        $event['chronology_details'] = splitAtlasChronologyDetails($event);
    }
    unset($event);
    $legendOnly = ($_GET['art'] ?? '') === 'legend';
    $loreCount = count(array_filter($events, static fn(array $item): bool => ($item['chronology_details']['kind'] ?? '') === 'legend'));
    $events = array_values(array_filter($events, static fn(array $item): bool => (($item['chronology_details']['kind'] ?? '') === 'legend') === $legendOnly));
    $early = ($_GET['vorgeschichte'] ?? '') === '1';
    $events = splitChronologyScope($events, $early);
    $verifiedCount = count(array_filter($events, static fn(array $item): bool =>
        ($item['chronology_details']['verification'] ?? '') === 'verified'));
    $dated = array_values(array_filter($events, static fn(array $item): bool =>
        \HybridCms\Chronology\eventDateYears($item['event_date']) !== null));
    usort($dated, static fn(array $a, array $b): int => splitAtlasEventDateCompare($a, $b));
    $bounds = \HybridCms\Chronology\eventYearBounds(array_map(static fn(array $item): array =>
        ['meta' => ['event_date' => $item['event_date']]], $dated));
    $filters = [
        'q' => trim($_GET['q'] ?? ''), 'sort' => $_GET['sort'] ?? 'chronology_desc',
        'thema' => $_GET['thema'] ?? '', 'jahr' => $_GET['jahr'] ?? '',
        'von' => $_GET['von'] ?? '', 'bis' => $_GET['bis'] ?? '',
        'art' => $_GET['art'] ?? '', 'bestaetigt' => $_GET['bestaetigt'] ?? '',
        'vorgeschichte' => $early ? '1' : '',
    ];
    $from = $filters['von'] === '' ? ($bounds['min'] ?? null) : (int) $filters['von'];
    if (!$early && splitChronologyDefaultFrom() !== null && $from !== null) {
        $from = max($from, splitChronologyDefaultFrom());
    }
    $to = $filters['bis'] === '' ? ($bounds['max'] ?? null) : (int) $filters['bis'];
    $restricted = $bounds === null ? ($filters['von'] !== '' || $filters['bis'] !== '')
        : (($from !== null && $from > $bounds['min']) || ($to !== null && $to < $bounds['max']));
    $items = array_values(array_filter($events, static function (array $item) use ($filters, $from, $to, $restricted): bool {
        $details = $item['chronology_details'];
        $years = \HybridCms\Chronology\eventDateYears($item['event_date']);
        if (($filters['thema'] !== '' && !in_array($filters['thema'], $item['topic_ids'], true))
            || ($filters['art'] !== '' && ($details['kind'] ?? '') !== $filters['art'])
            || ($filters['bestaetigt'] === '1' && ($details['verification'] ?? '') !== 'verified')
            || ($filters['jahr'] !== '' && !\HybridCms\Chronology\eventDateIncludesYear($item['event_date'], (int) $filters['jahr']))
            || ($restricted && ($years === null || ($from !== null && $years[1] !== null && $years[1] < $from)
                || ($to !== null && $years[0] > $to)))) {
            return false;
        }
        $text = $item['title'] . ' ' . ($item['summary'] ?? '') . ' '
            . ($details['place'] ?? '') . ' ' . ($details['source'] ?? '');
        return $filters['q'] === '' || mb_stripos($text, $filters['q'], 0, 'UTF-8') !== false;
    }));
    if ($filters['sort'] === 'title') {
        usort($items, static fn(array $a, array $b): int =>
            strcmp(mb_strtolower($a['title'], 'UTF-8'), mb_strtolower($b['title'], 'UTF-8'))
            ?: strcmp($a['content_id'], $b['content_id']));
    } elseif (in_array($filters['sort'], ['chronology', 'chronology_desc'], true)) {
        usort($items, static fn(array $a, array $b): int =>
            splitAtlasEventDateCompare($a, $b, $filters['sort'] === 'chronology_desc'));
    } elseif ($filters['sort'] === 'oldest') {
        $items = array_reverse($items);
    }

    $scopeQuery = $early ? '&amp;vorgeschichte=1' : '';
    $languageQuery = $language === null ? (array_key_exists('sprache', $_GET) ? '&amp;sprache=' : '') : '&amp;sprache=' . rawurlencode($language);
    echo '<section class="atlas-chronicle"><header class="atlas-chronicle-hero"><div class="atlas-chronicle-copy">'
        . '<p class="atlas-eyebrow">Zeitreise durch die Geschichte</p><h1>Chronologie und Quellen</h1>'
        . '<p class="atlas-chronicle-intro">' . ($legendOnly ? 'Sagenüberlieferung: Dokumentation von Erzählungen, keine historischen Ereignisse.' : 'Historische Ereignisse und Orte im vorhandenen Quellenstand. Nicht geprüfte Angaben sind ausdrücklich gekennzeichnet.') . '</p></div></header>'
        . '<div class="atlas-chronicle-overview"><nav class="atlas-lane-switch" aria-label="Chronologie und Überlieferung"><a href="index.php?ansicht=chronik' . $languageQuery . $scopeQuery . '"'
        . (!$legendOnly && $filters['bestaetigt'] !== '1' ? ' aria-current="page"' : '') . '>Historische Chronik</a>'
        . '<a href="index.php?ansicht=chronik&amp;bestaetigt=1' . $languageQuery . $scopeQuery . '"'
        . (!$legendOnly && $filters['bestaetigt'] === '1' ? ' aria-current="page"' : '') . '>Quellengeprüft</a>'
        . (($loreCount > 0 || splitAtlasLoreNavigationAvailable($pages)) ? '<a href="index.php?ansicht=sagen' . $languageQuery . '">Sagen und Märchen (' . $loreCount . ' Chroniküberlieferungen)</a>' : '') . '</nav>'
        . '<p class="atlas-chronicle-stats"><strong>' . count($events) . ' Einträge</strong><span>'
        . count($dated) . ' mit Datierung</span><span>' . (count($events) - count($dated)) . ' ohne Datierung</span><span>'
        . $verifiedCount . ' quellengeprüft</span><span>' . (count($events) - $verifiedCount) . ' Prüfung offen oder unbestätigt</span></p></div>';
    splitRenderChronologyScope($language, $filters, $early);
    echo '<form method="get" action="index.php" class="atlas-chronicle-form"><input type="hidden" name="ansicht" value="chronik">';
    if ($early) { echo '<input type="hidden" name="vorgeschichte" value="1">'; }
    if ($language !== null || array_key_exists('sprache', $_GET)) {
        echo '<input type="hidden" name="sprache" value="' . h($language ?? '') . '">';
    }
    if ($bounds !== null) {
        $last = count($dated) - 1;
        $indices = array_unique([0, (int) floor($last / 3), (int) floor($last * 2 / 3), $last]);
        echo '<div class="atlas-chronicle-milestones" aria-label="Ausgewählte historische Zeitpunkte">';
        foreach ($indices as $index) {
            $event = $dated[$index];
            echo '<a href="index.php?seite=' . rawurlencode($event['slug']) . '"><strong>'
                . h(splitAtlasChronologyDate($event['event_date'])) . '</strong><span>' . h($event['title']) . '</span></a>';
        }
        echo '</div><svg class="atlas-chronicle-axis" viewBox="0 0 1000 45" role="img" aria-label="Zeitachse der ausgewählten Ereignisse">'
            . '<line x1="20" y1="8" x2="980" y2="8"/>';
        $span = $bounds['max'] - $bounds['min'];
        $stepBase = $span > 0 ? 10 ** floor(log10($span / 5)) : 1;
        $step = max(1, (int) (ceil($span / (5 * $stepBase)) * $stepBase));
        $ticks = [$bounds['min']];
        for ($year = (int) (ceil(($bounds['min'] + 1) / $step) * $step); $year < $bounds['max']; $year += $step) {
            if ($year !== 0 && $year - $bounds['min'] >= $span * .06 && $bounds['max'] - $year >= $span * .06) {
                $ticks[] = $year;
            }
        }
        if ($bounds['max'] !== $bounds['min']) {
            $ticks[] = $bounds['max'];
        }
        foreach ($ticks as $index => $year) {
            $x = $span === 0 ? 500 : 20 + 960 * ($year - $bounds['min']) / $span;
            $position = number_format($x, 2, '.', '');
            echo '<line x1="' . $position . '" y1="2" x2="' . $position . '" y2="14"/><text x="' . $position
                . '" y="35" text-anchor="' . ($index === 0 ? 'start' : ($index === count($ticks) - 1 ? 'end' : 'middle'))
                . '">' . h(splitAtlasYearLabel($year)) . '</text>';
        }
        foreach ($indices as $index) {
            $year = \HybridCms\Chronology\eventDateYears($dated[$index]['event_date'])[0];
            $x = $span === 0 ? 500 : 20 + 960 * ($year - $bounds['min']) / $span;
            echo '<circle cx="' . number_format($x, 2, '.', '') . '" cy="8" r="5"><title>'
                . h(splitAtlasChronologyDate($dated[$index]['event_date']) . ': ' . $dated[$index]['title'])
                . '</title></circle>';
        }
        echo '</svg><p class="atlas-chronicle-axis-mobile"><span>' . h(splitAtlasYearLabel($bounds['min'])) . '</span><span>'
            . h(splitAtlasYearLabel($bounds['max'])) . '</span></p><div class="atlas-chronicle-range" data-chronicle-range><div class="atlas-chronicle-sliders" hidden>'
            . '<label class="atlas-sr-only" for="chronicle-range-from">Zeitraum ab Jahr</label>'
            . '<input id="chronicle-range-from" type="range" min="' . $bounds['min'] . '" max="' . $bounds['max']
            . '" value="' . max($bounds['min'], min($bounds['max'], $from)) . '">'
            . '<label class="atlas-sr-only" for="chronicle-range-to">Zeitraum bis Jahr</label>'
            . '<input id="chronicle-range-to" type="range" min="' . $bounds['min'] . '" max="' . $bounds['max']
            . '" value="' . max($bounds['min'], min($bounds['max'], $to)) . '"></div>'
            . '<div class="atlas-chronicle-range-inputs">'
            . '<label>Von <input type="number" name="von" min="' . ($bounds['min'] < 0 ? '-999999' : '1') . '" max="9999" value="' . h((string) $from) . '"></label>'
            . '<label>Bis <input type="number" name="bis" min="' . ($bounds['min'] < 0 ? '-999999' : '1') . '" max="9999" value="' . h((string) $to) . '"></label>'
            . '<span data-chronicle-period>Ausgewählter Zeitraum: ' . h(splitAtlasYearLabel($from)) . ' - ' . h(splitAtlasYearLabel($to)) . '</span></div>'
            . '<small>Ungefähre Zeiträume werden nach ihrem Beginn einsortiert; undatierte Einträge stehen am Ende. Negative Jahreszahlen bedeuten vor Christus; es gibt kein Jahr null.</small></div>';
    }
    echo '<div class="atlas-chronicle-filters"><label><span>Chronologie durchsuchen</span>'
        . '<input type="search" name="q" maxlength="128" placeholder="Chronologie durchsuchen" value="' . h($filters['q']) . '"></label>'
        . '<label><span>Art</span><select name="art"><option value="">Alle Arten</option>';
    foreach (\HybridCms\Chronology\KINDS as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($filters['art'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><label><span>Themenbereich</span><select name="thema"><option value="">Alle Themen</option>';
    foreach ($pages as $item) {
        if ($item['role_key'] === 'topic') {
            echo '<option value="' . h($item['content_id']) . '"' . ($filters['thema'] === $item['content_id'] ? ' selected' : '')
                . '>' . h($item['title']) . '</option>';
        }
    }
    echo '</select></label><label><span>Sortieren nach</span><select name="sort">';
    foreach (['chronology_desc' => 'Ereignisdatum: neueste zuerst', 'chronology' => 'Ereignisdatum: älteste zuerst',
        'recent' => 'Veröffentlichung: neueste zuerst', 'oldest' => 'Veröffentlichung: älteste zuerst', 'title' => 'Titel A–Z'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($filters['sort'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><label class="atlas-chronicle-checkbox" title="Nur quellengeprüfte Einträge anzeigen"><input type="checkbox" name="bestaetigt" value="1"'
        . ($filters['bestaetigt'] === '1' ? ' checked' : '') . '> Unbestätigte ausblenden</label>';
    if ($filters['jahr'] !== '') {
        echo '<input type="hidden" name="jahr" value="' . h($filters['jahr']) . '">';
    }
    echo '<button type="submit">Filtern</button><a href="'
        . h(splitAtlasChronologyHref($language, [], 1)) . '">Zurücksetzen</a></div></form>'
        . '<script src="assets/atlas-chronology.js" defer></script>';
    echo '<p class="atlas-chronicle-result-count">' . count($items) . (count($items) === 1 ? ' Eintrag' : ' Einträge')
        . ' in der Auswahl</p>';
    if ($items === []) {
        echo '<p>Keine passenden veröffentlichten Chronikeinträge gefunden.</p></section>';
        return;
    }
    $requestedPage = (int) ($_GET['page'] ?? '1');
    $lastPage = (int) ceil(count($items) / 24);
    if ($requestedPage > $lastPage) {
        echo '<p>Diese Ergebnisseite ist nicht verfügbar. <a href="'
            . h(splitAtlasChronologyHref($language, $filters, 1)) . '">Zur ersten Seite</a></p></section>';
        return;
    }
    echo '<ol class="atlas-chronicle-results">';
    foreach (array_slice($items, ($requestedPage - 1) * 24, 24) as $item) {
        $details = $item['chronology_details'];
        $status = $details['verification'] ?? '';
        $date = $item['event_date'];
        $precision = $date === '' ? 'Ohne Datierung'
            : (\HybridCms\Chronology\eventDateYears($date) === null ? 'Nicht auswertbare Datierung'
            : (\HybridCms\Chronology\isApproximateDate($date) || str_contains($date, '/')
                ? 'Ungefähre Datierung / Zeitraum'
                : (strlen($date) === 10 ? 'Exaktes Datum' : 'Jahres- oder Monatsangabe')));
        echo '<li><div class="atlas-chronicle-date">' . h(splitAtlasChronologyDate($date)) . '</div><article lang="'
            . h($item['language']) . '" dir="auto"><div class="atlas-chronicle-card"><p class="atlas-chronicle-meta">';
        if (isset(\HybridCms\Chronology\VERIFICATION_STATUSES[$status])) {
            echo '<span class="atlas-chronicle-status">' . h(\HybridCms\Chronology\VERIFICATION_STATUSES[$status]) . '</span> ';
        }
        echo '<span>' . h($precision) . '</span></p><h2><a href="index.php?seite='
            . rawurlencode($item['slug']) . $languageQuery . '">' . h($item['title']) . '</a></h2>';
        if (($details['place'] ?? '') !== '') {
            echo '<p class="atlas-chronicle-place">' . h($details['place']) . '</p>';
        }
        if (is_string($item['summary']) && $item['summary'] !== '') {
            echo '<p>' . h($item['summary']) . '</p>';
        }
        if (($details['source'] ?? '') !== '') {
            echo '<p class="atlas-chronicle-source"><strong>Quelle:</strong> ' . h($details['source']) . '</p>';
        } elseif ($item['public_evidence'] !== []) {
            $source = $item['public_evidence'][0];
            echo '<p class="atlas-chronicle-source"><strong>Quelle:</strong> <a href="index.php?seite='
                . rawurlencode($source['source_slug']) . '">' . h($source['source_title']) . '</a></p>';
        }
        echo '</div></article></li>';
    }
    echo '</ol>';
    if ($lastPage > 1) {
        echo '<nav class="atlas-pagination" aria-label="Ergebnisseiten">';
        if ($requestedPage > 1) {
            echo '<a href="' . h(splitAtlasChronologyHref($language, $filters, $requestedPage - 1)) . '">← Zurück</a>';
        }
        echo '<span>Seite ' . $requestedPage . ' von ' . $lastPage . '</span>';
        if ($requestedPage < $lastPage) {
            echo '<a href="' . h(splitAtlasChronologyHref($language, $filters, $requestedPage + 1)) . '">Weiter →</a>';
        }
        echo '</nav>';
    }
    echo '</section>';
}
