<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
require __DIR__ . '/../app/starter.php';

use HybridCms\PublicReads\Snapshot;
use HybridCms\Content\StructuredType;
use HybridCms\Media as Media;

function requirePublicRead(bool $condition, string $message): void
{
    if (!$condition) { throw new LogicException($message); }
}

// Deterministic work-count regression, independent of host timing/noisy CI.
$first = new stdClass();
$other = new stdClass();
$loads = 0;
$loader = static function() use (&$loads): ?string { $loads++; return null; };
Snapshot::forRequest(false, 'GET', '/index.php');
for ($i = 0; $i < 300; $i++) {
    requirePublicRead(Snapshot::read('test.null', $loader, $first) === null, 'Null lookup changed');
}
requirePublicRead($loads === 1, '300 repeated public lookups must load once');
Snapshot::read('test.null', $loader, $other);
Snapshot::read('test.null', $loader);
Snapshot::read('test.null', $loader);
requirePublicRead($loads === 3, 'Store isolation or global read key failed');
Snapshot::forRequest(false, 'HEAD', '/chronologie.php');
Snapshot::read('test.null', $loader, $first);
requirePublicRead($loads === 4, 'A new public response must reload');
foreach ([[true, 'GET', '/admin.php'], [false, 'POST', '/index.php'], [false, 'GET', '/media.php'],
    [false, 'GET', '/archivbild.php'], [false, 'GET', '/content-api-v1.php']] as $request) {
    Snapshot::forRequest(...$request);
    requirePublicRead(!Snapshot::enabled(), 'Admin, mutation, API or protected delivery activated cache');
    Snapshot::read('test.null', $loader, $first);
}
requirePublicRead($loads === 9, 'Unscoped reads must stay fresh');
// The read-only audit is a separate, bounded scope even in CLI/admin. It
// must reuse negative and positive lookups and clear them on every exit.
Snapshot::duringPublicAudit(static function() use ($loader,$first): void {
    requirePublicRead(Snapshot::enabled(), 'Read-only audit did not establish its scope');
    for ($i=0;$i<300;$i++) { Snapshot::read('test.null',$loader,$first); }
});
requirePublicRead($loads===10 && !Snapshot::enabled(), 'Audit scope leaked or did not reuse reads');
try {
    Snapshot::duringPublicAudit(static function(): never { throw new RuntimeException('fixture'); });
} catch (RuntimeException) {}
requirePublicRead(!Snapshot::enabled(), 'Exceptional audit left a cache active');
Snapshot::read('test.null',$loader,$first);
requirePublicRead($loads===11, 'Read after audit must reload');


$store = starterStorage();
$classic = ['type'=>'page','status'=>'published','slug'=>'performance-public','title'=>'Public page',
    'excerpt'=>'Summary','body'=>'Public body','body_format'=>'plain'];
$page = $store->save(0, 0, $classic);
$store->save(0, 0, array_replace($classic, ['slug'=>'performance-private','status'=>'draft','title'=>'Private marker']));
$topic = $store->saveStructuredItem(0, 0, [
    'type'=>'topic','status'=>'published','slug'=>'performance-topic','title'=>'Public topic','summary'=>'','body'=>'',
], []);
$store->saveStructuredItem(0, 0, [
    'type'=>'chapter','status'=>'draft','slug'=>'performance-hidden','title'=>'Private chapter','summary'=>'','body'=>'',
], []);
$imageResource = imagecreatetruecolor(8, 8);
ob_start();
imagepng($imageResource);
$image = ob_get_clean();
if (!is_string($image)) { throw new LogicException('Could not create fixture PNG'); }
$metadata = ['alt_text'=>'Fixture photo','creator'=>'Fixture author','license'=>'CC0',
    'revision'=>Media\state($store)['revision']];
$media = Media\storeBytes($store, $image, 'performance-public.png', $metadata);
Media\update($store, array_replace($metadata, ['revision'=>Media\state($store)['revision'],
    'media_id'=>$media, 'media_version'=>Media\item($store, $media)['version']]), 'publish-media');
$hiddenMedia = Media\storeBytes($store, $image, 'performance-private.png', array_replace($metadata,
    ['revision'=>Media\state($store)['revision'], 'creator'=>Media\ARCHIVE_REVIEW_REQUIRED,
    'license'=>Media\ARCHIVE_REVIEW_REQUIRED]));

