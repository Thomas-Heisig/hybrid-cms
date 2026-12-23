<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/backup.php';

function checkCms06(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL CMS-06: {$message}\n");
        exit(1);
    }
}

$valid = [
    'schema_version'=>1,
    'exported_at'=>'2026-12-20T12:00:00+00:00',
    'source_storage'=>'json',
    'settings'=>['site_name'=>'CMS06 Test'],
    'data'=>[
        'content'=>[
            ['id'=>1,'title'=>'Veröffentlicht','slug'=>'veroeffentlicht','status'=>'published','type'=>'page',
                'version'=>1,'excerpt'=>'','body'=>'','body_format'=>'plain','published_at'=>'2026-12-20T12:00:00+00:00',
                'published_version_id'=>1],
        ],
        'structured_content'=>[
            ['id'=>1,'type'=>'topic','status'=>'published','title'=>'Thema','slug'=>'thema','summary'=>'','body'=>'','created_at'=>'2026-12-20T12:00:00+00:00','updated_at'=>'2026-12-20T12:00:00+00:00','version'=>1],
        ],
        'structured_relations'=>[
            ['source_id'=>1,'relation_type'=>'belongsTo','target_id'=>1],
        ],
        'versions'=>[
            ['id'=>1,'content_id'=>1,'version_number'=>1,'created_at'=>'2026-12-20T12:00:00+00:00',
                'change_summary'=>'Initialfassung','updated_by'=>'test','published'=>true,
                'snapshot'=>['title'=>'Veröffentlicht','slug'=>'veroeffentlicht','status'=>'published',
                    'type'=>'page','excerpt'=>'','body'=>'','body_format'=>'plain']],
        ],
        'working_drafts'=>[],
        'redirects'=>[],
    ],
];

$validation = \HybridCms\Backup\validateBackup($valid);
checkCms06($validation['valid'], 'Ein konsistentes Backup wird nicht validiert.');
checkCms06($validation['counts']['content'] === 1, 'Der Inhaltszähler stimmt nicht.');

$invalidStatus = $valid;
$invalidStatus['data']['content'][0]['status'] = 'unknown';
$invalidStatusValidation = \HybridCms\Backup\validateBackup($invalidStatus);
checkCms06(!$invalidStatusValidation['valid'], 'Ungültige Statuswerte werden nicht gemeldet.');

$missingRelation = $valid;
$missingRelation['data']['structured_relations'][0]['target_id'] = 99;
$missingRelationValidation = \HybridCms\Backup\validateBackup($missingRelation);
checkCms06(!$missingRelationValidation['valid'], 'Fehlende referenzielle Ziele werden nicht gemeldet.');

$unknownSchema = $valid;
$unknownSchema['schema_version'] = 999;
$unknownSchemaValidation = \HybridCms\Backup\validateBackup($unknownSchema);
checkCms06(!$unknownSchemaValidation['valid'], 'Eine unbekannte Schema-Version wird nicht abgelehnt.');

$secret = $valid;
$secret['settings']['password_hash'] = 'not-exported';
$secretValidation = \HybridCms\Backup\validateBackup($secret);
checkCms06(!$secretValidation['valid'], 'Passwort-Hashes werden nicht als Sicherheitslücke erkannt.');

$missingVersion = $valid;
$missingVersion['data']['content'][0]['published_version_id'] = 999;
checkCms06(!\HybridCms\Backup\validateBackup($missingVersion)['valid'], 'Verwaiste öffentliche Fassung wurde zugelassen.');

$missingBase = $valid;
$missingBase['data']['working_drafts'][1] = ['content_id'=>1,'base_version_id'=>5,'updated_at'=>'2026-12-20T12:00:00+00:00',
    'updated_by'=>'test','conflict_marker'=>'','snapshot'=>$valid['data']['versions'][0]['snapshot']];
checkCms06(!\HybridCms\Backup\validateBackup($missingBase)['valid'], 'Verwaister Arbeitsentwurf wurde zugelassen.');

$snapshotWithPages = $valid['data']['versions'][0]['snapshot'] + ['classic_parent_pages' => [2, 3]];
checkCms06(\HybridCms\Backup\backupSnapshot($snapshotWithPages)['classic_parent_pages'] === [2, 3],
    'Die Seitenzuordnung bleibt im Backup erhalten.');
$snapshotWithPages['classic_parent_pages'] = [2, 2];
checkCms06(\HybridCms\Backup\backupSnapshot($snapshotWithPages) === null,
    'Doppelte Seitenzuordnungen werden im Backup abgelehnt.');

$datedBackup = $valid;
$datedBackup['data']['versions'][0]['snapshot']['editorial_publication_date'] = '1984-02-29';
checkCms06(\HybridCms\Backup\validateBackup($datedBackup)['valid'], 'Bekanntes redaktionelles Datum bleibt gültig.');
checkCms06(\HybridCms\Backup\backupSnapshot($datedBackup['data']['versions'][0]['snapshot'])['editorial_publication_date'] === '1984-02-29',
    'Datum bleibt im portablen Snapshot erhalten.');
$datedBackup['data']['versions'][0]['snapshot']['editorial_publication_date'] = '1983-02-29';
checkCms06(!\HybridCms\Backup\validateBackup($datedBackup)['valid'], 'Ungültiges redaktionelles Datum darf nicht importiert werden.');
fwrite(STDOUT, "PASS CMS-06: backup validation, referential integrity, status and schema checks\n");
