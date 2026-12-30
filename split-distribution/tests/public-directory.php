<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-public-directory.php';

function directoryCheck(bool $ok, string $error): void
{
    if (!$ok) throw new RuntimeException($error);
}

$rows = [];
for ($i=6150; $i>=1; --$i) {
    $rows[] = ['content_id'=>str_pad(dechex($i), 32, '0', STR_PAD_LEFT),
        'role_key'=>'mineral', 'title'=>sprintf('Mineral %04d', $i),
        'slug'=>'mineral-'.$i, 'summary'=>$i % 7 === 0 ? 'Filter probe' : ''];
}
$first = splitPublicDirectoryWindow($rows, []);
directoryCheck($first['total']===6150 && count($first['items'])===24 &&
    $first['items'][0]['title']==='Mineral 0001' && $first['last']===257, 'Large directory first page');
$seen = [];
for ($i=1; $i<=$first['last']; ++$i) {
    $window = splitPublicDirectoryWindow($rows, ['page'=>(string) $i]);
    foreach ($window['items'] as $entry) {
        directoryCheck(!isset($seen[$entry['content_id']]), 'Duplicate across pages');
        $seen[$entry['content_id']] = true;
    }
}
directoryCheck(count($seen)===6150, 'Catalog rows lost');
$last = splitPublicDirectoryWindow($rows, ['page'=>'99999']);
directoryCheck(count($last['items'])===6 && $last['items'][5]['title']==='Mineral 6150', 'Last page');
$desc = splitPublicDirectoryWindow($rows, ['sort'=>'title_desc']);
directoryCheck($desc['items'][0]['title']==='Mineral 6150', 'Descending order');
$filtered = splitPublicDirectoryWindow($rows, ['q'=>'FILTER PROBE', 'sort'=>'title', 'page'=>'2']);
directoryCheck($filtered['total']===878 && $filtered['page']===2 &&
    $filtered['items'][0]['title']==='Mineral 0175', 'Case-insensitive filter before paging');
$none = splitPublicDirectoryWindow($rows, ['q'=>'Missing term']);
directoryCheck($none['total']===0 && $none['items']===[], 'Empty filter');
$raw = splitPublicDirectoryWindow($rows, ['sort'=>'recent']);
directoryCheck($raw['items'][0]['title']==='Mineral 6150', 'Established projection order');
$events = array_map(static fn(array $row): array => array_replace($row,['role_key'=>'chronology']),$rows);
$chronology = splitPublicDirectoryWindow($events,['sort'=>'chronology_desc'],true);
directoryCheck($chronology['items'][0]['title']==='Mineral 6150', 'Chronology event order unchanged');
$url = splitPublicDirectoryHref(['seite'=>'mineralien','sprache'=>'de-DE','token'=>'private',
    'preview'=>'private','vorgeschichte'=>'1'],2,'Probe & Feld','title');
directoryCheck($url==='index.php?seite=mineralien&sprache=de-DE&vorgeschichte=1&q=Probe%20%26%20Feld&sort=title&page=2',
    'Route/language/filter preserved, private inputs excluded');
foreach ([['page'=>'0'],['page'=>'999999'],['page'=>'02'],['page'=>['2']],['page'=>'<script>'],['sort'=>'unexpected'],['sort'=>['title']],['q'=>str_repeat('x',129)],['q'=>['x']],['q'=>'x'.chr(0).'y'],['q'=>chr(255)]] as $bad) {
    try {
        splitPublicDirectoryWindow($rows,$bad);
        throw new RuntimeException('Invalid input accepted');
    } catch (InvalidArgumentException $expected) {}
}
echo "6,150 records: all pages, exact coverage, sort/filter and route/locale preservation passed.\n";
