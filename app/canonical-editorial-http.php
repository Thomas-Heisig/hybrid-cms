<?php
declare(strict_types=1);

use HybridCms\CanonicalEditorialStore\EditorialFacade;
use HybridCms\CanonicalEditorialStore\Store;
use HybridCms\CanonicalEditorialStore\EditConflictException;

require_once __DIR__.'/canonical-editorial-facade.php';
require_once __DIR__.'/canonical-editorial-taxonomy.php';
require_once __DIR__.'/canonical-public-render-storage.php';

const CANONICAL_TEST_FLAG = 'CMS_CANONICAL_ISOLATED_TEST';

/** Only the dedicated loopback test router can enter this branch. No HTTP parameter enables it. */
function canonicalTestGuard(): bool
{
    if (getenv(CANONICAL_TEST_FLAG) === false) return false;
    if (getenv(CANONICAL_TEST_FLAG) !== '1' || PHP_SAPI !== 'cli-server'
        || !defined('CANONICAL_TEST_ROUTER')
        || !in_array($_SERVER['SERVER_NAME'] ?? '', ['127.0.0.1','::1'],true)
        || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'],true)) {
        http_response_code(503);exit('Die isolierte Prüfinstallation ist nicht freigegeben.');
    }
    return true;
}

/** Legacy storage is exclusively a fresh, empty authentication fixture; never a second editable store. */
/** @return array{api:EditorialFacade,installation:string,store:Store} */
function canonicalTestContext(StarterStorage $native): array
{
    if (!canonicalTestGuard()) throw new LogicException('Canonical HTTP test is not enabled.');
    if ($native->editorContents()!==[] || $native->structuredItems(false)!==[] || $native->listRedirects()!==[]) {
        throw new LogicException('The isolated authentication store is not empty.');
    }
    $config=starterReadJson(starterPrivateFile('storage.json'),4096);
    $directory=starterPrivate().DIRECTORY_SEPARATOR.'canonical-isolated';
    if (!is_dir($directory)||is_link($directory)||realpath($directory)!==$directory) throw new LogicException('Canonical test directory invalid.');
    $file=$directory.DIRECTORY_SEPARATOR.'test.json';
    if (!starterRegularLocalFile($file)) throw new LogicException('Canonical test marker absent.');
    $marker=starterReadJson($file,4096);$driver=$marker['driver']??null;
    $installation=$config['installation']??null;
    if (!is_string($installation)||preg_match('/\A[a-f0-9]{32}\z/D',$installation)!==1||($marker['kind']??null)!=='canonical-editorial-http-fixture-v1'
        ||($marker['installation']??null)!==$installation
        ||!in_array($driver,['json','sqlite'],true)||($config['driver']??null)!==$driver) {
        throw new LogicException('Canonical test marker does not match the empty authentication fixture.');
    }
    $store=Store::open($driver,$directory.DIRECTORY_SEPARATOR.'editorial.'.$driver);
    return ['api'=>new EditorialFacade($store),'installation'=>$installation,'store'=>$store];
}

function canonicalHttpShell(string $title,bool $admin):void
{
    $asset=$admin?'assets/admin.css':'assets/public.css';
    echo '<!doctype html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>'.h($title).'</title><link rel="stylesheet" href="'.h($asset).'"></head><body'.($admin?' class="admin-body"':'').'>'
        .'<a href="#main">Zum Inhalt springen</a><header><nav aria-label="Prüfbereich"><a href="index.php">Öffentliche Vorschau</a>';
    if ($admin) echo ' · <a href="admin.php?bereich=inhalte">Alle Inhalte</a>';
    echo '</nav></header><main id="main"'.($admin?' class="admin-main"':'').'><p>Isolierte Prüfinstallation · keine produktive Umschaltung</p><h1>'.h($title).'</h1>';
}

function canonicalHttpEnd():never
{
    echo '</main></body></html>';exit;
}

function canonicalHttpId(mixed $value,bool $allowZero=false):int
{
    if (!is_string($value)||!ctype_digit($value)||strlen($value)>18) throw new InvalidArgumentException('Ungültige Kennung.');
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$allowZero?0:1]]);
    if ($id===false) throw new InvalidArgumentException('Ungültige Kennung.');
    return $id;
}

