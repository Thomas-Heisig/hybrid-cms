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
/** Validate each complete Message-ID token. Invalid IDs from imported messages are ignored. */
function splitMailThreadIds(mixed ...$headers): array
{
    $ids=[];
    foreach($headers as $header){
        if(!is_string($header))continue;
        foreach(preg_split('/\s+/',trim($header))?:[] as $part){
            try{$id=splitMailReplyId($part);if($id!=='')$ids[$id]=true;}catch(InvalidArgumentException){}
        }
    }
    return array_keys($ids);
}
function splitMailAttemptKeyValid(string $key): bool
{
    return preg_match('/\A(?:rights:[1-9][0-9]*:(?:request|thanks)|message:[a-f0-9]{32}|test:[a-f0-9]{64})\z/D',$key)===1;
}
function splitMailRightsIdForKey(string $key): ?int
{
    return preg_match('/\Arights:([1-9][0-9]*):(?:request|thanks)\z/D',$key,$m)?(int)$m[1]:null;
}
function splitMailOutboxLink(string $filter='',int $page=1,string $key=''):string
{
    $query=['history_status'=>$filter,'history_page'=>$page];
    if($key!=='')$query['attempt_key']=$key;
    return splitMailAccountUrl('admin-mail.php?'.http_build_query($query,'','&',PHP_QUERY_RFC3986));
}

/** Traverse only explicit rights IDs and exact complete Message-ID / In-Reply-To / References tokens.
 * A bounded local walk; never contact IMAP, infer from address/subject, or fetch remote HTML. */
