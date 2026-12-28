<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-mail-inbox.php';
function expect(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function reject(callable $fn,string $m):void{try{$fn();}catch(Throwable){return;}throw new RuntimeException($m);}
function removeFixture(string $p):void{if(is_link($p)||!is_dir($p)){unlink($p);return;}foreach(new FilesystemIterator($p)as $e)removeFixture($e->getPathname());rmdir($p);}
final class ImapFixtureStream {
    public $context;public static string $response='';public static string $sent='';private int $offset=0;private string $buffer='';
    function stream_open($path,$mode,$options,&$opened_path){return true;}
    function stream_read($count){$s=substr($this->buffer,$this->offset,$count);$this->offset+=strlen($s);return $s;}
    function stream_write($data){self::$sent.=$data;$tag=substr($data,0,strpos($data,' '));$lines=preg_split('/(?<=\r\n)(?=M[0-9]+ OK)/',self::$response,2);$end=strpos(self::$response,"\r\n",strpos(self::$response,$tag.' OK')?:0);if($end===false)$end=strlen(self::$response)-2;$this->buffer=substr(self::$response,0,$end+2);self::$response=substr(self::$response,$end+2);$this->offset=0;return strlen($data);}
    function stream_eof(){return false;}
    function stream_stat(){return [];}
}
$fixture=sys_get_temp_dir().'/mail-inbox-fixture-'.bin2hex(random_bytes(6));$root=$fixture.'/instance';$secret=$fixture.'/secrets';mkdir($root.'/private/state',0700,true);mkdir($root.'/content-data/site-config',0700,true);
$previous=getenv('CMS_MAIL_SECRET_DIR');putenv('CMS_MAIL_SECRET_DIR='.$secret);
try{
    $config=['site_id'=>'site','host'=>'mail.example.test','port'=>993,'mailbox'=>'INBOX','username'=>'info@example.test'];file_put_contents($root.'/content-data/site-config/mail-incoming.json',json_encode($config));
    expect(splitIncomingConfig($root,'site')===$config,'Configured identity');reject(fn()=>splitIncomingConfig($root,'other'),'Foreign configuration accepted');
    expect(splitIncomingPassword($root,$config)===null,'Invented password');splitIncomingStorePassword($root,$config,'Fixture secret! "\\');
    expect(splitIncomingPassword($root,$config)==='Fixture secret! "\\','Password encryption/readback');
    expect(!str_contains(file_get_contents($secret.'/incoming.enc'),'Fixture secret')&&!is_file($root.'/private/state/incoming.key'),'Plaintext credential or credential under instance');
    $changed=$config;$changed['host']='other.example.test';reject(fn()=>splitIncomingPassword($root,$changed),'Password usable for wrong endpoint');
    reject(fn()=>splitIncomingStorePassword($root,$config,"bad\r\ncommand"),'Newline in password allowed');
    splitIncomingStorePassword($root,$config,'Replacement');expect(splitIncomingPassword($root,$config)==='Replacement','Password replacement');
    $oldHeader="From: Example <info@example.test>\r\nSubject: =?UTF-8?B?R3LDvMOfZQ==?=\r\nDate: Mon, 28 Dec 2026 10:00:00 +0000\r\nMessage-ID: <fixture>\r\n\r\n";
    $body='Plain <script>alert(1)</script>';
    $structure='(("TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "7BIT" '.strlen($body).' 1 NIL NIL NIL NIL)("APPLICATION" "PDF" ("NAME" "private.pdf") NIL NIL "BASE64" 4096 NIL ("ATTACHMENT" ("FILENAME" "private.pdf"))) "MIXED" ("BOUNDARY" "value") NIL NIL)';
    stream_wrapper_register('mailfixture',ImapFixtureStream::class);
    ImapFixtureStream::$response="* 2 EXISTS\r\n* OK [UIDVALIDITY 44]\r\n* OK [UIDNEXT 101]\r\nM1 OK [READ-ONLY] confirmed\r\n* SEARCH 98 99\r\nM2 OK SEARCH completed\r\n"
        ."* 1 FETCH (UID 98 BODY[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)]<0> {".strlen($oldHeader)."}\r\n".$oldHeader.")\r\nM3 OK fetch completed\r\n"
        ."* 1 FETCH (UID 98 BODYSTRUCTURE ".$structure.")\r\nM4 OK fetch completed\r\n"
        ."* 1 FETCH (UID 98 BODY[1]<0> {".strlen($body)."}\r\n".$body.")\r\nM5 OK fetch completed\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->examine()===['validity'=>44,'next'=>101],'EXAMINE response');expect($client->search(90,100)===[98,99],'UID SEARCH response');$mail=$client->message(98);$client->close();
    expect($mail['subject']==='Grüße'&&$mail['body']===$body&&$mail['body_status']==='plain','Plain text part read');
    expect(str_contains(ImapFixtureStream::$sent,'EXAMINE INBOX')&&str_contains(ImapFixtureStream::$sent,'BODY.PEEK[1]')&&!str_contains(ImapFixtureStream::$sent,'BODY.PEEK[2]')&&!preg_match('/\b(?:STORE|EXPUNGE|DELETE|SELECT|MOVE|COPY)\b/',ImapFixtureStream::$sent),'No remote writes or attachment fetches');
    ImapFixtureStream::$response="* OK [UIDVALIDITY 44]\r\n* OK [UIDNEXT 101]\r\nM1 OK [READ-WRITE] bad\r\n";$client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));reject(fn()=>$client->examine(),'Writable mailbox accepted');$client->close();
    ImapFixtureStream::$response="* 1 FETCH {999999999}\r\n";$client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));reject(fn()=>$client->examine(),'Oversized literal accepted');$client->close();
    expect(splitIncomingPlainPart(splitIncomingParseStructure('BODYSTRUCTURE ("TEXT" "PLAIN" ("NAME" "attachment.txt") NIL NIL "7BIT" 12 1 NIL ("ATTACHMENT" NIL))'))===null,'Attachment accepted as message body');
    expect(splitIncomingPlainPart(splitIncomingParseStructure('BODYSTRUCTURE ("TEXT" "HTML" NIL NIL NIL "7BIT" 12 1 NIL NIL)'))===null,'HTML accepted as message body');
    expect(splitIncomingPlainPart(splitIncomingParseStructure('BODYSTRUCTURE ("TEXT" "PLAIN" NIL NIL NIL "7BIT" 99999999 1 NIL NIL)'))===null,'Oversized body accepted');
    expect(splitIncomingDecodeText('Z3LDvMOfZQ==','BASE64','UTF-8')==='grüße','Encoding handling');
    $db=splitIncomingDatabase($root,true);$adapter=new class($mail){public int $validity=44;public int $next=113;public array $mail;function __construct($mail){$this->mail=$mail;}function examine(){return ['validity'=>$this->validity,'next'=>$this->next];}function search($start,$end){return array_values(array_filter(range(100,112),fn($id)=>$id>=$start&&$id<=$end));}function message($uid){return $this->mail;}};
    $one=splitIncomingSync($db,$config,$adapter);expect($one['imported']===10&&$one['more'],'Bounded batch');$two=splitIncomingSync($db,$config,$adapter);expect($two['imported']===3&&!$two['more'],'Next batch');$three=splitIncomingSync($db,$config,$adapter);expect($three['imported']===0,'Dedupe');
    $adapter->validity=45;$four=splitIncomingSync($db,$config,$adapter);expect($four['imported']===10&&$four['new_validity'],'UIDVALIDITY dedupe namespace');
    splitIncomingUpdate($db,$config,44,100,'working','Review',12);$list=splitIncomingList($db,$config,'working',1);expect($list['total']===1&&$list['items'][0]['rights_id']===12,'Local association');
    splitIncomingUpdate($db,$config,44,100,'discarded','',null);$list=splitIncomingList($db,$config,'working',1);expect($list['total']===0,'Local discard');
    $row=$db->query("SELECT sender,subject,body FROM mail_messages WHERE validity=44 AND uid=100")->fetch();expect($row===['sender'=>'','subject'=>'','body'=>''],'Local discard erases personal fields');
    // Endpoint guard fixture: no actual CMS credentials or network access.
    $db=null;$web=$fixture.'/web';mkdir($web.'/public',0700,true);mkdir($web.'/core/app',0700,true);
    copy(dirname(__DIR__).'/public/admin-mail-inbox.php',$web.'/public/admin-mail-inbox.php');copy(dirname(__DIR__).'/core/app/split-mail-inbox.php',$web.'/core/app/split-mail-inbox.php');
    file_put_contents($web.'/core/app/split-runtime.php', '<?php function splitSecurityHeaders($admin){} function splitSiteInstance(){return ["site_id"=>"site"];} function splitCurrentUser(){return getenv("FIXTURE_ROLE")==="none"?null:["role_key"=>getenv("FIXTURE_ROLE"),"user_id"=>"fixture"]; } function splitRuntimeRoot(){return getenv("FIXTURE_ROOT");} function redirect($url){echo $url;exit;} function checkCsrf(){if(($_POST["csrf"]??null)!=="good"){http_response_code(403);exit("csrf rejected");}}');
    file_put_contents($web.'/core/app/split-rights-requests.php','<?php function splitRightsRead(){return null;}');
    $runner=$web.'/guard.php';file_put_contents($runner,'<?php putenv("FIXTURE_ROLE=".$argv[1]);putenv("FIXTURE_ROOT=".$argv[2]);$_SERVER=["REQUEST_METHOD"=>"POST","HTTPS"=>$argv[3]];$_POST=["action"=>"save_password","password"=>"Another synthetic fixture secret","confirm"=>"1","csrf"=>$argv[4]];require __DIR__."/public/admin-mail-inbox.php";');
    $run=static function(array $args):string{$proc=proc_open([PHP_BINARY,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);expect(proc_close($proc)===0,'Endpoint guard: '.$err);return $out;};
    foreach([['none','on','good'],['editor','on','good'],['admin','off','good'],['admin','on','bad']] as [$role,$https,$csrf]){$out=$run([$runner,$role,$root,$https,$csrf]);expect(!str_contains($out,'Another synthetic fixture secret')&&splitIncomingPassword($root,$config)==='Replacement','Unauthorized password save');}
    $out=$run([$runner,'admin',$root,'on','good']);expect($out==='admin-mail-inbox.php?saved=1'&&splitIncomingPassword($root,$config)==='Another synthetic fixture secret','Authorized password save or response');
    $db=null;echo "Mail inbox tests passed.\n";
}finally{putenv($previous===false?'CMS_MAIL_SECRET_DIR':'CMS_MAIL_SECRET_DIR='.$previous);if(is_dir($fixture))removeFixture($fixture);}
