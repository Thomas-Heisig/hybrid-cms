<?php
declare(strict_types=1);

namespace HybridCms\PageBlocks;

require_once __DIR__ . '/bootstrap.php';
// Static demo and bounded core updates may intentionally omit this optional capability.
if (is_file(__DIR__ . '/page-block-provider.php')) {
    require_once __DIR__ . '/page-block-provider.php';
}
if (is_file(__DIR__ . '/opening-hours.php')) {
    require_once __DIR__ . '/opening-hours.php';
}

/** Native, reviewed code only. Editorial input never supplies paths or callables. */
const REGISTRY = [
    'faq' => ['label' => 'Frage und Antwort', 'fields' => ['frage' => 180, 'antwort' => 700]],
    'person' => ['label' => 'Historische Person', 'fields' => ['name' => 180, 'lebensdaten' => 120, 'text' => 1000, 'quelle' => 400]],
    'source-note' => ['label' => 'Quellenhinweis', 'fields' => ['beleg' => 400, 'hinweis' => 700]],
    'opening-hours' => ['label' => 'Öffnungszeiten und Hinweise'],
    'tool-link' => ['label' => 'Geprüfter Werkzeuglink'],
    'chronology-filter' => ['label' => 'Chronologie-Filter'],
    'content-filter' => ['label' => 'Inhaltsfilter'],
    'reusable' => ['label' => 'Wiederverwendbarer Baustein'],
];
const MAX_LINE_BYTES = 4096;

/** Registered by the deployment, never by a content field or imported backup. */
function tools(): array
{
    static $registered = null;
    if ($registered !== null) {
        return $registered;
    }
    $registered = [];
    $path = dirname(__DIR__) . '/config/tool-links.json';
    if (!is_file($path) || !is_readable($path)) {
        return $registered;
    }
    $json = file_get_contents($path, false, null, 0, 16385);
    if ($json === false || strlen($json) > 16384) {
        return $registered;
    }
    $config = json_decode($json, true, 6);
    if (!is_array($config) || array_is_list($config) || count($config) > 32) {
        return $registered;
    }
    foreach ($config as $id => $tool) {
        if (is_string($id) && preg_match('/\A[a-z][a-z0-9-]{0,31}\z/D', $id)
            && validTool($tool)) {
            $registered[$id] = $tool;
        }
    }
    return $registered;
}

function validTool(mixed $tool): bool
{
    if (!is_array($tool) || count($tool) !== 2 || !is_string($tool['label'] ?? null)
        || !is_string($tool['href'] ?? null)) {
        return false;
    }
    $label = $tool['label'];
    $href = $tool['href'];
    // Restrict the address to reviewed HTTPS or document-relative targets, optionally with an anchor.
    // No query parameters, traversal, credentials, protocol-relative URLs, or embedded scripts.
    return trim($label) !== '' && mb_strlen($label, 'UTF-8') <= 100
        && preg_match('/[\x00-\x1F\x7F]/u', $label) === 0
        && strlen($href) <= 400
        && preg_match('~\A(?:https://[a-zA-Z0-9-]+(?:\.[a-zA-Z0-9-]+)+/)?'
            . '(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9]+)?'
            . '(?:\#[a-zA-Z0-9_-]+)?\z~D', $href) === 1;
}

function toolOptions(): array
{
    return array_map(static fn(array $tool): string => $tool['label'], tools());
}

function renderToolLink(array $fields): string
{
    $tool = tools()[$fields['id']];
    return '<p class="cms-functional-block cms-functional-block--tool-link"><a href="'
        . \h($tool['href']) . '">' . \h($tool['label']) . '</a></p>';
}

/** Fixed installation adapter; no editorial input chooses a file or function. */
function nativeBlockAdapterAvailable(): bool
{
    $directory = __DIR__ . DIRECTORY_SEPARATOR . 'site';
    $path = $directory . DIRECTORY_SEPARATOR . 'page-blocks.php';
    if (!is_dir($directory) || is_link($directory) || !is_file($path) || is_link($path)) {
        return false;
    }
    require_once $path;
    return function_exists('HybridCms\Site\PageBlocks\values')
        && function_exists('HybridCms\Site\PageBlocks\render');
}

function canonicalBlockScopeActive(): bool
{
    return class_exists(PublicBlockScope::class, false) && PublicBlockScope::provider() !== null;
}

function providerBlockValues(string $name, mixed $raw): ?array
{
    // Do not fall back to another data authority if a canonical provider rejects a field.
    if (canonicalBlockScopeActive()) {
        return projectedBlockFields($name, $raw);
    }
    return nativeBlockAdapterAvailable() ? \HybridCms\Site\PageBlocks\values($name, $raw) : null;
}

function renderProviderBlock(string $name, array $fields): string
{
    if (canonicalBlockScopeActive()) {
        return renderProjectedBlock($name, $fields);
    }
    return nativeBlockAdapterAvailable() ? \HybridCms\Site\PageBlocks\render($name, $fields) : '';
}

function values(string $name, mixed $raw): ?array
{
    if (in_array($name, ['chronology-filter', 'content-filter', 'reusable'], true)) {
        return providerBlockValues($name, $raw);
    }
    if ($name === 'tool-link') {
        return is_array($raw) && count($raw) === 1 && is_string($raw['id'] ?? null)
            && isset(tools()[$raw['id']]) ? ['id' => $raw['id']] : null;
    }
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
        'person' => '<aside class="cms-reading-person"><h3>' . \h($fields['name'])
            . '</h3><p class="cms-reading-person-dates">' . \h($fields['lebensdaten'])
            . '</p><p>' . \h($fields['text']) . '</p><p class="cms-reading-source-note">Quelle: '
            . \inlineText($fields['quelle']) . '</p></aside>',
        'source-note' => '<aside class="cms-reading-source-note"><p><strong>Quellenhinweis:</strong> '
            . \inlineText($fields['beleg']) . '</p><p>' . \h($fields['hinweis']) . '</p></aside>',
        'faq' => '<details class="cms-functional-block cms-functional-block--faq"><summary>' .
            \h($fields['frage']) . '</summary><p>' . \h($fields['antwort']) . '</p></details>',
        'opening-hours' => getenv('CMS_STATIC_EXPORT') === '1'
            ? \HybridCms\OpeningHours\renderArchive($fields)
            : \HybridCms\OpeningHours\render($fields),
        'tool-link' => renderToolLink($fields),
        'chronology-filter', 'content-filter', 'reusable' => renderProviderBlock($name, $fields),
        default => '',
    };
}