function splitMailConversationRows(?PDO $outbox,?PDO $inbox,?array $config,?int $rightsId,array $seed,bool $incomingSeed=false):array
{
    $site=splitSiteConfig()['site_id'];$incoming=[];$outgoing=[];$ids=[];
    $pending=splitMailThreadIds($seed['message_id']??null,$seed['in_reply_to']??null,$seed['references_header']??null);
    if($incomingSeed){
        if($config!==null&&($seed['folder']??'')!=='trash'&&($seed['status']??'')!=='discarded')
            $incoming[$seed['validity'].':'.$seed['uid']]=$seed;
    }elseif(isset($seed['send_key']))$outgoing[$seed['send_key']]=$seed;
    if($outbox!==null&&$rightsId!==null&&$rightsId>0){
        foreach(['request','thanks'] as $kind){
            $row=splitMailReceipt($outbox,'rights:'.$rightsId.':'.$kind);
            if($row!==null){$outgoing[$row['send_key']]=$row;array_push($pending,...splitMailThreadIds($row['message_id'],$row['in_reply_to']));}
        }
    }
    $mailbox=$config!==null?splitIncomingMailboxKey($config):null;
    $addIncoming=static function(array $row) use (&$incoming,&$pending):void{
        $key=$row['validity'].':'.$row['uid'];
        if(isset($incoming[$key])||count($incoming)>=100)return;
        $incoming[$key]=$row;array_push($pending,...splitMailThreadIds($row['message_id'],$row['in_reply_to'],$row['references_header']));
    };
    if($inbox!==null&&$mailbox!==null&&$rightsId!==null&&$rightsId>0){
        $q=$inbox->prepare("SELECT * FROM mail_messages WHERE site_id=? AND mailbox_key=? AND status<>'discarded' AND folder<>'trash' AND rights_id=? ORDER BY imported_at,validity,uid LIMIT 100");
        $q->execute([$site,$mailbox,$rightsId]);foreach($q->fetchAll() as $row)$addIncoming($row);
    }
    $hasRefs=$outbox!==null&&splitMailTableExists($outbox,'mail_outbound_references');
    // Limit traversal cost and result size; repeated or malformed reference tokens cannot loop.
    for($i=0;$i<count($pending)&&count($ids)<100;$i++){
        $id=$pending[$i];if(isset($ids[$id]))continue;$ids[$id]=true;
        if($inbox!==null&&$mailbox!==null&&count($incoming)<100){
            $q=$inbox->prepare("SELECT * FROM mail_messages WHERE site_id=? AND mailbox_key=? AND status<>'discarded' AND folder<>'trash' AND (message_id=? OR in_reply_to=? OR instr(references_header,?)>0) ORDER BY imported_at,validity,uid LIMIT 150");
            $q->execute([$site,$mailbox,$id,$id,$id]);
            foreach($q->fetchAll() as $row){
                if(in_array($id,splitMailThreadIds($row['message_id'],$row['in_reply_to'],$row['references_header']),true))$addIncoming($row);
            }
        }
        if($hasRefs&&count($outgoing)<100){
            $q=$outbox->prepare('SELECT send_key FROM mail_outbound_references WHERE site_id=? AND (message_id=? OR in_reply_to=?) ORDER BY send_key LIMIT 100');
            $q->execute([$site,$id,$id]);
            foreach($q->fetchAll(PDO::FETCH_COLUMN) as $key){
                if(isset($outgoing[$key])||count($outgoing)>=100)continue;
                $row=splitMailReceipt($outbox,$key);if($row===null)continue;
                $outgoing[$key]=$row;array_push($pending,...splitMailThreadIds($row['message_id'],$row['in_reply_to']));
            }
        }
    }
    $rows=[];
    foreach($incoming as $row){
        $date=$row['sent_date']?:$row['imported_at'];$time=strtotime($date);
        if($time===false){$date=$row['imported_at'];$time=strtotime($date);}
        $rows[]=['direction'=>'in','time'=>$time===false?0:$time,'date'=>$date,'row'=>$row];
    }
    foreach($outgoing as $row){
        $date=$row['attempted_at'];$time=strtotime($date);
        $rows[]=['direction'=>'out','time'=>$time===false?0:$time,'date'=>$date,'row'=>$row];
    }
    usort($rows,static fn(array $a,array $b):int=>($a['time']<=>$b['time'])?:strcmp($a['direction'],$b['direction']));
    return $rows;
}
function splitRenderMailConversation(?int $rightsId,array $receipt,bool $incomingSeed=false):void
{
    echo '<section class="cms-mail-conversation" id="mail-conversation"><h3>Gesprächsverlauf</h3>';
    try{
        $root=splitRuntimeRoot();$config=splitIncomingConfig($root,splitSiteConfig()['site_id']);
        $db=$config===null?null:splitIncomingDatabase($root,false);
        $rows=splitMailConversationRows(splitMailDatabase(false),$db,$config,$rightsId,$receipt,$incomingSeed);
        echo '<p><small>Chronologisch · Nur eindeutig referenzierte oder demselben Rechtevorgang ausdrücklich zugeordnete Nachrichten. Keine Zuordnung anhand von Betreff, Namen oder Adresse. Bis zu 100 Nachrichten je Richtung.</small></p>';
        if($rows===[])echo '<p>Keine eindeutig zugeordneten Nachrichten im lokalen Verlauf.</p>';
        echo '<ol class="cms-mail-chat">';
        foreach($rows as $item){
            $row=$item['row'];$incoming=$item['direction']==='in';
            $selected=$incomingSeed&&$incoming&&$row['uid']===$receipt['uid']&&$row['validity']===$receipt['validity']
                || !$incomingSeed&&!$incoming&&$row['send_key']===$receipt['send_key'];
            echo '<li class="cms-mail-chat-row cms-mail-chat-'.($incoming?'incoming':'outgoing').'"><article class="cms-mail-chat-bubble"'.($selected?' aria-current="true"':'').'><header><strong>'.($incoming?'Eingang':'Ausgang').' · '.h((string)($row['subject']??'Ohne gespeicherten Betreff')).'</strong><small>'.h($item['date']).($selected?' · Ausgewählt':'').'</small></header>';
            if($incoming){
                echo '<p>Von: '.h($row['sender']).'</p>';
                $url=splitMailAccountUrl('admin-mail-inbox.php?'.http_build_query(['folder'=>$row['folder'],'validity'=>$row['validity'],'uid'=>$row['uid']]));
                $reply=splitMailAccountUrl('admin-mail-compose.php?'.http_build_query(['validity'=>$row['validity'],'uid'=>$row['uid']]));
                $body=$row['body_status']!=='not_available'?(string)$row['body']:'';
                echo '<div class="cms-mail-message">'.h($body!==''?mb_substr($body,0,8000,'UTF-8'):'Keine Textvorschau vorhanden.').'</div>';
                if(mb_strlen($body,'UTF-8')>8000||$row['body_status']==='truncated')echo '<small>Textvorschau gekürzt.</small>';
                echo '<p><a href="'.h($url).'">Original öffnen</a> · <a href="'.h($reply).'">Antworten</a></p>';
            }else{
                echo '<p>'.h(splitMailStatusLabel($row['status'])).' · An: '.h($row['recipient']??'Historischer Empfänger nicht gespeichert').'</p>';
                $body=$row['body'];echo '<div class="cms-mail-message">'.h(is_string($body)?mb_substr($body,0,8000,'UTF-8'):'Historischer Nachrichtentext nicht gespeichert.').'</div>';
                if(is_string($body)&&mb_strlen($body,'UTF-8')>8000)echo '<small>Textvorschau gekürzt.</small>';
                echo '<p><a href="'.h(splitMailOutboxLink(key:$row['send_key'])).'">Versandnachweis öffnen</a></p>';
            }
            echo '</article></li>';
        }
        echo '</ol>';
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
function splitMailOutboxList(?PDO $db,string $filter,int $page):array
{
    if(!in_array($filter,['','accepted','rejected','indeterminate'],true))$filter='';
    if($db===null)return ['items'=>[],'total'=>0,'page'=>1,'pages'=>1,'filter'=>$filter];
    $site=splitSiteConfig()['site_id'];$has=splitMailTableExists($db,'mail_outbound_messages');
    $where=' WHERE a.site_id=?';$values=[$site];
    if($filter!==''){$where.=' AND a.status=?';$values[]=$filter;}
    $query=$db->prepare('SELECT count(*) FROM mail_attempts a'.$where);$query->execute($values);$total=(int)$query->fetchColumn();
    $pages=max(1,(int)ceil($total/25));$page=min(max(1,$page),$pages);
    $sql='SELECT a.send_key,a.status,a.attempted_at,a.result_at'.($has?',m.recipient,m.subject,substr(m.body,1,160) snippet':',NULL recipient,NULL subject,NULL snippet')
        .' FROM mail_attempts a'.($has?' LEFT JOIN mail_outbound_messages m ON a.site_id=m.site_id AND a.send_key=m.send_key':'').$where.' ORDER BY a.attempted_at DESC,a.send_key LIMIT 25 OFFSET '.(($page-1)*25);
    $query=$db->prepare($sql);$query->execute($values);
    return ['items'=>$query->fetchAll(),'total'=>$total,'page'=>$page,'pages'=>$pages,'filter'=>$filter];
}
function splitMailOutboxLabel(string $key):string
{
    if(preg_match('/\Arights:([1-9][0-9]*):(thanks|request)\z/D',$key,$m))return ($m[2]==='thanks'?'Dankesmail':'Rechteanfrage').' #'.$m[1];
    return str_starts_with($key,'message:')?'E-Mail':'Testmail';
}
function splitRenderGlobalMailOutbox(?array $list=null,?array $receipt=null):void
{
    try{
        if($list===null){
            $filter=is_string($_GET['history_status']??null)?$_GET['history_status']:'';
            $page=filter_var($_GET['history_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]])?:1;
            $list=splitMailOutboxList(splitMailDatabase(false),$filter,$page);
        }
        echo '<div><h2>Versandversuche ('.$list['total'].')</h2><nav class="cms-tabs cms-page-tabs" aria-label="Versandstatus">';
        foreach([''=>'Alle','accepted'=>'Angenommen','rejected'=>'Abgelehnt','indeterminate'=>'Unklar'] as $key=>$label)
            echo '<a href="'.h(splitMailOutboxLink($key)).'"'.($list['filter']===$key?' aria-current="page"':'').'>'.$label.'</a>';
        echo '</nav><ul class="cms-mail-list">';
        foreach($list['items'] as $item){
            $key=$item['send_key'];if(!splitMailAttemptKeyValid($key))continue;
            $active=($receipt['send_key']??null)===$key;
            $label=splitMailOutboxLabel($key);
            echo '<li><a href="'.h(splitMailOutboxLink($list['filter'],$list['page'],$key)).'"'.($active?' aria-current="true"':'').'><strong>'.h($item['subject']??$label).'</strong><span>'.h($item['recipient']??'Historischer Empfänger nicht gespeichert').'</span><small>'.h($item['attempted_at']).' · '.h(splitMailStatusLabel($item['status'])).'</small><span class="cms-mail-snippet">'.h($label.' · '.mb_strimwidth(preg_replace('/\s+/u',' ',(string)$item['snippet'])??'',0,100,'…','UTF-8')).'</span><small>Versandnachweis / Verlauf</small></a></li>';
        }
        if($list['items']===[])echo '<li><p>Keine Nachrichten in dieser Auswahl.</p></li>';
        echo '</ul><nav aria-label="Versandprotokoll">Seite '.$list['page'].' von '.$list['pages'].' ';
        if($list['page']>1)echo '<a href="'.h(splitMailOutboxLink($list['filter'],$list['page']-1)).'">Zurück</a> ';
        if($list['page']<$list['pages'])echo '<a href="'.h(splitMailOutboxLink($list['filter'],$list['page']+1)).'">Weiter</a>';
        echo '</nav></div>';
    }catch(Throwable){echo '<div><p role="alert">Versandprotokoll vorübergehend nicht verfügbar.</p></div>';}
}
