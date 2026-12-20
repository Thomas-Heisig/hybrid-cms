<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../app/starter.php';

$store = starter_storage();
if (($argv[1] ?? '') === 'withdraw') {
    $id = (int)($argv[2] ?? 0);
    $row = $store->editorPage($id);
    if ($row === null) { throw new RuntimeException('Synthetischer Beitrag fehlt.'); }
    $row['status'] = 'draft';
    $row['withdraw'] = true;
    $store->save($id, (int)$row['version'], $row);
    exit;
}
$seed = static fn(string $slug, string $type, string $status = 'published'): int => $store->save(0, 0, [
    'type' => $type, 'slug' => $slug, 'status' => $status,
    'title' => 'Beispiel ' . $slug, 'excerpt' => 'Geprüfter & öffentlicher Kurztext',
    'body' => $status === 'published' ? 'OMIT_PUBLIC_BODY_SENTINEL' : 'DRAFT_BODY_SENTINEL',
]);
$ids = [
    'draft' => $seed('entwurf-privat', 'post', 'draft'),
    'post' => $seed('beitrag', 'post'),
    'project' => $seed('projekt', 'project'),
    'page' => $seed('seite', 'page'),
    'more' => [],
];
for ($n = 0; $n < 52; $n++) { $ids['more'][] = $seed('seite-' . $n, 'page'); }
echo json_encode($ids, JSON_THROW_ON_ERROR);
