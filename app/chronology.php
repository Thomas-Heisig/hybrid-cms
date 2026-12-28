<?php
declare(strict_types=1);

namespace HybridCms\Chronology;

require_once __DIR__ . '/subject.php';

const PREFIX = ':::cms11-chronology-v1';
const KINDS = [
    'event' => 'Ereignis',
    'place' => 'Ort',
    'club_life' => 'Vereinsleben',
    'legend' => 'Sage / mündliche Überlieferung',
    'archive_copy' => 'Archivierte Abschrift',
    'editorial' => 'Redaktionelle Einordnung',
];
const VERIFICATION_STATUSES = [
    'verified' => 'Quellengeprüft',
    'unverified' => 'Nicht bestätigt',
    'unreviewed' => 'Noch nicht bewertet',
];
const FIELDS = [
    'kind' => 20, 'subject' => 24, 'event_date' => 32, 'recorded_date' => 10, 'verified_date' => 10,
    'verification' => 12, 'place' => 180, 'source' => 1000, 'source_url' => 2048, 'transmission' => 1500,
    'editorial' => 1500, 'article_slug' => 100,
    'map_latitude' => 16, 'map_longitude' => 16, 'map_provenance' => 1000,
    'map_source_url' => 2048, 'map_license' => 400, 'map_verification' => 12, 'map_verified_date' => 10,
];
const LABELS = [
    'kind' => 'Art des Chronologieeintrags',
    'subject' => 'Inhaltliche Art',
    'event_date' => 'Ereignisdatum',
    'recorded_date' => 'Veröffentlicht oder erfasst am',
    'verified_date' => 'Redaktionell geprüft am',
    'verification' => 'Prüfstatus',
    'place' => 'Ortsangabe',
    'source' => 'Quellenangabe',
    'source_url' => 'Quellenlink',
    'transmission' => 'Überlieferung oder Abschrift',
    'editorial' => 'Redaktionelle Einordnung',
    'article_slug' => 'Adresse des verknüpften Beitrags',
    'map_latitude' => 'Karten-Breitengrad', 'map_longitude' => 'Karten-Längengrad',
    'map_provenance' => 'Kartenpunkt: Herkunft und Aussage', 'map_source_url' => 'Karten-Quellenlink',
    'map_license' => 'Karten-Datenlizenz und Quellenvermerk',
    'map_verification' => 'Karten-Prüfstatus', 'map_verified_date' => 'Kartenpunkt geprüft am',
];
const SORT_KEYS = [
    'event_desc' => ['event_date', -1], 'event_asc' => ['event_date', 1],
    'recorded_desc' => ['recorded_date', -1], 'recorded_asc' => ['recorded_date', 1],
    'verified_desc' => ['verified_date', -1], 'verified_asc' => ['verified_date', 1],
];

function hasBlock(string $body): bool
{
    return $body === PREFIX || str_starts_with($body, PREFIX . "\n") ||
        str_starts_with($body, PREFIX . "\r");
}

function defaultFields(): array
{
    return array_merge(array_fill_keys(array_keys(FIELDS), ''), ['verification' => 'unreviewed']);
}

function validDate(string $value, bool $mustHaveDay = false): bool
{
    if ($value === '') { return true; }
    if (!preg_match('/\A([0-9]{4})(?:-([0-9]{2})(?:-([0-9]{2}))?)?\z/D', $value, $parts)) { return false; }
    return (!$mustHaveDay || isset($parts[3])) &&
        checkdate((int)($parts[2] ?? 1), (int)($parts[3] ?? 1), (int)$parts[1]);
}

function validEventDate(string $value): bool
{
    if (validDate($value)) { return true; }
    if (preg_match('/\A(?:um|ab|nach) ([0-9]{1,4})\z/D', $value, $parts)) {
        $year = (int)$parts[1];
        return $year >= 1 && ($parts[0] !== 'nach 9999');
    }
    if (preg_match('/\A(?:Frühjahr|Sommer|Herbst) ([0-9]{4})\z/ui', $value, $parts)) {
        return validDate($parts[1]);
    }
    if (preg_match('/\A([0-9]{3})0er-Jahre\z/D', $value, $parts)) {
        return validDate($parts[1] . '0');
    }
    if (preg_match('/\A(?:im )?([1-9][0-9]?)\. Jahrhundert\z/D', $value, $parts)) {
        return (int)$parts[1] <= 99;
    }
    if (preg_match('/\A([0-9]{4})\/([0-9]{2}|[0-9]{4})\z/D', $value, $parts)) {
        $end = strlen($parts[2]) === 2 ? substr($parts[1], 0, 2) . $parts[2] : $parts[2];
        return validDate($parts[1]) && validDate($end) && (int)$parts[1] <= (int)$end;
    }
    return false;
}

