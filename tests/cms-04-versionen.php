<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/diff.php';
require_once dirname(__DIR__) . '/app/versions.php';

function checkCms04(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL CMS-04: {$message}\n");
        exit(1);
    }
}

$before = [
    'id' => 10,
    'title' => 'Alt',
    'slug' => 'beispiel',
    'excerpt' => 'Kurz',
    'body' => "Eine Zeile\nAlte Zeile",
    'type' => 'post',
    'status' => 'published',
    'body_format' => 'plain',
];
$after = [
    'id' => 11,
    'title' => 'Neu',
    'slug' => 'beispiel',
    'excerpt' => 'Kurz',
    'body' => "Eine Zeile\nNeue Zeile",
    'type' => 'post',
    'status' => 'draft',
    'body_format' => 'structured',
];

$diff = \HybridCms\Diff\diffVersions($before, $after);
checkCms04(isset($diff['changes']['title']) && isset($diff['changes']['body']), 'Der strukturierte Diff enthält erwartete Feldänderungen.');
checkCms04(!isset($diff['changes']['slug']),
    'Ein unveränderter Slug wurde fälschlich als Änderung erkannt.');
checkCms04(\HybridCms\Versions\normalizeSnapshot(['title' => 'X'])['body_format'] === 'plain',
    'Der Snapshot-Normalizer setzt sichere Standardwerte.');
checkCms04(\HybridCms\Diff\changeSummary($before, $before) === 'Inhalt unverändert gespeichert',
    'Ein unveränderter Speicher erhält einen neutralen Änderungstext.');

$assigned = $before + ['classic_parent_pages' => [3, 5]];
checkCms04(\HybridCms\Versions\normalizeSnapshot($assigned)['classic_parent_pages'] === [3, 5],
    'Die Seitenzuordnung bleibt in Fassungen erhalten.');
checkCms04(isset(\HybridCms\Diff\diffVersions($before, $assigned)['changes']['classic_parent_pages']),
    'Änderungen an der Seitenzuordnung erscheinen im Fassungsvergleich.');

$dated = $before + ['editorial_publication_date'=>'1984-02-29'];
checkCms04(\HybridCms\Versions\normalizeSnapshot($dated)['editorial_publication_date'] === '1984-02-29',
    'Das redaktionelle Datum bleibt in der Fassung.');
checkCms04(\HybridCms\Diff\diffVersions($before, $dated)['changes']['editorial_publication_date']['after'] === '1984-02-29',
    'Datumsänderungen erscheinen im Fassungsvergleich.');
checkCms04(\HybridCms\ClassicMetadata\submitted([], $dated) === ['editorial_publication_date'=>'1984-02-29'],
    'Alte Formulare behalten das redaktionelle Datum.');
checkCms04(\HybridCms\ClassicMetadata\submitted(['editorial_publication_date'=>''], $dated) === ['editorial_publication_date'=>''],
    'Ein Datum kann ausdrücklich entfernt werden.');
checkCms04(\HybridCms\ClassicMetadata\submitted(['editorial_publication_date'=>''], []) === [],
    'Leere neue Eingaben erfinden kein Datum.');
foreach (['1983-02-29','1984-13-01','1984-2-29','0000-01-01', ['1984-02-29'], 19840229] as $invalidDate) {
    try {
        \HybridCms\Versions\normalizeSnapshot(['editorial_publication_date'=>$invalidDate]);
        throw new LogicException('Ungültiges Datum akzeptiert.');
    } catch (InvalidArgumentException) {}
}
fwrite(STDOUT, "PASS CMS-04: structured diff and snapshot normalization\n");