$run = static function() use ($store, $media, $hiddenMedia, $topic): void {
    requirePublicRead($store->publicPage('performance-public')['title'] === 'Public page', 'Public page changed');
    requirePublicRead($store->publicPage('performance-private') === null, 'Private page leaked');
    $items = $store->structuredItems(true);
    requirePublicRead(array_column($items, 'id') === [$topic], 'Hidden structured item leaked');
    requirePublicRead($store->structuredItems(true, StructuredType::topic)[0] === $items[0]
        || $store->structuredItems(true, StructuredType::topic)[0]->id === $topic, 'Typed projection changed');
    requirePublicRead($store->structuredItems(true, StructuredType::chapter) === [], 'Private chapter leaked');
    requirePublicRead(Media\publicItem($store, $media)['id'] === $media, 'Public media lookup changed');
    requirePublicRead(Media\publicItem($store, $hiddenMedia) === null, 'Unapproved media rights leaked');
};
Snapshot::end();
$start = hrtime(true);
for ($i = 0; $i < 300; $i++) { $run(); }
$uncached = (hrtime(true) - $start) / 1e6;
Snapshot::forRequest(false, 'GET', '/index.php');
$start = hrtime(true);
for ($i = 0; $i < 300; $i++) { $run(); }
$cached = (hrtime(true) - $start) / 1e6;

// An authenticated media editor uses a narrowly scoped public usage audit.
require_once __DIR__ . '/../app/media-usage.php';
$usageBody = '![Public fixture](media:' . $media . ")\n\n![Private fixture](media:" . $hiddenMedia . ')';
$store->save(0,0,['type'=>'post','status'=>'published','slug'=>'performance-media-usage','title'=>'Public reference',
    'excerpt'=>'','body'=>$usageBody,'body_format'=>'structured']);
$store->save(0,0,['type'=>'post','status'=>'draft','slug'=>'performance-hidden-usage','title'=>'Private reference',
    'excerpt'=>'','body'=>'![Fixture](media:' . $media . ')','body_format'=>'structured']);
Snapshot::forRequest(true,'GET','/admin.php');
[$usageIds] = Media\publicUsage($store);
requirePublicRead(!Snapshot::enabled() && isset($usageIds[$media]['index.php?seite=performance-media-usage'])
    && !isset($usageIds[$media]['index.php?seite=performance-hidden-usage']) && !isset($usageIds[$hiddenMedia]),
    'Media usage audit exposed draft or unapproved references, or left a scope active');
try {
    Media\publicUsage($store,[['url'=>new stdClass(),'title'=>'Fixture','page'=>'Fixture']]);
    throw new LogicException('Expected invalid audit reference to fail');
} catch (TypeError) {}
requirePublicRead(!Snapshot::enabled(), 'Failed usage audit left a cache active');

// Even an accidental in-process mutation ends the scope. Independent media
// delivery still calls uncached item()/fileFor() and enforces current rights.
$store->save($page, 1, array_replace($classic, ['status'=>'published', 'title'=>'Updated page']));
requirePublicRead(!Snapshot::enabled() && $store->publicPage('performance-public')['title'] === 'Updated page',
    'Classic write left a stale public projection');
Snapshot::forRequest(false, 'GET', '/structured.php');
requirePublicRead(count($store->structuredItems(true)) === 1, 'Topic fixture unavailable');
$store->saveStructuredItem($topic, 1, ['status'=>'withdrawn'], []);
requirePublicRead(!Snapshot::enabled() && $store->structuredItems(true) === [],
    'Structured write left a stale projection');
Snapshot::forRequest(false, 'GET', '/chronologie.php');
requirePublicRead(Media\publicItem($store, $media) !== null, 'Media fixture unavailable');
Media\update($store, ['revision'=>Media\state($store)['revision'], 'media_id'=>$media,
    'media_version'=>Media\item($store,$media)['version']], 'withdraw-media');
requirePublicRead(!Snapshot::enabled() && Media\publicItem($store, $media) === null
    && Media\item($store,$media,true) === null, 'Withdrawn media remained public');
