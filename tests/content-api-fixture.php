<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../app/starter.php';

$store = starterStorage();
if (($argv[1] ?? '') === 'withdraw') {
    $id = (int)($argv[2] ?? 0);
    $row = $store->editorPage($id);
    if ($row === null) { throw new RuntimeException('Synthetischer Beitrag fehlt.'); }
    $row['status'] = 'draft';
    $row['withdraw'] = true;
    $store->save($id, (int)$row['version'], $row);
    exit;
}
if (($argv[1] ?? '') === 'publish-date' || ($argv[1] ?? '') === 'clear-date') {
    $id = (int)($argv[2] ?? 0);
    $row = $store->editorPage($id);
    $before = $store->publicPage('beitrag');
    if ($row === null || $before === null) { throw new RuntimeException('Synthetischer Beitrag fehlt.'); }
    $row['status'] = 'published';
    if ($argv[1] === 'publish-date') {
        // Old client omitted metadata; the working revision keeps its own date.
        unset($row['editorial_publication_date']);
    } else {
        $row['editorial_publication_date'] = '';
    }
    $store->save($id, (int)$row['version'], $row);
    $after = $store->publicPage('beitrag');
    if ($after['published_at'] !== $before['published_at']) {
        throw new RuntimeException('Redaktionsdatum hat den Freigabezeitpunkt verändert.');
    }
    echo json_encode($after, JSON_THROW_ON_ERROR);
    exit;
}
$seed = static fn(string $slug, string $type, string $status = 'published'): int => $store->save(0, 0, [
    'type' => $type, 'slug' => $slug, 'status' => $status,
    'title' => 'Beispiel ' . $slug, 'excerpt' => 'Geprüfter & öffentlicher Kurztext',
    'body' => $status === 'published' ? 'OMIT_PUBLIC_BODY_SENTINEL' : 'DRAFT_BODY_SENTINEL',
] + ($slug === 'beitrag' ? ['editorial_publication_date'=>'1984-02-29'] : []));
$ids = [
    'draft' => $seed('entwurf-privat', 'post', 'draft'),
    'post' => $seed('beitrag', 'post'),
    'project' => $seed('projekt', 'project'),
    'page' => $seed('seite', 'page'),
    'more' => [],
];
for ($n = 0; $n < 52; $n++) { $ids['more'][] = $seed('seite-' . $n, 'page'); }
$editor = $store->editorPage($ids['post']);
$editor['status'] = 'draft';
$editor['editorial_publication_date'] = '1992-03-01';
$store->save($ids['post'], (int)$editor['version'], $editor);
$before = $store->editorPage($ids['post']);
try {
    $invalid = $before;
    $invalid['editorial_publication_date'] = '1993-02-29';
    $store->save($ids['post'], (int)$before['version'], $invalid);
    throw new LogicException('Ungültiges Datum wurde gespeichert.');
} catch (InvalidArgumentException) {}
if ($store->editorPage($ids['post']) !== $before) { throw new RuntimeException('Ungültiges Datum veränderte Arbeitsfassung.'); }
echo json_encode($ids, JSON_THROW_ON_ERROR);
