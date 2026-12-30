<?php
declare(strict_types=1);
/** Two synthetic accounts, no real mail, no reused credentials. */
$project=dirname(__DIR__);$base=sys_get_temp_dir().'/cms-mail-accounts-'.bin2hex(random_bytes(6));$root=$base.'/instance';
function acctExpect(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function acctReject(callable $fn):void{try{$fn();}catch(InvalidArgumentException|SplitRuntimeException|RuntimeException){return;}throw new RuntimeException('Unexpected acceptance');}
function acctCommand(array $cmd):void{$p=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);acctExpect(proc_close($p)===0,$out.$err);}
function acctRemove(string $path):void{if(is_dir($path)&&!is_link($path)){foreach(new FilesystemIterator($path) as $entry)acctRemove($entry->getPathname());rmdir($path);}else unlink($path);}
mkdir($root.'/private/state',0700,true);mkdir($root.'/content-data/site-config',0700,true);
try{
    $site='mail-accounts-test';file_put_contents($root.'/content-data/site-config/site.json',json_encode(['schema_version'=>1,'site_id'=>$site,'site_key'=>$site,'site_name'=>'Mail account fixture','language'=>'de','public_base_url'=>'https://www.example.test/']));
    putenv('CMS_INSTANCE_ROOT='.$root);putenv('CMS_MAIL_SECRET_DIR='.$base.'/secret');putenv('CMS_BOOTSTRAP_PASSWORD='.bin2hex(random_bytes(24)));
    acctCommand([PHP_BINARY,$project.'/core/bin/initialize-split-databases.php',$root]);acctCommand([PHP_BINARY,$project.'/core/bin/initialize-site.php']);acctCommand([PHP_BINARY,$project.'/core/bin/bootstrap-admin.php','mail-admin','Mail Admin']);
    require_once $project.'/core/app/split-mail-history.php';
    $cms=splitCmsDatabase();$actor=(string)$cms->query('SELECT user_id FROM cms_users LIMIT 1')->fetchColumn();
    $primaryImap=splitIncomingSaveConfig($root,$site,'imap.example.test','primary@example.test');splitIncomingStorePassword($root,$primaryImap,'fixture-primary-imap');
    $primarySmtp=splitMailSaveConfig(['transport'=>'smtp','host'=>'smtp.example.test','username'=>'primary@example.test','port'=>465,'from'=>'primary@example.test','test_recipient'=>'probe@example.test','enabled'=>true]);
    splitMailStoreSmtpPassword($root,$primarySmtp,'fixture-primary-smtp');$primarySmtp=splitMailConfig();
    $fake=function(array $draft):bool{return isset($draft['from'],$draft['to'],$draft['body']);};
    $test=splitMailDraft($primarySmtp,0,'test');acctExpect(splitMailSend(0,'test',$test['review_hash'],$actor,$fake)==='accepted','primary test');splitMailSetDeliveryVerified($primarySmtp,true);$primarySmtp=splitMailConfig();
    $primaryDraft=splitMailComposeDraft($primarySmtp,['to'=>'recipient@example.test','subject'=>'Primary unique subject','body'=>'Primary private fixture body'],str_repeat('a',32));
    acctExpect(splitMailComposeSend($primaryDraft,$primaryDraft['review_hash'],$actor,$fake)==='accepted','primary compose');
    $primarySecretDir=splitIncomingSecretDirectory($root,false);$primaryOut=splitMailDatabase(false);$primaryIn=splitIncomingDatabase($root,true);
    $primaryFiles=['mail-config.json','mail-incoming-config.json','mail-outbox.sqlite','mail-inbox.sqlite'];$before=[];foreach($primaryFiles as $name)$before[$name]=hash_file('sha256',$root.'/private/state/'.$name);
    acctExpect(count(splitMailAccountList($root,$site))===1,'empty registry leaves single account');ob_start();splitMailAccountNav('settings');acctExpect(ob_get_clean()==='','single account no switcher');
    acctReject(fn()=>splitMailAccountCreate($root,$site,'Forbidden',str_repeat('0',32)));
    $secondary=splitMailAccountCreate($root,$site,'Secondary account',$actor);acctExpect(count(splitMailAccountList($root,$site))===2,'second account registered');
    acctReject(fn()=>splitMailAccountCreate($root,$site,'Secondary account',$actor));acctReject(fn()=>splitMailAccountRead($root,'foreign-site',$secondary));acctReject(fn()=>splitMailAccountUse($root,$site,'../primary'));
    acctReject(fn()=>splitMailAccountSelectRequest($root,$site,'POST',[],[]));
    acctReject(fn()=>splitMailAccountSelectRequest($root,$site,'POST',['mail_account'=>'primary'],['mail_account'=>$secondary]));
    splitMailAccountSelectRequest($root,$site,'GET',['mail_account'=>$secondary],[]);acctExpect(splitMailAccountId()===$secondary,'explicit account route');
    acctExpect(splitMailConfig()===null&&splitIncomingConfig($root,$site)===null&&splitMailDatabase(false)===null&&splitIncomingDatabase($root,false)===null,'additional account starts empty after prior primary sends');acctExpect(splitIncomingSecretDirectory($root,false)===null,'no inherited secret');
    acctReject(fn()=>splitIncomingPassword($root,$primaryImap));acctReject(fn()=>splitMailSmtpPassword($root,$primarySmtp));
    $imap=splitIncomingSaveConfig($root,$site,'imap.example.test','secondary@example.test');splitIncomingStorePassword($root,$imap,'fixture-secondary-imap');
    $smtp=splitMailSaveConfig(['transport'=>'smtp','host'=>'smtp.example.test','username'=>'secondary@example.test','port'=>465,'from'=>'secondary@example.test','test_recipient'=>'probe@example.test','enabled'=>true]);
    splitMailStoreSmtpPassword($root,$smtp,'fixture-secondary-smtp');$smtp=splitMailConfig();
    acctExpect(splitIncomingPassword($root,$imap)==='fixture-secondary-imap'&&splitMailSmtpPassword($root,$smtp)==='fixture-secondary-smtp','independent credential files');
    acctExpect(splitIncomingSecretDirectory($root,false)!==$primarySecretDir,'separate external secret storage');
    acctExpect(!splitMailComposeReady($smtp),'primary proof does not unlock secondary');$test2=splitMailDraft($smtp,0,'test');acctExpect($test2['key']!==$test['key']&&$test2['from']==='secondary@example.test','bound test sender');
    acctReject(fn()=>splitMailDraft($smtp,1,'request'));acctReject(fn()=>splitMailComposeSend($primaryDraft,$primaryDraft['review_hash'],$actor,$fake));
    acctExpect(splitMailSend(0,'test',$test2['review_hash'],$actor,$fake)==='accepted','secondary test');splitMailSetDeliveryVerified($smtp,true);$smtp=splitMailConfig();
    $draft2=splitMailComposeDraft($smtp,['to'=>'recipient@example.test','subject'=>'Secondary unique subject','body'=>'Secondary private fixture body'],str_repeat('a',32));
    acctExpect($draft2['review_hash']!==$primaryDraft['review_hash']&&$draft2['mail_account']===$secondary,'account identity in preview hash despite matching nonce');
    acctExpect(splitMailComposeSend($draft2,$draft2['review_hash'],$actor,fn($d)=>$d['from']==='secondary@example.test')==='accepted','secondary native send');
    acctReject(fn()=>splitMailComposeSend($draft2,$draft2['review_hash'],$actor,$fake));
    $receipt=splitMailReceipt(splitMailDatabase(false),$draft2['key']);acctExpect($receipt['sender']==='secondary@example.test'&&$receipt['subject']==='Secondary unique subject','secondary receipt exact identity');
    $audit=$cms->prepare("SELECT COUNT(*) FROM cms_audit_events WHERE site_id=? AND action='mail.account_send_requested' AND json_extract(details_json,'$.mail_account')=?");$audit->execute([$site,$secondary]);acctExpect((int)$audit->fetchColumn()===2,'secondary audit distinct for safe old Core rollback');
    $audit=$cms->prepare("SELECT COUNT(*) FROM cms_audit_events WHERE site_id=? AND action='mail.send_requested'");$audit->execute([$site]);acctExpect((int)$audit->fetchColumn()===2,'primary audit unchanged');$audit=null;
    $secondaryInbox=splitIncomingDatabase($root,true);$mailbox=splitIncomingMailboxKey($imap);
    $secondaryInbox->prepare("INSERT INTO mail_messages(site_id,mailbox_key,validity,uid,imported_at,sender,subject,sent_date,message_id,body,body_status) VALUES (?,?,?,?,?,?,?,?,?,?,'plain')")->execute([$site,$mailbox,44,1,'2026-12-30','sender@example.test','Secondary inbound','2026-12-30','<fixture@example.test>','Secondary fixture body']);
    acctExpect(splitIncomingList($secondaryInbox,$imap,'',1)['total']===1,'secondary message independent');
    acctExpect(splitIncomingMoveFolder($secondaryInbox,$imap,44,1,'archive','inbox')==='archive','archive scoped to secondary');
    acctExpect(splitIncomingFolderCounts($secondaryInbox,$imap)['archive']===1,'secondary archive');
    ob_start();splitMailAccountNav('inbox');$markup=ob_get_clean();acctExpect(str_contains($markup,'Hauptkonto')&&str_contains($markup,'Secondary account')&&str_contains($markup,'mail_account='.$secondary),'multi-account selector');
    acctExpect(str_contains(splitMailAccountUrl('admin-mail-compose.php?uid=1#quote'),'mail_account='.$secondary.'#quote'),'account link retains query and fragment');$secondaryPreview=splitMailAccountPreviewKey();
    splitMailAccountSelectRequest($root,$site,'GET',['mail_account'=>'primary'],[]);
    acctExpect(splitMailAccountId()==='primary'&&splitMailAccountPreviewKey()!==$secondaryPreview,'parallel page preview isolate');
    acctExpect(splitIncomingPassword($root,$primaryImap)==='fixture-primary-imap'&&splitMailSmtpPassword($root,$primarySmtp)==='fixture-primary-smtp','primary credentials preserved');
    acctExpect(splitMailReceipt(splitMailDatabase(false),$primaryDraft['key'])['subject']==='Primary unique subject','primary receipt isolated despite same key');
    acctExpect(splitIncomingList(splitIncomingDatabase($root,false),$primaryImap,'',1)['total']===0,'primary inbox not polluted');
    foreach($before as $name=>$hash)acctExpect(hash_file('sha256',$root.'/private/state/'.$name)===$hash,'primary file modified: '.$name);
    $primaryOut=$primaryIn=$secondaryInbox=null;
    // Missing secondary outbox fails closed only where its audit history exists; primary remains readable.
    splitMailAccountUse($root,$site,$secondary);$out=splitMailAccountState($root).'/mail-outbox.sqlite';rename($out,$out.'.saved');
    try{acctReject(fn()=>splitMailDatabase(true));}finally{rename($out.'.saved',$out);}
    splitMailAccountUse($root,$site,'primary');acctExpect(splitMailDatabase(false)!==null,'primary outbox remains independent');
    echo "Multi-account mail fixture: unchanged primary files, independent config/secrets/proofs/folders/receipts/preview, role, tenant and missing-outbox guards passed.\n";
}finally{unset($GLOBALS['split_mail_account_context']);if(PHP_OS_FAMILY!=='Windows')acctRemove($base);}