function canonicalHttpInput(string $key,int $limit):string
{
    $v=$_POST[$key]??null;
    if (!is_string($v)||strlen($v)>$limit||!mb_check_encoding($v,'UTF-8')) throw new InvalidArgumentException('Ungültiges Eingabefeld.');
    return $v;
}

/** Browser rows are global IDs selected from the common index, never unscoped legacy integers. */
function canonicalHttpRelations():array
{
    $targets=$_POST['relation_target']??[];$types=$_POST['relation_type']??[];$details=$_POST['relation_detail']??[];
    if (!is_array($targets)||!is_array($types)||!is_array($details)||count($targets)>128
        ||array_keys($targets)!==array_keys($types)||array_keys($targets)!==array_keys($details)) {
        throw new InvalidArgumentException('Ungültige Beziehungsfelder.');
    }
    $out=[];
    foreach ($targets as $i=>$target) {
        $type=$types[$i];$detail=$details[$i];
        if (!is_string($target)||!is_string($type)||!is_string($detail)) throw new InvalidArgumentException('Ungültige Beziehung.');
        if ($target==='') continue;
        $edge=['target_id'=>canonicalHttpId($target),'relation'=>$type];
        if ($detail!=='') $edge['detail']=$detail;
        $out[]=$edge;
    }
    return $out;
}

function canonicalHttpSave(EditorialFacade $api,int $id,int $expected):int
{
    $format=canonicalHttpInput('format',32);
    if (!in_array($format,['plain','structured'],true)) throw new InvalidArgumentException('Nicht unterstütztes Textformat.');
    $fields=['role'=>canonicalHttpInput('role',41),'title'=>canonicalHttpInput('title',180),
        'slug'=>canonicalHttpInput('slug',100),'summary'=>canonicalHttpInput('summary',10000),
        'body'=>canonicalHttpInput('body',1048576),'format'=>$format];
    // Only the authenticated, CSRF-checked owner reaches this function.
    // Older forms omit the marker; their unsubmitted workflow is preserved.
    $workflow=null;
    if (array_key_exists('workflow_submitted',$_POST)) {
        if ($_POST['workflow_submitted']!=='1') throw new InvalidArgumentException('Ungültige Workflowangaben.');
        $workflow=[
            'editorial_publish_at'=>canonicalHttpInput('workflow_publish_at',32),
            'editorial_expires_at'=>canonicalHttpInput('workflow_expires_at',32),
        ];
    }
    // Layout, media, rights and definitions remain unchanged.
    return $api->save($id===0?null:$id,$expected,$fields,canonicalHttpRelations(),'owner',$workflow);
}

function canonicalHttpLogin(StarterStorage $native,string $installation):void
{
    [$result,$version]=$native->attemptLogin(is_string($_POST['password']??null)?$_POST['password']:'');
    if ($result==='accepted') {
        if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
        $_SESSION=['admin'=>true,'last_activity'=>time(),'password_version'=>$version,'installation'=>$installation];
        redirect('admin.php?bereich=inhalte');
    }
    http_response_code($result==='limited'?429:403);
}

