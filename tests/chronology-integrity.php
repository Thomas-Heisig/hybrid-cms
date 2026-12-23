<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/content-model.php';

use HybridCms\Content\ContentStatus;
use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use function HybridCms\Chronology\encode;
use function HybridCms\Chronology\parse;
use function HybridCms\Chronology\readable;
use function HybridCms\Chronology\validEventDate;
use function HybridCms\Chronology\eventDateYears;
use function HybridCms\Chronology\eventYearBounds;
use function HybridCms\Chronology\eventDateIncludesYear;
use function HybridCms\Chronology\isApproximateDate;
use function HybridCms\Chronology\publicEntries;
use function HybridCms\Chronology\renderStatusBadges;
use function HybridCms\Chronology\renderProvenance;

if (!function_exists('h')) {
    function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function checkChronology(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException($message);
    }
}

$valid = [
    '0860' => [860, 860],
    'um 850' => [850, 850],
    'um 0850' => [850, 850],
    'nach 1517' => [1518, null],
    'ab 2020' => [2020, null],
    'Frühjahr 2025' => [2025, 2025],
    'Sommer 2024' => [2024, 2024],
    'Herbst 2026' => [2026, 2026],
    '1920er-Jahre' => [1920, 1929],
    '17. Jahrhundert' => [1601, 1700],
    'im 13. Jahrhundert' => [1201, 1300],
    '1927/28' => [1927, 1928],
    '1618/1648' => [1618, 1648],
    '2024-02-29' => [2024, 2024],
    '2026-09' => [2026, 2026],
];
foreach ($valid as $literal => $years) {
    $literal = (string)$literal;
    checkChronology(validEventDate($literal) && eventDateYears($literal) === $years,
        'Datumsformat oder Jahresgrenze ungültig: ' . $literal);
    $roundTrip = parse(encode('Neutraler Ereignistext', ['kind'=>'event','event_date'=>$literal]));
    checkChronology($roundTrip['meta']['event_date'] === $literal, 'Datumspräzision verloren: ' . $literal);
}
foreach (['0000', 'um 0000', '2026-02-29', '2024-13', '2024-04-31', '1949/1848',
          '1999/00', 'nach 9999', '0000er-Jahre', '0. Jahrhundert', 'abc'] as $literal) {
    checkChronology(!validEventDate($literal) && eventDateYears($literal) === null,
        'Ungültiges Datum als Jahr interpretiert: ' . $literal);
    try {
        encode('Neutraler Ereignistext', ['kind'=>'event','event_date'=>$literal]);
        throw new LogicException('Ungültiger Chronologiewert akzeptiert: ' . $literal);
    } catch (InvalidArgumentException) {
    }
}
checkChronology(validEventDate('') && eventDateYears('') === null && !eventDateIncludesYear('', 0),
    'Ein undatierter Eintrag darf nicht in Jahr 0 erscheinen.');
checkChronology(eventYearBounds([['meta'=>['event_date'=>'']], ['meta'=>['event_date'=>'2000/2010']],
    ['meta'=>['event_date'=>'um 850']]]) === ['min'=>850,'max'=>2010], 'Falsche Grenzen des Jahresbereichs.');
checkChronology(eventYearBounds([['meta'=>['event_date'=>'']]]) === null, 'Undatierter Bestand hat keine Grenzen.');
checkChronology(eventDateIncludesYear('1618/1648', 1630)
    && !eventDateIncludesYear('1618/1648', 1649)
    && eventDateIncludesYear('nach 1517', 1518)
    && !eventDateIncludesYear('nach 1517', 1517)
    && eventDateIncludesYear('ab 2020', 2025)
    && !eventDateIncludesYear('ab 2020', 10000), 'Datumsbereich falsch gefiltert.');
checkChronology(isApproximateDate('um 850') && isApproximateDate('Frühjahr 2025')
    && isApproximateDate('17. Jahrhundert') && !isApproximateDate('1927/28')
    && !isApproximateDate('um 0000'), 'Datumshinweis fehlerhaft.');

$legacy = ":::cms11-chronology-v1\n"
    . '{"kind":"event","event_date":"1927/1928","verified_date":"2026-12-23","source":"Archiv"}'
    . "\n:::\nAlter Text";
