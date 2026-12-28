<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-media-captions.php';
function captionFormStart(string $id,int $version,string $action):string{return '<form method="post" action="admin-captions.php?inhalt='.h($id).'"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="'.h($action).'"><input type="hidden" name="version" value="'.$version.'">';}
function captionEditableFields(array $track):string{return '<label>Bezeichnung der Spur <input name="label" maxlength="120" required value="'.h($track['label']??'').'"></label><label>Öffentlicher Quellen-/Rechtenachweis <input name="source" maxlength="500" required value="'.h($track['source']??'').'"></label><label>WebVTT-Klartext <textarea name="vtt" rows="12" maxlength="131072" required>'.h($track['vtt']??"WEBVTT\n\n00:00:00.000 --> 00:00:05.000\n").'</textarea></label><label><input type="checkbox" name="rights" value="1" required> Ich habe die Textspur geprüft und darf sie öffentlich verwenden; die Quellenangabe ist korrekt.</label><button type="submit">Textspur als Inhaltsentwurf speichern</button></form>';}
try{
    splitSecurityHeaders(true);$site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Admins dürfen Medien-Textspuren freigabefähig erfassen.');}
    $id=$_GET['inhalt']??null;if(!is_string($id)||preg_match('/\A[a-f0-9]{32}\z/D',$id)!==1){http_response_code(404);exit;}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $error='';
    if($method==='POST'){
        checkCsrf();try{
            $version=filter_var($_POST['version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$action=$_POST['action']??null;
            if($version===false||!is_string($action))throw new InvalidArgumentException('Ungültige Inhaltsfassung.');
            if($action==='save'){
                $pair=$_POST['media']??null;if(!is_string($pair)||preg_match('/\A([a-f0-9]{32}):([a-f0-9]{64})\z/D',$pair,$match)!==1||($_POST['rights']??null)!=='1')throw new InvalidArgumentException('Medium und Rechtebestätigung erforderlich.');
                $input=['media_id'=>$match[1],'file_id'=>$match[2],'kind'=>$_POST['kind']??null,'language'=>$_POST['language']??null,'label'=>$_POST['label']??null,'source'=>$_POST['source']??null,'vtt'=>$_POST['vtt']??null,'rights_confirmed'=>true];
                splitSaveCaptionDraft($id,(int)$version,$input,null,$user['user_id']);
            }elseif($action==='remove'){
                $track=$_POST['track']??null;if(!is_string($track)||preg_match('/\A[a-f0-9]{64}\z/D',$track)!==1)throw new InvalidArgumentException('Ungültige Textspur.');
                splitSaveCaptionDraft($id,(int)$version,null,$track,$user['user_id']);
            }else throw new InvalidArgumentException('Ungültige Aktion.');
            header('Location: admin-captions.php?inhalt='.rawurlencode($id).'&saved=1',true,303);exit;
        }catch(InvalidArgumentException $exception){$error=$exception->getMessage();http_response_code(400);}
    }
    $db=splitContentDatabase();$q=$db->prepare('SELECT v.version_id,v.version_no,v.title,v.metadata_json,v.lifecycle FROM content_versions v JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL WHERE v.site_id=? AND v.content_id=? ORDER BY v.version_no DESC LIMIT 1');$q->execute([$site['site_id'],$id]);$latest=$q->fetch();
    if(!is_array($latest)||!in_array($latest['lifecycle'],['draft','published'],true)){http_response_code(404);exit;}
    $version=(int)$latest['version_no'];$tracks=splitCaptionMetadata($latest['metadata_json']);$attachments=splitPublishedMediaUsages($db,$site['site_id'],$latest['version_id'],true);
    $valid=[];foreach($attachments as $a){if(in_array($a['mime_type'],['audio/mpeg','video/mp4'],true))$valid[$a['media_id'].':'.$a['file_id']]=$a;}
    splitHtmlStart($site,'Medien-Textspuren',true);
    echo '<h1>Medien-Textspuren</h1><p>'.h($latest['title']).' · Fassung '.$version.' ('.h($latest['lifecycle']).')</p><p><a href="admin.php?bearbeiten='.h($id).'#editor">Zurück zum Editor / Fassung veröffentlichen</a></p>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';elseif(($_GET['saved']??null)==='1')echo '<p role="status">Als neue Inhaltsfassung gespeichert. Erst nach Freigabe öffentlich.</p>';
    if($error!=='' && ($_POST['action']??null)==='save' && is_string($_POST['vtt']??null) && strlen($_POST['vtt'])<=SPLIT_VTT_MAX_BYTES && mb_check_encoding($_POST['vtt'],'UTF-8')) {
        echo '<section><h2>Nicht gespeicherter Text</h2><p>Dieser Text wurde nicht als Fassung gespeichert. Sie können ihn kopieren und korrigieren.</p><label>Ihre letzte WebVTT-Eingabe<textarea rows="10" readonly>'.h($_POST['vtt']).'</textarea></label></section>';
    }
    echo '<p>WebVTT-Textspuren werden mit einer freigegebenen Audio-/Videodatei dieser konkreten Inhaltsfassung verknüpft. Nur geprüfte eigene Untertitel, Transkripte oder visuelle Beschreibungen mit Quellen- und Rechtenachweis eingeben. Kein automatischer Text. Die Textspur wird mit dem Inhalt als Entwurf gespeichert und erst durch die normale Veröffentlichung freigegeben. Bei Entzug der Medienfreigabe bzw. beim Entfernen des Mediums ist sie sofort nicht mehr öffentlich.</p><p>Unterstützt: WEBVTT, Leerzeile, Startzeit --> Endzeit, Klartext, Leerzeile zwischen Einträgen; UTF-8, max. 128 KiB pro Spur. Keine STYLE-/REGION-Blöcke, Formatierungs-Tags oder Positionsangaben. Visuelle Beschreibungen erhalten einen zeitlichen Textkanal, keine automatisch erzeugte Audiodeskription.</p>';
    if($valid!==[]){echo '<section><h2>Neue Textspur</h2><p>Eine bestehende Spur mit derselben Datei, Art und Sprache wird als neue Inhaltsfassung ersetzt.</p>'.captionFormStart($id,$version,'save').'<label>Freigegebenes verbundenes Medium<select name="media" required>';
        foreach($valid as $pair=>$a)echo '<option value="'.h($pair).'">'.h($a['title']?:$a['media_id']).'</option>';
        echo '</select></label><label>Art <select name="kind"><option value="captions">Untertitel inkl. Sprecher/Geräusche</option><option value="subtitles">Untertitel (Übersetzung)</option><option value="descriptions">Zeitliche visuelle Beschreibung</option></select></label><label>Sprache (z. B. de oder en) <input name="language" maxlength="5" pattern="[a-z]{2}(-[A-Z]{2})?" required value="'.h($site['language']).'"></label>'.captionEditableFields([]).'</section>';
    }else echo '<p>Keine freigegebene Audio-/Videodatei mit dieser Fassung verknüpft. Bitte zuerst die Rechte in der Medienbibliothek prüfen und das Medium im Editor zuordnen.</p>';
    echo '<section><h2>Vorhandene Textspuren</h2>';if($tracks===[])echo '<p>Keine Textspuren gespeichert.</p>';
    foreach($tracks as $trackId=>$track){$pair=$track['media_id'].':'.$track['file_id'];echo '<details><summary>'.h($track['label'].' ('.$track['language'].', '.$track['kind'].')').(!isset($valid[$pair])?' – Medium nicht freigegeben/verknüpft':'').'</summary>';
        if(isset($valid[$pair]))echo captionFormStart($id,$version,'save').'<input type="hidden" name="media" value="'.h($pair).'"><input type="hidden" name="kind" value="'.h($track['kind']).'"><input type="hidden" name="language" value="'.h($track['language']).'">'.captionEditableFields($track);
        echo captionFormStart($id,$version,'remove').'<input type="hidden" name="track" value="'.h($trackId).'"><button type="submit">Textspur als Entwurf entfernen</button></form></details>';
    }
    echo '</section>';splitHtmlEnd('',true);
}catch(Throwable $error){splitHttpError($error);}
