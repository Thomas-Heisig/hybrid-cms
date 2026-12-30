<?php
declare(strict_types=1);
require_once __DIR__ . '/split-mail-provider.php';
require_once __DIR__ . '/split-mail-accounts.php';
if(is_file(__DIR__.'/split-mail-mime.php'))require_once __DIR__.'/split-mail-mime.php';
require_once __DIR__.'/split-mail-rich.php';

const SPLIT_INCOMING_LIMIT = 10;
const SPLIT_INCOMING_UID_WINDOW = 100;
const SPLIT_INCOMING_BODY_BYTES = 131072;
const SPLIT_INCOMING_TEXT_BYTES = 32768;
const SPLIT_INCOMING_FULL_BODY_BYTES = 1048576;
const SPLIT_INCOMING_FULL_TEXT_BYTES = 500000;
const SPLIT_INCOMING_MAX_ROWS = 10000;

/** Safe diagnostic categories. No provider replies, credentials or message text leave the transport. */
final class SplitIncomingFailure extends RuntimeException {
    public function __construct(public readonly string $reason){parent::__construct('IMAP: '.$reason);}
}
function splitIncomingFailureText(Throwable $error):string {
    return match($error instanceof SplitIncomingFailure?$error->reason:'other'){
        'connect'=>'Verbindung zum Mailserver fehlgeschlagen. DNS, TLS-Zertifikat und Port 993 prüfen.',
        'authentication'=>'Anmeldung am Mailserver fehlgeschlagen. Benutzername und Passwort bzw. App-Passwort prüfen.',
        'readonly'=>'Der Mailserver hat kein eindeutig schreibgeschütztes Postfach bestätigt; Abruf abgebrochen.',
        'search'=>'Der Mailserver hat keine eindeutige UID-Suchantwort geliefert. Es wurden keine UIDs übersprungen.',
        'message'=>'Eine Nachrichtenantwort war unvollständig, zu groß oder nicht eindeutig zuordenbar. Bitte erneut abrufen.',
        'busy'=>'Ein anderer Abruf läuft bereits. Bitte kurz warten und erneut versuchen.',
        'storage'=>'Der lokale Posteingang ist nicht verfügbar oder voll. Lokalen Speicher prüfen.',
        'cursor'=>'Der Mailserver meldet einen unerwarteten UID-Stand. Der bisherige Abrufstand bleibt erhalten.',
        'password'=>'Kein passendes Postfachpasswort gespeichert. Posteingang in den Einstellungen verbinden.',
        default=>'Abruf oder Aktion nicht abgeschlossen. Verbindung und lokalen Posteingang prüfen. Der Mailserver wurde nicht verändert.'
    };
}

