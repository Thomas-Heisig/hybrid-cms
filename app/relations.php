<?php
declare(strict_types=1);

namespace HybridCms\Content;

require_once __DIR__ . '/storage.php';

/**
 * Return published targets only; withdrawn and draft records remain available to editors.
 *
 * @return list<StructuredItem>
 */
function getRelated(int $id, RelationType|string $relationType): array
{
    $type = is_string($relationType) ? RelationType::tryFrom($relationType) : $relationType;
    if ($type === null) { throw new \InvalidArgumentException('Ungültiger Beziehungstyp.'); }
    $store = \starter_storage();
    $source = $store->structuredItem($id, true);
    if ($source === null) { return []; }

    $related = [];
    foreach ($store->structuredRelations($id) as $edge) {
        if ($edge->type !== $type) { continue; }
        $target = $store->structuredItem($edge->targetId, true);
        if ($target !== null) { $related[$target->id] = $target; }
    }
    if ($type === RelationType::relatedTo) {
        foreach ($store->structuredRelations($id, true) as $edge) {
            if ($edge->type !== $type) { continue; }
            $sourceItem = $store->structuredItem($edge->sourceId, true);
            if ($sourceItem !== null) { $related[$sourceItem->id] = $sourceItem; }
        }
    }
    return array_values($related);
}

/**
 * @param int|StructuredItem|array<string, mixed> $item
 * @return list<StructuredItem>
 */
function getTopicsFor(int|StructuredItem|array $item): array
{
    $id = $item instanceof StructuredItem ? $item->id : (is_array($item) ? (int)($item['id'] ?? 0) : $item);
    return getRelated($id, RelationType::belongsTo);
}

/**
 * @param int|StructuredItem|array<string, mixed> $topic
 * @return list<StructuredItem>
 */
function getItemsForTopic(int|StructuredItem|array $topic): array
{
    $id = $topic instanceof StructuredItem ? $topic->id : (is_array($topic) ? (int)($topic['id'] ?? 0) : $topic);
    $store = \starter_storage();
    $item = $store->structuredItem($id, true);
    if ($item === null || $item->type !== StructuredType::topic) { return []; }

    $items = [];
    foreach ($store->structuredRelations($id, true) as $edge) {
        if ($edge->type !== RelationType::belongsTo) { continue; }
        $related = $store->structuredItem($edge->sourceId, true);
        if ($related !== null) { $items[$related->id] = $related; }
    }
    return array_values($items);
}

/**
 * Editor resolution deliberately includes withdrawn targets so relations remain explainable.
 *
 * @return list<array{relation:ContentRelation,item:?StructuredItem}>
 */
function getEditorRelations(int $id): array
{
    $store = \starter_storage();
    $resolved = [];
    foreach ($store->structuredRelations($id) as $edge) {
        $resolved[] = ['relation' => $edge, 'item' => $store->structuredItem($edge->targetId, false)];
    }
    return $resolved;
}

/**
 * @return list<array{type:string,target_id:int}>
 */
function getPublicRelationReferences(int $id): array
{
    $store = \starter_storage();
    if ($store->structuredItem($id, true) === null) { return []; }
    $references = [];
    foreach ($store->structuredRelations($id) as $edge) {
        if ($store->structuredItem($edge->targetId, true) !== null) {
            $references[] = ['type' => $edge->type->value, 'target_id' => $edge->targetId];
        }
    }
    return $references;
}
