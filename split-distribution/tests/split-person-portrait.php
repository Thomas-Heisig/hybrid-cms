<?php
declare(strict_types=1);
require dirname(__DIR__) . '/core/app/split-runtime.php';
require dirname(__DIR__) . '/core/app/split-person-directory.php';

function portraitExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$portrait = ['media_id'=>str_repeat('a',32),'file_id'=>str_repeat('b',64),
    'title'=>'Beispielperson – Porträt','alt_text'=>'Beispielperson','creator'=>'Fotograf unbekannt',
    'usage_role'=>'cover','storage_key'=>'test'];
$page = ['role_key'=>'person','title'=>'Beispielperson','public_media'=>[$portrait]];
portraitExpect(splitPersonPortrait($page) === $portrait, 'Freigegebenes Titelporträt fehlt');
portraitExpect(str_contains(splitRenderPersonPortrait($page, 'index.php?seite=test'), 'person-portrait--card'), 'Verzeichniskarte fehlt');
portraitExpect(str_contains(splitRenderPersonPortrait($page), 'atlas-image-zoom'), 'Originalbild-Link fehlt');
foreach (['Denkmal','Gruppenfoto','Bild eines Hauses'] as $name) {
    $notPortrait = $page;
    $notPortrait['public_media'] = [array_replace($portrait, ['title'=>$name,'alt_text'=>$name])];
    portraitExpect(splitPersonPortrait($notPortrait) === null, 'Falsches Porträt: ' . $name);
}
$ai = $page;
$ai['public_media'] = [array_replace($portrait, ['creator'=>'KI-generiertes Porträt'])];
portraitExpect(splitPersonPortrait($ai) === null, 'KI-Porträt wurde als echtes Bild behandelt');
$draft = $page;
$draft['public_media'] = [];
portraitExpect(str_contains(splitRenderPersonPortrait($draft), 'person-portrait-empty'), 'Neutraler Platzhalter fehlt');
echo "Personenporträt-Tests erfolgreich.\n";