function validSourceUrl(string $value): bool
{
    if ($value === '') { return true; }
    if (filter_var($value, FILTER_VALIDATE_URL) === false) { return false; }
    $parts = parse_url($value);
    return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) &&
        isset($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
}

const MAP_FIELDS = ['map_latitude','map_longitude','map_provenance','map_source_url','map_license','map_verification','map_verified_date'];

/** A decimal degree value, not an address or an arbitrary map centre. */
function validMapCoordinate(string $value, int $bound): bool
{
    return preg_match('/\A[+-]?[0-9]{1,3}(?:\.[0-9]{1,10})?\z/D', $value) === 1
        && is_finite((float)$value) && abs((float)$value) <= $bound;
}

function hasMapFields(array $meta): bool
{
    foreach (MAP_FIELDS as $field) {
        if (($meta[$field] ?? '') !== '') { return true; }
    }
    return false;
}

/** Map evidence is independent from any historical source or event verification. */
function validateMapFields(array $meta): void
{
    if (!hasMapFields($meta)) { return; }
    if ($meta['kind'] !== 'place' || !validMapCoordinate($meta['map_latitude'], 90)
        || !validMapCoordinate($meta['map_longitude'], 180)) {
        throw new \InvalidArgumentException('Kartenpunkte benötigen einen Ort und ein gültiges Koordinatenpaar in Dezimalgrad.');
    }
    foreach (['map_provenance','map_source_url','map_license'] as $required) {
        if ($meta[$required] === '') {
            throw new \InvalidArgumentException('Kartenpunkte benötigen Herkunft, Quellenlink und Datenlizenz.');
        }
    }
    if (!validSourceUrl($meta['map_source_url']) || !in_array($meta['map_verification'], ['unreviewed','verified'], true)) {
        throw new \InvalidArgumentException('Ungültiger Karten-Quellenlink oder Karten-Prüfstatus.');
    }
    if (!validDate($meta['map_verified_date'], true)
        || ($meta['map_verification'] === 'verified' && $meta['map_verified_date'] === '')) {
        throw new \InvalidArgumentException('Ein geprüfter Kartenpunkt benötigt ein gültiges Prüfdatum.');
    }
}

function normalize(array $data): array
{
    if (array_diff_key($data, FIELDS) !== []) {
        throw new \InvalidArgumentException('Chronologie enthält unbekannte Angaben.');
    }
    $values = [];
    foreach (FIELDS as $key => $limit) {
        $raw = $data[$key] ?? '';
        if ($key === 'verification' && is_string($raw) && trim($raw) === '') { $raw = 'unreviewed'; }
        if (!is_string($raw) || strlen($raw) > $limit || !mb_check_encoding($raw, 'UTF-8') ||
            preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $raw)) {
            throw new \InvalidArgumentException('Ungültige Chronologieangabe: ' . LABELS[$key]);
        }
        $values[$key] = trim($raw);
    }
    if ($values === defaultFields()) { return []; }
    if (!isset(VERIFICATION_STATUSES[$values['verification']])) {
        throw new \InvalidArgumentException('Bitte einen gültigen Prüfstatus wählen.');
    }
    if (!isset(KINDS[$values['kind']])) {
        throw new \InvalidArgumentException('Bitte die Art des Chronologieeintrags wählen.');
    }
    if ($values['subject'] !== '' && !isset(\HybridCms\Subject\KINDS[$values['subject']])) {
        throw new \InvalidArgumentException('Bitte eine gültige inhaltliche Art wählen.');
    }
    if (!validEventDate($values['event_date'])) {
        throw new \InvalidArgumentException('Ungültiges Datum: ' . LABELS['event_date']);
    }
    foreach (['recorded_date','verified_date'] as $date) {
        if (!validDate($values[$date], $date === 'verified_date')) {
            throw new \InvalidArgumentException('Ungültiges Datum: ' . LABELS[$date]);
        }
    }
    if (!validSourceUrl($values['source_url'])) {
        throw new \InvalidArgumentException('Der Quellenlink muss eine HTTP- oder HTTPS-Adresse ohne Zugangsdaten sein.');
    }
    if ($values['article_slug'] !== '' &&
        !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $values['article_slug'])) {
        throw new \InvalidArgumentException('Die Beitragsadresse ist ein Slug, keine URL.');
    }
    validateMapFields($values);
    return $values;
}

