<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-overview.php';

function splitCalendarSettings(): array
{
    $path = splitSiteConfigFile('calendar-settings.json');
    $defaults = [
        'schema_version' => 1,
        'site_id' => splitSiteConfig()['site_id'],
        'holidays' => true,
        'special_times' => true,
        'periods' => [],
    ];
    if (!is_file($path)) {
        return $defaults;
    }
    $bytes = file_get_contents($path, false, null, 0, 32769);
    if ($bytes === false || strlen($bytes) > 32768) {
        throw new SplitRuntimeException('Die Kalendereinstellungen sind nicht lesbar oder zu groß.');
    }
    try {
        $settings = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new SplitRuntimeException('Die Kalendereinstellungen enthalten ungültiges JSON.', 0, $exception);
    }
    if (!is_array($settings)
        || ($settings['schema_version'] ?? null) !== 1
        || ($settings['site_id'] ?? null) !== $defaults['site_id']
        || !is_bool($settings['holidays'] ?? null)
        || !is_bool($settings['special_times'] ?? null)
        || !is_array($settings['periods'] ?? null)
        || count($settings['periods']) > 12) {
        throw new SplitRuntimeException('Die Kalendereinstellungen sind ungültig.');
    }
    foreach ($settings['periods'] as $period) {
        if (!is_array($period)
            || !is_string($period['start'] ?? null)
            || !is_string($period['end'] ?? null)
            || !is_string($period['label'] ?? null)
            || !is_string($period['media_id'] ?? null)
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $period['start'])
            || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $period['end'])
            || trim($period['label']) === ''
            || mb_strlen($period['label']) > 120
            || ($period['media_id'] !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $period['media_id']) !== 1)) {
            throw new SplitRuntimeException('Ein besonderer Kalenderzeitraum ist ungültig.');
        }
    }
    return $settings;
}

function splitSaveCalendarSettings(array $settings): void
{
    $path = splitSiteConfigFile('calendar-settings.json');
    $json = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    if (strlen($json) > 32768) {
        throw new InvalidArgumentException('Die Kalendereinstellungen sind zu groß.');
    }
    splitAtomicSiteConfigUpdate($path, 'calendar-settings', static fn(): string => $json,
        static function (): void {});
}

function splitCalendarHolidays(int $year): array
{
    $zone = new DateTimeZone(date_default_timezone_get());
    $easterTimestamp = easter_date($year, CAL_EASTER_DEFAULT);
    $easter = (new DateTimeImmutable('@' . $easterTimestamp))->setTimezone($zone)->setTime(0, 0, 0);
    $holidays = [
        $year . '-01-01' => 'Neujahr',
        $year . '-05-01' => 'Tag der Arbeit',
        $year . '-10-03' => 'Tag der Deutschen Einheit',
        $year . '-10-31' => 'Reformationstag',
        $year . '-12-24' => 'Heiligabend',
        $year . '-12-25' => '1. Weihnachtstag',
        $year . '-12-26' => '2. Weihnachtstag',
        $year . '-12-31' => 'Silvester',
    ];
    $movable = [
        $easter->modify('-2 days')->format('Y-m-d') => 'Karfreitag',
        $easter->format('Y-m-d') => 'Ostersonntag',
        $easter->modify('+1 day')->format('Y-m-d') => 'Ostermontag',
        $easter->modify('+39 days')->format('Y-m-d') => 'Christi Himmelfahrt',
        $easter->modify('+49 days')->format('Y-m-d') => 'Pfingstsonntag',
        $easter->modify('+50 days')->format('Y-m-d') => 'Pfingstmontag',
    ];
    return $holidays + $movable;
}