checkChronology(parse($legacy)['meta']['verification'] === 'unreviewed',
    'Früheres Prüfdatum darf nicht automatisch als bestätigte Quelle gelten.');
checkChronology(encode('Nur Text', []) === 'Nur Text'
    && encode('Nur Text', ['verification'=>'unreviewed']) === 'Nur Text',
    'Das Standardfeld darf keinen leeren Chronologieblock erzeugen.');
$verified = encode('<Historisches Ereignis>', ['kind'=>'event','event_date'=>'um 850',
    'verification'=>'verified','source'=>'Archiv <script>','source_url'=>'https://example.org/quelle']);
$meta = parse($verified)['meta'];
checkChronology(str_contains(renderStatusBadges($meta), 'cms-chronology-status--verified')
    && str_contains(renderStatusBadges($meta), 'cms-chronology-status--approximate')
    && str_contains(renderStatusBadges(['event_date'=>'1927']), 'cms-chronology-status--unreviewed')
    && str_contains(renderStatusBadges(['verification'=>'invalid']), 'Noch nicht bewertet')
    && renderStatusBadges([]) === '', 'Statusausgabe oder lesbarer Altbestand defekt.');
$html = renderProvenance($meta);
checkChronology(str_contains($html, 'Archiv &lt;script&gt;')
    && !str_contains($html, '<script>') && str_contains($html, 'https://example.org/quelle'),
    'Quellenangabe nicht korrekt escaped.');
foreach ([['kind'=>'event','verification'=>'unknown'], ['kind'=>'event','source_url'=>'javascript:alert(1)']] as $invalid) {
    try {
        encode('Neutraler Text', $invalid);
        throw new LogicException('Unzulässige Prüf- oder Quellenangabe akzeptiert.');
    } catch (InvalidArgumentException) {
    }
}
checkChronology(readable(":::cms11-chronology-v1\n{}\n:::")['meta'] === [],
    'Defekter Block darf nicht als öffentliche Provenienz erscheinen.');

function sampleEvent(int $id, string $eventDate, string $status, ContentStatus $visibility = ContentStatus::published): StructuredItem
{
    $now = '2026-12-23T12:00:00+00:00';
    return new StructuredItem($id, StructuredType::chapter, $visibility, $now, $now,
        'probe-' . $id, 'Probe ' . $id, '', encode('Neutraler Text',
        ['kind'=>'event','event_date'=>$eventDate,'verification'=>$status]), 1);
}
$items = [
    sampleEvent(1, '1927/28', 'verified'),
    sampleEvent(2, 'nach 1517', 'verified'),
    sampleEvent(3, '1928', 'unverified'),
    sampleEvent(4, '', 'unreviewed'),
    sampleEvent(5, '2026', 'verified', ContentStatus::draft),
];
$ids = static fn(array $entries): array => array_map(static fn(array $entry): int => $entry['item']->id, $entries);
checkChronology($ids(publicEntries($items, '', '', 'event_asc')) === [2,1,3,4],
    'Historische Reihenfolge, Entwurfssperre oder undatierter Eintrag defekt.');
checkChronology($ids(publicEntries($items, '', '', 'event_desc', '', true, true)) === [1],
    'Filter muss nicht bestätigte und ungefähre Einträge ausblenden.');
checkChronology($ids(publicEntries($items, '', '', 'event_asc', '', true, false, 1928)) === [2,1,3],
    'Jahresfilter muss Bereichsgrenzen und offene Zeitangaben beachten.');
checkChronology($ids(publicEntries($items, 'Quellengeprüft', '', 'event_asc')) === [2,1],
    'Prüfstatus muss mit seiner sichtbaren Bezeichnung suchbar sein.');

$css = file_get_contents(__DIR__ . '/../public/assets/public.css');
foreach (['cms-chronology-statuses','cms-chronology-status--verified',
          'cms-chronology-status--unverified','cms-chronology-status--unreviewed',
          'cms-chronology-status--approximate'] as $selector) {
    checkChronology(is_string($css) && str_contains($css, '.' . $selector),
        'Öffentliche Statusgestaltung fehlt: ' . $selector);
}
echo "Chronology formats, verification, legacy compatibility, filtering and neutral styles passed\n";