/** Separate display text and metadata; the native CMS versions this whole payload as one unit. */
function parse(string $body): array
{
    if (!hasBlock($body)) { return ['content' => $body, 'meta' => []]; }
    $parts = preg_split('/\r\n|\n|\r/', $body, 4);
    if (!is_array($parts) || count($parts) < 3 || $parts[2] !== ':::' || strlen($parts[1]) > 12000) {
        throw new \InvalidArgumentException('Chronologieblock unvollständig.');
    }
    try {
        $data = json_decode($parts[1], true, 8, JSON_THROW_ON_ERROR);
    } catch (\JsonException $error) {
        throw new \InvalidArgumentException('Chronologieblock enthält ungültige Daten.', 0, $error);
    }
    if (!is_array($data) || array_is_list($data) || ($meta = normalize($data)) === []) {
        throw new \InvalidArgumentException('Chronologieblock enthält keine Chronologieangaben.');
    }
    return ['content' => $parts[3] ?? '', 'meta' => $meta];
}

/** Old/malformed backup text is never interpreted as public provenance. */
function readable(string $body): array
{
    try { return parse($body); }
    catch (\InvalidArgumentException) { return ['content' => '', 'meta' => []]; }
}

function encode(string $narrative, array $metadata): string
{
    if (hasBlock($narrative)) {
        throw new \InvalidArgumentException('Chronologieangaben bitte in den dafür vorgesehenen Feldern eingeben.');
    }
    $metadata = normalize($metadata);
    if ($metadata === []) { return $narrative; }
    $json = json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen($json) > 12000) { throw new \InvalidArgumentException('Chronologieblock ist zu umfangreich.'); }
    return PREFIX . "\n" . $json . "\n:::\n" . $narrative;
}

function fieldText(array $meta): string
{
    $values = array_intersect_key($meta, array_flip([
        'event_date','recorded_date','verified_date','verification','place','source','transmission','editorial',
    ]));
    return (KINDS[$meta['kind'] ?? ''] ?? '') . ' '
        . (\HybridCms\Subject\KINDS[$meta['subject'] ?? ''] ?? '') . ' '
        . (VERIFICATION_STATUSES[$meta['verification'] ?? ''] ?? '') . ' ' . implode(' ', $values);
}

function searchText(string $body): string
{
    $entry = readable($body);
    $text = \HybridCms\Research\searchText($entry['content']);
    return $entry['meta'] === [] ? $text : $text . ' ' . fieldText($entry['meta']);
}

/** Keep undated entries last. Precision is preserved in display; sorting uses the start of the stated period. */
function compareEntries(array $a, array $b, string $key, int $direction): int
{
    $valueA = $a['meta'][$key];
    $valueB = $b['meta'][$key];
    if ($key === 'event_date') {
        return compareEventDates($valueA, $valueB, $direction) ?: ($a['item']->id <=> $b['item']->id);
    }
    if (($valueA === '') !== ($valueB === '')) { return $valueA === '' ? 1 : -1; }
    $asDate = static function (string $value): string {
        return match (strlen($value)) {
            4 => $value . '-01-01', 7 => $value . '-01', default => $value,
        };
    };
    $order = strcmp($asDate($valueA), $asDate($valueB)) * $direction;
    return $order ?: ($a['item']->id <=> $b['item']->id);
}

function isApproximateDate(string $value): bool
{
    return validEventDate($value) && preg_match(
        '/\A(?:(?:um|ab|nach) [0-9]{1,4}|(?:Frühjahr|Sommer|Herbst) [0-9]{4}|[0-9]{3}0er-Jahre|(?:im )?[1-9][0-9]?\. Jahrhundert)\z/ui',
        $value
    ) === 1;
}

