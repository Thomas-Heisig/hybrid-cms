<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../app/relations.php';

use HybridCms\Content\ContentRelation;
use HybridCms\Content\RelationType;
use HybridCms\Content\StructuredItem;
use function HybridCms\Content\getItemsForTopic;
use function HybridCms\Content\getRelated;
use function HybridCms\Content\getTopicsFor;
use function HybridCms\Content\normalizeRelations;

function requireRelationFixture(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException($message);
    }
}

function requireInvalidRelationFixture(array $relations, int $source = 0): void
{
    try {
        normalizeRelations($relations, $source);
    } catch (InvalidArgumentException) {
        return;
    }
    throw new LogicException('Invalid relation input was accepted.');
}

$store = starterStorage();
if (($argv[1] ?? '') === 'legacy') {
    $legacyId = $store->save(0, 0, [
        'type' => 'page', 'status' => 'published', 'slug' => 'legacy-cms03-check',
        'title' => 'Legacy fixture', 'excerpt' => 'Legacy summary', 'body' => 'Legacy content',
    ]);
    echo json_encode(['legacy' => $legacyId], JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === 'backup-private-edit') {
    $id = (int)$argv[2];
    $version = $store->structuredItem($id, false)->version;
    // Retain three working edges but replace one topic relationship.
    $store->saveStructuredItem($id, $version, [
        'slug'=>'shared-reference', 'title'=>'Private reassignment', 'summary'=>'',
        'body'=>'STRUCTURED_WORKING_BACKUP_MARKER', 'type'=>'reference', 'status'=>'draft',
        'image'=>'assets/images/backup-draft.jpg', 'target'=>'https://example.test/backup-draft',
    ], ['belongsTo'=>[(int)$argv[3]], 'cites'=>[(int)$argv[4]], 'relatedTo'=>[(int)$argv[5]]]);
    exit;
}
if (($argv[1] ?? '') === 'version-step') {
    $id = (int)$argv[2];
    $topic = (int)$argv[3];
    $version = $store->structuredItem($id, false)->version;
    $fields = ['slug'=>'shared-reference', 'summary'=>'New summary', 'title'=>'VISIBLE_SNAPSHOT_C',
        'body'=>'PUBLIC_C_BODY', 'type'=>'reference', 'status'=>'draft',
        'image'=>'assets/images/new-snapshot.jpg', 'target'=>'https://example.test/new'];
    switch ($argv[4]) {
        case 'draft':
            $store->saveStructuredItem($id, $version, $fields, ['belongsTo'=>[$topic]]);
            $store->saveStructuredItem($id, $version + 1, array_replace($fields, [
                'title'=>'PRIVATE_SNAPSHOT_B','body'=>'PRIVATE_B_BODY',
                'image'=>'assets/images/private-snapshot.jpg', 'target'=>'https://example.test/private',
            ]), []);
            $history = $store->listStructuredVersions($id);
            requireRelationFixture(count($history) === 3 && $history[2]['published'] && !$history[0]['published'],
                'Expected three distinct structured revisions and a pinned original');
            try {
                $store->saveStructuredItem($id, $version, $fields, []);
                throw new LogicException('Stale save accepted');
            } catch (StorageValidationException) {}
            $stale = $store->restoreStructuredAsDraft($id, $history[1]['id'], $version);
            requireRelationFixture($stale['conflict'] && !$stale['draft_created'], 'Stale restore accepted');
            $restored = $store->restoreStructuredAsDraft($id, $history[1]['id'], $version + 2);
            requireRelationFixture($restored['draft_created'] && !$restored['conflict'], 'Could not restore historic draft');
            requireRelationFixture($store->structuredItem($id, false)->title === 'VISIBLE_SNAPSHOT_C' &&
                $store->listStructuredVersions($id)[0]['snapshot']['relations'][0]['target_id'] === $topic,
                'Restore did not restore data and relationship together');
            break;
        case 'publish':
            $store->saveStructuredItem($id, $version, array_replace($fields, ['status'=>'published']), ['belongsTo'=>[$topic]]);
            break;
        case 'withdraw':
            $store->saveStructuredItem($id, $version, ['status'=>'withdrawn','title'=>'IGNORED_WITHDRAWAL'],
                ['invalid relation'=>[9999]]);
            requireRelationFixture($store->structuredItem($id, false)->title === 'VISIBLE_SNAPSHOT_C' &&
                $store->structuredRelations($id)[0]->targetId === $topic, 'Withdrawal changed working data or edges');
            break;
        default:
            throw new LogicException('Unknown lifecycle stage');
    }
    exit;
}
foreach ([
    static fn() => StructuredItem::fromRow(['type' => 'unknown', 'status' => 'draft']),
    static fn() => StructuredItem::fromRow(['type' => 'topic', 'status' => 'unknown']),
    static fn() => ContentRelation::fromRow(['relation_type' => 'unknown']),
] as $factory) {
    try {
        $factory();
        throw new LogicException('Invalid persisted fixture value was accepted.');
    } catch (UnexpectedValueException) {
        // Persisted records and editor input carry different exception types.
    }
}
foreach ([
    [1 => [2]], ['unknown' => [2]], ['cites' => 2], ['cites' => [2 => 2]],
    ['cites' => [true]], ['cites' => [2.0]], ['cites' => ['+2']], ['cites' => [0]],
    ['cites' => range(1, 251)],
] as $badInput) {
    requireInvalidRelationFixture($badInput);
}
requireInvalidRelationFixture(['relatedTo' => [17]], 17);
$normalized = normalizeRelations(['relatedTo' => [2, '02', '3', 2], 'cites' => [2]], 1);
requireRelationFixture(array_column($normalized, 'targetId') === [2, 3, 2] &&
    array_column($normalized, 'type') === [RelationType::relatedTo, RelationType::relatedTo, RelationType::cites],
    'Relation validation must preserve insertion order and deduplicate only within a type.');
requireRelationFixture(count(normalizeRelations(['relatedTo' => range(1, 250)], 0)) === 250, 'Exactly 250 unique edges are valid.');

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
    'title' => 'WITHDRAWN_CMS03_MARKER', 'summary' => 'Source summary', 'body' => '', 'image'=>'assets/images/withdrawn.jpg',
], []);
$referenceId = $store->saveStructuredItem(0, 0, [
    'type' => 'reference', 'status' => 'published', 'slug' => 'shared-reference',
    'title' => 'Shared reference fixture', 'summary' => 'A single related record', 'body' => 'Reference body',
    'image' => 'assets/images/reference.jpg',
], ['belongsTo' => [$topicA, $topicB], 'cites' => [$sourceId]]);
$store->saveStructuredItem($sourceId, 1, [
    'type' => 'source', 'status' => 'withdrawn', 'slug' => 'withdrawn-source',
    'title' => 'WITHDRAWN_CMS03_MARKER', 'summary' => 'Source summary', 'body' => '',
], []);
$draftId = $store->saveStructuredItem(0, 0, [
    'type' => 'service', 'status' => 'draft', 'slug' => 'private-service',
    'title' => 'DRAFT_CMS03_MARKER', 'summary' => 'Private summary', 'body' => '', 'image'=>'assets/images/draft.jpg',
], []);

