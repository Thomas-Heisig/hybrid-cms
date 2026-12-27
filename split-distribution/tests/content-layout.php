<?php
declare(strict_types=1);

$project = dirname(__DIR__);
if (($argv[1] ?? '') !== '--child') {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-layout-test-' . bin2hex(random_bytes(8));
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $root],
        [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Layout test process could not start.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $status = proc_close($process);
    $path = realpath($root);
    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-layout-test-';
    if ($path !== false && stripos($path, $prefix) === 0) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
    if ($status !== 0) {
        throw new RuntimeException($stdout . $stderr);
    }
    echo $stdout;
    exit(0);
}
$root = $argv[2] ?? '';
$prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-layout-test-';
if (preg_match('/\A' . preg_quote($prefix, '/') . '[a-f0-9]{16}\z/D', $root) !== 1 || file_exists($root)) {
    throw new RuntimeException('Invalid fixture root.');
}
$state = $root . '/private/state';
$config = $root . '/content-data/site-config';
mkdir($state, 0700, true);
mkdir($config, 0700, true);
file_put_contents($config . '/site.json', json_encode(['schema_version'=>1,'site_id'=>'layout-test',
    'site_key'=>'layout-test','site_name'=>'Layout Test','language'=>'de'], JSON_THROW_ON_ERROR));
