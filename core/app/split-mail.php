<?php
declare(strict_types=1);
require_once __DIR__ . '/split-rights-requests.php';
require_once __DIR__ . '/split-mail-inbox.php';
require_once __DIR__ . '/split-rights-mail-attachments.php';
require_once __DIR__ . '/split-search-metadata.php';

/** The deployment operator configures a local MTA and authorized sender. No credentials enter CMS or Git. */
function splitMailAddress(mixed $value): string
{
    if (!is_string($value) || strlen($value) > 254 || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._+\-]*@[a-zA-Z0-9][a-zA-Z0-9.\-]*\z/D', $value)
        || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException('Bitte genau eine gültige E-Mail-Adresse ohne Anzeigenamen angeben.');
    }
    return $value;
}
function splitMailConfigPath():string{return splitMailAccountState(splitRuntimeRoot()).'/mail-config.json';}
function splitMailConfiguredBaseUrl():string
{
    $configured=splitSiteConfig()['public_base_url']??null;
    if($configured===null||$configured==='')throw new InvalidArgumentException('Öffentliche HTTPS-Basisadresse fehlt. Betreiber: public_base_url in content-data/site-config/site.json ergänzen.');
    try{$base=splitPublicBaseUrl();}
    catch(SplitRuntimeException){throw new InvalidArgumentException('Öffentliche HTTPS-Basisadresse ungültig. Betreiber: public_base_url in content-data/site-config/site.json prüfen.');}
    if($base===null||parse_url($base,PHP_URL_PATH)!=='/')throw new InvalidArgumentException('Öffentliche HTTPS-Basisadresse für den Mailversand muss auf die Domainwurzel zeigen. Betreiber bitte public_base_url prüfen.');
    return rtrim($base,'/');
}
function splitMailBaseUrl(string $from,string $transport='php_mail',?string $username=null):string
{
    $base=splitMailConfiguredBaseUrl();
    $host=strtolower((string)parse_url($base,PHP_URL_HOST));
    $siteDomain=strtolower(substr($from,strrpos($from,'@')+1))===preg_replace('/\Awww\./','',$host);
    $authenticatedSender=$transport==='smtp'&&is_string($username)&&filter_var($username,FILTER_VALIDATE_EMAIL)!==false&&strcasecmp($from,$username)===0;
    if(!$siteDomain&&!$authenticatedSender)throw new InvalidArgumentException('Absender muss zur Website gehören oder dem authentifizierten SMTP-Konto entsprechen.');
    return rtrim($base,'/');
}
function splitMailConfig():?array
{
    $path=splitMailConfigPath();if(!file_exists($path)&&!is_link($path))return null;
    if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>4096)throw new SplitRuntimeException('Die private E-Mail-Konfiguration ist nicht lesbar.');
    $data=json_decode((string)file_get_contents($path,false,null,0,4097),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($data)||!in_array($data['schema']??null,[1,2],true)||!is_bool($data['enabled']??null)||!is_bool($data['verified_delivery']??null))throw new SplitRuntimeException('Die private E-Mail-Konfiguration ist ungültig.');
    $transport=$data['transport']??null;$allowed=['schema','transport','enabled','verified_delivery','from','test_recipient'];
    if($data['schema']===1){if($transport!=='php_mail')throw new SplitRuntimeException('Nicht unterstützte E-Mail-Konfiguration.');}
    else{if(!in_array($transport,['smtp','php_mail'],true)||!is_string($data['provider_revision']??null)||!preg_match('/\A[a-f0-9]{32}\z/D',$data['provider_revision']))throw new SplitRuntimeException('Nicht unterstützte E-Mail-Konfiguration.');$allowed[]='provider_revision';
        if($transport==='smtp'){$allowed=[...$allowed,'host','port','username'];$data['host']=splitMailProviderHost($data['host']??null);$data['username']=splitMailProviderUser($data['username']??null);if(!in_array($data['port']??null,[465,587],true))throw new SplitRuntimeException('SMTP benötigt TLS 465 oder STARTTLS 587.');}}
    if(array_diff(array_keys($data),$allowed)!==[])throw new SplitRuntimeException('Unbekannte E-Mail-Konfiguration.');
    $data['from']=splitMailAddress($data['from']??null);if(isset($data['test_recipient'])&&$data['test_recipient']!=='')$data['test_recipient']=splitMailAddress($data['test_recipient']);
    return splitMailAccountFields($data+['base_url'=>splitMailBaseUrl($data['from'],$transport,$data['username']??null),'site_id'=>splitSiteConfig()['site_id']],splitRuntimeRoot());
}
function splitMailConfigData(array $config):array{unset($config['base_url'],$config['site_id'],$config['mail_account']);return $config;}
function splitMailWithConfigLock(callable $fn):mixed
{
    $path=splitMailConfigPath();$state=dirname($path);$lockPath=$state.'/mail-config.lock';if(!is_dir($state)||is_link($state)||is_link($lockPath)||is_link($path))throw new SplitRuntimeException('Privater E-Mail-Konfigurationsbereich fehlt.');
    $mask=umask(0077);try{$lock=fopen($lockPath,'c+b');}finally{umask($mask);}if($lock===false)throw new RuntimeException('E-Mail-Konfiguration gesperrt.');
    try{if(!flock($lock,LOCK_EX))throw new RuntimeException('E-Mail-Konfiguration gesperrt.');return $fn();}finally{fclose($lock);}
}
function splitMailSaveConfig(array $input):array
{
    $transport=$input['transport']??null;if(!in_array($transport,['php_mail','smtp'],true))throw new InvalidArgumentException('E-Mail-Transport ungültig.');
    $enabled=$input['enabled']??null;if(!in_array($enabled,[true,false,'1','0'],true))throw new InvalidArgumentException('Versandfreigabe ungültig.');$enabled=$enabled===true||$enabled==='1';
    $from=splitMailAddress($input['from']??null);$to=$input['test_recipient']??'';if($to!==''||$enabled)$to=splitMailAddress($to);
    $desired=['schema'=>2,'transport'=>$transport,'enabled'=>$enabled,'verified_delivery'=>false,'from'=>$from,'test_recipient'=>$to];
    if($transport==='smtp'){$port=filter_var($input['port']??null,FILTER_VALIDATE_INT);if(!in_array($port,[465,587],true))throw new InvalidArgumentException('SMTP benötigt TLS 465 oder STARTTLS 587.');$desired+=['host'=>splitMailProviderHost($input['host']??null),'port'=>$port,'username'=>splitMailProviderUser($input['username']??null)];}
    splitMailBaseUrl($from,$transport,$desired['username']??null);
    return splitMailWithConfigLock(static function()use($desired):array{
        $old=splitMailConfig();$compare=static function(?array $data):?array{if($data===null)return null;$data=splitMailConfigData($data);unset($data['schema'],$data['provider_revision'],$data['verified_delivery'],$data['enabled']);ksort($data);return $data;};
        if($old!==null&&$compare($old)===$compare($desired)){$save=splitMailConfigData($old);$save['enabled']=$desired['enabled'];}
        else{$save=$desired+['provider_revision'=>bin2hex(random_bytes(16))];}
        splitIncomingAtomicSecret(splitMailConfigPath(),json_encode($save,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));return splitMailConfig();
    });
}
function splitMailProviderFingerprint(array $config):string
{
    $values=[$config['site_id']??splitSiteConfig()['site_id'],$config['transport'],$config['host']??'',(int)($config['port']??0),$config['username']??'',$config['from'],$config['test_recipient']??'',$config['provider_revision']??'legacy'];
    if(isset($config['mail_account']))$values[]=$config['mail_account'];return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR));
}
function splitMailTestKey(array $config):string
{
    $base=hash('sha256',$config['from']."\0".splitMailAddress($config['test_recipient']??null));
    return 'test:'.(($config['schema']??1)===1?$base:hash('sha256',$base."\0".splitMailProviderFingerprint($config)));
}
function splitMailSetDeliveryVerified(array $config,bool $verified):void
{
    splitMailWithConfigLock(static function()use($config,$verified):void{
        $current=splitMailConfig();if($current===null||!hash_equals(splitMailProviderFingerprint($current),splitMailProviderFingerprint($config)))throw new InvalidArgumentException('Versandkonfiguration hat sich geändert.');
        if($verified&&(!$current['enabled']||(splitMailStatus(splitMailDatabase(false),splitMailTestKey($current))['status']??'')!=='accepted'))throw new InvalidArgumentException('Zuerst den Versandtest tatsächlich durchführen und die Zustellung prüfen.');
        $save=splitMailConfigData($current);$save['verified_delivery']=$verified;splitIncomingAtomicSecret(splitMailConfigPath(),json_encode($save,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    });
}
function splitMailSmtpAad(array $config):string{return implode('|',[$config['site_id']??splitSiteConfig()['site_id'],'smtp',$config['host'],$config['port'],$config['username'],$config['from']]).(isset($config['mail_account'])?'|'.$config['mail_account']:'');}
function splitMailStoreSmtpPassword(string $root,array $config,string $password):void
{
    splitMailAccountAssert($config,$root);
    if(($config['transport']??null)!=='smtp'||$password===''||strlen($password)>1024||preg_match('/[\x00-\x1f\x7f]/',$password)||!function_exists('openssl_encrypt'))throw new InvalidArgumentException('SMTP-Passwort ungültig.');
    splitMailWithConfigLock(static function()use($root,$config,$password):void{
        $current=splitMailConfig();if($current===null||!hash_equals(splitMailProviderFingerprint($current),splitMailProviderFingerprint($config)))throw new InvalidArgumentException('Versandkonfiguration hat sich geändert.');
        // Invalidate prior delivery proof before replacing the secret; failure never leaves an old proof active.
        $data=splitMailConfigData($current);$data['verified_delivery']=false;$data['provider_revision']=bin2hex(random_bytes(16));splitIncomingAtomicSecret(splitMailConfigPath(),json_encode($data,JSON_THROW_ON_ERROR));
        $dir=splitIncomingSecretDirectory($root,true);if($dir===null)throw new RuntimeException('Geheimnisspeicher fehlt.');$keyPath=$dir.'/outgoing.key';$secretPath=$dir.'/outgoing.enc';
        $key=splitIncomingSecretReadFile($keyPath,32);if($key===null){$key=random_bytes(32);splitIncomingAtomicSecret($keyPath,$key);}if(strlen($key)!==32)throw new RuntimeException('Geschützter SMTP-Schlüssel ungültig.');
        $nonce=random_bytes(12);$tag='';$cipher=openssl_encrypt($password,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$nonce,$tag,splitMailSmtpAad($current));if($cipher===false||strlen($tag)!==16)throw new RuntimeException('SMTP-Passwort konnte nicht verschlüsselt werden.');
        splitIncomingAtomicSecret($secretPath,base64_encode($nonce.$tag.$cipher));
    });
}
function splitMailSmtpPassword(string $root,array $config):?string
{
    splitMailAccountAssert($config,$root);
    if(($config['transport']??null)!=='smtp')return null;$dir=splitIncomingSecretDirectory($root,false);if($dir===null)return null;
    $secret=splitIncomingSecretReadFile($dir.'/outgoing.enc',2048);if($secret===null)return null;$key=splitIncomingSecretReadFile($dir.'/outgoing.key',32);$raw=base64_decode($secret,true);
    if($key===null||strlen($key)!==32||$raw===false||strlen($raw)<29)throw new RuntimeException('Gespeichertes SMTP-Passwort nicht lesbar.');
    $password=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),splitMailSmtpAad($config));if($password===false||$password==='')throw new RuntimeException('SMTP-Passwort passt nicht zum Anbieter.');return $password;
}
function splitMailText(mixed $value, int $max, bool $header = false): string
{
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max || !mb_check_encoding($value,'UTF-8')
        || preg_match($header ? '/[\x00-\x1f\x7f]/' : '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)) {
        throw new InvalidArgumentException('Der E-Mail-Text ist ungültig.');
    }
    return str_replace(["\r\n", "\r"], "\n", trim($value));
}
/** Strict single RFC Message-ID for threading; no free header strings or control characters. */
function splitMailReplyId(mixed $value):string
{
    if($value===null||$value==='')return '';
    if(!is_string($value)||strlen($value)>254||!preg_match('/\A<[A-Za-z0-9.!#$%&\x27*+\/=?^_`{|}~-]+@[A-Za-z0-9][A-Za-z0-9.-]*>\z/D',$value))throw new InvalidArgumentException('E-Mail-Antwortkennung ungültig.');return $value;
}
function splitMailDraft(array $config, int $id, string $kind, array $selectedFileIds=[]): array
{
    splitMailAccountAssert($config);
    if(splitMailAccountId()!==SPLIT_MAIL_PRIMARY_ACCOUNT&&$kind!=='test')throw new InvalidArgumentException('Rechteanfragen werden ausschließlich über das Hauptkonto bearbeitet.');
    if (!$config['enabled']) throw new InvalidArgumentException('Der E-Mail-Dienst ist deaktiviert.');
    if ($kind === 'test' && $id === 0) {
        $to = splitMailAddress($config['test_recipient'] ?? null);
        $draft = ['key'=>splitMailTestKey($config), 'id'=>0,'kind'=>$kind,
            'to'=>$to,'subject'=>splitSiteConfig()['site_name'] . ' – Versandtest','body'=>'Dies ist eine Testnachricht aus dem ' . splitSiteConfig()['site_name'] . '-CMS.', 'revision'=>'test'];
    } else {
        $testKey = splitMailTestKey($config);
        if (!$config['verified_delivery'] || (splitMailStatus(splitMailDatabase(false), $testKey)['status'] ?? '') !== 'accepted') {
            throw new InvalidArgumentException('Zuerst die tatsächliche Zustellung der Testmail und Absenderauthentifizierung prüfen.');
        }
        $entry = null;
        foreach ((splitRightsRead()['requests'] ?? []) as $candidate) if ($candidate['id'] === $id) { $entry = $candidate; break; }
        if (!is_array($entry)) throw new InvalidArgumentException('Rechteanfrage nicht gefunden.');
        $recipient=function_exists('splitRightsRecipient')?splitRightsRecipient($entry):(($entry['email_address']??'')!==''?$entry['email_address']:($entry['contact_reference']??null));
        $to=splitMailAddress($recipient);
        $title = splitMailText($entry['subject'], 500, true);
        $siteName = splitMailText(splitSiteConfig()['site_name'], 500, true);
        $url = $config['base_url'] . '/';
        $contentId = $entry['linked_content_id'] ?? '';
        $slug = $entry['article_slug'] ?? '';
        $pages = $contentId !== '' ? splitPublishedPages(contentIds: [$contentId]) : ($slug !== '' ? splitPublishedPages(slug: $slug) : []);
        if (count($pages) === 1 && is_string($pages[0]['slug'] ?? null)) $url .= 'index.php?seite=' . rawurlencode($pages[0]['slug']);
        if ($kind === 'request' && $entry['status'] === 'pending' && ($entry['request_sent_date'] ?? '') === '') {
            $subject = ($entry['request_subject'] ?? '') !== '' ? $entry['request_subject'] : 'Anfrage zur Nutzung: ' . $title;
            $body = splitMailText($entry['request_draft'] ?? '', 16000);
        } elseif ($kind === 'thanks' && $entry['status'] === 'confirmed' && $entry['confirmation'] !== ''
            && $entry['confirmation_date'] !== '' && $entry['scope'] !== '') {
            if (count($pages) !== 1 || !is_string($pages[0]['slug'] ?? null)) {
                throw new InvalidArgumentException('Für die Dankesmail muss der veröffentlichte Beitrag eindeutig zugeordnet sein.');
            }
            $subject = ($entry['thanks_subject'] ?? '') !== '' ? $entry['thanks_subject'] : 'Vielen Dank für Ihre Freigabe: ' . $title;
            $body = "Guten Tag,\n\nherzlichen Dank für Ihre Erlaubnis zur Nutzung von „" . $title . "“. Wir freuen uns sehr über Ihre Unterstützung und berücksichtigen selbstverständlich den vereinbarten Nutzungsumfang und die Quellen- und Urhebernennung.\n\nWebsite: " . $url . "\n\nMit freundlichen Grüßen\nDie Redaktion von " . $siteName;
            if (($entry['thanks_draft'] ?? '') !== '') {
                $body = $entry['thanks_draft'];
                if (preg_match('~(?:\A|\s)' . preg_quote($url, '~') . '(?:\s|\z)~u', $body) !== 1) {
                    throw new InvalidArgumentException('Der gespeicherte Dankesmail-Entwurf muss den aktuellen öffentlichen Beitragslink enthalten.');
                }
            }
        } else throw new InvalidArgumentException('Für diesen Status ist kein Versand vorgesehen.');
        // Each rights request is the grant record. Editing notes, text or email does not reset send protection.
        $draft = ['key'=>'rights:' . $id . ':' . $kind,'id'=>$id,'kind'=>$kind,'to'=>$to,'subject'=>$subject,'body'=>$body,'revision'=>splitRightsRevision($entry)];
    }
    $draft['from'] = splitMailAddress($config['from']);
    $draft['subject'] = splitMailText($draft['subject'], 1000, true);
    $draft['body'] = splitMailText($draft['body'], 20000);
    if(($config['schema']??1)===2)$draft['provider']=splitMailProviderFingerprint($config);
    if ($selectedFileIds!==[]) {
        if ($kind!=='request' || !isset($entry)) throw new InvalidArgumentException('Anhänge sind nur zur offenen Rechteanfrage möglich.');
        $resolved=splitRightsResolveAttachments(splitContentDatabase(),splitSiteConfig()['site_id'],$entry,$selectedFileIds,splitRuntimeRoot());
        $draft['attachments']=$resolved['manifest'];
    }
    $draft=splitMailAccountFields($draft,splitRuntimeRoot());
    $draft['review_hash'] = hash('sha256', json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    return $draft;
}
function splitMailDatabase(bool $create): ?PDO
{
    $path = splitMailAccountState(splitRuntimeRoot()) . '/mail-outbox.sqlite';
    if (is_link($path) || (file_exists($path) && !is_file($path))) throw new SplitRuntimeException('Das private Versandprotokoll ist ungültig.');
    if (!file_exists($path)) {
        // Any historical send audit means the missing outbox cannot safely be recreated.
        $q = splitCmsDatabase()->prepare("SELECT 1 FROM cms_audit_events WHERE site_id=? AND action IN ('mail.send_requested','mail.account_send_requested') AND (CASE WHEN json_valid(details_json) THEN COALESCE(json_extract(details_json,'$.mail_account'),'primary') ELSE 'primary' END)=? LIMIT 1");
        $q->execute([splitSiteConfig()['site_id'],splitMailAccountId()]);
        if ($q->fetchColumn() !== false) throw new SplitRuntimeException('Versandprotokoll fehlt; Versand gesperrt.');
        if (!$create) return null;
    }
    $mask=umask(0077);
    try {
        $db=new PDO('sqlite:' . $path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $db->exec('PRAGMA busy_timeout=5000');
        if ($create) $db->exec("CREATE TABLE IF NOT EXISTS mail_attempts (site_id TEXT NOT NULL, send_key TEXT NOT NULL, actor_id TEXT NOT NULL, message_hash TEXT NOT NULL, status TEXT NOT NULL CHECK(status IN ('indeterminate','accepted','rejected')), attempted_at TEXT NOT NULL, result_at TEXT, PRIMARY KEY(site_id,send_key)) WITHOUT ROWID");
        return $db;
    } finally { umask($mask); }
}
function splitMailStatus(?PDO $db, string $key): ?array
{
    if ($db === null) return null;
    $q=$db->prepare('SELECT status,attempted_at,result_at FROM mail_attempts WHERE site_id=? AND send_key=?');
    $q->execute([splitSiteConfig()['site_id'],$key]);
    $row=$q->fetch(); return is_array($row)?$row:null;
}
/** Persistent private history: a snapshot is written before the actual transport, never recreated from current rights data. */
function splitMailMessageId(array $draft): string
{
    $from=splitMailAddress($draft['from']);
    return '<'.bin2hex(random_bytes(16)).'@'.substr($from,strrpos($from,'@')+1).'>';
}
function splitMailStoreSnapshot(PDO $db,string $site,array $draft):void
{
    $db->exec('CREATE TABLE IF NOT EXISTS mail_outbound_messages(site_id TEXT NOT NULL,send_key TEXT NOT NULL,recipient TEXT NOT NULL,subject TEXT NOT NULL,body TEXT NOT NULL,sender TEXT NOT NULL,PRIMARY KEY(site_id,send_key)) WITHOUT ROWID');
    $db->exec('CREATE TABLE IF NOT EXISTS mail_outbound_references(site_id TEXT NOT NULL,send_key TEXT NOT NULL,message_id TEXT NOT NULL,in_reply_to TEXT NOT NULL,PRIMARY KEY(site_id,send_key)) WITHOUT ROWID');
    $db->prepare('INSERT INTO mail_outbound_messages VALUES(?,?,?,?,?,?)')->execute([$site,$draft['key'],splitMailAddress($draft['to']),splitMailText($draft['subject'],1000,true),splitMailText($draft['body'],20000),splitMailAddress($draft['from'])]);
    $db->prepare('INSERT INTO mail_outbound_references VALUES(?,?,?,?)')->execute([$site,$draft['key'],splitMailReplyId($draft['message_id']??null),splitMailReplyId($draft['in_reply_to']??null)]);
}
function splitMailTableExists(PDO $db,string $table):bool
{
    $q=$db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$q->execute([$table]);return $q->fetchColumn()!==false;
}
function splitMailReceipt(?PDO $db,string $key):?array
{
    if($db===null)return null;
    $site=splitSiteConfig()['site_id'];$has=splitMailTableExists($db,'mail_outbound_messages');$refs=splitMailTableExists($db,'mail_outbound_references');
    $q=$db->prepare('SELECT a.send_key,a.status,a.attempted_at,a.result_at'.($has?',m.recipient,m.subject,m.body,m.sender':',NULL recipient,NULL subject,NULL body,NULL sender')
        .($refs?',r.message_id,r.in_reply_to':',NULL message_id,NULL in_reply_to').' FROM mail_attempts a'
        .($has?' LEFT JOIN mail_outbound_messages m ON a.site_id=m.site_id AND a.send_key=m.send_key':'')
        .($refs?' LEFT JOIN mail_outbound_references r ON a.site_id=r.site_id AND a.send_key=r.send_key':'')
        .' WHERE a.site_id=? AND a.send_key=?');
    $q->execute([$site,$key]);$row=$q->fetch();return is_array($row)?$row:null;
}
/** Backfill only with a complete original reviewed draft whose exact serialization matches an accepted immutable attempt. */
function splitMailBackfillReviewedSnapshot(int $id,string $kind,array $reviewedDraft,string $actorId):void
{
    if(splitMailAccountId()!==SPLIT_MAIL_PRIMARY_ACCOUNT)throw new InvalidArgumentException('Rechteanfragen werden ausschließlich über das Hauptkonto bearbeitet.');
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actorId);
    if($id<1||!in_array($kind,['request','thanks'],true)||($reviewedDraft['key']??null)!=='rights:'.$id.':'.$kind
        ||($reviewedDraft['id']??null)!==$id||($reviewedDraft['kind']??null)!==$kind)throw new InvalidArgumentException('Freigabe passt nicht zum Vorgang.');
    $hash=$reviewedDraft['review_hash']??null;unset($reviewedDraft['review_hash']);
    if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash)||!hash_equals($hash,hash('sha256',json_encode($reviewedDraft,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))))
        throw new InvalidArgumentException('Originaler Freigabehash stimmt nicht überein.');
    foreach(['to','from','subject','body'] as $name)if(!is_string($reviewedDraft[$name]??null))throw new InvalidArgumentException('Originale freigegebene Nachricht fehlt.');
    $db=splitMailDatabase(false);if($db===null)throw new InvalidArgumentException('Versandversuch nicht vorhanden.');
    $db->exec('BEGIN IMMEDIATE');
    try{
        $q=$db->prepare('SELECT status,message_hash FROM mail_attempts WHERE site_id=? AND send_key=?');$q->execute([$site,$reviewedDraft['key']]);$attempt=$q->fetch();
        if(!is_array($attempt)||$attempt['status']!=='accepted'||!hash_equals($attempt['message_hash'],$hash)
            ||(splitMailReceipt($db,$reviewedDraft['key'])['recipient']??null)!==null)throw new InvalidArgumentException('Kein passender akzeptierter Altversand ohne Snapshot.');
        // Historical transport Message-ID was not retained: never infer or construct it.
        unset($reviewedDraft['message_id'],$reviewedDraft['in_reply_to']);
        splitMailStoreSnapshot($db,$site,$reviewedDraft);
        splitRecordAudit($cms,$site,$actorId,'mail.snapshot_backfilled','rights_request',(string)$id,['kind'=>$kind],gmdate('Y-m-d\TH:i:s\Z'));
        $db->exec('COMMIT');
    }catch(Throwable $error){$db->exec('ROLLBACK');throw $error;}
}
function splitMailRightsView(int $id,string $kind):array
{
    if(splitMailAccountId()!==SPLIT_MAIL_PRIMARY_ACCOUNT)throw new InvalidArgumentException('Rechteanfragen werden ausschließlich über das Hauptkonto bearbeitet.');
    if($id<1||!in_array($kind,['request','thanks'],true))throw new InvalidArgumentException('Ungültiger Rechtevorgang.');
    $entry=null;foreach((splitRightsRead()['requests']??[]) as $candidate)if($candidate['id']===$id){$entry=$candidate;break;}
    $receipt=splitMailReceipt(splitMailDatabase(false),'rights:'.$id.':'.$kind);
    if($receipt!==null)return ['entry'=>$entry,'receipt'=>$receipt,'can_prepare'=>false,'notice'=>''];
    if($entry===null)throw new InvalidArgumentException('Rechteanfrage nicht gefunden.');
    $can=$kind==='request'?$entry['status']==='pending'&&($entry['request_sent_date']??'')==='':$entry['status']==='confirmed';
    $notice=$can?'':($kind==='request'&&($entry['status']==='requested'||($entry['request_sent_date']??'')!=='')
        ?'Die Anfrage ist bereits als versendet dokumentiert. Ein bestätigter CMS-Versandnachweis fehlt; ein erneuter Versand ist nicht vorgesehen.'
        :'Der aktuelle Rechteanfrage-Status erlaubt keinen neuen Versand dieser Nachricht. Bearbeiten Sie den Rechtevorgang separat.');
    return ['entry'=>$entry,'receipt'=>null,'can_prepare'=>$can,'notice'=>$notice];
}

