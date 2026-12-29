<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once dirname(__DIR__).'/app/split-runtime.php';
require_once dirname(__DIR__).'/app/split-background-checks.php';

// A scheduler/operator may call this explicit CLI, but no HTTP route starts it.
$limit=1;$budget=45;$mode='run';$seen=[];
try {
    foreach(array_slice($argv,1) as $arg){
        if($arg==='--status'&&!isset($seen['status'])){$mode='status';$seen['status']=true;continue;}
        if(preg_match('/\A--(limit|seconds)=([0-9]{1,2})\z/D',$arg,$match)===1&&!isset($seen[$match[1]])){
            $seen[$match[1]]=true;if($match[1]==='limit')$limit=(int)$match[2];else $budget=(int)$match[2];continue;
        }
        throw new InvalidArgumentException('Ungültige Worker-Option.');
    }
    if($limit<1||$limit>5||$budget<10||$budget>60||($mode==='status'&&count($seen)!==1))throw new InvalidArgumentException('Ungültiges Worker-Limit.');
    $site=splitSiteInstance()['site_id'];$db=splitJobsDatabase(false,$mode==='status');
    if($mode==='status'){
        $summary=splitJobsOverview($db,$site,time());unset($summary['items']);echo json_encode($summary,JSON_THROW_ON_ERROR)."\n";exit(0);
    }
    if($db===null||!splitJobEnabled($db)){echo "{\"status\":\"disabled\",\"completed\":0}\n";exit(0);}
    $deadline=microtime(true)+$budget;$results=[];$failures=0;
    for($i=0;$i<$limit&&microtime(true)<$deadline;$i++){
        $job=splitJobsClaim($db,$site,time());if($job===null)break;
        $result=splitJobExecute($job['kind'],$deadline);
        $accepted=splitJobsFinish($db,$site,$job,$result,time());
        $results[]=['job_id'=>$job['job_id'],'kind'=>$job['kind'],'attempt'=>$job['attempt'],'result'=>$accepted?$result['code']:'claim-lost'];
        if(!$accepted||!$result['ok'])$failures++;
    }
    echo json_encode(['status'=>$results===[]?'idle':($failures===0?'completed':'checks-failed'),'completed'=>count($results),'failed'=>$failures,'jobs'=>$results],JSON_THROW_ON_ERROR)."\n";
    exit($failures===0?0:1);
}catch(InvalidArgumentException $error){fwrite(STDERR,"Aufruf: php core/bin/background-worker.php [--limit=1..5] [--seconds=10..60] | --status\n");exit(2);}
catch(Throwable $error){fwrite(STDERR,"Hintergrundwarteschlange oder Instanz nicht verfügbar. Einstellungen/Status in der Administration prüfen.\n");exit(2);}