function canonicalHttpAdmin(StarterStorage $native,bool $authenticated):never
{
    $context=canonicalTestContext($native);$api=$context['api'];$installation=$context['installation'];
    // Bind to the verified server-side installation, even where legacy starterAuthenticated()
    // does not yet enforce an installation ID. Never trust a request field for this identity.
    $sessionInstallation=$_SESSION['installation']??null;
    if (($authenticated||$sessionInstallation!==null)&&(!is_string($sessionInstallation)||!hash_equals($installation,$sessionInstallation))) {
        $_SESSION=[];
        if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
        $authenticated=false;
    }
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);exit;}
    $post=$method==='POST';
    $error='';
    if (!$authenticated) {
        if ($post) {
            checkCsrf();
            if (($_POST['action']??null)!=='login') {http_response_code(403);exit('Anmeldung erforderlich.');}
            canonicalHttpLogin($native,$installation);$error='Anmeldung fehlgeschlagen.';
        }
        canonicalHttpShell('Redaktion anmelden',true);
        if ($error!=='') echo '<p role="alert">'.h($error).'</p>';
        echo '<form class="admin-form" method="post" action="admin.php">';
        starter_action('login');
        echo '<label class="admin-field">Administrator-Passwort <input type="password" name="password" autocomplete="current-password" required></label><button class="admin-button">Anmelden</button></form>';
        canonicalHttpEnd();
    }
    if ($post) {
        checkCsrf();
        $action=$_POST['action']??null;
        if ($action==='logout') {endSession();redirect('admin.php');}
        try {
            if (!in_array($action,['canonical-save','canonical-publish','canonical-withdraw'],true)) {
                throw new InvalidArgumentException('Dieser alte Schreibweg ist im kanonischen Testbetrieb bewusst gesperrt.');
            }
            $id=canonicalHttpId($_POST['id']??null,true);$expected=canonicalHttpId($_POST['expected']??null,true);
            if ($action==='canonical-save') $id=canonicalHttpSave($api,$id,$expected);
            else {
                if ($id===0||$expected===0) throw new InvalidArgumentException('Datensatz und Fassung müssen gespeichert sein.');
                if ($action==='canonical-publish') $api->publish($id,$expected,'owner');
                else $api->withdraw($id,$expected,'owner');
            }
            redirect('admin.php?bereich=inhalte&eintrag='.$id);
        } catch (EditConflictException) {
            http_response_code(409);$error='Eine neuere Fassung existiert. Bitte erneut öffnen und vergleichen.';
        } catch (InvalidArgumentException $problem) {
            http_response_code(422);$error=$problem->getMessage();
        }
    }
    try {
        canonicalHttpRenderEditor($api,$error);
    } catch (InvalidArgumentException) {
        http_response_code(404);exit('Inhalt nicht gefunden.');
    }
}

function canonicalHttpRenderEditor(EditorialFacade $api,string $error):never
{
    $session=null;$id=null;$notFound=false;
    // Old menu URLs lead to the same list. Only explicitly namespaced old editor links identify an old record.
    if (isset($_GET['eintrag'])) {
        $id=canonicalHttpId($_GET['eintrag']);$session=$api->editor($id);$notFound=$session===null;
    } elseif (isset($_GET['bearbeiten'])&&($_GET['bereich']??null)==='inhalte') {
        $session=$api->legacyEditor('classic',canonicalHttpId($_GET['bearbeiten']));$notFound=$session===null;
    }
    if ($notFound) {http_response_code(404);exit('Inhalt nicht gefunden.');}
    canonicalHttpShell('Alle Inhalte',true);
    echo '<form class="admin-form" method="post" action="admin.php">';starter_action('logout');echo '<button class="admin-button">Abmelden</button></form>';
    if ($error!=='') echo '<p role="alert">'.h($error).'</p><p><a href="admin.php?bereich=inhalte">Aktuelle Liste öffnen</a></p>';
    echo '<p><a href="admin.php?bereich=inhalte&amp;ansicht=arbeitsliste">Redaktionelle Arbeitsliste</a></p>';
    if (($_GET['ansicht']??null)==='arbeitsliste') {
        canonicalHttpQualityQueue($api);
        canonicalHttpEnd();
    }
    $all=$api->editorList();
    $roles=['post','page','topic','category','place','chronology','source','collection','navigation','project','service','reference','chapter'];
    $labels=['post'=>'Beitrag','page'=>'Seite','topic'=>'Thema','category'=>'Kategorie','place'=>'Ort','chronology'=>'Chronik','source'=>'Quelle',
        'collection'=>'Sammlung / Übersicht','navigation'=>'Navigation','project'=>'Projekt','service'=>'Leistung','reference'=>'Referenz','chapter'=>'Kapitel'];
    foreach($all as $row) if (!in_array($row['role'],$roles,true)) $roles[]=$row['role'];
    $query=is_string($_GET['q']??null)?$_GET['q']:'';
    $facet=is_string($_GET['rolle']??null)&&$_GET['rolle']!==''?$_GET['rolle']:null;
    echo '<section class="admin-card admin-card-body"><h2>Inhaltsübersicht</h2><form class="admin-form" method="get" action="admin.php"><input type="hidden" name="bereich" value="inhalte">'
        .'<label class="admin-field">Suche <input name="q" value="'.h($query).'"></label><label class="admin-field">Rolle <select name="rolle"><option value="">Alle</option>';
    foreach($roles as $role) echo '<option value="'.h($role).'"'.($facet===$role?' selected':'').'>'.h($labels[$role]??$role).'</option>';
    echo '</select></label><button class="admin-button">Filtern</button></form><a href="admin.php?bereich=inhalte&neu=1">Neuen Inhalt erstellen</a><ul>';
    $visible=array_filter($all,static fn(array $row):bool=>($facet===null||in_array($facet,$row['facets'],true))&&($query===''||mb_stripos($row['title'].' '.$row['slug'],$query)!==false));
    foreach($visible as $row) {
        echo '<li><a href="admin.php?bereich=inhalte&amp;eintrag='.$row['id'].'">'.h($row['title']).'</a> · '.h($labels[$row['role']]??$row['role'])
             .' · ID '.$row['id'].' · '.($row['published_version_id']===null?'Entwurf':'Publikationszeiger vorhanden').'</li>';
    }
    echo '</ul></section>';
    if ($session!==null||isset($_GET['neu'])) canonicalHttpEditorForm($session,$all,$roles,$labels);
    canonicalHttpEnd();
}

