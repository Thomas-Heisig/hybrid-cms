<?php
declare(strict_types=1);

namespace HybridCms\PageBlocks;

require_once __DIR__ . '/bootstrap.php';

/**
 * Private, request-scoped capability. Its only constructor is the existing
 * canonical public projection; neither a content field nor a backup can install it.
 * No native storage, configuration file, arbitrary callback or HTML is selected by a block.
 */
final class PublicBlockProvider
{
    private array $rows = [];

    private function __construct(array $records)
    {
        foreach ($records as $record) {
            $fields = $record['fields'];
            $this->rows[$fields['slug']] = $fields;
        }
    }

    /** The caller uses the same snapshot and clock as the surrounding public page. */
    public static function fromCanonicalSnapshot(array $state, int $asOf): self
    {
        require_once __DIR__ . '/canonical-editorial-store.php';
        return new self(\HybridCms\CanonicalEditorialStore\Store::projectPublicSnapshot($state, $asOf)['records']);
    }

    public function reusable(string $id): ?array
    {
        $fields = $this->rows[$id] ?? null;
        if ($fields === null || $fields['role'] !== 'reusable-block') {
            return null;
        }
        $body = $fields['body'] ?? '';
        $format = $fields['format'] ?? 'plain';
        if (!is_string($body) || strlen($body) > 65536 || !mb_check_encoding($body, 'UTF-8')
            || !in_array($format, ['plain', 'structured'], true)) {
            return null;
        }
        return ['body' => $body, 'format' => $format];
    }

    /** Bounded public listing only. A reusable fragment is not a search result. */
    public function listing(string $name, string $query = ''): array
    {
        if (!in_array($name, ['chronology-filter', 'content-filter'], true)
            || strlen($query) > 160 || !mb_check_encoding($query, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/u', $query) !== 0) {
            return [];
        }
        $out = [];
        foreach ($this->rows as $fields) {
            $role = $fields['role'];
            if ($role === 'reusable-block' || ($name === 'chronology-filter' && $role !== 'chronology')) {
                continue;
            }
            if ($query !== '' && mb_stripos($fields['title'], $query, 0, 'UTF-8') === false) {
                continue;
            }
            $out[] = ['slug' => $fields['slug'], 'title' => $fields['title']];
            if (count($out) >= 100) {
                break;
            }
        }
        return $out;
    }
}

/**
 * Registered only by trusted PHP, scoped to a single render call and reset on
 * exceptions. The callback is application code, never a stored field.
 */
final class PublicBlockScope
{
    private static ?PublicBlockProvider $provider = null;
    private static string $query = '';

    public static function run(PublicBlockProvider $provider, callable $render, string $query = ''): mixed
    {
        if (self::$provider !== null) {
            throw new \LogicException('A public block scope is already active.');
        }
        self::$provider = $provider;
        self::$query = $query;
        try {
            return $render();
        } finally {
            self::$provider = null;
            self::$query = '';
        }
    }

    public static function provider(): ?PublicBlockProvider
    {
        return self::$provider;
    }

    public static function query(): string
    {
        return self::$query;
    }
}

/** Fixed block grammar. No PHP paths, callbacks, arbitrary URL or raw HTML input. */
function projectedBlockFields(string $name, mixed $raw): ?array
{
    if (PublicBlockScope::provider() === null || !is_array($raw) || count($raw) !== 1) {
        return null;
    }
    if ($name === 'reusable') {
        return is_string($raw['id'] ?? null) && preg_match('/\A[a-z][a-z0-9-]{0,63}\z/D', $raw['id']) === 1
            ? ['id' => $raw['id']] : null;
    }
    return in_array($name, ['chronology-filter', 'content-filter'], true) && ($raw['version'] ?? null) === '1'
        ? ['version' => '1'] : null;
}

/**
 * Reusable fragments receive only a bounded escaped text subset of the existing
 * document renderer. Nested functional blocks and native media/link resolution
 * are intentionally unavailable. This prevents recursion and crossing into a
 * different content or media authority.
 */
function renderReusableText(array $fragment): string
{
    if ($fragment['format'] === 'plain') {
        return '<div class="cms-reusable-block">' . nl2br(\h($fragment['body']), false) . '</div>';
    }
    require_once __DIR__ . '/format.php';
    $html = '';
    foreach (\documentBlocks($fragment['body']) as $block) {
        $html .= match ($block['kind']) {
            'heading' => '<h' . $block['level'] . '>' . \h($block['text']) . '</h' . $block['level'] . '>',
            'p' => '<p>' . nl2br(\h($block['text']), false) . '</p>',
            'quote' => '<blockquote><p>' . \h($block['text']) . '</p></blockquote>',
            'code' => '<pre><code>' . \h($block['text']) . '</code></pre>',
            'ul', 'ol' => '<' . $block['kind'] . '><li>'
                . implode('</li><li>', array_map(\h(...), $block['items'])) . '</li></' . $block['kind'] . '>',
            default => '',
        };
    }
    return '<div class="cms-reusable-block cms-reusable-block--structured">' . $html . '</div>';
}

function renderProjectedBlock(string $name, array $fields): string
{
    $provider = PublicBlockScope::provider();
    if ($provider === null) {
        return '';
    }
    if ($name === 'reusable') {
        $fragment = $provider->reusable($fields['id']);
        return $fragment === null ? '' : renderReusableText($fragment);
    }
    $rows = $provider->listing($name, PublicBlockScope::query());
    $label = $name === 'chronology-filter' ? 'Chronologie' : 'Inhalte';
    $html = '<section class="cms-functional-block cms-functional-block--' . \h($name) . '"><h3>' . \h($label) . '</h3>';
    if ($rows === []) {
        return $html . '<p>Keine veröffentlichten Inhalte gefunden.</p></section>';
    }
    $html .= '<ul>';
    foreach ($rows as $row) {
        $html .= '<li><a href="index.php?inhalt=' . rawurlencode($row['slug']) . '">' . \h($row['title']) . '</a></li>';
    }
    return $html . '</ul></section>';
}
