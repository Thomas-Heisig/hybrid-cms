<?php
declare(strict_types=1);

const SPLIT_INCOMING_LIMIT = 10;
const SPLIT_INCOMING_UID_WINDOW = 100;
const SPLIT_INCOMING_BODY_BYTES = 131072;
const SPLIT_INCOMING_TEXT_BYTES = 32768;
const SPLIT_INCOMING_MAX_ROWS = 10000;

function splitIncomingConfig(string $root,string $siteId): ?array
{
    foreach ([$root.'/private/state/mail-incoming-config.json',$root.'/content-data/site-config/mail-incoming.json'] as $path) {
        if(!file_exists($path)&&!is_link($path)) continue;
        if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>4096)throw new RuntimeException('Postfachkonfiguration nicht verfügbar.');
        $data=json_decode((string)file_get_contents($path,false,null,0,4097),true,8,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['site_id']??null)!==$siteId||($data['port']??null)!==993||($data['mailbox']??null)!=='INBOX'
            ||!is_string($data['host']??null)||strlen($data['host'])>253||!preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])\z/D',$data['host'])
            ||!str_contains($data['host'],'.')||filter_var($data['host'],FILTER_VALIDATE_IP)!==false
            ||!is_string($data['username']??null)||strlen($data['username'])>254||filter_var($data['username'],FILTER_VALIDATE_EMAIL)===false)throw new RuntimeException('Postfachkonfiguration ungültig.');
        return ['site_id'=>$siteId,'host'=>$data['host'],'port'=>993,'mailbox'=>'INBOX','username'=>$data['username']];
    }
    return null;
}
function splitIncomingSecureRequest(array $server): bool
{
    return in_array(strtolower((string)($server['HTTPS']??'')),['on','1'],true)
        || (PHP_SAPI==='cli-server'&&in_array($server['SERVER_NAME']??'',['127.0.0.1','::1'],true)&&in_array($server['REMOTE_ADDR']??'',['127.0.0.1','::1'],true));
}
function splitIncomingSecretDirectory(string $root,bool $create): ?string
{
    $configured=getenv('CMS_MAIL_SECRET_DIR');
    if(is_string($configured)&&$configured!==''){$directory=$configured;}
    elseif(PHP_OS_FAMILY==='Windows'){
        $base=getenv('LOCALAPPDATA');if(!is_string($base)||!is_dir($base))throw new RuntimeException('Geschützter lokaler Geheimnisspeicher fehlt.');
        $directory=$base.DIRECTORY_SEPARATOR.'cms-mail-'.substr(hash('sha256',strtolower($root)),0,24);
    }else{$directory=dirname($root).'/.cms-mail-'.substr(hash('sha256',$root),0,24);}
    $norm=static fn(string $p):string=>PHP_OS_FAMILY==='Windows'?strtolower(str_replace('/', '\\',rtrim($p,'/\\'))):rtrim($p,'/');
    if(is_link($directory))throw new RuntimeException('Geheimnisspeicher darf keine Verknüpfung sein.');
    if(!is_dir($directory)){
        if(!$create) return null;
        $parent=realpath(dirname($directory));if($parent===false||is_link(dirname($directory))||!is_dir($parent))throw new RuntimeException('Geschützter Speicher kann nicht angelegt werden.');
        $mask=umask(0077);try{if(!mkdir($directory,0700)&&!is_dir($directory))throw new RuntimeException('Geschützter Speicher kann nicht angelegt werden.');}finally{umask($mask);}
    }
    $resolved=realpath($directory);$instance=realpath($root);
    if($resolved===false||$instance===false||$norm($resolved)!==$norm($directory)||$norm($resolved)===$norm($instance)||str_starts_with($norm($resolved),$norm($instance).DIRECTORY_SEPARATOR)
        ||(PHP_OS_FAMILY!=='Windows'&&(fileperms($resolved)&0077)!==0))throw new RuntimeException('Geheimnisspeicher muss privat und außerhalb der Instanz liegen.');
    return $resolved;
}
function splitIncomingAtomicSecret(string $path,string $value):void
{
    if(is_link($path))throw new RuntimeException('Geschützter Speicher ungültig.');
    $mask=umask(0077);$temp=dirname($path).'/.mail-'.bin2hex(random_bytes(16));
    try{$f=fopen($temp,'xb');if($f===false)throw new RuntimeException('Geheimnis kann nicht gespeichert werden.');try{if(fwrite($f,$value)!==strlen($value)||!fflush($f))throw new RuntimeException('Geheimnis kann nicht gespeichert werden.');}finally{fclose($f);}
        if(PHP_OS_FAMILY!=='Windows'&&!chmod($temp,0600))throw new RuntimeException('Geheimnisschutz kann nicht gesetzt werden.');
        if(!rename($temp,$path))throw new RuntimeException('Geheimnis kann nicht atomar gespeichert werden.');
    }finally{if(is_file($temp))unlink($temp);umask($mask);}
}
function splitIncomingSecretReadFile(string $path,int $limit):?string
{
    if(!file_exists($path)&&!is_link($path))return null;
    if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>$limit||(PHP_OS_FAMILY!=='Windows'&&(fileperms($path)&0077)!==0))throw new RuntimeException('Geschützter Speicher ungültig.');
    $bytes=file_get_contents($path,false,null,0,$limit+1);if($bytes===false||strlen($bytes)>$limit)throw new RuntimeException('Geheimnis nicht lesbar.');return $bytes;
}
function splitIncomingAad(array $config):string{return implode('|',[$config['site_id'],$config['host'],$config['username'],'993','INBOX']);}
function splitIncomingStorePassword(string $root,array $config,string $password):void
{
    if($password===''||strlen($password)>1024||preg_match('/[\x00-\x1f\x7f]/',$password)||!function_exists('openssl_encrypt'))throw new InvalidArgumentException('Ungültiges Passwort oder Verschlüsselung nicht verfügbar.');
    $dir=splitIncomingSecretDirectory($root,true);if($dir===null)throw new RuntimeException('Geheimnisspeicher fehlt.');
    $keyPath=$dir.'/incoming.key';$secretPath=$dir.'/incoming.enc';$lockPath=$dir.'/incoming.lock';if(is_link($lockPath))throw new RuntimeException('Geheimnisspeicher ungültig.');
    $mask=umask(0077);try{$lock=fopen($lockPath,'c+b');}finally{umask($mask);}if($lock===false)throw new RuntimeException('Geheimnisspeicher gesperrt.');
    try{if(!flock($lock,LOCK_EX))throw new RuntimeException('Geheimnisspeicher gesperrt.');$key=splitIncomingSecretReadFile($keyPath,32);
        if($key===null){$key=random_bytes(32);splitIncomingAtomicSecret($keyPath,$key);}if(strlen($key)!==32)throw new RuntimeException('Geheimnisschlüssel ungültig.');
        $nonce=random_bytes(12);$tag='';$cipher=openssl_encrypt($password,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,splitIncomingAad($config));if($cipher===false||strlen($tag)!==16)throw new RuntimeException('Passwortverschlüsselung fehlgeschlagen.');
        splitIncomingAtomicSecret($secretPath,base64_encode($nonce.$tag.$cipher));
    }finally{fclose($lock);}
}
function splitIncomingPassword(string $root,array $config):?string
{
    $dir=splitIncomingSecretDirectory($root,false);if($dir===null)return null;
    $secret=splitIncomingSecretReadFile($dir.'/incoming.enc',2048);if($secret===null)return null;
    $key=splitIncomingSecretReadFile($dir.'/incoming.key',32);$raw=base64_decode($secret,true);if($key===null||strlen($key)!==32||$raw===false||strlen($raw)<29)throw new RuntimeException('Gespeichertes Passwort nicht lesbar.');
    $password=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),splitIncomingAad($config));
    if($password===false||$password==='')throw new RuntimeException('Gespeichertes Passwort nicht lesbar.');return $password;
}

