<?php
declare(strict_types=1);

/** Only canonical public DNS names; the exact public answer is pinned for the TCP/TLS connection. */
function splitMailProviderHost(mixed $value):string
{
    if(!is_string($value)||strlen($value)>253||$value!==trim($value))throw new InvalidArgumentException('E-Mail-Servername ungültig.');
    $host=strtolower($value);$labels=explode('.',$host);
    if(count($labels)<2||filter_var($host,FILTER_VALIDATE_IP)!==false||in_array(end($labels),['local','localhost','internal','lan','home','onion','invalid'],true))throw new InvalidArgumentException('Nur öffentliche DNS-Servernamen sind erlaubt.');
    foreach($labels as $label)if(!preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D',$label))throw new InvalidArgumentException('E-Mail-Servername ungültig.');
    if(!preg_match('/[a-z]/',end($labels)))throw new InvalidArgumentException('Öffentlicher DNS-Servername erforderlich.');return $host;
}
function splitMailProviderUser(mixed $value):string
{
    if(!is_string($value)||!preg_match('/\A[\x21-\x7e]{1,254}\z/D',$value))throw new InvalidArgumentException('Postfach-Benutzername ungültig.');return $value;
}
function splitMailIpWithin(string $ip,string $network,int $bits):bool
{
    $a=inet_pton($ip);$b=inet_pton($network);if($a===false||$b===false||strlen($a)!==strlen($b))return false;
    $whole=intdiv($bits,8);$rest=$bits%8;if(substr($a,0,$whole)!==substr($b,0,$whole))return false;
    if($rest===0)return true;$mask=0xff<<(8-$rest)&0xff;return (ord($a[$whole])&$mask)===(ord($b[$whole])&$mask);
}
function splitMailPublicIp(string $ip):bool
{
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false){
        foreach([['0.0.0.0',8],['10.0.0.0',8],['100.64.0.0',10],['127.0.0.0',8],['169.254.0.0',16],['172.16.0.0',12],['192.0.0.0',24],['192.0.2.0',24],['192.88.99.0',24],['192.168.0.0',16],['198.18.0.0',15],['198.51.100.0',24],['203.0.113.0',24],['224.0.0.0',4],['240.0.0.0',4]] as [$network,$bits])if(splitMailIpWithin($ip,$network,$bits))return false;
        return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
    }
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)===false||!splitMailIpWithin($ip,'2000::',3))return false;
    foreach([['2001::',23],['2001:db8::',32],['2002::',16],['3fff::',20]] as [$network,$bits])if(splitMailIpWithin($ip,$network,$bits))return false;
    return filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)!==false;
}
function splitMailDnsAnswers(string $host):array
{
    $seen=[];$pending=[$host];$ips=[];
    while($pending!==[]){$name=array_shift($pending);if(isset($seen[$name]))continue;if(count($seen)>=6)throw new RuntimeException('E-Mail-DNS-Kette zu lang.');$seen[$name]=true;
        $records=@dns_get_record($name,DNS_A|DNS_AAAA|DNS_CNAME);if(!is_array($records)||count($records)>64)throw new RuntimeException('E-Mail-DNS-Auflösung fehlgeschlagen.');
        foreach($records as $record){$type=$record['type']??'';if($type==='A'&&is_string($record['ip']??null))$ips[]=$record['ip'];elseif($type==='AAAA'&&is_string($record['ipv6']??null))$ips[]=$record['ipv6'];elseif($type==='CNAME'&&is_string($record['target']??null))$pending[]=splitMailProviderHost(rtrim($record['target'],'.'));}
    }
    return array_values(array_unique($ips));
}
function splitMailResolvePublicIps(string $host,?callable $resolver=null):array
{
    $host=splitMailProviderHost($host);$ips=($resolver??'splitMailDnsAnswers')($host);
    if(!is_array($ips)||$ips===[]||count($ips)>32)throw new RuntimeException('Kein eindeutiges öffentliches E-Mail-DNS-Ziel.');
    foreach($ips as $ip)if(!is_string($ip)||!splitMailPublicIp($ip))throw new RuntimeException('Lokale, interne oder reservierte E-Mail-Netzwerkziele sind nicht erlaubt.');
    // Prefer IPv4 where IPv6 routing is unavailable; all answers have been independently validated.
    usort($ips,static fn(string $a,string $b):int=>str_contains($a,':')<=>str_contains($b,':'));return array_values(array_unique($ips));
}
function splitMailTlsContext(string $host):mixed
{
    return stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>splitMailProviderHost($host),'allow_self_signed'=>false,'SNI_enabled'=>true,
        'disable_compression'=>true,'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')?STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT:0)]]);
}
/** Connect numeric IP only, using the configured DNS identity for TLS; never resolve host again during connect. */
function splitMailProviderConnect(string $host,int $port,bool $implicitTls):mixed
{
    if(!extension_loaded('openssl')||(!in_array($port,[993,465],true)&&!($port===587&&!$implicitTls))||($port!==587&&!$implicitTls))throw new RuntimeException('TLS-E-Mail-Verbindung nicht unterstützt.');
    $ips=splitMailResolvePublicIps($host);$deadline=microtime(true)+8;
    foreach(array_slice($ips,0,3) as $ip){$remaining=$deadline-microtime(true);if($remaining<=0)break;
        $target=(str_contains($ip,':')?'['.$ip.']':$ip).':'.$port;$context=splitMailTlsContext($host);
        $stream=@stream_socket_client(($implicitTls?'tls://':'tcp://').$target,$errno,$error,min(4,$remaining),STREAM_CLIENT_CONNECT,$context);
        if(is_resource($stream)){stream_set_timeout($stream,5);return $stream;}
    }
    throw new RuntimeException('TLS-E-Mail-Verbindung fehlgeschlagen.');
}
function splitMailStartTls($stream):void
{
    $method=STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')?STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT:0);
    if(!is_resource($stream)||@stream_socket_enable_crypto($stream,true,$method)!==true)throw new RuntimeException('SMTP-TLS-Upgrade fehlgeschlagen.');
}