function splitCalendarSpecialTimes(int $year): array
{
    $zone = new DateTimeZone(date_default_timezone_get());
    $easterTimestamp = easter_date($year, CAL_EASTER_DEFAULT);
    $easter = (new DateTimeImmutable('@' . $easterTimestamp))->setTimezone($zone)->setTime(0, 0, 0);
    $christmas = new DateTimeImmutable($year . '-12-24', $zone);
    $daysSinceSunday = (int) $christmas->format('N') % 7;
    $fourthAdvent = $christmas->modify('-' . $daysSinceSunday . ' days');
    return [
        [
            'start' => $easter->modify('-7 days')->format('Y-m-d'),
            'end' => $easter->modify('+7 days')->format('Y-m-d'),
            'label' => 'Osterzeit',
            'media_id' => '',
            'accent' => '#7a5c20',
        ],
        [
            'start' => $fourthAdvent->format('Y-m-d'),
            'end' => $year . '-12-26',
            'label' => 'Advents- und Weihnachtszeit',
            'media_id' => '',
            'accent' => '#8a2d20',
        ],
        [
            'start' => $year . '-12-31',
            'end' => ($year + 1) . '-01-06',
            'label' => 'Silvester und Neujahr',
            'media_id' => '',
            'accent' => '#274e74',
        ],
    ];
}

function splitCalendarMediaFileId(PDO $database, string $siteId, string $mediaId): ?string
{
    if ($mediaId === '') {
        return null;
    }
    $query = $database->prepare(
        "SELECT file_id FROM media_files WHERE site_id = :site AND media_id = :media "
        . "AND variant_key = 'original' ORDER BY file_id LIMIT 1"
    );
    $query->execute(['site' => $siteId, 'media' => $mediaId]);
    $fileId = $query->fetchColumn();
    return is_string($fileId) ? $fileId : null;
}

