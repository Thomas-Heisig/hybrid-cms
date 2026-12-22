<?php
declare(strict_types=1);

namespace HybridCms\Accessibility;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMNodeList;
use DOMXPath;
use InvalidArgumentException;

enum Severity: string
{
    case error = 'error';
    case warning = 'warning';
    case info = 'info';
}

enum ImageRole: string
{
    case informative = 'informative';
    case decorative = 'decorative';
    case needsReview = 'needs-review';
}

final readonly class Finding
{
    public function __construct(
        public Severity $severity,
        public string $element,
        public string $message,
        public string $fixHint,
    ) {}
}

final readonly class ImageReview
{
    public function __construct(
        public int $index,
        public ImageRole $role,
        public string $altStatus,
        public string $altText,
        public string $source,
    ) {}
}

final readonly class Report
{
    /**
     * @param list<Finding> $findings
     * @param list<ImageReview> $images
     */
    public function __construct(public array $findings, public array $images) {}
}

function parseFragment(string $html, int $maxBytes = 65536): DOMElement
{
    if (strlen($html) > $maxBytes) {
        throw new InvalidArgumentException('Der HTML-Ausschnitt ist zu groß.');
    }

    $marker = bin2hex(random_bytes(12));
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    try {
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"><!doctype html><html><body><main data-release-check-root="' .
                $marker . '">' . $html . '</main></body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    if (!$loaded) {
        throw new InvalidArgumentException('Der HTML-Ausschnitt konnte nicht gelesen werden.');
    }

    $matches = (new DOMXPath($document))->query('//*[@data-release-check-root="' . $marker . '"]');
    $root = $matches instanceof DOMNodeList ? $matches->item(0) : null;
    if (!$root instanceof DOMElement) {
        throw new InvalidArgumentException('Der HTML-Ausschnitt konnte nicht gelesen werden.');
    }
    return $root;
}

/**
 * @return list<DOMElement>
 */
function elements(DOMElement $root, string $tag): array
{
    $result = [];
    foreach ($root->getElementsByTagName($tag) as $element) {
        if ($element instanceof DOMElement) {
            $result[] = $element;
        }
    }
    return $result;
}

/**
 * @return list<Finding>
 */
function checkHeadingOrder(string $html, int $maxBytes = 65536): array
{
    $root = parseFragment($html, $maxBytes);
    $headings = [];
    foreach ($root->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && preg_match('/\Ah([1-6])\z/i', $element->tagName, $match)) {
            $headings[] = ['element' => $element, 'level' => (int)$match[1]];
        }
    }

    $h1Count = count(array_filter($headings, static fn(array $heading): bool => $heading['level'] === 1));
    $findings = [];
    if ($h1Count !== 1) {
        $findings[] = new Finding(
            Severity::error,
            'h1',
            $h1Count === 0
                ? 'Es wurde keine H1-Überschrift gefunden; genau eine ist vorgesehen.'
                : "Es wurden $h1Count H1-Überschriften gefunden; genau eine ist vorgesehen.",
            'Formuliere eine H1 als Hauptüberschrift und verwende für untergeordnete Abschnitte H2 bis H6.',
        );
    }

    if ($headings !== [] && $headings[0]['level'] !== 1) {
        $findings[] = new Finding(
            Severity::warning,
            $headings[0]['element']->tagName,
            'Die erste Überschrift ist keine H1.',
            'Beginne den geprüften Inhaltsausschnitt mit seiner Hauptüberschrift als H1.',
        );
    }

    $previousLevel = null;
    $counts = [];
    foreach ($headings as $heading) {
        $level = $heading['level'];
        $counts[$level] = ($counts[$level] ?? 0) + 1;
        if (normalizedText($heading['element']->textContent) === '') {
            $findings[] = new Finding(Severity::error, 'h' . $level . ' #' . $counts[$level],
                'Die Überschrift ist leer.', 'Ergänze eine kurze, aussagekräftige Überschrift.');
        }
        if ($previousLevel !== null && $level > $previousLevel + 1) {
            $findings[] = new Finding(
                Severity::error,
                'h' . $level . ' #' . $counts[$level],
                "H$level überspringt die vorherige Überschriftenebene H$previousLevel.",
                'Füge die fehlende Ebene ein oder wähle die passende Überschriftsebene.',
            );
        }
        $previousLevel = $level;
    }
    return $findings;
}

function normalizedText(string $text): string
{
    return trim(preg_replace('/[\s\p{Z}\p{Cf}]+/u', ' ', $text) ?? $text);
}