function splitIncomingConfig(string $root,string $siteId): ?array
{
    $paths=[splitMailAccountState($root).'/mail-incoming-config.json'];
    if(splitMailAccountId($root)===SPLIT_MAIL_PRIMARY_ACCOUNT)$paths[]=$root.'/content-data/site-config/mail-incoming.json';
    foreach ($paths as $path) {
        if(!file_exists($path)&&!is_link($path)) continue;
        if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>4096)throw new RuntimeException('Postfachkonfiguration nicht verfügbar.');
        $data=json_decode((string)file_get_contents($path,false,null,0,4097),true,8,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['site_id']??null)!==$siteId||($data['port']??null)!==993||($data['mailbox']??null)!=='INBOX')throw new RuntimeException('Postfachkonfiguration ungültig.');
        return splitMailAccountFields(['site_id'=>$siteId,'host'=>splitMailProviderHost($data['host']??null),'port'=>993,'mailbox'=>'INBOX','username'=>splitMailProviderUser($data['username']??null)],$root);
    }
    return null;
}
function splitIncomingSaveConfig(string $root,string $siteId,string $host,string $username,int $port=993):array
{
    if($port!==993||!preg_match('/\A[a-z0-9][a-z0-9._-]{0,62}\z/D',$siteId))throw new InvalidArgumentException('IMAP benötigt TLS auf Port 993.');
    $state=splitMailAccountState($root);if(!is_dir($state)||is_link($state))throw new RuntimeException('Privater Konfigurationsbereich nicht verfügbar.');
    $config=['site_id'=>$siteId,'host'=>splitMailProviderHost($host),'port'=>$port,'mailbox'=>'INBOX','username'=>splitMailProviderUser($username)];
    splitIncomingAtomicSecret($state.'/mail-incoming-config.json',json_encode($config,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));return splitMailAccountFields($config,$root);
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
    $account=splitMailAccountId($root);
    if($account!==SPLIT_MAIL_PRIMARY_ACCOUNT){
        $directory=$resolved.DIRECTORY_SEPARATOR.'account-'.hash('sha256',splitMailAccountRoot($root).'|'.$account);
        if(is_link($directory)||(file_exists($directory)&&!is_dir($directory)))throw new RuntimeException('Kontogeheimnisspeicher ungültig.');
        if(!is_dir($directory)){if(!$create)return null;$mask=umask(0077);try{if(!mkdir($directory,0700)&&!is_dir($directory))throw new RuntimeException('Kontogeheimnisspeicher fehlt.');}finally{umask($mask);}}
        $accountPath=realpath($directory);if($accountPath===false||$norm($accountPath)!==$norm($directory)||is_link($directory)||(PHP_OS_FAMILY!=='Windows'&&(fileperms($accountPath)&0077)!==0))throw new RuntimeException('Kontogeheimnisspeicher nicht privat.');
        return $accountPath;
    }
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
function splitIncomingAad(array $config):string{return implode('|',[$config['site_id'],$config['host'],$config['username'],'993','INBOX']).(isset($config['mail_account'])?'|'.$config['mail_account']:'');}
function splitIncomingStorePassword(string $root,array $config,string $password):void
{
    splitMailAccountAssert($config,$root);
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
    splitMailAccountAssert($config,$root);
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
        if(($config['port']??null)!==993)throw new RuntimeException('IMAP-Port nicht unterstützt.');
        try{$stream=splitMailProviderConnect($config['host'],993,true);}catch(Throwable){throw new SplitIncomingFailure('connect');}$client=new self($stream);
        try{$greeting=$client->line();if(!preg_match('/\A\* OK(?: |\z)/iD',$greeting))throw new RuntimeException('Postfachbegrüßung ungültig.');
            $client->command('LOGIN '.self::quote($config['username']).' '.self::quote($password));return $client;
        }catch(Throwable $error){$client->close();throw new SplitIncomingFailure('authentication');}
    }
    private static function quote(string $value):string{if(preg_match('/[\x00-\x1f\x7f]/',$value))throw new RuntimeException('IMAP-Eingabe ungültig.');return '"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"';}
    private function line():string{if($this->deadline>0&&microtime(true)>$this->deadline)throw new RuntimeException('IMAP-Zeitlimit überschritten.');$line=fgets($this->stream,8194);if($line===false||!str_ends_with($line,"\r\n")||strlen($line)>8192)throw new RuntimeException('IMAP-Antwort unvollständig oder zu lang.');return substr($line,0,-2);}
    private function literal(int $length):string{$value='';while(strlen($value)<$length){if(microtime(true)>$this->deadline)throw new RuntimeException('IMAP-Zeitlimit überschritten.');$part=fread($this->stream,min(16384,$length-strlen($value)));if($part===false||$part==='')throw new RuntimeException('IMAP-Datenstrom unterbrochen.');$value.=$part;}return $value;}
    private function command(string $command,int $maxBytes=262144):array
    {
        $this->deadline=microtime(true)+12; $tag='M'.(++$this->counter);$payload=$tag.' '.$command."\r\n";
        $offset=0;while($offset<strlen($payload)){if(microtime(true)>$this->deadline)throw new RuntimeException('IMAP-Schreibzeit überschritten.');$written=fwrite($this->stream,substr($payload,$offset));if($written===false||$written===0)throw new RuntimeException('IMAP-Verbindung unterbrochen.');$offset+=$written;}
        $responses=[];$frame=null;$total=0;
        for($i=0;$i<256;$i++){
            $line=$this->line();$total+=strlen($line);if($total>$maxBytes)throw new RuntimeException('IMAP-Antwort überschreitet das Limit.');
            if(str_starts_with($line,$tag.' ')){
                if($frame!==null||!preg_match('/\A'.preg_quote($tag,'/').' OK(?: |\z)/iD',$line))throw new RuntimeException('IMAP-Befehl fehlgeschlagen.');
                return ['tag'=>$tag,'completion'=>$line,'responses'=>$responses];
            }
            if($frame===null){
                if(!str_starts_with($line,'* ')||preg_match('/\A\* BYE(?: |\z)/iD',$line))throw new RuntimeException('IMAP-Antwort nicht unterstützt.');
                $frame=['text'=>'','literals'=>[]];
            }
            if(preg_match('/\{([0-9]{1,10})\}\z/D',$line,$m)){
                $length=(int)$m[1];$total+=$length;if($total>$maxBytes)throw new RuntimeException('IMAP-Literal überschreitet das Limit.');
                $frame['text'].=($frame['text']===''?'':' ').substr($line,0,-strlen($m[0])).' NIL';
                $frame['literals'][]=$this->literal($length);
            }else{
                $frame['text'].=($frame['text']===''?'':' ').$line;
                $responses[]=$frame;$frame=null;
            }
        }
        throw new RuntimeException('IMAP-Antwort überschreitet das Zeilenlimit.');
    }
    public function examine():array
    {
        try{$response=$this->command('EXAMINE INBOX');}catch(Throwable){throw new SplitIncomingFailure('readonly');}
        // UID response codes must be server status responses, not text in a FETCH or message literal.
        $codes=[];foreach($response['responses'] as $frame)if(preg_match('/\A\* OK(?: |\z)/iD',$frame['text']))$codes[]=$frame['text'];
        $codes[]=$response['completion'];$text=implode(' ',$codes);
        if(!preg_match('/\[UIDVALIDITY ([1-9][0-9]{0,9})\]/i',$text,$v)||!preg_match('/\[UIDNEXT ([1-9][0-9]{0,9})\]/i',$text,$n)
            ||!preg_match('/\A'.preg_quote($response['tag'],'/').' OK \[READ-ONLY\](?: |\z)/iD',$response['completion']))throw new SplitIncomingFailure('readonly');
        return ['validity'=>(int)$v[1],'next'=>(int)$n[1]];
    }
    public function search(int $start,int $end):array
    {
        if($start<1||$end<$start||$end-$start>=SPLIT_INCOMING_UID_WINDOW)throw new SplitIncomingFailure('search');
        try{$response=$this->command('UID SEARCH UID '.$start.':'.$end,32768);}catch(Throwable){throw new SplitIncomingFailure('search');}
        $matches=[];foreach($response['responses'] as $frame)if(preg_match('/\A\* (?:SEARCH|ESEARCH)(?:[ \t]|\z)/iD',$frame['text']))$matches[]=$frame;
        if(count($matches)!==1||$matches[0]['literals']!==[])throw new SplitIncomingFailure('search');
        $text=$matches[0]['text'];$uids=[];$count=null;
        if(preg_match('/\A\* SEARCH(?:[ \t]+([0-9]+(?:[ \t]+[0-9]+)*))?(?:[ \t]+\(MODSEQ [0-9]+\))?[ \t]*\z/iD',$text,$m)){
            foreach(preg_split('/[ \t]+/',trim($m[1]??''),-1,PREG_SPLIT_NO_EMPTY)?:[] as $uid)$uids[]=(int)$uid;
        }elseif(preg_match('/\A\* ESEARCH(?: \(TAG "([A-Z0-9]+)"\))? UID(?:[ \t]+(.+))?[ \t]*\z/iD',$text,$m)){
            if(($m[1]??'')!==''&&$m[1]!==$response['tag'])throw new SplitIncomingFailure('search');
            $tokens=preg_split('/[ \t]+/',trim($m[2]??''),-1,PREG_SPLIT_NO_EMPTY)?:[];$seen=[];
            if(count($tokens)%2!==0)throw new SplitIncomingFailure('search');
            for($i=0;$i<count($tokens);$i+=2){$field=strtoupper($tokens[$i]);$value=$tokens[$i+1];
                if(isset($seen[$field]))throw new SplitIncomingFailure('search');$seen[$field]=$value;
                if($field==='ALL'){
                    foreach(explode(',',$value) as $range){
                        if(!preg_match('/\A([1-9][0-9]{0,9})(?::([1-9][0-9]{0,9}))?\z/D',$range,$r))throw new SplitIncomingFailure('search');
                        $a=(int)$r[1];$z=(int)($r[2]??$r[1]);if(min($a,$z)<$start||max($a,$z)>$end)throw new SplitIncomingFailure('search');
                        foreach(range(min($a,$z),max($a,$z)) as $uid){$uids[]=$uid;if(count($uids)>SPLIT_INCOMING_UID_WINDOW)throw new SplitIncomingFailure('search');}
                    }
                }elseif(in_array($field,['COUNT','MIN','MAX','MODSEQ'],true)&&ctype_digit($value)&&strlen($value)<=20){
                    if($field==='COUNT')$count=(int)$value;
                }else throw new SplitIncomingFailure('search');
            }
            if(!isset($seen['ALL'])&&(($count??0)!==0||isset($seen['MIN'])||isset($seen['MAX'])))throw new SplitIncomingFailure('search');
            if(isset($seen['MIN'])&&($uids===[]||min($uids)!==(int)$seen['MIN']))throw new SplitIncomingFailure('search');
            if(isset($seen['MAX'])&&($uids===[]||max($uids)!==(int)$seen['MAX']))throw new SplitIncomingFailure('search');
        }else throw new SplitIncomingFailure('search');
        foreach($uids as $uid)if($uid<$start||$uid>$end)throw new SplitIncomingFailure('search');
        $uids=array_values(array_unique($uids));sort($uids,SORT_NUMERIC);
        if(count($uids)>SPLIT_INCOMING_UID_WINDOW||($count!==null&&$count!==count($uids)))throw new SplitIncomingFailure('search');return $uids;
    }
    /** Read the outer UID attribute, never quoted or nested MIME text. */
    private static function fetchInfo(string $text):?array
    {
        if(!preg_match('/\A\* [1-9][0-9]* FETCH \(/iD',$text,$m))return null;
        $depth=1;$brackets=0;$uid=null;$attributes=[];$length=strlen($text);
        for($i=strlen($m[0]);$i<$length;$i++){
            $char=$text[$i];
            if($char==='"'){for($i++;$i<$length;$i++){if($text[$i]==='\\'){$i++;continue;}if($text[$i]==='"')break;}if($i>=$length)throw new SplitIncomingFailure('message');continue;}
            if($char==='['){$brackets++;continue;}if($char===']'){if($brackets===0)throw new SplitIncomingFailure('message');$brackets--;continue;}
            if($brackets>0)continue;
            if($char==='('){$depth++;continue;}
            if($char===')'){if(--$depth===0){if(trim(substr($text,$i+1))!=='')throw new SplitIncomingFailure('message');return ['uid'=>$uid,'attributes'=>$attributes];}continue;}
            if($depth===1&&($i===strlen($m[0])||ctype_space($text[$i-1]))){
                if(preg_match('/\GUID[ \t]+([1-9][0-9]{0,9})(?=[ \t)])/i',$text,$match,0,$i)){
                    if($uid!==null)throw new SplitIncomingFailure('message');$uid=(int)$match[1];$i+=strlen($match[0])-1;continue;
                }
                if(preg_match('/\GBODYSTRUCTURE(?=[ \t]+\()/i',$text,$match,0,$i)){$attributes[]='BODYSTRUCTURE';$i+=strlen($match[0])-1;continue;}
                if(preg_match('/\GBODY\[([^\]\r\n]{1,2048})\](?:<([0-9]+)>)?/i',$text,$match,0,$i)){
                    $attributes[]=strtoupper($match[0]);$i+=strlen($match[0])-1;continue;
                }
            }
        }
        throw new SplitIncomingFailure('message');
    }
    private function fetch(int $uid,string $section,int $limit):array
    {
        if($uid<1)throw new SplitIncomingFailure('message');
        try{$response=$this->command('UID FETCH '.$uid.' (UID '.$section.')',$limit);}catch(Throwable){throw new SplitIncomingFailure('message');}
        $header=str_starts_with($section,'BODY.PEEK[HEADER.FIELDS');
        $needle=$section==='BODYSTRUCTURE'?'BODYSTRUCTURE':($header?'BODY[HEADER.FIELDS ':'BODY['.substr($section,10,strpos($section,']')-10).']<0>');
        $matches=[];foreach($response['responses'] as $frame){$info=self::fetchInfo($frame['text']);if(($info['uid']??null)!==$uid)continue;
            foreach($info['attributes'] as $attribute)if(($header&&str_starts_with($attribute,$needle)&&str_ends_with($attribute,']<0>'))||(!$header&&$attribute===$needle)){$matches[]=$frame;break;}
        }
        if(count($matches)!==1)throw new SplitIncomingFailure('message');return $matches[0];
    }
    private function structure(int $uid):array
    {
        return splitIncomingParseStructure($this->fetch($uid,'BODYSTRUCTURE',65536)['text']);
    }
    private function partBytes(int $uid,string $section,int $size,int $limit):string
    {
        if(!preg_match('/\A[1-9][0-9]*(?:\.[1-9][0-9]*){0,19}\z/D',$section)||$size<0||$size>$limit)throw new RuntimeException('MIME-Teil ungültig oder zu groß.');
        if($size===0)return '';
        $data=$this->fetch($uid,'BODY.PEEK['.$section.']<0.'.$size.'>',$size+16384);
        if(count($data['literals'])!==1||strlen($data['literals'][0])!==$size||!str_contains(strtoupper($data['text']),'BODY['.$section.']<0>'))throw new RuntimeException('MIME-Teil nicht vollständig zugeordnet.');
        return $data['literals'][0];
    }
    public function message(int $uid,bool $full=false):array
    {
        $header=$this->fetch($uid,'BODY.PEEK[HEADER.FIELDS (FROM SUBJECT DATE MESSAGE-ID TO CC REPLY-TO IN-REPLY-TO REFERENCES)]<0.16384>',32768);
        if(count($header['literals'])!==1||strlen($header['literals'][0])>16384||!str_contains(strtoupper($header['text']),'BODY[HEADER.FIELDS'))throw new RuntimeException('Kopfzeile nicht eindeutig zugeordnet.');
        $headers=splitIncomingHeaders($header['literals'][0]);$structure=$this->structure($uid);
        $wireLimit=$full?SPLIT_INCOMING_FULL_BODY_BYTES:SPLIT_INCOMING_BODY_BYTES;$textLimit=$full?SPLIT_INCOMING_FULL_TEXT_BYTES:SPLIT_INCOMING_TEXT_BYTES;
        $part=splitIncomingTextPartType($structure,'PLAIN','',$wireLimit);if($part===null&&function_exists('splitMailMimeHtmlText'))$part=splitIncomingTextPartType($structure,'HTML','',$wireLimit);
        $body='';$bodyStatus='not_available';
        if($part!==null){$body=splitIncomingDecodeText($this->partBytes($uid,$part['section'],$part['size'],$wireLimit),$part['encoding'],$part['charset'],($part['format']??'PLAIN')==='HTML',$textLimit);
            $bodyStatus=strlen($body)>=$textLimit-4?'truncated':'plain';}
        $result=$headers+['body'=>$body,'body_status'=>$bodyStatus,'body_limit'=>$textLimit,'attachments'=>splitIncomingAttachments($structure)];
        // Only the explicit full-message request may fetch HTML or inline images.
        if($full){try{$result['rich']=$this->richMessage($uid,$structure);}catch(Throwable){$result['rich']=null;}}
        return $result;
    }
    private function richMessage(int $uid,array $structure):?array
    {
        $part=splitIncomingTextPartType($structure,'HTML','',SPLIT_MAIL_RICH_HTML_LIMIT);
        if($part===null||!class_exists(DOMDocument::class))return null;
        $html=splitMailMimeUtf8(splitMailMimeDecode($this->partBytes($uid,$part['section'],$part['size'],SPLIT_MAIL_RICH_HTML_LIMIT),$part['encoding'],SPLIT_MAIL_RICH_HTML_LIMIT),$part['charset']);
        $candidates=[];
        foreach(splitIncomingAttachments($structure,true) as $candidate){
            $cid=$candidate['content_id']??null;if($cid===null)continue;
            $candidates[$cid][]=$candidate;
        }
        $budget=SPLIT_MAIL_INLINE_TOTAL_LIMIT;$attempts=0;$deadline=microtime(true)+12;
        return splitMailRichRender($html,function(string $cid)use($uid,$part,$candidates,&$budget,&$attempts,$deadline):?string{
            $matches=$candidates[$cid]??[];
            if(count($matches)!==1||++$attempts>SPLIT_MAIL_INLINE_COUNT||microtime(true)>$deadline)return null;
            $image=$matches[0];
            if($image['related_scope']!==$part['related_scope']||!in_array($image['mime_type'],['image/png','image/jpeg','image/gif','image/webp'],true)||$image['byte_size']>min($budget,SPLIT_MAIL_INLINE_WIRE_LIMIT))return null;
            $budget-=$image['byte_size'];
            try{
                $raw=$this->partBytes($uid,$image['part_id'],$image['byte_size'],SPLIT_MAIL_INLINE_WIRE_LIMIT);
                return splitMailRichRaster(splitMailMimeDecode($raw,$image['encoding'],1048576),$image['mime_type']);
            }catch(Throwable){return null;}
        });
    }
    public function attachment(int $uid,string $partId):array
    {
        $structure=$this->structure($uid);$parts=splitIncomingAttachments($structure,true);$selected=null;
        foreach($parts as $part)if(hash_equals($part['part_id'],$partId)){$selected=$part;break;}
        if($selected===null||$selected['byte_size']>14700000||!function_exists('splitMailMimeDecode'))throw new RuntimeException('Anhang nicht verfügbar oder zu groß.');
        $raw=$this->partBytes($uid,$selected['part_id'],$selected['byte_size'],14700000);
        $bytes=splitMailMimeDecode($raw,$selected['encoding'],10485760);
        return ['filename'=>$selected['filename'],'mime_type'=>$selected['mime_type'],'bytes'=>$bytes,'byte_size'=>strlen($bytes)];
    }
    public function close():void{if(is_resource($this->stream))fclose($this->stream);}
}

