<?php
declare(strict_types=1);

$project = dirname(__DIR__);
$root = sys_get_temp_dir() . '/cms-tablet-navigation-' . bin2hex(random_bytes(8));
$server = null;
$oldRoot = getenv('CMS_INSTANCE_ROOT');
$oldPassword = getenv('CMS_BOOTSTRAP_PASSWORD');
function previewExpect(bool $ok, string $reason): void {
    if (!$ok) { throw new RuntimeException($reason); }
}
function previewRemove(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path) as $entry) { previewRemove($entry->getPathname()); }
        rmdir($path);
    } else { unlink($path); }
}
function previewRequest(string $url, string $session = '', string $method = 'GET'): array {
    $body = file_get_contents($url, false, stream_context_create(['http' => [
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20, 'method' => $method,
        'header' => $session === '' ? '' : 'Cookie: PHPSESSID=' . $session,
    ]]));
    return [(string) $body, implode("\n", $http_response_header ?? [])];
}
try {
    foreach (['/content-data/site-config', '/private/state', '/sessions'] as $directory) {
        previewExpect(mkdir($root . $directory, 0700, true), 'Test directory could not be created.');
    }
    file_put_contents($root . '/content-data/site-config/site.json', json_encode([
        'schema_version' => 1, 'site_id' => 'preview-test', 'site_key' => 'preview-test',
        'site_name' => 'Musterlandschaft', 'language' => 'de', 'site_description' => 'Entdecken Sie Themen, Ideen und Geschichten. Eine Website zum Stöbern, Lesen und Nachdenken.',
    ], JSON_THROW_ON_ERROR));
    putenv('CMS_INSTANCE_ROOT=' . $root);
    putenv('CMS_BOOTSTRAP_PASSWORD=' . bin2hex(random_bytes(24)));
    foreach ([['initialize-split-databases.php', $root], ['initialize-site.php'],
        ['bootstrap-admin.php', 'preview-admin', 'Preview Admin']] as $arguments) {
        $command = array_shift($arguments);
        $proc = proc_open([PHP_BINARY, $project . '/core/bin/' . $command, ...$arguments],
            [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        previewExpect(is_resource($proc), 'Could not initialize test.');
        fclose($pipes[0]); $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        previewExpect(proc_close($proc) === 0, $output);
    }
    require_once $project . '/core/app/split-runtime.php';
    $cms = new PDO('sqlite:' . $root . '/private/state/cms.sqlite');
    $user = $cms->query("SELECT user_id,password_hash FROM cms_users WHERE login_name='preview-admin'")->fetch(PDO::FETCH_ASSOC);
    previewExpect(is_array($user), 'Admin fixture missing.');
    $cms = null;
    $db = new PDO('sqlite:' . $root . '/private/state/content.sqlite');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stamp='2024-01-01T10:00:00Z';
    // Original, non-identifying illustrations solely for this synthetic render fixture.
    $palette=[['#e6dfc9','#adbea5','#536d57','#ede8da','#8b7861'],['#ebe5d7','#c4b8a2','#807565','#f0eadf','#5b605e'],['#dbe8e6','#9ebdb9','#316b73','#f8f6ed','#bd9255'],['#f0e2d2','#d2b998','#8d755c','#f9f4e9','#62715d']];
    $mediaIds=[];
    foreach($palette as $i=>$colors){
        $id=substr(hash('sha256','fixture-media-'.$i),0,32);$mediaIds[]=$id;
        $dir=$root.'/content-data/content/cms/native/media/'.$id;mkdir($dir,0700,true);
        $image=imagecreatetruecolor(1200,700);
        $color=static function(string $hex)use($image):int{return imagecolorallocate($image,hexdec(substr($hex,1,2)),hexdec(substr($hex,3,2)),hexdec(substr($hex,5,2)));};
        [$bg,$muted,$dark,$paper,$line]=array_map($color,$colors);imagefill($image,0,0,$bg);
        if($i===0){
            imagefilledellipse($image,890,160,135,135,$paper);imagefilledpolygon($image,[0,520,0,390,220,210,480,425,720,250,1200,430,1200,700,0,700],$muted);imagefilledpolygon($image,[0,620,285,390,600,545,900,390,1200,520,1200,700,0,700],$dark);
            imagefilledpolygon($image,[0,620,400,545,650,565,970,700,380,700],$paper);imagefilledrectangle($image,700,420,870,560,$paper);imagefilledpolygon($image,[675,425,785,355,895,425],$line);imagefilledrectangle($image,768,495,801,559,$line);
        }elseif($i===1){
            imagefilledrectangle($image,80,112,1120,590,$paper);imagefilledpolygon($image,[80,112,510,112,510,590,80,590],$muted);imagefilledpolygon($image,[510,110,1120,110,1120,330,510,430],$line);imagefilledpolygon($image,[510,430,1120,330,1120,590,510,590],$dark);for($row=0;$row<12;$row++){imageline($image,530,115+$row*35,1090,145+$row*35,$paper);}
        }elseif($i===2){
            for($bar=0;$bar<5;$bar++){imagefilledrectangle($image,160+$bar*190,520-($bar+1)*72,250+$bar*190,550,$bar%2?$line:$dark);}imageline($image,100,550,1110,550,$dark);imagefilledellipse($image,920,155,125,125,$paper);
        }else{
            for($sheet=0;$sheet<4;$sheet++){imagefilledrectangle($image,160+$sheet*150,110+$sheet*55,700+$sheet*125,490+$sheet*46,$sheet%2?$muted:$paper);imagerectangle($image,160+$sheet*150,110+$sheet*55,700+$sheet*125,490+$sheet*46,$line);}for($row=0;$row<6;$row++)imageline($image,690,300+$row*34,1000,300+$row*34,$dark);
        }
        [$targetWidth,$targetHeight]=[[1200,400],[440,1100],[720,720],[1200,700]][$i];
        $resized=imagescale($image,$targetWidth,$targetHeight);imagedestroy($image);$image=$resized;
        imagejpeg($image,$dir.'/original.jpg',86);imagedestroy($image);$bytes=(string)file_get_contents($dir.'/original.jpg');$sha=hash('sha256',$bytes);$storage='media/'.$id.'/original.jpg';
        $db->prepare('INSERT INTO media_assets (site_id,media_id,storage_key,media_type,mime_type,checksum,title,alt_text,creator,license,rights_status,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['preview-test',$id,$storage,'image','image/jpeg',$sha,'Musterillustration','Schematische Illustration',($i===1?'Sehr langer Bildnachweis der neutralen Musterredaktion mit vollständigem Namen':'CMS-Muster'),'Eigene Musterillustration','approved',$stamp]);
        $db->prepare('INSERT INTO media_files (site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)')->execute(['preview-test',hash('sha256',$storage),$id,'original',$storage,'image/jpeg',strlen($bytes),$sha]);
    }
    $entries=[['Orte und Landschaften','orte-und-landschaften','topic','Kleine Entdeckungen am Wegesrand und die Geschichten dahinter.',0],['Material und Handwerk','material-und-handwerk','project','Vom ersten Entwurf zur handwerklichen Umsetzung – verständlich erklärt.',1],['Zahlen und Zusammenhänge','zahlen-und-zusammenhaenge','topic','Daten, Vergleiche und Ideen in übersichtlicher Form.',2],['Archiv und Quellen','archiv-und-quellen','collection','Dokumente, Belege und Wissenswertes zum Weiterlesen.',3],['Eine Geschichte zum Entdecken','geschichte-entdecken','post','Ein kurzer redaktioneller Beitrag aus dem neutralen Musterbestand.',0],['Ein Blick in die Werkstatt','blick-in-werkstatt','post','Wie Ideen Schritt für Schritt Gestalt annehmen.',1],['Wissen im Wandel','wissen-im-wandel','post','Neue Gedanken und Perspektiven auf ältere Themen.',2],['Über dieses Projekt','ueber-das-projekt','page','Eine vielseitige Musterwebsite. Alle Inhalte sind frei erfunden.',3]];
    $cards=[];
    foreach($entries as $i=>[$title,$slug,$role,$summary,$media]){
        $id=substr(hash('sha256','fixture-content-'.$i),0,32);$db->prepare('INSERT INTO content_items (site_id,content_id,created_at,created_by) VALUES (?,?,?,?)')->execute(['preview-test',$id,$stamp,$user['user_id']]);
        $db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute(['preview-test',$id,$id,1,$role,'default',$title,$slug,$summary,'de','plain',json_encode($summary),'{}','published',1,$user['user_id'],$stamp]);
        $db->prepare('INSERT INTO content_publications (site_id,content_id,version_id,published_at,route) VALUES (?,?,?,?,?)')->execute(['preview-test',$id,$id,$stamp,'/'.$slug]);
        if(!in_array($i,[3,6],true))$db->prepare('INSERT INTO content_media_usages (site_id,usage_id,media_id,content_id,version_id,sort_order,usage_role,created_at) VALUES (?,?,?,?,?,?,?,?)')->execute(['preview-test',substr(hash('sha256','fixture-usage-'.$i),0,32),$mediaIds[$media],$id,$id,0,'cover',$stamp]);
        if($i<4)$cards[]=['label'=>$title,'target'=>'content:'.$id,'media_id'=>($i===3?'':$mediaIds[$media])];
    }
    $db=null;
    $elements=['schema_version'=>1,'site_id'=>'preview-test','enabled'=>true,'navigation'=>[['label'=>'Startseite','target'=>'route:home'],['label'=>'Orte','target'=>'route:places'],['label'=>'Zeitreise','target'=>'route:chronology'],['label'=>'Themen','target'=>'route:topics'],['label'=>'Geschichten','target'=>'route:posts'],['label'=>'Quellen & Medien','target'=>'route:sources'],['label'=>'Suche','target'=>'route:search'],['label'=>'Orte als Liste','target'=>'route:places-list','parent'=>'route:places'],['label'=>'Ereignisse','target'=>'route:chronology-events','parent'=>'route:chronology'],['label'=>'Personen','target'=>'route:people','parent'=>'route:topics'],['label'=>'Sagen und Legenden','target'=>'route:legends','parent'=>'route:posts'],['label'=>'Bibliothek','target'=>'route:collections','parent'=>'route:sources']], 'footer_links'=>[['label'=>'Startseite','target'=>'route:home'],['label'=>'Quellen','target'=>'route:sources']], 'footer_note'=>'Musterwelt – neutrale Theme-Vorschau','home_enabled'=>true,'home_heading'=>'Themen entdecken','home_cards'=>$cards,'archive_heading'=>'Weiterführende Sammlungen','archive_cards'=>[]];
    file_put_contents($root.'/content-data/site-config/website-elements.json',json_encode($elements,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    $themes=[];$allThemes=splitThemeCatalog();
    foreach($allThemes as $id=>$theme){
        $sample=['logo'=>$mediaIds[3],'hero_title'=>'Wissen. Ideen. Geschichten.','hero_intro'=>'Entdecken Sie Orte, Themen und Zusammenhänge – eine Website zum Stöbern und Weiterlesen.','hero_label'=>'Digitale Musterwelt','hero_button'=>'Inhalte entdecken','discover_title'=>'Themen entdecken','recent_title'=>'Neu in der Musterwelt','hero_image'=>$mediaIds[0], 'hero_art_text'=>'01','hero_art_caption'=>'Schematische Musterillustration','place_art'=>$mediaIds[0],'story_art'=>$mediaIds[3],'landscape_art'=>$mediaIds[0],'placeholder_1'=>$mediaIds[1],'placeholder_2'=>$mediaIds[2],'placeholder_3'=>$mediaIds[3]];
        if($id==='zahlenforum'){$sample['hero_image']='none';$sample['hero_art_text']='25';$sample['hero_art_caption']='Beispielkennzahl';}
        if($id==='steinwerk')$sample['hero_image']=$mediaIds[1];
        if($id==='www1991')$sample['hero_image']='none';
        $themes[$id]=array_intersect_key($sample,$theme['config_schema']);
    }
    file_put_contents($root.'/content-data/site-config/theme-settings.json',json_encode(['schema_version'=>1,'site_id'=>'preview-test','themes'=>$themes],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
    file_put_contents($root.'/fixture-themes.json',json_encode(['ids'=>['heimatatlas'],'actor'=>$user['user_id']],JSON_THROW_ON_ERROR));
    $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);previewExpect(is_resource($socket),'No test port.');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$project.'/public'],[0=>['pipe','r'],1=>['file',$root.'/stdout.log','a'],2=>['file',$root.'/stderr.log','a']],$pipes);previewExpect(is_resource($server),'Could not start fixture server.');fclose($pipes[0]);
    $base='http://127.0.0.1:'.$port.'/';for($i=0;$i<50;$i++){$probe=@fsockopen('127.0.0.1',$port,$errno,$errstr,.1);if(is_resource($probe)){fclose($probe);break;}usleep(100000);}
    $process=proc_open(['node',$project.'/tests/fixtures/tablet-navigation-browser.cjs',$base,$root],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);previewExpect(is_resource($process),'Screenshot browser launch failed.');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);echo $out;if($err!=='')fwrite(STDERR,$err);previewExpect($status===0,'Tablet navigation regression.');
} finally {
    $db=null;$cms=null;if(is_resource($server)){proc_terminate($server);proc_close($server);}foreach(['CMS_INSTANCE_ROOT'=>$oldRoot,'CMS_BOOTSTRAP_PASSWORD'=>$oldPassword] as $key=>$value)putenv($value===false?$key:$key.'='.$value);if(is_dir($root))previewRemove($root);
}