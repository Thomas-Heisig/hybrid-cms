<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-format.php';
require_once dirname(__DIR__) . '/core/app/split-release-check.php';

function nativeInlineExpect(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}
$id = '0123456789abcdef0123456789abcdef';
$unapproved = str_repeat('b', 32);
$unattached = str_repeat('c', 32);
$legacy = documentBlocks('![Historisch](media:123)', false);
nativeInlineExpect($legacy[0]['kind'] === 'media-image' && $legacy[0]['media_id'] === 123,
    'Klassische numerische Bildsyntax geändert.');
nativeInlineExpect(documentBlocks('![Native](media:' . $id . ')', false)[0]['kind'] === 'invalid-image',
    'Split-Erweiterung darf klassische Grammatik nicht verändern.');
$blocks = splitDocumentBlocks("Text.\n\n![Kontext](media:" . strtoupper($id) . ")\n\n"
    . '!{decorative}(media:' . $id . ")\n\n![Falsch](media:" . $id . "x)\n\n"
    . "```\n![Code](media:" . $id . ")\n```");
nativeInlineExpect($blocks[1] === ['kind' => 'media-image', 'media_id' => $id,
        'decorative' => false, 'alt' => 'Kontext']
    && $blocks[2]['kind'] === 'media-image' && $blocks[2]['decorative']
    && $blocks[3]['kind'] === 'invalid-image' && $blocks[4]['kind'] === 'code',
    'Native Bildsyntax, dekorative Bilder, ungültige Kennung oder Codeabgrenzung fehlerhaft.');
foreach ([
    '![Falsch](media:' . substr($id, 1) . ')',
    '![Falsch](media:' . str_repeat('g', 32) . ')',
    '![Falsch](media:' . $id . '?x=1)',
    '![Falsch](media:' . $id . ') <img src=x>',
    '![Falsch](media:' . $id . '/../../secret)',
] as $invalid) {
    nativeInlineExpect(splitDocumentBlocks($invalid)[0]['kind'] === 'invalid-image', 'Ungültige Referenz akzeptiert.');
}
$media = ['media_id' => $id, 'file_id' => str_repeat('d', 64), 'alt_text' => 'Katalogbild',
    'title' => 'Native Abbildung', 'creator' => 'Testurheber', 'license' => 'Testlizenz'];
$body = "Einleitung.\n\n![Kontext <script>alert(1)</script>](media:" . $id
    . ")\n\n![Nicht freigegeben](media:" . $unapproved . ")\n\n"
    . '![Nicht zugeordnet](media:' . $unattached . ")\n\n!{decorative}(media:" . $id . ")\n\nEnde.";
$json = json_encode($body, JSON_THROW_ON_ERROR);
$db = new PDO('sqlite::memory:');
$resolved = splitInlineLegacyMedia($db, 'test', $json, 'structured', [$media]);
nativeInlineExpect(array_keys($resolved) === [$id], 'Ein nicht freigegebenes oder nicht zugeordnetes Medium wurde aufgelöst.');
$html = splitRenderStructuredBody($body, $resolved);
nativeInlineExpect(substr_count($html, '<img ') === 2
    && substr_count($html, 'Bildverweis noch nicht freigegeben.') === 2
    && str_contains($html, 'alt="Kontext &lt;script&gt;alert(1)&lt;/script&gt;"')
    && !str_contains($html, '<script>') && str_contains($html, 'alt=""')
    && !str_contains($html, 'media.php?id=' . $unapproved) && !str_contains($html, 'media.php?id=' . $unattached),
    'Sichere Inline-Ausgabe, Alt-Text und Rechtegrenze fehlerhaft.');
$gallery = splitInlineGalleryItems($json, 'structured', $resolved);
nativeInlineExpect(count($gallery) === 1 && $gallery[0]['media_id'] === $id
    && $gallery[0]['alt_text'] === 'Kontext <script>alert(1)</script>',
    'Galerie darf nur informative, freigegebene und verknüpfte Bilder enthalten.');
nativeInlineExpect(splitInlineLegacyMedia($db, 'test', $json, 'structured', [$media], []) === [],
    'Vorschau-Medien fehlen in expliziter URL-Freigabe, wurden aber trotzdem gezeigt.');
$preview = splitInlineLegacyMedia($db, 'test', $json, 'structured', [$media], [$id => 'admin-media.php?asset=' . $id . '&file=0']);
nativeInlineExpect(isset($preview[$id]) && str_starts_with($preview[$id]['inline_url'], 'admin-media.php?'),
    'Geschützte Vorschau verliert freigegebenes natives Medium.');
$validReport = splitReleaseTextReport('Titel', '', json_encode('![Kontext](media:' . $id . ')', JSON_THROW_ON_ERROR), 'structured');
$invalidReport = splitReleaseTextReport('Titel', '', json_encode('![Fehler](media:' . $id . 'x)', JSON_THROW_ON_ERROR), 'structured');
$bad = static fn($report): bool => count(array_filter($report->findings,
    static fn($finding): bool => $finding->severity === \HybridCms\Accessibility\Severity::error
        && str_contains($finding->message, 'Bildangabe'))) > 0;
nativeInlineExpect(!$bad($validReport) && $bad($invalidReport), 'Freigabecheck muss nur malformed native Bildangabe abweisen.');
echo "Native Inline-Medien: OK\n";
