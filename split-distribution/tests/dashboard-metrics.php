<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/app/split-page-metrics.php';

function splitRuntimeRoot(): string
{
    return $GLOBALS['metricsFixtureRoot'];
}
function metricsAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$root = sys_get_temp_dir() . '/cms-metrics-' . bin2hex(random_bytes(6));
$GLOBALS['metricsFixtureRoot'] = $root;
mkdir($root . '/private/state', 0700, true);
putenv('CMS_PAGE_METRICS_DISABLE');
try {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE content_items(site_id TEXT, content_id TEXT, deleted_at TEXT); '
        . 'CREATE TABLE content_versions(site_id TEXT, content_id TEXT, version_id TEXT, version_no INT, lifecycle TEXT, title TEXT, slug TEXT, role_key TEXT, metadata_json TEXT); '
        . 'CREATE TABLE content_publications(site_id TEXT, content_id TEXT, version_id TEXT, published_at TEXT, scheduled_at TEXT, expires_at TEXT)');
    $a = str_repeat('a',32); $b = str_repeat('b',32); $c = str_repeat('c',32); $d = str_repeat('d',32);
    $db->exec("INSERT INTO content_items VALUES ('a','$a',NULL),('a','$b',NULL),('a','$c',NULL),('a','$d','2020'),('other','$a',NULL)");
    $db->exec("INSERT INTO content_versions VALUES
        ('a','$a','a1',1,'published','Public article','public-article','post','{}'),
        ('a','$a','a2',2,'draft','Draft article','draft-article','post','{}'),
        ('a','$b','b1',1,'published','Old listed page','old-page','page','{}'),
        ('a','$b','b2',2,'published','Unlisted page','hidden-page','page','{" . '"public_unlisted":true' . "}'),
        ('a','$c','c1',1,'published','Expired article','expired','post','{}'),
        ('a','$d','d1',1,'published','Deleted article','deleted','post','{}'),
        ('other','$a','other1',1,'published','Wrong site','other','post','{}')");
    $db->exec("INSERT INTO content_publications VALUES
        ('a','$a','a1','2020-01-01T00:00:00Z',NULL,NULL),
        ('a','$b','b1','2020-01-01T00:00:00Z',NULL,NULL),
        ('a','$b','b2','2021-01-01T00:00:00Z',NULL,NULL),
        ('a','$c','c1','2020-01-01T00:00:00Z',NULL,'2021-01-01T00:00:00Z'),
        ('a','$d','d1','2020-01-01T00:00:00Z',NULL,NULL),
        ('other','$a','other1','2020-01-01T00:00:00Z',NULL,NULL)");
    $published = splitDashboardPublicContent($db,'a');
    $byId = array_column($published,null,'content_id');
    metricsAssert(count($published) === 2 && $byId[$a]['title'] === 'Public article' && (bool)$byId[$b]['unlisted'], 'Current publication, draft, unlisted, expiry, deletion, tenant separation');
    metricsAssert(splitDashboardPageMetrics('a',$published)['status'] === 'empty', 'No historical data fabricated');
    $page = ['content_id'=>$a];
    splitRecordPageHit('a','GET',200,$page,false);
    splitRecordPageHit('a','GET',200,$page,false);
    splitRecordPageHit('other','GET',200,$page,false);
    splitRecordPageHit('a','HEAD',200,$page,false);
    splitRecordPageHit('a','GET',404,$page,false);
    splitRecordPageHit('a','GET',200,$page,true);
    splitRecordPageHit('a','GET',200,['content_id'=>$b,'public_unlisted'=>true],false);
    splitRecordPageHit('a','GET',200,['content_id'=>'raw?secret=x'],false);
    $report = splitDashboardPageMetrics('a',$published);
    metricsAssert($report['total'] === 2 && count($report['top']) === 1 && $report['top'][0]['hits'] === 2, 'Only eligible calls, tenant separation, ranked links');
    $statsDb = splitPageMetricsDatabase(false);
    $columns = array_column($statsDb->query('PRAGMA table_info(page_hits)')->fetchAll(),'name');
    metricsAssert($columns === ['site_id','day','content_id','hits'], 'No visitor identifiers or arbitrary URLs');
    $statsDb->exec('BEGIN EXCLUSIVE');
    $start = microtime(true);
    splitRecordPageHit('a','GET',200,$page,false);
    metricsAssert(microtime(true)-$start < 0.3,'Locked database must not delay or break public page');
    $statsDb->exec('ROLLBACK');
    $statsDb = null;
    putenv('CMS_PAGE_METRICS_DISABLE=1');
    splitRecordPageHit('a','GET',200,$page,false);
    metricsAssert(splitDashboardPageMetrics('a',$published)['status'] === 'disabled','Explicit opt out');
    putenv('CMS_PAGE_METRICS_DISABLE');
    metricsAssert(splitDashboardPageMetrics('a',$published)['total'] === 2,'No hits on failed writes or opt out');
    // Distinct date windows and a compact ranking of currently listed posts only.
    $e=str_repeat('e',32);$f=str_repeat('f',32);$published[]=['content_id'=>$e,'title'=>'Public page','slug'=>'public-page','role_key'=>'page','unlisted'=>false];
    $published[]=['content_id'=>$f,'title'=>'Older article','slug'=>'older-article','role_key'=>'post','unlisted'=>false];
    $statsDb=splitPageMetricsDatabase(false);$ins=$statsDb->prepare('INSERT INTO page_hits(site_id,day,content_id,hits) VALUES(?,?,?,?)');
    foreach([[$e,gmdate('Y-m-d'),5],[$f,gmdate('Y-m-d',time()-15*86400),7],[$b,gmdate('Y-m-d'),4],[$d,gmdate('Y-m-d'),3],[$a,gmdate('Y-m-d',time()+86400),999],[$a,gmdate('Y-m-d',time()-40*86400),100]] as [$id,$day,$hits])$ins->execute(['a',$day,$id,$hits]);
    $report7=splitDashboardPageMetrics('a',$published,7);$report30=splitDashboardPageMetrics('a',$published,30);
    metricsAssert($report7['periods']===[7=>14,30=>21]&&$report7['total']===14&&$report30['total']===21,'Actual distinct 7/30 day counts; future and old days excluded');
    metricsAssert(array_column($report7['top_posts'],'content_id')===[$a]&&array_column($report30['top_posts'],'content_id')===[$f,$a],'Top posts use selected period, no pages/unlisted/deleted records');
    metricsAssert(array_column($report7['top'],'content_id')===[$e,$a]&&array_column($report30['top'],'content_id')===[$f,$e,$a],'Generic ranked entries still supported');
    metricsAssert($report30['first_day']===gmdate('Y-m-d',time()-40*86400)&&$report30['last_day']===gmdate('Y-m-d'),'Coverage dates actual and no future date');
    $ins=$statsDb=null;
    echo "Dashboard metrics: passed\n";
} finally {
    putenv('CMS_PAGE_METRICS_DISABLE');
    foreach(glob($root . '/private/state/page-metrics.sqlite*') ?: [] as $file) { unlink($file); }
    rmdir($root . '/private/state'); rmdir($root . '/private'); rmdir($root);
}
