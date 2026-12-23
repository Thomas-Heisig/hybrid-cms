<?php
declare(strict_types=1);

namespace HybridCms\OpeningHours;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

const DAYS = [
    'mon' => 'Montag', 'tue' => 'Dienstag', 'wed' => 'Mittwoch', 'thu' => 'Donnerstag',
    'fri' => 'Freitag', 'sat' => 'Samstag', 'sun' => 'Sonntag',
];

function validateKeys(array $value, array $allowed, string $where): void
{
    if (array_diff(array_keys($value), $allowed) !== []) {
        throw new InvalidArgumentException($where . ': unbekannte Felder.');
    }
}

function plainText(mixed $value, int $max, string $where, bool $optional = false): string
{
    if (!is_string($value) || strlen($value) > $max || !preg_match('//u', $value)
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) {
        throw new InvalidArgumentException($where . ': ungültiger Text.');
    }
    $value = trim($value);
    if (!$optional && $value === '') {
        throw new InvalidArgumentException($where . ': Text fehlt.');
    }
    return $value;
}

function clockMinutes(mixed $value, bool $end): int
{
    if ($end && $value === '24:00') {
        return 1440;
    }
    if (!is_string($value) || !preg_match('/\A([01][0-9]|2[0-3]):([0-5][0-9])\z/D', $value, $match)) {
        throw new InvalidArgumentException('Öffnungszeit muss als HH:MM angegeben werden.');
    }
    return ((int) $match[1]) * 60 + (int) $match[2];
}

function intervals(mixed $rows): array
{
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > 8) {
        throw new InvalidArgumentException('Pro Wochentag eine Liste mit bis zu acht Zeitspannen angeben.');
    }
    $previous = -1;
    foreach ($rows as $row) {
        if (!is_array($row) || !array_is_list($row) || count($row) !== 2) {
            throw new InvalidArgumentException('Zeitspanne benötigt genau Beginn und Ende.');
        }
        $from = clockMinutes($row[0], false);
        $until = clockMinutes($row[1], true);
        if ($from < $previous || $from >= $until) {
            throw new InvalidArgumentException('Zeitspannen müssen aufsteigend, nicht überlappend und innerhalb eines Tages liegen.');
        }
        $previous = $until;
    }
    return $rows;
}

function day(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $value, $match)
        || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
        throw new InvalidArgumentException('Schließtag muss ein gültiges Datum (JJJJ-MM-TT) sein.');
    }
    return $value;
}

function timestamp(mixed $value): DateTimeImmutable
{
    if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:Z|[+-](?:0[0-9]|1[0-4]):[0-5][0-9])\z/D', $value)) {
        throw new InvalidArgumentException('Hinweiszeitpunkt benötigt Datum, Uhrzeit und eindeutigen UTC-Versatz (RFC 3339).');
    }
    $normalized = str_ends_with($value, 'Z') ? substr($value, 0, -1) . '+00:00' : $value;
    if (in_array(substr($value, -6, 3), ['+14', '-14'], true) && substr($value, -2) !== '00') {
        throw new InvalidArgumentException('UTC-Versatz liegt außerhalb des Bereichs.');
    }
    day(substr($value, 0, 10));
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $normalized);
    if (!$date || $date->format('Y-m-d\TH:i:sP') !== $normalized) {
        throw new InvalidArgumentException('Ungültiger Hinweiszeitpunkt.');
    }
    return $date;
}

function listOf(mixed $raw, int $max, string $where): array
{
    if (!is_array($raw) || !array_is_list($raw) || count($raw) > $max) {
        throw new InvalidArgumentException($where . ': ungültige oder zu lange Liste.');
    }
    return $raw;
}

function normalizeClosures(mixed $raw): array
{
    $result = [];
    foreach (listOf($raw, 366, 'Schließtage') as $closure) {
        if (!is_array($closure)) {
            throw new InvalidArgumentException('Schließtag muss Datum und optional einen Grund enthalten.');
        }
        validateKeys($closure, ['date', 'reason'], 'Schließtag');
        $date = day($closure['date'] ?? null);
        if (isset($result[$date])) {
            throw new InvalidArgumentException('Ein Schließtag wurde doppelt angegeben.');
        }
        $result[$date] = ['date' => $date, 'reason' => plainText($closure['reason'] ?? '', 240, 'Schließtag', true)];
    }
    ksort($result, SORT_STRING);
    return array_values($result);
}

