<?php
declare(strict_types=1);

require __DIR__ . '/../app/accessibility.php';
require __DIR__ . '/../app/format.php';

use HybridCms\Accessibility\ImageRole;
use HybridCms\Accessibility\Severity;
use function HybridCms\Accessibility\analyzeHtml;
use function HybridCms\Accessibility\checkHeadingOrder;
use function HybridCms\Accessibility\checkLinkTexts;
use function HybridCms\Accessibility\classifyImages;
use function HybridCms\Accessibility\linkLabel;
use function HybridCms\Accessibility\parseFragment;
use function HybridCms\Accessibility\renderSafePreview;
use function HybridCms\Accessibility\safePreviewHref;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$fence = str_repeat(chr(96), 3);
$document = "# Zugang\r\n- erster Punkt\r\n- zweiter Punkt\r\n1. Nummeriert\r\n٢. Keine Liste\r\n" .
    "> Zitat\r\n" . $fence . "\r\n# Nur Quelltext\r\n" . $fence .
    "\r\n!{decorative}(assets/images/trenner.png)\r\n## Details\r\n[Interner Link](index.php?seite=details)";
$formatted = renderBody($document, 'structured');
expect($formatted === '<h2 id="abschnitt-1">Zugang</h2><ul><li>erster Punkt</li><li>zweiter Punkt</li></ul>' .
    '<ol><li>Nummeriert</li></ol><p>٢. Keine Liste</p><blockquote><p>Zitat</p></blockquote>' .
    '<pre><code># Nur Quelltext</code></pre><p><img src="assets/images/trenner.png" alt="" ' .
    'data-a11y-purpose="decorative"></p><h3 id="abschnitt-2">Details</h3>' .
    '<p><a href="index.php?seite=details">Interner Link</a></p>', 'Structured rendering or ASCII list grammar changed');
expect(renderBody('<b>Nur Text</b>') === '<p>&lt;b&gt;Nur Text&lt;/b&gt;</p>', 'Plain text rendered markup');
expect(renderBody("Einleitung\n" . $fence . "\nOffener Quellblock", 'structured') ===
    '<p>Einleitung</p><pre><code>Offener Quellblock</code></pre>', 'Unclosed code fence changed');


// Imported prose, editorial sources and local public links use one safe renderer.
$legacy = "#### Einleitung\n\n*Quellentitel* und **Hervorhebung**\n\n"
    . "1. Erste Quelle\n\n2. Zweite Quelle\n\n"
    . "##### Ergänzung\n\n#### Nächster Abschnitt\n\n# Bestehender Abschnitt\n"
    . "[Chronologie](structured.php?slug=ereignis#abschnitt-1) · [Themen](topics.php?slug=geschichte)"
    . " · [Übersicht](chronologie.php) · [Archiv](bilderbibliothek.php?bild=7) · [Sprung](#abschnitt-1)";
$legacyHtml = renderBody($legacy, 'structured');
expect(str_contains($legacyHtml, '<h2 id="unterabschnitt-1">Einleitung</h2>') &&
    str_contains($legacyHtml, '<h3 id="unterabschnitt-2">Ergänzung</h3>') &&
    str_contains($legacyHtml, '<h2 id="unterabschnitt-3">Nächster Abschnitt</h2>') &&
    str_contains($legacyHtml, '<h2 id="abschnitt-1">Bestehender Abschnitt</h2>'),
    'Legacy headings must be readable, hierarchical and preserve older anchor IDs');
expect(str_contains($legacyHtml, '<em>Quellentitel</em> und <strong>Hervorhebung</strong>') &&
    str_contains($legacyHtml, '<ol><li>Erste Quelle</li><li>Zweite Quelle</li></ol>'),
    'Editorial emphasis or imported spaced source list is not formatted');
expect(str_contains($legacyHtml, '<a href="structured.php?slug=ereignis#abschnitt-1">Chronologie</a>') &&
    str_contains($legacyHtml, '<a href="topics.php?slug=geschichte">Themen</a>') &&
    str_contains($legacyHtml, '<a href="chronologie.php">Übersicht</a>') &&
    str_contains($legacyHtml, '<a href="bilderbibliothek.php?bild=7">Archiv</a>') &&
    str_contains($legacyHtml, '<a href="#abschnitt-1">Sprung</a>'),
    'Allowed public CMS links are rendered as text instead of real links');
expect(str_contains(tableOfContents($legacy, 'structured'), 'href="#unterabschnitt-1"') &&
    str_contains(tableOfContents($legacy, 'structured'), 'href="#abschnitt-1"'),
    'Existing and new heading anchors must both appear in contents list');
expect(renderBody('Besucher*innen und Autor*innen', 'structured') ===
    '<p>Besucher*innen und Autor*innen</p>', 'Literal gender stars were interpreted as emphasis');
foreach (['admin.php?bereich=inhalte', '../structured.php?slug=x', '//example.org/x',
    'javascript:alert', 'data:text/html,test', 'https://user@example.com/test'] as $badHref) {
    expect(!validDocumentLink($badHref) && !str_contains(inlineText('[Link](' . $badHref . ')'), '<a '),
        'Unsafe or non-public relative route was rendered: ' . $badHref);
}
expect(inlineText('*<script>*') === '<em>&lt;script&gt;</em>', 'Emphasis introduced unsafe raw HTML');

$validHeadings = checkHeadingOrder('<h1>Titel</h1><h2>Kapitel</h2><h3>Abschnitt</h3><h2>Weiteres Kapitel</h2>');
expect($validHeadings === [], 'Valid heading hierarchy reported a finding');

