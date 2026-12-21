<?php
declare(strict_types=1);

namespace HybridCms\PageBlocks;

require_once __DIR__ . '/bootstrap.php';
if (is_file(__DIR__ . '/opening-hours.php')) {
    require_once __DIR__ . '/opening-hours.php';
}

/** Native, reviewed code only. Editorial input never supplies paths or callables. */
const REGISTRY = [
    'faq' => ['label' => 'Frage und Antwort', 'fields' => ['frage' => 180, 'antwort' => 700]],
    'opening-hours' => ['label' => 'Öffnungszeiten und Hinweise'],
];
const MAX_LINE_BYTES = 4096;

function values(string $name, mixed $raw): ?array
{
    if ($name === 'opening-hours') {
        if (!function_exists('HybridCms\\OpeningHours\\normalize') || !is_array($raw) || array_is_list($raw)) { return null; }
        try {
            \HybridCms\OpeningHours\normalize($raw);
            return $raw;
        } catch (\InvalidArgumentException $invalid) {
            return null;
        }
    }
    $fields = REGISTRY[$name]['fields'] ?? null;
    if ($fields === null || !is_array($raw) || array_is_list($raw) ||
        count($raw) !== count($fields) || array_diff_key($raw, $fields) !== []) {
        return null;
    }
    $result = [];
    foreach ($fields as $key => $limit) {
        $value = $raw[$key] ?? null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') ||
            preg_match('/[\x00-\x1F\x7F]/u', $value) !== 0 ||
            trim($value) === '' || mb_strlen($value, 'UTF-8') > $limit) {
            return null;
        }
        $result[$key] = trim($value);
    }
    return $result;
}

/** null is ordinary text; an invalid recognized block is never interpreted as markup. */
function parseLine(string $line): ?array
{
    $line = trim($line);
    if (!preg_match('/\A:::block(?:[ \t]|\z)/D', $line)) {
        return null;
    }
    $invalid = ['kind' => 'invalid-functional-block'];
    if (strlen($line) > MAX_LINE_BYTES ||
        !preg_match('/\A:::block[ \t]+([a-z][a-z0-9-]{0,31})[ \t]+(\{.*\})\z/D', $line, $match)) {
        return $invalid;
    }
    try {
        $data = json_decode($match[2], true, 8, JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        return $invalid;
    }
    $fields = values($match[1], $data);
    return $fields === null
        ? $invalid
        : ['kind' => 'functional-block', 'name' => $match[1], 'fields' => $fields];
}

function render(string $name, array $raw): string
{
    $fields = values($name, $raw);
    if ($fields === null) {
        return '';
    }
    return match ($name) {
        'faq' => '<details class="cms-functional-block cms-functional-block--faq"><summary>' .
            \h($fields['frage']) . '</summary><p>' . \h($fields['antwort']) . '</p></details>',
        'opening-hours' => \HybridCms\OpeningHours\render($fields),
        default => '',
    };
}