function splitIncomingHeaders(string $header):array
{
    $unfolded=preg_replace('/\r?\n[\t ]+/',' ',$header)??'';$values=[];
    foreach(preg_split('/\r?\n/',$unfolded)?:[] as $line){if(preg_match('/\A(From|Subject|Date|Message-ID|To|Cc|Reply-To|In-Reply-To|References):\s*(.*)\z/i',$line,$m)&&!isset($values[strtolower($m[1])]))$values[strtolower($m[1])]=$m[2];}
    $decode=static function(string $value,int $limit):string{
        $decoded=@iconv_mime_decode(substr($value,0,8192),ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8');
        if(!is_string($decoded))$decoded=$value;return splitIncomingCleanText($decoded,$limit,false);
    };
    return ['sender'=>$decode($values['from']??'',500),'subject'=>$decode($values['subject']??'',500),
        'sent_date'=>$decode($values['date']??'',200),'message_id'=>$decode($values['message-id']??'',500),
        'to_header'=>$decode($values['to']??'',1000),'cc_header'=>$decode($values['cc']??'',1000),'reply_to'=>$decode($values['reply-to']??'',500),
        'in_reply_to'=>$decode($values['in-reply-to']??'',500),'references_header'=>$decode($values['references']??'',2000)];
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
function splitIncomingPlainPart(array $structure,string $section=''):?array{return splitIncomingTextPartType($structure,'PLAIN',$section);}
function splitIncomingTextPartType(array $structure,string $format,string $section='',int $maxBytes=SPLIT_INCOMING_BODY_BYTES,?string $relatedScope=null):?array
{
    if($structure===[])return null;
    if(is_array($structure[0])){
        $subtype='';$children=[];foreach($structure as $value){if(is_array($value)){$children[]=$value;}else{$subtype=strtoupper((string)$value);break;}}
        // Do not descend into attached messages or multipart attachments.
        $extensionIndex=count($children)+1;
        $params=$structure[$extensionIndex]??[];$disp=$structure[$extensionIndex+1]??null;
        if(splitIncomingAttachment($params,$disp))return null;
        if($subtype==='RELATED'){
            $relatedScope=$section;
            // RELATED's declared root (or first child) owns the presentation.
            // Do not mistake unrelated attached text/HTML for the actual message.
            if($format==='HTML'){
                $start=splitMailRichCid((string)(splitIncomingParameterMap($params)['start']??''));
                if($start!==null){
                    $matches=[];foreach($children as $index=>$child)if(!is_array($child[0]??null)&&splitMailRichCid(is_string($child[3]??null)?$child[3]:'')===$start)$matches[$index]=$child;
                    if(count($matches)!==1)return null;$children=$matches;
                }else $children=array_slice($children,0,1,true);
            }
        }
        if($format==='HTML'&&$subtype==='ALTERNATIVE')$children=array_reverse($children,true);
        foreach($children as $index=>$child){$part=splitIncomingTextPartType($child,$format,($section===''?'':$section.'.').($index+1),$maxBytes,$relatedScope);if($part!==null)return $part;}
        return null;
    }
    if(strtoupper((string)($structure[0]??''))!=='TEXT'||strtoupper((string)($structure[1]??''))!==$format)return null;
    $params=$structure[2]??[];if(splitIncomingAttachment($params,$structure[9]??null))return null;
    $size=$structure[6]??null;if(!is_string($size)||!ctype_digit($size)||(int)$size>$maxBytes)return null;
    $charset='UTF-8';if(is_array($params))for($i=0;$i+1<count($params);$i+=2)if(strtoupper((string)$params[$i])==='CHARSET'&&is_string($params[$i+1]))$charset=$params[$i+1];
    $encoding=strtoupper((string)($structure[5]??''));if(!in_array($encoding,['7BIT','8BIT','BINARY','BASE64','QUOTED-PRINTABLE'],true))return null;
    return ['section'=>$section===''?'1':$section,'size'=>(int)$size,'encoding'=>$encoding,'charset'=>$charset,'format'=>$format,'related_scope'=>$relatedScope];
}
function splitIncomingAttachment(mixed $params,mixed $disposition):bool
{
    if(is_array($disposition)&&in_array(strtoupper((string)($disposition[0]??'')),['ATTACHMENT'],true))return true;
    if(is_array($params))for($i=0;$i<count($params);$i+=2)if(preg_match('/\A(?:NAME|FILENAME)(?:\*[^\r\n]*)?\z/D',strtoupper((string)$params[$i]))===1)return true;
    return is_array($disposition)&&is_array($disposition[1]??null)&&splitIncomingAttachment($disposition[1],null);
}
function splitIncomingParameterMap(mixed $params):array
{
    $result=[];if(is_array($params))for($i=0;$i+1<count($params);$i+=2)if(is_string($params[$i])&&is_string($params[$i+1]))$result[strtolower($params[$i])]=$params[$i+1];return $result;
}
function splitIncomingAttachments(array $structure,bool $includeEncoding=false,string $section='',?string $relatedScope=null):array
{
    if($structure===[])return [];
    if(is_array($structure[0])){$children=[];$subtype='';foreach($structure as $value){if(is_array($value))$children[]=$value;else{$subtype=strtoupper((string)$value);break;}}
        if($subtype==='RELATED')$relatedScope=$section;
        $parts=[];foreach($children as $index=>$child){$parts=array_merge($parts,splitIncomingAttachments($child,$includeEncoding,($section===''?'':$section.'.').($index+1),$relatedScope));if(count($parts)>128)throw new RuntimeException('Zu viele MIME-Anhänge.');}return $parts;}
    $type=strtoupper((string)($structure[0]??''));$subtype=strtoupper((string)($structure[1]??''));$params=splitIncomingParameterMap($structure[2]??[]);
    $dispIndex=$type==='TEXT'?9:($type==='MESSAGE'&&$subtype==='RFC822'?11:8);$disp=$structure[$dispIndex]??null;$disposition=is_array($disp)?strtolower((string)($disp[0]??'')):'';
    $dispParams=splitIncomingParameterMap(is_array($disp)?($disp[1]??[]):[]);
    $name=function_exists('splitMailMimeParam')?splitMailMimeParam($dispParams,'filename'):($dispParams['filename']??'');
    if($name==='')$name=function_exists('splitMailMimeParam')?splitMailMimeParam($params,'name'):($params['name']??'');
    $cid=splitMailRichCid(is_string($structure[3]??null)?$structure[3]:'');
    if($disposition!=='attachment'&&$name===''&&$type!=='MESSAGE'&&$disposition!=='inline'&&!($cid!==null&&$type!=='TEXT'))return [];
    // Text bodies with a CID are not attachments merely because they are inline.
    if($type==='TEXT'&&$disposition!=='attachment'&&$name==='')return [];
    $size=$structure[6]??null;if(!is_string($size)||!ctype_digit($size)||strlen($size)>10)return [];
    $encoding=strtoupper((string)($structure[5]??''));if(!in_array($encoding,['7BIT','8BIT','BINARY','BASE64','QUOTED-PRINTABLE'],true))return [];
    $id=$section===''?'1':$section;
    if($name==='')$name=$type==='MESSAGE'?'nachricht.eml':'anhang-'.$id;
    if(function_exists('splitMailMimeHeaderText'))$name=splitMailMimeHeaderText($name);
    $name=splitIncomingCleanText(preg_replace('~[\\\\/<>:"|?*]~u','_',$name)??'',180,false);$name=trim($name,'. ');if($name==='')$name='anhang-'.$id;
    $mime=strtolower($type.'/'.$subtype);if(!preg_match('~\A[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*\z~D',$mime))$mime='application/octet-stream';
    $part=['part_id'=>$id,'filename'=>$name,'mime_type'=>$mime,'byte_size'=>(int)$size,'disposition'=>$disposition==='inline'?'inline':'attachment'];
    if($includeEncoding){$part['encoding']=$encoding;$part['content_id']=$cid;$part['related_scope']=$relatedScope;}return [$part];
}
function splitIncomingDecodeText(string $bytes,string $encoding,string $charset,bool $html=false,int $limit=SPLIT_INCOMING_TEXT_BYTES):string
{
    if($encoding==='BASE64'){$decoded=base64_decode($bytes,true);if($decoded===false)return ''; $bytes=$decoded;}
    elseif($encoding==='QUOTED-PRINTABLE')$bytes=quoted_printable_decode($bytes);
    if(!preg_match('/\A[A-Za-z0-9._-]{1,40}\z/D',$charset))$charset='UTF-8';
    try{$bytes=mb_convert_encoding($bytes,'UTF-8',$charset);}catch(ValueError){$bytes=mb_convert_encoding($bytes,'UTF-8','UTF-8');}
    if($html){if(!function_exists('splitMailMimeHtmlText'))return '';$bytes=splitMailMimeHtmlText($bytes);}
    return splitIncomingCleanText($bytes,$limit);
}
function splitIncomingDatabase(string $root,bool $create):?PDO
{
    $state=splitMailAccountState($root);$path=$state.'/mail-inbox.sqlite';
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
    if((int)$db->query('PRAGMA user_version')->fetchColumn()===1){$db->exec('BEGIN IMMEDIATE');try{if((int)$db->query('PRAGMA user_version')->fetchColumn()===1){
        foreach(['to_header','cc_header','reply_to','in_reply_to','references_header'] as $column)$db->exec("ALTER TABLE mail_messages ADD COLUMN $column TEXT NOT NULL DEFAULT ''");
        $db->exec("ALTER TABLE mail_messages ADD COLUMN attachments_json TEXT NOT NULL DEFAULT '[]'; PRAGMA user_version=2");}$db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}}
    if((int)$db->query('PRAGMA user_version')->fetchColumn()===2){$db->exec('BEGIN IMMEDIATE');try{if((int)$db->query('PRAGMA user_version')->fetchColumn()===2){
        $db->exec("ALTER TABLE mail_messages ADD COLUMN folder TEXT NOT NULL DEFAULT 'inbox' CHECK(folder IN ('inbox','archive','trash')); ALTER TABLE mail_messages ADD COLUMN restore_folder TEXT NOT NULL DEFAULT 'inbox' CHECK(restore_folder IN ('inbox','archive')); CREATE INDEX mail_messages_folder ON mail_messages(site_id,mailbox_key,folder,status,imported_at); PRAGMA user_version=3");
    }$db->exec('COMMIT');}catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}}
    if((int)$db->query('PRAGMA user_version')->fetchColumn()!==3)throw new RuntimeException('Posteingangsschema nicht unterstützt.');return $db;
}
function splitIncomingMessageValues(array $m):array
{
    $attachments=$m['attachments']??[];if(!is_array($attachments)||count($attachments)>128)throw new RuntimeException('MIME-Anhangskatalog ungültig.');
    return [splitIncomingCleanText($m['sender']??'',500,false),splitIncomingCleanText($m['subject']??'',500,false),splitIncomingCleanText($m['sent_date']??'',200,false),
        splitIncomingCleanText($m['message_id']??'',500,false),splitIncomingCleanText($m['body']??'',($m['body_limit']??0)===SPLIT_INCOMING_FULL_TEXT_BYTES?SPLIT_INCOMING_FULL_TEXT_BYTES:SPLIT_INCOMING_TEXT_BYTES),in_array($m['body_status']??'',['plain','truncated'],true)?$m['body_status']:'not_available',
        splitIncomingCleanText($m['to_header']??'',1000,false),splitIncomingCleanText($m['cc_header']??'',1000,false),splitIncomingCleanText($m['reply_to']??'',500,false),
        splitIncomingCleanText($m['in_reply_to']??'',500,false),splitIncomingCleanText($m['references_header']??'',2000,false),json_encode($attachments,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
}
function splitIncomingRequireLocal(PDO $db,array $config,int $validity,int $uid):array
{
    if($uid<1||$uid>4294967295||$validity<1||$validity>4294967295)throw new InvalidArgumentException('E-Mail-Kennung ungültig.');
    $q=$db->prepare("SELECT * FROM mail_messages WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>'discarded'");
    $q->execute([$config['site_id'],splitIncomingMailboxKey($config),$validity,$uid]);$row=$q->fetch();if(!is_array($row))throw new InvalidArgumentException('Diese Mailkopie ist nicht verfügbar.');return $row;
}
function splitIncomingWithCurrentMail(string $root,array $config,int $validity,int $uid,callable $fn):mixed
{
    $db=splitIncomingDatabase($root,false);if($db===null)throw new RuntimeException('Posteingang nicht verfügbar.');splitIncomingRequireLocal($db,$config,$validity,$uid);
    $password=splitIncomingPassword($root,$config);if($password===null)throw new RuntimeException('Postfachpasswort fehlt.');$client=SplitReadOnlyImap::connect($config,$password);unset($password);
    try{$status=$client->examine();if($status['validity']!==$validity)throw new RuntimeException('Das Original gehört zu einem früheren UID-Bestand; lokale Kopie bleibt erhalten.');return $fn($db,$client);}finally{$client->close();}
}
function splitIncomingRefreshLocal(PDO $db,array $config,int $validity,int $uid,array $m):array
{
    splitIncomingRequireLocal($db,$config,$validity,$uid);$values=splitIncomingMessageValues($m);
    $q=$db->prepare("UPDATE mail_messages SET sender=?,subject=?,sent_date=?,message_id=?,body=?,body_status=?,to_header=?,cc_header=?,reply_to=?,in_reply_to=?,references_header=?,attachments_json=? WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>'discarded'");
    $q->execute([...$values,$config['site_id'],splitIncomingMailboxKey($config),$validity,$uid]);if($q->rowCount()!==1)throw new RuntimeException('Lokale Mailkopie wurde verändert.');
    return ['headers'=>['subject'=>$values[1],'from'=>$values[0],'date'=>$values[2],'message-id'=>$values[3],'to'=>$values[6],'cc'=>$values[7],'reply-to'=>$values[8],'in-reply-to'=>$values[9],'references'=>$values[10]],
        'text'=>$values[4],'attachments'=>json_decode($values[11],true,8,JSON_THROW_ON_ERROR),'truncated'=>$values[5]==='truncated','rich'=>$m['rich']??null];
}
function splitIncomingReadFullMessage(string $root,array $config,int $validity,int $uid):array
{
    return splitIncomingWithCurrentMail($root,$config,$validity,$uid,static fn(PDO $db,SplitReadOnlyImap $client):array=>splitIncomingRefreshLocal($db,$config,$validity,$uid,$client->message($uid,true)));
}
function splitIncomingReadAttachment(string $root,array $config,int $validity,int $uid,string $partId):array
{
    if(!preg_match('/\A[1-9][0-9]*(?:\.[1-9][0-9]*){0,19}\z/D',$partId))throw new InvalidArgumentException('Anhangkennung ungültig.');
    return splitIncomingWithCurrentMail($root,$config,$validity,$uid,static function(PDO $db,SplitReadOnlyImap $client)use($config,$validity,$uid,$partId):array{
        $local=splitIncomingRequireLocal($db,$config,$validity,$uid);$attachments=json_decode($local['attachments_json'],true,8,JSON_THROW_ON_ERROR);
        if(!is_array($attachments)||!in_array($partId,array_column($attachments,'part_id'),true))throw new InvalidArgumentException('Anhang ist nicht in dieser Mailkopie verzeichnet.');return $client->attachment($uid,$partId);
    });
}
function splitIncomingMailboxKey(array $config):string{splitMailAccountAssert($config);return hash('sha256',splitIncomingAad($config));}
function splitIncomingSync(PDO $db,array $config,object $client):array
{
    $site=$config['site_id'];$mailbox=splitIncomingMailboxKey($config);$cursor=$db->prepare('SELECT validity,next_uid FROM mail_cursor WHERE site_id=? AND mailbox_key=?');$cursor->execute([$site,$mailbox]);$old=$cursor->fetch();
    $status=$client->examine();$validity=$status['validity'];$next=$status['next'];if(!is_int($validity)||$validity<1||$validity>4294967295||!is_int($next)||$next<1||$next>4294967295)throw new RuntimeException('UID-Status ungültig.');
    $start=is_array($old)&&(int)$old['validity']===$validity?(int)$old['next_uid']:max(1,$next-SPLIT_INCOMING_UID_WINDOW);
    if($start>$next)throw new SplitIncomingFailure('cursor');
    $end=min($next-1,$start+SPLIT_INCOMING_UID_WINDOW-1);$uids=$end>=$start?$client->search($start,$end):[];
    $new=0;$examined=0;$position=$start;$interrupted=false;$interruption=null;$deadline=microtime(true)+15;
    $count=$db->prepare('SELECT COUNT(*) FROM mail_messages WHERE site_id=? AND mailbox_key=? AND status<>\'discarded\'');$count->execute([$site,$mailbox]);$stored=(int)$count->fetchColumn();
    $exists=$db->prepare('SELECT 1 FROM mail_messages WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=?');
    $insert=$db->prepare('INSERT OR IGNORE INTO mail_messages(site_id,mailbox_key,validity,uid,imported_at,sender,subject,sent_date,message_id,body,body_status,to_header,cc_header,reply_to,in_reply_to,references_header,attachments_json) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach($uids as $uid){if(!is_int($uid)||$uid<$position||$uid>$end)throw new RuntimeException('UID-Bereich ungültig.');if($examined>=SPLIT_INCOMING_LIMIT||microtime(true)>$deadline)break;
        $exists->execute([$site,$mailbox,$validity,$uid]);if($exists->fetchColumn()!==false){$position=$uid+1;$examined++;continue;}
        if($stored>=SPLIT_INCOMING_MAX_ROWS)throw new SplitIncomingFailure('storage');
        try{$m=$client->message($uid);}catch(Throwable $error){$interrupted=true;$interruption=splitIncomingFailureText($error instanceof SplitIncomingFailure?$error:new SplitIncomingFailure('message'));break;}
        $insert->execute([$site,$mailbox,$validity,$uid,gmdate('Y-m-d\TH:i:s\Z'),...splitIncomingMessageValues($m)]);
        $new+=$insert->rowCount();$stored+=$insert->rowCount();$position=$uid+1;$examined++;
    }
    if($examined===count($uids)&&!$interrupted)$position=max($position,$end+1);
    $save=$db->prepare('INSERT INTO mail_cursor(site_id,mailbox_key,validity,next_uid,last_sync) VALUES(?,?,?,?,?) ON CONFLICT(site_id,mailbox_key) DO UPDATE SET validity=excluded.validity,next_uid=excluded.next_uid,last_sync=excluded.last_sync');
    $save->execute([$site,$mailbox,$validity,$position,gmdate('Y-m-d\TH:i:s\Z')]);
    return ['imported'=>$new,'more'=>$position<$next,'interrupted'=>$interrupted,'interruption'=>$interruption,'new_validity'=>is_array($old)&&(int)$old['validity']!==$validity];
}
function splitIncomingRunSync(string $root,array $config,string $password):array
{
    $lockPath=splitMailAccountState($root).'/mail-incoming-sync.lock';if(is_link($lockPath))throw new RuntimeException('Posteingangssperre ungültig.');
    $mask=umask(0077);try{$lock=fopen($lockPath,'c+b');}finally{umask($mask);}if($lock===false)throw new RuntimeException('Posteingangssperre nicht verfügbar.');
    try{if(!flock($lock,LOCK_EX|LOCK_NB))throw new SplitIncomingFailure('busy');$client=SplitReadOnlyImap::connect($config,$password);
        try{try{$db=splitIncomingDatabase($root,true);}catch(Throwable){throw new SplitIncomingFailure('storage');}return splitIncomingSync($db,$config,$client);}finally{$client->close();}
    }finally{fclose($lock);}
}
/** Local folders are independent of editorial status and do not involve IMAP commands. */
function splitIncomingFolderCounts(PDO $db,array $config):array
{
    $counts=['inbox'=>0,'archive'=>0,'trash'=>0];$q=$db->prepare("SELECT folder,COUNT(*) AS amount FROM mail_messages WHERE site_id=? AND mailbox_key=? AND status<>'discarded' GROUP BY folder");
    $q->execute([$config['site_id'],splitIncomingMailboxKey($config)]);foreach($q->fetchAll() as $row){if(!array_key_exists($row['folder'],$counts))throw new RuntimeException('Lokaler Mailordner ungültig.');$counts[$row['folder']]=(int)$row['amount'];}return $counts;
}
function splitIncomingList(PDO $db,array $config,string $filter,int $page,string $folder='inbox'):array
{
    if(!in_array($folder,['inbox','archive','trash'],true))throw new InvalidArgumentException('Ungültiger Mailordner.');
    $where='WHERE site_id=? AND mailbox_key=? AND folder=? AND status<>\'discarded\'';$params=[$config['site_id'],splitIncomingMailboxKey($config),$folder];
    if(in_array($filter,['new','working','done'],true)){$where.=' AND status=?';$params[]=$filter;}
    $count=$db->prepare('SELECT COUNT(*) FROM mail_messages '.$where);$count->execute($params);$total=(int)$count->fetchColumn();
    $page=max(1,min($page,max(1,(int)ceil($total/25))));$q=$db->prepare('SELECT * FROM mail_messages '.$where.' ORDER BY imported_at DESC,validity DESC,uid DESC LIMIT 25 OFFSET '.(($page-1)*25));$q->execute($params);
    return ['items'=>$q->fetchAll(),'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/25))];
}
function splitIncomingMoveFolder(PDO $db,array $config,int $validity,int $uid,string $action,string $expectedFolder):string
{
    if(!in_array($action,['archive','trash','restore'],true)||!in_array($expectedFolder,['inbox','archive','trash'],true))throw new InvalidArgumentException('Mailordner-Aktion ungültig.');
    $db->exec('BEGIN IMMEDIATE');
    try{$row=splitIncomingRequireLocal($db,$config,$validity,$uid);$folder=$row['folder'];$restore=$row['restore_folder'];
        if(!in_array($folder,['inbox','archive','trash'],true)||!in_array($restore,['inbox','archive'],true))throw new RuntimeException('Lokaler Mailordner ungültig.');
        // Retry of an already accepted form must not move a restored archive item again.
        if($folder!==$expectedFolder){
            $already=($action==='archive'&&$folder==='archive')||($action==='trash'&&$folder==='trash')
                ||($action==='restore'&&$expectedFolder==='archive'&&$folder==='inbox')
                ||($action==='restore'&&$expectedFolder==='trash'&&$folder===$restore&&$folder!=='trash');
            if(!$already)throw new InvalidArgumentException('Mailordner hat sich inzwischen geändert. Bitte neu laden.');
            $db->exec('COMMIT');return $folder;
        }
        $new=$folder;$newRestore=$restore;
        if($action==='archive'){if($folder==='trash')throw new InvalidArgumentException('Papierkorbnachricht zuerst wiederherstellen.');$new='archive';$newRestore='archive';}
        elseif($action==='trash'){if($folder!=='trash'){$new='trash';$newRestore=$folder;}}
        elseif($folder==='trash'){$new=$restore;$newRestore=$restore;}
        elseif($folder==='archive'){$new='inbox';$newRestore='inbox';}
        if($new!==$folder||$newRestore!==$restore){$q=$db->prepare("UPDATE mail_messages SET folder=?,restore_folder=? WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>'discarded'");
            $q->execute([$new,$newRestore,$config['site_id'],splitIncomingMailboxKey($config),$validity,$uid]);if($q->rowCount()!==1)throw new RuntimeException('Mailkopie nicht verfügbar.');}
        $db->exec('COMMIT');return $new;
    }catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}
}
function splitIncomingUpdate(PDO $db,array $config,int $validity,int $uid,string $status,string $note,?int $rightsId):void
{
    if($validity<1||$uid<1||!in_array($status,['new','working','done','discarded'],true)||strlen($note)>4000||($rightsId!==null&&$rightsId<1))throw new InvalidArgumentException('Eingangsdaten ungültig.');
    $params=[$status,splitIncomingCleanText($note,4000),$rightsId,$config['site_id'],splitIncomingMailboxKey($config),$validity,$uid];
    $sql='UPDATE mail_messages SET status=?,note=?,rights_id=?';if($status==='discarded'){$sql.=',sender=\'\',subject=\'\',sent_date=\'\',message_id=\'\',body=\'\',body_status=\'not_available\',to_header=\'\',cc_header=\'\',reply_to=\'\',in_reply_to=\'\',references_header=\'\',attachments_json=\'[]\'';$params[1]='';$params[2]=null;}
    $query=$db->prepare($sql.' WHERE site_id=? AND mailbox_key=? AND validity=? AND uid=? AND status<>\'discarded\'');$query->execute($params);
    if($query->rowCount()!==1)throw new InvalidArgumentException('Mailkopie nicht verfügbar.');
}
