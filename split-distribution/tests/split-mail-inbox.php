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
    function stream_write($data){self::$sent.=$data;$tag=substr($data,0,strpos($data,' '));$tagAt=stripos(self::$response,$tag.' OK');$end=$tagAt===false?false:strpos(self::$response,"\r\n",$tagAt);if($end===false)$end=strlen(self::$response)-2;$this->buffer=substr(self::$response,0,$end+2);self::$response=substr(self::$response,$end+2);$this->offset=0;return strlen($data);}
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
    $provider=splitIncomingSaveConfig($root,'site','other.example.test','different-mailbox',993);
    expect($provider['username']==='different-mailbox'&&splitIncomingConfig($root,'site')===$provider,'Neutral IMAP account config');
    reject(fn()=>splitIncomingPassword($root,$provider),'Old password reusable at different IMAP provider');
    reject(fn()=>splitIncomingSaveConfig($root,'site','localhost','mailbox',993),'Internal IMAP hostname saved');
    reject(fn()=>splitIncomingSaveConfig($root,'site','mail.example.test','mailbox',143),'Plaintext IMAP port saved');
    $config=splitIncomingSaveConfig($root,'site',$config['host'],$config['username'],993);
    expect(splitIncomingPassword($root,$config)==='Replacement','Original account credential preserved');
    $oldHeader="From: Example <info@example.test>\r\nSubject: =?UTF-8?B?R3LDvMOfZQ==?=\r\nDate: Mon, 28 Dec 2026 10:00:00 +0000\r\nMessage-ID: <fixture>\r\n\r\n";
    $body='Plain <script>alert(1)</script>';
    $structure='(("TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "7BIT" '.strlen($body).' 1 NIL NIL NIL NIL)("APPLICATION" "PDF" ("NAME" "private.pdf") NIL NIL "BASE64" 4096 NIL ("ATTACHMENT" ("FILENAME" "private.pdf"))) "MIXED" ("BOUNDARY" "value") NIL NIL)';
    stream_wrapper_register('mailfixture',ImapFixtureStream::class);
    ImapFixtureStream::$response="* 2 EXISTS\r\n* OK [UIDVALIDITY 44]\r\n* OK [UIDNEXT 101]\r\nM1 OK [READ-ONLY] confirmed\r\n* SEARCH 98 99\r\nM2 OK SEARCH completed\r\n"
        ."* 1 FETCH (UID 98 BODY[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)]<0> {".strlen($oldHeader)."}\r\n".$oldHeader.")\r\nM3 OK fetch completed\r\n"
        ."* 1 FETCH (UID 98 BODYSTRUCTURE ".$structure.")\r\nM4 OK fetch completed\r\n"
        ."* 1 FETCH (UID 98 BODY[1]<0> {".strlen($body)."}\r\n".$body.")\r\nM5 OK fetch completed\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->examine()===['validity'=>44,'next'=>101],'EXAMINE response');expect($client->search(90,100)===[98,99],'UID SEARCH response');$mail=$client->message(98);$client->close();
    expect($mail['subject']==='Grüße'&&$mail['body']===$body&&$mail['body_status']==='plain'&&$mail['attachments'][0]['part_id']==='2','Plain text & attachment metadata read');
    expect(str_contains(ImapFixtureStream::$sent,'EXAMINE INBOX')&&str_contains(ImapFixtureStream::$sent,'BODY.PEEK[1]')&&!str_contains(ImapFixtureStream::$sent,'BODY.PEEK[2]')&&!preg_match('/\b(?:STORE|EXPUNGE|DELETE|SELECT|MOVE|COPY)\b/',ImapFixtureStream::$sent),'No remote writes or attachment fetches');
    // Actual IMAP warning/unsolicited responses can interleave with SEARCH. A valid
    // SEARCH must not depend on adjacency to tagged completion.
    ImapFixtureStream::$response="* SEARCH 98 99\r\n* 3 EXISTS\r\n* 1 RECENT\r\nM1 ok Search completed\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->search(90,100)===[98,99],'Interleaved SEARCH response');$client->close();
    ImapFixtureStream::$response="* ESEARCH (TAG \"M1\") UID ALL 98:99 COUNT 2 MIN 98 MAX 99\r\n* 3 EXISTS\r\nM1 OK search\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->search(90,100)===[98,99],'ESEARCH range response');$client->close();
    ImapFixtureStream::$response="* SEARCH 98 99 (MODSEQ 500)\r\nM1 OK search\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->search(90,100)===[98,99],'SEARCH MODSEQ response');$client->close();
    ImapFixtureStream::$response="* ESEARCH (TAG \"M1\") UID COUNT 0\r\nM1 OK search\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->search(90,100)===[],'ESEARCH zero new messages');$client->close();
    foreach(["* ESEARCH (TAG \"M2\") UID ALL 98:99\r\nM1 OK search\r\n","* ESEARCH UID ALL 1:999999999\r\nM1 OK search\r\n","* SEARCH 98\r\n* SEARCH 99\r\nM1 OK search\r\n","* ESEARCH UID COUNT 3\r\nM1 OK search\r\n"] as $bad){
        ImapFixtureStream::$response=$bad;$client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));reject(fn()=>$client->search(90,100),'Unbound or oversized search accepted');$client->close();
    }
    // UID may appear after the literal. Unsolicited FETCH flags are separate frames.
    ImapFixtureStream::$response="* 4 FETCH (UID 97 FLAGS (\\Seen))\r\n* 1 FETCH (BODY[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)]<0> {".strlen($oldHeader)."}\r\n".$oldHeader." UID 98)\r\n* 1 FETCH (UID 98 FLAGS ())\r\nM1 OK fetch\r\n"
        ."* 1 FETCH (BODYSTRUCTURE ".$structure." UID 98)\r\nM2 OK fetch\r\n"
        ."* 1 FETCH (BODY[1]<0> {".strlen($body)."}\r\n".$body." UID 98)\r\nM3 OK fetch\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));expect($client->message(98)['body']===$body,'FETCH UID after literal and unrelated flags');$client->close();
    ImapFixtureStream::$response="* 1 FETCH (UID 97 BODY[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)]<0> {".strlen($oldHeader)."}\r\n".$oldHeader.")\r\n* 2 FETCH (UID 98 FLAGS ())\r\nM1 OK fetch\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));reject(fn()=>$client->message(98),'Literal from different UID accepted');$client->close();
    ImapFixtureStream::$response="* OK [UIDVALIDITY 44]\r\n* OK [UIDNEXT 101]\r\nM1 OK [READ-WRITE] bad\r\n";$client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));reject(fn()=>$client->examine(),'Writable mailbox accepted');$client->close();
    ImapFixtureStream::$response="* 1 FETCH {999999999}\r\n";$client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));reject(fn()=>$client->examine(),'Oversized literal accepted');$client->close();
    $attachmentRaw=base64_encode('binary fixture');$attachmentStructure=str_replace('4096 NIL',strlen($attachmentRaw).' NIL',$structure);
    ImapFixtureStream::$response="* 1 FETCH (UID 98 BODYSTRUCTURE ".$attachmentStructure.")\r\nM1 OK fetch completed\r\n"
        ."* 1 FETCH (UID 98 BODY[2]<0> {".strlen($attachmentRaw)."}\r\n".$attachmentRaw.")\r\nM2 OK fetch completed\r\n";
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));$attachment=$client->attachment(98,'2');$client->close();
    expect($attachment['filename']==='private.pdf'&&$attachment['bytes']==='binary fixture','Explicit MIME section download');
    // Full HTML is optional; the explicit request reads only the selected UID, HTML and referenced CID raster.
    $img=imagecreatetruecolor(12,9);imagefill($img,0,0,imagecolorallocate($img,12,100,150));ob_start();imagepng($img);$raster=ob_get_clean();imagedestroy($img);
    $richRaw='<html><head><base href="https://tracker.invalid/"><style>body{display:none}</style></head><body><h2>Vollständig</h2><table><tr><td>Wichtig</td></tr></table><img src="cid:test%40example.test" alt="Logo" onerror="evil()"><img src="https://tracker.invalid/pixel"><img src="data:image/svg+xml,bad"><img srcset="https://tracker.invalid/other" src="cid:bad@example.test"><a href="javascript:evil()">Linktext</a><iframe src="https://tracker.invalid/"></iframe><form action="https://tracker.invalid/"><input name="password"></form><script>evil()</script><svg onload="evil()"></svg><p style="background:url(https://tracker.invalid/x)">Text</p></body></html>';
    $encoded=base64_encode($raster);
    $plain='Safe text fallback';$pdf=base64_encode('%PDF-fixture');$fake=base64_encode('<svg onload="evil()"/>');
    $richStructure='((("TEXT" "PLAIN" ("CHARSET" "UTF-8") NIL NIL "7BIT" '.strlen($plain).' 1 NIL NIL NIL NIL)("TEXT" "HTML" ("CHARSET" "UTF-8") NIL NIL "8BIT" '.strlen($richRaw).' 1 NIL NIL NIL NIL) "ALTERNATIVE" ("BOUNDARY" "a") NIL NIL)("IMAGE" "PNG" NIL "<test@example.test>" NIL "BASE64" '.strlen($encoded).' NIL ("INLINE" NIL))("IMAGE" "PNG" NIL "<bad@example.test>" NIL "BASE64" '.strlen($fake).' NIL ("INLINE" NIL)) "RELATED" ("BOUNDARY" "r") NIL NIL)';
    // Deliberately attach a PDF outside multipart/related.
    $richStructure='('.$richStructure.'("APPLICATION" "PDF" ("NAME" "x.pdf") NIL NIL "BASE64" '.strlen($pdf).' NIL ("ATTACHMENT" ("FILENAME" "x.pdf"))) "MIXED" ("BOUNDARY" "m") NIL NIL)';
    $makeLiteral=static fn(int $tag,string $section,string $raw,int $uid=98):string=>"* 1 FETCH (BODY[".$section."]<0> {".strlen($raw)."}\r\n".$raw." UID ".$uid.")\r\nM".$tag." OK fetch\r\n";
    $head=$makeLiteral(1,'HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)',$oldHeader);
    $struct="* 1 FETCH (UID 98 BODYSTRUCTURE ".$richStructure.")\r\nM2 OK fetch\r\n";
    $before=$head.$struct.$makeLiteral(3,'1.1.1',$plain);
    ImapFixtureStream::$response=$before;ImapFixtureStream::$sent='';$client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));$summary=$client->message(98);$client->close();
    expect(!isset($summary['rich'])&&!str_contains(ImapFixtureStream::$sent,'BODY.PEEK[1.1.2]')&&!str_contains(ImapFixtureStream::$sent,'BODY.PEEK[1.2]'),'Plain view fetched rich content');
    ImapFixtureStream::$response=$before.$makeLiteral(4,'1.1.2',$richRaw).$makeLiteral(5,'1.2',$encoded).$makeLiteral(6,'1.3',$fake);ImapFixtureStream::$sent='';
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));$complete=$client->message(98,true);$client->close();
    expect($complete['body']===$plain&&count($complete['attachments'])===3&&$complete['rich']['inline_images']===1&&$complete['rich']['blocked_images']===3,'Nested MIME rich presentation, inline image, PDF and fake raster separation');
    $safe=$complete['rich']['html'];expect(str_contains($safe,'<h2>Vollständig</h2>')&&str_contains($safe,'<table>')&&str_contains($safe,'data:image/png;base64,')&&str_contains($safe,'Linktext')&&!preg_match('/tracker\\.invalid|evil\\(\\)|srcset|javascript:|<form|<svg|<iframe|style=|<script/',$safe),'Rich output retained active attributes or remote content');
    expect(!str_contains(ImapFixtureStream::$sent,'BODY.PEEK[2]'),'Full view downloaded unrelated PDF');
    // UID mismatch must not leak another mail's raster; fallback text still works.
    ImapFixtureStream::$response=$before.$makeLiteral(4,'1.1.2',$richRaw).$makeLiteral(5,'1.2',$encoded,97).$makeLiteral(6,'1.3',$fake);
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));$wrong=$client->message(98,true);$client->close();
    expect($wrong['body']===$plain&&($wrong['rich']['inline_images']??0)===0,'Wrong UID accepted for embedded image');
    // A duplicated CID is ambiguous across MIME branches. No image request may be made.
    $duplicate=str_replace('<bad@example.test>','<test@example.test>',$richStructure);
    ImapFixtureStream::$response=$head."* 1 FETCH (UID 98 BODYSTRUCTURE ".$duplicate.")\r\nM2 OK fetch\r\n".$makeLiteral(3,'1.1.1',$plain).$makeLiteral(4,'1.1.2',$richRaw);ImapFixtureStream::$sent='';
    $client=new SplitReadOnlyImap(fopen('mailfixture://test','r+b'));$dupe=$client->message(98,true);$client->close();
    expect(($dupe['rich']['inline_images']??0)===0&&!str_contains(ImapFixtureStream::$sent,'BODY.PEEK[1.2]'),'Ambiguous content ID accepted');
    expect(splitMailRichRaster('<svg onload="alert(1)"/>','image/png')===null&&splitMailRichRaster($raster,'image/svg+xml')===null,'Unsafe raster accepted');
    expect(splitMailRichRender(str_repeat('x',SPLIT_MAIL_RICH_HTML_LIMIT+1),static fn()=>null)===null,'HTML size bound');
    $html='<html><script>hidden</script><p>Hallo<br>Welt</p><img src="https://tracker.example.test/pixel"></html>';
    expect(splitIncomingDecodeText($html,'7BIT','UTF-8',true)==="Hallo\nWelt",'Safe HTML-only text fallback');
    expect(splitIncomingPlainPart(splitIncomingParseStructure('BODYSTRUCTURE ("TEXT" "PLAIN" ("NAME" "attachment.txt") NIL NIL "7BIT" 12 1 NIL ("ATTACHMENT" NIL))'))===null,'Attachment accepted as message body');
    expect(splitIncomingPlainPart(splitIncomingParseStructure('BODYSTRUCTURE ("TEXT" "HTML" NIL NIL NIL "7BIT" 12 1 NIL NIL)'))===null,'HTML accepted as message body');
    expect(splitIncomingPlainPart(splitIncomingParseStructure('BODYSTRUCTURE ("TEXT" "PLAIN" NIL NIL NIL "7BIT" 99999999 1 NIL NIL)'))===null,'Oversized body accepted');
    expect(splitIncomingDecodeText('Z3LDvMOfZQ==','BASE64','UTF-8')==='grüße','Encoding handling');
    $db=splitIncomingDatabase($root,true);$adapter=new class($mail){public int $validity=44;public int $next=113;public array $mail;function __construct($mail){$this->mail=$mail;}function examine(){return ['validity'=>$this->validity,'next'=>$this->next];}function search($start,$end){return array_values(array_filter(range(100,112),fn($id)=>$id>=$start&&$id<=$end));}function message($uid){return $this->mail;}};
    $one=splitIncomingSync($db,$config,$adapter);expect($one['imported']===10&&$one['more'],'Bounded batch');$two=splitIncomingSync($db,$config,$adapter);expect($two['imported']===3&&!$two['more'],'Next batch');$three=splitIncomingSync($db,$config,$adapter);expect($three['imported']===0,'Dedupe');
    $adapter->validity=45;$four=splitIncomingSync($db,$config,$adapter);expect($four['imported']===10&&$four['new_validity'],'UIDVALIDITY dedupe namespace');
    expect((int)$db->query('PRAGMA user_version')->fetchColumn()===3,'Mail inbox v3 migration');
    $legacyRoot=$fixture.'/legacy';mkdir($legacyRoot.'/private/state',0700,true);$legacyDb=new PDO('sqlite:'.$legacyRoot.'/private/state/mail-inbox.sqlite');
    $legacyDb->exec("CREATE TABLE mail_messages(site_id TEXT, mailbox_key TEXT, validity INTEGER, uid INTEGER, imported_at TEXT, sender TEXT, subject TEXT, sent_date TEXT, message_id TEXT, body TEXT, body_status TEXT, status TEXT, note TEXT, rights_id INTEGER); INSERT INTO mail_messages VALUES('site','fixture',1,2,'now','old sender','old subject','date','<legacy>','old body','plain','working','existing note',12); PRAGMA user_version=1");$legacyDb=null;
    $legacyDb=splitIncomingDatabase($legacyRoot,false);$legacyRow=$legacyDb->query('SELECT * FROM mail_messages')->fetch();expect($legacyRow['body']==='old body'&&$legacyRow['status']==='working'&&$legacyRow['note']==='existing note'&&$legacyRow['rights_id']===12&&$legacyRow['attachments_json']==='[]'&&$legacyRow['folder']==='inbox','Existing V1 mailbox migration preserves rows');$legacyDb=null;
    splitIncomingUpdate($db,$config,44,101,'working','Keep note',7);
    $refreshed=splitIncomingRefreshLocal($db,$config,44,101,$mail+['to_header'=>'recipient@example.test']);
    $stored=splitIncomingRequireLocal($db,$config,44,101);expect($stored['note']==='Keep note'&&$stored['rights_id']===7&&$stored['status']==='working'&&count($refreshed['attachments'])===1,'Refresh preserves local workflow');
    reject(fn()=>splitIncomingRequireLocal($db,$config,99,101),'Unknown UIDVALIDITY allowed');
    splitIncomingUpdate($db,$config,44,101,'done','Keep note',7);
    splitIncomingUpdate($db,$config,44,100,'working','Review',12);$list=splitIncomingList($db,$config,'working',1);expect($list['total']===1&&$list['items'][0]['rights_id']===12,'Local association');
    splitIncomingUpdate($db,$config,44,100,'discarded','',null);$list=splitIncomingList($db,$config,'working',1);expect($list['total']===0,'Local discard');
    $row=$db->query("SELECT sender,subject,body FROM mail_messages WHERE validity=44 AND uid=100")->fetch();expect($row===['sender'=>'','subject'=>'','body'=>''],'Local discard erases personal fields');
    // Folder moves preserve the entire editorial record, including the original mail UID.
    $before=splitIncomingRequireLocal($db,$config,44,101);$counts=splitIncomingFolderCounts($db,$config);
    expect(splitIncomingMoveFolder($db,$config,44,101,'archive','inbox')==='archive','Archive');
    expect(splitIncomingMoveFolder($db,$config,44,101,'archive','inbox')==='archive','Repeated archive idempotent');
    $archived=splitIncomingRequireLocal($db,$config,44,101);expect($archived['status']===$before['status']&&$archived['note']===$before['note']&&$archived['rights_id']===$before['rights_id']&&$archived['body']===$before['body'],'Archive preserves content and workflow');
    expect(splitIncomingList($db,$config,'done',1,'inbox')['total']===0&&splitIncomingList($db,$config,'done',1,'archive')['total']===1,'Folder and status filters independent');
    expect(splitIncomingFolderCounts($db,$config)===['inbox'=>$counts['inbox']-1,'archive'=>1,'trash'=>0],'Folder counts');
    expect(splitIncomingMoveFolder($db,$config,44,101,'trash','archive')==='trash','Move archive to trash');
    expect(splitIncomingMoveFolder($db,$config,44,101,'trash','archive')==='trash','Repeated trash preserves origin');
    expect(splitIncomingRequireLocal($db,$config,44,101)['restore_folder']==='archive','Trash origin preserved');
    reject(fn()=>splitIncomingMoveFolder($db,$config,44,101,'archive','trash'),'Archive from trash without restore');
    expect(splitIncomingMoveFolder($db,$config,44,101,'restore','trash')==='archive','Restore trash to original archive');
    expect(splitIncomingMoveFolder($db,$config,44,101,'restore','trash')==='archive','Repeated restore does not move again');
    expect(splitIncomingMoveFolder($db,$config,44,101,'restore','archive')==='inbox','Restore archive to inbox');
    expect(splitIncomingMoveFolder($db,$config,44,101,'trash','inbox')==='trash','Move inbox to trash');
    expect(splitIncomingMoveFolder($db,$config,44,101,'restore','trash')==='inbox','Restore trash to original inbox');
    expect(splitIncomingFolderCounts($db,$config)===$counts,'Restored counts');
    $other=$config;$other['username']='other-account';reject(fn()=>splitIncomingMoveFolder($db,$other,44,101,'archive','inbox'),'Other mailbox moved');
    $other=$config;$other['site_id']='other-site';reject(fn()=>splitIncomingMoveFolder($db,$other,44,101,'trash','inbox'),'Other site moved');
    reject(fn()=>splitIncomingMoveFolder($db,$config,99,101,'archive','inbox'),'Unknown UIDVALIDITY moved');
    reject(fn()=>splitIncomingMoveFolder($db,$config,44,100,'restore','trash'),'Previously discarded message resurrected');
    reject(fn()=>splitIncomingMoveFolder($db,$config,44,101,'remove','inbox'),'Permanent-delete folder action accepted');
    // A real v2 row, including a previously discarded copy, is migrated losslessly on opening.
    $v2Root=$fixture.'/v2';mkdir($v2Root.'/private/state',0700,true);$v2=new PDO('sqlite:'.$v2Root.'/private/state/mail-inbox.sqlite');
    $v2->exec("CREATE TABLE mail_messages(site_id TEXT,mailbox_key TEXT,validity INTEGER,uid INTEGER,imported_at TEXT,sender TEXT,subject TEXT,sent_date TEXT,message_id TEXT,body TEXT,body_status TEXT,status TEXT,note TEXT,rights_id INTEGER,to_header TEXT,cc_header TEXT,reply_to TEXT,in_reply_to TEXT,references_header TEXT,attachments_json TEXT); PRAGMA user_version=2");
    $q=$v2->prepare('INSERT INTO mail_messages VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $q->execute([$config['site_id'],splitIncomingMailboxKey($config),7,8,'now','old sender','old subject','date','<old>','old body','plain','working','existing note',12,'to','cc','reply','id','refs','[]']);
    $q->execute([$config['site_id'],splitIncomingMailboxKey($config),7,9,'now','','','','','','not_available','discarded','',null,'','','','','','[]']);$q=$v2=null;
    $v2=splitIncomingDatabase($v2Root,false);$migrated=splitIncomingRequireLocal($v2,$config,7,8);
    expect($migrated['folder']==='inbox'&&$migrated['body']==='old body'&&$migrated['note']==='existing note'&&$migrated['rights_id']===12&&$migrated['cc_header']==='cc','Populated v2 migration preserves all fields');
    expect(splitIncomingFolderCounts($v2,$config)===['inbox'=>1,'archive'=>0,'trash'=>0],'Old discarded excluded from all folders');$v2=null;
    // Endpoint guard fixture: no actual CMS credentials or network access.
    $db=null;$web=$fixture.'/web';mkdir($web.'/public',0700,true);mkdir($web.'/core/app',0700,true);
    copy(dirname(__DIR__).'/public/admin-mail-inbox.php',$web.'/public/admin-mail-inbox.php');copy(dirname(__DIR__).'/core/app/split-mail-inbox.php',$web.'/core/app/split-mail-inbox.php');copy(dirname(__DIR__).'/core/app/split-mail-provider.php',$web.'/core/app/split-mail-provider.php');copy(dirname(__DIR__).'/core/app/split-mail-accounts.php',$web.'/core/app/split-mail-accounts.php');copy(dirname(__DIR__).'/core/app/split-mail-rich.php',$web.'/core/app/split-mail-rich.php');
    file_put_contents($web.'/core/app/split-runtime.php', '<?php function splitSecurityHeaders($admin){} function splitSiteInstance(){return ["site_id"=>"site"];} function splitCurrentUser(){return getenv("FIXTURE_ROLE")==="none"?null:["role_key"=>getenv("FIXTURE_ROLE"),"user_id"=>"fixture"]; } function splitRuntimeRoot(){return getenv("FIXTURE_ROOT");} function redirect($url){echo $url;exit;} function checkCsrf(){if(($_POST["csrf"]??null)!=="good"){http_response_code(403);exit("csrf rejected");}} function h($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,"UTF-8");} function csrfToken(){return "good";} function splitHtmlStart($site,$title,$admin){} function splitMailAdminTabs($tab){} function splitHtmlEnd($extra,$admin){}');
    file_put_contents($web.'/core/app/split-rights-requests.php','<?php function splitRightsRead(){return null;}');
    copy(dirname(__DIR__).'/core/app/split-mail-history.php',$web.'/core/app/split-mail-history.php');
    file_put_contents($web.'/core/app/split-mail.php','<?php function splitMailDatabase($create){return null;} function splitMailReplyId($value){if(!is_string($value)||!str_contains($value,"@"))return "";return $value;}');
    file_put_contents($web.'/core/app/split-mail-compose.php','<?php');
    file_put_contents($web.'/core/app/split-runtime.php',' function splitPublicAssetHref($name){return "assets/".$name;} function splitSiteConfig(){return ["site_id"=>"site"];}',FILE_APPEND);

    $runner=$web.'/guard.php';file_put_contents($runner,'<?php putenv("FIXTURE_ROLE=".$argv[1]);putenv("FIXTURE_ROOT=".$argv[2]);$_SERVER=["REQUEST_METHOD"=>"POST","HTTPS"=>$argv[3]];$_POST=["action"=>"save_password","password"=>"Another synthetic fixture secret","confirm"=>"1","csrf"=>$argv[4]];require __DIR__."/public/admin-mail-inbox.php";');
    $run=static function(array $args):string{$proc=proc_open([PHP_BINARY,...$args],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);expect(proc_close($proc)===0,'Endpoint guard: '.$err);return $out;};
    foreach([['none','on','good'],['editor','on','good'],['admin','off','good'],['admin','on','bad']] as [$role,$https,$csrf]){$out=$run([$runner,$role,$root,$https,$csrf]);expect(!str_contains($out,'Another synthetic fixture secret')&&splitIncomingPassword($root,$config)==='Replacement','Unauthorized password save');}
    $out=$run([$runner,'admin',$root,'on','good']);expect($out==='admin-mail-settings.php?saved=1'&&splitIncomingPassword($root,$config)==='Another synthetic fixture secret','Authorized password save or response');
    $moveRunner=$web.'/move.php';file_put_contents($moveRunner,'<?php putenv("FIXTURE_ROLE=".$argv[1]);putenv("FIXTURE_ROOT=".$argv[2]);$_SERVER=["REQUEST_METHOD"=>"POST","HTTPS"=>$argv[3]];$_GET=["folder"=>"inbox"];$_POST=["action"=>"move_folder","move"=>"archive","expected_folder"=>"inbox","validity"=>"44","uid"=>"101","csrf"=>$argv[4]];require __DIR__."/public/admin-mail-inbox.php";');
    foreach([['none','on','good'],['editor','on','good'],['admin','off','good'],['admin','on','bad']] as [$role,$https,$csrf]){ $out=$run([$moveRunner,$role,$root,$https,$csrf]);$db=splitIncomingDatabase($root,false);expect(splitIncomingRequireLocal($db,$config,44,101)['folder']==='inbox','Unauthorized folder operation');$db=null; }
    $out=$run([$moveRunner,'admin',$root,'on','good']);expect(str_contains($out,'folder=inbox')&&str_contains($out,'moved=archive'),'Authorized folder POST redirects to same folder');
    $db=splitIncomingDatabase($root,false);expect(splitIncomingRequireLocal($db,$config,44,101)['folder']==='archive','Authorized folder change persisted');$db=null;
    $out=$run([$moveRunner,'admin',$root,'on','good']);expect(str_contains($out,'moved=archive'),'Repeated authorized POST remains idempotent');
    // Render the actual three local views using fixture-only admin guards.
    $readRunner=$web.'/read.php';file_put_contents($readRunner,'<?php putenv("FIXTURE_ROLE=admin");putenv("FIXTURE_ROOT=".$argv[1]);$_SERVER=["REQUEST_METHOD"=>"GET","HTTPS"=>"on"];$_GET=["folder"=>$argv[2],"validity"=>"44","uid"=>"101"];require __DIR__."/public/admin-mail-inbox.php";');
    $html=$run([$readRunner,$root,'archive']);expect(str_contains($html,'Lokale Mailordner')&&str_contains($html,'In Posteingang wiederherstellen')&&str_contains($html,'Löschen (Papierkorb)'),'Archive view controls');
    $db=splitIncomingDatabase($root,false);splitIncomingMoveFolder($db,$config,44,101,'trash','archive');$db=null;
    $html=$run([$readRunner,$root,'trash']);expect(str_contains($html,'Wiederherstellen (Archiv)')&&!str_contains($html,'>Antworten</a>')&&!str_contains($html,'confirm_discard'),'Trash view restore only; no permanent delete');
    $db=splitIncomingDatabase($root,false);splitIncomingMoveFolder($db,$config,44,101,'restore','trash');splitIncomingMoveFolder($db,$config,44,101,'restore','archive');$db=null;
    $html=$run([$readRunner,$root,'inbox']);expect(str_contains($html,'>Archivieren</button>')&&str_contains($html,'Löschen (Papierkorb)')&&str_contains($html,'folder=archive')&&str_contains($html,'folder=trash')&&str_contains($html,'Gesprächsverlauf')&&str_contains($html,'cms-mail-chat-incoming'),'Inbox direct folder controls');
    $db=null;echo "Mail inbox tests passed.\n";
}finally{putenv($previous===false?'CMS_MAIL_SECRET_DIR':'CMS_MAIL_SECRET_DIR='.$previous);if(is_dir($fixture))removeFixture($fixture);}