/** Owner-only derived task projection, from the same working revisions as the editor. */
function canonicalHttpQualityQueue(EditorialFacade $api):void
{
    $labels=['missing_summary'=>'Kurzbeschreibung ergänzen','missing_body'=>'Beitragstext ergänzen',
        'missing_chapter_parent'=>'Übergeordnetes Werk zuordnen oder Inhaltstyp prüfen'];
    $queue=$api->qualityQueue();
    echo '<section class="admin-card admin-card-body"><h2>Redaktionelle Arbeitsliste</h2>'
        .'<p>Fehlende redaktionelle Angaben sind Prüfaufgaben, keine Veröffentlichungssperren. Technische und rechtliche Schutzprüfungen bleiben getrennt.</p>'
        .'<p>'.count($queue).' Inhalte mit offenen Angaben.</p><ul>';
    foreach ($queue as $row) {
        echo '<li><a href="admin.php?bereich=inhalte&amp;eintrag='.$row['id'].'">'.h($row['title']).'</a> · '.h($row['role']).'<ul>';
        foreach ($row['tasks'] as $code) echo '<li data-quality-code="'.h($code).'">'.h($labels[$code]??$code).'</li>';
        echo '</ul></li>';
    }
    echo '</ul></section>';
}

function canonicalHttpEditorForm(?array $session,array $all,array $roles,array $labels):void
{
    $record=$session['record']??[];$fields=$session['working']['payload']['fields']??[];
    $id=$record['id']??0;$expected=$record['edit_version']??0;
    echo '<section class="admin-card admin-card-body"><h2>'.($id===0?'Neuer Inhalt':'Inhalt bearbeiten').'</h2><form class="admin-form" method="post" action="admin.php?bereich=inhalte'.($id?'&amp;eintrag='.$id:'&amp;neu=1').'">';
    starter_action('canonical-save');
    echo '<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="expected" value="'.$expected.'">'
        .'<label class="admin-field">Inhaltsrolle <select name="role">';
    foreach($roles as $role) echo '<option value="'.h($role).'"'.(($fields['role']??'post')===$role?' selected':'').'>'.h($labels[$role]??$role).'</option>';
    echo '</select></label>';
    foreach(['title'=>'Titel','slug'=>'Adresse'] as $name=>$label) echo '<label class="admin-field">'.h($label).' <input required name="'.h($name).'" value="'.h((string)($name==='slug'?($record['pending_slug']??$record['canonical_slug']??''):($fields[$name]??''))).'"></label>';
    echo '<label class="admin-field">Zusammenfassung <textarea name="summary" rows="3">'.h((string)($fields['summary']??'')).'</textarea></label>'
        .'<label class="admin-field">Textformat <select name="format"><option value="plain">Text</option><option value="structured"'.(($fields['format']??'')==='structured'?' selected':'').'>Strukturiert (Quelltext)</option></select></label>'
        .'<label class="admin-field">Inhalt <textarea name="body" rows="12">'.h((string)($fields['body']??'')).'</textarea></label>';
    canonicalHttpWorkflowForm($session);
    canonicalHttpRelationForm($session['relations']??[],$all);
    echo '<button class="admin-button admin-button--primary">Entwurf speichern</button></form>';
    if ($id!==0) {
        foreach(['canonical-publish'=>'Gespeicherte Arbeitsfassung veröffentlichen','canonical-withdraw'=>'Veröffentlichung zurückziehen'] as $action=>$label) {
            echo '<form class="admin-form" method="post" action="admin.php?bereich=inhalte&amp;eintrag='.$id.'">';starter_action($action);
            echo '<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="expected" value="'.$expected.'"><button class="admin-button">'.h($label).'</button></form>';
        }
        echo '<h3>Veröffentlichte Fassung</h3>';
        $published=$session['published']['payload']['fields']??null;
        if ($published!==null) echo '<p>'.h((string)($published['title']??'')).'</p><pre>'.h((string)($published['body']??'')).'</pre>';
        else echo '<p>Keine öffentliche Fassung.</p>';
        echo '<h3>Fassungen</h3><ul>';
        foreach($session['history'] as $v) echo '<li>#'.$v['number'].' · '.h((string)($v['metadata']['event']??'übernommene Fassung')).'</li>';
        echo '</ul>';
    }
    echo '</section>';
}

