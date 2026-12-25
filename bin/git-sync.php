<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../app/starter.php';
require_once __DIR__.'/../app/git-sync-jobs.php';
if(in_array($argv[1]??null,['prove-restore','stage-git-apply','apply-git-plan','rollback-git-plan'],true)){
    require_once __DIR__.'/../app/git-sync-apply.php';
}

use function HybridCms\GitSync\archiveFingerprint;
use function HybridCms\GitSync\nativeFingerprint;
use function HybridCms\GitSync\exportSnapshot;
use function HybridCms\GitSync\verifiedPlan;

try {
    $result=match($argv[1]??''){
        'fingerprint-zip'=>$argc===3?archiveFingerprint($argv[2]):null,
        'fingerprint-native'=>$argc===3?nativeFingerprint($argv[2]):null,
        'export'=>$argc===5?exportSnapshot(starterStorage(),$argv[2],$argv[3],$argv[4]):null,
        'work'=>$argc===2?(\HybridCms\GitSync\workPending(starterStorage())??['status'=>'idle_or_busy']):null,
        'status'=>$argc===2?\HybridCms\GitSync\adminStatus():null,
        'prove-restore'=>$argc===4&&$argv[3]==='--confirm-disposable'?\HybridCms\GitSync\proveIsolatedRestore(starterStorage(),$argv[2]):null,
        'stage-git-apply'=>$argc===5?\HybridCms\GitSync\stageGitApply(starterStorage(),$argv[2],starterReadJson($argv[3],16384),starterReadJson($argv[4],16384)):null,
        'apply-git-plan'=>$argc===5&&$argv[4]==='--maintenance-owner-verified'?\HybridCms\GitSync\applyGitPlan(starterStorage(),$argv[2],$argv[3],true):null,
        'rollback-git-plan'=>$argc===5&&$argv[4]==='--maintenance-owner-verified'?\HybridCms\GitSync\rollbackGitPlan(starterStorage(),$argv[2],$argv[3],true):null,
        'plan'=>$argc===8?verifiedPlan($argv[2],starterReadJson($argv[3],16384),$argv[4],$argv[5],$argv[6],$argv[7]):null,
        default=>null,
    };
    if($result===null)throw new InvalidArgumentException('Ungültiger Aufruf.');
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    if(($argv[1]??null)==='work'&&($result['status']??null)==='failed')exit(2);
}catch(Throwable $e){
    // Exception details could contain data or server configuration. Do not write them to stdout/CI.
    fwrite(STDERR,"Git-Abgleich nicht abgeschlossen. Baseline, vollständiges natives Paket, Dateirechte sowie erlaubten Snapshotumfang prüfen.\n");
    exit(1);
}
