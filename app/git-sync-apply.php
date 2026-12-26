<?php
declare(strict_types=1);

namespace HybridCms\GitSync;

require_once __DIR__.'/git-sync-jobs.php';

const APPLY_FORMAT='hybrid-cms-git-apply-v1';
const RESTORE_PROOF_FORMAT='hybrid-cms-git-restore-proof-v1';
const MAX_APPLY_PLANS=3;

function safeArchiveMetadata(string $archive): array
{
    $info=archiveFingerprint($archive); // validates all native records and exact media bytes
    $zip=new \ZipArchive();
    demand($zip->open($archive,\ZipArchive::RDONLY)===true,'Vollbackup nicht lesbar.');
    try{
        $raw=$zip->getFromName('backup.json',\HybridCms\Backup\ZIP_BACKUP_MAX_BACKUP_JSON_BYTES+1);
        demand(is_string($raw)&&strlen($raw)<=\HybridCms\Backup\ZIP_BACKUP_MAX_BACKUP_JSON_BYTES,'Backup-Metadaten zu groß.');
        $backup=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        demand(is_array($backup)&&is_array($backup['data']??null),'Native Daten fehlen.');
    }finally{$zip->close();}
    $manifest=readZipManifest($archive);
    demand(hash_equals($info['fingerprint'],canonical($backup,$manifest['files']))
        &&hash_equals($info['archive_sha256'],hash_file('sha256',$archive)?:''),'Backup wurde während der Prüfung verändert.');
    return ['info'=>$info,'backup'=>$backup,'files'=>$manifest['files'],
        'target_guard'=>\HybridCms\Backup\restoreTargetFingerprint($backup['settings']['site_name'],$backup['data'])];
}

/** No outbox generation or DB change: capture exact live metadata and currently referenced bytes. */
function captureCurrent(\StarterStorage $store): array
{
    $before=\HybridCms\Backup\canonicalBackupData($store->exportSnapshot());
    assertEditorialScope($before);
    $archive=\HybridCms\Backup\createZipBackup($store);
    try{
        $exact=safeArchiveMetadata($archive);
        $after=\HybridCms\Backup\canonicalBackupData($store->exportSnapshot());
        demand($before===$after,'Quellstand während Sicherung verändert.');
        $current=$exact['backup'];$current['data']=$after;$current['settings']=['site_name'=>$store->name()];
        demand(hash_equals($exact['info']['fingerprint'],canonical($current,$exact['files'])),'Aktueller Quellstand nicht bestätigt.');
        foreach($exact['files'] as $file){
            \HybridCms\Backup\assertZipMediaReadBudget($file['size']);
            $bytes=$store->readMediaFile($file['path']);
            demand(strlen($bytes)===$file['size']&&hash_equals($file['sha256'],hash('sha256',$bytes)),
                'Aktuelle Mediendatei wurde verändert.');
            unset($bytes);
        }
        demand($after===\HybridCms\Backup\canonicalBackupData($store->exportSnapshot()),'Quellstand während Medienprüfung verändert.');
        return $exact+['archive'=>$archive];
    }catch(\Throwable $error){if(is_file($archive))unlink($archive);throw $error;}
}

function clearCapture(?array $capture): void
{
    if($capture!==null&&is_file($capture['archive']))unlink($capture['archive']);
}

/** Run only in a fresh disposable installation, never a production installation. */
function proveIsolatedRestore(\StarterStorage $store,string $archive): array
{
    demand($store->passwordVersion()==='','Isolierter Prüfspeicher darf keine Anmeldung besitzen.');
    $source=safeArchiveMetadata($archive);
    \HybridCms\Backup\importZipBackup($store,$archive,false);
    $restored=captureCurrent($store);
    try{
        demand(hash_equals($source['info']['fingerprint'],$restored['info']['fingerprint']),
            'Isolierte Wiederherstellung unterscheidet sich.');
        return ['format'=>RESTORE_PROOF_FORMAT,'archive_sha256'=>$source['info']['archive_sha256'],
            'archive_size'=>$source['info']['archive_size'],'fingerprint'=>$source['info']['fingerprint'],
            'restored_fingerprint'=>$restored['info']['fingerprint'],'storage'=>$store->backupStorageName(),
            'media_count'=>$source['info']['media_count'],'media_bytes'=>$source['info']['media_bytes']];
    }finally{clearCapture($restored);}
}

