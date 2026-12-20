<?php
declare(strict_types=1);

namespace HybridCms\Content;

require_once __DIR__ . '/storage.php';

/**
 * Resolve same-type edges in storage order and key the result by item ID.
 *
 * @return array<int, StructuredItem>
 */
function publishedRelationItems(\StarterStorage $store, int $id, RelationType $type, bool $incoming = false): array
{
    $items = [];
    $current = $store->structuredItem($id, true);
    if ($current === null) { return []; }
    foreach ($store->structuredRelations($id, $incoming, true) as $edge) {
        if ($edge->type !== $type) { continue; }
        $relatedId = $incoming ? $edge->sourceId : $edge->targetId;
        $item = $store->structuredItem($relatedId, true);
        if ($item !== null && ($incoming
            ? structuredRelationAllows($item->type, $type, $current->type)
            : structuredRelationAllows($current->type, $type, $item->type))) {
            $items[$item->id] = $item;
        }
    }
    return $items;
}

/**
 * Return published targets only; withdrawn and draft records remain available to editors.
 *
 * @return list<StructuredItem>
 */
function getRelated(int $id, RelationType|string $relationType): array
{
    $type = is_string($relationType) ? RelationType::tryFrom($relationType) : $relationType;
    if ($type === null) { throw new \InvalidArgumentException('Ungültiger Beziehungstyp.'); }
    $store = \starterStorage();
    $source = $store->structuredItem($id, true);
    if ($source === null) { return []; }

    $related = publishedRelationItems($store, $id, $type);
    if ($type === RelationType::relatedTo) {
        $related = array_replace($related, publishedRelationItems($store, $id, $type, true));
    }
    return array_values($related);
}

/** @param int|StructuredItem|array<string, mixed> $item */
function relationItemId(int|StructuredItem|array $item): int
{
    if ($item instanceof StructuredItem) { return $item->id; }
    if (is_array($item)) { return (int)($item['id'] ?? 0); }
    return $item;
}

/**
 * @param int|StructuredItem|array<string, mixed> $item
 * @return list<StructuredItem>
 */
function getTopicsFor(int|StructuredItem|array $item): array
{
    return getRelated(relationItemId($item), RelationType::belongsTo);
}

/**
 * @param int|StructuredItem|array<string, mixed> $topic
 * @return list<StructuredItem>
 */
function getItemsForTopic(int|StructuredItem|array $topic): array
{
    $id = relationItemId($topic);
    $store = \starterStorage();
    $item = $store->structuredItem($id, true);
    if ($item === null || $item->type !== StructuredType::topic) { return []; }

    return array_values(publishedRelationItems($store, $id, RelationType::belongsTo, true));
}

/**
 * Editor resolution deliberately includes withdrawn targets so relations remain explainable.
 *
 * @return list<array{relation:ContentRelation,item:?StructuredItem}>
 */
function getEditorRelations(int $id): array
{
    $store = \starterStorage();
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
    $store = \starterStorage();
    $source = $store->structuredItem($id, true);
    if ($source === null) { return []; }
    $references = [];
    foreach ($store->structuredRelations($id, false, true) as $edge) {
        $target = $store->structuredItem($edge->targetId, true);
        if ($target !== null && structuredRelationAllows($source->type, $edge->type, $target->type)) {
            $references[] = ['type' => $edge->type->value, 'target_id' => $edge->targetId];
        }
    }
    return $references;
}
