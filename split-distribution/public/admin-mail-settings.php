<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-mail-inbox.php';
require_once dirname(__DIR__).'/core/app/split-mail.php';
require_once dirname(__DIR__).'/core/app/split-mail-signature.php';
try {
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
    $site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Administration.');}
    if(!splitIncomingSecureRequest($_SERVER)){http_response_code(403);exit('E-Mail-Einstellungen nur über HTTPS.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    try{splitMailAccountSelectRequest(splitRuntimeRoot(),$site['site_id'],$method,$_GET,$_POST);}
    catch(InvalidArgumentException){http_response_code(400);exit('E-Mail-Konto ungültig oder nicht verfügbar. Bitte erneut auswählen.');}
    $root=splitRuntimeRoot();$error='';$notice='';$incoming=null;$outgoing=null;
    // The site URL is needed only for outgoing mail. Diagnose it before credential storage;
    // missing or invalid configuration must not block IMAP access.
    $smtpSiteError='';
    try{splitMailConfiguredBaseUrl();}catch(InvalidArgumentException $exception){$smtpSiteError=$exception->getMessage();}
    catch(Throwable){$smtpSiteError='Öffentliche HTTPS-Basisadresse konnte nicht geprüft werden. Betreiber bitte Website-Konfiguration prüfen.';}
    try{$incoming=splitIncomingConfig($root,$site['site_id']);$outgoing=splitMailConfig();}catch(Throwable){$error='Die bisherige Konfiguration ist nicht lesbar. Bitte Einstellungen prüfen.';}
    if($method==='POST'){
        checkCsrf();$action=$_POST['action']??'';$smtpConfigSaved=false;
        try{
            if($action==='add_account'){
                if(($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte das zusätzliche Konto bestätigen.');
                $account=splitMailAccountCreate($root,$site['site_id'],$_POST['account_label']??null,$user['user_id']);
                redirect(splitMailAccountUrl('admin-mail-settings.php?account_added=1',$account));
            }elseif($action==='save_imap'){
                if(($_POST['confirm']??null)!=='1'||!is_string($_POST['host']??null)||!is_string($_POST['username']??null)||!is_string($_POST['password']??null))throw new InvalidArgumentException('Eingaben und Bestätigung prüfen.');
                $incoming=splitIncomingSaveConfig($root,$site['site_id'],trim($_POST['host']),trim($_POST['username']),993);
                if($_POST['password']!=='')splitIncomingStorePassword($root,$incoming,$_POST['password']);
                unset($_POST['password']);redirect(splitMailAccountUrl('admin-mail-settings.php?saved=1'));
            }elseif($action==='save_smtp'){
                if($smtpSiteError!=='')throw new InvalidArgumentException($smtpSiteError);
                if(($_POST['confirm']??null)!=='1'||!is_string($_POST['password']??null))throw new InvalidArgumentException('Eingaben und Bestätigung prüfen.');
                $port=filter_var($_POST['port']??null,FILTER_VALIDATE_INT);
                if($port===false)throw new InvalidArgumentException('SMTP-Port prüfen.');
                $outgoing=splitMailSaveConfig(['transport'=>$_POST['transport']??null,'host'=>$_POST['host']??'','port'=>$port,'username'=>$_POST['username']??'','from'=>$_POST['from']??null,'test_recipient'=>$_POST['test_recipient']??null,'enabled'=>($_POST['enabled']??null)==='1']);
                $smtpConfigSaved=true;
                if(($outgoing['transport']??'')==='smtp'&&$_POST['password']!=='')splitMailStoreSmtpPassword($root,$outgoing,$_POST['password']);
                unset($_POST['password']);redirect(splitMailAccountUrl('admin-mail-settings.php?saved=1'));
            }elseif($action==='verify_delivery'){
                if($outgoing===null||($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte tatsächliche Zustellung ausdrücklich bestätigen.');
                splitMailSetDeliveryVerified($outgoing,true);redirect(splitMailAccountUrl('admin-mail-settings.php?verified=1'));
            }elseif($action==='save_signature'){
                if(($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte Signatur ausdrücklich bestätigen.');
                splitMailSignatureSave($_POST,$user['user_id']);redirect(splitMailAccountUrl('admin-mail-settings.php?signature_saved=1#mail-signature'));
            }elseif($action==='test_imap'){
                if($incoming===null)throw new InvalidArgumentException('Zuerst IMAP konfigurieren.');
                $password=splitIncomingPassword($root,$incoming);if($password===null)throw new SplitIncomingFailure('password');
                if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
                $client=SplitReadOnlyImap::connect($incoming,$password);try{$client->examine();$notice='TLS-Anmeldung und schreibgeschütztes Postfach bestätigt.';}finally{$client->close();unset($password);}
            }else throw new InvalidArgumentException('Unbekannte Aktion.');
        }catch(Throwable $e){
            unset($_POST['password'],$password);
            if($e instanceof InvalidArgumentException)$error=$e->getMessage();
            elseif($action==='test_imap')$error=splitIncomingFailureText($e);
            elseif($action==='save_smtp'&&$smtpConfigSaved)$error='SMTP-Anbieterdaten gespeichert, Passwort konnte nicht geschützt gespeichert werden. Bitte geschützten Speicher prüfen; regulärer Versand bleibt bis zur erfolgreichen Zustellprüfung gesperrt.';
            else $error='Einstellungen nicht vollständig übernommen. Bitte Anbieter, Zugangsdaten und geschützte Speicherung prüfen.';
        }
    }
    if(($_GET['account_added']??null)==='1')$notice='Zusätzliches Postfach angelegt. Jetzt die unabhängigen IMAP- und SMTP-Daten eingeben.';
    if(($_GET['saved']??null)==='1')$notice='Einstellungen gespeichert. Neue Verbindungen bitte prüfen; das Passwort wird nicht angezeigt.';
    if(($_GET['verified']??null)==='1')$notice='Zustelltest als tatsächlich geprüft gespeichert. Der Versand ist freigegeben.';
    $imapReady=false;$smtpReady=false;$testStatus=null;
    $imapPasswordStatus='✗ Nicht hinterlegt';$smtpPasswordStatus='✗ Nicht hinterlegt';
    if($incoming!==null){try{$imapReady=splitIncomingPassword($root,$incoming)!==null;
        if($imapReady)$imapPasswordStatus='✓ Geschützt gespeichert';
    }catch(Throwable){$imapPasswordStatus='! Gespeicherter Zugang nicht lesbar';}}
    if($outgoing!==null){try{
        if(($outgoing['transport']??'')==='php_mail'){$smtpReady=true;$smtpPasswordStatus='– Beim lokalen Maildienst nicht erforderlich';}
        else{$smtpReady=splitMailSmtpPassword($root,$outgoing)!==null;if($smtpReady)$smtpPasswordStatus='✓ Geschützt gespeichert';}
    }catch(Throwable){$smtpPasswordStatus='! Gespeicherter Zugang nicht lesbar';}
        try{$testStatus=splitMailStatus(splitMailDatabase(false),splitMailTestKey($outgoing));}catch(Throwable){}}
    $csrf=h(csrfToken());
    $value=static fn(?array $data,string $key,string $fallback=''):string=>h(is_scalar($data[$key]??null)?(string)$data[$key]:$fallback);
    splitHtmlStart($site,'E-Mail · Einstellungen',true);splitMailAdminTabs('settings');
    echo '<header class="cms-content-header"><div><h1>E-Mail-Konto konfigurieren</h1><p>Unabhängig vom Hosting-Anbieter: IMAP und SMTP mit verschlüsselter Verbindung.</p></div></header>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    if($notice!=='')echo '<p role="status">'.h($notice).'</p>';
    $accountList=splitMailAccountList($root,$site['site_id']);
    echo '<section class="cms-mail-account-settings"><h2>E-Mail-Konten ('.count($accountList).')</h2><p>Weitere Postfächer haben eigene Zugänge, Ordner, Zustellprüfung und Versandhistorie. Ihr bisheriges Hauptkonto bleibt unverändert.</p>';
    if(count($accountList)<SPLIT_MAIL_ACCOUNT_LIMIT)echo '<form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="add_account"><label>Bezeichnung <input name="account_label" maxlength="80" required placeholder="z. B. Redaktion"></label><label><input type="checkbox" name="confirm" value="1" required> Leeres zusätzliches Konto anlegen (keine Zugangsdaten übernehmen).</label><button>Weiteres Postfach hinzufügen</button></form>';
    echo '</section>';
    echo '<section><div class="cms-mail-settings-grid"><fieldset><legend>Posteingang (IMAP)</legend><p>'.($imapReady?'Passwort geschützt gespeichert.':'Kein passendes Passwort gespeichert.').'</p><form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save_imap">'
        .'<label>IMAP-Server <input name="host" type="text" maxlength="253" required placeholder="imap.example.org" value="'.$value($incoming,'host').'"></label>'
        .'<label>Benutzername / Postfach <input name="username" type="text" maxlength="254" required autocomplete="username" value="'.$value($incoming,'username').'"></label>'
        .'<p>Port 993 · IMAP über TLS · INBOX schreibgeschützt</p><label>Passwort / App-Passwort <strong id="imap-password-status" role="status">'.h($imapPasswordStatus).'</strong><input name="password" type="password" autocomplete="new-password" maxlength="1024" aria-describedby="imap-password-status"></label>'
        .'<p><small>Status gilt für die zuletzt gespeicherten Kontodaten. Leer lassen, um das bestehende Passwort für unveränderte Kontodaten zu behalten.</small></p><label><input type="checkbox" name="confirm" value="1" required> Eingegebenen Server und Zugangsdaten für dieses Postfach verwenden.</label><button>Posteingang speichern</button></form>'
        .'<form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="test_imap"><button'.($imapReady?'':' disabled').'>IMAP-Verbindung prüfen</button></form></fieldset>';
    $transport=$outgoing['transport']??'smtp';
    echo '<fieldset><legend>Postausgang (SMTP)</legend>';
    if($smtpSiteError!==''&&$error!==$smtpSiteError)echo '<p role="alert">'.h($smtpSiteError).'</p>';
    echo '<p>'.($smtpReady?'Versandzugang vorhanden oder lokaler Maildienst ausgewählt.':'Versandpasswort noch nicht gespeichert.').'</p><form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save_smtp">'
        .'<label>Versandweg <select name="transport"><option value="smtp"'.($transport==='smtp'?' selected':'').'>SMTP mit Anmeldung (TLS)</option><option value="php_mail"'.($transport==='php_mail'?' selected':'').'>Lokaler Maildienst (PHP mail)</option></select></label>'
        .'<label>SMTP-Server <input name="host" type="text" maxlength="253" placeholder="smtp.example.org" value="'.$value($outgoing,'host').'"></label><label>SMTP-Port / Verschlüsselung <select name="port"><option value="465"'.((int)($outgoing['port']??465)===465?' selected':'').'>465 · Direktes TLS</option><option value="587"'.((int)($outgoing['port']??465)===587?' selected':'').'>587 · STARTTLS zwingend</option></select></label>'
        .'<label>SMTP-Benutzername <input name="username" type="text" maxlength="254" autocomplete="username" value="'.$value($outgoing,'username',$incoming['username']??'').'"></label>'
        .'<label>SMTP-Passwort / App-Passwort <strong id="smtp-password-status" role="status">'.h($smtpPasswordStatus).'</strong><input name="password" type="password" maxlength="1024" autocomplete="new-password" aria-describedby="smtp-password-status"></label><small>Status gilt für die zuletzt gespeicherten Kontodaten. Bei unveränderten Kontodaten leer lassen. Im lokalen Mailmodus werden SMTP-Felder nicht verwendet.</small>'
        .'<label>Absenderadresse <input type="email" name="from" maxlength="254" required value="'.$value($outgoing,'from',$incoming['username']??'').'"></label>'
        .'<label>Testempfänger <input type="email" name="test_recipient" maxlength="254" required value="'.$value($outgoing,'test_recipient').'"></label>'
        .'<label><input type="checkbox" name="enabled" value="1"'.(($outgoing['enabled']??false)?' checked':'').'> Versand aktivieren</label>'
        .'<label><input type="checkbox" name="confirm" value="1" required> Einstellungen und Absender geprüft; für dieses Konto verwenden.</label><button'.($smtpSiteError!==''?' disabled':'').'>Postausgang speichern</button></form></fieldset></div></section>';
    echo '<section><h2>Zustellprüfung</h2><p>'.(($outgoing['verified_delivery']??false)?'Zustellung bestätigt.':'Externe E-Mails bleiben bis zum bestätigten Zustelltest gesperrt.').'</p>';
    if(($outgoing['enabled']??false)&&$smtpReady)echo '<p><a class="cms-action-link" href="'.h(splitMailAccountUrl('admin-mail.php?kind=test')).'">Testmail vorbereiten und einzeln senden</a></p>';
    if(($testStatus['status']??'')==='accepted'&&!($outgoing['verified_delivery']??false)){
        echo '<form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="verify_delivery"><label><input type="checkbox" name="confirm" value="1" required> Testnachricht am Empfängerpostfach tatsächlich erhalten und Absenderauthentifizierung überprüft.</label><button>Zustellung bestätigen</button></form>';
    }
    echo '<p><small>Andere Anbieter können ein App-Passwort verlangen. OAuth-only-Postfächer benötigen später eine separate Anbieteranbindung. Passwörter werden nie angezeigt oder in Git beziehungsweise Inhaltsbackups geschrieben. Ein Wechsel des Versandwegs erfordert einen neuen Zustelltest.</small></p></section>';
    $signature=splitMailSignatureSettings();
    echo '<section id="mail-signature"><h2>Signatur und Brieflayout</h2><p>Diese Angaben sind Ihre öffentliche Signatur; sie ändern weder das Postfach noch die Versandfreigabe. Bereits geprüfte Rechteentwürfe bleiben unverändert.</p>';
    if(($_GET['signature_saved']??null)==='1')echo '<p role="status">Signatur gespeichert.</p>';
    echo '<form method="post">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="save_signature">'
        .'<label><input type="checkbox" name="enabled" value="1"'.($signature['enabled']?' checked':'').'> Signatur beim Schreiben standardmäßig verwenden</label>'
        .'<label>Standardlayout <select name="format"><option value="plain"'.($signature['format']==='plain'?' selected':'').'>Nur Text</option><option value="paper"'.($signature['format']==='paper'?' selected':'').'>Editorialer Brief (HTML + Text)</option></select></label>';
    foreach(['closing'=>'Grußformel','name'=>'Name','organization'=>'Projekt / Organisation','email'=>'Öffentliche E-Mail','website'=>'Öffentliche Website'] as $key=>$label){
        echo '<label>'.h($label).' <input name="'.h($key).'" maxlength="250" value="'.h($signature[$key]).'"></label>';
    }
    echo '<p class="cms-mail-signature-preview">'.nl2br(h(splitMailSignatureText($signature)),false).'</p><label><input type="checkbox" name="confirm" value="1" required> Diese Signatur und Darstellung verwenden.</label><button>Signatur speichern</button></form></section>';
    if(splitMailAccountId()===SPLIT_MAIL_PRIMARY_ACCOUNT)echo '<section><h2>Lokale Maildaten wiederherstellen</h2><p>Fehlende lokale Kopien und Versandnachweise aus einem privat gepinnten Betreiberpaket additiv wieder aufnehmen, ohne Passwort- oder Mailserverzugriff.</p><a href="admin-mail-recovery.php">Mail-Wiederherstellung</a></section>';
    splitHtmlEnd('',true);
}catch(Throwable $e){splitHttpError($e);}
