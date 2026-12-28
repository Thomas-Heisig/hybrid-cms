<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-atlas-editorial.php';

function readingMediaExpect(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function readingMediaFixture(string $id, string $file, string $title): array
{
    return ['media_id' => str_repeat($id, 32), 'file_id' => str_repeat($file, 64),
        'title' => $title, 'alt_text' => $title, 'creator' => 'Beispiel Urheber/in',
        'license' => 'Testlizenz'];
}

$cover = readingMediaFixture('a', '1', 'Titelbild');
$inline = readingMediaFixture('b', '2', 'Im Text');
$duplicateCover = readingMediaFixture('c', '1', 'Dasselbe Bild');
$duplicateInline = readingMediaFixture('d', '2', 'Dasselbe eingebettete Bild');
$supplemental = readingMediaFixture('e', '3', 'Ergänzende Abbildung');
$duplicateSupplemental = readingMediaFixture('f', '3', 'Duplikat der Ergänzung');
$images = splitAtlasSupplementalImages(
    [$cover, $inline, $duplicateCover, $duplicateInline, $supplemental, $duplicateSupplemental],
    [$inline], $cover['media_id']
);
readingMediaExpect($images === [$supplemental], 'Titelbild, Inline-Bild oder Dateiduplikat blieb in Zusatzgalerie.');
$audio = readingMediaFixture('1', 'a', 'Historischer Ton') + ['mime_type' => 'audio/mpeg', 'block_id' => 'abschnitt-2'];
$unanchoredAudio = array_merge($audio, ['block_id' => '']);
$video = readingMediaFixture('2', 'b', 'Film') + ['mime_type' => 'video/mp4', 'block_id' => ''];
$pdf = readingMediaFixture('3', 'c', 'Dokument') + ['mime_type' => 'application/pdf', 'block_id' => ''];
$invalid = readingMediaFixture('4', 'd', 'Nicht zugelassen') + ['mime_type' => 'application/javascript', 'block_id' => ''];
$groups = splitAtlasAttachmentGroups([$unanchoredAudio, $audio, $video, $pdf, $invalid]);
readingMediaExpect(count($groups['abschnitt-2']) === 1 && count($groups['']) === 2,
    'Ankerpriorität, doppelte Dateien oder erlaubte Medientypen fehlerhaft.');
$players = implode('', array_merge(...array_values($groups)));
readingMediaExpect(substr_count($players, '<audio ') === 1 && substr_count($players, '<video ') === 1
    && substr_count($players, 'preload="none"') === 2 && !str_contains($players, 'autoplay')
    && !str_contains($players, 'Nicht zugelassen') && str_contains($players, 'PDF herunterladen')
    && substr_count($players, 'Mediendetails und Quellenangaben') === 3 && !str_contains($players, 'src="http'),
    'Native, lokal verankerte Medienwiedergabe mit Quellennachweis fehlerhaft.');
readingMediaExpect(substr_count($players, 'atlas-media-player--audio') === 1
    && str_contains($groups['abschnitt-2'][0], 'atlas-media-player--audio')
    && !str_contains(implode('', $groups['']), 'atlas-media-player--audio'),
    'Nur die explizit verankerte Audiodatei darf das kompakte Audio-Layout erhalten.');
$page = ['body_format' => 'structured', 'body_json' => json_encode("## Erster Abschnitt\nText.\n## Zweiter Abschnitt\nText."),
    'page_layout' => null, 'role_key' => 'post', 'topic_ids' => [], 'public_fields' => [], 'public_evidence' => []];
$left = splitAtlasStartReading($page, $images);
readingMediaExpect(str_contains($left, 'class="atlas-reading-left"') && str_contains($left, 'class="atlas-reading-toc"')
    && strpos($left, 'class="atlas-reading-toc"') < strpos($left, 'id="atlas-abbildungen"')
    && substr_count($left, '<img ') === 1 && str_contains($left, 'Urheber: Beispiel Urheber/in')
    && str_contains($left, 'Bildquelle'), 'Zusatzabbildung unter Inhaltsnavigation oder Bildquellen fehlen.');
$right = splitAtlasArticleContext($page, [], [], $groups[''], 'medienwiedergabe');
readingMediaExpect(strpos($right, 'Quellenlage') < strpos($right, 'id="medienwiedergabe"')
    && substr_count($right, '<video ') === 1 && str_contains($right, 'Zum Artikelanfang'),
    'Medien unter Quellenlage oder Rücksprung zum Artikel fehlen.');
$noToc = $page;
$noToc['body_json'] = json_encode('Kurzer Text ohne Überschriften.');
readingMediaExpect(!str_contains(splitAtlasStartReading($noToc), 'atlas-reading-left')
    && str_contains(splitAtlasArticleContext($noToc, [], $images), 'id="atlas-abbildungen"'),
    'Kurze Beiträge müssen ihre Bilder unter Quellenlage statt einer leeren linken Spalte anbieten.');
readingMediaExpect(!str_contains(splitAtlasArticleJumpLinks($noToc), 'atlas-abbildungen')
    && str_contains(splitAtlasArticleJumpLinks($page, true, true), 'medienwiedergabe'),
    'Keine toten Sprunglinks auf fehlende Medien.');
echo "Atlas Lesemedien: OK\n";
