<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-mail-inbox.php';
require_once dirname(__DIR__).'/core/app/split-rights-requests.php';

try {
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');
    $site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Administration.');}
    if(!splitIncomingSecureRequest($_SERVER)){http_response_code(403);exit('Posteingang nur über HTTPS.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $root=splitRuntimeRoot();$config=splitIncomingConfig($root,$site['site_id']);$error='';$notice='';$ready=false;
    if($config!==null){try{$ready=splitIncomingPassword($root,$config)!==null;}catch(Throwable){$error='Passwortspeicher nicht verfügbar. Geschützte Ablage prüfen oder das Passwort erneut speichern.';}}
    $rights=[];try{foreach((splitRightsRead()['requests']??[]) as $request)$rights[(int)$request['id']]=(string)$request['subject'];}catch(Throwable){}
    if($method==='POST'){
        checkCsrf();$action=$_POST['action']??'';
        try{
            if($config===null)throw new RuntimeException('Postfach wurde noch nicht eingerichtet.');
            if($action==='save_password'){
                $password=$_POST['password']??null;if(!is_string($password)||($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte Passwort und ausdrückliche Bestätigung eingeben.');
                // No credential is sent back, included in audit, or stored in PHP session.
                splitIncomingStorePassword($root,$config,$password);unset($password,$_POST['password']);
                redirect('admin-mail-inbox.php?saved=1');
            }elseif($action==='test'||$action==='sync'){
                $password=splitIncomingPassword($root,$config);if($password===null)throw new RuntimeException('Zuerst das Postfachpasswort speichern.');
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                if($action==='test'){$client=SplitReadOnlyImap::connect($config,$password);try{$client->examine();$notice='TLS-Anmeldung und schreibgeschütztes Postfach bestätigt. Es wurden keine Nachrichten importiert.';}finally{$client->close();}}
                else{$result=splitIncomingRunSync($root,$config,$password);$notice=$result['imported'].' neue lokale Kopien importiert.'
                    .($result['new_validity']?' Der Mailserver hat einen neuen UID-Bestand gemeldet.':'')
                    .($result['interrupted']?' Ein Nachrichtenabruf wurde unterbrochen; die letzte nicht gelesene UID bleibt zum erneuten Abruf erhalten.':'')
                    .($result['more']?' Weitere Nachrichten können mit dem nächsten Abruf importiert werden.':'');}
                unset($password);
            }elseif($action==='update'){
                $db=splitIncomingDatabase($root,false);if($db===null)throw new InvalidArgumentException('Mailkopie nicht verfügbar.');
                $validity=filter_var($_POST['validity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);$uid=filter_var($_POST['uid']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
                $status=$_POST['status']??null;$note=$_POST['note']??'';$rightsRaw=$_POST['rights_id']??'';$rightsId=$rightsRaw===''?null:filter_var($rightsRaw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if($validity===false||$uid===false||!is_string($status)||!is_string($note)||$rightsId===false||($rightsId!==null&&!isset($rights[$rightsId]))||($status==='discarded'&&($_POST['confirm_discard']??null)!=='1'))throw new InvalidArgumentException('Ungültige lokale Bearbeitung oder fehlende Löschbestätigung.');
                splitIncomingUpdate($db,$config,$validity,$uid,$status,$note,$rightsId);redirect('admin-mail-inbox.php?updated=1');
            }else throw new InvalidArgumentException('Unbekannte Aktion.');
        }catch(Throwable $exception){unset($password,$_POST['password']);$error=$exception instanceof InvalidArgumentException?$exception->getMessage():'Aktion nicht abgeschlossen. Passwort, TLS-Verbindung, privaten Speicher oder Postfachstatus prüfen. Eine Änderung am Mailserver ist nicht erfolgt.';}
    }
    if(($_GET['saved']??null)==='1')$notice='Passwort gespeichert. Verbindung separat prüfen.';
    if(($_GET['updated']??null)==='1')$notice='Lokale Bearbeitung gespeichert.';
    $filter=$_GET['status']??'';if(!is_string($filter)||!in_array($filter,['','new','working','done'],true))$filter='';
    $page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]])?:1;
    $list=['items'=>[],'total'=>0,'page'=>1,'pages'=>1];$lastSync=null;
    if($config!==null){try{$db=splitIncomingDatabase($root,false);if($db!==null){$list=splitIncomingList($db,$config,$filter,$page);$q=$db->prepare('SELECT last_sync FROM mail_cursor WHERE site_id=? AND mailbox_key=?');$q->execute([$site['site_id'],splitIncomingMailboxKey($config)]);$lastSync=$q->fetchColumn()?:null;}}catch(Throwable){$error='Lokaler Posteingang nicht verfügbar.';}}
    $csrf=h(csrfToken());
    splitHtmlStart($site,'E-Mail-Eingang',true);
    echo '<header class="cms-content-header"><div><h1>E-Mail-Eingang</h1><p>Postfach intern bearbeiten. Der Mailserver bleibt unverändert.</p></div><a href="admin-mail.php">E-Mail-Versand</a> · <a href="admin-contact.php">Kontakt-Eingang</a> · <a href="admin-rights.php">Rechteanfragen</a></header>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';if($notice!=='')echo '<p role="status">'.h($notice).'</p>';
    if($config===null){echo '<p>Kein Postfach für diese Installation vorgegeben. Die Administration muss eine private, nicht öffentliche Instanzkonfiguration bereitstellen.</p>';splitHtmlEnd('',true);exit;}
    echo '<section class="cms-dashboard-card"><h2>Postfach</h2><p>'.h($config['username']).' · '.h($config['host']).':993 · IMAP/TLS · INBOX schreibgeschützt</p>'
        .'<p>Passwort: '.($ready?'Geschützt gespeichert':'Noch nicht eingerichtet').'</p><form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save_password">'
        .'<label>Postfachpasswort <input type="password" name="password" autocomplete="new-password" required maxlength="1024"></label>'
        .'<label><input type="checkbox" name="confirm" value="1" required> Passwort ausschließlich für dieses Postfach verwenden und im privaten Geheimnisspeicher ablegen.</label><button>Passwort speichern</button></form>';
    foreach(['test'=>'Verbindung prüfen','sync'=>'Neue Nachrichten abrufen'] as $action=>$label)echo '<form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="'.$action.'"><button'.($ready?'':' disabled').'>'.$label.'</button></form>';
    echo '<p>Letzter Abruf: '.h($lastSync??'Noch nicht erfolgt').'</p><p><small>Erster Abruf: letzte 100 UID-Zuweisungen des Postfachs; danach schrittweise neue UIDs (maximal zehn pro Abruf). '
        .'Nur kleine reine Textteile werden übernommen. HTML, Anhänge, externe Bilder und Tracker werden nicht geladen. Keine Nachrichten werden als gelesen markiert oder gelöscht.</small></p></section>';
    echo '<section><h2>Lokale Mailkopien ('.(int)$list['total'].')</h2><nav aria-label="Bearbeitungsstatus">';
    foreach([''=>'Alle','new'=>'Neu','working'=>'In Bearbeitung','done'=>'Erledigt'] as $key=>$label)echo '<a href="admin-mail-inbox.php?status='.rawurlencode($key).'"'.($filter===$key?' aria-current="page"':'').'>'.h($label).'</a> ';
    echo '</nav><div class="contact-grid">';
    foreach($list['items'] as $item){
        echo '<article class="contact-card"><header><h3>'.h($item['subject']!==''?$item['subject']:'Ohne Betreff').'</h3><p>'.h($item['sender']).'</p><p><small>'.h($item['sent_date']).' · lokal importiert '.h($item['imported_at']).'</small></p></header>'
            .'<div class="contact-message">'.(in_array($item['body_status'],['plain','truncated'],true)?($item['body_status']==='truncated'?'<p><strong>Gekürzte Textkopie – vollständiges Original im Postfach.</strong></p>':'').nl2br(h($item['body']),false):'<p>Kein kleiner, sicherer Textteil vorhanden. Original bei Bedarf im Postfach prüfen.</p>').'</div>'
            .'<form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="update"><input type="hidden" name="validity" value="'.(int)$item['validity'].'"><input type="hidden" name="uid" value="'.(int)$item['uid'].'">'
            .'<label>Bearbeitung <select name="status">';foreach(['new'=>'Neu','working'=>'In Bearbeitung','done'=>'Erledigt','discarded'=>'Lokale Kopie löschen']as $key=>$label)echo '<option value="'.$key.'"'.($item['status']===$key?' selected':'').'>'.h($label).'</option>';echo '</select></label>'
            .'<label>Interne Notiz <textarea name="note" maxlength="4000" rows="3">'.h($item['note']).'</textarea></label>'
            .'<label>Rechteanfrage zuordnen <select name="rights_id"><option value="">Keine</option>';
        foreach($rights as $id=>$title)echo '<option value="'.$id.'"'.((int)$item['rights_id']===$id?' selected':'').'>#'.$id.' '.h($title).'</option>';echo '</select></label>';
        if($item['rights_id']!==null)echo '<a href="admin-rights.php?selected='.(int)$item['rights_id'].'">Rechteanfrage öffnen</a>';
        echo '<label><input type="checkbox" name="confirm_discard" value="1"> Nur bei Löschung: lokale Kopie ausdrücklich löschen; die originale Mail bleibt erhalten.</label><button>Bearbeitung speichern</button></form></article>';
    }
    echo '</div><nav aria-label="Mailseiten">Seite '.(int)$list['page'].' von '.(int)$list['pages'].' ';
    if($list['page']>1)echo '<a href="admin-mail-inbox.php?status='.rawurlencode($filter).'&amp;page='.($list['page']-1).'">Zurück</a> ';
    if($list['page']<$list['pages'])echo '<a href="admin-mail-inbox.php?status='.rawurlencode($filter).'&amp;page='.($list['page']+1).'">Weiter</a>';
    echo '</nav></section>';splitHtmlEnd('',true);
}catch(Throwable){http_response_code(500);exit('Der private E-Mail-Eingang ist derzeit nicht verfügbar.');}
