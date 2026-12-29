<?php
declare(strict_types=1);

ini_set('display_errors','0');

require_once dirname(__DIR__).'/core/app/split-web-setup.php';

function setupUnavailable(int $status=404): never
{
    http_response_code($status);
    echo 'Einrichtung nicht verfügbar.';
    exit;
}

function setupFormFields(array $grant,string $action): string
{
    $nonce=bin2hex(random_bytes(32));
    $_SESSION['setup_nonce']=['nonce'=>$nonce,'provision_id'=>$grant['provision_id'],'action'=>$action,'issued_at'=>time()];
    return '<input type="hidden" name="action" value="'.h($action).'">'
        .'<input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
        .'<input type="hidden" name="nonce" value="'.h($nonce).'">';
}

function setupRequestValid(array $grant,string $action): bool
{
    $expected=match($action){
        'authorize'=>['action','csrf','nonce','setup_key'],
        'install'=>['action','csrf','nonce','site_id','site_name','language','theme_id','login_name','display_name','password','confirmation','confirm'],
        'resume'=>['action','csrf','nonce','confirm'],
        default=>[],
    };
    if($expected===[]||count($_POST)!==count($expected)||array_diff($expected,array_keys($_POST))!==[]
        ||$_FILES!==[]||array_filter($_POST,static fn($value)=>!is_string($value))!==[])return false;
    if(!hash_equals(csrfToken(),$_POST['csrf']))return false;
    $nonce=$_SESSION['setup_nonce']??null;
    unset($_SESSION['setup_nonce']);
    return is_array($nonce)&&($nonce['provision_id']??null)===$grant['provision_id']
        &&($nonce['action']??null)===$action&&is_int($nonce['issued_at']??null)
        &&$nonce['issued_at']<=time()&&$nonce['issued_at']>=time()-600
        &&is_string($nonce['nonce']??null)&&hash_equals($nonce['nonce'],$_POST['nonce']);
}

function setupPageStart(): void
{
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<meta name="robots" content="noindex,nofollow"><title>Hybrid CMS – Einrichtung</title>'
        .'<link rel="stylesheet" href="assets/setup.css"></head><body><main>'
        .'<header><p class="eyebrow">Hybrid CMS</p><h1>Neue Website einrichten</h1></header>';
}

function setupKeyPage(array $grant,string $error): void
{
    echo '<p class="step">Schritt 1 von 3 · Freigabe prüfen</p>'
        .'<p>Öffnen Sie die getrennt aufbewahrte Eigentümer-Schlüsseldatei und geben Sie den einmaligen Schlüssel ein. '
        .'Der Schlüssel gehört nicht in eine Webadresse oder in das Website-Paket.</p>';
    if($error!=='')echo '<p class="error" role="alert">'.h($error).'</p>';
    echo '<form method="post" action="setup.php">'.setupFormFields($grant,'authorize')
        .'<label for="setup_key">Einrichtungsschlüssel</label><input id="setup_key" name="setup_key" type="password" '
        .'required minlength="64" maxlength="64" autocomplete="off" autocapitalize="none" spellcheck="false">'
        .'<button type="submit">Freigabe prüfen</button></form>';
}

function setupInstallPage(array $grant,array $paths,array $state,string $error): void
{
    echo '<p class="step">Schritt 2 von 3 · Voraussetzungen und Website</p>'
        .'<p>Für <strong>'.h($grant['host']).'</strong> ist eine neue, leere Installation vorbereitet. '
        .'Bestehende Websites, Konten und Daten können hier nicht überschrieben werden.</p>';
    if($error!=='')echo '<p class="error" role="alert">'.h($error).'</p>';
    $capabilities=splitWebSetupCapabilities($paths);
    echo '<h2>Voraussetzungen</h2><ul class="checks"><li>HTTPS, Website-Adresse und getrennte private Verzeichnisse: bestätigt</li>';
    foreach($capabilities as $label=>$ready)
        echo '<li>'.h($label).': <strong>'.($ready?'verfügbar':'fehlt').'</strong></li>';
    $sqlite=splitSqliteCapabilities();
    echo '<li>SQLite-Version des Web-PHP: <strong>'.h($sqlite['version']??'nicht verfügbar').'</strong></li></ul>';
    if(in_array(false,$capabilities,true)){
        echo '<p class="error" role="alert">Bitte lassen Sie die fehlenden Voraussetzungen beim Hosting freischalten. Web-PHP und Kommandozeile können unterschiedliche SQLite-Versionen verwenden. Danach diese Seite neu laden.</p>';
        return;
    }
    if($state['journal']!==null){
        echo '<h2>Unterbrochene Einrichtung fortsetzen</h2><p>Die geschützte Vorbereitung ist vorhanden. Es werden ausschließlich die zu dieser Vorbereitung gehörenden Dateien fertiggestellt.</p>'
            .'<form method="post" action="setup.php">'.setupFormFields($grant,'resume')
            .'<label class="inline"><input name="confirm" type="checkbox" value="1" required> Diese Einrichtung fortsetzen.</label>'
            .'<button type="submit">Einrichtung fertigstellen</button></form>';
        return;
    }
    echo '<form method="post" action="setup.php">'.setupFormFields($grant,'install')
        .'<fieldset><legend>Website</legend>'
        .'<label for="site_id">Website-Schlüssel</label><input id="site_id" name="site_id" value="'.h($grant['site_id']).'" readonly required>'
        .'<label for="site_name">Name der Website</label><input id="site_name" name="site_name" required maxlength="120">'
        .'<label for="language">Sprache</label><select id="language" name="language"><option value="de">Deutsch</option><option value="en">English</option></select>'
        .'<label for="theme_id">Startdesign (später änderbar)</label><select name="theme_id" id="theme_id">';
    foreach(splitSelectableThemeCatalog() as $id=>$item)
        echo '<option value="'.h($id).'">'.h((string)($item['label']??$item['name']??$id)).'</option>';
    echo '</select></fieldset><fieldset><legend>Eigentümerkonto</legend>'
        .'<label for="login_name">Login</label><input id="login_name" name="login_name" required maxlength="64" autocomplete="username" autocapitalize="none" spellcheck="false">'
        .'<label for="display_name">Anzeigename</label><input id="display_name" name="display_name" required maxlength="120" autocomplete="name">'
        .'<label for="password">Kennwort (mindestens 16 Zeichen, höchstens 72 UTF-8-Bytes)</label><input id="password" name="password" type="password" required minlength="16" maxlength="72" autocomplete="new-password">'
        .'<label for="confirmation">Kennwort wiederholen</label><input id="confirmation" name="confirmation" type="password" required minlength="16" maxlength="72" autocomplete="new-password">'
        .'</fieldset><h2>Schritt 3 · Neue Installation</h2><p>Das System erstellt zwei neue private Datenbanken, Ihre Website-Konfiguration und ein Administratorkonto. '
        .'Sie melden sich anschließend regulär an. E-Mail-Einstellungen sind optional und stehen danach im geschützten Administrationsbereich bereit; es wird keine E-Mail versendet.</p>'
        .'<label class="inline"><input name="confirm" type="checkbox" value="1" required> Neue Website jetzt einrichten.</label>'
        .'<button type="submit">Website einrichten</button></form>';
}

