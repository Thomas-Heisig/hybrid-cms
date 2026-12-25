<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/local-image-paths.php';
// A file-only core patch may arrive before the full release adds this module.
$pageBlocksModule = __DIR__ . '/page-blocks.php';
if (is_file($pageBlocksModule)) {
    require_once $pageBlocksModule;
}

/** Deliberately small document syntax. Raw HTML is always escaped. */
function inlineText(string $text): string
{
    $parts = preg_split('~(\x60[^\x60\r\n]+\x60|\*\*[^*\r\n]+\*\*|(?<![\p{L}\p{N}*!])\*(?![\s*])[^*\r\n]+(?<!\s)\*(?![\p{L}\p{N}*])|(?<!!)\[[^\]\r\n]+\]\([^\s)]+\))~u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    return $parts === false ? h($text) : implode('', array_map(renderInlinePart(...), $parts));
}

function renderInlinePart(string $part): string
{
    if (str_starts_with($part, '`') && str_ends_with($part, '`') && strlen($part) > 2) {
        return '<code>' . h(substr($part, 1, -1)) . '</code>';
    }
    if (str_starts_with($part, '**') && str_ends_with($part, '**') && strlen($part) > 4) {
        return '<strong>' . h(substr($part, 2, -2)) . '</strong>';
    }
    if (str_starts_with($part, '*') && str_ends_with($part, '*') && strlen($part) > 2
        && preg_match('~\A\*(?![\s*])[^*\r\n]+(?<!\s)\*\z~uD', $part) === 1) {
        return '<em>' . h(substr($part, 1, -1)) . '</em>';
    }
    $link = preg_match('~^\[([^\]]+)\]\(([^\s)]+)\)$~u', $part, $match);
    if ($link === 1 && preg_match('/\Amedia:([1-9][0-9]{0,8})\z/D', $match[2], $media) === 1) {
        return \HybridCms\Media\fileLinkMarkup((int)$media[1], $match[1]);
    }
    return $link === 1 && validDocumentLink($match[2])
        ? '<a href="' . h($match[2]) . '">' . h($match[1]) . '</a>'
        : h($part);
}

function validDocumentLink(string $url): bool
{
    return preg_match('/\Amedia:[1-9][0-9]{0,8}\z/D', $url) === 1 ||
        validPublicDocumentRoute($url) ||
        (filter_var($url, FILTER_VALIDATE_URL) !== false &&
            in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) &&
            parse_url($url, PHP_URL_USER) === null) ||
        (str_starts_with($url, 'mailto:') && filter_var(substr($url, 7), FILTER_VALIDATE_EMAIL) !== false);
}

/** The fixed public route set excludes administration, executable extensions and traversal. */
function validPublicDocumentRoute(string $url): bool
{
    return preg_match('~\A(?:index|structured|topics|chronologie|bilderbibliothek|library|search|contact)\.php(?:\?[a-zA-Z0-9_=&%+.-]+)?(?:\#[a-zA-Z0-9_.:-]+)?\z~D', $url) === 1
        || preg_match('~\A\#[a-zA-Z0-9_.:-]+\z~D', $url) === 1;
}

/** The editor accepts only standalone, explicitly typed, same-site raster images. */
function documentImageBlock(string $line): ?array
{
    $line = trim($line);
    if (!str_starts_with($line, '![') && !str_starts_with($line, '!{decorative}')) { return null; }

    $path = '(' . \HybridCms\LocalImages\sourcePattern() . '|media:[1-9][0-9]{0,8})';
    $block = ['kind'=>'invalid-image', 'text'=>$line];
    if (preg_match('~\A!\[([^\]\r\n]{0,400})\]\(' . $path . '\)\z~uD', $line, $match)) {
        $block = str_starts_with($match[2], 'media:')
            ? ['kind'=>'media-image','media_id'=>(int)substr($match[2], 6),'decorative'=>false]
            : ['kind'=>'image','purpose'=>'informative','alt'=>$match[1],'src'=>$match[2]];
    } elseif (preg_match('~\A!\{decorative\}\(' . $path . '\)\z~D', $line, $match)) {
        $block = str_starts_with($match[1], 'media:')
            ? ['kind'=>'media-image','media_id'=>(int)substr($match[1], 6),'decorative'=>true]
            : ['kind'=>'image','purpose'=>'decorative','alt'=>'','src'=>$match[1]];
    }
    return $block;
}

function documentListItem(string $line): ?array
{
    if (preg_match('/^\s*(?:([-*])|(\d+)\.)[ \t]+(.+)$/u', $line, $match) !== 1) { return null; }
    $kind = $match[1] !== '' ? 'ul' : 'ol';
    // The UTF-8 regex can match non-ASCII digits; the document grammar cannot.
    return $kind === 'ul' || strspn($match[2], '0123456789') === strlen($match[2])
        ? ['kind'=>$kind, 'text'=>$match[3]]
        : null;
}

