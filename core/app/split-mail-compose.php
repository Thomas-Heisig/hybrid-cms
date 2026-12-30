<?php
declare(strict_types=1);
require_once __DIR__.'/split-mail.php';
require_once __DIR__.'/split-mail-inbox.php';
require_once __DIR__.'/split-mail-signature.php';
function splitMailComposeReady(array $config): bool {
    splitMailAccountAssert($config);
    return !empty($config['enabled']) && !empty($config['verified_delivery']) && (splitMailStatus(splitMailDatabase(false),splitMailTestKey($config))['status']??'')==='accepted';
}
function splitMailReplyAddress(string $address): string {
    $address=trim($address);
    if(preg_match('/\A[^<>\r\n]*<([^<>\r\n]+)>\z/D',$address,$m))$address=$m[1];
    try{return splitMailAddress($address);}catch(InvalidArgumentException){return '';}
}
function splitMailComposeDraft(array $config,array $input,string $nonce): array {
    splitMailAccountAssert($config);
    if(!preg_match('/\A[a-f0-9]{32}\z/D',$nonce))throw new InvalidArgumentException('Entwurf ungültig.');
    $reply=$input['in_reply_to']??'';
    if(!is_string($reply)||($reply!==''&&!preg_match('/\A<[a-zA-Z0-9.!#$%&+\/=?^_|~@-]{1,253}>\z/D',$reply)))throw new InvalidArgumentException('Ungültige Nachrichtenreferenz.');
    $format=$input['format']??'plain';if(!in_array($format,['plain','paper'],true))throw new InvalidArgumentException('Ungültiges Nachrichtenformat.');
    $include=$input['include_signature']??'0';if(!in_array($include,['0','1'],true))throw new InvalidArgumentException('Signaturwahl ungültig.');
    $message=splitMailText($input['message_body']??$input['body']??null,20000);
    $quote=$input['quoted_body']??'';if(!is_string($quote))throw new InvalidArgumentException('Ungültiger Antworttext.');
    if($quote!=='')$quote=splitMailText($quote,12000);
    $signature=$include==='1'?splitMailSignatureText(splitMailSignatureSettings()):'';
    $body=splitMailText($message.($signature===''?'':"\n\n".$signature).($quote===''?'':"\n\n".$quote),20000);
    $draft=['key'=>'message:'.$nonce,'kind'=>'message','id'=>0,'from'=>splitMailAddress($config['from']),'to'=>splitMailAddress($input['to']??null),'subject'=>splitMailText($input['subject']??null,500,true),'body'=>$body,'message_body'=>$message,'quoted_body'=>$quote,'include_signature'=>$include,'signature_text'=>$signature,'format'=>$format,'in_reply_to'=>$reply,'config_key'=>splitMailTestKey($config)];    if (($config['schema']??1)===2) $draft['provider']=splitMailProviderFingerprint($config);
    $draft=splitMailAccountFields($draft,splitRuntimeRoot());$draft['review_hash']=hash('sha256',json_encode($draft,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));return $draft;
}
function splitMailComposeSend(array $draft,string $reviewHash,string $actorId,?callable $transport=null):string {
    splitMailAccountAssert($draft);
    $cms=splitCmsDatabase();$site=splitSiteConfig()['site_id'];splitAssertAdminActor($cms,$site,$actorId);
    $config=splitMailConfig();
    if($config===null||!splitMailComposeReady($config))throw new InvalidArgumentException('Zuerst den Zustelltest bestätigen.');
    $current=splitMailComposeDraft($config,$draft,substr($draft['key'],8));
    if(!hash_equals($current['review_hash'],$reviewHash)||!hash_equals($current['review_hash'],$draft['review_hash']))throw new InvalidArgumentException('Nachricht oder Versandkonto hat sich geändert. Bitte nochmals prüfen.');
    $current['message_id']=splitMailMessageId($current);
    $db=splitMailDatabase(true);if($db===null)throw new RuntimeException('Versandprotokoll fehlt.');
    $db->exec('BEGIN IMMEDIATE');
    try{
        if(splitMailStatus($db,$current['key'])!==null)throw new InvalidArgumentException('Dieser Entwurf wurde bereits versendet oder versucht.');
        $now=gmdate('Y-m-d\TH:i:s\Z');
        $db->prepare("INSERT INTO mail_attempts VALUES (?,?,?,?,'indeterminate',?,NULL)")->execute([$site,$current['key'],$actorId,$reviewHash,$now]);
        splitMailStoreSnapshot($db,$site,$current);
        splitRecordAudit($cms,$site,$actorId,splitMailAccountSendAction('mail.send_requested'),'mail_message',substr($current['key'],8),splitMailAccountAudit(['kind'=>'message']),$now);$db->exec('COMMIT');
    }catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    try{$accepted=($transport??'splitMailTransport')($current)===true;}catch(Throwable){return 'indeterminate';}
    $status=$accepted?'accepted':'rejected';$now=gmdate('Y-m-d\TH:i:s\Z');
    $db->prepare('UPDATE mail_attempts SET status=?,result_at=? WHERE site_id=? AND send_key=?')->execute([$status,$now,$site,$current['key']]);
    splitRecordAudit($cms,$site,$actorId,splitMailAccountSendAction('mail.send_'.$status),'mail_message',substr($current['key'],8),splitMailAccountAudit(['kind'=>'message']),$now);return $status;
}
function splitMailStatusLabel(string $status):string {
    return match($status){'accepted'=>'Vom Maildienst angenommen (keine Zustellbestätigung)','rejected'=>'Nicht angenommen',default=>'Versandstatus unklar'};
}
function splitRenderMailHistory():void {
    echo '<section><h2>Versandprotokoll</h2>';
    try{
        $db=splitMailDatabase(false);if($db===null){echo '<p>Keine Versandversuche gespeichert.</p></section>';return;}
        $exists=(bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='mail_outbound_messages'")->fetchColumn();
        $page=filter_var($_GET['history_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]])?:1;
        $site=splitSiteConfig()['site_id'];$q=$db->prepare('SELECT count(*) FROM mail_attempts WHERE site_id=?');$q->execute([$site]);$total=(int)$q->fetchColumn();
        $pages=max(1,(int)ceil($total/25));$page=min($page,$pages);
        $sql='SELECT a.send_key,a.status,a.attempted_at'.($exists?',m.recipient,m.subject,m.body,m.sender': '').' FROM mail_attempts a'
          .($exists?' LEFT JOIN mail_outbound_messages m ON a.site_id=m.site_id AND a.send_key=m.send_key':'').' WHERE a.site_id=? ORDER BY a.attempted_at DESC,a.send_key LIMIT 25 OFFSET '.(($page-1)*25);
        $q=$db->prepare($sql);$q->execute([$site]);echo '<p>'.$total.' protokollierte Versuche. Kein automatischer Wiederholungsversand.</p>';
        foreach($q->fetchAll() as $item){
            $key=$item['send_key'];$label='Testmail';$link='';
            if(preg_match('/\Arights:([1-9][0-9]*):(thanks|request)\z/D',$key,$m)){
                $label=($m[2]==='thanks'?'Dankesmail':'Rechteanfrage').' #'.$m[1];$link='<a href="'.h(splitMailAccountUrl('admin-mail.php?rights='.$m[1].'&kind='.$m[2])).'">Vorgang öffnen</a>';
            }elseif(str_starts_with($key,'message:'))$label=(string)($item['subject']??'Nachricht');
            echo '<details><summary>'.h($label).' · '.h(splitMailStatusLabel($item['status'])).' · '.h($item['attempted_at']).'</summary>'.$link;
            if(is_string($item['body']??null))echo '<dl class="cms-mail-meta"><dt>Von</dt><dd>'.h($item['sender']).'</dd><dt>An</dt><dd>'.h($item['recipient']).'</dd></dl><div class="cms-mail-message">'.h($item['body']).'</div>';
            echo '</details>';
        }
        echo '<nav aria-label="Versandprotokoll">Seite '.$page.' von '.$pages.' ';
        if($page>1)echo '<a href="'.h(splitMailAccountUrl('admin-mail.php?history_page='.($page-1))).'">Zurück</a> ';
        if($page<$pages)echo '<a href="'.h(splitMailAccountUrl('admin-mail.php?history_page='.($page+1))).'">Weiter</a>';
        echo '</nav>';
    }catch(Throwable){echo '<p role="alert">Versandprotokoll vorübergehend nicht verfügbar.</p>';}
    echo '</section>';
}
