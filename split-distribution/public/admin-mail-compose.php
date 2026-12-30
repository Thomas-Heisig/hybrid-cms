<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-mail-compose.php';
try {
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
    $site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Administration.');}
    if(!splitIncomingSecureRequest($_SERVER)){http_response_code(403);exit('E-Mail-Versand nur über HTTPS.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    try{splitMailAccountSelectRequest(splitRuntimeRoot(),$site['site_id'],$method,$_GET,$_POST);}
    catch(InvalidArgumentException){http_response_code(400);exit('E-Mail-Konto ungültig oder nicht verfügbar. Bitte erneut auswählen.');}
    $config=splitMailConfig();$draft=null;$error='';$ready=$config!==null&&splitMailComposeReady($config);$signatureSettings=splitMailSignatureSettings();$input=['to'=>'','subject'=>'','body'=>'','quoted_body'=>'','in_reply_to'=>'','format'=>$signatureSettings['format'],'include_signature'=>$signatureSettings['enabled']?'1':'0'];
    if($method==='GET'&&isset($_GET['uid'],$_GET['validity'])){
        $uid=filter_var($_GET['uid'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
        $validity=filter_var($_GET['validity'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]]);
        $in=splitIncomingConfig(splitRuntimeRoot(),$site['site_id']);$db=splitIncomingDatabase(splitRuntimeRoot(),false);
        if($uid!==false&&$validity!==false&&$in!==null&&$db!==null){
            $q=$db->prepare("SELECT * FROM mail_messages WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>'discarded'");$q->execute([$site['site_id'],splitIncomingMailboxKey($in),$validity,$uid]);$r=$q->fetch();
            if(is_array($r)){
                $input['to']=splitMailReplyAddress((string)(($r['reply_to']??'')!==''?$r['reply_to']:$r['sender']));
                $subject=(string)$r['subject'];$input['subject']=preg_match('/\A(?:re|aw):/i',$subject)?$subject:'Re: '.$subject;
                $input['in_reply_to']=preg_match('/\A<[a-zA-Z0-9.!#$%&+\/=?^_|~@-]{1,253}>\z/D',(string)$r['message_id'])?$r['message_id']:'';
                $input['quoted_body']=(($r['sent_date']??'')!==''?'Am '.$r['sent_date']." schrieb:\n":'Vorherige Nachricht:')."\n> ".str_replace("\n","\n> ",mb_strimwidth((string)$r['body'],0,8000,'…','UTF-8'));
            }
        }
    }
    if($method==='POST'){
        checkCsrf();$action=$_POST['action']??'';
        try{
            if($config===null)throw new InvalidArgumentException('Versand zunächst in den Einstellungen konfigurieren.');
            if($action==='preview'){
                foreach(array_keys($input) as $key)if(is_string($_POST[$key]??null))$input[$key]=$_POST[$key];
                $input['include_signature']=($_POST['include_signature']??null)==='1'?'1':'0';
                $draft=splitMailComposeDraft($config,$input,bin2hex(random_bytes(16)));
                $_SESSION[splitMailAccountPreviewKey()]=['draft'=>$draft,'expires'=>time()+1800,'actor'=>$user['user_id']];
            }elseif($action==='send'){
                $saved=$_SESSION[splitMailAccountPreviewKey()]??null;
                if(!is_array($saved)||($saved['expires']??0)<time()||($saved['actor']??null)!==$user['user_id']||($_POST['confirm']??null)!=='1'||!is_string($_POST['review_hash']??null))throw new InvalidArgumentException('Vorschau fehlt oder ist abgelaufen. Bitte erneut prüfen.');
                $draft=$saved['draft'];if(!hash_equals($draft['review_hash'],$_POST['review_hash']))throw new InvalidArgumentException('Vorschau ungültig.');
                unset($_SESSION[splitMailAccountPreviewKey()]);
                $status=splitMailComposeSend($draft,$draft['review_hash'],$user['user_id']);
                redirect(splitMailAccountUrl('admin-mail.php?compose_result='.rawurlencode($status)));
            }else throw new InvalidArgumentException('Unbekannte Aktion.');
        }catch(InvalidArgumentException $e){$error=$e->getMessage();}
    }
    splitHtmlStart($site,'E-Mail · Schreiben',true);splitMailAdminTabs('compose');
    echo '<header class="cms-content-header"><div><h1>E-Mail schreiben</h1><p>Verfassen, prüfen und einzeln absenden.</p></div></header>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    if(!$ready)echo '<p role="status">Der Versand ist bis zur bestätigten Zustellung der Testmail gesperrt. <a href="'.h(splitMailAccountUrl('admin-mail-settings.php')).'">Einstellungen öffnen</a>.</p>';
    if($draft!==null){
        echo '<section><h2>Versandvorschau</h2><dl class="cms-mail-meta"><dt>Von</dt><dd>'.h($draft['from']).'</dd><dt>An</dt><dd>'.h($draft['to']).'</dd><dt>Betreff</dt><dd>'.h($draft['subject']).'</dd></dl><p><strong>Darstellung:</strong> '.h($draft['format']==='paper'?'Editorialer Brief mit Textalternative':'Nur Text').'</p>'.splitMailComposePreview($draft).'<form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="send"><input type="hidden" name="review_hash" value="'.h($draft['review_hash']).'"><label><input type="checkbox" name="confirm" value="1" required> Empfänger, Betreff und Nachricht geprüft; diese Nachricht ausdrücklich senden.</label><button'.($ready?'':' disabled').'>Jetzt senden</button></form></section>';
        foreach(array_keys($input) as $key)$input[$key]=(string)($draft[$key]??'');
        $input['body']=(string)$draft['message_body'];
    }
    echo '<section><form class="cms-mail-compose" method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="preview"><input type="hidden" name="in_reply_to" value="'.h($input['in_reply_to']).'">'
        .'<div class="cms-mail-compose-header"><strong>Absender</strong> '.h($config['from']??'Nicht eingerichtet').'</div><label>An <input type="email" name="to" maxlength="254" value="'.h($input['to']).'" required></label><label>Betreff <input name="subject" maxlength="500" required value="'.h($input['subject']).'"></label><label>Nachricht <textarea name="body" maxlength="20000" required rows="12">'.h($input['body']).'</textarea></label><fieldset class="cms-mail-compose-options"><legend>Darstellung und Signatur</legend>'
        .'<label>Nachrichtenformat <select name="format"><option value="plain"'.($input['format']==='plain'?' selected':'').'>Nur Text</option><option value="paper"'.($input['format']==='paper'?' selected':'').'>Editorialer Brief (HTML + Text)</option></select></label>'
        .'<label><input type="checkbox" name="include_signature" value="1"'.($input['include_signature']==='1'?' checked':'').'> Gespeicherte Signatur einfügen</label>'
        .'<p class="cms-mail-signature-preview">'.nl2br(h(splitMailSignatureText($signatureSettings)),false).' <a href="'.h(splitMailAccountUrl('admin-mail-settings.php#mail-signature')).'">Signatur bearbeiten</a></p></fieldset>'
        .'<details'.($input['quoted_body']!==''?' open':'').'><summary>Vorherige Nachricht als Zitat</summary><label>Zitat (optional)<textarea name="quoted_body" rows="6" maxlength="12000">'.h($input['quoted_body']).'</textarea></label></details><button'.($config!==null?'':' disabled').'>Versandvorschau</button></form></section>';
    splitHtmlEnd('',true);
}catch(Throwable $e){splitHttpError($e);}