final class SplitSmtpClient
{
    private float $deadline=0;
    /** @param resource $stream */
    public function __construct(private $stream){}
    private function reply():array
    {
        $this->deadline=microtime(true)+12;$lines=[];$code=null;$bytes=0;
        for($i=0;$i<80;$i++){
            if(microtime(true)>$this->deadline)throw new RuntimeException('SMTP-Zeitlimit überschritten.');$line=fgets($this->stream,4098);
            if($line===false||!str_ends_with($line,"\r\n")||strlen($line)>4096||!preg_match('/\A([2-5][0-9]{2})([ -])(.*)\r\n\z/D',$line,$m))throw new RuntimeException('SMTP-Antwort ungültig.');
            $bytes+=strlen($line);if($bytes>32768)throw new RuntimeException('SMTP-Antwort zu groß.');$current=(int)$m[1];if($code===null)$code=$current;if($code!==$current)throw new RuntimeException('SMTP-Antwort widersprüchlich.');
            $lines[]=$m[3];if($m[2]===' ')return ['code'=>$code,'lines'=>$lines];
        }
        throw new RuntimeException('SMTP-Antwort zu lang.');
    }
    private function write(string $payload):void
    {
        $offset=0;$deadline=microtime(true)+12;$length=strlen($payload);
        while($offset<$length){if(microtime(true)>$deadline)throw new RuntimeException('SMTP-Schreibzeit überschritten.');$n=fwrite($this->stream,substr($payload,$offset,min(16384,$length-$offset)));if($n===false||$n===0)throw new RuntimeException('SMTP-Verbindung unterbrochen.');$offset+=$n;}
    }
    private function command(string $command):array
    {
        if(strlen($command)>4096||preg_match('/[\r\n\x00]/',$command))throw new RuntimeException('SMTP-Befehl ungültig.');$this->write($command."\r\n");return $this->reply();
    }
    private function requireCode(array $reply,array $expected):void{if(!in_array($reply['code'],$expected,true))throw new RuntimeException('SMTP-Server hat die Anmeldung oder TLS-Freigabe abgelehnt.');}
    public function handshake(string $domain,string $username,string $password,bool $startTls,?callable $upgrade=null):void
    {
        $domain=splitMailProviderHost($domain);$username=splitMailProviderUser($username);
        if($password===''||strlen($password)>1024||preg_match('/[\x00-\x1f\x7f]/',$password))throw new RuntimeException('SMTP-Zugangsdaten ungültig.');
        $this->requireCode($this->reply(),[220]);$hello=$this->command('EHLO '.$domain);$this->requireCode($hello,[250]);
        if($startTls){$offered=false;foreach($hello['lines'] as $line)if(preg_match('/\ASTARTTLS(?:\s|\z)/i',$line))$offered=true;if(!$offered)throw new RuntimeException('SMTP-Server bietet kein STARTTLS an.');
            $this->requireCode($this->command('STARTTLS'),[220]);($upgrade??'splitMailStartTls')($this->stream);
            $hello=$this->command('EHLO '.$domain);$this->requireCode($hello,[250]);}
        $mechanisms=[];foreach($hello['lines'] as $line)if(preg_match('/\AAUTH(?:=|\s+)(.*)\z/i',$line,$m))$mechanisms=array_merge($mechanisms,preg_split('/\s+/',strtoupper(trim($m[1])))?:[]);
        if(in_array('PLAIN',$mechanisms,true)){$this->requireCode($this->command('AUTH PLAIN '.base64_encode("\0".$username."\0".$password)),[235]);}
        elseif(in_array('LOGIN',$mechanisms,true)){$this->requireCode($this->command('AUTH LOGIN'),[334]);$this->requireCode($this->command(base64_encode($username)),[334]);$this->requireCode($this->command(base64_encode($password)),[235]);}
        else throw new RuntimeException('SMTP-Server bietet kein unterstütztes Passwortverfahren an.');
    }
    public static function connect(array $config,string $password):self
    {
        $port=$config['port'];if(!in_array($port,[465,587],true))throw new RuntimeException('SMTP-Port nicht unterstützt.');
        $stream=splitMailProviderConnect($config['host'],$port,$port===465);$client=new self($stream);
        try{$domain=substr($config['from'],strrpos($config['from'],'@')+1);$client->handshake($domain,$config['username'],$password,$port===587);return $client;}catch(Throwable $e){$client->close();throw new RuntimeException('Geschützte SMTP-Anmeldung fehlgeschlagen.');}
    }
    public function send(array $draft):bool
    {
        $from=splitMailAddress($draft['from']);$to=splitMailAddress($draft['to']);$subject=splitMailText($draft['subject'],1000,true);$body=splitMailText($draft['body'],20000);
        $reply=splitMailReplyId($draft['in_reply_to']??null);$thread=$reply===''?'':'In-Reply-To: '.$reply."\r\nReferences: ".$reply."\r\n";
        $domain=substr($from,strrpos($from,'@')+1);$encoded=mb_encode_mimeheader($subject,'UTF-8','B',"\r\n");
        require_once __DIR__.'/split-rights-mail-attachments.php';$mime=splitMailMime($draft);$mimeHeaders='';
        foreach($mime['headers'] as $name=>$value)$mimeHeaders.=$name.': '.$value."\r\n";
        $messageId=splitMailReplyId($draft['message_id']??null);if($messageId==='')$messageId='<'.bin2hex(random_bytes(16)).'@'.$domain.'>';
        $message='Date: '.gmdate('D, d M Y H:i:s').' +0000'."\r\n".'Message-ID: '.$messageId."\r\n"
            .'From: '.$from."\r\n".'To: '.$to."\r\n".'Subject: '.$encoded."\r\n".$thread.$mimeHeaders."\r\n".$mime['body'];
        // Before DATA the server cannot have accepted a message body; failures are explicit non-delivery.
        try{if($this->command('MAIL FROM:<'.$from.'>')['code']!==250)return false;
            if(!in_array($this->command('RCPT TO:<'.$to.'>')['code'],[250,251,252],true))return false;
            if($this->command('DATA')['code']!==354)return false;
        }catch(Throwable){return false;}
        // From this point an interrupted transport may have accepted the message; never retry implicitly.
        $this->write((preg_replace('/(?m)^\./','..',$message)??$message).".\r\n");$reply=$this->reply();
        if($reply['code']===250)return true;if($reply['code']>=400&&$reply['code']<=599)return false;throw new RuntimeException('SMTP-Annahme nicht eindeutig bestätigt.');
    }
    public function close():void{if(is_resource($this->stream))fclose($this->stream);}
}
