<?php
declare(strict_types=1);

namespace HybridCms\Media;

use StarterStorage;

require_once __DIR__ . '/library.php';
require_once __DIR__ . '/local-image-paths.php';
require_once __DIR__ . '/public-read-snapshot.php';

/** References emitted by published content, excluding the image archive itself. */
function publicUsage(StarterStorage $store, array $additional = []): array
{
    // Rendering a public usage inventory can resolve hundreds of media links.
    // Scope the existing rights-checked projection to this read-only operation,
    // even when launched by an authenticated editor. Never cache file delivery.
    if (\HybridCms\PublicReads\Snapshot::enabled()) {
        return collectPublicUsage($store, $additional);
    }
    return \HybridCms\PublicReads\Snapshot::duringPublicAudit(
        static fn(): array => collectPublicUsage($store, $additional));
}

function collectPublicUsage(StarterStorage $store, array $additional): array
{
    $ids = $paths = [];
    $record = static function (string $url, string $title, string $source) use (&$ids, &$paths): void {
        if (preg_match('~\Amedia\.php\?id=([1-9][0-9]*)(?:&|\z)~D', $url, $match)) {
            $ids[(int)$match[1]][$source] = $title;
        } elseif (\HybridCms\LocalImages\accepts($url)) {
            $paths[$url][$source] = $title;
        }
    };
    $collect = static function (string $html, string $title, string $source) use ($record): void {
        if ($html === '') { return; }
        $dom = new \DOMDocument();
        if (!$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new \RuntimeException('Medienverwendung konnte nicht ermittelt werden.');
        }
        foreach (['img' => 'src', 'a' => 'href'] as $tag => $attribute) {
            foreach ($dom->getElementsByTagName($tag) as $element) {
                $record($element->getAttribute($attribute), $title, $source);
            }
        }
    };
    $after = 0;
    do {
        $window = $store->publicContentWindow($after, 51, null);
        foreach ($window as $summary) {
            $id = (int)$summary['id'];
            if ($id <= $after) { throw new \RuntimeException('Öffentliche Inhaltsliste ist ungültig.'); }
            $after = $id;
            $page = $store->publicPage($summary['slug']);
            if ($page !== null && (int)$page['id'] === $id && $page['slug'] !== 'blog') {
                $collect(\renderBody($page['body'], $page['body_format'] ?? 'plain'),
                    $page['title'], 'index.php?seite=' . rawurlencode($page['slug']));
            }
        }
    } while (count($window) === 51);
    foreach ($store->structuredItems(true) as $item) {
        $source = ($item->type === \HybridCms\Content\StructuredType::topic ? 'topics.php' : 'structured.php')
            . '?slug=' . rawurlencode($item->slug);
        if ($item->type !== \HybridCms\Content\StructuredType::topic) {
            $narrative = \HybridCms\Chronology\readable($item->body)['content'];
            $narrative = \HybridCms\Research\readable($narrative)['content'];
            $collect($item->type === \HybridCms\Content\StructuredType::chapter &&
                \HybridCms\Library\isLearningChapter($narrative)
                ? \HybridCms\Library\renderLearningChapter($narrative)
                : \renderBody($narrative, 'structured'), $item->title, $source);
        }
        if (preg_match('/\Amedia:([1-9][0-9]*)\z/D', $item->image, $match)) {
            $media = publicItem($store, (int)$match[1]);
            if ($media !== null && str_starts_with($media['mimeType'], 'image/')) {
                $ids[(int)$match[1]][$source] = $item->title;
            }
        } elseif (\HybridCms\LocalImages\accepts($item->image)) {
            $paths[$item->image][$source] = $item->title;
        }
    }
    foreach ($additional as $reference) {
        $record($reference['url'], $reference['title'], $reference['page']);
    }
    return [$ids, $paths];
}