splitSecurityHeaders(true);
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, private, max-age=0');
header('Pragma: no-cache');

try{
    if(!splitOwnerBootstrapHttps()||($_SERVER['QUERY_STRING']??'')!=='')setupUnavailable();
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');setupUnavailable(405);}
    $paths=splitWebSetupRoot();
    if($paths===null)setupUnavailable();
    $grant=splitWebSetupGrant($paths,time());
    if($grant===null)setupUnavailable();
    $state=splitWebSetupInspect($paths,$grant);
    if($state===null||session_status()!==PHP_SESSION_NONE)setupUnavailable();
    session_name('HYBRIDSETUP');
    session_cache_limiter('');
    startSession();
    $authorization=$_SESSION['web_setup']??null;
    $lease=is_array($authorization)&&($authorization['provision_id']??null)===$grant['provision_id']
        &&splitWebSetupLeaseValid($paths,$grant,$authorization['lease']??null)?$authorization['lease']:null;
    if($lease===null)unset($_SESSION['web_setup']);
    $error='';
    if($method==='POST'){
        $length=$_SERVER['CONTENT_LENGTH']??'';
        $type=$_SERVER['CONTENT_TYPE']??'';
        if(!is_string($length)||!ctype_digit($length)||(int)$length>8192||!is_string($type)
            ||strtolower(explode(';',$type,2)[0])!=='application/x-www-form-urlencoded')setupUnavailable(400);
        $action=$_POST['action']??null;
        if(!is_string($action)||!setupRequestValid($grant,$action))setupUnavailable(403);
        if($action==='authorize'&&$lease===null){
            $result=splitWebSetupAuthorize($paths,$grant,trim($_POST['setup_key']));
            unset($_POST['setup_key']);
            if($result['status']==='authorized'){
                if(!session_regenerate_id(true))throw new RuntimeException('Session nicht erneuert.');
                $_SESSION=['web_setup'=>['provision_id'=>$grant['provision_id'],'lease'=>$result['lease']]];
                if(!session_write_close())throw new RuntimeException('Session nicht gespeichert.');
                redirect('setup.php');
            }
            if($result['status']==='limited'){header('Retry-After: '.max(1,$grant['expires_at']-time()));setupUnavailable(429);}
            if($result['status']==='busy'){http_response_code(409);$error='Eine andere Einrichtungssitzung ist bereits aktiv. Bitte warten.';}
            elseif($result['status']==='denied'){http_response_code(403);$error='Freigabe nicht bestätigt.';}
            else setupUnavailable();
        }elseif(in_array($action,['install','resume'],true)&&$lease!==null){
            if($_POST['confirm']!=='1')setupUnavailable(400);
            try{$status=splitWebSetupFinish($paths,$grant,$lease,$_POST,$action==='resume');}
            catch(InvalidArgumentException){$status='invalid';}
            unset($_POST['password'],$_POST['confirmation']);
            if($status==='created'){
                endSession();
                redirect('login.php?setup=complete');
            }
            if($status==='invalid'){http_response_code(400);$error='Bitte prüfen Sie Website, Design, Login und Kennwort.';}
            elseif($status==='resume_required'){http_response_code(409);$error='Die Vorbereitung hat sich geändert. Bitte prüfen und fortsetzen.';}
            else setupUnavailable();
            $state=splitWebSetupInspect($paths,$grant);
            if($state===null)setupUnavailable();
        }else setupUnavailable(403);
    }
    setupPageStart();
    if($lease===null)setupKeyPage($grant,$error);else setupInstallPage($grant,$paths,$state,$error);
    echo '</main></body></html>';
}catch(Throwable){
    // Exception messages can contain filesystem paths or input. Never emit them here.
    error_log('Web setup temporarily unavailable.');
    setupUnavailable(503);
}
