<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/editorial-workflow-schema.php';

use HybridCms\EditorialWorkflowSchema as Workflow;

function assertWorkflow(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
}

function rejectsWorkflow(array $patch, int $clock): void
{
    $record = ['status'=>'published'] + $patch;
    try {
        Workflow\validate($record);
        throw new RuntimeException('Invalid metadata accepted');
    } catch (Workflow\WorkflowSchemaException) {}
    assertWorkflow(!Workflow\visiblePublishedSnapshot($record, $clock), 'Malformed metadata exposed a published record');
}

$clock = 1767225600; // 2026-01-01T00:00:00Z
$record = [
    'status'=>'published',
    'editorial_custom_type'=>'place',
    'editorial_custom_fields'=>['caption'=>'Original <text>', '_show_in_main_menu'=>'1'],
    'editorial_lifecycle'=>'approved',
    'editorial_trashed'=>'',
    'editorial_publish_at'=>'2026-01-01T01:00+01:00',
    'editorial_expires_at'=>'2026-01-01T00:01:00Z',
    'editorial_publication_date'=>'1901-01-01',
    'body'=>'Original historical content',
];
$before = serialize($record);
$validated = Workflow\validate($record);
assertWorkflow(serialize($record) === $before && $validated === array_intersect_key($record, array_fill_keys(Workflow\FIELDS, true)),
    'Validator changed historical or raw workflow data');
assertWorkflow(Workflow\epochSeconds($record['editorial_publish_at']) === $clock, 'Offset instant interpreted incorrectly');
assertWorkflow(Workflow\visiblePublishedSnapshot($record, $clock), 'Exact publication boundary not visible');
assertWorkflow(!Workflow\visiblePublishedSnapshot($record, $clock - 1), 'Future record exposed');
assertWorkflow(Workflow\visiblePublishedSnapshot($record, $clock + 59), 'Record hidden before expiry');
assertWorkflow(!Workflow\visiblePublishedSnapshot($record, $clock + 60), 'Record exposed at expiry');
assertWorkflow(Workflow\validate(['status'=>'published']) === [], 'Old snapshot acquired new metadata');
assertWorkflow(Workflow\visiblePublishedSnapshot(['status'=>'published'], $clock), 'Legacy published snapshot hidden');
foreach (['draft','withdrawn','approved'] as $status) {
    assertWorkflow(!Workflow\visiblePublishedSnapshot(array_replace($record, ['status'=>$status]), $clock), 'Unpublished status exposed');
}
foreach (['draft','review','archived'] as $status) {
    assertWorkflow(!Workflow\visiblePublishedSnapshot(array_replace($record, ['editorial_lifecycle'=>$status]), $clock),
        'Nonpublic lifecycle exposed');
}
assertWorkflow(!Workflow\visiblePublishedSnapshot(array_replace($record, ['editorial_trashed'=>'1']), $clock), 'Trash exposed');

foreach ([
    ['editorial_publish_at'=>'not a date'],
    ['editorial_publish_at'=>'2026-02-31T12:00Z'],
    ['editorial_publish_at'=>'2026-01-01T24:00Z'],
    ['editorial_publish_at'=>'2026-01-01T00:60Z'],
    ['editorial_publish_at'=>'2026-01-01T00:00:60Z'],
    ['editorial_publish_at'=>'0000-01-01T00:00Z'],
    ['editorial_publish_at'=>'2026-01-01'],
    ['editorial_publish_at'=>'2026-01-01T00:00'],
    ['editorial_publish_at'=>'2026-01-01T00:00+14:30'],
    ['editorial_publish_at'=>'2026-01-01T00:00+01:88'],
    ['editorial_publish_at'=>'2026-01-01T00:00-00:00'],
    ['editorial_publish_at'=>'2026-1-01T00:00Z'],
    ['editorial_publish_at'=>null],
    ['editorial_publish_at'=>1767225600],
    ['editorial_expires_at'=>'garbage'],
    ['editorial_publish_at'=>'2026-01-02T00:00Z','editorial_expires_at'=>'2026-01-01T00:00Z'],
    ['editorial_publish_at'=>'2026-01-01T00:00Z','editorial_expires_at'=>'2026-01-01T01:00+01:00'],
    ['editorial_lifecycle'=>'unknown'],
    ['editorial_lifecycle'=>null],
    ['editorial_trashed'=>true],
    ['editorial_trashed'=>1],
    ['editorial_trashed'=>'yes'],
    ['editorial_custom_type'=>'../place'],
    ['editorial_custom_fields'=>['x'=>false]],
    ['editorial_custom_fields'=>['x'=>['nested']]],
    ['editorial_custom_fields'=>['x'=>str_repeat('a', 4097)]],
    ['editorial_custom_fields'=>['x'=>"\xC3"]],
    ['editorial_custom_fields'=>['_show_in_main_menu'=>'yes']],
    ['editorial_custom_fields'=>['_unknown'=>'1']],
    ['editorial_custom_fields'=>[0=>'numeric key']],
    ['editorial_custom_fields'=>array_fill_keys(array_map(static fn(int $i): string => 'f' . $i, range(1, 41)), '')],
] as $patch) { rejectsWorkflow($patch, $clock); }

date_default_timezone_set('Pacific/Auckland');
assertWorkflow(Workflow\epochSeconds('2026-01-01T00:00Z') === $clock, 'Host timezone affected explicit instant');
date_default_timezone_set('America/Los_Angeles');
assertWorkflow(Workflow\epochSeconds('2025-12-31T16:00-08:00') === $clock, 'Offset changed under host timezone');
echo "Pure editorial workflow schema and fail-closed visibility regression passed\n";
