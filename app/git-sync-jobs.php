<?php
declare(strict_types=1);

namespace HybridCms\GitSync;

require_once __DIR__.'/git-sync.php';

const JOB_FORMAT='hybrid-cms-git-sync-job-v1';
const BASELINE_FORMAT='hybrid-cms-git-sync-baseline-v1';
const JOB_ACTIONS=['baseline','export','plan','retire'];
const JOB_STATES=['pending','running','ready','failed'];

function existingOutbox(): ?string
{
    $path=\starterPrivate().'/git-sync-outbox';
    if(!file_exists($path)&&!is_link($path))return null;
    demand(is_dir($path)&&!is_link($path)&&exactPath($path),'Unsicheres privates Ausgabeverzeichnis.');
    return $path;
}

function readSmallPrivate(string $path): ?array
{
    if(!file_exists($path)&&!is_link($path))return null;
    demand(is_file($path)&&!is_link($path)&&exactPath($path),'Unsichere private Metadatei.');
    return \starterReadJson($path,MAX_POINTER_BYTES);
}

function generationValid(string $name): bool { return preg_match('/\A[a-f0-9]{32}\z/D',$name)===1; }

function generationMetadata(string $directory,string $generation): array
{
    demand(generationValid($generation),'Unzulässige Exportgeneration.');
    $path=$directory.'/'.$generation;
    demand(is_dir($path)&&!is_link($path)&&exactPath($path),'Ausgabegeneration nicht sicher lesbar.');
    $manifestPath=$path.'/manifest.json';
    $manifest=readSmallPrivate($manifestPath);
    demand(is_array($manifest)&&($manifest['format']??null)===FORMAT&&($manifest['generation']??null)===$generation
        &&is_string($manifest['fingerprint']??null)&&validHash($manifest['fingerprint'])
        &&is_string($manifest['archive_sha256']??null)&&validHash($manifest['archive_sha256'])
        &&is_string($manifest['baseline_commit']??null)&&validCommit($manifest['baseline_commit'])
        &&is_string($manifest['baseline_fingerprint']??null)&&validHash($manifest['baseline_fingerprint'])
        &&is_string($manifest['declared_program_commit']??null)&&validCommit($manifest['declared_program_commit'])
        &&is_int($manifest['archive_size']??null)&&$manifest['archive_size']>0
        &&is_int($manifest['media_count']??null)&&$manifest['media_count']>=0
        &&is_int($manifest['media_bytes']??null)&&$manifest['media_bytes']>=0
        &&is_string($manifest['created_at']??null)&&preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00\z/D',$manifest['created_at'])===1,
        'Exportmanifest nicht vollständig.');
    $archive=$path.'/native.zip';
    demand(is_file($archive)&&!is_link($archive)&&exactPath($archive)&&filesize($archive)===$manifest['archive_size'],
        'Exportarchiv fehlt oder Größe weicht ab.');
    return ['path'=>$path,'manifest'=>$manifest,'manifest_sha256'=>hash_file('sha256',$manifestPath)];
}

function currentGeneration(string $directory): ?array
{
    $pointer=readSmallPrivate($directory.'/current.json');
    if($pointer===null)return null;
    demand(($pointer['format']??null)===FORMAT&&is_string($pointer['generation']??null)&&generationValid($pointer['generation'])
        &&is_string($pointer['manifest_sha256']??null)&&validHash($pointer['manifest_sha256']),
        'Ungültiger aktueller Exportzeiger.');
    $entry=generationMetadata($directory,$pointer['generation']);
    demand(hash_equals($pointer['manifest_sha256'],$entry['manifest_sha256']),'Aktuelles Exportmanifest nicht bestätigt.');
    return $entry;
}

function baselineState(): ?array
{
    $baseline=readSmallPrivate(\starterPrivateFile('git-sync-baseline.json'));
    if($baseline===null)return null;
    demand(($baseline['format']??null)===BASELINE_FORMAT&&is_string($baseline['commit']??null)&&validCommit($baseline['commit'])
        &&is_string($baseline['fingerprint']??null)&&validHash($baseline['fingerprint'])
        &&is_string($baseline['verified_at']??null)&&is_string($baseline['program_commit']??null)&&validCommit($baseline['program_commit']),
        'Gespeicherte Baseline ungültig.');
    return $baseline;
}

