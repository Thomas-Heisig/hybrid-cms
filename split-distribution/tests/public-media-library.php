<?php
declare(strict_types=1);

// Package CLI integration: no socket or persistent server, no user instance.
if (PHP_SAPI !== 'cli') { exit(1); }
$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-media-library-' . bin2hex(random_bytes(8));
$previousRoot = getenv('CMS_INSTANCE_ROOT');
$site = 'media-library-fixture';
function libraryCheck(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function libraryRemove(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) libraryRemove($entry->getPathname());
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) unlink($path);
}
function libraryCommand(array $command): array {
    $process = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    libraryCheck(is_resource($process), 'Could not start fixture process');
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    libraryCheck(proc_close($process) === 0, 'Fixture command failed: '.$stderr);
    return [$body, $stderr];
}
function libraryRequest(string $project, string $query = '', string $method = 'GET'): array {
    $code = 'parse_str($argv[2], $_GET); $_SERVER["REQUEST_METHOD"]=$argv[3]; '
        . '$_SERVER["REQUEST_URI"]="/bilderbibliothek.php?".$argv[2]; '
        . 'register_shutdown_function(static function(){fwrite(STDERR,"\nstatus=".(http_response_code() ?: 200)."\n");}); '
        . 'require $argv[1];';
    $start = hrtime(true);
    [$body,$stderr] = libraryCommand([PHP_BINARY,'-d','memory_limit=128M','-r',$code,
        $project.'/public/bilderbibliothek.php',$query,$method]);
    libraryCheck(preg_match('/\bstatus=(\d+)\b/', $stderr, $match) === 1, 'No route status: '.$stderr);
    return [(int)$match[1],$body,(hrtime(true)-$start)/1e9];
}
function libraryLinks(string $html): array {
    preg_match_all('/href="bilderbibliothek\.php\?id=([a-f0-9]{32})&amp;file=[a-f0-9]{64}">Details anzeigen/', $html, $matches);
    return $matches[1];
}
// Run connections in a child so Windows can remove the fixture after all PDO
// handles have been closed by process exit, including split-runtime statics.
if (($argv[1] ?? null) !== '--fixture-child') {
    try {
        [$output, $stderr] = libraryCommand([PHP_BINARY, __FILE__, '--fixture-child', $root]);
        echo $output;
    } finally {
        libraryRemove($root);
    }
    return;
}
$root = $argv[2] ?? '';
libraryCheck(dirname($root)===sys_get_temp_dir() && preg_match('/\Acms-media-library-[a-f0-9]{16}\z/D', basename($root))===1
    && !file_exists($root), 'Invalid isolated fixture directory');
