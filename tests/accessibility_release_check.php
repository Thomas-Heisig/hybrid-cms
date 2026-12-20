<?php
declare(strict_types=1);

require __DIR__ . '/../app/accessibility.php';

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
    '<span id="first">Erstes</span><span id="second">Zweites</span>' .
    '<a aria-label=" Vorrang " aria-labelledby="first">Text<img alt="Bild"></a>' .
    '<a aria-labelledby="second first">Text<img alt="Bild"></a>' .
    '<a aria-labelledby="missing">Text<img alt="Bild"></a>' .
    '<a aria-labelledby=" "><img alt="  "><img alt=" Bild eins "><img alt="Bild zwei"></a>'
);
$links = $labelRoot->getElementsByTagName('a');
expect(linkLabel($links->item(0), $labelRoot) === 'Vorrang', 'aria-label did not take precedence');
expect(linkLabel($links->item(1), $labelRoot) === 'Erstes Zweites', 'aria-labelledby order or precedence changed');
expect(linkLabel($links->item(2), $labelRoot) === 'Text', 'Link text fallback changed');
expect(linkLabel($links->item(3), $labelRoot) === 'Bild eins Bild zwei', 'Image alt fallback changed');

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

$safeHrefs = ['/path?x=1', '#section', 'https://example.org/path', 'mailto:test@example.org', 'tel:+49123'];
foreach ($safeHrefs as $href) {
    expect(safePreviewHref(' ' . $href . ' ') === $href, 'Safe preview link was changed: ' . $href);
}
foreach (['', '//example.org', 'javascript:alert(1)', 'https://user@example.org', '/bad path', '/bad\\path'] as $href) {
    expect(safePreviewHref($href) === null, 'Unsafe preview link was accepted: ' . $href);
}

$nestedPreview = renderSafePreview(
    '<div id="valid-id"><custom><a href="/safe?a=1&amp;b=2">Text</a>' .
    '<img alt=""><script><img alt=""></script><span id="bad id">Ende</span><img alt=""></custom><br></div>'
);
expect(str_contains($nestedPreview, '<div id="valid-id"><a href="/safe?a=1&amp;b=2">Text</a>'),
    'Allowed preview elements or attributes changed');
expect(!str_contains($nestedPreview, '<custom') && !str_contains($nestedPreview, 'bad id') &&
    !str_contains($nestedPreview, '<script') && str_contains($nestedPreview, '<span>Ende</span>') &&
    str_contains($nestedPreview, 'Bild 1:') && str_contains($nestedPreview, 'Bild 2:') &&
    !str_contains($nestedPreview, 'Bild 3:') && str_ends_with($nestedPreview, '<br></div>'),
    'Nested preview filtering or image numbering changed');

echo "PASS accessibility release check\n";
