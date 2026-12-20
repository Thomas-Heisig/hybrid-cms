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
            ['id'=>1,'title'=>'Veröffentlicht','slug'=>'veroeffentlicht','status'=>'published'],
        ],
        'structured_content'=>[
            ['id'=>1,'type'=>'topic','status'=>'published','title'=>'Thema','slug'=>'thema','summary'=>'','body'=>'','created_at'=>'2026-12-20T12:00:00+00:00','updated_at'=>'2026-12-20T12:00:00+00:00','version'=>1],
        ],
        'structured_relations'=>[
            ['source_id'=>1,'relation_type'=>'belongsTo','target_id'=>1],
        ],
        'versions'=>[],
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

fwrite(STDOUT, "PASS CMS-06: backup validation, referential integrity, status and schema checks\n");
