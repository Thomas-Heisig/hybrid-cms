<?php
declare(strict_types=1);

$project = dirname(__DIR__);
if (($argv[1] ?? '') !== '--child') {
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hybrid-cms-template-test-' . bin2hex(random_bytes(8));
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
    $prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-template-test-';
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
$prefix = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'hybrid-cms-template-test-';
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
$cms->exec("INSERT INTO cms_roles(site_id,role_key,name) VALUES ('layout-test','editor','Editor'),('layout-test','reviewer','Reviewer'),('layout-test','admin','Admin')");
$editor=str_repeat('a',32);$reviewer=str_repeat('b',32);$admin=str_repeat('d',32);
foreach ([$editor=>'editor',$reviewer=>'reviewer',$admin=>'admin'] as $actor=>$role) {
    $cms->prepare("INSERT INTO cms_users(site_id,user_id,login_name,display_name,password_hash,status,created_at,updated_at) VALUES (?,?,?,?,?,'active','2020','2020')")
        ->execute([$site,$actor,$role,$role,password_hash('fixture',PASSWORD_DEFAULT)]);
    $cms->prepare("INSERT INTO cms_user_roles(site_id,user_id,role_key,granted_at) VALUES (?,?,?,'2020')")
        ->execute([$site,$actor,$role]);
}
$db=splitContentDatabase();
require_once $project . '/core/app/split-content-templates.php';
function tplSave(string $action,mixed $input,string $actor):void {
    splitSaveTemplateState($action,$input,splitTemplateRevisionToken(splitTemplateReadState()),$actor);
}
function tplMetadata(string $id): string {
    $db=splitContentDatabase();
    $q=$db->prepare('SELECT metadata_json FROM content_versions WHERE content_id=? ORDER BY version_no DESC LIMIT 1');
    $q->execute([$id]);return $q->fetchColumn();
}
$old=splitCreateDraft('Existing','existing','','Old',$editor,'post');
$oldMeta=tplMetadata($old);
layoutExpect(splitContentLayoutPublic($oldMeta)===null,'Default changed existing semantics.');
$token=splitTemplateRevisionToken(splitTemplateReadState());
rejectLayout(fn()=>tplSave('save',['post'=>'uebersicht'],$editor),'Editor changed templates.');
rejectLayout(fn()=>tplSave('save',['post'=>'php'],$admin),'Arbitrary PHP layout accepted.');
rejectLayout(fn()=>tplSave('save',['unknown'=>'standard'],$admin),'Unknown role accepted.');
$desired=['post'=>'uebersicht','source'=>'bibliografie','project'=>'artikel'];
tplSave('save',$desired,$admin);
layoutExpect(splitTemplateReadState()['active']===0,'Draft auto-published.');
rejectLayout(fn()=>splitSaveTemplateState('discard',null,$token,$admin),'Stale revision accepted.');
$before=splitCreateDraft('Before','before','','# Heading',$editor,'post',bodyFormat:'structured');
layoutExpect(splitContentLayoutPublic(tplMetadata($before))===null,'Unpublished template leaked.');
tplSave('publish',null,$admin);
layoutExpect(splitTemplateReadState()['active']===1,'Publish failed.');
$post=splitCreateDraft('New','new','','# Heading'."\n\nText",$editor,'post',bodyFormat:'structured');
$source=splitCreateDraft('Source','source','','[1]'."\n".'Author: Book',$editor,'source',bodyFormat:'structured');
$projectId=splitCreateDraft('Project','project','','Project',$editor,'project');
$meta=splitContentLayoutPublic(tplMetadata($post));
layoutExpect($meta['type']==='uebersicht','New post did not inherit active template.');
layoutExpect(str_contains(splitRenderContentLayoutBody(layoutJSON("# Heading\n\nText"),'structured',$meta),'Auf dieser Seite'),'Template did not render TOC.');
$book=splitContentLayoutPublic(tplMetadata($source));
layoutExpect($book['type']==='bibliografie' && $book['search'] && $book['letters'] && $book['abbreviations'],'Bibliography defaults missing.');
layoutExpect(str_contains(splitRenderContentLayoutBody(layoutJSON("[1]\nAuthor: Book"),'structured',$book),'Bibliografie durchsuchen'),'Bibliography template not rendered.');
layoutExpect(splitContentLayoutPublic(tplMetadata($projectId))['type']==='artikel','Project role not applied.');
layoutExpect(tplMetadata($old)===$oldMeta && splitContentLayoutPublic(tplMetadata($before))===null,'Existing content mutated.');
$legacy=layoutJSON(['native_page_layout'=>['type'=>'standard','intro'=>'Custom'],'unrelated'=>'kept']);
layoutExpect(splitTemplateLayoutMetadata($legacy,'post',splitTemplateReadState())===$legacy,'Explicit prior layout overwritten.');
$t=splitTemplateReadState();
tplSave('restore',0,$admin);
layoutExpect(splitTemplateReadState()['draft']===[] && splitTemplateReadState()['active']===1,'Restore bypassed approval.');
tplSave('publish',null,$admin);
layoutExpect(splitTemplateReadState()['active']===2 && splitTemplateReadState()['revisions'][2]['layouts']===[],'Rollback not new revision.');
$after=splitCreateDraft('Restored','restored','','Text',$editor,'post');
layoutExpect(splitContentLayoutPublic(tplMetadata($after))===null && tplMetadata($post)===layoutJSON(['native_page_layout'=>$meta]),'Rollback changed previously created content.');
layoutExpect($db->query('PRAGMA integrity_check')->fetchColumn()==='ok','Content database damaged.');
layoutExpect($cms->query('PRAGMA integrity_check')->fetchColumn()==='ok','CMS database damaged.');
echo "Role templates integrated: auth, draft, publish, actual render, old contents intact, stale prevention, rollback as new revision.\n";