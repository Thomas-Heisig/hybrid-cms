<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'format.php';

const SPLIT_RENDERED_FUNCTIONAL_BLOCKS = ['faq', 'opening-hours', 'person', 'source-note'];

function splitRenderInline(string $text): string
{
    $parts = preg_split(
        '~(`[^`\r\n]+`|\*\*[^*\r\n]+\*\*|\[[^\]\r\n]+\]\((?:https?://|mailto:|index\\.php\\?|media:)[^\\s)]+\))~u',
        $text,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );
    if ($parts === false) {
        return h($text);
    }
    return implode('', array_map(static function (string $part): string {
        if (preg_match('~\]\(media:[^)]*\)\z~', $part) === 1) {
            return h($part);
        }
        return renderInlinePart($part);
    }, $parts));
}

/**
 * Split instances use immutable native media IDs in addition to legacy numeric references.
 * Reinterpret only complete image blocks that the classic grammar classified as invalid.
 * All other document syntax, especially fenced code and classic rendering, stays unchanged.
 */
function splitDocumentBlocks(string $text, bool $allowToolLinks = false): array
{
    return array_map(static function (array $block): array {
        if ($block['kind'] !== 'invalid-image') {
            return $block;
        }
        $line = $block['text'];
        if (preg_match('~\A!\[([^\]\r\n]{0,400})\]\(media:([a-fA-F0-9]{32})\)\z~uD', $line, $match) === 1) {
            return [
                'kind' => 'media-image',
                'media_id' => strtolower($match[2]),
                'decorative' => false,
                'alt' => $match[1],
            ];
        }
        if (preg_match('~\A!\{decorative\}\(media:([a-fA-F0-9]{32})\)\z~D', $line, $match) === 1) {
            return [
                'kind' => 'media-image',
                'media_id' => strtolower($match[1]),
                'decorative' => true,
                'alt' => '',
            ];
        }
        return $block;
    }, documentBlocks($text, $allowToolLinks));
}

/** Contextual alt text in a native image block is escaped by the ordinary media renderer. */
function splitNativeMediaAlt(array $media, array $block): array
{
    if (is_string($block['media_id'] ?? null) && is_string($block['alt'] ?? null) && trim($block['alt']) !== '') {
        $media['alt_text'] = $block['alt'];
    }
    return $media;
}

/** Keep explicit editorial captions attached to their approved image, without moving
 * material across a heading. A lone image at a section end can share its immediately
 * preceding narrative paragraph; all image-to-image ordering stays intact. */
function splitAtlasReadingBlocks(array $blocks, array $inlineMedia): array
{
    $result = [];
    $count = count($blocks);
    for ($i = 0; $i < $count; $i++) {
        $block = $blocks[$i];
        $media = match ($block['kind']) {
            'image' => $inlineMedia['local:' . $block['src']] ?? null,
            'media-image' => $inlineMedia[(string) $block['media_id']] ?? null,
            default => null,
        };
        $informative = $block['kind'] === 'image' ? ($block['purpose'] ?? '') !== 'decorative'
            : !($block['decorative'] ?? false);
        if (!is_array($media) || !($media['atlas_reading_image'] ?? false)
            || ($media['atlas_cover_shown'] ?? false) || !$informative) {
            $result[] = $block;
            continue;
        }
        $block['atlas_caption'] = '';
        if (($blocks[$i + 1]['kind'] ?? '') === 'p') {
            $lines = explode("\n", $blocks[$i + 1]['text'], 2);
            $caption = trim($lines[0]);
            // Only explicit, short caption lines are reparented. Longer prose and links remain in the text.
            if (mb_strlen($caption, 'UTF-8') <= 220
                && preg_match('/\A(?:Abb(?:ildung)?\.?\s+\d+\b|Bildunterschrift\s*:|(?:Bild|Foto|Aufnahme)\s*:|[^.\n]{1,60}(?:foto|aufnahme)\.\s*(?:Foto|Quelle|Urheber)\s*:)/iu', $caption) === 1
                && !str_contains($caption, '[') && !str_contains($caption, '`')) {
                $block['atlas_caption'] = $caption;
                if (isset($lines[1]) && trim($lines[1]) !== '') {
                    $blocks[$i + 1]['text'] = $lines[1];
                } else {
                    $i++;
                }
            }
        }
        $prev = count($result) - 1;
        $next = $blocks[$i + 1] ?? [];
        // Float beside the preceding paragraph only when no substantial following
        // paragraph exists; this is a local layout change, not a change to the stored narrative.
        if ($prev >= 0 && $result[$prev]['kind'] === 'p' && empty($result[$prev]['atlas_illustrated'])
            && mb_strlen($result[$prev]['text'], 'UTF-8') >= 220
            && (($next['kind'] ?? '') !== 'p' || mb_strlen($next['text'], 'UTF-8') < 160)) {
            $paragraph = array_pop($result);
            $paragraph['atlas_illustrated'] = true;
            $result[] = $block;
            $result[] = $paragraph;
        } else {
            $result[] = $block;
        }
    }
    return $result;
}

