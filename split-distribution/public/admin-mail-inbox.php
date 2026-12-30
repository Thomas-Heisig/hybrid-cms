<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-mail-inbox.php';
require_once dirname(__DIR__).'/core/app/split-rights-requests.php';
require_once dirname(__DIR__).'/core/app/split-mail-history.php';

function splitMailInboxNumber(mixed $value): int {
    $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
    if($id===false) throw new InvalidArgumentException('Ungültige Nachrichtenkennung.');
    return (int)$id;
}
function splitMailInboxItem(PDO $db,array $config,int $validity,int $uid): ?array {
    $q=$db->prepare("SELECT * FROM mail_messages WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>'discarded'");
    $q->execute([$config['site_id'],splitIncomingMailboxKey($config),$validity,$uid]);$r=$q->fetch();
    return is_array($r)?$r:null;
}
function splitMailInboxLink(string $folder,string $filter,int $page,int $validity=0,int $uid=0):string {
    $query=['folder'=>$folder,'status'=>$filter,'page'=>$page];if($validity&&$uid){$query['validity']=$validity;$query['uid']=$uid;}
    return splitMailAccountUrl('admin-mail-inbox.php?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
}
try {
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
    // Only this authenticated Mail reader permits data images generated locally by the raster encoder.
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; base-uri 'none'; frame-ancestors 'none'; form-action 'self'; object-src 'none'");
    $site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Administration.');}
    if(!splitIncomingSecureRequest($_SERVER)){http_response_code(403);exit('Posteingang nur über HTTPS.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    try{splitMailAccountSelectRequest(splitRuntimeRoot(),$site['site_id'],$method,$_GET,$_POST);}
    catch(InvalidArgumentException){http_response_code(400);exit('E-Mail-Konto ungültig oder nicht verfügbar. Bitte erneut auswählen.');}
    $root=splitRuntimeRoot();$config=null;$error='';$notice='';$ready=false;$full=null;
    try{$config=splitIncomingConfig($root,$site['site_id']);}catch(Throwable){$error='Postfachkonfiguration nicht verfügbar. Einstellungen prüfen; gespeicherte Nachrichten bleiben unverändert.';}
    if($config!==null){try{$ready=splitIncomingPassword($root,$config)!==null;}catch(Throwable){$error='Passwortspeicher nicht verfügbar. Einstellungen prüfen.';}}
    $rights=[];try{foreach((splitRightsRead()['requests']??[]) as $request)$rights[(int)$request['id']]=(string)$request['subject'];}catch(Throwable){}
    $folder=$_GET['folder']??'inbox';if(!is_string($folder)||!in_array($folder,['inbox','archive','trash'],true))$folder='inbox';
    $folderLabels=['inbox'=>'Posteingang','archive'=>'Archiv','trash'=>'Papierkorb'];
    $filter=$_GET['status']??'';if(!is_string($filter)||!in_array($filter,['','new','working','done'],true))$filter='';
    $page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]])?:1;
    $selectedValidity=0;$selectedUid=0;
    if(isset($_GET['validity'],$_GET['uid'])){try{$selectedValidity=splitMailInboxNumber($_GET['validity']);$selectedUid=splitMailInboxNumber($_GET['uid']);}catch(InvalidArgumentException){$error='Nachricht nicht gefunden.';}}
    if($method==='POST'){
        checkCsrf();$action=$_POST['action']??'';
        try{
            if($config===null)throw new RuntimeException('Postfach wurde noch nicht eingerichtet.');
            if($action==='save_password'){
                $password=$_POST['password']??null;if(!is_string($password)||($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte Passwort und ausdrückliche Bestätigung eingeben.');
                splitIncomingStorePassword($root,$config,$password);unset($password,$_POST['password']);redirect(splitMailAccountUrl('admin-mail-settings.php?saved=1'));
            }elseif($action==='test'||$action==='sync'){
                $password=splitIncomingPassword($root,$config);if($password===null)throw new SplitIncomingFailure('password');
                if($action==='sync'){$folder='inbox';$filter='';$page=1;$selectedValidity=0;$selectedUid=0;}
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                if($action==='test'){$client=SplitReadOnlyImap::connect($config,$password);try{$client->examine();$notice='TLS-Anmeldung und schreibgeschütztes Postfach bestätigt.';}finally{$client->close();}}
                else{$result=splitIncomingRunSync($root,$config,$password);
                    $notice=$result['imported']===0&&!$result['interrupted']?'Abruf abgeschlossen: keine neuen Nachrichten. Bereits vorhandene lokale Kopien bleiben in ihren Ordnern.':$result['imported'].' neue lokale Kopien importiert.';
                    if($result['interrupted'])$error='Abruf unterbrochen. '.($result['interruption']??'Bitte erneut abrufen.').' Bereits gespeicherte Nachrichten bleiben erhalten.';
                    $notice.=($result['new_validity']?' Der Mailserver hat einen neuen UID-Bestand gemeldet.':'')
                        .($result['more']&&!$result['interrupted']?' Weitere Nachrichten können beim nächsten Abruf importiert werden.':'');
                }
                unset($password);
            }elseif(in_array($action,['update','read_full','download','preview_image','move_folder'],true)){
                $selectedValidity=splitMailInboxNumber($_POST['validity']??null);$selectedUid=splitMailInboxNumber($_POST['uid']??null);
                $db=splitIncomingDatabase($root,false);
                if($db===null||splitMailInboxItem($db,$config,$selectedValidity,$selectedUid)===null)throw new InvalidArgumentException('Nachricht nicht gefunden.');
                if($action==='move_folder'){
                    $move=$_POST['move']??null;$expected=$_POST['expected_folder']??null;
                    if(!is_string($move)||!is_string($expected)||$expected!==$folder)throw new InvalidArgumentException('Ungültige Mailordner-Aktion.');
                    $destination=splitIncomingMoveFolder($db,$config,$selectedValidity,$selectedUid,$move,$expected);
                    $message=$move==='restore'?'restored-'.$destination:$destination;
                    redirect(splitMailInboxLink($folder,$filter,$page).'&moved='.rawurlencode($message));
                }
                if($action==='update'){
                    $status=$_POST['status']??null;$note=$_POST['note']??'';$rightsRaw=$_POST['rights_id']??'';$rightsId=$rightsRaw===''?null:filter_var($rightsRaw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if(!is_string($status)||!in_array($status,['new','working','done'],true)||!is_string($note)||$rightsId===false||($rightsId!==null&&!isset($rights[$rightsId])))throw new InvalidArgumentException('Ungültige redaktionelle Bearbeitung.');
                    splitIncomingUpdate($db,$config,$selectedValidity,$selectedUid,$status,$note,$rightsId);
                    redirect(splitMailInboxLink($folder,$filter,$page,$selectedValidity,$selectedUid).'&updated=1');
                }
                if(!$ready)throw new InvalidArgumentException('Bitte Postfach zuerst in den Einstellungen verbinden.');
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                if($action==='read_full'){
                    $full=splitIncomingReadFullMessage($root,$config,$selectedValidity,$selectedUid);
                    $notice='Vollständige Nachricht sicher aufbereitet. Kein Inhalt wurde auf dem Mailserver verändert.';
                }else{
                    $part=$_POST['part_id']??null;
                    if(!is_string($part)||strlen($part)>80||!preg_match('/\A[1-9][0-9]*(?:\.[1-9][0-9]*)*\z/D',$part))throw new InvalidArgumentException('Ungültiger Anhang.');
                    $attachment=splitIncomingReadAttachment($root,$config,$selectedValidity,$selectedUid,$part);
                    if(!is_string($attachment['bytes']??null)||strlen($attachment['bytes'])>10485760)throw new InvalidArgumentException('Anhang nicht verfügbar.');
                    if($action==='preview_image'){
                        $data=splitMailRichRaster($attachment['bytes'],(string)($attachment['mime_type']??''));
                        if($data===null)throw new InvalidArgumentException('Dieses Bild kann nicht sicher in der Vorschau angezeigt werden. Der Originalanhang kann separat heruntergeladen werden.');
                        $png=base64_decode(substr($data,strlen('data:image/png;base64,')),true);
                        if($png===false)throw new InvalidArgumentException('Bildvorschau nicht verfügbar.');
                        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
                        header('Content-Type: image/png');header('Content-Disposition: inline; filename="bildvorschau.png"');header('Content-Length: '.strlen($png));echo $png;exit;
                    }
                    $filename=trim((string)($attachment['filename']??'Anhang'));
                    $filename=preg_replace('/[\x00-\x1f\x7f\/\\\\]/u','_',$filename)?:'Anhang';
                    header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="anhang"; filename*=UTF-8\'\''.rawurlencode($filename));
                    header('Content-Length: '.strlen($attachment['bytes']));echo $attachment['bytes'];exit;
                }
            }else throw new InvalidArgumentException('Unbekannte Aktion.');
        }catch(Throwable $exception){unset($password,$_POST['password']);$error=$exception instanceof InvalidArgumentException?$exception->getMessage():splitIncomingFailureText($exception);if(in_array($action,['test','sync'],true))$error.=' Der Mailserver wurde nicht verändert.';}
    }
    if(($_GET['saved']??null)==='1')$notice='Passwort gespeichert. Verbindung separat prüfen.';
    if(($_GET['updated']??null)==='1')$notice='Lokale Bearbeitung gespeichert.';
    $moveNotices=['archive'=>'Nachricht wurde lokal archiviert.','trash'=>'Nachricht wurde in den lokalen Papierkorb verschoben.','restored-inbox'=>'Nachricht wurde im Posteingang wiederhergestellt.','restored-archive'=>'Nachricht wurde im Archiv wiederhergestellt.'];
    if(is_string($_GET['moved']??null)&&isset($moveNotices[$_GET['moved']]))$notice=$moveNotices[$_GET['moved']];
    $list=['items'=>[],'total'=>0,'page'=>1,'pages'=>1];$lastSync=null;$selected=null;$db=null;$folderCounts=['inbox'=>0,'archive'=>0,'trash'=>0];
    if($config!==null){try{$db=splitIncomingDatabase($root,false);if($db!==null){$list=splitIncomingList($db,$config,$filter,$page,$folder);$folderCounts=splitIncomingFolderCounts($db,$config);$q=$db->prepare('SELECT last_sync FROM mail_cursor WHERE site_id=? AND mailbox_key=?');$q->execute([$site['site_id'],splitIncomingMailboxKey($config)]);$lastSync=$q->fetchColumn()?:null;
        $selected=$selectedValidity&&$selectedUid?splitMailInboxItem($db,$config,$selectedValidity,$selectedUid):($list['items'][0]??null);
        if($selected!==null&&$selected['folder']!==$folder){$selected=$list['items'][0]??null;$full=null;$notice='Die gewählte Nachricht liegt in einem anderen lokalen Ordner.';}
        if($selected===null)$full=null;
    }}catch(Throwable){$error=trim($error.' Lokaler Posteingang nicht verfügbar.');}}
    $outboxCount=null;try{$outboxDb=splitMailDatabase(false);if($outboxDb!==null){$q=$outboxDb->prepare('SELECT COUNT(*) FROM mail_attempts WHERE site_id=?');$q->execute([$site['site_id']]);$outboxCount=(int)$q->fetchColumn();}}catch(Throwable){}
    $csrf=h(csrfToken());splitHtmlStart($site,'E-Mail · '.$folderLabels[$folder],true);echo '<link rel="stylesheet" href="'.h(splitPublicAssetHref('admin-mail-chat.css')).'">';splitMailAdminTabs('inbox');
    echo '<header class="cms-content-header"><div><h1>'.h($folderLabels[$folder]).'</h1><p>Nachrichten lesen, beantworten und redaktionell zuordnen.</p></div><a class="cms-action-link" href="'.h(splitMailAccountUrl('admin-mail-compose.php')).'">Neue E-Mail</a></header>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';if($notice!=='')echo '<p role="status">'.h($notice).'</p>';
    if($config===null){echo '<p>Kein Postfach eingerichtet. <a href="'.h(splitMailAccountUrl('admin-mail-settings.php')).'">Postfach konfigurieren</a>.</p>';splitHtmlEnd('',true);exit;}
    echo '<section><div class="cms-mail-toolbar"><strong>'.h($config['username']).'</strong><span>'.($ready?'Passwort geschützt gespeichert':'Noch nicht verbunden').'</span><a href="'.h(splitMailAccountUrl('admin-mail-settings.php')).'">Einstellungen</a><a href="admin-contact.php">Website-Kontakte</a>';
    foreach(['sync'=>'Neue Nachrichten abrufen','test'=>'Verbindung prüfen'] as $action=>$label){
        $target=$action==='sync'?splitMailInboxLink('inbox','',1):splitMailInboxLink($folder,$filter,$page,$selectedValidity,$selectedUid);
        echo '<form method="post" action="'.h($target).'">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="'.$action.'"><button type="submit"'.($ready?'':' disabled').'>'.$label.'</button></form>';
    }
    if(!$ready)echo '<p>Der Abruf ist erst nach dem Verbinden des Postfachs verfügbar. <a href="'.h(splitMailAccountUrl('admin-mail-settings.php')).'">Posteingang verbinden</a>.</p>';
    echo '</div><p><small>Letzter Abrufversuch: '.h($lastSync??'Noch nicht erfolgt').' · Der Zugriff bleibt schreibgeschützt. Öffnen und lokal bearbeiten markiert die Originalmail nicht als gelesen.</small></p></section>';
    echo '<nav class="cms-tabs cms-page-tabs" aria-label="Lokale Mailordner">';
    foreach($folderLabels as $key=>$label)echo '<a href="'.h(splitMailInboxLink($key,'',1)).'"'.($folder===$key?' aria-current="page"':'').'>'.h($label).' ('.(int)$folderCounts[$key].')</a>';
    echo '<a href="'.h(splitMailAccountUrl('admin-mail.php')).'">Ausgang'.($outboxCount===null?'':' ('.$outboxCount.')').'</a>';
    echo '</nav>';
    if($folder==='inbox'&&$folderCounts['inbox']===0&&($folderCounts['archive']+$folderCounts['trash'])>0){
        echo '<p role="status">Der Posteingang ist leer. Es sind weiterhin '.($folderCounts['archive']+$folderCounts['trash']).' ältere lokale Kopien gespeichert: <a href="'.h(splitMailInboxLink('archive','',1)).'">Archiv ('.$folderCounts['archive'].')</a> und <a href="'.h(splitMailInboxLink('trash','',1)).'">Papierkorb ('.$folderCounts['trash'].')</a>. Diese Nachrichten werden beim Abruf nicht erneut importiert. Einzelne Nachrichten lassen sich in ihrem jeweiligen Ordner wiederherstellen.</p>';
    }elseif($filter!==''&&$list['total']===0&&$folderCounts[$folder]>0){
        echo '<p role="status">Keine Nachrichten in diesem Bearbeitungsfilter. <a href="'.h(splitMailInboxLink($folder,'',1)).'">Alle Nachrichten des Ordners anzeigen</a>.</p>';
    }
    echo '<p><small>Archiv und Papierkorb sind ausschließlich lokale Ordner. Nachrichten bleiben auf dem Mailserver unverändert; jede Verschiebung kann rückgängig gemacht werden.</small></p>';
    echo '<section><h2>Nachrichten ('.(int)$list['total'].')</h2><nav class="cms-tabs cms-page-tabs" aria-label="Bearbeitungsstatus">';
    foreach([''=>'Alle','new'=>'Neu','working'=>'In Bearbeitung','done'=>'Erledigt'] as $key=>$label)echo '<a href="'.h(splitMailInboxLink($folder,$key,1)).'"'.($filter===$key?' aria-current="page"':'').'>'.h($label).'</a>';
    echo '</nav><div class="cms-mail-workspace"><div><ul class="cms-mail-list">';
    foreach($list['items'] as $item){
        $active=$selected!==null&&(int)$selected['uid']===(int)$item['uid']&&(int)$selected['validity']===(int)$item['validity'];
        echo '<li><a class="'.($item['status']==='new'?'cms-mail-unread':'').'" href="'.h(splitMailInboxLink($folder,$filter,(int)$list['page'],(int)$item['validity'],(int)$item['uid'])).'"'.($active?' aria-current="true"':'').'><strong>'.h($item['subject']!==''?$item['subject']:'Ohne Betreff').'</strong><span>'.h($item['sender']).'</span><small>'.h($item['sent_date']).'</small><span class="cms-mail-snippet">'.h(mb_strimwidth(preg_replace('/\s+/u',' ',(string)$item['body'])??'',0,100,'…','UTF-8')).'</span></a></li>';
    }
    echo '</ul><nav aria-label="Mailseiten">Seite '.(int)$list['page'].' von '.(int)$list['pages'].' ';
    if($list['page']>1)echo '<a href="'.h(splitMailInboxLink($folder,$filter,(int)$list['page']-1)).'">Zurück</a> ';
    if($list['page']<$list['pages'])echo '<a href="'.h(splitMailInboxLink($folder,$filter,(int)$list['page']+1)).'">Weiter</a>';
    echo '</nav></div>';
    if($selected!==null){
        $i=$selected;$validity=(int)$i['validity'];$uid=(int)$i['uid'];
        $hidden=''.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="validity" value="'.$validity.'"><input type="hidden" name="uid" value="'.$uid.'">';
        $headers=is_array($full['headers']??null)?$full['headers']:[];
        echo '<article class="cms-mail-reader"><h2>'.h($headers['subject']??($i['subject']!==''?$i['subject']:'Ohne Betreff')).'</h2><dl class="cms-mail-meta">';
        foreach(['Von'=>$headers['from']??$i['sender'],'An'=>$headers['to']??($i['to_header']??$config['username']),'Cc'=>$headers['cc']??($i['cc_header']??''),'Antwort an'=>$headers['reply-to']??($i['reply_to']??''),'Datum'=>$headers['date']??$i['sent_date']] as $label=>$value){
            if(is_string($value)&&$value!=='')echo '<dt>'.h($label).'</dt><dd>'.h($value).'</dd>';
        }
        echo '</dl><div class="cms-mail-toolbar">';
        $readerLink=h(splitMailInboxLink($folder,$filter,(int)$list['page'],$validity,$uid));
        if($i['folder']!=='trash')echo '<a class="cms-action-link" href="'.h(splitMailAccountUrl('admin-mail-compose.php?validity='.$validity.'&uid='.$uid)).'">Antworten</a>';
        $moves=$i['folder']==='inbox'?['archive'=>'Archivieren','trash'=>'Löschen (Papierkorb)']:($i['folder']==='archive'?['restore'=>'In Posteingang wiederherstellen','trash'=>'Löschen (Papierkorb)']:['restore'=>'Wiederherstellen ('.$folderLabels[$i['restore_folder']].')']);
        foreach($moves as $move=>$label)echo '<form method="post" action="'.$readerLink.'">'.$hidden.'<input type="hidden" name="action" value="move_folder"><input type="hidden" name="move" value="'.$move.'"><input type="hidden" name="expected_folder" value="'.h($i['folder']).'"><button'.($move==='trash'?' class="cms-secondary-action"':'').'>'.h($label).'</button></form>';
        echo '<form method="post" action="'.$readerLink.'">'.$hidden.'<input type="hidden" name="action" value="read_full"><button'.($ready?'':' disabled').'>Vollständige Nachricht öffnen</button></form></div>';
        $body=is_string($full['text']??null)?$full['text']:(string)$i['body'];
        $rich=is_array($full['rich']??null)?$full['rich']:null;
        if($rich!==null){
            echo '<div class="cms-mail-rich" aria-label="Formatierte Nachricht">'.$rich['html'].'</div>';
            echo '<p><small>'.(int)$rich['inline_images'].' eingebettete Bilder angezeigt; '.(int)$rich['blocked_images'].' Bilder nicht geladen. Externe Bilder und aktive Inhalte bleiben aus Datenschutzgründen blockiert.</small></p>';
            if($body!=='')echo '<details><summary>Textversion anzeigen</summary><div class="cms-mail-message">'.h($body).'</div></details>';
        }elseif($body!=='')echo '<div class="cms-mail-message">'.h($body).'</div>';
        else echo '<p>Keine Textvorschau vorhanden. Öffne die vollständige Nachricht.</p>';
        if(($full['truncated']??false)||$i['body_status']==='truncated'&&$full===null)echo '<p><small>Die Textansicht wurde wegen ihrer Größe gekürzt.</small></p>';
        if($rich===null)echo '<p><small>'.($full===null?'Bei Bedarf vollständige Nachricht mit sicherer Formatierung und eingebetteten Bildern öffnen.':'Keine sicher darstellbare HTML-Version vorhanden; Textansicht bleibt erhalten.').' Externe Bilder, Skripte und Tracker werden nicht geladen.</small></p>';
        if(is_array($full['attachments']??null)&&$full['attachments']!==[]){
            echo '<section class="cms-mail-attachments"><h3>Anhänge ('.count($full['attachments']).')</h3>';
            foreach($full['attachments'] as $a){
                if(!is_string($a['part_id']??null)||!is_string($a['filename']??null))continue;
                $size=(int)($a['byte_size']??0);
                $sizeText=$size>=1048576?number_format($size/1048576,1,',','.').' MiB':($size>=1024?number_format($size/1024,1,',','.').' KiB':$size.' Bytes');
                echo '<form method="post" action="'.h(splitMailInboxLink($folder,$filter,(int)$list['page'],$validity,$uid)).'">'.$hidden.'<input type="hidden" name="part_id" value="'.h($a['part_id']).'"><span>'.h($a['filename']).' · '.h((string)($a['mime_type']??'Datei')).' · '.h($sizeText).' Übertragungsgröße'.(($a['disposition']??null)==='inline'?' · eingebettet':'').'</span>';
                if(in_array($a['mime_type']??null,['image/png','image/jpeg','image/gif','image/webp'],true)&&$size<=SPLIT_MAIL_INLINE_WIRE_LIMIT)echo '<button type="submit" name="action" value="preview_image" formtarget="_blank">Bildvorschau (neuer Tab)</button>';
                echo '<button type="submit" name="action" value="download"'.($size>14700000?' disabled title="Datei überschreitet das Downloadlimit"':'').'>Herunterladen</button></form>';
            }echo '</section>';
        }elseif($full===null)echo '<p><small>Anhänge erscheinen nach Öffnen der vollständigen Nachricht.</small></p>';
        else echo '<p>Keine Anhänge vorhanden.</p>';
        if($i['folder']!=='trash')splitRenderMailConversation($i['rights_id']!==null?(int)$i['rights_id']:null,$i,true);
        echo '<details><summary>Redaktionelle Bearbeitung</summary><form method="post" action="'.h(splitMailInboxLink($folder,$filter,(int)$list['page'],$validity,$uid)).'">'.$hidden.'<input type="hidden" name="action" value="update"><label>Bearbeitung <select name="status">';
        foreach(['new'=>'Neu','working'=>'In Bearbeitung','done'=>'Erledigt']as $key=>$label)echo '<option value="'.$key.'"'.($i['status']===$key?' selected':'').'>'.h($label).'</option>';
        echo '</select></label><label>Interne Notiz <textarea name="note" maxlength="4000" rows="3">'.h($i['note']).'</textarea></label><label>Rechteanfrage zuordnen <select name="rights_id"><option value="">Keine</option>';
        foreach($rights as $id=>$title)echo '<option value="'.$id.'"'.((int)$i['rights_id']===$id?' selected':'').'>#'.$id.' '.h($title).'</option>';
        echo '</select></label>';
        if($i['rights_id']!==null)echo '<a href="admin-rights.php?selected='.(int)$i['rights_id'].'">Rechteanfrage öffnen</a>';
        echo '<button>Bearbeitung speichern</button></form></details></article>';
    }else echo '<article class="cms-mail-reader"><p>Keine Nachricht in diesem Ordner ausgewählt.</p></article>';
    echo '</div></section>';splitHtmlEnd('',true);
}catch(Throwable){http_response_code(500);exit('Der private E-Mail-Eingang ist derzeit nicht verfügbar.');}
