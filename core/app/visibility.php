<?php
declare(strict_types=1);

namespace HybridCms\Content;

/**
 * Public responses must use this predicate before projecting an item.
 *
 * @param array<string, mixed> $item
 */
function isPubliclyVisible(array $item): bool
{
    return ($item['status'] ?? null) === 'published';
}
