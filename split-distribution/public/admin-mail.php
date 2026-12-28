<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-mail.php';
try {
    splitSecurityHeaders(true);
    $site=splitSiteInstance(); $user=splitCurrentUser();
    if ($user===null) redirect('login.php');
    if ($user['role_key']!=='admin') {http_response_code(403);exit('Dieser Bereich ist Admins vorbehalten.');}
    $method=$_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);header('Allow: GET, POST');exit;}
    $error=''; $result=''; $draft=null; $status=null; $config=null;
    try {
        $config=splitMailConfig();
        $input=$method==='POST'?$_POST:$_GET;
        $kind=$input['kind']??''; $id=filter_var($input['rights']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_string($kind)||!in_array($kind,['','test','request','thanks'],true)||$id===false) throw new InvalidArgumentException('Ungültige Mail-Aktion.');
        if ($method==='POST') {
            checkCsrf();
            if (($input['confirm']??null)!=='1'||!is_string($input['review_hash']??null)) throw new InvalidArgumentException('Bitte den angezeigten Versand ausdrücklich bestätigen.');
            splitMailSend($id,$kind,$input['review_hash'],$user['user_id']);
            redirect('admin-mail.php?rights=' . $id . '&kind=' . rawurlencode($kind));
        }
        if ($config!==null && $kind!=='') {
            $draft=splitMailDraft($config,$id,$kind);
            $status=splitMailStatus(splitMailDatabase(false),$draft['key']);
        }
    } catch (InvalidArgumentException|SplitRuntimeException $exception) {http_response_code(400);$error=$exception->getMessage();}
    splitHtmlStart($site,'E-Mail · Ausgang',true);
    splitMailAdminTabs('outbox');
    echo '<header class="cms-content-header"><div><h1>Ausgang</h1><p>Versandvorschau und nachvollziehbare Versandversuche.</p></div><a class="cms-action-link" href="admin-mail-compose.php">Neue E-Mail</a></header>';
    if ($error!=='') echo '<p role="alert">'.h($error).'</p>';
    if (isset($_GET['compose_result']) && in_array($_GET['compose_result'],['accepted','rejected','indeterminate'],true)) echo '<p role="status">'.h(match($_GET['compose_result']){'accepted'=>'Vom Maildienst angenommen (keine Zustellbestätigung).','rejected'=>'Nicht angenommen.','indeterminate'=>'Versandstatus unklar; nicht erneut versenden.'}).'</p>';
    if ($config===null) echo '<p>Kein Versand eingerichtet. <a href="admin-mail-settings.php">Postfach und Versand einrichten</a>. Zugangsdaten bleiben im geschützten Speicher.</p>';
    else {
        echo '<p>Fester Absender: <strong>'.h($config['from']).'</strong> · '.($config['enabled']?'Aktiv':'Deaktiviert').'</p><p>'.($config['verified_delivery']?'Zustelltest als geprüft konfiguriert.':'Externer Versand gesperrt: Zustellung und Absenderauthentifizierung müssen erst geprüft werden.').'</p>';
        if ($config['enabled']) echo '<p><a href="admin-mail.php?kind=test">Testmail an festgelegtes Testpostfach vorbereiten</a></p>';
    }
    if ($draft!==null) {
        echo '<h2>Versandvorschau</h2><dl><dt>Von</dt><dd>'.h($draft['from']).'</dd><dt>An</dt><dd>'.h($draft['to']).'</dd><dt>Betreff</dt><dd>'.h($draft['subject']).'</dd></dl><pre>'.h($draft['body']).'</pre>';
        if ($draft['id'] > 0) {
            foreach ((splitRightsRead()['requests']??[]) as $request) if ($request['id']===$draft['id']) {
                $ids=splitRightsMediaIds($request);$items=splitRightsMediaDetails(splitContentDatabase(),$site['site_id'],[$request]);
                if ($ids!==[]) {
                    echo '<details><summary>Medienakte ('.count($ids).')</summary><p>Diese Dateien sind intern mit der Anfrage verbunden; sie werden nicht ungeprüft als Binäranhänge versendet.</p><ul>';
                    foreach($ids as $id)echo '<li><a href="admin-media.php?selected='.h($id).'">'.h((string)($items[$id]['title']??$id)).'</a></li>';
                    echo '</ul></details>';
                }break;
            }
        }
        if ($status!==null) echo '<p role="status">'.h(match($status['status']){'accepted'=>'Vom Maildienst angenommen (keine Zustellbestätigung).','rejected'=>'Vom Maildienst nicht angenommen. Kein automatischer Wiederholungsversand.',default=>'Versandstatus unklar. Kein Wiederholungsversand, erst manuell prüfen.'}).' · '.h($status['attempted_at']).'</p>';
        else echo '<form method="post" action="admin-mail.php"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="rights" value="'.(int)$draft['id'].'"><input type="hidden" name="kind" value="'.h($draft['kind']).'"><input type="hidden" name="review_hash" value="'.h($draft['review_hash']).'"><label><input type="checkbox" name="confirm" value="1" required> Empfänger, Betreff und Nachricht geprüft; diese Nachricht ausdrücklich senden.</label><button>Jetzt senden</button></form>';
    }
    require_once dirname(__DIR__).'/core/app/split-mail-compose.php';
    splitRenderMailHistory();
    splitHtmlEnd('',true);
} catch(Throwable $error) {splitHttpError($error);}