foreach (['cms' => 1, 'content' => 5] as $name => $count) {
    $db = new PDO('sqlite:' . $state . '/' . $name . '.sqlite', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    for ($i=1; $i<=$count; $i++) {
        $db->exec(file_get_contents($project . '/core/database/schema/' . $name . '-v' . $i . '.sql'));
    }
    $db->exec('PRAGMA user_version=' . $count);
    $db=null;
}
putenv('CMS_INSTANCE_ROOT=' . $root);
require_once $project . '/core/app/split-runtime.php';
require_once $project . '/core/app/split-content-history.php';
function layoutExpect(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function rejectLayout(callable $action, string $message): void
{
    try { $action(); } catch (InvalidArgumentException $expected) {return;}
    throw new RuntimeException($message);
}
function layoutInput(string $type, string $intro, bool $flags): array
{
    return ['type'=>$type,'intro'=>$intro,'search'=>$flags?'1':'0',
        'letters'=>$flags?'1':'0','abbreviations'=>$flags?'1':'0'];
}
function layoutJSON(mixed $value): string {return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
$site='layout-test';
$cms=splitCmsDatabase();
$cms->exec("INSERT INTO cms_instance(site_id,site_key,site_name,core_version,core_schema_version,data_schema_version) VALUES ('layout-test','layout-test','Layout Test','test',1,5)");
$cms->exec("INSERT INTO cms_roles(site_id,role_key,name) VALUES ('layout-test','editor','Editor'),('layout-test','reviewer','Reviewer')");
$editor=str_repeat('a',32);$reviewer=str_repeat('b',32);
foreach ([$editor=>'editor',$reviewer=>'reviewer'] as $actor=>$role) {
    $cms->prepare("INSERT INTO cms_users(site_id,user_id,login_name,display_name,password_hash,status,created_at,updated_at) VALUES (?,?,?,?,?,'active','2020','2020')")
        ->execute([$site,$actor,$role,$role,password_hash('fixture',PASSWORD_DEFAULT)]);
    $cms->prepare("INSERT INTO cms_user_roles(site_id,user_id,role_key,granted_at) VALUES (?,?,?,'2020')")
        ->execute([$site,$actor,$role]);
}
$db=splitContentDatabase();
$originalLayout=['type'=>'bibliografie','intro'=>'Öffentliche Einleitung','search'=>false,'letters'=>false,
    'abbreviations'=>false,'future_option'=>['flag'=>true,'items'=>[1,2]]];
$legacyMeta=layoutJSON(['native_page_layout'=>$originalLayout,'private_other'=>'never-project-this']);
layoutExpect(splitContentLayoutMetadata($legacyMeta,layoutInput('bibliografie','Öffentliche Einleitung',false))===$legacyMeta,
    'No-op changed source metadata bytes.');
$unknown=layoutJSON(['native_page_layout'=>['type'=>'future-profile','intro'=>'alt','future'=>['a'=>1]]]);
$unknownUpdated=json_decode(splitContentLayoutMetadata($unknown,layoutInput('__legacy','neu',false)),true);
layoutExpect($unknownUpdated['native_page_layout']['type']==='future-profile'
    && $unknownUpdated['native_page_layout']['future']===['a'=>1], 'Unknown legacy layout lost.');
layoutExpect(splitContentLayoutPublic($unknown)['type']==='standard','Unknown layout did not fallback.');
rejectLayout(fn()=>splitContentLayoutMetadata($legacyMeta,layoutInput('raw-html','x',false)),'Unknown input type accepted.');
rejectLayout(fn()=>splitContentLayoutMetadata($legacyMeta,layoutInput('artikel',str_repeat('x',1001),false)),'Oversized intro accepted.');
$invalid=layoutInput('artikel','x',false);$invalid['search']=true;
rejectLayout(fn()=>splitContentLayoutMetadata($legacyMeta,$invalid),'Unvalidated boolean accepted.');
$invalid=layoutInput('artikel','x',false);$invalid['extra']='inject';
rejectLayout(fn()=>splitContentLayoutMetadata($legacyMeta,$invalid),'Unknown new key accepted.');
layoutExpect(splitContentLayoutPublic('{"native_page_layout":{"type":"bibliografie","letters":"yes"}}')===null,
    'Invalid stored layout did not fail safely.');
layoutExpect(splitContentLayoutPublic($legacyMeta)===array_intersect_key($originalLayout,array_flip(['type','intro','search','letters','abbreviations'])),
    'Public projection exposes private fields or changes values.');

$body="Öffentliche Einleitung\n\nErklärung der Nachweise.\nLBO ist die Abkürzung für „Beispielbibliothek“.\n\n[1]\nA. Ahrens, Beispielwerk.\n// Quelle A.\n\n[2]\nBücher & Ort\n// Quelle B.\n\n[Quellennachtrag](https://example.test/)";
$id=splitCreateDraft('Literatur','literatur','Kurztext',$body,$editor,'source',[],[],null,null,'structured');
$q=$db->prepare('UPDATE content_versions SET metadata_json=? WHERE content_id=? AND version_no=1');
$q->execute([$legacyMeta,$id]);
$draft=$db->query("SELECT * FROM content_versions WHERE content_id=".$db->quote($id)." AND version_no=1")->fetch();
$other=splitCreateDraft('Thema','thema','','Thema',$editor,'topic');
splitPublishDraft($other,$editor,1);
splitAddContentRelation($db,$site,$id,$other,'belongsTo',2,'Fixture');
$media=str_repeat('c',32);$file=str_repeat('d',64);
$db->prepare("INSERT INTO media_assets(site_id,media_id,storage_key,media_type,mime_type,checksum,title,rights_status,created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([$site,$media,'fixture/media','image','image/png',str_repeat('e',64),'Nicht freigegeben','restricted','2020']);
$db->prepare("INSERT INTO media_files(site_id,file_id,media_id,variant_key,storage_key,mime_type,byte_size,checksum) VALUES (?,?,?,?,?,?,?,?)")
    ->execute([$site,$file,$media,'original','fixture/media/original.png','image/png',100,str_repeat('e',64)]);
$db->prepare("INSERT INTO content_media_usages(site_id,usage_id,media_id,content_id,version_id,block_id,usage_role,sort_order,created_at) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([$site,str_repeat('f',32),$media,$id,$draft['version_id'],'fixture-block','inline',7,'2020']);
splitPublishDraft($id,$editor,1);
$published=splitPublishedPages('literatur')[0];
layoutExpect($published['page_layout']['intro']==='Öffentliche Einleitung' && $published['public_media']===[],
    'Initial published layout or rights gate failed.');
$html=splitRenderContentLayoutBody($published['body_json'],$published['body_format'],$published['page_layout'],[]);
layoutExpect(str_contains($html,'2 Einträge') && str_contains($html,'Quelle A.') && str_contains($html,'Quelle B.')
    && str_contains($html,'Quellennachtrag') && !str_contains($html,'<script>alert') && !str_contains($html,'Bibliografie durchsuchen')
    && !str_contains($html,'Alphabetisches Register') && !str_contains($html,'Beispielbibliothek'),
    'Bibliography renderer mishandled text/flags.');
$originalPublished=$db->query("SELECT * FROM content_versions WHERE version_id=".$db->quote($published['version_id']))->fetch();
$input=layoutInput('bibliografie','Neue Einleitung <img src=x onerror=alert(1)>',true);
rejectLayout(fn()=>splitSaveContentLayoutDraft($id,2,$input,$reviewer),'Reviewer created layout draft.');
rejectLayout(fn()=>splitSaveContentLayoutDraft($id,1,$input,$editor),'Stale layout write accepted.');
layoutExpect(splitSaveContentLayoutDraft($id,2,$input,$editor)===3,'Layout draft not created.');
$working=$db->query("SELECT * FROM content_versions WHERE content_id=".$db->quote($id)." ORDER BY version_no DESC LIMIT 1")->fetch();
layoutExpect($working['lifecycle']==='draft' && $working['body_json']===$originalPublished['body_json']
    && $working['title']===$originalPublished['title'] && $working['role_key']===$originalPublished['role_key'],
    'Layout-only edit changed content.');
$workingMeta=json_decode($working['metadata_json'],true);
layoutExpect($workingMeta['native_page_layout']['future_option']===$originalLayout['future_option']
    && $workingMeta['private_other']==='never-project-this','Unrecognized saved metadata lost.');
layoutExpect(splitPublishedPages('literatur')[0]['page_layout']['intro']==='Öffentliche Einleitung',
    'Draft layout visible publicly.');
layoutExpect(splitSaveContentLayoutDraft($id,3,$input,$editor)===3,'Layout no-op created revision.');
$workingUsage=splitContentMediaUsages($db,$site,$working['version_id']);
layoutExpect(count($workingUsage)===1 && $workingUsage[0]['block_id']==='fixture-block'
    && (int)$workingUsage[0]['sort_order']===7,'Draft usage provenance lost.');
$diff=splitCompareContentVersions($db,$site,$id,$published['version_id'],$working['version_id']);
layoutExpect(in_array('Seitendarstellung',array_column($diff['changes'],'label'),true)
    && !str_contains(layoutJSON($diff),'never-project-this'),'Version comparison omitted layout or exposed private data.');
// Layout form belongs to the same editor identity; no separate config or content record.
$_SERVER['HTTPS']='on'; session_save_path($state);
$form=splitContentLayoutForm($working);
layoutExpect(str_contains($form,'save-page-layout') && str_contains($form,$id) && str_contains($form,'Darstellung als Entwurf speichern')
    && !str_contains($form,'never-project-this') && !str_contains($form,'<img src=x'),'Unsafe or disconnected editor form.');
splitPublishDraft($id,$editor,3);
$final=splitPublishedPages('literatur')[0];
layoutExpect($final['version_no']==4 && $final['page_layout']['search'] && $final['page_layout']['letters']
    && $final['page_layout']['abbreviations'] && $final['body_json']===$originalPublished['body_json'],
    'Published layout not rendered from new version.');
$finalHTML=splitRenderContentLayoutBody($final['body_json'],$final['body_format'],$final['page_layout'],[]);
layoutExpect(!str_contains(splitRenderContentLayoutBody(layoutJSON('[1]'."\n".'<script>alert(1)</script>'),'structured',$final['page_layout'],[]),'<script>alert'), 'Renderer allowed raw script.');
layoutExpect(str_contains($finalHTML,'Bibliografie durchsuchen') && str_contains($finalHTML,'Alphabetisches Register')
    && str_contains($finalHTML,'Beispielbibliothek') && str_contains($finalHTML,'Quellennachtrag')
    && !str_contains(h(splitContentLayoutLead($final['summary'],$final['page_layout'])),'<img src=x'),
    'Published bibliography controls or escaping failed.');
$finalUsage=splitContentMediaUsages($db,$site,$final['version_id']);
layoutExpect(count($finalUsage)===1 && $finalUsage[0]['block_id']==='fixture-block' && (int)$finalUsage[0]['sort_order']===7,
    'Publication lost exact media use.');
layoutExpect($final['public_media']===[] && splitPublicMediaRecord($db,$site,$media,$file)===null,
    'Non-approved media exposed by layout editing.');
layoutExpect($db->query('SELECT COUNT(*) FROM content_items')->fetchColumn()==2
    && $db->query('SELECT COUNT(*) FROM content_relations')->fetchColumn()==1,
    'Layout created a separate content identity or changed relation.');
layoutExpect($db->query("SELECT * FROM content_versions WHERE version_id=".$db->quote($published['version_id']))->fetch()===$originalPublished,
    'Original publication mutated.');
$overview=splitContentLayoutPublic(layoutJSON(['native_page_layout'=>['type'=>'uebersicht','intro'=>'','search'=>false,'letters'=>false,'abbreviations'=>false]]));
$overviewHtml=splitRenderContentLayoutBody(layoutJSON("# Erste Überschrift\n\nText"),'structured',$overview,[]);
layoutExpect(str_contains($overviewHtml,'Auf dieser Seite') && preg_match('/href="#([^"]+)".*id="\1"/s',$overviewHtml)===1,
    'Overview TOC anchor mismatch.');
layoutExpect(str_contains(splitRenderContentLayoutBody(layoutJSON('Keine nummerierten Quellen'),'plain',$final['page_layout'],[]),'Keine nummerierten Quellen'),
    'Malformed bibliography lost narrative fallback.');
layoutExpect($db->query('PRAGMA integrity_check')->fetchColumn()==='ok' && $db->query('PRAGMA foreign_key_check')->fetch()===false,
    'DB integrity failed.');
echo "Versioned content layout, publication, renderer, preservation and access checks passed.\n";
