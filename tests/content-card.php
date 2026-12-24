<?php
declare(strict_types=1);
require __DIR__ . '/../app/format.php';
require __DIR__ . '/../app/article-presentation.php';
function requireCard(bool $check, string $message): void
{
    if (!$check) { throw new RuntimeException($message); }
}
$calls = [];
$resolve = static function(string $ref, string $alt) use (&$calls): array {
    $calls[] = $ref;
    return match ($ref) {
        'media:12' => ['kind'=>'unavailable'],
        'media:15' => ['kind'=>'media', 'id'=>15],
        'media:16' => ['kind'=>'media', 'id'=>16, 'card_reuse'=>false],
        default => ['kind'=>'none'],
    };
};
requireCard(cmsCardNarrativeImage("!{decorative}(media:14)\n![privat](media:12)\n![freigegeben](media:15)", 'structured', $resolve)
    === ['kind'=>'unavailable'], 'Blocked first informative image cannot be replaced with another photo.');
requireCard($calls === ['media:12'], 'Decorative image is not a candidate.');
requireCard(cmsCardNarrativeImage('![freigegeben](media:15)', 'structured', $resolve) === ['kind'=>'media','id'=>15], 'Informative reference.');
requireCard(cmsCardNarrativeImage('![freigegeben](media:15)', 'plain', $resolve) === ['kind'=>'none'], 'Plain text stays plain.');
requireCard(cmsCardClassicImage(['image'=>'media:12','body'=>'![freigegeben](media:15)','body_format'=>'structured'], $resolve)
    === ['kind'=>'unavailable'], 'Explicit unavailable image wins over content image.');
requireCard(!cmsCardMediaReuseAllowed(['creator'=>'Fotograf nicht ausgewiesen; Quelle: Diavortrag',
    'license'=>'Nutzerfreigabe zur Veröffentlichung; Lizenz im Original nicht ausgewiesen']), 'Explicit unknown metadata cannot become a cover.');
requireCard(cmsCardMediaReuseAllowed(['creator'=>'Fotograf', 'license'=>'CC BY-SA 3.0']), 'A named creator and open-license label stay eligible.');
requireCard(cmsCardNarrativeImage("![Ungeklärt](media:16)\n![Freigegeben](media:15)", 'structured', $resolve)
    === ['kind'=>'media','id'=>15], 'Skip an explicitly unverified rights candidate in a narrative and use the next eligible image.');
requireCard(cmsCardNarrativeImage('![Ungeklärt](media:16)', 'structured', $resolve)
    === ['kind'=>'unavailable'], 'A narrative without a later eligible image uses the rights placeholder.');
requireCard(cmsCardImageMarkup(['kind'=>'media','id'=>16,'card_reuse'=>false]) === cmsCardImageMarkup(['kind'=>'unavailable']),
    'An explicit unverified cover cannot expose its media ID in the card.');
requireCard(cmsCardReference('https://example.invalid/private.png') === ['kind'=>'unavailable'], 'Remote/unapproved path rejected.');
requireCard(cmsCardReference('assets/images/does-not-exist-card-fixture.png') === ['kind'=>'unavailable'], 'Missing local image rejected.');
requireCard(cmsCardImageMarkup(['kind'=>'unavailable']) === cmsCardImageMarkup(['kind'=>'unavailable','id'=>12,'src'=>'secret']), 'Unavailable descriptor cannot leak ID or URL.');
requireCard(str_contains(cmsCardImageMarkup(['kind'=>'illustration','src'=>'assets/example.svg']), 'kein Bildbeleg'), 'Illustration must be labelled.');
requireCard(str_contains(cmsCardImageMarkup(['kind'=>'local','src'=>'assets/example.jpg','related'=>true]), 'kein eigener Bildbeleg'), 'Related image must be labelled.');
requireCard(str_contains(cmsCardLink('index.php?seite=x','<script>','Text','Quelle',['kind'=>'none']), '&lt;script&gt;'), 'Card title is escaped.');
echo "PASS: rights distinction, decorative image exclusion, explicit reference, safe markup and labels.\n";
