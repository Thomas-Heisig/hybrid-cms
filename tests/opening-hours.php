<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/opening-hours.php';

use function HybridCms\OpeningHours\normalize;
use function HybridCms\OpeningHours\render;
use function HybridCms\OpeningHours\renderArchive;
use function HybridCms\OpeningHours\state;

function insist(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function rejects(array $settings, string $label): void
{
    try {
        normalize($settings);
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException($label);
}

$settings = [
    'timezone' => 'Europe/Berlin',
    'week' => [
        'mon' => [['08:00', '12:00'], ['14:00', '17:00']],
        'fri' => [['08:00', '12:00']],
        'sat' => [['23:30', '24:00']],
        'sun' => [['00:00', '00:30']],
    ],
    'closures' => [
        ['date' => '2026-12-28', 'reason' => 'Teamfortbildung <b>Milch & Brot</b>'],
    ],
    'notices' => [
        ['from' => '2026-12-21T11:00:00+01:00', 'until' => '2026-12-21T15:00:00+01:00',
            'text' => '<script>alert(1)</script> Ersatztermin'],
        ['from' => '2026-12-22T11:00:00+01:00', 'until' => '2026-12-22T15:00:00+01:00',
            'text' => 'Späterer Hinweis'],
    ],
];
$case = static fn(string $at): array => state($settings, new DateTimeImmutable($at));
$markup = static fn(string $at): string => render($settings, new DateTimeImmutable($at));
insist(normalize(normalize($settings)) === normalize($settings), 'Normalization must be idempotent and serializable.');
insist(!$case('2026-12-21T06:59:59Z')['open'], 'Before first interval must be closed.');
insist($case('2026-12-21T07:00:00Z')['open'], 'Opening minute is included.');
insist(!$case('2026-12-21T11:00:00Z')['open'], 'Lunch break starts exactly at noon.');
insist($case('2026-12-21T13:00:00Z')['open'], 'Afternoon reopens exactly at 14:00.');
insist(!$case('2026-12-21T16:00:00Z')['open'], 'Closing minute is excluded.');
insist($case('2026-12-21T09:59:59Z')['notices'] === [], 'Message must be absent before its public window.');
insist(count($case('2026-12-21T10:00:00Z')['notices']) === 1, 'Notice start is inclusive.');
insist($case('2026-12-21T14:00:00Z')['notices'] === [], 'Notice end is exclusive.');
insist(!$case('2026-12-28T07:00:00Z')['open'] && $case('2026-12-28T07:00:00Z')['today'] === [],
    'Dated holiday/closure must override the weekly plan entirely.');
insist($case('2026-12-27T23:15:00Z')['date'] === '2026-12-28' &&
    $case('2026-12-27T23:15:00Z')['closure'] !== null, 'Closures use the configured local date, never UTC date.');
$endDay = $case('2026-12-26T22:59:59Z');
$nextDay = $case('2026-12-26T23:00:00Z');
insist($endDay['open'] && $endDay['weekday'] === 'sat' && $nextDay['open'] && $nextDay['weekday'] === 'sun',
    'An interval ending at midnight does not carry over to the next day.');
insist($case('2026-06-22T06:00:00Z')['open'] && !$case('2026-06-22T05:59:59Z')['open'],
    'Use summer-time offsets for the weekly schedule.');

$active = $markup('2026-12-21T10:00:00Z');
insist(str_contains($active, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($active, '<script>'),
    'Treat notice text as text, never HTML.');
insist(str_contains($active, 'aria-current="date"') && str_contains($active, '08:00–12:00 Uhr, 14:00–17:00 Uhr'),
    'Visibly and accessibly show both weekly intervals and the current weekday.');
insist(!str_contains($active, 'Späterer Hinweis') && !str_contains($markup('2026-12-21T14:00:00Z'), 'Ersatztermin'),
    'Future and expired text must not appear in delivered HTML.');
$closed = $markup('2026-12-28T08:00:00Z');
insist(str_contains($closed, 'Heute geschlossen.') && str_contains($closed, '&lt;b&gt;Milch &amp; Brot&lt;/b&gt;'),
    'Show closure notice on its local date with safe text.');

foreach ([
    ['timezone' => '+01:00'],
    ['timezone' => 'Falsche/Zone'],
    ['week' => ['montag' => []]],
    ['week' => ['mon' => [['08:00', '26:00']]]],
    ['week' => ['mon' => [['24:00', '24:00']]]],
    ['week' => ['mon' => [['12:00', '13:00'], ['12:30', '13:15']]]],
    ['week' => ['mon' => [['12:00', '11:00']]]],
    ['week' => ['mon' => null]],
    ['closures' => [['date' => '2027-02-29']]],
    ['closures' => [['date' => '2026-12-21'], ['date' => '2026-12-21']]],
    ['notices' => [['from' => '2026-12-21T11:00:00', 'until' => '2026-12-21T12:00:00Z', 'text' => 'x']]],
    ['notices' => [['from' => '2026-12-21T11:61:00Z', 'until' => '2026-12-21T12:00:00Z', 'text' => 'x']]],
    ['notices' => [['from' => '2026-12-21T11:00:00Z', 'until' => '2026-12-21T10:00:00Z', 'text' => 'x']]],
    ['notices' => [['from' => '2026-12-21T10:00:00Z', 'until' => '2026-12-21T11:00:00Z', 'text' => ' ']]],
    ['code' => 'anything'],
] as $patch) {
    rejects(array_replace($settings, $patch), 'Invalid configuration was accepted: ' . json_encode($patch));
}
$dst = array_replace($settings, [
    'notices' => [['from' => '2026-10-25T02:10:00+02:00', 'until' => '2026-10-25T02:10:00+01:00',
        'text' => 'Zeitumstellung']],
]);
insist(state($dst, new DateTimeImmutable('2026-10-25T00:10:00Z'))['notices'] === ['Zeitumstellung'] &&
    state($dst, new DateTimeImmutable('2026-10-25T01:10:00Z'))['notices'] === [],
    'Repeated local clock labels must still use distinct instants for notice windows.');
$editorial = array_replace($settings, [
    'checked_at' => '2026-12-20',
    'directions' => "Beispielstraße\nMusterhaltestelle & <info>",
    'representation' => 'Öffentliche Vertretung',
]);
$editorialLive = render($editorial, new DateTimeImmutable('2026-12-21T10:00:00Z'));
insist(str_contains($editorialLive, '20.12.2026')
    && str_contains($editorialLive, 'Musterhaltestelle &amp; &lt;info&gt;')
    && str_contains($editorialLive, 'Öffentliche Vertretung')
    && str_contains($editorialLive, '28.12.2026'), 'Show escaped editorial details and planned closure.');
$editorialArchive = renderArchive($editorial);
insist(str_contains($editorialArchive, '20.12.2026') && str_contains($editorialArchive, 'Öffentliche Vertretung')
    && str_contains($editorialArchive, 'dazwischen geschlossen')
    && str_contains($editorialArchive, '<h2>Reguläre Öffnungszeiten</h2>')
    && str_contains($editorialArchive, 'Ortszeit (Europe/Berlin)')
    && substr_count($editorialArchive, '<dt>') === 7, 'Export stable editorial details and accessible split plan with timezone.');
foreach (['Jetzt geöffnet', 'Jetzt geschlossen', 'aria-current="date"', 'Ersatztermin', '28.12.2026'] as $dynamic) {
    insist(!str_contains($editorialArchive, $dynamic), 'Do not freeze dynamic status, notices, or closures.');
}
insist(str_contains($active, 'Stand der Prüfung:</strong> nicht angegeben'), 'Older blocks remain readable without metadata.');
foreach ([['checked_at' => '2026-02-29'], ['directions' => str_repeat('x', 2001)],
    ['representation' => []]] as $patch) {
    rejects(array_replace($settings, $patch), 'Reject malformed optional editorial details.');
}
echo "PASS opening hours: split intervals, midnight, DST, closure, timed notices, safe rendering and invalid fields\n";
