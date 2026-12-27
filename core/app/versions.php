<?php
declare(strict_types=1);

namespace HybridCms\Versions;

require_once __DIR__ . '/classic-topics.php';
require_once __DIR__ . '/classic-metadata.php';

function projectMetadata(array $row, array $snapshot): array
{
    return \HybridCms\ClassicMetadata\withEditorialDate(\HybridCms\ClassicTopics\withAssignment($row, $snapshot), $snapshot);
}

function normalizeSnapshot(array $snapshot): array
{
    return projectMetadata([
        'title' => (string)($snapshot['title'] ?? ''),
        'slug' => (string)($snapshot['slug'] ?? ''),
        'excerpt' => (string)($snapshot['excerpt'] ?? ''),
        'body' => (string)($snapshot['body'] ?? ''),
        'type' => (string)($snapshot['type'] ?? 'page'),
        'status' => (string)($snapshot['status'] ?? 'draft'),
        'body_format' => (string)($snapshot['body_format'] ?? 'plain'),
        'relations' => is_array($snapshot['relations'] ?? null) ? $snapshot['relations'] : [],
    ], $snapshot);
}

function decodeSnapshot(array $version): array
{
    $raw = $version['snapshot'] ?? null;
    if (is_string($raw)) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $raw = $decoded;
        }
    }
    return normalizeSnapshot(is_array($raw) ? $raw : []);
}