function jobState(): ?array
{
    $job=readSmallPrivate(\starterPrivateFile('git-sync-job.json'));
    if($job===null)return null;
    demand(($job['format']??null)===JOB_FORMAT&&is_string($job['id']??null)&&generationValid($job['id'])
        &&in_array($job['operation']??null,JOB_ACTIONS,true)&&in_array($job['status']??null,JOB_STATES,true)
        &&is_array($job['arguments']??null),'Ungültiger Git-Abgleichsauftrag.');
    return $job;
}

function jobField(array $input,string $name,callable $validator): string
{
    $value=$input[$name]??null;
    demand(is_string($value)&&$validator($value),'Auftragsangabe ungültig.');
    return $value;
}

function jobArguments(string $operation,array $input): array
{
    demand(in_array($operation,JOB_ACTIONS,true)&&($input['confirmed']??null)==='1',
        'Eine ausdrückliche Bestätigung ist erforderlich.');
    return match($operation){
        'baseline'=>['commit'=>jobField($input,'baseline_commit',__NAMESPACE__.'\\validCommit'),
            'fingerprint'=>jobField($input,'baseline_fingerprint',__NAMESPACE__.'\\validHash'),
            'program_commit'=>jobField($input,'program_commit',__NAMESPACE__.'\\validCommit')],
        'export'=>['program_commit'=>jobField($input,'program_commit',__NAMESPACE__.'\\validCommit')],
        'plan'=>['git_commit'=>jobField($input,'git_commit',__NAMESPACE__.'\\validCommit'),
            'git_fingerprint'=>jobField($input,'git_fingerprint',__NAMESPACE__.'\\validHash')],
        'retire'=>['generation'=>jobField($input,'generation',__NAMESPACE__.'\\generationValid'),
            'manifest_sha256'=>jobField($input,'manifest_sha256',__NAMESPACE__.'\\validHash')],
    };
}

/** Owner HTTP POST only queues a bounded private operation; heavy work is CLI-only. */
function queueJob(string $operation,array $input): array
{
    $arguments=jobArguments($operation,$input);
    return \starterLocked('git-sync-job.lock',LOCK_EX,static function()use($operation,$arguments):array{
        $previous=jobState();
        demand($previous===null||!in_array($previous['status'],['pending','running'],true),
            'Ein Auftrag wartet oder läuft bereits.');
        if(in_array($operation,['export','plan'],true)){
            demand(baselineState()!==null,'Zuerst eine bestätigte Baseline einrichten.');
        }
        $job=['format'=>JOB_FORMAT,'id'=>bin2hex(random_bytes(16)),'operation'=>$operation,'arguments'=>$arguments,
            'status'=>'pending','requested_at'=>gmdate('c')];
        \starterAtomicJson(\starterPrivateFile('git-sync-job.json'),$job);
        return $job;
    });
}

function receiptsDirectory(bool $create=false): ?string
{
    $path=\starterPrivate().'/git-sync-receipts';
    if($create)privateDirectory($path);
    if(!file_exists($path)&&!is_link($path))return null;
    demand(is_dir($path)&&!is_link($path)&&exactPath($path),'Unsicheres Abgleichsprotokoll.');
    return $path;
}

function finishJob(array $job,string $state,array $result): array
{
    return \starterLocked('git-sync-job.lock',LOCK_EX,static function()use($job,$state,$result):array{
        $current=jobState();
        demand($current!==null&&$current['id']===$job['id']&&$current['status']==='running','Auftrag wurde zwischenzeitlich geändert.');
        $finished=array_replace($current,['status'=>$state,'finished_at'=>gmdate('c'),'result'=>$result]);
        $directory=receiptsDirectory(true);
        $receipt=$directory.'/'.$job['id'].'.json';
        demand(!file_exists($receipt)&&!is_link($receipt),'Auftragsprotokoll vorhanden.');
        \starterAtomicJson($receipt,$finished);
        \starterAtomicJson(\starterPrivateFile('git-sync-job.json'),$finished);
        if($state==='ready'&&in_array($finished['operation'],['baseline','export'],true)
            &&is_string($result['generation']??null)&&generationValid($result['generation'])){
            $marker=$directory.'/ready-'.$result['generation'].'.json';
            demand(!file_exists($marker)&&!is_link($marker),'Exportfreigabeprotokoll vorhanden.');
            \starterAtomicJson($marker,['job'=>$finished['id'],'generation'=>$result['generation'],'fingerprint'=>$result['fingerprint']]);
        }
        return $finished;
    });
}