function functionalDocumentBlock(string $line): ?array
{
    if (function_exists('HybridCms\\PageBlocks\\parseLine')) {
        return \HybridCms\PageBlocks\parseLine($line);
    }
    return preg_match('/\A:::block(?:[ \t]|\z)/D', trim($line))
        ? ['kind' => 'invalid-functional-block'] : null;
}

function documentLineBlock(string $line): array
{
    $block = functionalDocumentBlock($line) ?? documentImageBlock($line);
    if ($block !== null) { return $block; }
    if (preg_match('/^(#{1,6})[ \t]+(.+)$/u', $line, $match)) {
        $block = ['kind'=>'heading','level'=>min(6, strlen($match[1])+1),'text'=>$match[2]];
    } elseif (($list = documentListItem($line)) !== null) {
        $block = $list;
    } elseif (str_starts_with($line, '> ')) {
        $block = ['kind'=>'quote','text'=>substr($line, 2)];
    } else {
        $block = ['kind'=>trim($line) === '' ? 'blank' : 'p', 'text'=>$line];
    }
    return $block;
}

/** Collect adjacent paragraphs and list items, keeping fenced code opaque. */
final class DocumentBlockParser
{
    private array $blocks = [];
    private ?string $pendingKind = null;
    private array $pendingLines = [];
    private ?array $codeLines = null;
    private int $heading = 0;
    private int $deepHeading = 0;
    private int $lastStandardLevel = 1;
    private array $deepLevels = [];

    public function appendLine(string $line): void
    {
        if (str_starts_with(trim($line), '```')) {
            $this->toggleFence();
        } elseif ($this->codeLines !== null) {
            $this->codeLines[] = $line;
        } else {
            $this->appendBlock(documentLineBlock($line));
        }
    }

    private function toggleFence(): void
    {
        $this->flushPending();
        if ($this->codeLines === null) {
            $this->codeLines = [];
        } else {
            $this->closeFence();
        }
    }

    private function closeFence(): void
    {
        if ($this->codeLines !== null) {
            $this->blocks[] = ['kind'=>'code','text'=>implode("\n", $this->codeLines)];
            $this->codeLines = null;
        }
    }

    private function flushPending(): void
    {
        if ($this->pendingKind === null) { return; }
        $this->blocks[] = $this->pendingKind === 'p'
            ? ['kind'=>'p','text'=>implode("\n", $this->pendingLines)]
            : ['kind'=>$this->pendingKind,'items'=>$this->pendingLines];
        $this->pendingKind = null;
        $this->pendingLines = [];
    }

    private function appendBlock(array $block): void
    {
        $kind = $block['kind'];
        // Blank separators in imported Markdown lists are still one semantic list.
        if ($kind === 'blank' && in_array($this->pendingKind, ['ul', 'ol'], true)) { return; }
        if ($this->pendingKind !== $kind) { $this->flushPending(); }
        if (in_array($kind, ['p','ul','ol'], true)) {
            $this->pendingKind = $kind;
            $this->pendingLines[] = $block['text'];
        } elseif ($kind !== 'blank') {
            if ($kind === 'heading') {
                $block = $this->numberHeading($block);
            }
            $this->blocks[] = $block;
        }
    }

    /** Extra legacy heading depths never renumber already published section anchors. */
    private function numberHeading(array $block): array
    {
        $level = $block['level'];
        if ($level <= 4) {
            $this->lastStandardLevel = $level;
            $this->deepLevels = [];
            $block['anchor'] = 'abschnitt-' . ++$this->heading;
        } else {
            // Old imported documents often start with #### headings; retain their
            // hierarchy without jumping from the article title (h1) to h5.
            $base = $level === 6 && isset($this->deepLevels[5])
                ? $this->deepLevels[5] : $this->lastStandardLevel;
            $block['level'] = $this->deepLevels[$level] ??= min($level, $base + 1);
            if ($level === 5) { unset($this->deepLevels[6]); }
            $block['anchor'] = 'unterabschnitt-' . ++$this->deepHeading;
        }
        return $block;
    }

    public function finish(): array
    {
        $this->flushPending();
        $this->closeFence();
        return $this->blocks;
    }
}

function documentBlocks(string $text): array
{
    $parser = new DocumentBlockParser();
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
        $parser->appendLine($line);
    }
    return $parser->finish();
}

function renderDocumentHeading(array $block): string
{
    $tag = 'h' . $block['level'];
    return '<' . $tag . ' id="' . $block['anchor'] . '">' . inlineText($block['text']) . '</' . $tag . '>';
}

function renderDocumentList(string $tag, array $items): string
{
    $html = '<' . $tag . '>';
    foreach ($items as $item) { $html .= '<li>' . inlineText($item) . '</li>'; }
    return $html . '</' . $tag . '>';
}

/** The fixed site adapter can supply a link, never raw image markup. */
function documentImageDetailsUrl(array $block): ?string
{
    if (!function_exists('hybridCmsSiteImageDetailsUrl')) { return null; }
    $link = hybridCmsSiteImageDetailsUrl($block);
    return is_string($link) && strlen($link) <= 256
        && preg_match('~\A[a-z][a-z0-9-]*\.php\?[a-zA-Z0-9_=&%+.-]+\z~D', $link) === 1
        ? $link : null;
}

