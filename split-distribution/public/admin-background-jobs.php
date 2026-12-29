<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-background-jobs.php';
function backgroundJobAttempt(mixed $value): int
{
    if(!is_string($value)||preg_match('/\A[0-3]\z/D',$value)!==1)throw new InvalidArgumentException('Ungültiger Auftragsstand.');return (int)$value;
}
function backgroundJobTime(mixed $timestamp): string {return is_int($timestamp)||(is_string($timestamp)&&ctype_digit($timestamp))?gmdate('d.m.Y H:i:s',(int)$timestamp).' UTC':'–';}
function backgroundJobResult(array $row): string
{
    if(!is_string($row['result_code']??null))return 'Noch kein Ergebnis';
    return splitJobCodes()[$row['result_code']]??'Unbekannter Ergebniscode';
}
function backgroundJobHidden(array $row,string $action): string
{
    return '<input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
        .'<input type="hidden" name="action" value="'.h($action).'">'
        .'<input type="hidden" name="job_id" value="'.h($row['job_id']).'">'
        .'<input type="hidden" name="attempt" value="'.(int)$row['attempt'].'">';
}
function backgroundResultHtml(?string $json): string
{
    if($json===null)return '';
    try{$metrics=json_decode($json,true,8,JSON_THROW_ON_ERROR);}catch(Throwable){return '<p>Ungültige Ergebnisdaten.</p>';}
    if(!is_array($metrics))return '';
    $labels=['php_version_id'=>'PHP Versionskennung','extensions_present'=>'Verfügbare erforderliche Erweiterungen','extensions_required'=>'Erforderliche Erweiterungen gesamt',
        'program_files'=>'Bestätigte Programmdateien','program_bytes'=>'Im Manifest beschriebene Bytes','mismatches'=>'Abweichungen',
        'cms_schema'=>'CMS-Datenbankschema','content_schema'=>'Inhaltsdatenbankschema','cms_bytes'=>'CMS-Datenbankgröße in Bytes','content_bytes'=>'Inhaltsdatenbankgröße in Bytes',
        'cms_integrity'=>'CMS-Integrität','content_integrity'=>'Inhaltsintegrität'];
    $html='';foreach($labels as $key=>$label){$value=$metrics[$key]??null;if(!is_int($value)&&!is_bool($value))continue;
        $html.='<dt>'.h($label).'</dt><dd>'.h(is_bool($value)?($value?'OK':'Fehler'):(string)$value).'</dd>';}
    return $html===''?'':'<dl>'.$html.'</dl>';
}
try {
    splitSecurityHeaders(true);$site=splitSiteInstance();$user=splitCurrentUser();
    if($user===null)redirect('login.php');if($user['role_key']!=='admin'){http_response_code(403);exit('Dieser Bereich ist Admins vorbehalten.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $error='';
    if($method==='POST'){
        checkCsrf();
        try{
            $action=$_POST['action']??null;
            if($action==='enable'||$action==='pause')splitJobsEnable($action==='enable',$user['user_id']);
            elseif($action==='enqueue'){
                $kind=$_POST['kind']??null;if(!is_string($kind))throw new InvalidArgumentException('Ungültige Prüfauswahl.');splitJobsEnqueue($kind,$user['user_id']);
            }elseif(in_array($action,['retry','cancel','remove'],true)){
                $id=$_POST['job_id']??null;if(!is_string($id))throw new InvalidArgumentException('Ungültiger Auftrag.');$attempt=backgroundJobAttempt($_POST['attempt']??null);
                if($action==='retry')splitJobsRetry($id,$attempt,$user['user_id']);
                elseif($action==='cancel')splitJobsCancel($id,$attempt,$user['user_id']);
                else{
                    if(($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Auftragsverlauf ausdrücklich zur Bereinigung bestätigen.');
                    splitJobsRemoveTerminal($id,$attempt,$user['user_id']);
                }
            }else throw new InvalidArgumentException('Unbekannte Auftragsaktion.');
            redirect('admin-background-jobs.php?saved=1');
        }catch(InvalidArgumentException $exception){http_response_code(400);$error=$exception->getMessage();}
    }
    $page=filter_var($_GET['page']??'1',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10]]);
    if($page===false){http_response_code(400);exit('Ungültige Auftragsseite.');}
    $overview=splitJobsOverview(splitJobsDatabase(false,true),$site['site_id'],time(),$page);
    if($page>$overview['pages']){http_response_code(404);exit('Diese Auftragsseite existiert nicht.');}
    $labels=['queued'=>'Wartend','running'=>'Wird geprüft','interrupted'=>'Unterbrochen / Lease abgelaufen','succeeded'=>'Erfolgreich','failed'=>'Fehlgeschlagen','cancelled'=>'Abgebrochen'];
    splitHtmlStart($site,'Hintergrundaufträge',true);
    echo '<header class="cms-content-header"><div><h1>Hintergrundaufträge</h1><p>Lokale Prüfungen ohne Einfluss auf Inhalte oder Veröffentlichungen.</p></div>'
        .'<a class="cms-secondary-action" href="admin-site-check.php">Website prüfen</a></header>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';elseif(($_GET['saved']??null)==='1')echo '<p role="status">Auftragsstatus gespeichert.</p>';
    echo '<section class="cms-dashboard-card"><h2>Warteschlange: '.($overview['enabled']?'Aktiv':'Pausiert / nicht eingerichtet').'</h2>'
        .'<p>Letzter Worker-Aufruf: '.h(backgroundJobTime($overview['last_worker_at'])).'. '
        .'Der Webserver startet keinen Worker. Die Administration legt nur Aufträge ab; ausführen kann sie ein lokaler Betreiber per Kommandozeile.</p>'
        .'<p><code>php core/bin/background-worker.php --limit=3</code> (maximal drei Prüfungen pro Aufruf; keine dauerhafte Hintergrundpflicht). '
        .'<code>--status</code> gibt den lesenden Status aus.</p><form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
        .'<button type="submit" name="action" value="'.($overview['enabled']?'pause':'enable').'">'.($overview['enabled']?'Warteschlange pausieren':'Warteschlange aktivieren').'</button></form></section>';
    if($overview['enabled']){
        echo '<section class="cms-dashboard-card"><h2>Neue Prüfung einplanen</h2><form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
            .'<input type="hidden" name="action" value="enqueue"><label for="job-kind">Prüfung</label><select id="job-kind" name="kind">';
        foreach(splitJobKinds() as $key=>$label)echo '<option value="'.h($key).'">'.h($label).'</option>';
        echo '</select><button type="submit">Einplanen</button></form><p>Nur fest implementierte lesende Prüfungen. Ein Prüftyp kann nicht gleichzeitig mehrfach eingeplant sein; fehlende Manifestdateien und Integritätsprobleme werden als Fehler angezeigt.</p></section>';
    }
    echo '<section><h2>Auftragsübersicht</h2><p>'.array_sum($overview['counts']).' von '.SPLIT_JOB_LIMIT.' Aufträgen · maximal drei Versuche je Auftrag. Ein unterbrochener Auftrag wird nicht automatisch wiederholt.</p><ul>';
    foreach($labels as $status=>$label)echo '<li>'.h($label).': ' . (int)($overview['counts'][$status]??0).'</li>';
    echo '</ul>';
    if($overview['items']===[])echo '<p>Keine Aufträge vorhanden.</p>';
    foreach($overview['items'] as $row){
        $status=$row['status'];$attempt=(int)$row['attempt'];echo '<article class="cms-dashboard-card"><h3>'.h(splitJobKinds()[$row['kind']]??'Unbekannte Prüfung').'</h3><p><strong>'.h($labels[$status]??'Unbekannt').'</strong> · Versuch '.$attempt.' / '.SPLIT_JOB_MAX_ATTEMPTS.' · aktualisiert '.h(backgroundJobTime($row['updated_at'])).'</p>';
        if($status==='running'||$status==='interrupted')echo '<p>Lease bis '.h(backgroundJobTime($row['lease_until'])).'. Ein abgelaufener Worker kann den neuen Versuch nicht überschreiben.</p>';
        echo '<p>'.h($status==='interrupted'?splitJobCodes()['lease-expired']:backgroundJobResult($row)).'</p>'.backgroundResultHtml($row['result_json']);
        if($row['attempts']!==[]){echo '<details><summary>Versuchsverlauf</summary><ol>';foreach($row['attempts'] as $record){
            echo '<li>Versuch '.(int)$record['attempt'].' · '.h($labels[$record['status']]??'Unbekannt').' · '.h(backgroundJobTime($record['started_at'])).' bis '.h(backgroundJobTime($record['ended_at'])).' · '.h(backgroundJobResult($record)).backgroundResultHtml($record['result_json']).'</li>';}
            echo '</ol></details>';}
        if($overview['enabled']&&in_array($status,['failed','interrupted'],true)&&$attempt<SPLIT_JOB_MAX_ATTEMPTS)echo '<form method="post">'.backgroundJobHidden($row,'retry').'<button type="submit">Erneut einplanen</button></form>';
        if($status==='queued')echo '<form method="post">'.backgroundJobHidden($row,'cancel').'<button type="submit">Wartenden Auftrag abbrechen</button></form>';
        if(in_array($status,['succeeded','failed','cancelled'],true))echo '<details><summary>Verlauf bereinigen</summary><form method="post">'.backgroundJobHidden($row,'remove').'<label><input type="checkbox" name="confirm" value="1" required> Diesen abgeschlossenen Auftrag samt Versuchsverlauf aus der Warteschlange entfernen</label><button type="submit">Bestätigt bereinigen</button></form></details>';
        echo '</article>';
    }
    echo '<nav aria-label="Auftragsseiten">';if($page>1)echo '<a href="?page='.($page-1).'">Zurück</a> ';echo 'Seite '.$page.' von '.$overview['pages'];if($page<$overview['pages'])echo ' <a href="?page='.($page+1).'">Weiter</a>';echo '</nav></section>';
    splitHtmlEnd('',true);
}catch(Throwable $error){splitHttpError($error);}