try {
    splitSecurityHeaders(true);
    $site = splitSiteInstance();
    $user = splitCurrentUser();
    if ($user === null) {
        redirect('login.php');
    }
    if (!in_array($user['role_key'], ['admin', 'editor'], true)) {
        http_response_code(403);
        exit('Dieser Kalender ist der Redaktion vorbehalten.');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method, ['GET', 'POST'], true)) {
        http_response_code(405);
        header('Allow: GET, POST');
        exit;
    }
    $month = ($method === 'POST' ? ($_POST['monat'] ?? null) : ($_GET['monat'] ?? date('Y-m')));
    if (!is_string($month) || preg_match('/\A([0-9]{4})-(0[1-9]|1[0-2])\z/D', $month, $parts) !== 1
        || (int) $parts[1] < 1970 || (int) $parts[1] > 9998) {
        http_response_code(400);
        exit('Der Kalendermonat ist ungültig.');
    }
    $zone = new DateTimeZone(date_default_timezone_get());
    $start = new DateTimeImmutable($month . '-01 00:00:00', $zone);
    $end = $start->modify('+1 month');
    $utc = new DateTimeZone('UTC');
    $error = '';
    $calendarSettings = splitCalendarSettings();
    if ($method === 'POST') {
        checkCsrf();
        if (($_POST['action'] ?? null) === 'calendar-settings') {
            try {
                $holidays = ($_POST['holidays'] ?? null) === '1';
                $specialTimes = ($_POST['special_times'] ?? null) === '1';
                $periodLabels = $_POST['period_label'] ?? [];
                $periodStarts = $_POST['period_start'] ?? [];
                $periodEnds = $_POST['period_end'] ?? [];
                $periodMedia = $_POST['period_media'] ?? [];
                if (!is_array($periodLabels) || !is_array($periodStarts)
                    || !is_array($periodEnds) || !is_array($periodMedia)
                    || count($periodLabels) > 12) {
                    throw new InvalidArgumentException('Die besonderen Kalenderzeiträume sind ungültig.');
                }
                $periods = [];
                foreach ($periodLabels as $index => $label) {
                    $label = is_string($label) ? trim($label) : '';
                    $startValue = is_string($periodStarts[$index] ?? null) ? $periodStarts[$index] : '';
                    $endValue = is_string($periodEnds[$index] ?? null) ? $periodEnds[$index] : '';
                    $mediaId = is_string($periodMedia[$index] ?? null) ? $periodMedia[$index] : '';
                    if ($label === '' && $startValue === '' && $endValue === '' && $mediaId === '') {
                        continue;
                    }
                    if ($label === '' || mb_strlen($label) > 120
                        || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $startValue)
                        || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $endValue)
                        || $startValue > $endValue
                        || ($mediaId !== '' && preg_match('/\A[a-f0-9]{32}\z/D', $mediaId) !== 1)) {
                        throw new InvalidArgumentException('Bitte für jeden Zeitraum Namen, gültige Daten und ein verfügbares Medium prüfen.');
                    }
                    $periods[] = [
                        'start' => $startValue,
                        'end' => $endValue,
                        'label' => $label,
                        'media_id' => $mediaId,
                        'accent' => '#274e74',
                    ];
                }
                $updated = [
                    'schema_version' => 1,
                    'site_id' => $site['site_id'],
                    'holidays' => $holidays,
                    'special_times' => $specialTimes,
                    'periods' => $periods,
                ];
                splitSaveCalendarSettings($updated);
                redirect('admin-calendar.php?monat=' . rawurlencode($month) . '&settings=saved');
            } catch (InvalidArgumentException $exception) {
                http_response_code(400);
                $error = $exception->getMessage();
            }
        }
        if (($_POST['action'] ?? null) !== 'calendar-settings') {
            $contentId = $_POST['content_id'] ?? null;
            $versionId = $_POST['version_id'] ?? null;
            $scheduledAt = $_POST['scheduled_at'] ?? null;
            if (($_POST['action'] ?? null) !== 'cancel' || ($_POST['confirm'] ?? null) !== '1'
                || !is_string($contentId) || !is_string($versionId) || !is_string($scheduledAt)) {
                http_response_code(400);
                exit('Die Bestätigung oder Termindaten fehlen.');
            }
            try {
                splitCancelScheduledPublication($contentId, $versionId, $scheduledAt, $user['user_id']);
                redirect('admin-calendar.php?monat=' . rawurlencode($month) . '&cancelled=1');
            } catch (InvalidArgumentException $exception) {
                http_response_code(400);
                $error = $exception->getMessage();
            }
        }
    }
    $query = splitContentDatabase()->prepare(
        'SELECT p.scheduled_at, v.title, v.content_id, v.version_id, v.version_no, v.created_by, v.language, v.role_key '
        . 'FROM content_publications p JOIN content_versions v ON v.site_id = p.site_id '
        . 'AND v.version_id = p.version_id AND v.content_id = p.content_id AND v.lifecycle = :published '
        . 'JOIN content_items i ON i.site_id = p.site_id AND i.content_id = p.content_id AND i.deleted_at IS NULL '
        . 'WHERE p.site_id = :site AND p.published_at IS NULL AND p.scheduled_at >= :start '
        . 'AND p.scheduled_at < :end AND (p.expires_at IS NULL OR p.expires_at > p.scheduled_at) '
        . ($user['role_key'] === 'editor' ? 'AND v.created_by = :actor ' : '')
        . 'ORDER BY p.scheduled_at, p.content_id, p.version_id LIMIT 501'
    );
    $parameters = [
        'site' => $site['site_id'], 'published' => 'published',
        'start' => $start->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
        'end' => $end->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
    ];
    if ($user['role_key'] === 'editor') {
        $parameters['actor'] = $user['user_id'];
    }
    $query->execute($parameters);
    $entries = $query->fetchAll();
    $truncated = count($entries) > 500;
    if ($truncated) {
        array_pop($entries);
    }
    $names = $entries === [] ? [] : splitOverviewUserNames(splitCmsDatabase(), $site['site_id']);
    $days = [];
    $now = time();
    $requiredFields = $site['require_complete_fields_before_publish']
        ? splitMissingRequiredFieldQuery(splitContentDatabase()) : null;
    foreach ($entries as $entry) {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $entry['scheduled_at'], $utc);
        if ($date === false || $date->format('Y-m-d\TH:i:s\Z') !== $entry['scheduled_at']) {
            throw new SplitRuntimeException('Ein gespeicherter Veröffentlichungstermin ist ungültig.');
        }
        $entry['field_warning'] = false;
        if ($date->getTimestamp() > $now) {
            if ($requiredFields !== null) {
                $requiredFields->execute([
                    'version' => $entry['version_id'], 'site' => $site['site_id'], 'role' => $entry['role_key'],
                ]);
                $entry['field_warning'] = $requiredFields->fetch(PDO::FETCH_ASSOC) !== false;
                $requiredFields->closeCursor();
            }
            try {
                splitAssertPublishedFieldRules(splitContentDatabase(), $site['site_id'], $entry['role_key'], $entry['version_id']);
            } catch (InvalidArgumentException $exception) {
                $entry['field_warning'] = true;
            }
        }
        $date = $date->setTimezone($zone);
        $days[$date->format('Y-m-d')][] = [$date, $entry];
    }
    $year = (int) $parts[1];
    $holidayEvents = $calendarSettings['holidays']
        ? array_merge(splitCalendarHolidays($year), splitCalendarHolidays($year - 1), splitCalendarHolidays($year + 1))
        : [];
    $specialEvents = [];
    if ($calendarSettings['special_times']) {
        $specialEvents = array_merge(
            splitCalendarSpecialTimes($year - 1),
            splitCalendarSpecialTimes($year),
            splitCalendarSpecialTimes($year + 1),
            $calendarSettings['periods']
        );
    } else {
        $specialEvents = $calendarSettings['periods'];
    }
    $database = splitContentDatabase();
    $mediaFiles = [];
    foreach ($specialEvents as $special) {
        $mediaId = $special['media_id'] ?? '';
        if ($mediaId !== '' && !isset($mediaFiles[$mediaId])) {
            $mediaFiles[$mediaId] = splitCalendarMediaFileId($database, $site['site_id'], $mediaId);
        }
    }
    $months = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni',
        'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    splitHtmlStart($site, 'Redaktionskalender', true);
    echo '<header class="calendar-page-header"><div><h1>Redaktionskalender</h1>'
        . '<p>Veröffentlichungstermine in der Serverzeitzone ' . h($zone->getName()) . '.</p></div>'
        . '<a class="cms-secondary-action" href="admin.php">Zur Redaktion</a></header>'
        . '<section class="calendar-stats" aria-label="Kalenderübersicht">'
        . '<article><span>Termine in diesem Monat</span><strong>' . count($entries) . '</strong></article>'
        . '<article><span>Ausgewählter Monat</span><strong>' . h($months[(int) $parts[2] - 1] . ' ' . $parts[1]) . '</strong></article>'
        . '<article><span>Zeitzone</span><strong>' . h($zone->getName()) . '</strong></article>'
        . '</section>';
    if (($_GET['settings'] ?? null) === 'saved') {
        echo '<p role="status">Die Kalenderdarstellung wurde gespeichert.</p>';
    }
    $availableMedia = splitAvailableMedia(splitContentDatabase(), $site['site_id']);
    $periodRows = array_values($calendarSettings['periods']);
    for ($index = count($periodRows); $index < 6; $index++) {
        $periodRows[] = ['start' => '', 'end' => '', 'label' => '', 'media_id' => '', 'accent' => '#274e74'];
    }
    echo '<details class="calendar-settings"><summary>Feiertage und besondere Zeiten einstellen</summary>'
        . '<form method="post" action="admin-calendar.php"><input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="calendar-settings"><input type="hidden" name="monat" value="' . h($month) . '">'
        . '<div class="calendar-settings-toggle"><label><input type="checkbox" name="holidays" value="1"'
        . ($calendarSettings['holidays'] ? ' checked' : '') . '> Deutsche Feiertage und Feiertagsnamen anzeigen</label>'
        . '<label><input type="checkbox" name="special_times" value="1"'
        . ($calendarSettings['special_times'] ? ' checked' : '') . '> Besondere Zeiten anzeigen (Ostern, Advent, Weihnachten, Neujahr)</label></div>'
        . '<p class="calendar-settings-help">Weitere Zeiträume können unten ergänzt werden. Ein Sonderbild wird in den Tagen des Zeitraums angezeigt.</p>'
        . '<div class="calendar-period-grid">';
    foreach ($periodRows as $index => $period) {
        echo '<fieldset><legend>Besonderer Zeitraum ' . ($index + 1) . '</legend>'
            . '<label>Bezeichnung <input type="text" name="period_label[' . $index . ']" maxlength="120" value="'
            . h($period['label']) . '" placeholder="z. B. Sommerzeit"></label>'
            . '<div class="calendar-period-dates"><label>Von <input type="date" name="period_start[' . $index
            . ']" value="' . h($period['start']) . '"></label><label>Bis <input type="date" name="period_end[' . $index
            . ']" value="' . h($period['end']) . '"></label></div>'
            . '<label>Sonderbild <select name="period_media[' . $index . ']"><option value="">Kein Bild</option>';
        foreach ($availableMedia as $media) {
            if ((int) $media['can_cover'] !== 1) {
                continue;
            }
            echo '<option value="' . h($media['media_id']) . '"'
                . ($period['media_id'] === $media['media_id'] ? ' selected' : '') . '>'
                . h($media['title'] ?? $media['media_id']) . '</option>';
        }
        echo '</select></label></fieldset>';
    }
    echo '</div><div class="calendar-settings-actions"><button type="submit">Kalenderdarstellung speichern</button></div></form></details>';
    echo '<form class="calendar-display-controls" method="post" action="admin-calendar.php" data-calendar-display>'
        . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
        . '<input type="hidden" name="action" value="calendar-settings">'
        . '<input type="hidden" name="monat" value="' . h($month) . '">';
    foreach ($periodRows as $index => $period) {
        echo '<input type="hidden" name="period_label[' . $index . ']" value="' . h($period['label']) . '">'
            . '<input type="hidden" name="period_start[' . $index . ']" value="' . h($period['start']) . '">'
            . '<input type="hidden" name="period_end[' . $index . ']" value="' . h($period['end']) . '">'
            . '<input type="hidden" name="period_media[' . $index . ']" value="' . h($period['media_id']) . '">';
    }
    echo '<label><input type="checkbox" name="holidays" value="1"'
        . ($calendarSettings['holidays'] ? ' checked' : '') . '> Feiertage</label>'
        . '<label><input type="checkbox" name="special_times" value="1"'
        . ($calendarSettings['special_times'] ? ' checked' : '') . '> Besondere Zeiten</label>'
        . '</form>';
    if (($_GET['scheduled'] ?? null) === '1') {
        echo '<p role="status">Die gespeicherte Fassung wurde zur Veröffentlichung vorgemerkt.</p>';
    }
    if (($_GET['cancelled'] ?? null) === '1') {
        echo '<p role="status">Der Termin wurde zurückgenommen; die Fassung ist wieder ein Entwurf.</p>';
    }
    if ($error !== '') {
        echo '<p role="alert">' . h($error) . '</p>';
    }
    echo '<nav class="calendar-navigation" aria-label="Kalendermonat">';
    if ((int) $parts[1] > 1970 || $parts[2] !== '01') {
        echo '<a class="cms-secondary-action" href="admin-calendar.php?monat=' . h($start->modify('-1 month')->format('Y-m'))
            . '">← Vorheriger Monat</a>';
    }
    echo '<strong>' . h($months[(int) $parts[2] - 1] . ' ' . $parts[1]) . '</strong>';
    if ((int) $parts[1] < 9998 || $parts[2] !== '12') {
        echo '<a class="cms-secondary-action" href="admin-calendar.php?monat=' . h($end->format('Y-m')) . '">Nächster Monat →</a>';
    }
    echo '</nav>';
    if ($truncated) {
        echo '<p role="alert">Es werden nur die ersten 500 Termine dieses Monats angezeigt.</p>';
    } elseif ($entries === []) {
        echo '<p>Für diesen Monat sind keine Veröffentlichungstermine gespeichert.</p>';
    }
    echo '<div class="cms-calendar"><table><caption>' . h($months[(int) $parts[2] - 1] . ' ' . $parts[1])
        . '</caption><thead><tr>';
    foreach (['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'] as $weekday) {
        echo '<th scope="col">' . h($weekday) . '</th>';
    }
    echo '</tr></thead><tbody>';
    $cursor = $start->modify('-' . ((int) $start->format('N') - 1) . ' days');
    $last = $end->modify('-1 day');
    do {
        echo '<tr>';
        for ($i = 0; $i < 7; $i++) {
            if ($cursor < $start || $cursor > $last) {
                echo '<td></td>';
            } else {
                $key = $cursor->format('Y-m-d');
                echo '<td><time datetime="' . h($key) . '">' . h($cursor->format('j.')) . '</time>';
                if (isset($holidayEvents[$key])) {
                    echo '<span class="calendar-holiday">' . h($holidayEvents[$key]) . '</span>';
                }
                $shownSpecials = [];
                foreach ($specialEvents as $special) {
                    $specialStart = $special['start'] ?? '';
                    $specialEnd = $special['end'] ?? '';
                    if (!is_string($specialStart) || !is_string($specialEnd)
                        || $key < $specialStart || $key > $specialEnd) {
                        continue;
                    }
                    $label = trim((string) ($special['label'] ?? 'Besondere Zeit'));
                    if ($label === '' || isset($shownSpecials[$label])) {
                        continue;
                    }
                    $shownSpecials[$label] = true;
                    $segment = $key === $specialStart || $i === 0 ? 'calendar-period-bar--start'
                        : ($key === $specialEnd || $i === 6 ? 'calendar-period-bar--end' : 'calendar-period-bar--middle');
                    $showLabel = $key === $specialStart || $i === 0;
                    $mediaId = (string) ($special['media_id'] ?? '');
                    $fileId = $mediaId !== '' ? ($mediaFiles[$mediaId] ?? null) : null;
                    echo '<div class="calendar-period-bar ' . $segment . '" title="' . h($label) . '">';
                    if ($showLabel) {
                        if (is_string($fileId)) {
                            echo '<img src="media.php?id=' . rawurlencode($mediaId) . '&amp;file=' . rawurlencode($fileId)
                                . '" alt="" loading="lazy">';
                        }
                        echo '<span>' . h($label) . '</span>';
                    }
                    echo '</div>';
                }
                if (isset($days[$key])) {
                    echo '<ul>';
                    foreach ($days[$key] as [$date, $entry]) {
                        echo '<li><time datetime="' . h($entry['scheduled_at']) . '">'
                            . h($date->format('H:i')) . '</time> '
                            . '<a href="preview.php?inhalt=' . rawurlencode($entry['content_id'])
                            . '&amp;fassung=' . rawurlencode($entry['version_id']) . '">'
                            . h($entry['title']) . '</a> · ' . h($entry['language']) . ' · V'
                            . (int) $entry['version_no'] . ' · '
                            . h($names[$entry['created_by']] ?? 'Unbekannt');
                        if ($entry['field_warning']) {
                            echo '<p role="alert">Diese Fassung erfüllt die aktuellen Feldregeln nicht. '
                                . 'Sie wird trotzdem zum Termin veröffentlicht; Termin zurücknehmen und Fassung prüfen.</p>';
                        }
                        if ($date->getTimestamp() > time() + 60) {
                            echo '<form method="post" action="admin-calendar.php">'
                                . '<input type="hidden" name="csrf" value="' . h(csrfToken()) . '">'
                                . '<input type="hidden" name="action" value="cancel">'
                                . '<input type="hidden" name="monat" value="' . h($month) . '">'
                                . '<input type="hidden" name="content_id" value="' . h($entry['content_id']) . '">'
                                . '<input type="hidden" name="version_id" value="' . h($entry['version_id']) . '">'
                                . '<input type="hidden" name="scheduled_at" value="' . h($entry['scheduled_at']) . '">'
                                . '<label><input type="checkbox" name="confirm" value="1" required> Rücknahme bestätigen</label>'
                                . '<button type="submit">Termin zurücknehmen</button></form>';
                        }
                        echo '</li>';
                    }
                    echo '</ul>';
                }
                echo '</td>';
            }
            $cursor = $cursor->modify('+1 day');
        }
        echo '</tr>';
    } while ($cursor <= $last);
    echo '</tbody></table></div>';
    splitHtmlEnd('', true);
} catch (Throwable $error) {
    splitHttpError($error);
}
