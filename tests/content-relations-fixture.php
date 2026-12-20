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
}

echo json_encode([
    'topic_a' => $topicA, 'topic_b' => $topicB,
    'source' => $sourceId, 'reference' => $referenceId, 'draft' => $draftId,
], JSON_THROW_ON_ERROR);