/** Only a proven successful previous export can be retired; unknown/failed generations are preserved. */
function hasReadyExportReceipt(string $generation,string $fingerprint): bool
{
    $directory=receiptsDirectory();
    if($directory===null)return false;
    $marker=readSmallPrivate($directory.'/ready-'.$generation.'.json');
    if($marker===null||($marker['generation']??null)!==$generation||($marker['fingerprint']??null)!==$fingerprint
        ||!is_string($marker['job']??null)||!generationValid($marker['job']))return false;
    $receipt=readSmallPrivate($directory.'/'.$marker['job'].'.json');
    return $receipt!==null&&($receipt['status']??null)==='ready'&&in_array($receipt['operation']??null,['baseline','export'],true)
        &&($receipt['result']['generation']??null)===$generation&&($receipt['result']['fingerprint']??null)===$fingerprint;
}

function retireGeneration(string $generation,string $expectedManifestHash): array
{
    demand(generationValid($generation)&&validHash($expectedManifestHash),'Unzulässige Exportgeneration.');
    return \starterLocked('git-sync-outbox.lock',LOCK_EX,static function()use($generation,$expectedManifestHash):array{
        $directory=existingOutbox();
        demand($directory!==null,'Keine Exportgenerationen vorhanden.');
        $current=currentGeneration($directory);
        demand($current!==null&&$current['manifest']['generation']!==$generation,'Aktuelle oder nicht bestätigte Generation bleibt erhalten.');
        $candidate=generationMetadata($directory,$generation);
        demand(hash_equals($expectedManifestHash,$candidate['manifest_sha256']),'Exportmanifest geändert.');
        $created=$candidate['manifest']['created_at'];
        $newer=false;
        foreach(generationNames($directory) as $name){
            $entry=generationMetadata($directory,$name);
            if($entry['manifest']['created_at']>$created)$newer=true;
        }
        demand($newer,'Neueste Exportgeneration bleibt erhalten.');
        demand(hasReadyExportReceipt($generation,$candidate['manifest']['fingerprint']),'Nicht bestätigte Exportgeneration bleibt erhalten.');
        $entries=array_values(array_diff(scandir($candidate['path'])?:[],['.','..']));
        sort($entries);
        demand($entries===['manifest.json','native.zip'],'Unerwartete private Dateien bleiben erhalten.');
        $actual=archiveFingerprint($candidate['path'].'/native.zip');
        foreach($actual as $key=>$value)demand(($candidate['manifest'][$key]??null)===$value,'Export nicht vollständig bestätigt.');
        demand(currentGeneration($directory)['manifest']['generation']===$current['manifest']['generation'],'Aktueller Exportzeiger geändert.');
        // Record the exact proof before any deletion. Interrupted retired directories remain private.
        $retired=$directory.'/.retired-'.$generation;
        demand(!file_exists($retired)&&!is_link($retired),'Exportgeneration bereits in Aufbewahrungsprüfung.');
        $proof=['generation'=>$generation,'manifest_sha256'=>$expectedManifestHash,'fingerprint'=>$actual['fingerprint'],
            'retired_at'=>gmdate('c'),'owner_confirmed_external_review'=>true];
        $receipt=receiptsDirectory(true).'/retired-'.$generation.'.json';
        demand(!file_exists($receipt)&&!is_link($receipt),'Aufbewahrungsprotokoll vorhanden.');
        \starterAtomicJson($receipt,$proof);
        demand(rename($candidate['path'],$retired),'Exportgeneration konnte nicht sicher verschoben werden.');
        demand(unlink($retired.'/native.zip')&&unlink($retired.'/manifest.json')&&rmdir($retired),'Bereinigung unvollständig; Protokoll bleibt erhalten.');
        return $proof;
    });
}