$invalidHeadings = checkHeadingOrder('<h1>Titel</h1><h3>Übersprungene Ebene</h3><h1>Zweite Hauptüberschrift</h1>');
expect(count(array_filter($invalidHeadings, static fn($finding): bool => $finding->severity === Severity::error)) === 2,
    'Skipped heading level and multiple H1 were not both reported');
expect(count(checkHeadingOrder('<h2>Hauptinhalt fehlt</h2>')) >= 1, 'Missing H1 was not reported');

expect(checkLinkTexts('<a href="/themen">Alle Themen anzeigen</a>') === [], 'Descriptive link text was rejected');
$linkFindings = checkLinkTexts('<a href="/themen">Hier klicken</a><a href="/kontakt"></a>');
expect(count($linkFindings) === 2, 'Vague and empty link texts were not reported');
expect($linkFindings[0]->severity === Severity::warning && $linkFindings[1]->severity === Severity::error,
    'Link text findings have unexpected severities');
expect(checkLinkTexts('<a href="/diagramm"><img src="diagramm.png" alt="Ablauf der Datensicherung"></a>') === [],
    'An informative image alt text was not accepted as link text');

$labelRoot = parseFragment(
    '<span id="first">Erster</span><span id="second">Zweiter</span>' .
    '<a aria-label=" Vorrang " aria-labelledby="second first">Text<img alt="Bild"></a>' .
    '<a aria-labelledby="second first">Text<img alt="Bild"></a>' .
    '<a aria-labelledby="missing">Text<img alt="Bild"></a>' .
    '<a aria-labelledby="missing"><img alt="  "><img alt=" Bildtext "></a>'
);
$labelLinks = $labelRoot->getElementsByTagName('a');
expect(linkLabel($labelLinks->item(0), $labelRoot) === 'Vorrang', 'aria-label must take precedence');
expect(linkLabel($labelLinks->item(1), $labelRoot) === 'Erster Zweiter', 'Referenced labels changed order or priority');
expect(linkLabel($labelLinks->item(2), $labelRoot) === 'Text', 'Link text fallback changed');
expect(linkLabel($labelLinks->item(3), $labelRoot) === 'Bildtext', 'Image alt fallback changed');

$images = classifyImages(
    '<img src="chart.png" data-a11y-purpose="informative" alt="Verkäufe steigen">' .
    '<img src="ornament.png" alt="">' .
    '<img src="unknown.png">' .
    '<img src="blank.png" alt="   ">'
);
expect(count($images) === 4, 'Image count is incorrect');
expect($images[0]->role === ImageRole::informative && $images[0]->altStatus === 'provided',
    'Informative image with alt text was not classified');
expect($images[1]->role === ImageRole::decorative && $images[1]->altStatus === 'empty',
    'Decorative image with empty alt was not classified');
expect($images[2]->role === ImageRole::needsReview && $images[2]->altStatus === 'missing',
    'Image without alt text was not flagged for classification');
expect($images[3]->role === ImageRole::needsReview && $images[3]->altStatus === 'whitespace',
    'Whitespace-only alt text was not flagged');

$report = analyzeHtml(
    '<h1>Vorschau</h1><img src="chart.png" data-a11y-purpose="informative" alt="">' .
    '<img src="ornament.png" role="presentation">'
);
expect(count(array_filter($report->findings, static fn($finding): bool => $finding->severity === Severity::error)) === 2,
    'Missing informative alt or decorative empty alt was not reported');
expect(count($report->images) === 2 && !property_exists($report, 'conformant'),
    'Report shape is incorrect or makes a conformance claim');

$preview = renderSafePreview(
    '<h1>Vorschau</h1><img src="https://tracking.example/image.png" alt="">' .
    '<script>alert(1)</script><a href="javascript:alert(1)" onclick="alert(1)">Link</a>'
);
expect(str_contains($preview, 'Bildvorschau nicht geladen'), 'Image status placeholder is missing');
expect(!str_contains($preview, '<script') && !str_contains($preview, 'onclick=') &&
    !str_contains($preview, 'javascript:') && !str_contains($preview, 'src="https://'),
    'Unsafe preview content or an external image source was retained');

foreach (['/relative', '#section', 'https://example.com/path', 'mailto:test@example.com', 'tel:+49123'] as $href) {
    expect(safePreviewHref($href) === $href, 'Safe preview link was rejected: ' . $href);
}
foreach (['', '//example.com', 'javascript:alert(1)', 'https://user@example.com', '/bad path', '/bad\\path'] as $href) {
    expect(safePreviewHref($href) === null, 'Unsafe preview link was retained: ' . $href);
}
$nestedPreview = renderSafePreview(
    '<custom><a id="valid-id" href="/path?x=1&amp;y=2">Text</a><script>hidden</script>' .
    '<img alt=""><section id="invalid id"><img alt="Bild"></section></custom>'
);
expect(str_contains($nestedPreview, '<a id="valid-id" href="/path?x=1&amp;y=2">Text</a>') &&
    !str_contains($nestedPreview, '<custom>') && !str_contains($nestedPreview, '<script') &&
    !str_contains($nestedPreview, '>hidden<') &&
    !str_contains($nestedPreview, 'invalid id') && str_contains($nestedPreview, 'Bild 1:') &&
    str_contains($nestedPreview, 'Bild 2:'), 'Nested preview rendering changed');

$linkPreview = renderSafePreview(
    '<h1>Vorschau</h1><a href="https://example.test:99999/plan">Ungültige Adresse</a>' .
    '<a href="https://example.test/plan">Gültige Adresse</a>'
);
expect(str_contains($linkPreview, '<a>Ungültige Adresse</a>') &&
    str_contains($linkPreview, '<a href="https://example.test/plan">Gültige Adresse</a>'),
    'A malformed URL should remain readable without its link; the valid link must not change');

echo "PASS accessibility release check\n";
