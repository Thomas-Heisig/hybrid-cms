<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/versions.php';
require_once __DIR__ . '/../app/content-model.php';
require_once __DIR__ . '/../app/visibility.php';
if (is_file(__DIR__ . '/../app/editorial-model.php')) {
    require_once __DIR__ . '/../app/editorial-model.php';
}

use HybridCms\EditorialWorkflowSchema as W;
use HybridCms\Content as C;
use HybridCms\Versions as V;

function requireProjection(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
}
function rejectedProjection(callable $operation): void
{
    try { $operation(); }
    catch (W\WorkflowSchemaException) { return; }
    throw new RuntimeException('Invalid or unsupported workflow input accepted.');
}
$meta = [
    'editorial_custom_type'=>'example',
    'editorial_custom_fields'=>['_show_in_main_menu'=>'1','source-name'=>'Fixture'],
    'editorial_lifecycle'=>'approved',
    'editorial_publish_at'=>'2027-01-15T09:00+01:00',
    'editorial_expires_at'=>'2027-01-15T10:00+01:00',
    'editorial_trashed'=>'',
];
$shuffled=array_reverse($meta,true) + ['password_hash'=>'NOT_A_WORKFLOW_FIELD'];
requireProjection(W\snapshotFields($shuffled)===$meta,'Known fields/order changed');
requireProjection(W\snapshotFields([])===[],'Missing history metadata was invented');
$old=['editorial_lifecycle'=>'draft','editorial_publish_at'=>'2000-01-01T00:00'];
requireProjection(W\projectSnapshot($old+['title'=>'Fixture'],['editorial_lifecycle'=>'approved'])
    ===['title'=>'Fixture','editorial_lifecycle'=>'approved'],'Working metadata contaminated pinned snapshot');
requireProjection(W\snapshotFields($old)===$old,'Historical raw values were silently reinterpreted');
$classic=['title'=>'Original','slug'=>'fixture','excerpt'=>'','body'=>'Fixture','type'=>'page','status'=>'published','body_format'=>'plain','relations'=>[]];
$normalized=V\normalizeSnapshot($classic+$shuffled);
requireProjection(array_intersect_key($normalized,$meta)===$meta,'Classic metadata projection dropped fields');
requireProjection(V\normalizeSnapshot($classic+$old)['editorial_publish_at']===$old['editorial_publish_at'],
    'Classic historical wall-clock bytes changed');
requireProjection(!isset($normalized['password_hash']),'Unknown key included in revision');

$structured=['id'=>1,'type'=>'project','status'=>'draft','created_at'=>'2026-01-01','updated_at'=>'2026-01-02',
    'slug'=>'fixture','title'=>'Fixture','summary'=>'','body'=>'Fixture','version'=>2,'image'=>'','target'=>''];
$snapshot=C\structuredSnapshot($structured+$shuffled,[]);
$sorted=$structured+$meta; ksort($sorted);
requireProjection($snapshot===C\structuredSnapshot($sorted,[]),'Structured revision key order changed');
requireProjection(array_intersect_key($snapshot,$meta)===$meta&&!isset($snapshot['password_hash']),
    'Structured metadata missing or unknown key leaked');
requireProjection(C\structuredSnapshot($structured+$old,[])['editorial_publish_at']===$old['editorial_publish_at'],
    'Structured history lost original date string');
[$restore,$relations]=C\structuredRestoreInput($snapshot);
requireProjection(array_intersect_key($restore,$meta)===$meta&&$restore['status']==='draft'&&$relations===[],
    'Restore input did not preserve the exact workflow and private state');
$input=['type'=>'project','status'=>'draft','slug'=>'fixture','title'=>'Fixture','summary'=>'','body'=>'Fixture'];
requireProjection(array_intersect_key(C\normalizeStructuredInput($input),$meta)===[],
    'New input invented workflow metadata');
if (function_exists('HybridCms\EditorialModel\nativeStructuredWorkflowSupported')
    && \HybridCms\EditorialModel\nativeStructuredWorkflowSupported()===true) {
    requireProjection(array_intersect_key(C\normalizeStructuredInput($input+$shuffled),$meta)===$meta,
        'Existing legacy writer lost validated metadata');
} else {
    rejectedProjection(fn()=>C\normalizeStructuredInput($input+$meta));
}
rejectedProjection(fn()=>C\normalizeStructuredInput($input+['editorial_publish_at'=>'2027-01-15T09:00']));
$begin=W\epochSeconds('2027-01-15T08:00Z');
$end=W\epochSeconds('2027-01-15T09:00Z');
$public=['status'=>'published']+$meta;
requireProjection(!C\isPubliclyVisible($public,$begin-1)&&C\isPubliclyVisible($public,$begin)
    && C\isPubliclyVisible($public,$end-1)&&!C\isPubliclyVisible($public,$end),
    'Publication/expiry boundary or explicit offset is wrong');
foreach ([
    ['status'=>'draft'],['status'=>'withdrawn'],['editorial_trashed'=>'1'],['editorial_lifecycle'=>'draft'],
    ['editorial_lifecycle'=>'review'],['editorial_lifecycle'=>'archived'],['editorial_publish_at'=>'2027-01-15T09:00'],
    ['editorial_publish_at'=>'2027-01-15'],['editorial_publish_at'=>'2027-01-15T09:00-00:00'],
    ['editorial_custom_fields'=>['_show_in_main_menu'=>'yes']],
] as $private) {
    requireProjection(!C\isPubliclyVisible(array_replace($public,$private),$begin),'Private, invalid or ambiguous row became public');
}
requireProjection(C\isPubliclyVisible(['status'=>'published'],$begin),'Plain historic published content was hidden');
requireProjection(!C\isPubliclyVisible([],$begin),'Missing status became public');
requireProjection(W\validate($meta)===$meta,'Canonical validation was weakened or changed');
echo "PASS deterministic lossless workflow projection; exact pinned visibility/asOf, strict offsets, private rights and unsupported-writer guard\n";