function splitMailTransport(array $draft):bool
{
    splitMailAccountAssert($draft);
    $config=splitMailConfig();if($config===null||!$config['enabled']||!hash_equals($config['from'],(string)($draft['from']??'')))return false;
    if(($config['schema']??1)===2&&(!is_string($draft['provider']??null)||!hash_equals(splitMailProviderFingerprint($config),$draft['provider'])))return false;
    if($config['transport']==='smtp'){
        try{$password=splitMailSmtpPassword(splitRuntimeRoot(),$config);if($password===null)return false;$client=SplitSmtpClient::connect($config,$password);unset($password);}catch(Throwable){return false;}
        try{return $client->send($draft);}finally{$client->close();}
    }
    $from=splitMailAddress($draft['from']);$to=splitMailAddress($draft['to']);$subject=splitMailText($draft['subject'],1000,true);$body=splitMailText($draft['body'],20000);
    if(!function_exists('mail'))return false;$encoded=mb_encode_mimeheader($subject,'UTF-8','B',"\r\n");
    $mime=splitMailMime($draft);
    $headers=['From'=>$from]+$mime['headers'];
    $messageId=splitMailReplyId($draft['message_id']??null);if($messageId!=='')$headers['Message-ID']=$messageId;
    $reply=splitMailReplyId($draft['in_reply_to']??null);if($reply!==''){$headers['In-Reply-To']=$reply;$headers['References']=$reply;}
    return @mail($to,$encoded,$mime['body'],$headers,'-f'.$from);
}
function splitMailSend(int $id,string $kind,string $reviewHash,string $actorId,?callable $transport=null,array $selectedFileIds=[]): string
{
    $siteId=splitSiteConfig()['site_id']; $cms=splitCmsDatabase(); splitAssertAdminActor($cms,$siteId,$actorId);
    $config=splitMailConfig(); if ($config===null) throw new InvalidArgumentException('Kein Versand konfiguriert.');
    $draft=splitMailDraft($config,$id,$kind,$selectedFileIds);
    if (!hash_equals($draft['review_hash'],$reviewHash)) throw new InvalidArgumentException('Die Vorschau hat sich geändert. Bitte nochmals prüfen.');
    if ($selectedFileIds!==[]) {
        $entry=null;foreach((splitRightsRead()['requests']??[]) as $candidate)if($candidate['id']===$id){$entry=$candidate;break;}
        if(!is_array($entry)||!hash_equals(splitRightsRevision($entry),$draft['revision']))throw new InvalidArgumentException('Rechteanfrage wurde geändert.');
        $resolved=splitRightsResolveAttachments(splitContentDatabase(),$siteId,$entry,$selectedFileIds,splitRuntimeRoot());
        if($resolved['manifest']!==$draft['attachments'])throw new InvalidArgumentException('Anhang wurde verändert.');
        $draft['attachments_payload']=$resolved['files'];
    }
    $draft['message_id']=splitMailMessageId($draft);
    $db=splitMailDatabase(true); if ($db===null) throw new SplitRuntimeException('Versandprotokoll fehlt.');
    $db->exec('BEGIN IMMEDIATE');
    try {
        if (splitMailStatus($db,$draft['key'])!==null) throw new InvalidArgumentException('Dieser Versand wurde bereits versucht; kein erneuter Versand.');
        $now=gmdate('Y-m-d\TH:i:s\Z');
        $db->prepare("INSERT INTO mail_attempts VALUES (?,?,?,?,'indeterminate',?,NULL)")->execute([$siteId,$draft['key'],$actorId,$reviewHash,$now]);
        splitMailStoreSnapshot($db,$siteId,$draft);
        splitRecordAudit($cms,$siteId,$actorId,splitMailAccountSendAction('mail.send_requested'),'rights_request',(string)$id,splitMailAccountAudit(['kind'=>$kind]),$now);
        $db->exec('COMMIT');
    } catch(Throwable $e){$db->exec('ROLLBACK');throw $e;}
    try { $accepted=($transport ?? 'splitMailTransport')($draft) === true; } catch(Throwable) { return 'indeterminate'; }
    $status=$accepted?'accepted':'rejected'; $now=gmdate('Y-m-d\TH:i:s\Z');
    $db->prepare('UPDATE mail_attempts SET status=?,result_at=? WHERE site_id=? AND send_key=?')->execute([$status,$now,$siteId,$draft['key']]);
    splitRecordAudit($cms,$siteId,$actorId,splitMailAccountSendAction('mail.send_'.$status),'rights_request',(string)$id,splitMailAccountAudit(['kind'=>$kind]),$now);
    return $status;
}