function normalizeNotices(mixed $raw): array
{
    $result = [];
    foreach (listOf($raw, 30, 'Hinweise') as $notice) {
        if (!is_array($notice)) {
            throw new InvalidArgumentException('Hinweis muss Beginn, Ende und einen Text enthalten.');
        }
        validateKeys($notice, ['from', 'until', 'text'], 'Hinweis');
        $from = timestamp($notice['from'] ?? null);
        $until = timestamp($notice['until'] ?? null);
        if ($from >= $until) {
            throw new InvalidArgumentException('Hinweisende muss nach dem Hinweisbeginn liegen.');
        }
        $result[] = [
            'from' => $from->format(DATE_ATOM),
            'until' => $until->format(DATE_ATOM),
            'text' => plainText($notice['text'] ?? null, 1200, 'Hinweis'),
        ];
    }
    return $result;
}

function optionalText(array $settings, string $key, int $max, string $where): string
{
    return plainText($settings[$key] ?? '', $max, $where, true);
}

/** Validate and return a canonical, serializable configuration. */
function normalize(array $settings): array
{
    validateKeys($settings, [
        'timezone', 'week', 'closures', 'notices', 'checked_at', 'directions', 'representation',
    ], 'Öffnungszeiten');
    $zone = $settings['timezone'] ?? null;
    if (!is_string($zone) || !in_array($zone, DateTimeZone::listIdentifiers(), true)) {
        throw new InvalidArgumentException('Eine gültige IANA-Zeitzone ist erforderlich, z. B. Europe/Berlin.');
    }
    $week = $settings['week'] ?? null;
    if (!is_array($week)) {
        throw new InvalidArgumentException('Ein Wochenplan mit Wochentagskürzeln ist erforderlich.');
    }
    validateKeys($week, array_keys(DAYS), 'Wochenplan');
    $result = [];
    foreach (array_keys(DAYS) as $key) {
        $result[$key] = intervals(array_key_exists($key, $week) ? $week[$key] : []);
    }
    $checkedAt = $settings['checked_at'] ?? null;
    if ($checkedAt !== null) {
        $checkedAt = day($checkedAt);
    }
    return [
        'timezone' => $zone, 'week' => $result,
        'closures' => normalizeClosures($settings['closures'] ?? []),
        'notices' => normalizeNotices($settings['notices'] ?? []),
        'checked_at' => $checkedAt,
        'directions' => optionalText($settings, 'directions', 2000, 'Anfahrt'),
        'representation' => optionalText($settings, 'representation', 1200, 'Vertretung'),
    ];
}

function evaluate(array $config, DateTimeImmutable $now): array
{
    $local = $now->setTimezone(new DateTimeZone($config['timezone']));
    $weekday = array_keys(DAYS)[(int) $local->format('N') - 1];
    $localDate = $local->format('Y-m-d');
    $minutes = ((int) $local->format('H')) * 60 + (int) $local->format('i');
    $closure = null;
    foreach ($config['closures'] as $candidate) {
        if ($candidate['date'] === $localDate) {
            $closure = $candidate;
            break;
        }
    }
    $today = $closure === null ? $config['week'][$weekday] : [];
    $open = false;
    foreach ($today as [$from, $until]) {
        if (clockMinutes($from, false) <= $minutes && $minutes < clockMinutes($until, true)) {
            $open = true;
            break;
        }
    }
    $active = [];
    foreach ($config['notices'] as $notice) {
        if (timestamp($notice['from']) <= $now && $now < timestamp($notice['until'])) {
            $active[] = $notice['text'];
        }
    }
    return [
        'open' => $open, 'date' => $localDate, 'weekday' => $weekday,
        'closure' => $closure, 'today' => $today, 'notices' => $active,
    ];
}