function linkLabel(DOMElement $link, DOMElement $root): string
{
    $label = normalizedText($link->getAttribute('aria-label'));
    if ($label !== '') {
        return $label;
    }

    $label = labelledByText($link, $root);
    if ($label !== '') {
        return $label;
    }

    $label = normalizedText($link->textContent);
    if ($label === '') {
        $imageLabels = [];
        foreach ($link->getElementsByTagName('img') as $image) {
            if ($image instanceof DOMElement && $image->hasAttribute('alt')) {
                $alt = normalizedText($image->getAttribute('alt'));
                if ($alt !== '') {
                    $imageLabels[] = $alt;
                }
            }
        }
        $label = normalizedText(implode(' ', $imageLabels));
    }
    return $label;
}

function labelledByText(DOMElement $link, DOMElement $root): string
{
    $labelledByValue = trim($link->getAttribute('aria-labelledby'));
    $labelledBy = [];
    if ($labelledByValue !== '') {
        $labelledBy = preg_split('/\s+/', $labelledByValue) ?: [];
    }
    $parts = [];
    if ($labelledBy !== []) {
        foreach ($root->getElementsByTagName('*') as $element) {
            if ($element instanceof DOMElement && in_array($element->getAttribute('id'), $labelledBy, true)) {
                $parts[] = $element->textContent;
            }
        }
    }
    return normalizedText(implode(' ', $parts));
}

/**
 * @return list<Finding>
 */
function checkLinkTexts(string $html, int $maxBytes = 65536): array
{
    $root = parseFragment($html, $maxBytes);
    $findings = [];
    $weakLabels = [
        'hier', 'hier klicken', 'klicken sie hier', 'mehr', 'mehr erfahren', 'weiter',
        'weiterlesen', 'click here', 'here', 'more', 'read more', 'link',
    ];
    foreach (elements($root, 'a') as $index => $link) {
        $label = linkLabel($link, $root);
        $element = 'a #' . ($index + 1);
        if ($label === '') {
            $findings[] = new Finding(
                Severity::error,
                $element,
                'Der Link hat keinen erkennbaren Linktext.',
                'Ergänze einen kurzen Linktext, der Ziel oder Zweck des Links benennt.',
            );
            continue;
        }

        if (in_array(mb_strtolower($label, 'UTF-8'), $weakLabels, true)) {
            $findings[] = new Finding(
                Severity::warning,
                $element,
                'Der Linktext „' . $label . '“ beschreibt das Ziel nicht ausreichend.',
                'Ersetze den allgemeinen Text durch eine aussagekräftige Ziel- oder Aktionsbeschreibung.',
            );
        }
    }
    return $findings;
}

function inspectImage(DOMElement $image, int $index): ImageReview
{
    $hasAlt = $image->hasAttribute('alt');
    $alt = $hasAlt ? $image->getAttribute('alt') : '';
    if (!$hasAlt) {
        $altStatus = 'missing';
    } elseif ($alt === '') {
        $altStatus = 'empty';
    } else {
        $altStatus = normalizedText($alt) === '' ? 'whitespace' : 'provided';
    }
    $purpose = strtolower($image->getAttribute('data-a11y-purpose'));
    $role = strtolower($image->getAttribute('role'));
    $hidden = strtolower($image->getAttribute('aria-hidden')) === 'true';

    if ($purpose === 'informative') {
        $classification = ImageRole::informative;
    } elseif ($purpose === 'decorative') {
        $classification = ImageRole::decorative;
    } elseif (in_array($role, ['presentation', 'none'], true) || $hidden || $altStatus === 'empty') {
        $classification = ImageRole::decorative;
    } elseif ($altStatus === 'provided') {
        $classification = ImageRole::informative;
    } else {
        $classification = ImageRole::needsReview;
    }

    return new ImageReview($index, $classification, $altStatus, $alt, $image->getAttribute('src'));
}

/**
 * The role is inferred from explicit review metadata or the alt attribute; a person
 * still needs to confirm whether the image is informative in its actual context.
 *
 * @return list<ImageReview>
 */
function classifyImages(string $html, int $maxBytes = 65536): array
{
    $images = [];
    foreach (elements(parseFragment($html, $maxBytes), 'img') as $index => $image) {
        $images[] = inspectImage($image, $index + 1);
    }
    return $images;
}

/**
 * @param list<ImageReview> $images
 * @return list<Finding>
 */