/** Owner-only schedule inputs. Unknown custom definitions are never editable here. */
function canonicalHttpWorkflowForm(?array $session):void
{
    $payload=$session['working']['payload']??['fields'=>[],'extensions'=>[]];
    $meta=$payload['extensions'];
    try {
        \HybridCms\CanonicalEditorialStore\validatedWorkflow($payload);
    } catch (\HybridCms\EditorialWorkflowSchema\WorkflowSchemaException) {
        echo '<p role="status">Vorhandene Workflowdaten benötigen Prüfung. Der öffentliche Inhalt bleibt ggf. gesperrt. Unbekannte Typdefinitionen werden hier nicht verändert.</p>';
    }
    echo '<fieldset><legend>Veröffentlichungszeitraum</legend><p class="admin-field-help">Optionale Zeitgrenzen mit Datum, Uhrzeit und ausdrücklicher Zeitzone, z. B. 2030-01-01T10:00:00+01:00. Erst die ausdrückliche Veröffentlichung der gespeicherten Fassung aktiviert den Zeitraum. Leeres Feld entfernt die Grenze. Ohne Auswahl bleiben vorhandene Werte unverändert.</p><label><input type="checkbox" name="workflow_submitted" value="1"> Zeitgrenzen ausdrücklich ändern</label>';
    foreach (['publish_at'=>'Veröffentlichbar ab','expires_at'=>'Ablauf (exklusiv)'] as $name=>$label) {
        $raw=$meta['editorial_'.$name]??'';
        echo '<label class="admin-field">'.h($label).' <input name="workflow_'.h($name).'" maxlength="32" value="'.h(is_string($raw)?$raw:'').'"></label>';
    }
    echo '</fieldset>';
}

function canonicalHttpRelationForm(array $edges,array $all):void
{
    echo '<fieldset><legend>Zuordnungen und Beziehungen</legend><p class="admin-field-help">Ziel nach Titel, Rolle oder ID suchen. Die ID steht auch in der Inhaltsübersicht. Leeres Ziel entfernt die Zuordnung; weitere Zeilen hinzufügen, indem der Entwurf gespeichert und wieder geöffnet wird.</p><datalist id="canonical-relation-targets">';
    foreach($all as $target) {
        echo '<option value="'.$target['id'].'" label="'.h($target['title'].' · '.$target['role']).'"></option>';
    }
    echo '</datalist>';
    $edges[]=[];
    foreach($edges as $index=>$edge) {
        $row=$index+1;$types=['belongsTo','partOf','parent','childOf','linksTo','references','relatedTo'];
        if(isset($edge['relation'])&&!in_array($edge['relation'],$types,true)) $types[]=$edge['relation'];
        echo '<div class="admin-form-grid"><label class="admin-field">Ziel '.$row.' <input name="relation_target[]" list="canonical-relation-targets" value="'.h((string)($edge['target_id']??'')).'" inputmode="numeric"></label><label class="admin-field">Beziehungsart '.$row.' <select name="relation_type[]">';
        foreach($types as $type) echo '<option value="'.h($type).'"'.(($edge['relation']??'belongsTo')===$type?' selected':'').'>'.h($type).'</option>';
        echo '</select></label><label class="admin-field">Zusatz '.$row.' <input name="relation_detail[]" value="'.h((string)($edge['detail']??'')).'"></label></div>';
    }
    echo '</fieldset>';
}

