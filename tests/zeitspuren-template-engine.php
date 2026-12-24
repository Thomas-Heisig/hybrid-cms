<?php
declare(strict_types=1);
// No database, file write, credentials, or real historical content.
require_once __DIR__ . '/../app/content-model.php';
require_once __DIR__ . '/../app/design-presets.php';

function checkTemplate(bool $ok, string $msg): void {
    if (!$ok) { throw new RuntimeException($msg); }
}
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
use HybridCms\Content\StructuredItem;
use HybridCms\Content\StructuredType;
use HybridCms\Content\ContentStatus;

foreach (\HybridCms\Design\presets() as $key => $preset) {
    checkTemplate(\HybridCms\TemplateEngine\family($key) === ($key === 'zeitspuren' ? 'zeitspuren' : 'native'), 'Unexpected renderer');
}
\HybridCms\TemplateEngine\activate('theme-standard design-standard');
checkTemplate(!\HybridCms\Zeitspuren\active(), 'Existing template changed');
\HybridCms\TemplateEngine\activate('design-zeitspuren');
checkTemplate(\HybridCms\Zeitspuren\active(), 'Template not active');
checkTemplate(\HybridCms\Zeitspuren\viewKind(false, [], 'chronologie.php') === 'chronology', 'Chronology template missing');
checkTemplate(\HybridCms\Zeitspuren\viewKind(false, ['editorial_custom_type'=>'person'], 'index.php') === 'biography', 'Explicit biography missing');
$make = static fn(ContentStatus $status) => new StructuredItem(1, StructuredType::reference, $status, '', '', 'test-ort', 'Test <Ort>', '', '', 1);
$entry = ['meta'=>['kind'=>'place','verification'=>'verified','source_url'=>'https://www.openstreetmap.org/?mlat=50.25&mlon=9.4'], 'item'=>$make(ContentStatus::published)];
$pin = \HybridCms\Zeitspuren\verifiedPin($entry);
checkTemplate($pin !== null && $pin['lat'] === 50.25 && $pin['lon'] === 9.4, 'Published explicit pin not recognized');
foreach (['https://openstreetmap.org/#map=10/50/9','https://other.invalid/?mlat=50&mlon=9','https://user@openstreetmap.org/?mlat=50&mlon=9','https://openstreetmap.org/?mlat=91&mlon=9'] as $url) {
    $changed = $entry; $changed['meta']['source_url'] = $url;
    checkTemplate(\HybridCms\Zeitspuren\verifiedPin($changed) === null, 'Invented or unsuitable map coordinate accepted');
}
$draft = $entry; $draft['item'] = $make(ContentStatus::draft);
$uncertain = $entry; $uncertain['meta']['verification'] = 'unverified';
checkTemplate(\HybridCms\Zeitspuren\verifiedPin($draft) === null, 'Draft pin exposed');
checkTemplate(\HybridCms\Zeitspuren\verifiedPin($uncertain) === null, 'Unverified pin exposed');
ob_start(); \HybridCms\Zeitspuren\places([$entry,$draft]); $html = (string)ob_get_clean();
checkTemplate(str_contains($html, 'Test &lt;Ort&gt;') && !str_contains($html, 'Test <Ort>') && str_contains($html, 'Alle veröffentlichten Orte (1)'), 'Map labels unsafe or draft appeared');
echo "Zeitspuren template contract, map visibility and escaping passed\n";