function splitRenderStructuredBody(string $text, array $inlineMedia = []): string
{
    $html = '';
    foreach (splitAtlasReadingBlocks(splitDocumentBlocks($text, false), $inlineMedia) as $block) {
        switch ($block['kind']) {
            case 'heading':
                $tag = 'h' . $block['level'];
                $html .= '<' . $tag . ' id="' . h($block['anchor']) . '">'
                    . splitRenderInline($block['text']) . '</' . $tag . '>';
                break;
            case 'ul':
            case 'ol':
                $tag = $block['kind'];
                $html .= '<' . $tag . '>';
                foreach ($block['items'] as $item) {
                    $html .= '<li>' . splitRenderInline($item) . '</li>';
                }
                $html .= '</' . $tag . '>';
                break;
            case 'quote':
                $html .= '<blockquote><p>' . splitRenderInline($block['text']) . '</p></blockquote>';
                break;
            case 'code':
                $html .= '<pre><code>' . h($block['text']) . '</code></pre>';
                break;
            case 'image':
                $media = $inlineMedia['local:' . $block['src']] ?? null;
                if (is_array($media) && ($media['atlas_cover_shown'] ?? false)) {
                    $html .= '<p class="atlas-inline-cover-reference"><a href="#atlas-title-image">Abbildung siehe Titelbild</a></p>';
                    break;
                }
                $html .= is_array($media)
                    ? splitRenderPublicMedia($media, $media['inline_url'], $block['purpose'] === 'decorative', readingImage: ($media['atlas_reading_image'] ?? false), inlineCaption: $block['atlas_caption'] ?? null)
                    : '<p>Bildverweis noch nicht freigegeben.</p>';
                break;
            case 'media-image':
                $media = $inlineMedia[(string) $block['media_id']] ?? null;
                if (is_array($media) && ($media['atlas_cover_shown'] ?? false)) {
                    $html .= '<p class="atlas-inline-cover-reference"><a href="#atlas-title-image">Abbildung siehe Titelbild</a></p>';
                    break;
                }
                $html .= is_array($media)
                    ? splitRenderPublicMedia(splitNativeMediaAlt($media, $block), $media['inline_url'], $block['decorative'], readingImage: ($media['atlas_reading_image'] ?? false), inlineCaption: $block['atlas_caption'] ?? null)
                    : '<p>Bildverweis noch nicht freigegeben.</p>';
                break;
            case 'functional-block':
                if (in_array($block['name'], SPLIT_RENDERED_FUNCTIONAL_BLOCKS, true)) {
                    $html .= \HybridCms\PageBlocks\render($block['name'], $block['fields'], splitRenderInline(...), 2);
                    break;
                }
                $html .= '<p>Dieser Funktionsblock ist noch nicht verfügbar.</p>';
                break;
            case 'invalid-functional-block':
                $html .= '<p>Dieser Funktionsblock ist noch nicht verfügbar.</p>';
                break;
            default:
                $html .= '<p>' . nl2br(splitRenderInline($block['text']), false) . '</p>';
                break;
        }
    }
    return $html;
}
