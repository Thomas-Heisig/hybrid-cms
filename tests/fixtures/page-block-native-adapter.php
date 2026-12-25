<?php
declare(strict_types=1);
namespace HybridCms\Site\PageBlocks;
/** Synthetic trusted installation adapter (never copied to a real installation). */
function values(string $name, mixed $raw): ?array
{
    return $name === 'content-filter' && $raw === ['version'=>'1'] ? $raw : null;
}
function render(string $name, array $fields): string
{
    return $name === 'content-filter' ? '<p>Native adapter fixture</p>' : '';
}