function imageFindings(array $images): array
{
    $findings = [];
    foreach ($images as $image) {
        $element = 'img #' . $image->index;
        if ($image->role === ImageRole::informative && $image->altStatus !== 'provided') {
            $findings[] = new Finding(
                Severity::error,
                $element,
                'Das informative Bild benötigt einen aussagekräftigen Alt-Text.',
                'Beschreibe knapp die für den Inhalt relevante Bildinformation; keine Dateinamen oder „Bild von“ verwenden.',
            );
        } elseif ($image->role === ImageRole::decorative && $image->altStatus !== 'empty') {
            $findings[] = new Finding(
                Severity::error,
                $element,
                'Ein dekoratives Bild muss mit einem leeren alt-Attribut (alt="") ausgegeben werden.',
                'Setze alt="" und entferne ein widersprüchliches data-a11y-purpose, falls das Bild doch informativ ist.',
            );
        } elseif ($image->role === ImageRole::needsReview) {
            $findings[] = new Finding(
                Severity::warning,
                $element,
                'Die Bildfunktion ist unklar; der Alt-Text fehlt oder besteht nur aus Leerzeichen.',
                'Entscheide im Bildkontext: informativ mit aussagekräftigem Alt-Text oder dekorativ mit alt="".',
            );
        } elseif ($image->role === ImageRole::informative) {
            $findings[] = new Finding(
                Severity::info,
                $element,
                'Alt-Text ist vorhanden; seine Relevanz muss im Bildkontext geprüft werden.',
                'Bestätige manuell, dass der Alt-Text Zweck und wichtige Information des Bildes vermittelt.',
            );
        } else {
            $findings[] = new Finding(
                Severity::info,
                $element,
                'Das Bild ist als dekorativ markiert und hat einen leeren Alt-Text.',
                'Prüfe manuell, dass das Bild keine Information oder Funktion vermittelt.',
            );
        }
    }
    return $findings;
}

function analyzeHtml(string $html, int $maxBytes = 65536): Report
{
    $images = classifyImages($html, $maxBytes);
    return new Report(
        [...checkHeadingOrder($html, $maxBytes), ...checkLinkTexts($html, $maxBytes), ...imageFindings($images)],
        $images,
    );
}

/** The same content fields and formatter as the public article. No authored HTML is trusted. */
function contentReleaseHtml(array $item): string
{
    $html = '<h1>' . \h($item['title']) . '</h1>';
    if ($item['excerpt'] !== '') { $html .= '<p>' . \h($item['excerpt']) . '</p>'; }
    return $html . \renderBody($item['body'], $item['body_format'] ?? 'plain');
}

function analyzeContent(array $item): Report
{
    // HTML escaping and markup expansion can exceed the raw editor field's 64 KiB.
    $report = analyzeHtml(contentReleaseHtml($item), 1024 * 1024);
    if (($item['body_format'] ?? 'plain') !== 'structured') { return $report; }
    $extra = [];
    foreach (\documentBlocks($item['body']) as $index => $block) {
        if ($block['kind'] === 'invalid-functional-block') {
            $extra[] = new Finding(Severity::error, 'Textblock ' . ($index + 1),
                'Der Funktionsblock ist unbekannt oder ungültig.',
                'Einen freigegebenen Block und dessen genau vorgesehene Textfelder verwenden.');
        } elseif ($block['kind'] === 'invalid-image') {
            $extra[] = new Finding(Severity::error, 'Textblock ' . ($index + 1),
                'Die Bildangabe ist ungültig.',
                'Bilder stehen allein in einer Zeile. Verwende ein lokales Rasterbild aus einem freigegebenen Bildordner, standardmäßig assets/images/.');
        } elseif ($block['kind'] === 'image' && !localContentImageExists($block['src'])) {
            $extra[] = new Finding(Severity::error, 'Textblock ' . ($index + 1),
                'Die angegebene lokale Bilddatei fehlt, liegt nicht im öffentlichen Bilderordner oder passt nicht zum Dateiformat.',
                'Lass das Rasterbild im vorgesehenen öffentlichen Ordner bereitstellen und überprüfe den Dateinamen.');
        }
    }
    return new Report([...$report->findings, ...$extra], $report->images);
}