function checkRestoreProof(array $proof,array $info): void
{
    demand(($proof['format']??null)===RESTORE_PROOF_FORMAT
        &&($proof['restored_fingerprint']??null)===$info['fingerprint']
        &&in_array($proof['storage']??null,['json','sqlite','mysql'],true),'Isolierter Restore-Nachweis fehlt.');
    foreach(['archive_sha256','archive_size','fingerprint','media_count','media_bytes'] as $key){
        demand(($proof[$key]??null)===$info[$key],'Restore-Nachweis passt nicht zum exakten Git-Archiv.');
    }
}

function checkCompatibleNative(array $current,array $incoming): void
{
    demand($current['backup']['schema_version']===$incoming['backup']['schema_version']
        &&$current['backup']['settings']===$incoming['backup']['settings']
        &&array_keys($current['backup']['data'])===array_keys($incoming['backup']['data']),
        'Zielschema oder Installationsname unterscheidet sich; zunächst separat migrieren.');
    foreach(['plugin_state','calculator_state','media_state'] as $optional){
        demand((!empty($current['backup']['data'][$optional]))===(!empty($incoming['backup']['data'][$optional])),
            'Optionale Speicher müssen vor der Übernahme separat übereinstimmen.');
    }
    $old=array_column($current['files'],null,'path');
    foreach($incoming['files'] as $entry){
        if(!isset($old[$entry['path']]))continue;
        demand($old[$entry['path']]['sha256']===$entry['sha256']&&$old[$entry['path']]['size']===$entry['size'],
            'Gleicher Medienpfad mit unterschiedlichen Bytes: keine identitätserhaltende Übernahme möglich.');
    }
}

function applyDirectory(): string
{
    $root=\starterPrivate();
    $public=realpath(dirname(__DIR__).'/public');
    demand(is_string($public)&&$root!==$public&&!str_starts_with(str_replace('\\','/',$root),str_replace('\\','/',$public).'/'),
        'Privater Übernahmespeicher liegt im Webroot.');
    $directory=$root.'/git-sync-apply';
    privateDirectory($directory);
    return $directory;
}

function applyPlanPath(string $id): string
{
    demand(generationValid($id),'Ungültige Übernahme-ID.');
    $path=\starterPrivate().'/git-sync-apply/'.$id;
    demand(is_dir($path)&&!is_link($path)&&exactPath($path),'Übernahmeplan fehlt.');
    return $path;
}

function planConfirmation(array $plan): string
{
    return hash('sha256',json(array_intersect_key($plan,array_flip([
        'format','id','installation','baseline','git_commit','incoming','previous','target_guard','created_at'
    ]))));
}

function readApplyPlan(string $id,string $confirmation): array
{
    $path=applyPlanPath($id);
    $plan=readSmallPrivate($path.'/plan.json');
    demand(is_array($plan)&&($plan['format']??null)===APPLY_FORMAT&&($plan['id']??null)===$id
        &&($plan['installation']??null)===\starterInstallationId()&&is_string($plan['confirmation']??null)
        &&validHash($confirmation)&&hash_equals($confirmation,$plan['confirmation'])
        &&hash_equals($confirmation,planConfirmation($plan)),'Übernahmeplan oder Bestätigung geändert.');
    return $plan;
}

function copyPrivateArchive(string $source,string $destination,array $info): void
{
    demand(is_file($source)&&!is_link($source)&&!file_exists($destination)&&!is_link($destination),'Übernahmequelle fehlt.');
    $input=fopen($source,'rb');
    demand(is_resource($input),'Übernahmequelle nicht lesbar.');
    $mask=umask(0077);
    try{$output=fopen($destination,'xb');}finally{umask($mask);}
    if($output===false){fclose($input);throw new \RuntimeException('Privater Übernahmespeicher nicht verfügbar.');}
    $size=0;$hash=hash_init('sha256');$complete=false;
    try{
        while(!feof($input)){
            $bytes=fread($input,65536);
            demand(is_string($bytes),'Übernahmequelle konnte nicht gelesen werden.');
            if($bytes==='')break;
            $size+=strlen($bytes);
            demand($size<=$info['archive_size']&&fwrite($output,$bytes)===strlen($bytes),'Übernahmequelle unvollständig oder zu groß.');
            hash_update($hash,$bytes);
        }
        demand($size===$info['archive_size']&&hash_equals($info['archive_sha256'],hash_final($hash))
            &&fflush($output)&&fsync($output),'Übernahmedatei nicht exakt gespeichert.');
        $complete=true;
    }finally{fclose($input);fclose($output);if(!$complete&&is_file($destination))unlink($destination);}
}