function executeJob(\StarterStorage $store,array $job): array
{
    $arguments=$job['arguments'];
    $operation=$job['operation'];
    // Stored arguments originated in the validated owner queue; each operation revalidates identifiers.
    if($operation==='baseline'){
        $verified=exportSnapshot($store,$arguments['commit'],$arguments['fingerprint'],$arguments['program_commit'],true);
        \starterAtomicJson(\starterPrivateFile('git-sync-baseline.json'),['format'=>BASELINE_FORMAT,
            'commit'=>$arguments['commit'],'fingerprint'=>$arguments['fingerprint'],'program_commit'=>$arguments['program_commit'],
            'verified_at'=>gmdate('c')]);
        return $verified;
    }
    if($operation==='export'){
        $baseline=baselineState();
        demand($baseline!==null,'Baseline fehlt.');
        return exportSnapshot($store,$baseline['commit'],$baseline['fingerprint'],$arguments['program_commit']);
    }
    if($operation==='plan'){
        $baseline=baselineState();$directory=existingOutbox();
        demand($baseline!==null&&$directory!==null,'Baseline und Export erforderlich.');
        return \starterLocked('git-sync-outbox.lock',LOCK_EX,static function()use($baseline,$directory,$arguments):array{
            $current=currentGeneration($directory);
            demand($current!==null,'Aktueller Export fehlt.');
            return verifiedPlan($current['path'].'/native.zip',$current['manifest'],$baseline['commit'],$baseline['fingerprint'],
                $arguments['git_commit'],$arguments['git_fingerprint'])+['git_values_declared_by_owner'=>true];
        });
    }
    demand($operation==='retire','Ungültiger Auftrag.');
    return retireGeneration($arguments['generation'],$arguments['manifest_sha256']);
}

/** Invoked by the host CLI scheduler only. One non-blocking worker lock, no HTTP-timeout illusion. */
function workPending(\StarterStorage $store): ?array
{
    $path=\starterPrivateFile('git-sync-worker.lock');
    $mask=umask(0077);
    try{$lock=fopen($path,'c+b');}finally{umask($mask);}
    demand(is_resource($lock),'Auftragssperre nicht verfügbar.');
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB))return null;
        $job=\starterLocked('git-sync-job.lock',LOCK_EX,static function():?array{
            $job=jobState();
            if($job===null||!in_array($job['status'],['pending','running'],true))return null;
            if($job['status']==='pending'){
                $job['status']='running';$job['started_at']=gmdate('c');
                \starterAtomicJson(\starterPrivateFile('git-sync-job.json'),$job);
                return $job+['new_claim'=>true];
            }
            return $job+['new_claim'=>false];
        });
        if($job===null)return null;
        if(!$job['new_claim'])return finishJob($job,'failed',['reason'=>'interrupted_worker']);
        try{return finishJob($job,'ready',executeJob($store,$job));}
        catch(\Throwable $error){
            error_log('Git sync job failed: '.get_class($error));
            return finishJob($job,'failed',['reason'=>'verification_failed']);
        }
    }finally{fclose($lock);}
}

function adminStatus(): array
{
    $baseline=baselineState();$job=jobState();$directory=existingOutbox();
    $current=$directory===null?null:currentGeneration($directory);
    $generations=[];
    if($directory!==null){
        foreach(generationNames($directory) as $name){
            try{
                $entry=generationMetadata($directory,$name);
                $manifest=$entry['manifest'];
                $generations[]=['generation'=>$name,'manifest_sha256'=>$entry['manifest_sha256'],'created_at'=>$manifest['created_at'],
                    'size'=>$manifest['archive_size'],'current'=>($current['manifest']['generation']??null)===$name,
                    'ready_receipt'=>hasReadyExportReceipt($name,$manifest['fingerprint'])];
            }catch(\Throwable){$generations[]=['generation'=>$name,'unconfirmed'=>true];}
        }
    }
    return ['baseline'=>$baseline,'job'=>$job,'current'=>$current['manifest']??null,'generations'=>$generations];
}
