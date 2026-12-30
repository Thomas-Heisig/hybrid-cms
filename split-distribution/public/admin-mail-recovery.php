<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-mail-recovery.php';
require_once dirname(__DIR__).'/core/app/split-mail-history.php';
try {
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');header('Cache-Control: no-store');
    $site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'||!splitIncomingSecureRequest($_SERVER)){http_response_code(403);exit('Mailwiederherstellung nur für Administration über HTTPS.');}
    if((isset($_GET['mail_account'])&&$_GET['mail_account']!==SPLIT_MAIL_PRIMARY_ACCOUNT)||(isset($_POST['mail_account'])&&$_POST['mail_account']!==SPLIT_MAIL_PRIMARY_ACCOUNT)){http_response_code(400);exit('Die bisherige Mail-Wiederherstellung gilt nur für das Hauptkonto.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $report=null;$error='';$action='';
    if($method==='POST'){
        checkCsrf();$action=$_POST['action']??'';
        try{
            if(!in_array($action,['preview','apply'],true)||$_FILES!==[]||array_diff(array_keys($_POST),$action==='apply'?['csrf','action','confirm','revision']:['csrf','action'])!==[]
                ||($action==='apply'&&($_POST['confirm']??null)!=='1')||($action==='apply'&&!is_string($_POST['revision']??null)))throw new InvalidArgumentException('Bitte erst prüfen und die additive Wiederherstellung bestätigen.');
            $report=splitMailRecoveryRun($action,$user['user_id'],$action==='apply'?$_POST['revision']:null);
        }catch(InvalidArgumentException|SplitRuntimeException $e){http_response_code(400);$error=$e->getMessage();}
        catch(Throwable $e){http_response_code(503);error_log('Mail recovery request failed: '.get_class($e).': '.$e->getMessage());$error='Wiederherstellung nicht vollständig bestätigt. Bitte erneut prüfen. Bereits vorhandene Maildaten werden nicht ersetzt.';}
    }
    splitHtmlStart($site,'E-Mail – Wiederherstellung',true);splitMailAdminTabs('settings');
    echo '<h1>Lokale Mailkopien und Versandnachweise wiederherstellen</h1><p>Nur ein vom Betreiber privat bereitgestelltes, mit Prüfsummen gebundenes Paket derselben Website und desselben Postfachs ist zulässig. Keine frei wählbare Datei, kein Passwort, keine Verbindung zum Mailserver und kein Versand.</p>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    if($report!==null){
        if(($report['partial']??false)===true)echo '<p role="alert">Die Wiederherstellung wurde teilweise abgeschlossen. Bereits erfolgreich hinzugefügte Daten bleiben erhalten; bitte erneut prüfen. Keine vorhandene Datenbank wurde ersetzt.</p>';
        elseif($action==='apply')echo '<p role="status">Mail-Wiederherstellung geprüft und abgeschlossen. Vorhandene Maildaten und Ordner wurden nicht überschrieben; keine Nachricht wurde versendet.</p>';
        else echo '<p role="status">Nur geprüft – keine Maildaten verändert.</p>';
        $labels=['mail-inbox.sqlite'=>'Posteingang / Archiv / Papierkorb','mail-outbox.sqlite'=>'Ausgang und Versandnachweise'];$conflicts=0;$new=0;
        foreach($report['plan'] as $name=>$row){
            $conflicts+=$row['conflicts'];$new+=$row['new'];echo '<section><h2>'.h($labels[$name]).'</h2><p>Quelle SHA-256 <code>'.h($row['source_sha256']).'</code></p><dl>';
            foreach($row['counts'] as $kind=>$count)echo '<dt>'.h($kind).'</dt><dd>'.h((string)$count).'</dd>';
            echo '<dt>Neue Datensatzzeilen</dt><dd>'.h((string)$row['new']).'</dd><dt>Identische vorhandene Zeilen</dt><dd>'.h((string)$row['unchanged']).'</dd><dt>Konflikte</dt><dd>'.h((string)$row['conflicts']).'</dd><dt>Bestehender Abrufcursor bleibt erhalten</dt><dd>'.h((string)$row['cursor_preserved']).'</dd></dl>';
            if(isset($report['completed'][$name]))echo '<p>Ergebnis: '.h(match($report['completed'][$name]){'created'=>'Fehlenden Bestand exakt neu angelegt','merged'=>'Fehlende Zeilen ergänzt','already-present'=>'Bereits vollständig vorhanden',default=>'Bitte prüfen'}).'</p>';
            if(isset($report['backups'][$name]))echo '<p>Exakte vorherige Sicherung <code>'.h($report['backups'][$name]['id']).'</code> · SHA-256 <code>'.h($report['backups'][$name]['sha256']).'</code></p>';
            echo '</section>';
        }
        if($action==='preview'&&$conflicts===0&&$new>0)echo '<form method="post" action="admin-mail-recovery.php"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="apply"><input type="hidden" name="revision" value="'.h($report['revision']).'"><label><input type="checkbox" name="confirm" value="1" required> Nur geprüfte fehlende Mailkopien und Versandnachweise ergänzen. Archiv und Papierkorb bleiben unverändert.</label><button type="submit">Geprüfte Maildaten wiederherstellen</button></form>';
        elseif($conflicts>0)echo '<p role="alert">Konflikte: keine Übernahme ohne Klärung. Bestehende Datensätze bleiben unverändert.</p>';
    }
    echo '<form method="post" action="admin-mail-recovery.php"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="preview"><button type="submit">Bereitgestellte Maildaten prüfen</button></form><p><a href="admin-mail-inbox.php">Zum Posteingang</a> · <a href="admin-mail.php">Zum Ausgang</a> · <a href="admin-mail-settings.php">Zu den Einstellungen</a></p>';
    splitHtmlEnd('',true);
}catch(Throwable $e){splitHttpError($e);}