function checkGitOnly(array $report,array $baseline,array $current): void
{
    demand(($report['status']??null)==='git_changed_only'&&($report['verified_git_objects']??null)===true
        &&($report['automatically_apply']??null)===false&&($report['base_commit']??null)===$baseline['commit']
        &&($report['base_fingerprint']??null)===$baseline['fingerprint']
        &&($report['online_fingerprint']??null)===$baseline['fingerprint']
        &&is_string($report['git_commit']??null)&&validCommit($report['git_commit'])
        &&is_string($report['git_fingerprint']??null)&&validHash($report['git_fingerprint'])
        &&$report['git_fingerprint']!==$baseline['fingerprint'],'Nur unabhängig bestätigter Git-Änderungsstand ist zulässig.');
    demand(($report['online_generation']??null)===$current['manifest']['generation']
        &&($report['online_manifest_sha256']??null)===$current['manifest_sha256']
        &&($report['online_archive_sha256']??null)===$current['manifest']['archive_sha256']
        &&$current['manifest']['fingerprint']===$baseline['fingerprint']
        &&$current['manifest']['baseline_commit']===$baseline['commit'],'Online-Ausgabe seit Git-Prüfung verändert.');
}

/** No live DB writes. Owner imports only an explicitly reviewed archive + independent plan + isolated proof. */
function stageGitApply(\StarterStorage $store,string $archive,array $report,array $proof): array
{
    return \starterLocked('git-sync-outbox.lock',LOCK_EX|LOCK_NB,static function()use($store,$archive,$report,$proof):array{
        $baseline=baselineState();$outbox=existingOutbox();
        demand($baseline!==null&&$outbox!==null,'Bestätigte gemeinsame Datenbasis und Export fehlen.');
        $current=currentGeneration($outbox);
        demand($current!==null,'Aktueller Export fehlt.');
        checkGitOnly($report,$baseline,$current);
        $incoming=safeArchiveMetadata($archive);
        demand($incoming['info']['fingerprint']===$report['git_fingerprint'],'Git-ZIP gehört nicht zum geprüften Git-Stand.');
        checkRestoreProof($proof,$incoming['info']);
        $live=captureCurrent($store);
        try{
            demand($live['info']['fingerprint']===$baseline['fingerprint'],'Online-Daten wurden nach der Prüfung geändert.');
            checkCompatibleNative($live,$incoming);
            $directory=applyDirectory();
            demand(count(generationNames($directory))<MAX_APPLY_PLANS,'Zu viele aufbewahrte Übernahmepläne; keine automatische Löschung.');
            $id=bin2hex(random_bytes(16));$path=$directory.'/'.$id;
            privateDirectory($path);
            copyPrivateArchive($archive,$path.'/incoming.zip',$incoming['info']);
            $plan=['format'=>APPLY_FORMAT,'id'=>$id,'installation'=>\starterInstallationId(),
                'baseline'=>$baseline,'git_commit'=>$report['git_commit'],'incoming'=>$incoming['info'],
                'previous'=>$live['info'],'target_guard'=>$live['target_guard'],'created_at'=>gmdate('c'),
                'status'=>'planned','restore_proof'=>$proof,'independent_report'=>$report];
            $plan['confirmation']=planConfirmation($plan);
            \starterAtomicJson($path.'/plan.json',$plan);
            return ['id'=>$id,'confirmation'=>$plan['confirmation'],'status'=>'planned',
                'git_commit'=>$plan['git_commit'],'incoming_fingerprint'=>$incoming['info']['fingerprint'],
                'online_fingerprint'=>$live['info']['fingerprint'],'automatically_apply'=>false];
        }finally{clearCapture($live);}
    });
}

function requireNoWorker(): void
{
    $job=jobState();
    demand($job===null||!in_array($job['status'],['pending','running'],true),'Redaktionsauftrag wartet oder läuft; Übernahme verweigert.');
}

/** Existing replacement lock and exact native storage transaction; no raw database replacement. */
function lockedGitApply(callable $work): array
{
    return \starterLocked('git-sync-worker.lock',LOCK_EX|LOCK_NB,static function()use($work):array{
        requireNoWorker();
        return \starterLocked('backup-replacement.lock',LOCK_EX|LOCK_NB,static fn():array=>
            \starterLocked('git-sync-outbox.lock',LOCK_EX|LOCK_NB,$work));
    });
}

function setGitBaseline(array $old,string $commit,string $fingerprint): void
{
    $baseline=array_replace($old,['commit'=>$commit,'fingerprint'=>$fingerprint,'verified_at'=>gmdate('c')]);
    \starterAtomicJson(\starterPrivateFile('git-sync-baseline.json'),$baseline);
}