try {
    foreach (['/content-data/site-config','/private/state'] as $directory) {
        libraryCheck(mkdir($root.$directory,0700,true), 'Fixture directory failed');
    }
    file_put_contents($root.'/content-data/site-config/site.json',json_encode([
        'schema_version'=>1,'site_id'=>$site,'site_key'=>$site,'site_name'=>'Media library fixture','language'=>'de',
    ],JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT='.$root);
    foreach ([['initialize-split-databases.php',$root],['initialize-site.php']] as $arguments) {
        $command=array_shift($arguments);
        libraryCommand([PHP_BINARY,$project.'/core/bin/'.$command,...$arguments]);
    }
    require_once $project.'/core/app/split-runtime.php';
    $db = splitContentDatabase();
    $stamp='2024-01-01T10:00:00Z';
    $content = $db->prepare('INSERT INTO content_items (site_id,content_id,created_at,deleted_at) VALUES (?,?,?,?)');
    $version = $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $publication = $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,expires_at,route) VALUES (?,?,?,?,?,?)');
    $asset = $db->prepare('INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,title,alt_text,creator,license,rights_status,source_url,created_at,status,deleted) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $file = $db->prepare('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)');
    $usage = $db->prepare('INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)');
    $id=static fn(int $i):string=>sprintf('%032x',$i);
    $fileId=static fn(int $i):string=>sprintf('%064x',$i);
    $addPage=static function(int $i,string $title,string $slug,string $lifecycle='published',string $metadata='{}',?string $publishedAt=null,?string $expires=null,?string $deleted=null)
        use ($site,$stamp,$content,$version,$publication,$id): void {
        $key=$id($i);
        $content->execute([$site,$key,$stamp,$deleted]);
        $version->execute([$site,$key,$key,1,'post','default',$title,$slug,'de','plain','"Fixture public text"',$metadata,$lifecycle,1,$stamp]);
        if ($lifecycle==='published') $publication->execute([$site,$key,$key,$publishedAt??$stamp,$expires,'/'.$slug]);
    };
    $addMedia=static function(int $i,string $title,string $rights='approved',string $mime='image/png',string $prefix='media')
        use ($site,$stamp,$asset,$file,$id,$fileId):void {
        $mid=$id($i);$fid=$fileId($i);$key=$prefix.'/'.$mid;
        $asset->execute([$site,$mid,$key,$mime==='image/png'?'image':'document',$mime,$title,'Alt '.$title,'Fixture author','CC BY-SA 4.0',$rights,
            'https://example.test/source/'.$i,$stamp,'active',0]);
        $file->execute([$site,$fid,$mid,'original',$key.'/original',$mime,100,hash('sha256',$mid)]);
    };
    $usageNo=20000;
    $addUsage=static function(int $media,int $page) use ($site,$stamp,$usage,$id,&$usageNo):void {
        $usage->execute([$site,$id(++$usageNo),$id($media),$id($page),$id($page),null,'body',0,$stamp]);
    };
    $db->beginTransaction();
    for ($i=1;$i<=6208;$i++) $addPage($i,sprintf('Fixture %04d',$i),'fixture-'.$i);
    // The catalog's only images are at the end of 63 legacy page scans.
    for ($i=1;$i<=26;$i++) {
        $addMedia(10000+$i,sprintf('Testbild %02d',$i));
        $addUsage(10000+$i,6180+$i);
    }
    $addUsage(10001,6207); // same asset in a second public article
    $addMedia(10027,'Testbild Dokument','approved','application/pdf');
    $addUsage(10027,6208);
    foreach ([
        [6210,'Draft secret','draft','{}',null,null,null],
        [6211,'Unlisted secret','published','{"public_unlisted":true}',null,null,null],
        [6212,'Future secret','published','{}','2999-01-01T00:00:00Z',null,null],
        [6213,'Expired secret','published','{}',null,'2025-01-01T00:00:00Z',null],
        [6214,'Deleted secret','published','{}',null,null,$stamp],
    ] as [$i,$title,$status,$meta,$at,$expires,$deleted]) {
        $addPage($i,$title,'private-'.$i,$status,$meta,$at,$expires,$deleted);
        $addMedia(10000+$i,$title);
        $addUsage(10000+$i,$i);
        $addUsage(10001,$i); // detail page must not expose hidden article links
    }
    $addMedia(10028,'Restricted secret','restricted');$addUsage(10028,6208);
    $addMedia(10029,'Unverified secret','unverified');$addUsage(10029,6208);
    // Uploaded assets without a matching independent approved review must be absent.
    $addMedia(10030,'Review missing secret','approved','image/png','uploads');$addUsage(10030,6208);
    $db->commit();
    $source=file_get_contents($project.'/public/bilderbibliothek.php');
    libraryCheck(substr_count($source,'splitPublishedPages(')===1
        && substr_count($source,'publicPages: $pages')===2, 'Archive no longer uses a single reusable public projection');
    // Baseline work count/timing uses the exact old OFFSET loop. The comparison
    // is reported, not asserted as wall clock can vary across hosts.
    $count=0;$offset=0;$started=hrtime(true);
    do {
        $window=splitPublishedPages(null,100,$offset,queryObserver:static function(float $ms) use (&$count):void{$count++;});
        $offset+=count($window);
    } while(count($window)===100);
    $oldTime=(hrtime(true)-$started)/1e9;
    $newCount=0;$started=hrtime(true);
    $all=splitPublishedPages(queryObserver:static function(float $ms) use (&$newCount):void{$newCount++;});
    $newTime=(hrtime(true)-$started)/1e9;
    libraryCheck($count===63&&$offset===6208&&$newCount===1&&count($all)===6208,'Current listed projection work count changed');
    unset($all,$window);
    [$status,$first,$firstTime]=libraryRequest($project,'q=Testbild');
    libraryCheck($status===200 && count(libraryLinks($first))===24
        && str_contains($first,'q=Testbild&amp;page=2'),'First filtered window or next page is wrong');
    [$status,$second,$secondTime]=libraryRequest($project,'q=Testbild&page=2');
    libraryCheck($status===200 && count(libraryLinks($second))===3 && str_contains($second,'q=Testbild&amp;page=1')
        && !str_contains($second,'q=Testbild&amp;page=3'),'Final window or previous page is wrong');
    $expected=array_map($id,range(10001,10027));
    libraryCheck(array_merge(libraryLinks($first),libraryLinks($second))===$expected,'Page ordering, deduplication or attachment coverage changed');
    [$status,$match]=libraryRequest($project,'q=Fixture+6207');
    libraryCheck($status===200 && libraryLinks($match)===[$id(10001)], 'Filter by second public usage lost');
    [$status,$empty]=libraryRequest($project,'q=secret');
    libraryCheck($status===200 && libraryLinks($empty)===[] && !str_contains($empty,'Restricted secret'),'Protected assets appear in search');
    [$status,$detail,$detailTime]=libraryRequest($project,'id='.$id(10001).'&file='.$fileId(10001));
    libraryCheck($status===200 && str_contains($detail,'index.php?seite=fixture-6181')
        && str_contains($detail,'index.php?seite=fixture-6207') && !str_contains($detail,'private-621')
        && str_contains($detail,'Fixture author') && str_contains($detail,'CC BY-SA 4.0')
        && str_contains($detail,'https://example.test/source/10001'),'Media details lost usages, privacy, source or rights attribution');
    foreach ([10028,10029,10030,16210,16211,16212,16213,16214] as $private) {
        [$status,$body]=libraryRequest($project,'id='.$id($private).'&file='.$fileId($private));
        libraryCheck($status===404 && !str_contains($body,'secret'),'Protected media detail accessible');
    }
    [$status,$body]=libraryRequest($project,'id='.$id(10001).'&file='.$fileId(10002));
    libraryCheck($status===404,'Wrong exact file ID accepted');
    // Assert a fresh request sees a rights withdrawal, no persistent public cache.
    $db->prepare('UPDATE media_assets SET rights_status=? WHERE site_id=? AND media_id=?')->execute(['restricted',$site,$id(10001)]);
    [$status,$body]=libraryRequest($project,'id='.$id(10001).'&file='.$fileId(10001));
    libraryCheck($status===404,'Updated rights hidden by stale public projection');
    foreach (['q[]=x','page=0','page=20002','page[]=1','id='.$id(10001),'id='.$id(10001).'&file=wrong'] as $bad) {
        [$status,$body]=libraryRequest($project,$bad);
        libraryCheck($status===400,'Malformed gallery request accepted');
    }
    [$status,$body]=libraryRequest($project,'q=Testbild&page=20001');
    libraryCheck($status===200 && libraryLinks($body)===[] && !str_contains($body,'page=20002'),'Bounded high page failed');
    [$status,$body]=libraryRequest($project,'','POST');
    libraryCheck($status===405,'Non-GET request accepted');
    printf("6,208 listed records: old projection queries %d (%.3fs), new %d (%.3fs); CLI overview p1=%.3fs p2=%.3fs detail=%.3fs. Publication, pagination, source links and rights checks passed.\n",
        $count,$oldTime,$newCount,$newTime,$firstTime,$secondTime,$detailTime);
} finally {
    putenv($previousRoot===false?'CMS_INSTANCE_ROOT':'CMS_INSTANCE_ROOT='.$previousRoot);
}
