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

function splitRenderStructuredBody(string $text, array $inlineMedia = []): string
{
    $html = '';
    foreach (documentBlocks($text, false) as $block) {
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
                    ? splitRenderPublicMedia($media, $media['inline_url'], $block['purpose'] === 'decorative', readingImage: ($media['atlas_reading_image'] ?? false))
                    : '<p>Bildverweis noch nicht freigegeben.</p>';
                break;
            case 'media-image':
                $media = $inlineMedia[(string) $block['media_id']] ?? null;
                if (is_array($media) && ($media['atlas_cover_shown'] ?? false)) {
                    $html .= '<p class="atlas-inline-cover-reference"><a href="#atlas-title-image">Abbildung siehe Titelbild</a></p>';
                    break;
                }
                $html .= is_array($media)
                    ? splitRenderPublicMedia($media, $media['inline_url'], $block['decorative'], readingImage: ($media['atlas_reading_image'] ?? false))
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
