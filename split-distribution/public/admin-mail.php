<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-mail-history.php';
try {
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
    $site=splitSiteInstance(); $user=splitCurrentUser();
    if ($user===null) redirect('login.php');
    if ($user['role_key']!=='admin') {http_response_code(403);exit('Dieser Bereich ist Admins vorbehalten.');}
    if(!splitIncomingSecureRequest($_SERVER)){http_response_code(403);exit('Postausgang nur über HTTPS.');}
    $method=$_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);header('Allow: GET, POST');exit;}
    try{splitMailAccountSelectRequest(splitRuntimeRoot(),$site['site_id'],$method,$_GET,$_POST);}
    catch(InvalidArgumentException){http_response_code(400);exit('E-Mail-Konto ungültig oder nicht verfügbar. Bitte erneut auswählen.');}
    $error=''; $draft=null; $status=null; $config=null; $receipt=null; $rightsEntry=null; $notice=''; $rightsId=null;
    $filter=is_string($_GET['history_status']??null)?$_GET['history_status']:'';
    $page=filter_var($_GET['history_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]])?:1;
    $list=splitMailOutboxList(splitMailDatabase(false),$filter,$page);
    try {
        $input=$method==='POST'?$_POST:$_GET;
        $kind=$input['kind']??''; $id=filter_var($input['rights']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if (!is_string($kind)||!in_array($kind,['','test','request','thanks'],true)||$id===false) throw new InvalidArgumentException('Ungültige Mail-Aktion.');
        if(splitMailAccountId()!==SPLIT_MAIL_PRIMARY_ACCOUNT&&in_array($kind,['request','thanks'],true))throw new InvalidArgumentException('Rechteanfragen bitte im Hauptkonto öffnen.');
        $messageKey=$input['message_key']??'';
        if(!is_string($messageKey)||($messageKey!==''&&(!preg_match('/\Amessage:[a-f0-9]{32}\z/D',$messageKey)||$kind!==''||$id!==0||$method!=='GET')))throw new InvalidArgumentException('Ungültiger Nachrichtenverlauf.');
        $attemptKey=$input['attempt_key']??'';
        if(!is_string($attemptKey)||($attemptKey!==''&&(!splitMailAttemptKeyValid($attemptKey)||$kind!==''||$id!==0||$messageKey!==''||$method!=='GET')))throw new InvalidArgumentException('Ungültiger Versandnachweis.');
        if($attemptKey!==''||($method==='GET'&&$kind===''&&$id===0&&$messageKey===''&&isset($list['items'][0]['send_key']))){
            $attemptKey=$attemptKey!==''?$attemptKey:$list['items'][0]['send_key'];
            $receipt=splitMailReceipt(splitMailDatabase(false),$attemptKey);
            if($receipt===null)throw new InvalidArgumentException('Versandversuch nicht gefunden.');
            $rightsId=splitMailRightsIdForKey($attemptKey);
            if($rightsId!==null){
                foreach((splitRightsRead()['requests']??[]) as $request)if($request['id']===$rightsId){$rightsEntry=$request;break;}
            }
        }elseif(in_array($kind,['request','thanks'],true)){
            $rightsId=$id;$view=splitMailRightsView($id,$kind);$rightsEntry=$view['entry'];$receipt=$view['receipt'];$notice=$view['notice'];
        }elseif($messageKey!==''){
            $receipt=splitMailReceipt(splitMailDatabase(false),$messageKey);
            if($receipt===null)throw new InvalidArgumentException('Versandversuch nicht gefunden.');
        }
        // Read a persistent receipt before current mail configuration or a potentially invalid old draft.
        if($receipt===null&&$notice==='')$config=splitMailConfig();
        $selected=splitRightsAttachmentSelection($input['attachments']??[]);

        if ($method==='POST') {
            checkCsrf();
            if($receipt!==null||$notice!=='')throw new InvalidArgumentException('Kein erneuter Versand vorgesehen. Bitte den Versandnachweis oder Rechtevorgang prüfen.');
            if (($input['confirm']??null)!=='1'||!is_string($input['review_hash']??null)) throw new InvalidArgumentException('Bitte den angezeigten Versand ausdrücklich bestätigen.');
            splitMailSend($id,$kind,$input['review_hash'],$user['user_id'],null,$selected);
            redirect(splitMailAccountUrl('admin-mail.php?rights=' . $id . '&kind=' . rawurlencode($kind)));
        }
        if ($receipt===null && $notice==='' && $config!==null && $kind!=='') {
            $draft=splitMailDraft($config,$id,$kind,$selected);
            $status=splitMailStatus(splitMailDatabase(false),$draft['key']);
        }
    } catch (InvalidArgumentException|SplitRuntimeException $exception) {http_response_code(400);$error=$exception->getMessage();}
    splitHtmlStart($site,'E-Mail · Ausgang',true);
    echo '<link rel="stylesheet" href="'.h(splitPublicAssetHref('admin-mail-chat.css')).'">';
    splitMailAdminTabs('outbox');
    echo '<header class="cms-content-header"><div><h1>Ausgang</h1><p>Versandvorschau und nachvollziehbare Versandversuche.</p></div><a class="cms-action-link" href="'.h(splitMailAccountUrl('admin-mail-compose.php')).'">Neue E-Mail</a></header>';
    if ($error!=='') echo '<p role="alert">'.h($error).'</p>';
    if (isset($_GET['compose_result']) && in_array($_GET['compose_result'],['accepted','rejected','indeterminate'],true)) echo '<p role="status">'.h(match($_GET['compose_result']){'accepted'=>'Vom Maildienst angenommen (keine Zustellbestätigung).','rejected'=>'Nicht angenommen.','indeterminate'=>'Versandstatus unklar; nicht erneut versenden.'}).'</p>';
    echo '<div class="cms-mail-workspace">';
    splitRenderGlobalMailOutbox($list,$receipt);
    echo '<article class="cms-mail-reader">';
    if($receipt!==null){
        splitRenderMailReceipt($receipt,$rightsEntry);
        if($rightsId!==null)echo '<p><a href="admin-rights.php?selected='.$rightsId.'#rights-'.$rightsId.'">Rechtevorgang öffnen (Freigabe separat)</a></p>';
        splitRenderMailConversation($rightsId,$receipt);
    }elseif($notice!=='')echo '<p role="status">'.h($notice).'</p><p><a href="admin-rights.php">Zu den Rechteanfragen</a></p>';
    elseif ($config===null) echo '<p>Kein Versand eingerichtet. <a href="'.h(splitMailAccountUrl('admin-mail-settings.php')).'">Postfach und Versand einrichten</a>. Zugangsdaten bleiben im geschützten Speicher.</p>';
    else {
        echo '<p>Fester Absender: <strong>'.h($config['from']).'</strong> · '.($config['enabled']?'Aktiv':'Deaktiviert').'</p><p>'.($config['verified_delivery']?'Zustelltest als geprüft konfiguriert.':'Externer Versand gesperrt: Zustellung und Absenderauthentifizierung müssen erst geprüft werden.').'</p>';
        if ($config['enabled']) echo '<p><a href="'.h(splitMailAccountUrl('admin-mail.php?kind=test')).'">Testmail an festgelegtes Testpostfach vorbereiten</a></p>';
    }
    if ($draft!==null) {
        echo '<h2>Versandvorschau</h2><dl><dt>Von</dt><dd>'.h($draft['from']).'</dd><dt>An</dt><dd>'.h($draft['to']).'</dd><dt>Betreff</dt><dd>'.h($draft['subject']).'</dd></dl><pre>'.h($draft['body']).'</pre>';
        if ($draft['id'] > 0) {
            foreach ((splitRightsRead()['requests']??[]) as $request) if ($request['id']===$draft['id']) {
                $ids=splitRightsMediaIds($request);$items=splitRightsMediaDetails(splitContentDatabase(),$site['site_id'],[$request]);
                if ($ids!==[]) {
                    $options=$draft['kind']==='request'&&$status===null?splitRightsAttachmentOptions(splitContentDatabase(),$site['site_id'],$request):[];
                    $selectedIds=array_column($draft['attachments']??[],'file_id');
                    echo '<details'.($selectedIds!==[]?' open':'').'><summary>Medienakte ('.count($ids).')</summary><p>Alle Dateien bleiben intern verknüpft. Nur ausdrücklich gewählte Originalbilder gehen an die oben angezeigte Empfängeradresse. Höchstens 3 Bilder und zusammen 8 MiB; keine PDFs, Videos oder Audios.</p>';
                    if($options!==[]){
                        echo '<form method="get" action="admin-mail.php">'.splitMailAccountHidden().'<input type="hidden" name="rights" value="'.(int)$draft['id'].'"><input type="hidden" name="kind" value="'.h($draft['kind']).'"><fieldset><legend>Originaldateien für die neue Versandvorschau auswählen</legend>';
                        foreach($options as $fileId=>$file)
                            echo '<label class="cms-field"><input type="checkbox" name="attachments[]" value="'.h($fileId).'"'.(in_array($fileId,$selectedIds,true)?' checked':'').'> '.h((string)$file['title']).' ('.number_format((int)$file['byte_size']/1048576,2,',','.').' MiB)</label>';
                        echo '</fieldset><button type="submit">Auswahl prüfen – noch nicht senden</button></form>';
                    }
                    echo '<ul>';
                    foreach($ids as $id)echo '<li><a href="admin-media.php?selected='.h($id).'">'.h((string)($items[$id]['title']??$id)).'</a></li>';
                    echo '</ul></details>';
                }break;
            }
        }
        if ($status!==null) echo '<p role="status">'.h(match($status['status']){'accepted'=>'Vom Maildienst angenommen (keine Zustellbestätigung).','rejected'=>'Vom Maildienst nicht angenommen. Kein automatischer Wiederholungsversand.',default=>'Versandstatus unklar. Kein Wiederholungsversand, erst manuell prüfen.'}).' · '.h($status['attempted_at']).'</p>';
        else {
            if(!empty($draft['attachments'])){
                echo '<h3>Ausgewählte Anhänge ('.count($draft['attachments']).')</h3><ul>';
                foreach($draft['attachments'] as $file)echo '<li>'.h($file['title']).' – '.h($file['filename']).' – '.number_format($file['byte_size']/1048576,2,',','.').' MiB</li>';
                echo '</ul><p>Die ausgewählten Originaldateien werden der E-Mail binär beigefügt. Andere Dateien bleiben intern.</p>';
            }
            echo '<form method="post" action="admin-mail.php">'.splitMailAccountHidden().'<input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="rights" value="'.(int)$draft['id'].'"><input type="hidden" name="kind" value="'.h($draft['kind']).'"><input type="hidden" name="review_hash" value="'.h($draft['review_hash']).'">';
            foreach($draft['attachments']??[] as $file)echo '<input type="hidden" name="attachments[]" value="'.h($file['file_id']).'">';
            echo '<label><input type="checkbox" name="confirm" value="1" required> Empfänger, Betreff, Nachricht und etwaige ausgewählte Originalanhänge geprüft; ich bestätige den Versand an genau diesen Empfänger.</label><button>Jetzt senden</button></form>';
        }
    }
    echo '</article></div>';
    splitHtmlEnd('',true);
} catch(Throwable $error) {splitHttpError($error);}