function eventDateYears(string $value): ?array
{
    // Blank metadata means unknown, not year zero. Reject malformed values
    // before deriving a year or it can accidentally enter the timeline.
    if ($value === '' || !validEventDate($value)) { return null; }
    if (validDate($value)) {
        return [(int)substr($value, 0, 4), (int)substr($value, 0, 4)];
    }
    if (preg_match('/\A(um|ab|nach) ([0-9]{1,4})\z/D', $value, $parts)) {
        $start = (int)$parts[2] + ($parts[1] === 'nach' ? 1 : 0);
        if ($start > 9999) { return null; }
        $end = in_array($parts[1], ['ab','nach'], true) ? null : $start;
        return [$start, $end];
    }
    if (preg_match('/\A(?:Frühjahr|Sommer|Herbst) ([0-9]{4})\z/ui', $value, $parts)) {
        $year = (int)$parts[1];
        return [$year, $year];
    }
    if (preg_match('/\A([0-9]{3})0er-Jahre\z/D', $value, $parts)) {
        $start = (int)($parts[1] . '0');
        return [$start, $start + 9];
    }
    if (preg_match('/\A(?:im )?([1-9][0-9]?)\. Jahrhundert\z/D', $value, $parts)) {
        $century = (int)$parts[1];
        return [($century - 1) * 100 + 1, $century * 100];
    }
    if (preg_match('/\A([0-9]{4})(?:\/([0-9]{2}|[0-9]{4})|-[0-9]{2}(?:-[0-9]{2})?)?\z/D', $value, $parts)) {
        $start = (int)$parts[1];
        $rangeEnd = $parts[2] ?? '';
        $end = $rangeEnd === '' ? $start
            : (int)(strlen($rangeEnd) === 2 ? substr($parts[1], 0, 2) . $rangeEnd : $rangeEnd);
        return $start <= $end ? [$start, $end] : null;
    }
    return null;
}

/** Sort by the beginning of the stated period, without changing its displayed precision. */
function eventDateSortKey(string $value): ?string
{
    $years = eventDateYears($value);
    if ($years === null) { return null; }
    if (validDate($value)) {
        return match (strlen($value)) {
            4 => $value . '-01-01', 7 => $value . '-01', default => $value,
        };
    }
    $month = match (true) {
        preg_match('/\AFr\x{00FC}hjahr /ui', $value) === 1 => 3,
        preg_match('/\ASommer /ui', $value) === 1 => 6,
        preg_match('/\AHerbst /ui', $value) === 1 => 9,
        default => 1,
    };
    return sprintf('%04d-%02d-01', $years[0], $month);
}

/** Unknown dates always follow dated events, in both directions. */
function compareEventDates(string $a, string $b, int $direction = 1): int
{
    $aKey = eventDateSortKey($a);
    $bKey = eventDateSortKey($b);
    if ($aKey === null || $bKey === null) {
        return ($aKey === null ? 1 : 0) <=> ($bKey === null ? 1 : 0);
    }
    return strcmp($aKey, $bKey) * ($direction < 0 ? -1 : 1);
}

function eventYearBounds(array $entries): ?array
{
    $minimum = null;
    $maximum = null;
    foreach ($entries as $entry) {
        $years = eventDateYears($entry['meta']['event_date'] ?? '');
        if ($years === null) { continue; }
        $end = $years[1] ?? $years[0];
        $minimum = $minimum === null ? $years[0] : min($minimum, $years[0]);
        $maximum = $maximum === null ? $end : max($maximum, $end);
    }
    return $minimum === null ? null : ['min' => $minimum, 'max' => $maximum];
}

function eventDateIncludesYear(string $value, int $year): bool
{
    if ($year < 1 || $year > 9999) { return false; }
    $years = eventDateYears($value);
    return $years !== null && $year >= $years[0] && ($years[1] === null || $year <= $years[1]);
}

