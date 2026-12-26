<?php
declare(strict_types=1);

namespace HybridCms\Restore;

require_once __DIR__ . '/versions.php';

function workingDraft(array $draft): array
{
    $snapshot = $draft['snapshot'] ?? $draft;
    return \HybridCms\Versions\normalizeSnapshot(is_array($snapshot) ? $snapshot : []);
}