[$afterWithdrawal] = Media\publicUsage($store);
requirePublicRead(!Snapshot::enabled() && !isset($afterWithdrawal[$media]), 'Media usage remained after a rights withdrawal');
Snapshot::end();

// Installations using the optional unified projection share the same scope;
// synthetic data never touches a real site or its version history.
if (function_exists('HybridCms\\UnifiedContent\\publicRecords')) {
    $record = ['slug'=>'canonical-public','canonical_id'=>1,'source_system'=>'classic','source_id'=>1,
        'type'=>'page','title'=>'Public canonical marker','status'=>'published','working_draft'=>['secret'=>'private']];
    $data = ['schema'=>1,'records'=>[$record, array_replace($record, ['slug'=>'canonical-private','canonical_id'=>2,'status'=>'draft'])],
        'relations'=>[], 'versions'=>[], 'aliases'=>[]];
    \HybridCms\UnifiedContent\saveCanonicalDataArray($data);
    \HybridCms\UnifiedContent\saveState(['records'=>$data['records'], 'counts'=>['classic'=>2,'structured'=>0]]);
    Snapshot::forRequest(false, 'GET', '/index.php');
    for ($i = 0; $i < 300; $i++) {
        $rows = \HybridCms\UnifiedContent\publicRecords();
        requirePublicRead(count($rows) === 1 && !array_key_exists('working_draft',$rows[0]),
            'Canonical private content or working draft leaked');
        requirePublicRead(\HybridCms\UnifiedContent\publicRecordBySlug('canonical-private') === null
            && count(\HybridCms\UnifiedContent\publicRecords('page')) === 1,
            'Canonical filtering changed');
    }
    $data['records'][0]['status'] = 'withdrawn';
    \HybridCms\UnifiedContent\saveCanonicalDataArray($data);
    requirePublicRead(!Snapshot::enabled() && \HybridCms\UnifiedContent\publicRecords() === [],
        'Canonical write left a stale projection');
}

// A SQL LIMIT counts pinned candidates, not visible results. A hidden
// candidate between visible ones must not terminate the public cursor.
// Deliberate inconsistent fixture only: never mutate a real installation.
Snapshot::end();
$windowIds=[];
foreach (['first','hidden','last'] as $suffix) {
    $id=$store->save(0,0,['type'=>'post','status'=>'published','slug'=>'window-'.$suffix,
        'title'=>'Window '.$suffix,'body'=>'Fixture','body_format'=>'plain','excerpt'=>'']);
    $windowIds[$suffix]=$id;
}
$cfg=starterReadJson(starterPrivateFile('storage.json'),4096);
if (($cfg['driver']??null)==='sqlite') {
    $pdo=starterSqliteConnect();
    $q=$pdo->prepare('SELECT v.id,v.snapshot FROM content c JOIN cms_content_versions v ON v.id=c.published_version_id WHERE c.id=?');
    $q->execute([$windowIds['hidden']]);$pin=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($pin)) throw new LogicException('Fixture pin absent');
    $snapshot=json_decode($pin['snapshot'],true,64,JSON_THROW_ON_ERROR);
    $snapshot['status']='draft';
    $q=$pdo->prepare('UPDATE cms_content_versions SET snapshot=? WHERE id=?');
    $q->execute([json_encode($snapshot,JSON_THROW_ON_ERROR),$pin['id']]);
} else {
    $row=$store->editorPage($windowIds['hidden']);
    $store->save($windowIds['hidden'],(int)$row['version'],array_replace($row,['status'=>'draft','withdraw'=>true]));
}
requirePublicRead($store->publicPage('window-hidden')===null,'Hidden pinned candidate leaked');
foreach ([null,'post'] as $type) {
    $page=$store->publicContentWindow($windowIds['first']-1,2,$type);
    requirePublicRead(array_column($page,'id')===[$windowIds['first'],$windowIds['last']],
        'Hidden pinned candidate caused a short public page');
    $next=$store->publicContentWindow($windowIds['last'],2,$type);
    requirePublicRead($next===[],'Public cursor repeated earlier records');
}
printf("300 fixture reads uncached %.2f ms, public read scope %.2f ms (informational); deterministic 300 -> 1 loader calls; rights, drafts and writes verified.\n",
    $uncached, $cached);