/** Optional trusted site policy is a PHP adapter at one fixed private path.
 * It cannot be uploaded or selected through an HTTP request.
 */
function canonicalHttpTaxonomyPolicy(): \HybridCms\CanonicalEditorialStore\TaxonomyPolicy
{
    $file=__DIR__.'/site-canonical-taxonomy.php';
    if(file_exists($file)||is_link($file)){
        if(!starterRegularLocalFile($file))throw new LogicException('Canonical taxonomy adapter is not a regular local file.');
        require_once $file;
        if(!function_exists('hybridCmsCanonicalTaxonomyPolicy'))throw new LogicException('Canonical taxonomy adapter missing policy.');
        $policy=hybridCmsCanonicalTaxonomyPolicy();
        if(!$policy instanceof \HybridCms\CanonicalEditorialStore\TaxonomyPolicy)throw new LogicException('Canonical taxonomy adapter has invalid policy.');
        return $policy;
    }
    return new \HybridCms\CanonicalEditorialStore\DefaultTaxonomyPolicy();
}

function canonicalHttpRenderTaxonomy(array $view):never
{
    if($view['kind']==='not_found'){
        http_response_code(404);canonicalHttpShell('Inhalt nicht gefunden',false);canonicalHttpEnd();
    }
    canonicalHttpShell($view['title'],false);
    if($view['kind']==='detail'){
        $f=$view['item']['fields'];
        echo '<p>'.h((string)($f['summary']??'')).'</p><article><pre>'.h((string)($f['body']??'')).'</pre></article>'
            .'<h2>Zugeordnete Inhalte</h2>';
    }
    canonicalHttpPublicLinks($view['items']);
    foreach($view['virtual_links']??[] as $route=>$title)echo '<p><a href="'.h($route).'">'.h($title).'</a></p>';
    canonicalHttpEnd();
}

function canonicalHttpPublic(StarterStorage $native,string $entry):never
{
    if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)) {http_response_code(405);exit;}
    $context=canonicalTestContext($native);$api=$context['api'];$query=$_SERVER['QUERY_STRING']??'';
    $route='/'.$entry.($query!==''?'?'.$query:'');
    $taxonomy=new \HybridCms\CanonicalEditorialStore\TaxonomyFacade($context['store'],canonicalHttpTaxonomyPolicy());
    // One immutable state and clock for detail, overview and relation projection.
    $state=$context['store']->backup();$asOf=time();
    $view=$taxonomy->resolve($route,$state,$asOf);
    if($view!==null)canonicalHttpRenderTaxonomy($view);
    if ($query==='') {
        $items=$api->publicList(null,null,null,$state,$asOf);
        canonicalHttpShell('Veröffentlichte Inhalte',false);
        canonicalHttpPublicLinks($items);canonicalHttpEnd();
    }
    $item=$api->publicRoute($route,$state,$asOf);
    if ($item===null) {
        http_response_code(404);canonicalHttpShell('Inhalt nicht gefunden',false);canonicalHttpEnd();
    }
    $f=$item['fields'];canonicalHttpShell((string)$f['title'],false);
    echo '<p>'.h((string)($f['summary']??'')).'</p><article><pre>'.h((string)($f['body']??'')).'</pre></article>'
        .'<h2>Zugeordnete Inhalte</h2>';
    canonicalHttpPublicLinks($api->publicList(null,$item['id'],null,$state,$asOf));
    canonicalHttpEnd();
}

function canonicalHttpPublicLinks(array $items):void
{
    echo '<ul>';
    foreach($items as $item) echo '<li><a href="index.php?inhalt='.rawurlencode($item['fields']['slug']).'">'.h((string)$item['fields']['title']).'</a></li>';
    echo '</ul>';
}
