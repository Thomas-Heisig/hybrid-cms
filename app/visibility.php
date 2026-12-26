<?php
declare(strict_types=1);

namespace HybridCms\Content;

require_once __DIR__ . '/editorial-workflow-schema.php';

/**
 * Public responses must use this predicate before projecting an item.
 *
 * @param array<string, mixed> $item
 */
function isPubliclyVisible(array $item, ?int $asOf = null): bool
{
    // Storage must still select the exact published revision before this test.
    return \HybridCms\EditorialWorkflowSchema\visiblePublishedSnapshot($item, $asOf ?? time());
}
