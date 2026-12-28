<?php
declare(strict_types=1);
require_once __DIR__.'/split-mail.php';
require_once __DIR__.'/split-mail-compose.php';

/** Only the existing local mailbox copy; no IMAP connection or inferred links by names/subjects. */
function splitMailThreadRows(PDO $db,array $config,?int $rightsId,array $receipt):array
{
    $predicates=[];$values=[$config['site_id'],splitIncomingMailboxKey($config)];
    $own=splitMailReplyId($receipt['message_id']??null);$parent=splitMailReplyId($receipt['in_reply_to']??null);
    if($rightsId!==null&&$rightsId>0){$predicates[]='rights_id=?';$values[]=$rightsId;}
    if($parent!==''){$predicates[]='message_id=?';$values[]=$parent;}
    if($own!==''){foreach(['in_reply_to','references_header'] as $field){$predicates[]='instr('.$field.',?)>0';$values[]=$own;}}
    if($predicates===[])return [];
    $query=$db->prepare("SELECT validity,uid,sender,subject,sent_date,imported_at,body,body_status,folder,rights_id,message_id,in_reply_to,references_header FROM mail_messages WHERE site_id=? AND mailbox_key=? AND status<>'discarded' AND folder<>'trash' AND (".implode(' OR ',$predicates).') ORDER BY imported_at,validity,uid LIMIT 100');
    $query->execute($values);$rows=[];
    foreach($query->fetchAll() as $row){
        $reason=null;
        if($rightsId!==null&&(int)$row['rights_id']===$rightsId)$reason='Rechtevorgang ausdrücklich zugeordnet';
        if($parent!==''&&$row['message_id']===$parent)$reason='Antwort auf diese Nachricht';
        if($own!==''){
            $references=preg_split('/\s+/',trim($row['in_reply_to'].' '.$row['references_header']))?:[];
            if(in_array($own,$references,true))$reason='Nachrichtenreferenz';
        }
        if($reason!==null){$row['reason']=$reason;$rows[]=$row;}
    }
    return $rows;
}
function splitRenderMailConversation(?int $rightsId,array $receipt):void
{
    echo '<section><h3>Gesprächsverlauf</h3>';
    if($rightsId!==null&&$rightsId>0){
        echo '<p>Ausgang in demselben Rechtevorgang: ';
        try{
            $outbox=splitMailDatabase(false);$links=[];
            foreach(['request','thanks'] as $kind){
                $key='rights:'.$rightsId.':'.$kind;
                if(($receipt['send_key']??'')===$key)continue;
                $other=splitMailReceipt($outbox,$key);
                if($other!==null)$links[]='<a href="admin-mail.php?rights='.$rightsId.'&amp;kind='.$kind.'">'.h(($kind==='request'?'Anfrage':'Dankesmail').' · '.splitMailStatusLabel($other['status']).' · '.$other['attempted_at']).'</a>';
            }
            echo $links===[]?'Kein weiterer protokollierter Ausgang.':implode(' · ',$links);
        }catch(Throwable){echo 'Nicht verfügbar.';}
        echo '</p>';
    }

    try{
        $root=splitRuntimeRoot();$config=splitIncomingConfig($root,splitSiteConfig()['site_id']);
        $db=$config===null?null:splitIncomingDatabase($root,false);
        $rows=$db===null?[]:splitMailThreadRows($db,$config,$rightsId,$receipt);
        echo '<p>Vorhandene lokale Posteingänge mit eindeutiger Nachrichtenreferenz oder manuell zugewiesenem Rechtevorgang. Keine automatische Ableitung aus Betreff, Namen oder E-Mail-Adresse.</p>';
        if($rows===[])echo '<p>Keine eindeutig zugeordneten Antworten oder Nachrichten im lokalen Posteingang.</p>';
        foreach($rows as $row){
            $url='admin-mail-inbox.php?'.http_build_query(['folder'=>$row['folder'],'validity'=>$row['validity'],'uid'=>$row['uid']]);
            echo '<details><summary>Eingang · '.h($row['subject']).' · '.h($row['sent_date']?:$row['imported_at']).'</summary><p>'.h($row['reason']).' · Von: '.h($row['sender']).'</p><p><a href="'.h($url).'">Originaleintrag im Posteingang öffnen</a></p>';
            if($row['body_status']!=='not_available')echo '<div class="cms-mail-message">'.h(mb_substr($row['body'],0,8000,'UTF-8')).'</div>';
            echo '</details>';
        }
    }catch(Throwable){echo '<p>Lokaler Gesprächsverlauf vorübergehend nicht verfügbar.</p>';}
    echo '</section>';
}
function splitRenderMailReceipt(array $receipt,?array $entry=null):void
{
    echo '<section><h2>Versandnachweis</h2><p role="status">'.h(splitMailStatusLabel($receipt['status'])).'. Kein erneuter Versand.</p><dl class="cms-mail-meta"><dt>Versandversuch (UTC)</dt><dd>'.h($receipt['attempted_at']).'</dd>';
    if(is_string($receipt['result_at']??null))echo '<dt>Ergebnis (UTC)</dt><dd>'.h($receipt['result_at']).'</dd>';
    if(is_string($receipt['recipient']??null)){
        echo '<dt>Tatsächlicher Empfänger</dt><dd>'.h($receipt['recipient']).'</dd><dt>Absender</dt><dd>'.h($receipt['sender']).'</dd><dt>Betreff</dt><dd>'.h($receipt['subject']).'</dd></dl><div class="cms-mail-message">'.h($receipt['body']).'</div>';
    }else{
        echo '<dt>Historischer Empfänger / Nachrichteninhalt</dt><dd>Im Altprotokoll nicht gespeichert.</dd>';
        if($entry!==null&&splitRightsRecipient($entry)!=='')echo '<dt>Aktuelle Kontaktadresse im Rechtevorgang (kein Versandnachweis)</dt><dd>'.h(splitRightsRecipient($entry)).'</dd>';
        echo '</dl>';
    }
    echo '<p>Die Annahme durch den Maildienst ist keine Zustellbestätigung oder Nutzungsfreigabe.</p></section>';
}
function splitRenderGlobalMailOutbox():void
{
    echo '<section><h2>Ausgang · gesendete Nachrichten und Versandversuche</h2>';
    try{
        $db=splitMailDatabase(false);if($db===null){echo '<p>Keine Versandversuche gespeichert.</p></section>';return;}
        $site=splitSiteConfig()['site_id'];$has=splitMailTableExists($db,'mail_outbound_messages');
        $page=filter_var($_GET['history_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]])?:1;
        $query=$db->prepare('SELECT count(*) FROM mail_attempts WHERE site_id=?');$query->execute([$site]);$total=(int)$query->fetchColumn();
        $pages=max(1,(int)ceil($total/25));$page=min($page,$pages);
        $sql='SELECT a.send_key,a.status,a.attempted_at,a.result_at'.($has?',m.recipient,m.subject':',NULL recipient,NULL subject')
            .' FROM mail_attempts a'.($has?' LEFT JOIN mail_outbound_messages m ON a.site_id=m.site_id AND a.send_key=m.send_key':'').' WHERE a.site_id=? ORDER BY a.attempted_at DESC,a.send_key LIMIT 25 OFFSET '.(($page-1)*25);
        $query=$db->prepare($sql);$query->execute([$site]);
        echo '<p>'.$total.' protokollierte Versuche. Kein automatischer Wiederholungsversand.</p><ul>';
        foreach($query->fetchAll() as $item){
            $key=$item['send_key'];$label='Testmail';$link='';
            if(preg_match('/\Arights:([1-9][0-9]*):(thanks|request)\z/D',$key,$m)){
                $label=($m[2]==='thanks'?'Dankesmail':'Rechteanfrage').' #'.$m[1];$link='admin-mail.php?rights='.$m[1].'&kind='.$m[2];
            }elseif(preg_match('/\Amessage:[a-f0-9]{32}\z/D',$key)){$label='E-Mail';$link='admin-mail.php?message_key='.rawurlencode($key);}
            if(is_string($item['subject']))$label.=' · '.$item['subject'];
            echo '<li><strong>'.h($label).'</strong> · '.h(splitMailStatusLabel($item['status'])).' · '.h($item['attempted_at']).' · '.h($item['recipient']??'Historischer Empfänger nicht gespeichert');
            if($link!=='')echo ' · <a href="'.h($link).'">Versandnachweis / Verlauf</a>';
            echo '</li>';
        }
        echo '</ul><nav aria-label="Versandprotokoll">Seite '.$page.' von '.$pages.' ';
        if($page>1)echo '<a href="admin-mail.php?history_page='.($page-1).'">Zurück</a> ';
        if($page<$pages)echo '<a href="admin-mail.php?history_page='.($page+1).'">Weiter</a>';
        echo '</nav>';
    }catch(Throwable){echo '<p role="alert">Versandprotokoll vorübergehend nicht verfügbar.</p>';}
    echo '</section>';
}
