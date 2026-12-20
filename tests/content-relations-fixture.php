<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../app/storage.php';

$store = starter_storage();
if (($argv[1] ?? '') === 'legacy') {
    $legacyId = $store->save(0, 0, [
        'type' => 'page', 'status' => 'published', 'slug' => 'legacy-cms03-check',
        'title' => 'Legacy fixture', 'excerpt' => 'Legacy summary', 'body' => 'Legacy content',
    ]);
    echo json_encode(['legacy' => $legacyId], JSON_THROW_ON_ERROR);
    exit;
}
$topicA = $store->saveStructuredItem(0, 0, [
    'type' => 'topic', 'status' => 'published', 'slug' => 'theme-one',
    'title' => 'Synthetic topic one', 'summary' => 'Topic summary one', 'body' => '',
], []);
$topicB = $store->saveStructuredItem(0, 0, [
    'type' => 'topic', 'status' => 'published', 'slug' => 'theme-two',
    'title' => 'Synthetic topic two', 'summary' => 'Topic summary two', 'body' => '',
], []);
$sourceId = $store->saveStructuredItem(0, 0, [
    'type' => 'source', 'status' => 'published', 'slug' => 'withdrawn-source',
    'title' => 'WITHDRAWN_CMS03_MARKER', 'summary' => 'Source summary', 'body' => '',
], []);
$referenceId = $store->saveStructuredItem(0, 0, [
    'type' => 'reference', 'status' => 'published', 'slug' => 'shared-reference',
    'title' => 'Shared reference fixture', 'summary' => 'A single related record', 'body' => 'Reference body',
], ['belongsTo' => [$topicA, $topicB], 'cites' => [$sourceId]]);
$store->saveStructuredItem($sourceId, 1, [
    'type' => 'source', 'status' => 'withdrawn', 'slug' => 'withdrawn-source',
    'title' => 'WITHDRAWN_CMS03_MARKER', 'summary' => 'Source summary', 'body' => '',
], []);
$draftId = $store->saveStructuredItem(0, 0, [
    'type' => 'service', 'status' => 'draft', 'slug' => 'private-service',
    'title' => 'DRAFT_CMS03_MARKER', 'summary' => 'Private summary', 'body' => '',
], []);

echo json_encode([
    'topic_a' => $topicA, 'topic_b' => $topicB,
    'source' => $sourceId, 'reference' => $referenceId, 'draft' => $draftId,
], JSON_THROW_ON_ERROR);
