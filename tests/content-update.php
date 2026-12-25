<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/starter.php';
require_once __DIR__ . '/../app/content-update.php';

use HybridCms\ContentUpdate\ContentUpdateException;
use function HybridCms\ContentUpdate\compare;
use function HybridCms\ContentUpdate\decode;
use function HybridCms\ContentUpdate\pull;
use function HybridCms\ContentUpdate\validatedTopicAssignments;

function expect(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rejects(Closure $operation, string $test): void
{
    try {
        $operation();
    } catch (ContentUpdateException $error) {
        return;
    }
    throw new RuntimeException($test);
}

$entry = ['slug'=>'test-site','title'=>'Test','excerpt'=>'','body'=>'Fixture','type'=>'post','body_format'=>'plain'];
$bytes = json_encode(['format'=>'hybrid-cms-content-update-v1','entries'=>[$entry]], JSON_THROW_ON_ERROR);
$config = ['repository'=>'example/content-fixture','commit'=>str_repeat('a',40),
    'path'=>'content/inhalte.json','sha256'=>hash('sha256',$bytes)];
$transport = static function (string $url, int $max) use ($bytes): string {
    expect($url === 'https://raw.githubusercontent.com/example/content-fixture/' . str_repeat('a',40) . '/content/inhalte.json', 'fixed allowlist');
    expect($max === 1_048_576, 'bounded');
    return $bytes;
};
expect(decode(pull($config, $transport)) === [$entry], 'pinned transport');
rejects(static fn()=>pull(array_replace($config,['commit'=>'main']),$transport),'mutable commit');
rejects(static fn()=>pull(array_replace($config,['path'=>'data/../example.json']),$transport),'unexpected source path');
rejects(static fn()=>pull($config,static fn()=> '{}'),'unequal digest');
rejects(static fn()=>decode('{"format":"hybrid-cms-content-update-v1","entries":[{"slug":"fixture","status":"published"}]}'), 'publication flags prohibited');
rejects(static fn()=>decode(json_encode(['format'=>'hybrid-cms-content-update-v1','entries'=>[$entry,$entry]], JSON_THROW_ON_ERROR)), 'duplicate addresses');
$topics = ['primary'=>'regionalgeschichte','secondary'=>['orte']];
expect(validatedTopicAssignments([$entry], ['test-site'=>$topics]) === ['test-site'=>$topics], 'topic assignment retained');
rejects(static fn()=>validatedTopicAssignments([$entry], ['unknown'=>$topics]), 'unrelated topic assignment');
rejects(static fn()=>validatedTopicAssignments([$entry], ['test-site'=>['primary'=>'x','secondary'=>['x']]]), 'duplicate topic assignment');
$local = $entry + ['id'=>10,'status'=>'published'];
$site = ['content'=>[$local],'structured_content'=>[],'redirects'=>[],'working_drafts'=>[['content_id'=>10,'snapshot'=>$entry]]];
expect(compare([$entry],$site)['counts']['identical'] === 1, 'same content');
$proposal = array_replace($entry,['body'=>'New text']);
expect(compare([$proposal],$site)['counts']['changed'] === 1, 'different published text');
$site['working_drafts'][0]['snapshot']['body'] = 'Do not overwrite this editorial version';
expect(compare([$proposal],$site)['counts']['conflict'] === 1, 'editorial conflict');
$site['redirects'][] = ['old_path'=>'/old-route'];
expect(compare([array_replace($entry,['slug'=>'old-route'])],$site)['counts']['conflict'] === 1,'redirect conflict');
echo "PASS inert content envelope, pinned source, draft and redirect conflicts\n";
