<?php
declare(strict_types=1);
$project=dirname(__DIR__); $root=sys_get_temp_dir().'/cms-mail-fixture-'.bin2hex(random_bytes(6));
function mailExpect(bool $ok,string $why): void {if(!$ok)throw new RuntimeException($why);}
function mailReject(callable $fn):void {try{$fn();}catch(InvalidArgumentException|SplitRuntimeException){return;}throw new RuntimeException('Unexpected acceptance');}
function mailCommand(array $cmd):void {$p=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);mailExpect(proc_close($p)===0,$out.$err);}
function mailRemove(string $path):void {if(is_dir($path)&&!is_link($path)){foreach(new FilesystemIterator($path) as $entry)mailRemove($entry->getPathname());rmdir($path);}else unlink($path);}
mkdir($root.'/private/state',0700,true);mkdir($root.'/content-data/site-config',0700,true);
try {
    file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>'mail-test','site_key'=>'mail-test','site_name'=>'Mail Test','language'=>'de','public_base_url'=>'https://www.example.test/']));
    mailCommand([PHP_BINARY,$project.'/core/bin/initialize-split-databases.php',$root]);
    putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
    mailCommand([PHP_BINARY,$project.'/core/bin/initialize-site.php']);mailCommand([PHP_BINARY,$project.'/core/bin/bootstrap-admin.php','mail-admin','Mail Admin']);
    require_once $project.'/core/app/split-mail.php';
    $cms=splitCmsDatabase();$actor=(string)$cms->query('SELECT user_id FROM cms_users LIMIT 1')->fetchColumn();
    mailExpect(splitMailConfig()===null,'Missing config must disable');
    foreach(["x@example.test\r\nBcc: other@example.test",'x@example.test,other@example.test','-f@example.test','Display <x@example.test>'] as $bad)mailReject(fn()=>splitMailAddress($bad));
    $config=['schema'=>1,'transport'=>'php_mail','enabled'=>true,'verified_delivery'=>false,'from'=>'redaktion@example.test','test_recipient'=>'probe@another.test'];
    $path=$root.'/private/state/mail-config.json';file_put_contents($path,json_encode($config));
    $base=['id'=>1,'media_id'=>0,'status'=>'pending','created_at'=>'2024-01-01','updated_at'=>'2024-01-01','subject'=>'Testbild','owner'=>'Test','request_type'=>'Nutzung','source_url'=>'https://example.test/','article_slug'=>'','confirmation'=>'','confirmation_date'=>'','scope'=>'','notes'=>'','contact_reference'=>'person@another.test','request_draft'=>'Darf ich das Bild nutzen?'];
    $grant=array_replace($base,['id'=>2,'status'=>'confirmed','confirmation'=>'Schriftlich','confirmation_date'=>'2024-01-02','scope'=>'Website']);
    $articleId=splitCreateDraft('Beitrag','beitrag','','Text',$actor); splitPublishDraft($articleId,$actor,1);
    $grant['linked_content_id']=$articleId;
    $grant['thanks_subject']='Approved subject';
    $grant['thanks_draft']="Approved exact text\nhttps://www.example.test/index.php?seite=beitrag\nRegards";
    $rightsPath=$root.'/private/state/rights-requests.json';file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>3,'requests'=>[$base,$grant]]));
    mailReject(fn()=>splitMailDraft(splitMailConfig(),1,'request'));
    $test=splitMailDraft(splitMailConfig(),0,'test');$calls=0;
    $fake=function(array $draft)use(&$calls):bool{$calls++;mailExpect(isset($draft['from'],$draft['to'],$draft['body']),'Incomplete draft');return true;};
    mailExpect(splitMailSend(0,'test',$test['review_hash'],$actor,$fake)==='accepted','Fake test acceptance');
    mailReject(fn()=>splitMailSend(0,'test',$test['review_hash'],$actor,$fake));mailExpect($calls===1,'Duplicate test');
    $config['verified_delivery']=true;file_put_contents($path,json_encode($config));
    $req=splitMailDraft(splitMailConfig(),1,'request');mailExpect($req['body']===$base['request_draft'],'Request body modified');mailReject(fn()=>splitMailSend(1,'request',str_repeat('0',64),$actor,$fake));
    mailReject(fn()=>splitMailSend(1,'request',$req['review_hash'],str_repeat('0',32),$fake));
    mailExpect(splitMailSend(1,'request',$req['review_hash'],$actor,$fake)==='accepted','Fake rights request acceptance');
    require_once $project.'/core/app/split-mail-history.php';
    $receipt=splitMailReceipt(splitMailDatabase(false),'rights:1:request');
    mailExpect($receipt['status']==='accepted'&&$receipt['recipient']===$req['to']&&$receipt['subject']===$req['subject']&&$receipt['body']===$req['body']&&$receipt['result_at']!==null&&splitMailReplyId($receipt['message_id'])!=='','Persistent actual send snapshot');
    $requested=array_replace($base,['status'=>'requested','request_sent_date'=>'2024-01-03','email_address'=>'changed@another.test']);
    file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>3,'requests'=>[$requested,$grant]]));
    $view=splitMailRightsView(1,'request');mailExpect(!$view['can_prepare']&&$view['receipt']['recipient']===$req['to'],'Post-send status/recipient independent of current request');
    ob_start();splitRenderMailReceipt($view['receipt'],$view['entry']);$html=ob_get_clean();
    mailExpect(str_contains($html,'Tatsächlicher Empfänger')&&str_contains($html,$req['to'])&&!str_contains($html,'changed@another.test')&&!str_contains($html,'Jetzt senden'),'Receipt UI must neither reconstruct nor offer resend');
    // Simulate older accepted transport where the snapshot was not stored. ONLY synthetic fixture data is changed.
    $outbox=splitMailDatabase(false);
    $outbox->exec("DELETE FROM mail_outbound_messages WHERE send_key='rights:1:request'; DELETE FROM mail_outbound_references WHERE send_key='rights:1:request'");
    $view=splitMailRightsView(1,'request');mailExpect(!$view['can_prepare']&&$view['receipt']['recipient']===null,'Legacy receipt remains available');
    ob_start();splitRenderMailReceipt($view['receipt'],$view['entry']);$html=ob_get_clean();
    mailExpect(str_contains($html,'Altprotokoll nicht gespeichert')&&str_contains($html,'kein Versandnachweis'),'Legacy recipient clearly distinguished');
    mailReject(fn()=>splitMailBackfillReviewedSnapshot(1,'request',array_replace($req,['to'=>'invented@another.test']),$actor));
    mailReject(fn()=>splitMailBackfillReviewedSnapshot(1,'request',$req,str_repeat('0',32)));
    splitMailBackfillReviewedSnapshot(1,'request',$req,$actor);
    $historic=splitMailReceipt($outbox,'rights:1:request');mailExpect($historic['recipient']===$req['to']&&$historic['message_id']==='','Hash-backed historical snapshot without invented ID');
    mailReject(fn()=>splitMailBackfillReviewedSnapshot(1,'request',$req,$actor));
    ob_start();splitRenderGlobalMailOutbox();$html=ob_get_clean();
    mailExpect(str_contains($html,'Rechteanfrage #1')&&str_contains($html,$req['to'])&&str_contains($html,'Gespräch')===false&&str_contains($html,'Versandnachweis / Verlauf'),'Outgoing global list');
    // Exact local thread; manual rights association and a genuine Message-ID match only.
    $inConfig=splitIncomingSaveConfig($root,'mail-test','imap.example.test','fixture@example.test');
    $inbox=splitIncomingDatabase($root,true);$mailbox=splitIncomingMailboxKey($inConfig);
    $stmt=$inbox->prepare("INSERT INTO mail_messages (site_id,mailbox_key,validity,uid,imported_at,sender,subject,sent_date,message_id,body,body_status,rights_id,in_reply_to,references_header,folder) VALUES (?,?,?,?,?,?,?,?,?,?,'plain',?,?,?,'inbox')");
    foreach([
        ['mail-test',$mailbox,1,1,'2026-01-01','fixture@example.test','Manually linked','2026-01-01','<m1@example.test>','Body',1,'',''],
        ['mail-test',$mailbox,1,2,'2026-01-02','fixture@example.test','Exact reply','2026-01-02','<m2@example.test>','Body',null,'',$receipt['message_id']],
        ['mail-test',$mailbox,1,3,'2026-01-03','fixture@example.test','Unrelated','2026-01-03','<m3@example.test>','Body',null,'','<x'.substr($receipt['message_id'],1)],
        ['other-site',$mailbox,1,4,'2026-01-04','fixture@example.test','Foreign site','2026-01-04','<m4@example.test>','Body',1,'',$receipt['message_id']],
    ] as $values)$stmt->execute($values);
    $thread=splitMailThreadRows($inbox,$inConfig,1,$receipt);
    mailExpect(array_map(static fn(array $r)=>(int)$r['uid'],$thread)===[1,2],'Only explicit rights and exact Message-ID match');
    // A reply to a locally imported incoming message, with exact IDs and no inferred address/subject.
    $messageKey='message:'.str_repeat('d',32);
    $outbox->prepare("INSERT INTO mail_attempts VALUES (?,?,?,?,'accepted',?,?)")->execute(['mail-test',$messageKey,$actor,str_repeat('e',64),'2026-01-03T00:00:00Z','2026-01-03T00:00:01Z']);
    splitMailStoreSnapshot($outbox,'mail-test',['key'=>$messageKey,'to'=>'reply@example.test','from'=>'redaktion@example.test','subject'=>'Reply','body'=>'Reply body','message_id'=>'<out2@example.test>','in_reply_to'=>'<m2@example.test>']);
    $stmt->execute(['mail-test',$mailbox,1,5,'2026-01-04','fixture@example.test','Follow up','2026-01-04','<m5@example.test>','Follow up',null,'<out2@example.test>','<m2@example.test>']);
    $stmt->execute(['mail-test',$mailbox,1,6,'2026-01-05','fixture@example.test','Follow up','2026-01-05','<m6@example.test>','False positive',null,'','<xout2@example.test>']);
    $stmt->execute(['mail-test',$mailbox,1,7,'2026-01-06','fixture@example.test','Deleted reply','2026-01-06','<m7@example.test>','Hidden',1,'<out2@example.test>','']);
    $inbox->exec("UPDATE mail_messages SET folder='trash' WHERE site_id='mail-test' AND uid=7");
    $rows=splitMailConversationRows($outbox,$inbox,$inConfig,1,$receipt);
    $incomingIds=[];$outgoingKeys=[];$times=array_column($rows,'time');$ordered=$times;sort($ordered);
    foreach($rows as $item){if($item['direction']==='in')$incomingIds[]=(int)$item['row']['uid'];else $outgoingKeys[]=$item['row']['send_key'];}
    sort($incomingIds);
    mailExpect($times===$ordered&&$incomingIds===[1,2,5]&&in_array($messageKey,$outgoingKeys,true),'Chronological conversation and transitive exact references');
    $inSeed=$inbox->query("SELECT * FROM mail_messages WHERE site_id='mail-test' AND uid=5")->fetch();
    $fromInbox=splitMailConversationRows($outbox,$inbox,$inConfig,null,$inSeed,true);
    mailExpect(in_array($messageKey,array_map(static fn(array $item)=>$item['row']['send_key']??null,$fromInbox),true),'Inbox can show actual outgoing reply');
    $list=splitMailOutboxList($outbox,'accepted',999);
    mailExpect($list['page']===1&&$list['total']===3&&count($list['items'])===3,'Outbox filter and pagination');
    ob_start();splitRenderMailConversation(1,$receipt);$chat=ob_get_clean();
    mailExpect(str_contains($chat,'cms-mail-chat-incoming')&&str_contains($chat,'cms-mail-chat-outgoing')&&str_contains($chat,'Antworten')&&!str_contains($chat,'False positive')&&!str_contains($chat,'Hidden'),'Chat UI labels and reply link, private exclusions');
    $inbox=null;$stmt=null;$outbox=null;
    file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>3,'requests'=>[$base,$grant]]));
    $badGrant=array_replace($grant,['thanks_draft'=>'No published link']);
    file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>3,'requests'=>[$base,$badGrant]]));
    mailReject(fn()=>splitMailDraft(splitMailConfig(),2,'thanks'));
    file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>3,'requests'=>[$base,$grant]]));
    $thanks=splitMailDraft(splitMailConfig(),2,'thanks');mailExpect($thanks['body']===$grant['thanks_draft'] && $thanks['subject']===$grant['thanks_subject'],'Approved draft modified');
    mailExpect(splitMailSend(2,'thanks',$thanks['review_hash'],$actor,$fake)==='accepted','Fake thank-you acceptance');
    $grant['notes']='Edited';file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>3,'requests'=>[$base,$grant]]));
    $thanks=splitMailDraft(splitMailConfig(),2,'thanks');mailReject(fn()=>splitMailSend(2,'thanks',$thanks['review_hash'],$actor,$fake));
    mailExpect($calls===3,'Duplicate after grant edit');
    $third=array_replace($base,['id'=>3]);$fourth=array_replace($base,['id'=>4]);
    file_put_contents($rightsPath,json_encode(['schema'=>1,'next_id'=>5,'requests'=>[$base,$grant,$third,$fourth]]));
    $d=splitMailDraft(splitMailConfig(),3,'request');mailExpect(splitMailSend(3,'request',$d['review_hash'],$actor,fn()=>false)==='rejected','Rejected state');
    mailReject(fn()=>splitMailSend(3,'request',$d['review_hash'],$actor,$fake));
    $d=splitMailDraft(splitMailConfig(),4,'request');mailExpect(splitMailSend(4,'request',$d['review_hash'],$actor,fn()=>throw new RuntimeException('fixture crash'))==='indeterminate','Indeterminate state');
    mailReject(fn()=>splitMailSend(4,'request',$d['review_hash'],$actor,$fake));
    // Provider-specific SMTP configuration, separately encrypted credentials and verified test proof.
    $secretDir=$root.'-mail-secrets';putenv('CMS_MAIL_SECRET_DIR='.$secretDir);
    $legacy=splitMailConfig();$legacyKey=splitMailTestKey($legacy);
    $smtpInput=['transport'=>'smtp','enabled'=>true,'from'=>$config['from'],'test_recipient'=>$config['test_recipient'],'host'=>'smtp.example.test','port'=>587,'username'=>'mail-account'];
    $smtp=splitMailSaveConfig($smtpInput);mailExpect($smtp['schema']===2&&$smtp['transport']==='smtp'&&!$smtp['verified_delivery']&&splitMailTestKey($smtp)!==$legacyKey,'SMTP provider configuration and test-key isolation');
    mailReject(fn()=>splitMailSaveConfig(array_replace($smtpInput,['port'=>25])));
    $oldKey=splitMailTestKey($smtp);splitMailStoreSmtpPassword($root,$smtp,'Fixture SMTP secret');$smtp=splitMailConfig();
    mailExpect(splitMailSmtpPassword($root,$smtp)==='Fixture SMTP secret'&&splitMailTestKey($smtp)!==$oldKey&&!$smtp['verified_delivery'],'Password storage and test reset');
    mailExpect(!str_contains(file_get_contents($secretDir.'/outgoing.enc'),'Fixture SMTP secret')&&!is_file($root.'/private/state/outgoing.key'),'SMTP secret not stored in instance/plaintext');
    mailReject(fn()=>splitMailSetDeliveryVerified($smtp,true));
    $smtpTest=splitMailDraft($smtp,0,'test');mailExpect(isset($smtpTest['provider'])&&$smtpTest['provider']===splitMailProviderFingerprint($smtp),'Provider fingerprint in review');
    mailExpect(splitMailSend(0,'test',$smtpTest['review_hash'],$actor,$fake)==='accepted','Fake SMTP acceptance');splitMailSetDeliveryVerified($smtp,true);$smtp=splitMailConfig();mailExpect($smtp['verified_delivery'],'Explicit delivery proof');
    $same=splitMailSaveConfig($smtpInput);mailExpect($same['verified_delivery']&&splitMailTestKey($same)===splitMailTestKey($smtp),'Unchanged provider preserves proof');
    $switched=splitMailSaveConfig(array_replace($smtpInput,['host'=>'smtp.other.test']));mailExpect(!$switched['verified_delivery']&&splitMailTestKey($switched)!==splitMailTestKey($smtp),'Changed provider invalidates proof');
    try{splitMailSmtpPassword($root,$switched);throw new LogicException('Credential decrypts for wrong provider');}catch(RuntimeException $e){if($e instanceof LogicException)throw $e;}
    mailReject(fn()=>splitMailSetDeliveryVerified($switched,true));
    $external=splitMailSaveConfig(array_replace($smtpInput,['from'=>'sender@external.test','username'=>'sender@external.test']));
    mailExpect($external['from']==='sender@external.test'&&$external['base_url']==='https://www.example.test'&&!$external['verified_delivery'],'Authenticated external SMTP sender and canonical article URL');
    mailReject(fn()=>splitMailSaveConfig(array_replace($smtpInput,['from'=>'spoof@external.test','username'=>'different@external.test'])));
    mailReject(fn()=>splitMailSaveConfig(['transport'=>'php_mail','enabled'=>true,'from'=>'sender@external.test','test_recipient'=>'probe@another.test']));
    mailExpect(splitMailReplyId('<message@example.test>')==='<message@example.test>','Message-ID validation');mailReject(fn()=>splitMailReplyId("<message@example.test>\r\nBcc: other@example.test"));
    foreach(['outgoing.enc','outgoing.key'] as $name)unlink($secretDir.'/'.$name);rmdir($secretDir);putenv('CMS_MAIL_SECRET_DIR');
    $bad=$config;$bad['from']='spoof@elsewhere.test';file_put_contents($path,json_encode($bad));
    mailReject(fn()=>splitMailConfig());
    echo "Mail safety tests passed (fake transport only).\n";
} finally {putenv('CMS_INSTANCE_ROOT');putenv('CMS_BOOTSTRAP_PASSWORD');if(PHP_OS_FAMILY!=='Windows')mailRemove($root);}