<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const CACHE_WARM_USAGE = "Aufruf: php core/bin/warm-public-html-cache.php --all [--limit=100] [--script=/index.php]\n"
    . "        php core/bin/warm-public-html-cache.php --slug=beitragsadresse [--language=de] [--script=/index.php]\n";

/** A child receives only a validated public route. No credentials/session, no cache settings write. */
if (($argv[1]??null)==='--render-public-cache-child') {
    if ($argc!==5 || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$argv[2])!==1 || strlen($argv[2])>200
        || ($argv[3]!=='' && preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D',$argv[3])!==1)
        || preg_match('~\A/(?:[A-Za-z0-9_-]+/)*index\.php\z~D',$argv[4])!==1) exit(2);
    putenv('CMS_PUBLIC_HTML_CACHE_WARM=1');
    putenv('CMS_PAGE_METRICS_DISABLE=1');
    $file=dirname(__DIR__,2).'/public/index.php';
    $_GET=['seite'=>$argv[2]]; if($argv[3]!=='')$_GET['sprache']=$argv[3];
    $_POST=$_FILES=$_COOKIE=$_REQUEST=[];
    $_SERVER=['REQUEST_METHOD'=>'GET','SCRIPT_NAME'=>$argv[4],'SCRIPT_FILENAME'=>$file,
        'REQUEST_URI'=>$argv[4].'?'.http_build_query($_GET,'','&',PHP_QUERY_RFC3986),'HTTPS'=>'on','REMOTE_ADDR'=>'127.0.0.1'];
    http_response_code(200);
    require $file;
    exit;
}
try {
    $all=false;$slug=null;$language='';$script='/index.php';$limit=100;
    foreach (array_slice($argv,1) as $argument) {
        if ($argument==='--all'&&!$all)$all=true;
        elseif(str_starts_with($argument,'--slug=')&&$slug===null)$slug=substr($argument,7);
        elseif(str_starts_with($argument,'--language='))$language=substr($argument,11);
        elseif(str_starts_with($argument,'--script='))$script=substr($argument,9);
        elseif(preg_match('/\A--limit=([1-9][0-9]{0,3})\z/D',$argument,$m)===1)$limit=(int)$m[1];
        else throw new InvalidArgumentException(CACHE_WARM_USAGE);
    }
    if($all===($slug!==null) || $limit<1 || $limit>4096 || ($all&&$language!=='')
        || ($slug!==null&&(strlen($slug)>200||preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug)!==1))
        || ($language!==''&&preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D',$language)!==1)
        || preg_match('~\A/(?:[A-Za-z0-9_-]+/)*index\.php\z~D',$script)!==1)throw new InvalidArgumentException(CACHE_WARM_USAGE);
    require_once __DIR__.'/../app/split-runtime.php';
    require_once __DIR__.'/../app/split-page-metrics.php';
    $site=splitSiteInstance();
    $candidates=[];
    if ($all) {
        foreach (splitDashboardPublicContent(splitContentDatabase(),$site['site_id']) as $row) {
            if (!(bool)$row['unlisted'] && in_array($row['role_key'],['post','page','chapter','place','person','source','reference','chronology'],true)) $candidates[$row['slug']]='';
        }
        ksort($candidates,SORT_STRING);$candidates=array_slice($candidates,0,$limit,true);
    } else $candidates[$slug]=$language;
    $stored=0;$bypassed=0;$failed=0;
    $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
    foreach ($candidates as $address=>$lang) {
        // Child initializes a fresh request and independently re-checks publication, rights and all cache rules.
        $proc=proc_open([PHP_BINARY,__FILE__,'--render-public-cache-child',$address,$lang,$script],
            [0=>['pipe','r'],1=>['file',$null,'w'],2=>['pipe','w']],$pipes);
        if(!is_resource($proc)){$failed++;continue;}
        fclose($pipes[0]);$diagnostic=stream_get_contents($pipes[2]);fclose($pipes[2]);$code=proc_close($proc);
        if($code!==0)$failed++;
        elseif(is_string($diagnostic)&&str_contains($diagnostic,"\nHTML_CACHE_WARM_STORED=1\n"))$stored++;
        else $bypassed++;
    }
    echo json_encode(['status'=>'completed','selected'=>count($candidates),'stored'=>$stored,'bypassed'=>$bypassed,'failed'=>$failed,
        'note'=>'Keine Aktivierung oder Änderung der CMS-Einstellungen. Nur zeitlich begrenzte öffentliche Lesefassungen.'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
    exit($failed===0?0:1);
} catch(Throwable $error) { fwrite(STDERR,CACHE_WARM_USAGE);exit(1); }