function localContentImageExists(string $source): bool
{
    // $source comes only from document_image_block's allowlist, never from arbitrary HTML.
    $public = realpath(dirname(__DIR__) . '/public');
    if ($public === false) { return false; }
    $expected = $public . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $source);
    if (realpath($expected) !== $expected || !is_file($expected) || !is_readable($expected)) { return false; }
    $expectedTypes = [
        'avif'=>IMAGETYPE_AVIF, 'gif'=>IMAGETYPE_GIF, 'jpeg'=>IMAGETYPE_JPEG, 'jpg'=>IMAGETYPE_JPEG,
        'png'=>IMAGETYPE_PNG, 'webp'=>IMAGETYPE_WEBP,
    ];
    $expectedType = $expectedTypes[pathinfo($source, PATHINFO_EXTENSION)] ?? null;
    $image = @getimagesize($expected);
    return $expectedType !== null && is_array($image) && $image[2] === $expectedType &&
        $image[0] > 0 && $image[1] > 0;
}

function safePreviewHref(string $href): ?string
{
    $href = trim($href);
    if ($href === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $href) || str_starts_with($href, '//')) {
        return null;
    }
    $parts = parse_url($href);
    if (!is_array($parts)) { return null; }
    $scheme = $parts['scheme'] ?? null;
    if ($scheme === null) { return $href; }
    $scheme = strtolower($scheme);
    if (!in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) { return null; }
    if (in_array($scheme, ['http', 'https'], true) &&
        (!isset($parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass']))) {
        return null;
    }
    return $href;
}

function escapePreview(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function imagePlaceholder(ImageReview $image): string
{
    $role = match ($image->role) {
        ImageRole::informative => 'Informativ',
        ImageRole::decorative => 'Dekorativ',
        ImageRole::needsReview => 'Einordnung offen',
    };
    $altStatus = match ($image->altStatus) {
        'provided' => 'Alt-Text vorhanden: „' . $image->altText . '“',
        'empty' => 'Alt-Text leer (alt="")',
        'whitespace' => 'Alt-Text enthält nur Leerzeichen',
        default => 'Alt-Text fehlt',
    };
    $source = $image->source === '' ? 'Quelle fehlt' : $image->source;
    return '<figure class="release-image-card"><div class="release-image-placeholder" aria-hidden="true">Bildvorschau nicht geladen</div>' .
        '<figcaption><strong>Bild ' . $image->index . ': ' . $role . '</strong><br>' .
        escapePreview($altStatus) . '<br><code>' . escapePreview($source) . '</code></figcaption></figure>';
}

function renderPreviewAttributes(DOMElement $node, string $tag): string
{
    $attributes = '';
    $id = $node->getAttribute('id');
    if ($id !== '' && preg_match('/\A[A-Za-z][A-Za-z0-9_.:-]*\z/D', $id)) {
        $attributes .= ' id="' . escapePreview($id) . '"';
    }
    if ($tag === 'a') {
        $href = safePreviewHref($node->getAttribute('href'));
        if ($href !== null) {
            $attributes .= ' href="' . escapePreview($href) . '"';
        }
    }
    return $attributes;
}

function renderPreviewChildren(DOMElement $node, int &$imageIndex): string
{
    $children = [];
    foreach ($node->childNodes as $child) {
        $children[] = $child;
    }
    return renderPreviewNodes($children, $imageIndex);
}

/**
 * @param list<DOMNode> $nodes
 */
function renderPreviewNodes(array $nodes, int &$imageIndex): string
{
    $output = '';
    $allowed = [
        'a', 'article', 'blockquote', 'br', 'dd', 'details', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'img', 'li', 'ol', 'p', 'section', 'small',
        'span', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul',
    ];
    $blocked = ['base', 'embed', 'form', 'iframe', 'link', 'meta', 'object', 'script', 'style', 'svg', 'template'];

    foreach ($nodes as $node) {
        if ($node->nodeType === XML_TEXT_NODE) {
            $output .= escapePreview($node->nodeValue ?? '');
            continue;
        }
        if (!$node instanceof DOMElement) {
            continue;
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, $blocked, true)) {
            continue;
        }
        if ($tag === 'img') {
            $output .= imagePlaceholder(inspectImage($node, ++$imageIndex));
            continue;
        }
        $inner = renderPreviewChildren($node, $imageIndex);
        if (!in_array($tag, $allowed, true)) {
            $output .= $inner;
            continue;
        }
        $attributes = renderPreviewAttributes($node, $tag);
        if ($tag === 'br' || $tag === 'hr') {
            $output .= '<' . $tag . $attributes . '>';
        } else {
            $output .= '<' . $tag . $attributes . '>' . $inner . '</' . $tag . '>';
        }
    }
    return $output;
}

function renderSafePreview(string $html, int $maxBytes = 65536): string
{
    $root = parseFragment($html, $maxBytes);
    $imageIndex = 0;
    return renderPreviewChildren($root, $imageIndex);
}
