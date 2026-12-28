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