/** Calculate the local day, current opening state and currently visible public notices. */
function state(array $settings, DateTimeImmutable $now): array
{
    return evaluate(normalize($settings), $now);
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function intervalLabel(array $row): string
{
    return $row[0] . '–' . $row[1] . ' Uhr';
}

function renderWeek(array $config, array $current): string
{
    $html = '<h3>Reguläre Zeiten</h3><dl class="opening-hours-week">';
    foreach (DAYS as $key => $label) {
        $currentDay = $current['weekday'] === $key ? ' aria-current="date"' : '';
        $spans = $config['week'][$key];
        $hours = $spans === [] ? 'Geschlossen' : implode(', ', array_map(__NAMESPACE__ . '\\intervalLabel', $spans));
        if (count($spans) > 1) {
            $hours .= ' (dazwischen geschlossen)';
        }
        $html .= '<div><dt' . $currentDay . '>' . escape($label) . '</dt><dd>' . escape($hours) . '</dd></div>';
    }
    return $html . '</dl>';
}

function renderEditorialDetails(array $config): string
{
    $html = '<p class="opening-hours-checked">';
    if ($config['checked_at'] === null) {
        $html .= '<strong>Stand der Prüfung:</strong> nicht angegeben';
    } else {
        $date = $config['checked_at'];
        $label = substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' . substr($date, 0, 4);
        $html .= '<strong>Stand der Prüfung:</strong> <time datetime="' . escape($date) . '">' . escape($label) . '</time>';
    }
    $html .= '</p>';
    foreach ([
        'directions' => 'Anfahrt',
        'representation' => 'Vertretung',
    ] as $key => $label) {
        if ($config[$key] !== '') {
            $html .= '<section class="opening-hours-detail opening-hours-detail--' . $key . '"><h3>'
                . $label . '</h3><p>' . nl2br(escape($config[$key]), false) . '</p></section>';
        }
    }
    return $html;
}

/** Render a neutral, localized public block; neither input HTML nor session state are read. */
function render(array $settings, ?DateTimeImmutable $now = null): string
{
    $config = normalize($settings);
    $current = evaluate($config, $now ?? new DateTimeImmutable('now'));
    $localDate = $current['date'];
    $label = $current['open'] ? 'Jetzt geöffnet' : 'Jetzt geschlossen';
    $dateLabel = substr($localDate, 8, 2) . '.' . substr($localDate, 5, 2) . '.' . substr($localDate, 0, 4);
    $html = '<section class="opening-hours public-section" aria-label="Öffnungszeiten"><h2>Öffnungszeiten</h2>'
        . '<p class="opening-hours-now"><strong>' . $label . '</strong> · <time datetime="' . escape($localDate)
        . '">' . escape($dateLabel) . '</time> (' . escape($config['timezone']) . ')</p>';
    if ($current['closure'] !== null) {
        $reason = $current['closure']['reason'];
        $html .= '<p class="opening-hours-closure"><strong>Heute geschlossen.</strong>'
            . ($reason === '' ? '' : ' ' . escape($reason)) . '</p>';
    }
    $upcomingClosures = array_values(array_filter(
        $config['closures'],
        static fn(array $closure): bool => $closure['date'] > $localDate
    ));
    if ($upcomingClosures !== []) {
        $html .= '<h3>Weitere Schließtage</h3><ul class="opening-hours-closures">';
        foreach ($upcomingClosures as $closure) {
            $date = $closure['date'];
            $label = substr($date, 8, 2) . '.' . substr($date, 5, 2) . '.' . substr($date, 0, 4);
            $html .= '<li><time datetime="' . escape($date) . '">' . escape($label) . '</time>'
                . ($closure['reason'] === '' ? '' : ' – ' . escape($closure['reason'])) . '</li>';
        }
        $html .= '</ul>';
    }
    $html .= renderWeek($config, $current);
    $html .= renderEditorialDetails($config);
    if ($current['notices'] !== []) {
        $html .= '<h3>Aktuelle Hinweise</h3><ul class="opening-hours-notices">';
        foreach ($current['notices'] as $message) {
            $html .= '<li>' . escape($message) . '</li>';
        }
        $html .= '</ul>';
    }
    return $html . '</section>';
}

/** Render only stable information for offline readers, never a frozen live status or timed notice. */
function renderArchive(array $settings): string
{
    $config = normalize($settings);
    return '<section class="opening-hours opening-hours-archive" aria-label="Reguläre Öffnungszeiten">'
        . '<h2>Reguläre Öffnungszeiten</h2>'
        . '<p>Ortszeit (' . escape($config['timezone']) . '). Archivstand: Aktuelle Hinweise und Ausnahmen bei der zuständigen Stelle prüfen.</p>'
        . renderWeek($config, ['weekday' => ''])
        . renderEditorialDetails($config)
        . '</section>';
}
