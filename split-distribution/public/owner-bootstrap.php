<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-owner-bootstrap.php';

// No proxy header, loopback exception, token in URL, cached response, or default setup route.
splitSecurityHeaders(true);
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');
function splitOwnerNotAvailable(int $status=404): never { http_response_code($status);exit('Die Einrichtung ist nicht verfügbar.'); }
if (!splitOwnerBootstrapHttps() || ($_SERVER['QUERY_STRING']??'') !== '') splitOwnerNotAvailable();
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');splitOwnerNotAvailable(405);}
try {
    $site=splitSiteInstance();$siteId=$site['site_id'];$db=splitCmsDatabase();
    $cfg=splitOwnerBootstrapConfig($siteId,time());
    if($cfg===null||!splitOwnerBootstrapFresh($db,$siteId))splitOwnerNotAvailable();
    startSession();
    $error='';
    if($method==='POST'){
        $length=$_SERVER['CONTENT_LENGTH']??'';$type=$_SERVER['CONTENT_TYPE']??'';
        if(!is_string($length)||!preg_match('/\A[0-9]{1,5}\z/D',$length)||(int)$length>8192||!is_string($type)||strtolower(trim(explode(';',$type,2)[0]))!=='application/x-www-form-urlencoded')splitOwnerNotAvailable(400);
        $keys=['csrf','nonce','setup_token','login_name','display_name','password','confirmation'];
        if(array_diff(array_keys($_POST),$keys)!==[]||array_diff($keys,array_keys($_POST))!==[])splitOwnerNotAvailable(400);
        $nonce=$_SESSION['owner_bootstrap_nonce']??null;
        unset($_SESSION['owner_bootstrap_nonce']);
        checkCsrf();
        if(!is_array($nonce)||!is_string($_POST['nonce'])||!is_string($nonce['value']??null)||!hash_equals($nonce['value'],$_POST['nonce'])
            ||($nonce['provision']??null)!==$cfg['provision_id']||!is_int($nonce['at']??null)||time()-$nonce['at']>600||time()<$nonce['at'])splitOwnerNotAvailable(403);
        if(!splitOwnerBootstrapValidateFields($_POST['setup_token'],$_POST['login_name'],$_POST['display_name'],$_POST['password'],$_POST['confirmation'])){
            http_response_code(400);$error='Bitte den Einmalcode, Login, Anzeigenamen und zwei übereinstimmende Kennwörter (mindestens 16 Zeichen, höchstens 72 UTF-8-Bytes) prüfen.';
        }else{
            $result=splitOwnerBootstrapConsume($db,$siteId,$cfg['provision_id'],$_POST['setup_token'],$_POST['login_name'],$_POST['display_name'],$_POST['password'],$_POST['confirmation']);
            if($result==='created'){
                // The durable database marker has already consumed the grant. End this anonymous session.
                unset($_POST['setup_token'],$_POST['password'],$_POST['confirmation']);
                endSession();redirect('login.php');
            }
            if($result==='unavailable')splitOwnerNotAvailable();
            if($result==='limited'){header('Retry-After: '.max(1,$cfg['expires_at']-time()));splitOwnerNotAvailable(429);}
            http_response_code(403);$error='Die Einrichtung konnte nicht bestätigt werden.';
            usleep(250000);
        }
    }
    $value=bin2hex(random_bytes(32));$_SESSION['owner_bootstrap_nonce']=['value'=>$value,'provision'=>$cfg['provision_id'],'at'=>time()];
    splitHtmlStart($site,'Einmalige Eigentümer-Einrichtung',true,true);
    echo '<h1>Einmalige Eigentümer-Einrichtung</h1><p>Nur der Betreiber mit dem privaten, zeitlich begrenzten Einmalcode kann das erste Administratorkonto anlegen. Bestehende Konten werden nicht geändert.</p>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    echo '<form method="post" action="owner-bootstrap.php" autocomplete="off">'
        .'<input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
        .'<input type="hidden" name="nonce" value="'.h($value).'">'
        .'<label for="setup-token">Einmalcode</label><input id="setup-token" name="setup_token" type="password" required minlength="64" maxlength="64" autocomplete="one-time-code" autocapitalize="none" spellcheck="false">'
        .'<label for="owner-login">Login</label><input id="owner-login" name="login_name" required maxlength="64" autocomplete="username" autocapitalize="none" spellcheck="false">'
        .'<label for="owner-name">Anzeigename</label><input id="owner-name" name="display_name" required maxlength="120" autocomplete="name">'
        .'<label for="owner-password">Neues Kennwort</label><input id="owner-password" name="password" type="password" required minlength="16" maxlength="72" autocomplete="new-password">'
        .'<label for="owner-confirmation">Kennwort wiederholen</label><input id="owner-confirmation" name="confirmation" type="password" required minlength="16" maxlength="72" autocomplete="new-password">'
        .'<button type="submit">Einmalig Administratorkonto einrichten</button></form><p>Anschließend melden Sie sich mit Ihrem selbst gewählten Kennwort regulär an.</p>';
    splitHtmlEnd('',true,true);
} catch(Throwable) {
    // Never log exception parameters, token, password, request body, or URL.
    error_log('Owner bootstrap unavailable.');splitOwnerNotAvailable(503);
}