/** Explicit offline maintenance confirmation is required by CLI. No implicit application. */
function applyGitPlan(\StarterStorage $store,string $id,string $confirmation,bool $maintenanceConfirmed): array
{
    demand($maintenanceConfirmed,'Externe Schreibsperre und Wartungsfenster ausdrücklich bestätigen.');
    return lockedGitApply(static function()use($store,$id,$confirmation):array{
        $path=applyPlanPath($id);$plan=readApplyPlan($id,$confirmation);
        demand($plan['status']==='planned'&&baselineState()===$plan['baseline'],'Übernahmeplan oder Baseline veraltet.');
        $incoming=safeArchiveMetadata($path.'/incoming.zip');
        demand($incoming['info']===$plan['incoming'],'Geprüftes Git-Archiv wurde verändert.');
        checkRestoreProof($plan['restore_proof'],$incoming['info']);
        $live=captureCurrent($store);
        try{
            demand($live['info']['fingerprint']===$plan['previous']['fingerprint']
                &&$live['target_guard']===$plan['target_guard'],'Online-Daten seit Übernahmeplanung verändert.');
            checkCompatibleNative($live,$incoming);
            demand(!file_exists($path.'/rollback.zip')&&!is_link($path.'/rollback.zip')
                &&rename($live['archive'],$path.'/rollback.zip'),'Geprüfte Vorher-Sicherung fehlt.');
            $plan['rollback']=$live['info'];$plan['status']='applying';
            \starterAtomicJson($path.'/plan.json',$plan);
            // Metadata commit is transactional; existing identical files are retained, new files exclusively created.
            \HybridCms\Backup\importZipBackup($store,$path.'/incoming.zip',true,$live['target_guard'],true);
            $verified=captureCurrent($store);
            try{
                demand($verified['info']['fingerprint']===$incoming['info']['fingerprint'],'Übernahme committed, vollständiger Rücklesenachweis fehlt.');
                setGitBaseline($plan['baseline'],$plan['git_commit'],$incoming['info']['fingerprint']);
                $plan['status']='applied';$plan['verified_at']=gmdate('c');
                \starterAtomicJson($path.'/plan.json',$plan);
                return ['id'=>$id,'status'=>'applied','fingerprint'=>$verified['info']['fingerprint'],
                    'rollback_fingerprint'=>$plan['rollback']['fingerprint'],'old_media_retained'=>true];
            }finally{clearCapture($verified);}
        }finally{clearCapture($live);}
    });
}

function rollbackGitPlan(\StarterStorage $store,string $id,string $confirmation,bool $maintenanceConfirmed): array
{
    demand($maintenanceConfirmed,'Externe Schreibsperre und Wartungsfenster ausdrücklich bestätigen.');
    return lockedGitApply(static function()use($store,$id,$confirmation):array{
        $path=applyPlanPath($id);$plan=readApplyPlan($id,$confirmation);
        demand(in_array($plan['status'],['applied','applying'],true)&&is_array($plan['rollback']??null),'Geprüfter Rückweg fehlt.');
        $baseline=baselineState();
        demand($baseline!==null&&($baseline===$plan['baseline']||
            ($baseline['commit']===$plan['git_commit']&&$baseline['fingerprint']===$plan['incoming']['fingerprint']
             &&$baseline['program_commit']===$plan['baseline']['program_commit'])),'Gemeinsame Baseline seit Übernahme geändert.');
        $previous=safeArchiveMetadata($path.'/rollback.zip');
        demand($previous['info']===$plan['rollback']&&$previous['info']['fingerprint']===$plan['previous']['fingerprint'],
            'Vorher-Sicherung entspricht nicht dem geprüften Stand.');
        $live=captureCurrent($store);
        try{
            demand($live['info']['fingerprint']===$plan['incoming']['fingerprint'],'Aktueller Stand verändert oder Übernahme nicht durchgeführt; kein automatischer Rückweg.');
            checkCompatibleNative($live,$previous);
            \HybridCms\Backup\importZipBackup($store,$path.'/rollback.zip',true,$live['target_guard'],true);
            $verified=captureCurrent($store);
            try{
                demand($verified['info']['fingerprint']===$previous['info']['fingerprint'],'Rückweg committed, Rücklesenachweis fehlt.');
                setGitBaseline($plan['baseline'],$plan['baseline']['commit'],$plan['baseline']['fingerprint']);
                $plan['status']='rolled_back';$plan['verified_at']=gmdate('c');
                \starterAtomicJson($path.'/plan.json',$plan);
                return ['id'=>$id,'status'=>'rolled_back','fingerprint'=>$verified['info']['fingerprint'],'old_media_retained'=>true];
            }finally{clearCapture($verified);}
        }finally{clearCapture($live);}
    });
}
