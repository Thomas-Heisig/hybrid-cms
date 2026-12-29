<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-git-editorial.php';require_once dirname(__DIR__).'/core/app/split-admin-layout.php';
try{
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');$site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Admins dürfen die optionale Git-Redaktion nutzen.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $state=splitGitEditorialState();$error='';$preview=null;$encoded='';$generation=null;$result=null;
    if($method==='POST'){
        checkCsrf();try{
            $action=$_POST['action']??null;
            if($action==='toggle'){
                $enabled=$_POST['enabled']??null;$revision=$_POST['revision']??null;if(!in_array($enabled,['0','1'],true)||!is_string($revision))throw new InvalidArgumentException('Einstellung ungültig.');
                splitGitEditorialSet($enabled==='1',$revision,$user['user_id']);unset($_SESSION['split_git_editorial']);redirect('admin-git-editorial.php?saved=1');
            }
            splitGitEditorialRequireEnabled();
            if($action==='export'){
                $id=$_POST['id']??null;if(!is_string($id)||($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte Veröffentlichung und Export ausdrücklich bestätigen.');
                $package=splitGitEditorialExport($id);$bytes=json_encode($package,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
                header('Content-Type: application/json; charset=UTF-8');header('Content-Disposition: attachment; filename="hybrid-editorial-'.$id.'.json"');echo $bytes;exit;
            }elseif($action==='preview'){
                $bytes=$_POST['package_text']??'';
                if(!is_string($bytes))throw new InvalidArgumentException('Datei ungültig.');
                $upload=$_FILES['package']??null;
                if(is_array($upload)&&($upload['error']??null)===UPLOAD_ERR_OK){
                    if(!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name'])||!is_int($upload['size']??null)||$upload['size']<1||$upload['size']>SPLIT_GIT_EDITORIAL_MAX_BYTES)throw new InvalidArgumentException('Nur JSON bis 1 MiB.');
                    $bytes=file_get_contents($upload['tmp_name'],false,null,0,SPLIT_GIT_EDITORIAL_MAX_BYTES+1);
                }
                if(!is_string($bytes))throw new InvalidArgumentException('Datei nicht lesbar.');
                $preview=splitGitEditorialPreview($bytes);$encoded=base64_encode($bytes);$generation=bin2hex(random_bytes(16));
                $_SESSION['split_git_editorial']=['generation'=>$generation,'digest'=>$preview['digest'],'version_no'=>$preview['version_no'],'version_id'=>$preview['version_id'],'expires'=>time()+900];
            }elseif($action==='apply'){
                $stage=$_SESSION['split_git_editorial']??null;$generation=$_POST['generation']??null;$encoded=$_POST['package']??null;$selected=$_POST['fields']??[];
                if(!is_array($stage)||!is_string($generation)||!hash_equals($stage['generation'],$generation)||$stage['expires']<time()||!is_string($encoded)||strlen($encoded)>4*(int)ceil(SPLIT_GIT_EDITORIAL_MAX_BYTES/3)||!is_array($selected)||!array_is_list($selected)||($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Vergleich abgelaufen oder Auswahl/Bestätigung fehlt. Bitte erneut prüfen.');
                $bytes=base64_decode($encoded,true);if(!is_string($bytes)||!hash_equals($stage['digest'],hash('sha256',$bytes)))throw new InvalidArgumentException('Datei entspricht nicht der geprüften Version.');
                foreach($selected as $field)if(!is_string($field))throw new InvalidArgumentException('Feldwahl ungültig.');
                $p=splitGitEditorialDecode($bytes);$result=['version'=>splitGitEditorialApply($bytes,$stage['version_no'],$stage['version_id'],$selected,($_POST['conflicts']??null)==='1',$user['user_id']),'id'=>$p['content_id']];unset($_SESSION['split_git_editorial']);
            }else throw new InvalidArgumentException('Aktion unbekannt.');
        }catch(InvalidArgumentException $exception){http_response_code(400);$error=$exception->getMessage();}
    }
    splitAdminHtmlStart($site,'Git-Redaktion',$user);
    echo '<h1>Git-Redaktion (optional)</h1><p>Die normale Redaktion bleibt führend. Sie können einen bereits öffentlich gelisteten Text als JSON herunterladen, in einem geschützten Git-Branch bearbeiten und einzelne Änderungen nach Vergleich als neuen CMS-Entwurf übernehmen. Kein direkter Git-Zugang, kein automatisches Zusammenführen, keine Veröffentlichung.</p>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    if(($_GET['saved']??null)==='1')echo '<p role="status">Einstellung gespeichert.</p>';
    if(!$state['valid'])echo '<p role="alert">Die Option ist wegen ungültiger Konfiguration ausgeschaltet.</p>';
    echo '<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="toggle"><input type="hidden" name="revision" value="'.h($state['revision']).'"><input type="hidden" name="enabled" value="'.($state['enabled']?'0':'1').'"><p>Aktuell: <strong>'.($state['enabled']?'Aktiv':'Ausgeschaltet').'</strong></p><button>'.($state['enabled']?'Option ausschalten':'Option einschalten').'</button></form>';
    if($state['enabled']){
        $q=$_GET['suche']??'';if(!is_string($q)||strlen($q)>128)$q='';$q=trim($q);
        $public=array_values(array_filter(splitDashboardPublicContent(splitContentDatabase(),$site['site_id']),static fn(array $p):bool=>!$p['unlisted']&&($q===''||mb_stripos($p['title'].' '.$p['slug'],$q)!==false)));
        usort($public,static fn(array $a,array $b):int=>[$a['title'],$a['slug']]<=>[$b['title'],$b['slug']]);$pageNo=max(1,(int)($_GET['page']??1));$pageCount=max(1,(int)ceil(count($public)/30));$pageNo=min($pageNo,$pageCount);
        echo '<section><h2>1. Öffentlichen Text auswählen und herunterladen</h2><p>Nur Titel/Kurztext und soweit portabel der veröffentlichte Text. Medien, private Arbeitsfassungen, Rechteinformationen, Forschungsnotizen, Benutzer und Programmcode werden nicht mitgegeben. Texte mit Funktions-/Medienblöcken bleiben für die Bearbeitung im normalen Editor.</p><form method="get"><label>Nach Titel oder Adresse suchen <input name="suche" value="'.h($q).'" maxlength="128"></label><button>Suchen</button></form><p>'.count($public).' Treffer · Seite '.$pageNo.' von '.$pageCount.'</p><ul>';
        foreach(array_slice($public,($pageNo-1)*30,30) as $p){echo '<li><strong>'.h($p['title']).'</strong> · '.h($p['role_key']).' · <a href="index.php?seite='.rawurlencode($p['slug']).'">Öffentliche Seite</a> · <a href="admin.php?bearbeiten='.rawurlencode($p['content_id']).'">Im Editor öffnen</a><form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="export"><input type="hidden" name="id" value="'.h($p['content_id']).'"><label><input type="checkbox" name="confirm" value="1" required> Freigegebenen Text exportieren</label><button>JSON herunterladen</button></form></li>';}
        echo '</ul><nav aria-label="Seiten">';if($pageNo>1)echo '<a href="?suche='.rawurlencode($q).'&amp;page='.($pageNo-1).'">Zurück</a> ';if($pageNo<$pageCount)echo '<a href="?suche='.rawurlencode($q).'&amp;page='.($pageNo+1).'">Weiter</a>';echo '</nav></section>';
        echo '<section><h2>2. Im geschützten Git-Branch bearbeiten</h2><p>Die heruntergeladene JSON-Datei in einem privaten, eigenen Redaktionsordner speichern. Nur <code>fields.title</code>, <code>fields.summary</code> und, falls enthalten, <code>fields.body</code> verändern. Kennungen und Ausgangshash unverändert lassen. Commit im privaten Branch erstellen; noch keine Website-Veröffentlichung.</p></section><section><h2>3. Geänderte Fassung vergleichen</h2><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="preview"><label>Geänderte JSON-Datei (bis 1 MiB) <input name="package" type="file" accept="application/json,.json"></label><details data-cms-advanced><summary>Alternativ JSON-Text einfügen</summary><label>JSON <textarea name="package_text" rows="6"></textarea></label></details><button>Nur vergleichen</button></form></section>';
        if(is_array($preview)){
            $labels=['title'=>'Titel','summary'=>'Kurztext','body'=>'Text'];$states=['unchanged'=>'Nicht geändert','already'=>'Bereits im CMS vorhanden','change'=>'Änderung ohne Konflikt','conflict'=>'Konflikt: CMS und Git haben dasselbe Feld geändert'];
            echo '<section><h2>4. Felder einzeln auswählen</h2><p>Aktuell: Fassung '.h((string)$preview['version_no']).' ('.h($preview['lifecycle']).'). Es wird nur ein neuer Entwurf erzeugt, keine bestehende Veröffentlichung überschrieben.</p><form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="apply"><input type="hidden" name="generation" value="'.h($generation).'"><input type="hidden" name="package" value="'.h($encoded).'">';$hasChanges=false;$hasConflict=false;
            foreach($preview['fields'] as $key=>$field){$select=in_array($field['status'],['change','conflict'],true);$hasChanges=$hasChanges||$select;$hasConflict=$hasConflict||$field['status']==='conflict';echo '<article><h3>'.h($labels[$key]).' · '.h($states[$field['status']]).'</h3>';if($select)echo '<label><input name="fields[]" value="'.h($key).'" type="checkbox"'.($field['status']==='change'?' checked':'').'> Git-Feld in neuen Entwurf übernehmen</label>';foreach(['base'=>'Ausgang','current'=>'CMS aktuell','proposed'=>'Git-Vorschlag'] as $which=>$label)echo '<details'.($field['status']==='conflict'?' open':'').'><summary>'.h($label).'</summary><pre>'.h($field[$which]).'</pre></details>';echo '</article>';}
            if($hasChanges){if($hasConflict)echo '<label><input name="conflicts" type="checkbox" value="1"> Ausgewählte Konflikte bewusst zugunsten der Git-Fassung lösen</label>';echo '<label><input name="confirm" type="checkbox" value="1" required> Nur ausgewählte Felder als Entwurf speichern</label><button>Neuen Entwurf erstellen</button>'; }else echo '<p>Keine übernehmbaren Änderungen vorhanden.</p>';echo '</form></section>';
        }
        if(is_array($result))echo '<p role="status">Neuer Entwurf, Fassung '.h((string)$result['version']).', gespeichert. <a href="admin.php?bearbeiten='.rawurlencode($result['id']).'">Jetzt im normalen Editor prüfen</a>. Die öffentliche Fassung bleibt unverändert.</p>';
    }
    splitHtmlEnd('',true);
}catch(Throwable $error){error_log('Git editorial: '.get_class($error));http_response_code(503);exit('Git-Redaktionsoption nicht verfügbar.');}
