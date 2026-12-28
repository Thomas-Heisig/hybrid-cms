<?php
declare(strict_types=1);

namespace HybridCms\PageBlocks;

require_once __DIR__ . '/bootstrap.php';
if (is_file(__DIR__ . '/opening-hours.php')) {
    require_once __DIR__ . '/opening-hours.php';
}

/** Native, reviewed code only. Editorial input never supplies paths or callables. */
const REGISTRY = [
    'media-transcript' => ['label' => 'Medien-Textalternative', 'fields' => ['medium' => 180, 'text' => 3000]],
    'faq' => ['label' => 'Frage und Antwort', 'fields' => ['frage' => 180, 'antwort' => 700]],
    'person' => ['label' => 'Historische Person', 'fields' => ['name' => 180, 'lebensdaten' => 120, 'text' => 1000, 'quelle' => 400]],
    'source-note' => ['label' => 'Quellenhinweis', 'fields' => ['beleg' => 400, 'hinweis' => 700]],
    'opening-hours' => ['label' => 'Öffnungszeiten und Hinweise'],
    'tool-link' => ['label' => 'Geprüfter Werkzeuglink'],
    'cta' => ['label' => 'Handlungsaufruf'],
    'teaser' => ['label' => 'Manuelle Teaserkarten'],
    'related' => ['label' => 'Weiterlesen / Verwandte Inhalte'],
    'gallery' => ['label' => 'Bildergalerie'],
    'content-list' => ['label' => 'Dynamische Inhaltsliste'],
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
    $path = \starterPrivateConfigFile('tool-links.json');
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

/** Typed content references. Never accept arbitrary URLs, executable expressions or markup. */
const CONTENT_LIST_ROLES = ['page','post','project','topic','place','person','service','collection','chapter'];
const CONTENT_LIST_SORTS = ['published_desc','published_asc','title_asc','title_desc'];
const CONTENT_LIST_LIMIT = 12;

function contentId(mixed $id): bool
{
    return is_string($id) && $id!==str_repeat('0',32) && preg_match('/\A[a-f0-9]{32}\z/D',$id)===1;
}
function blockText(mixed $value,int $max):?string
{
    return is_string($value)&&mb_check_encoding($value,'UTF-8')&&preg_match('/[\x00-\x1F\x7F]/u',$value)===0&&trim($value)!==''&&mb_strlen($value,'UTF-8')<=$max ? trim($value):null;
}
function contentBlockValues(string $name,mixed $raw):?array
{
    if(!is_array($raw)||array_is_list($raw))return null;
    if($name==='cta'){
        if(count($raw)!==2||!contentId($raw['content_id']??null)||($label=blockText($raw['label']??null,120))===null)return null;
        return ['label'=>$label,'content_id'=>$raw['content_id']];
    }
    if($name==='related'&&($raw['mode']??null)==='auto'){
        $title=blockText($raw['title']??null,180);$source=$raw['source_id']??null;$limit=$raw['limit']??null;
        if(count($raw)!==4||$title===null||!contentId($source)||!is_int($limit)||$limit<1||$limit>CONTENT_LIST_LIMIT)return null;
        return ['title'=>$title,'mode'=>'auto','source_id'=>$source,'limit'=>$limit];
    }
    if(in_array($name,['teaser','related','gallery'],true)){
        $ids=$raw['ids']??null;$title=blockText($raw['title']??null,180);
        if(count($raw)!==2||$title===null||!is_array($ids)||!array_is_list($ids)||count($ids)<1||count($ids)>CONTENT_LIST_LIMIT)return null;
        foreach($ids as $id)if(!contentId($id))return null;
        if(count(array_unique($ids))!==count($ids))return null;
        return ['title'=>$title,'ids'=>$ids];
    }
    if($name==='content-list'){
        $title=blockText($raw['title']??null,180);$type=$raw['type']??null;$sort=$raw['sort']??null;$limit=$raw['limit']??null;
        if(count($raw)!==4||$title===null||!in_array($type,CONTENT_LIST_ROLES,true)||!in_array($sort,CONTENT_LIST_SORTS,true)||!is_int($limit)||$limit<1||$limit>CONTENT_LIST_LIMIT)return null;
        return ['title'=>$title,'type'=>$type,'sort'=>$sort,'limit'=>$limit];
    }
    return null;
}

function values(string $name, mixed $raw): ?array
{
    if(in_array($name,['cta','teaser','related','content-list','gallery'],true))return contentBlockValues($name,$raw);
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
function parseLine(string $line, bool $allowToolLinks = true): ?array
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
    if (!$allowToolLinks && $match[1] === 'tool-link') {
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

function render(string $name, array $raw, ?callable $inline = null, int $personHeadingLevel = 3): string
{
    if (!in_array($personHeadingLevel, [2, 3], true)) {
        throw new \InvalidArgumentException('Ungültige Überschriftenebene für den Personenblock.');
    }
    $fields = values($name, $raw);
    if ($fields === null) {
        return '';
    }
    $inline ??= static fn(string $text): string => \inlineText($text);
    return match ($name) {
        'person' => '<aside class="cms-reading-person"><h' . $personHeadingLevel . '>' . \h($fields['name'])
            . '</h' . $personHeadingLevel . '><p class="cms-reading-person-dates">' . \h($fields['lebensdaten'])
            . '</p><p>' . \h($fields['text']) . '</p><p class="cms-reading-source-note">Quelle: '
            . $inline($fields['quelle']) . '</p></aside>',
        'source-note' => '<aside class="cms-reading-source-note"><p><strong>Quellenhinweis:</strong> '
            . $inline($fields['beleg']) . '</p><p>' . \h($fields['hinweis']) . '</p></aside>',
        'media-transcript' => '<section class="cms-media-transcript"><h' . $personHeadingLevel . '>Textalternative: ' . \h($fields['medium']) . '</h' . $personHeadingLevel . '><p>' . \h($fields['text']) . '</p></section>',
        'faq' => '<details class="cms-functional-block cms-functional-block--faq"><summary>' .
            \h($fields['frage']) . '</summary><p>' . \h($fields['antwort']) . '</p></details>',
        'opening-hours' => getenv('CMS_STATIC_EXPORT') === '1'
            ? \HybridCms\OpeningHours\renderArchive($fields)
            : \HybridCms\OpeningHours\render($fields),
        'tool-link' => renderToolLink($fields),
        default => '',
    };
}