// The backup suite uses the base fixture and its exact row counts.
if (($argv[1] ?? '') === 'relation-contract') {
    $primary = [
        'type' => 'project', 'status' => 'published', 'slug' => 'related-primary',
        'title' => 'Primary relation fixture', 'summary' => '', 'body' => '',
    ];
    $primaryId = $store->saveStructuredItem(0, 0, $primary, []);
    $bothWaysId = $store->saveStructuredItem(0, 0, [
        'type' => 'project', 'status' => 'published', 'slug' => 'related-both-ways',
        'title' => 'Mutual relation fixture', 'summary' => '', 'body' => '',
    ], ['relatedTo' => [$primaryId]]);
    $incomingId = $store->saveStructuredItem(0, 0, [
        'type' => 'project', 'status' => 'published', 'slug' => 'related-incoming',
        'title' => 'Incoming relation fixture', 'summary' => '', 'body' => '',
    ], ['relatedTo' => [$primaryId]]);
    $store->saveStructuredItem($primaryId, 1, $primary, [
        'relatedTo' => [$bothWaysId, $draftId, $sourceId],
    ]);
    requireRelationFixture(array_column(getRelated($primaryId, 'relatedTo'), 'id') === [$bothWaysId, $incomingId],
        'Bidirectional relations keep outgoing order, add incoming matches and skip private records and duplicates.');
    requireRelationFixture(getRelated($draftId, RelationType::relatedTo) === [], 'A hidden source has no public relations.');
    requireRelationFixture(getRelated($topicA, RelationType::belongsTo) === [], 'Non-symmetric relations do not expose incoming edges.');
    $reference = $store->structuredItem($referenceId, true);
    requireRelationFixture($reference !== null, 'Expected a public fixture reference.');
    foreach ([$reference, $referenceId, ['id' => (string)$referenceId]] as $input) {
        requireRelationFixture(array_column(getTopicsFor($input), 'id') === [$topicA, $topicB], 'Expected both published topics.');
    }
    $topic = $store->structuredItem($topicA, true);
    requireRelationFixture($topic !== null, 'Expected a public fixture topic.');
    foreach ([$topic, $topicA, ['id' => (string)$topicA]] as $input) {
        requireRelationFixture(array_column(getItemsForTopic($input), 'id') === [$referenceId], 'Expected only the published item.');
    }
    $privateTopic = $store->saveStructuredItem(0, 0, [
        'type'=>'topic', 'status'=>'draft', 'slug'=>'private-topic', 'title'=>'PRIVATE_TOPIC_MARKER',
        'summary'=>'', 'body'=>'',
    ], []);
    $store->saveStructuredItem($primaryId, 2, $primary, [
        'relatedTo'=>[$bothWaysId, $draftId, $sourceId], 'belongsTo'=>[$privateTopic],
    ]);
    $store->saveStructuredItem(0, 0, [
        'type'=>'project', 'status'=>'published', 'slug'=>'external-card', 'title'=>'External card',
        'summary'=>'', 'body'=>'', 'target'=>'https://example.test/path?one=1&two=2',
    ], ['belongsTo'=>[$topicA]]);
    $store->saveStructuredItem(0, 0, [
        'type'=>'project', 'status'=>'published', 'slug'=>'internal-card', 'title'=>'Internal card',
        'summary'=>'', 'body'=>'', 'target'=>'shared-reference',
    ], ['belongsTo'=>[$topicB]]);
    foreach (['javascript:alert(1)', '//example.test', 'https://user@example.test/', str_repeat('a', 101)] as $badTarget) {
        try {
            \HybridCms\Content\normalizeStructuredInput([
                'type'=>'project', 'status'=>'draft', 'slug'=>'invalid-target', 'title'=>'Invalid',
                'summary'=>'', 'body'=>'', 'target'=>$badTarget,
            ]);
            throw new LogicException('Invalid target accepted');
        } catch (InvalidArgumentException) {}
    }
    try {
        \HybridCms\Content\normalizeStructuredInput([
            'type'=>'project', 'status'=>'draft', 'slug'=>'invalid-image', 'title'=>'Invalid',
            'summary'=>'', 'body'=>'', 'image'=>'../private.jpg',
        ]);
        throw new LogicException('Invalid image accepted');
    } catch (InvalidArgumentException) {}
}

echo json_encode([
    'topic_a' => $topicA, 'topic_b' => $topicB,
    'source' => $sourceId, 'reference' => $referenceId, 'draft' => $draftId,
], JSON_THROW_ON_ERROR);