function renderStatusBadges(array $meta): string
{
    if ($meta === []) { return ''; }
    $status = $meta['verification'] ?? 'unreviewed';
    if (!is_string($status) || !isset(VERIFICATION_STATUSES[$status])) { $status = 'unreviewed'; }
    $class = match ($status) {
        'verified' => 'verified',
        'unverified' => 'unverified',
        default => 'unreviewed',
    };
    $symbol = match ($status) {
        'verified' => '<span aria-hidden="true">&#10003;</span> ',
        'unverified' => '<span aria-hidden="true">&#10005;</span> ',
        default => '',
    };
    $html = '<p class="cms-chronology-statuses"><span class="cms-chronology-status cms-chronology-status--'
        . $class . '">' . $symbol . \h(VERIFICATION_STATUSES[$status]) . '</span>';
    $eventDate = $meta['event_date'] ?? '';
    if (is_string($eventDate) && isApproximateDate($eventDate)) {
        $html .= ' <span class="cms-chronology-status cms-chronology-status--approximate">Ungefähre Datierung</span>';
    }
    return $html . '</p>';
}

function publicEntries(
    iterable $records,
    string $query,
    string $kind,
    string $sort,
    string $subject = '',
    bool $includeLegends = true,
    bool $hideUncertain = false,
    ?int $eventYear = null
): array
{
    [$key, $direction] = SORT_KEYS[$sort] ?? SORT_KEYS['event_desc'];
    $entries = [];
    foreach ($records as $item) {
        if ($item->status !== \HybridCms\Content\ContentStatus::published ||
            $item->type === \HybridCms\Content\StructuredType::topic) { continue; }
        $entry = readable($item->body);
        $meta = $entry['meta'];
        if ($meta === [] || (!$includeLegends && $meta['kind'] === 'legend') || ($kind !== '' && $meta['kind'] !== $kind)) { continue; }
        if ($subject !== '' && ($meta['subject'] ?: 'unassigned') !== $subject) { continue; }
        if ($hideUncertain && ($meta['verification'] !== 'verified' || isApproximateDate($meta['event_date']))) { continue; }
        if ($eventYear !== null && !eventDateIncludesYear($meta['event_date'], $eventYear)) { continue; }
        $haystack = $item->title . ' ' . $item->summary . ' ' . \HybridCms\Research\searchText($entry['content']) . ' ' . fieldText($meta);
        if ($query !== '' && mb_stripos($haystack, $query, 0, 'UTF-8') === false) { continue; }
        $entries[] = ['item'=>$item, 'meta'=>$meta];
    }
    usort($entries, static fn(array $a, array $b): int => compareEntries($a, $b, $key, $direction));
    return $entries;
}

function renderProvenance(array $meta): string
{
    if ($meta === []) { return ''; }
    $html = '<section class="public-section" aria-labelledby="chronology-provenance"><h2 id="chronology-provenance">Chronologie und Quellen</h2><dl>';
    foreach (['kind','subject','event_date','verification','recorded_date','verified_date','place','source','transmission','editorial'] as $name) {
        if ($name === 'verification') {
            $html .= '<dt>' . \h(LABELS[$name]) . '</dt><dd>' . renderStatusBadges($meta) . '</dd>';
            continue;
        }
        $value = match ($name) {
            'kind' => KINDS[$meta['kind']],
            'subject' => \HybridCms\Subject\KINDS[$meta['subject'] ?: 'unassigned'],
            default => $meta[$name],
        };
        if ($value === '' && $name === 'place') { continue; }
        $value = $value === '' ? 'Nicht dokumentiert' : $value;
        $html .= '<dt>' . \h(LABELS[$name]) . '</dt><dd>' . nl2br(\h($value), false) . '</dd>';
    }
    $html .= '</dl>';
    if ($meta['source_url'] !== '') {
        $html .= '<p><a href="' . \h($meta['source_url']) . '" rel="noopener noreferrer">Quellenlink öffnen</a></p>';
    }
    if (($meta['map_verification'] ?? '') === 'verified' && hasMapFields($meta)) {
        $html .= '<h3>Belegter Kartenpunkt</h3><dl><dt>Koordinaten</dt><dd>' . \h($meta['map_latitude']) . '°, '
            . \h($meta['map_longitude']) . '°</dd><dt>Herkunft und Aussage</dt><dd>' . nl2br(\h($meta['map_provenance']), false)
            . '</dd><dt>Datenlizenz</dt><dd>' . \h($meta['map_license']) . '</dd><dt>Geprüft am</dt><dd>'
            . \h($meta['map_verified_date']) . '</dd></dl><p><a href="' . \h($meta['map_source_url'])
            . '" rel="noopener noreferrer">Kartenquelle öffnen</a></p>';
    }
    return $html . '<p><a href="chronologie.php">Zur Chronologie</a></p></section>';
}
