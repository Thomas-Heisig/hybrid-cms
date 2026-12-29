<?php
declare(strict_types=1);

// Real public HTTP projection, no requests to external source addresses.
$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-public-field-urls-' . bin2hex(random_bytes(6));
$config = $root . '/content-data/site-config';
$state = $root . '/private/state';
$oldRoot = getenv('CMS_INSTANCE_ROOT'); $oldPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
$server = null; $db = null;
function urlCheck(bool $ok, string $reason): void { if (!$ok) throw new RuntimeException($reason); }
function urlPage(string $base, string $query): string {
    $body = file_get_contents($base . $query, false, stream_context_create(['http'=>['ignore_errors'=>true,'follow_location'=>0,'timeout'=>15]]));
    urlCheck(is_string($body) && str_contains(($http_response_header ?? [])[0] ?? '', ' 200 '), 'Unexpected HTTP status: ' . $query);
    return $body;
}
function urlDom(string $body): DOMXPath {
    $old = libxml_use_internal_errors(true);
    $doc = new DOMDocument(); $doc->loadHTML($body, LIBXML_NONET);
    libxml_clear_errors(); libxml_use_internal_errors($old);
    return new DOMXPath($doc);
}
function anchors(DOMXPath $xp): array {
    $links = [];
    foreach ($xp->query('//main//a[@href]') as $link) $links[$link->getAttribute('href')][] = $link;
    return $links;
}
try {
    foreach ([$config,$state] as $dir) urlCheck(mkdir($dir,0700,true), 'Fixture directory missing.');
    file_put_contents($config . '/site.json', json_encode(['schema_version'=>1,'site_id'=>'url-fixture','site_key'=>'url-fixture',
        'site_name'=>'Mineral Fixture','language'=>'de','public_base_url'=>'https://fixture.example/'], JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT='.$root); putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
    foreach ([['initialize-split-databases.php',$root],['initialize-site.php'],['bootstrap-admin.php','url-admin','Fixture Admin']] as $arguments) {
        $script = array_shift($arguments);
        $proc=proc_open([PHP_BINARY,$project.'/core/bin/'.$script,...$arguments],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        urlCheck(is_resource($proc),'Fixture initialization failed.'); fclose($pipes[0]);
        $output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        urlCheck(proc_close($proc)===0,$output);
    }
    require_once $project . '/core/app/split-runtime.php';
    $db=splitContentDatabase();
    $user=(string)splitCmsDatabase()->query("SELECT user_id FROM cms_users WHERE login_name='url-admin'")->fetchColumn();
    $plain='https://plain-text.example/read'; $original='https://original-source.example/record?a=one&b=two#section';
    $second='http://archive-source.example/catalogue'; $legacy='https://legacy-source.example/item';
    $secret='https://secret-field.example/private'; $private='https://private-field.example/invisible';
    $invalid=[
        'broken_js'=>'javascript:alert(1)', 'broken_data'=>'data:text/html,<script>alert(1)</script>',
        'broken_relative'=>'//evil.example/link', 'broken_missing'=>'https://', 'broken_local'=>'/native/path',
        'broken_backslash'=>'https://authority.example\\@evil.example/path',
        'broken_space'=>"https://control.example/line\nbreak", 'broken_quote'=>'https://quote.example/" onclick="alert(1)',
        'broken_userinfo'=>'https://fake-user:fake-secret@userinfo.example/path',
    ];
    foreach ([['url','url','Originalquelle',true,false],['other_url','url','Archivquelle',true,false],
        ['source_url','text','Historischer Originalquellen-Eintrag',true,false],['plain_text','text','Textfeld',true,false],
        ['author','text','Autor / Herausgeber',true,false],['citation','textarea','Vollständiger Quellenverweis',true,false],
        ['private_url','url','Internes Feld',false,false],['secret_url','url','Vertrauliches Feld',false,true]] as [$key,$type,$label,$public,$sensitive]) {
        splitUpsertContentFieldDefinition($db,'url-fixture','source',$key,$type,$label,$public,$sensitive,'optional');
    }
    foreach (array_keys($invalid) as $key) splitUpsertContentFieldDefinition($db,'url-fixture','source',$key,'url',$key,true,false,'optional');
    $source=splitCreateDraft('Original Source','quelle-fixture','Beleg','Veröffentlichter Quelleninhalt',$user,'source',[
        'url'=>$original,'other_url'=>$second,'plain_text'=>$plain,'author'=>'Fixture Author','citation'=>'Fixture full citation, edition 1',
        'private_url'=>$private,'secret_url'=>$secret]);
    splitPublishDraft($source,$user,1);
    $legacyId=splitCreateDraft('Legacy Source','legacy-fixture','','Legacy credit',$user,'source',['source_url'=>$legacy,'author'=>'Legacy Author']);
    splitPublishDraft($legacyId,$user,1);
    $article=splitCreateDraft('Fixture Article','artikel-fixture','','Artikel mit Quellen',$user,'post'); splitPublishDraft($article,$user,1);
    $db->prepare('INSERT INTO evidence_links(evidence_id,site_id,content_id,source_content_id,relation_type,locator,review_status) VALUES (?,?,?,?,?,?,?)')
        ->execute([str_repeat('e',32),'url-fixture',$article,$source,'cites','S. 7','verified']);
    // Emulate pre-existing imported invalid fields, bypassing the normal form validator only in this fixture.
    $version=$db->prepare('SELECT version_id FROM content_publications WHERE site_id=? AND content_id=? LIMIT 1');
    $version->execute(['url-fixture',$source]); $versionId=$version->fetchColumn();
    foreach ($invalid as $key=>$value) $db->prepare('INSERT INTO content_field_values(site_id,version_id,field_key,value_json,value_status) VALUES (?,?,?,?,?) ON CONFLICT(site_id,version_id,field_key) DO UPDATE SET value_json=excluded.value_json,value_status=excluded.value_status')
        ->execute(['url-fixture',$versionId,$key,json_encode($value,JSON_THROW_ON_ERROR),'provided']);
    $before=$db->query('SELECT * FROM content_field_values ORDER BY version_id,field_key')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($invalid as $value) urlCheck(splitPublicFieldHttpUrl($value)===null,'Unsafe link accepted.');
    urlCheck(splitPublicFieldHttpUrl($original)===$original && splitPublicFieldHttpUrl($second)===$second,'Valid URL altered.');
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr); urlCheck(is_resource($socket),'No fixture port.');
    $port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1); fclose($socket);
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$project.'/public'],[0=>['pipe','r'],1=>['file',$root.'/server.log','a'],2=>['file',$root.'/server.log','a']],$pipes);
    urlCheck(is_resource($server),'Test server unavailable.'); fclose($pipes[0]);
    $base='http://127.0.0.1:'.$port.'/'; for($i=0;$i<50;$i++){ $probe=@fsockopen('127.0.0.1',$port);if(is_resource($probe)){fclose($probe);break;}usleep(100000); }
    foreach ([null,'klar','heimatatlas'] as $theme) {
        if($theme!==null)file_put_contents($config.'/theme-selection.json',json_encode(['schema_version'=>3,'site_id'=>'url-fixture','theme_id'=>$theme],JSON_THROW_ON_ERROR));
        $body=urlPage($base,'index.php?seite=quelle-fixture'); $xp=urlDom($body); $links=anchors($xp);
        foreach ([$original=>'Originalquelle',$second=>'Archivquelle'] as $url=>$label) {
            $anchor=$links[$url][0]??null;
            urlCheck($anchor instanceof DOMElement && count($links[$url])===1 && $anchor->textContent===$url
                && $anchor->getAttribute('aria-label')===$label.': '.$url
                && $anchor->getAttribute('rel')==='noopener noreferrer' && !$anchor->hasAttribute('target'), 'Missing safe and accessible full URL: '.$theme);
        }
        urlCheck(!isset($links[$plain])&&str_contains($body,h($plain))&&str_contains($body,'Fixture Author')&&str_contains($body,'Fixture full citation, edition 1'),'Text or attribution altered.');
        foreach ($invalid as $value) urlCheck(!isset($links[$value])&&str_contains($body,h($value)),'Imported invalid public value not preserved as inert escaped text.');
        urlCheck(!str_contains($body,$private)&&!str_contains($body,$secret)&&!str_contains($body,'Internes Feld')&&!str_contains($body,'Vertrauliches Feld'),'Private fields exposed.');
        $articleBody=urlPage($base,'index.php?seite=artikel-fixture');$articleLinks=anchors(urlDom($articleBody));
        urlCheck(isset($articleLinks['index.php?seite=quelle-fixture']) && str_contains($articleBody,'S. 7'),'Existing linked source and locator missing.');
    }
    $directory=urlPage($base,'index.php?ansicht=quellen');$directoryLinks=anchors(urlDom($directory));
    urlCheck(isset($directoryLinks[$original],$directoryLinks[$legacy]) && !isset($directoryLinks[$plain]),'Typed and established legacy original-source URLs must remain available, not arbitrary text.');
    $sourceApi=urlPage($base,'api.php?slug=quelle-fixture');
    urlCheck(!str_contains($sourceApi,$private)&&!str_contains($sourceApi,$secret),'Private fields leaked in API.');
    urlCheck($before===$db->query('SELECT * FROM content_field_values ORDER BY version_id,field_key')->fetchAll(PDO::FETCH_ASSOC),'URL rendering altered stored fields.');
    echo "Public URL fields: native/Klar/Heimatatlas HTTP, source attribution and exact links, old semantic key, invalid text, private fields and unchanged stored values passed.\n";
} finally {
    $db=null; if(is_resource($server)){proc_terminate($server);proc_close($server);}
    putenv($oldRoot===false?'CMS_INSTANCE_ROOT':'CMS_INSTANCE_ROOT='.$oldRoot);putenv($oldPassword===false?'CMS_BOOTSTRAP_PASSWORD':'CMS_BOOTSTRAP_PASSWORD='.$oldPassword);
    if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){$entry->isDir()&&!$entry->isLink()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($root);}
}