function documentImageDetailsLink(string $url, string $alt, string $image): string
{
    return '<a href="' . h($url) . '" aria-label="' . h('Bildinformationen: ' . $alt) . '">' . $image . '</a>';
}

/** Optional, neutral site-specific placeholder for a withheld informative image. */
function renderDocumentUnavailableImage(bool $decorative): string
{
    return !$decorative && function_exists('hybridCmsSiteUnavailableDocumentImage')
        ? hybridCmsSiteUnavailableDocumentImage() : '';
}

function renderDocumentLocalImage(array $block): string
{
    if (function_exists('hybridCmsSiteManagedLocalImageId')) {
        $id = hybridCmsSiteManagedLocalImageId($block['src']);
        if ($id !== null) {
            return is_int($id) && $id > 0 && $id <= 999999999
                ? renderDocumentManagedImage(['kind'=>'media-image', 'media_id'=>$id, 'decorative'=>$block['purpose'] === 'decorative'])
                : renderDocumentUnavailableImage($block['purpose'] === 'decorative');
        }
    }
    if (function_exists('hybridCmsSiteLocalImageAvailable') && !hybridCmsSiteLocalImageAvailable($block['src'])) {
        return renderDocumentUnavailableImage($block['purpose'] === 'decorative');
    }
    $image = '<img src="' . h($block['src']) . '" alt="' . h($block['alt']) .
        '" data-a11y-purpose="' . h($block['purpose']) . '">';
    $link = $block['purpose'] === 'decorative' ? null : documentImageDetailsUrl($block);
    return '<p>' . ($link === null ? $image : documentImageDetailsLink($link, $block['alt'], $image)) . '</p>';
}

function renderDocumentManagedImage(array $block): string
{
    $id = $block['media_id'];
    if ($block['decorative'] || !function_exists('hybridCmsSiteImageDetailsUrl')) {
        $markup = \HybridCms\Media\imageBlockMarkup($id, $block['decorative']);
        return $markup === '' ? renderDocumentUnavailableImage($block['decorative']) : $markup;
    }
    $image = \HybridCms\Media\imageMarkup($id, 'content-image');
    if ($image === '') { return renderDocumentUnavailableImage(false); }
    $item = \HybridCms\Media\publicItem(starterStorage(), $id);
    if ($item === null) { return ''; }
    $link = documentImageDetailsUrl($block);
    $credit = \HybridCms\Media\publicCredit($id);
    return '<figure class="media-figure">' .
        ($link === null ? $image : documentImageDetailsLink($link, $item['altText'], $image)) .
        ($credit === '' ? '' : '<figcaption>' . $credit . '</figcaption>') . '</figure>';
}

function renderDocumentBlock(array $block): string
{
    return match ($block['kind']) {
        'media-image' => renderDocumentManagedImage($block),
        'image' => renderDocumentLocalImage($block),
        'invalid-image' => '<p>' . h($block['text']) . '</p>',
        'functional-block' => function_exists('HybridCms\\PageBlocks\\render')
            ? \HybridCms\PageBlocks\render($block['name'], $block['fields']) : '',
        'invalid-functional-block' => '',
        'heading' => renderDocumentHeading($block),
        'code' => '<pre><code>' . h($block['text']) . '</code></pre>',
        'ul', 'ol' => renderDocumentList($block['kind'], $block['items']),
        'quote' => '<blockquote><p>' . inlineText($block['text']) . '</p></blockquote>',
        default => '<p>' . nl2br(inlineText($block['text']), false) . '</p>',
    };
}

/** One rendering policy for structured public detail narratives and their diagnostics. */
function structuredNarrativeFormat(\HybridCms\Content\StructuredItem $item): string
{
    $default = $item->type === \HybridCms\Content\StructuredType::reference ? 'structured' : 'plain';
    if (!function_exists('hybridCmsSiteStructuredNarrativeFormat')) {
        return $default;
    }
    $format = hybridCmsSiteStructuredNarrativeFormat($item);
    if (!in_array($format, ['plain', 'structured'], true)) {
        throw new RuntimeException('Die öffentliche Inhaltsformatierung ist nicht gültig.');
    }
    return $format;
}

function renderBody(string $text, string $format='plain'): string
{
    return $format === 'structured'
        ? implode('', array_map(renderDocumentBlock(...), documentBlocks($text)))
        : '<p>' . nl2br(h($text), false) . '</p>';
}

function tableOfContents(string $text, string $format, string $label='In diesem Beitrag', int $minimumHeadings = 2): string
{
    if ($format!=='structured') { return ''; }
    $headings=array_filter(documentBlocks($text),static fn(array $b): bool=>$b['kind']==='heading');
    if (count($headings)<$minimumHeadings) { return ''; }
    $html='<nav class="contents-nav" aria-label="Inhaltsverzeichnis"><strong>'.h($label).'</strong><ol>';
    foreach ($headings as $b) { $html.='<li><a href="#' . $b['anchor'] . '">' . h($b['text']) . '</a></li>'; }
    return $html . '</ol></nav>';
}
