<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-mail-provider.php';
// Isolated protocol fixture; no real SMTP connection, no mail() call.
function splitMailAddress(mixed $v):string{if(!is_string($v)||!filter_var($v,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$v))throw new InvalidArgumentException('bad address');return $v;}
function splitMailText(mixed $v,int $limit,bool $header=false):string{if(!is_string($v)||strlen($v)>$limit||($header&&preg_match('/[\r\n]/',$v)))throw new InvalidArgumentException('bad text');return $v;}
function splitMailReplyId(mixed $v):string{if($v===null||$v==='')return '';if(!is_string($v)||!preg_match('/\A<[^<>\r\n]+@[^<>\r\n]+>\z/D',$v))throw new InvalidArgumentException('bad thread');return $v;}
function expect(bool $ok,string $m):void{if(!$ok)throw new RuntimeException($m);}
function reject(callable $fn,string $m):void{try{$fn();}catch(Throwable){return;}throw new RuntimeException($m);}
foreach(['localhost','foo.local','127.0.0.1','[::1]','8.8.8.8','mail..example.test','-bad.test','a.example.test:465','mail.example.test.','user@mail.example.test']as $bad)reject(fn()=>splitMailProviderHost($bad),'Bad host accepted: '.$bad);
expect(splitMailProviderHost('MAIL.EXAMPLE.TEST')==='mail.example.test','DNS normalization');
foreach(['0.0.0.0','10.1.2.3','100.64.0.1','127.1.2.3','169.254.169.254','172.16.0.1','192.168.0.1','192.0.2.1','198.18.1.1','224.1.2.3','255.255.255.255','::','::1','::ffff:127.0.0.1','fc00::1','fe80::1','2001:db8::1','2002:7f00:1::1','64:ff9b::a9fe:a9fe']as $ip)expect(!splitMailPublicIp($ip),'Internal IP accepted: '.$ip);
expect(splitMailPublicIp('8.8.8.8')&&splitMailPublicIp('2606:4700:4700::1111'),'Public IP test');
expect(splitMailResolvePublicIps('mail.example.test',fn($host)=>['8.8.8.8','2606:4700:4700::1111'])===['8.8.8.8','2606:4700:4700::1111'],'DNS public answers');
reject(fn()=>splitMailResolvePublicIps('mail.example.test',fn()=>['8.8.8.8','127.0.0.1']),'Mixed DNS rebinding target accepted');
reject(fn()=>splitMailResolvePublicIps('mail.example.test',fn()=>[]),'Empty DNS accepted');
$ctx=stream_context_get_options(splitMailTlsContext('mail.example.test'))['ssl'];expect($ctx['verify_peer']&&$ctx['verify_peer_name']&&!$ctx['allow_self_signed']&&$ctx['peer_name']==='mail.example.test','TLS peer identity flags');
final class SmtpFixtureStream {
    public $context; public static bool $tls=false;public static bool $starttls=true;public static string $recipient='250 accepted';public static string $final='250 accepted';public static string $sent='';
    private string $buffer="220 fixture ready\r\n";private int $offset=0;
    function stream_open($path,$mode,$options,&$opened_path){return true;}
    function stream_read($count){$s=substr($this->buffer,$this->offset,$count);$this->offset+=strlen($s);return $s;}
    function stream_write($data){self::$sent.=$data;$this->offset=0;
        if(str_starts_with($data,'EHLO '))$this->buffer=self::$tls?"250-fixture\r\n250 AUTH PLAIN LOGIN\r\n":(self::$starttls?"250-fixture\r\n250 STARTTLS\r\n":"250 AUTH PLAIN\r\n");
        elseif($data==="STARTTLS\r\n")$this->buffer="220 upgrade\r\n";
        elseif(str_starts_with($data,'AUTH PLAIN ')){if(!self::$tls)throw new RuntimeException('Credential sent before TLS');$this->buffer="235 authenticated\r\n";}
        elseif(str_starts_with($data,'MAIL FROM:'))$this->buffer="250 sender\r\n";
        elseif(str_starts_with($data,'RCPT TO:'))$this->buffer=self::$recipient."\r\n";
        elseif($data==="DATA\r\n")$this->buffer="354 data\r\n";
        else $this->buffer=self::$final===''?'':self::$final."\r\n";
        return strlen($data);}
    function stream_eof(){return $this->buffer==='';}function stream_stat(){return [];}
}
stream_wrapper_register('smtpfixture',SmtpFixtureStream::class);
$draft=['from'=>'sender@example.test','to'=>'recipient@example.test','subject'=>'Fixture','body'=>'No real delivery','in_reply_to'=>'<id@example.test>'];
$open=static function(bool $starttls):SplitSmtpClient{SmtpFixtureStream::$tls=!$starttls;SmtpFixtureStream::$sent='';$client=new SplitSmtpClient(fopen('smtpfixture://test','r+b'));$client->handshake('example.test','account','fixture-password',$starttls,static function($stream):void{SmtpFixtureStream::$tls=true;});return $client;};
$client=$open(true);expect($client->send($draft)===true,'SMTP fake acceptance');$client->close();
expect(strpos(SmtpFixtureStream::$sent,'STARTTLS')<strpos(SmtpFixtureStream::$sent,'AUTH PLAIN')&&str_contains(SmtpFixtureStream::$sent,'In-Reply-To: <id@example.test>')&&str_contains(SmtpFixtureStream::$sent,'References: <id@example.test>'),'TLS before auth and safe threading');
SmtpFixtureStream::$starttls=false;reject(fn()=>$open(true),'SMTP downgrade accepted');expect(!str_contains(SmtpFixtureStream::$sent,'AUTH PLAIN'),'Auth sent on unencrypted connection');SmtpFixtureStream::$starttls=true;
SmtpFixtureStream::$recipient='550 rejected';$client=$open(false);expect($client->send($draft)===false&&!str_contains(SmtpFixtureStream::$sent,"DATA\r\n"),'Recipient rejection attempted message transfer');$client->close();SmtpFixtureStream::$recipient='250 accepted';
SmtpFixtureStream::$final='451 not accepted';$client=$open(false);expect($client->send($draft)===false,'Explicit server rejection not recognized');$client->close();
SmtpFixtureStream::$final='';$client=$open(false);reject(fn()=>$client->send($draft),'Lost final response treated as accepted/rejected');$client->close();
echo "Mail provider DNS/TLS/SMTP transport fixture passed.\n";