/** Small TLS-only IMAP adapter. No STORE, APPEND, COPY, MOVE, DELETE, EXPUNGE or writable SELECT. */
final class SplitReadOnlyImap
{
    private int $counter=0;
    private float $deadline=0;
    /** @param resource $stream */
    public function __construct(private $stream){}
    public static function connect(array $config,string $password):self
    {
        if(!extension_loaded('openssl'))throw new RuntimeException('TLS nicht verfügbar.');
        $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$config['host'],'allow_self_signed'=>false,'SNI_enabled'=>true,
            'crypto_method'=>STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|(defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')?STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT:0)]]);
        $stream=@stream_socket_client('tls://'.$config['host'].':993',$errno,$error,5,STREAM_CLIENT_CONNECT,$context);
        if($stream===false)throw new RuntimeException('TLS-Verbindung zum Postfach fehlgeschlagen.');
        stream_set_timeout($stream,5);$client=new self($stream);
        try{$greeting=$client->line();if(!str_starts_with($greeting,'* OK'))throw new RuntimeException('Postfachbegrüßung ungültig.');
            $client->command('LOGIN '.self::quote($config['username']).' '.self::quote($password));return $client;
        }catch(Throwable $error){$client->close();throw new RuntimeException('Anmeldung am Postfach fehlgeschlagen. TLS, Zugangsdaten und Mailserver prüfen.');}
    }
    private static function quote(string $value):string{if(preg_match('/[\x00-\x1f\x7f]/',$value))throw new RuntimeException('IMAP-Eingabe ungültig.');return '"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';}
    private function line():string{if($this->deadline>0&&microtime(true)>$this->deadline)throw new RuntimeException('IMAP-Zeitlimit überschritten.');$line=fgets($this->stream,8194);if($line===false||!str_ends_with($line,"\r\n")||strlen($line)>8192)throw new RuntimeException('IMAP-Antwort unvollständig oder zu lang.');return substr($line,0,-2);}
    private function literal(int $length):string{$value='';while(strlen($value)<$length){if(microtime(true)>$this->deadline)throw new RuntimeException('IMAP-Zeitlimit überschritten.');$part=fread($this->stream,min(16384,$length-strlen($value)));if($part===false||$part==='')throw new RuntimeException('IMAP-Datenstrom unterbrochen.');$value.=$part;}return $value;}
    private function command(string $command,int $maxBytes=262144):array
    {
        $this->deadline=microtime(true)+12; $tag='M'.(++$this->counter);$payload=$tag.' '.$command."\r\n";if(fwrite($this->stream,$payload)!==strlen($payload))throw new RuntimeException('IMAP-Verbindung unterbrochen.');
        $lines=[];$literals=[];$total=0;
        for($i=0;$i<256;$i++){
            $line=$this->line();$total+=strlen($line);if($total>$maxBytes)throw new RuntimeException('IMAP-Antwort überschreitet das Limit.');
            if(str_starts_with($line,$tag.' ')){if(!preg_match('/\A'.preg_quote($tag,'/').' OK(?: |\z)/D',$line))throw new RuntimeException('IMAP-Befehl fehlgeschlagen.');$lines[]=$line;return ['text'=>implode(' ',$lines),'literals'=>$literals];}
            if(str_starts_with($line,'+')||str_starts_with($line,'* BYE'))throw new RuntimeException('IMAP-Antwort nicht unterstützt.');
            if(preg_match('/\{([0-9]{1,10})\}\z/D',$line,$m)){$length=(int)$m[1];$total+=$length;if($total>$maxBytes)throw new RuntimeException('IMAP-Literal überschreitet das Limit.');$lines[]=substr($line,0,-strlen($m[0])).' NIL';$literals[]=$this->literal($length);}else{$lines[]=$line;}
        }
        throw new RuntimeException('IMAP-Antwort überschreitet das Zeilenlimit.');
    }
    public function examine():array
    {
        $response=$this->command('EXAMINE INBOX');$text=$response['text'];
        if(!preg_match('/\[UIDVALIDITY ([1-9][0-9]{0,9})\]/i',$text,$v)||!preg_match('/\[UIDNEXT ([1-9][0-9]{0,9})\]/i',$text,$n)
            ||!str_contains(strtoupper($text),'[READ-ONLY]'))throw new RuntimeException('Schreibgeschütztes Postfach nicht bestätigt.');
        return ['validity'=>(int)$v[1],'next'=>(int)$n[1]];
    }
    public function search(int $start,int $end):array
    {
        if($start<1||$end<$start||$end-$start>=SPLIT_INCOMING_UID_WINDOW)throw new RuntimeException('UID-Bereich ungültig.');
        $response=$this->command('UID SEARCH UID '.$start.':'.$end,32768);$text=$response['text'];
        if(!preg_match('/\* SEARCH(?: ([0-9 ]+))?(?: M[0-9]+ OK)/i',$text,$m))throw new RuntimeException('UID-Suche nicht lesbar.');
        $uids=[];foreach(preg_split('/ +/',trim($m[1]??''),-1,PREG_SPLIT_NO_EMPTY)?:[] as $uid){if(!ctype_digit($uid)||(int)$uid<$start||(int)$uid>$end)throw new RuntimeException('UID-Suche außerhalb des Bereichs.');$uids[]=(int)$uid;}
        $uids=array_values(array_unique($uids));sort($uids,SORT_NUMERIC);return $uids;
    }
    private function fetch(int $uid,string $section,int $limit):array
    {
        if($uid<1)throw new RuntimeException('UID ungültig.');$response=$this->command('UID FETCH '.$uid.' (UID '.$section.')',$limit);
        if(!preg_match('/\bUID '.preg_quote((string)$uid,'/').'(?:\D|\z)/D',$response['text'])||!str_contains($response['text'],'FETCH'))throw new RuntimeException('UID-Antwort stimmt nicht überein.');return $response;
    }
    public function message(int $uid):array
    {
        $header=$this->fetch($uid,'BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID)]<0.16384>',32768);
        if(count($header['literals'])!==1||strlen($header['literals'][0])>16384||!str_contains(strtoupper($header['text']),'BODY[HEADER.FIELDS'))throw new RuntimeException('Kopfzeile nicht eindeutig zugeordnet.');
        $headers=splitIncomingHeaders($header['literals'][0]);
        $structure=$this->fetch($uid,'BODYSTRUCTURE',65536);$part=splitIncomingPlainPart(splitIncomingParseStructure($structure['text']));
        $body='';$bodyStatus='not_available';
        if($part!==null&&$part['size']===0){$bodyStatus='plain';}
        elseif($part!==null){$data=$this->fetch($uid,'BODY.PEEK['.$part['section'].']<0.'.SPLIT_INCOMING_BODY_BYTES.'>',SPLIT_INCOMING_BODY_BYTES+16384);
            if(count($data['literals'])!==1||strlen($data['literals'][0])!==$part['size']||!str_contains(strtoupper($data['text']),'BODY['.$part['section'].']<0>'))throw new RuntimeException('Textteil nicht vollständig zugeordnet.');
            $body=splitIncomingDecodeText($data['literals'][0],$part['encoding'],$part['charset']);$bodyStatus=strlen($body)>=SPLIT_INCOMING_TEXT_BYTES-4?'truncated':'plain';}
        return $headers+['body'=>$body,'body_status'=>$bodyStatus];
    }
    public function close():void{if(is_resource($this->stream))fclose($this->stream);}
}

function splitIncomingHeaders(string $header):array
{
    $unfolded=preg_replace('/\r?\n[\t ]+/',' ',$header)??'';$values=[];
    foreach(preg_split('/\r?\n/',$unfolded)?:[] as $line){if(preg_match('/\A(From|Subject|Date|Message-ID):\s*(.*)\z/i',$line,$m)&&!isset($values[strtolower($m[1])]))$values[strtolower($m[1])]=$m[2];}
    $decode=static function(string $value,int $limit):string{
        $decoded=@iconv_mime_decode(substr($value,0,8192),ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8');
        if(!is_string($decoded))$decoded=$value;return splitIncomingCleanText($decoded,$limit,false);
    };
    return ['sender'=>$decode($values['from']??'',500),'subject'=>$decode($values['subject']??'',500),
        'sent_date'=>$decode($values['date']??'',200),'message_id'=>$decode($values['message-id']??'',500)];
}
function splitIncomingCleanText(string $value,int $limit,bool $multiline=true):string
{
    if(!mb_check_encoding($value,'UTF-8'))$value=mb_convert_encoding($value,'UTF-8','UTF-8');
    $value=str_replace(["\r\n","\r"],"\n",$value);
    $value=preg_replace($multiline?'/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u':'/[\x00-\x1f\x7f]/u',' ',$value)??'';
    return trim(mb_strcut($value,0,$limit,'UTF-8'));
}
function splitIncomingParseStructure(string $text):array
{
    $start=stripos($text,'BODYSTRUCTURE (');if($start===false)throw new RuntimeException('MIME-Struktur nicht lesbar.');
    $i=$start+strlen('BODYSTRUCTURE ');$length=strlen($text);$tokens=0;
    $parse=function(int $depth)use(&$parse,&$i,$length,$text,&$tokens):mixed{
        if(++$tokens>2048||$depth>20)throw new RuntimeException('MIME-Struktur zu komplex.');
        while($i<$length&&ctype_space($text[$i]))$i++;
        if($i===$length)throw new RuntimeException('MIME-Struktur unvollständig.');
        if($text[$i]==='('){$i++;$result=[];while(true){while($i<$length&&ctype_space($text[$i]))$i++;if($i===$length)throw new RuntimeException('MIME-Struktur unvollständig.');if($text[$i]===')'){$i++;return $result;}$result[]=$parse($depth+1);}}
        if($text[$i]==='"'){$i++;$result='';while($i<$length){$char=$text[$i++];if($char==='"')return $result;if($char==='\\'){if($i===$length)throw new RuntimeException('MIME-Zeichenfolge unvollständig.');$char=$text[$i++];}$result.=$char;if(strlen($result)>8192)throw new RuntimeException('MIME-Zeichenfolge zu lang.');}throw new RuntimeException('MIME-Zeichenfolge unvollständig.');}
        $begin=$i;while($i<$length&&!ctype_space($text[$i])&&!str_contains('()',$text[$i]))$i++;if($i===$begin)throw new RuntimeException('MIME-Syntax ungültig.');
        $value=substr($text,$begin,$i-$begin);return strtoupper($value)==='NIL'?null:$value;
    };
    $result=$parse(0);if(!is_array($result))throw new RuntimeException('MIME-Struktur ungültig.');return $result;
}
function splitIncomingPlainPart(array $structure,string $section=''):?array
{
    if($structure===[])return null;
    if(is_array($structure[0])){
        $subtype='';$children=[];foreach($structure as $value){if(is_array($value)){$children[]=$value;}else{$subtype=strtoupper((string)$value);break;}}
        // Do not descend into attached messages or multipart attachments.
        $extensionIndex=count($children)+1;
        $params=$structure[$extensionIndex]??[];$disp=$structure[$extensionIndex+1]??null;
        if(splitIncomingAttachment($params,$disp))return null;
        foreach($children as $index=>$child){$part=splitIncomingPlainPart($child,($section===''?'':$section.'.').($index+1));if($part!==null)return $part;}
        return null;
    }
    if(strtoupper((string)($structure[0]??''))!=='TEXT'||strtoupper((string)($structure[1]??''))!=='PLAIN')return null;
    $params=$structure[2]??[];if(splitIncomingAttachment($params,$structure[9]??null))return null;
    $size=$structure[6]??null;if(!is_string($size)||!ctype_digit($size)||(int)$size>SPLIT_INCOMING_BODY_BYTES)return null;
    $charset='UTF-8';if(is_array($params))for($i=0;$i+1<count($params);$i+=2)if(strtoupper((string)$params[$i])==='CHARSET'&&is_string($params[$i+1]))$charset=$params[$i+1];
    $encoding=strtoupper((string)($structure[5]??''));if(!in_array($encoding,['7BIT','8BIT','BINARY','BASE64','QUOTED-PRINTABLE'],true))return null;
    return ['section'=>$section===''?'1':$section,'size'=>(int)$size,'encoding'=>$encoding,'charset'=>$charset];
}
function splitIncomingAttachment(mixed $params,mixed $disposition):bool
{
    if(is_array($disposition)&&in_array(strtoupper((string)($disposition[0]??'')),['ATTACHMENT'],true))return true;
    if(is_array($params))for($i=0;$i<count($params);$i+=2)if(in_array(strtoupper((string)$params[$i]),['NAME','FILENAME'],true))return true;
    return is_array($disposition)&&is_array($disposition[1]??null)&&splitIncomingAttachment($disposition[1],null);
}
function splitIncomingDecodeText(string $bytes,string $encoding,string $charset):string
{
    if($encoding==='BASE64'){$decoded=base64_decode($bytes,true);if($decoded===false)return ''; $bytes=$decoded;}
    elseif($encoding==='QUOTED-PRINTABLE')$bytes=quoted_printable_decode($bytes);
    if(!preg_match('/\A[A-Za-z0-9._-]{1,40}\z/D',$charset))$charset='UTF-8';
    try{$bytes=mb_convert_encoding($bytes,'UTF-8',$charset);}catch(ValueError){$bytes=mb_convert_encoding($bytes,'UTF-8','UTF-8');}
    return splitIncomingCleanText($bytes,SPLIT_INCOMING_TEXT_BYTES);
}
function splitIncomingDatabase(string $root,bool $create):?PDO
{
    $state=$root.'/private/state';$path=$state.'/mail-inbox.sqlite';
    if(!is_dir($state)||is_link($state)||is_link($path))throw new RuntimeException('Privater Posteingang nicht verfügbar.');
    if(!is_file($path)&&!$create)return null;
    if(file_exists($path)&&!is_file($path))throw new RuntimeException('Privater Posteingang ungültig.');
    $mask=umask(0077);try{$db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}finally{umask($mask);}
    $db->exec('PRAGMA busy_timeout=1000');$db->exec('PRAGMA secure_delete=ON');$version=(int)$db->query('PRAGMA user_version')->fetchColumn();
    if($version===0&&$create){$db->exec('BEGIN IMMEDIATE');try{if((int)$db->query('PRAGMA user_version')->fetchColumn()===0){
        if((int)$db->query("SELECT COUNT(*) FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'")->fetchColumn()!==0)throw new RuntimeException('Posteingangsschema ungültig.');
        $db->exec("CREATE TABLE mail_cursor(site_id TEXT NOT NULL, mailbox_key TEXT NOT NULL, validity INTEGER NOT NULL, next_uid INTEGER NOT NULL, last_sync TEXT NOT NULL, PRIMARY KEY(site_id,mailbox_key)) WITHOUT ROWID;
        CREATE TABLE mail_messages(site_id TEXT NOT NULL, mailbox_key TEXT NOT NULL, validity INTEGER NOT NULL, uid INTEGER NOT NULL, imported_at TEXT NOT NULL, sender TEXT NOT NULL, subject TEXT NOT NULL, sent_date TEXT NOT NULL, message_id TEXT NOT NULL, body TEXT NOT NULL, body_status TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'new' CHECK(status IN ('new','working','done','discarded')), note TEXT NOT NULL DEFAULT '', rights_id INTEGER, PRIMARY KEY(site_id,mailbox_key,validity,uid)) WITHOUT ROWID;
        CREATE INDEX mail_messages_status ON mail_messages(site_id,mailbox_key,status,imported_at); PRAGMA user_version=1");} $db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}}
    if((int)$db->query('PRAGMA user_version')->fetchColumn()!==1)throw new RuntimeException('Posteingangsschema nicht unterstützt.');return $db;
}
function splitIncomingMailboxKey(array $config):string{return hash('sha256',splitIncomingAad($config));}
function splitIncomingSync(PDO $db,array $config,object $client):array
{
    $site=$config['site_id'];$mailbox=splitIncomingMailboxKey($config);$cursor=$db->prepare('SELECT validity,next_uid FROM mail_cursor WHERE site_id=? AND mailbox_key=?');$cursor->execute([$site,$mailbox]);$old=$cursor->fetch();
    $status=$client->examine();$validity=$status['validity'];$next=$status['next'];if(!is_int($validity)||$validity<1||$validity>4294967295||!is_int($next)||$next<1||$next>4294967295)throw new RuntimeException('UID-Status ungültig.');
    $start=is_array($old)&&(int)$old['validity']===$validity?(int)$old['next_uid']:max(1,$next-SPLIT_INCOMING_UID_WINDOW);
    if($start>$next)throw new RuntimeException('Postfach-UID wurde unerwartet zurückgesetzt.');
    $end=min($next-1,$start+SPLIT_INCOMING_UID_WINDOW-1);$uids=$end>=$start?$client->search($start,$end):[];
    $new=0;$examined=0;$position=$start;$interrupted=false;$deadline=microtime(true)+15;
    $count=$db->prepare('SELECT COUNT(*) FROM mail_messages WHERE site_id=? AND mailbox_key=? AND status<>\'discarded\'');$count->execute([$site,$mailbox]);$stored=(int)$count->fetchColumn();
    $exists=$db->prepare('SELECT 1 FROM mail_messages WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=?');
    $insert=$db->prepare('INSERT OR IGNORE INTO mail_messages(site_id,mailbox_key,validity,uid,imported_at,sender,subject,sent_date,message_id,body,body_status) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    foreach($uids as $uid){if(!is_int($uid)||$uid<$position||$uid>$end)throw new RuntimeException('UID-Bereich ungültig.');if($examined>=SPLIT_INCOMING_LIMIT||microtime(true)>$deadline)break;
        $exists->execute([$site,$mailbox,$validity,$uid]);if($exists->fetchColumn()!==false){$position=$uid+1;$examined++;continue;}
        if($stored>=SPLIT_INCOMING_MAX_ROWS)throw new RuntimeException('Lokaler Posteingang voll; nicht benötigte Kopien entfernen.');
        try{$m=$client->message($uid);}catch(Throwable){$interrupted=true;break;}
        $insert->execute([$site,$mailbox,$validity,$uid,gmdate('Y-m-d\TH:i:s\Z'),splitIncomingCleanText($m['sender']??'',500,false),splitIncomingCleanText($m['subject']??'',500,false),splitIncomingCleanText($m['sent_date']??'',200,false),splitIncomingCleanText($m['message_id']??'',500,false),splitIncomingCleanText($m['body']??'',SPLIT_INCOMING_TEXT_BYTES),in_array($m['body_status']??'',['plain','truncated'],true)?$m['body_status']:'not_available']);
        $new+=$insert->rowCount();$stored+=$insert->rowCount();$position=$uid+1;$examined++;
    }
    if($examined===count($uids)&&!$interrupted)$position=max($position,$end+1);
    $save=$db->prepare('INSERT INTO mail_cursor(site_id,mailbox_key,validity,next_uid,last_sync) VALUES(?,?,?,?,?) ON CONFLICT(site_id,mailbox_key) DO UPDATE SET validity=excluded.validity,next_uid=excluded.next_uid,last_sync=excluded.last_sync');
    $save->execute([$site,$mailbox,$validity,$position,gmdate('Y-m-d\TH:i:s\Z')]);
    return ['imported'=>$new,'more'=>$position<$next,'interrupted'=>$interrupted,'new_validity'=>is_array($old)&&(int)$old['validity']!==$validity];
}
function splitIncomingRunSync(string $root,array $config,string $password):array
{
    $lockPath=$root.'/private/state/mail-incoming-sync.lock';if(is_link($lockPath))throw new RuntimeException('Posteingangssperre ungültig.');
    $mask=umask(0077);try{$lock=fopen($lockPath,'c+b');}finally{umask($mask);}if($lock===false)throw new RuntimeException('Posteingangssperre nicht verfügbar.');
    try{if(!flock($lock,LOCK_EX|LOCK_NB))throw new RuntimeException('Eine Synchronisation läuft bereits.');$client=SplitReadOnlyImap::connect($config,$password);
        try{return splitIncomingSync(splitIncomingDatabase($root,true),$config,$client);}finally{$client->close();}
    }finally{fclose($lock);}
}
function splitIncomingList(PDO $db,array $config,string $filter,int $page):array
{
    $where='WHERE site_id=? AND mailbox_key=? AND status<>\'discarded\'';$params=[$config['site_id'],splitIncomingMailboxKey($config)];
    if(in_array($filter,['new','working','done'],true)){$where.=' AND status=?';$params[]=$filter;}
    $count=$db->prepare('SELECT COUNT(*) FROM mail_messages '.$where);$count->execute($params);$total=(int)$count->fetchColumn();
    $page=max(1,min($page,max(1,(int)ceil($total/25))));$q=$db->prepare('SELECT * FROM mail_messages '.$where.' ORDER BY imported_at DESC,validity DESC,uid DESC LIMIT 25 OFFSET '.(($page-1)*25));$q->execute($params);
    return ['items'=>$q->fetchAll(),'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/25))];
}
function splitIncomingUpdate(PDO $db,array $config,int $validity,int $uid,string $status,string $note,?int $rightsId):void
{
    if($validity<1||$uid<1||!in_array($status,['new','working','done','discarded'],true)||strlen($note)>4000||($rightsId!==null&&$rightsId<1))throw new InvalidArgumentException('Eingangsdaten ungültig.');
    $params=[$status,splitIncomingCleanText($note,4000),$rightsId,$config['site_id'],splitIncomingMailboxKey($config),$validity,$uid];
    $sql='UPDATE mail_messages SET status=?,note=?,rights_id=?';if($status==='discarded'){$sql.=',sender=\'\',subject=\'\',sent_date=\'\',message_id=\'\',body=\'\',body_status=\'not_available\'';$params[1]='';$params[2]=null;}
    $query=$db->prepare($sql.' WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>\'discarded\'');$query->execute($params);
    if($query->rowCount()!==1)throw new InvalidArgumentException('Mailkopie nicht verfügbar.');
}
