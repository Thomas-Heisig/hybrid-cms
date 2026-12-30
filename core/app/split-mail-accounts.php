<?php
declare(strict_types=1);

/** Optional mail accounts. The primary account deliberately retains all historic paths and formats. */
const SPLIT_MAIL_PRIMARY_ACCOUNT = 'primary';
const SPLIT_MAIL_ACCOUNT_LIMIT = 10;

function splitMailAccountValid(mixed $id): bool
{
    return is_string($id) && ($id===SPLIT_MAIL_PRIMARY_ACCOUNT || preg_match('/\A[a-f0-9]{32}\z/D',$id)===1);
}
function splitMailAccountRoot(string $root): string
{
    return rtrim(str_replace('\\','/',$root),'/');
}
function splitMailAccountBase(string $root,bool $create=false): ?string
{
    $state=splitMailAccountRoot($root).'/private/state';
    if(!is_dir($state)||is_link($state))throw new RuntimeException('Privater Mailbereich fehlt.');
    $base=$state.'/mail-accounts';
    if(is_link($base)|| (file_exists($base)&&!is_dir($base)))throw new RuntimeException('Privater Kontobereich ist ungültig.');
    if(!is_dir($base)){
        if(!$create)return null;$mask=umask(0077);
        try{if(!mkdir($base,0700)&&!is_dir($base))throw new RuntimeException('Kontobereich kann nicht angelegt werden.');}finally{umask($mask);}
    }
    if(is_link($base)||(PHP_OS_FAMILY!=='Windows'&&(fileperms($base)&0077)!==0))throw new RuntimeException('Kontobereich ist nicht privat.');
    return $base;
}
function splitMailAccountLabel(mixed $label): string
{
    if(!is_string($label))throw new InvalidArgumentException('Kontobezeichnung fehlt.');
    $label=trim($label);
    if($label===''||strlen($label)>320||!mb_check_encoding($label,'UTF-8')||mb_strlen($label,'UTF-8')>80||preg_match('/[\x00-\x1f\x7f]/',$label))
        throw new InvalidArgumentException('Bitte eine Kontobezeichnung mit höchstens 80 Zeichen eingeben.');
    return $label;
}
function splitMailAccountRead(string $root,string $siteId,string $id): array
{
    if(!splitMailAccountValid($id))throw new InvalidArgumentException('Ungültiges E-Mail-Konto.');
    if($id===SPLIT_MAIL_PRIMARY_ACCOUNT)return ['id'=>$id,'label'=>'Hauptkonto'];
    $base=splitMailAccountBase($root);if($base===null)throw new InvalidArgumentException('E-Mail-Konto nicht gefunden.');
    $dir=$base.'/'.$id;$path=$dir.'/account.json';
    if(is_link($dir)||!is_dir($dir)||is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>4096
        ||(PHP_OS_FAMILY!=='Windows'&&((fileperms($dir)&0077)!==0||(fileperms($path)&0077)!==0)))throw new InvalidArgumentException('E-Mail-Konto nicht verfügbar.');
    try{$data=json_decode((string)file_get_contents($path,false,null,0,4097),true,8,JSON_THROW_ON_ERROR);}
    catch(Throwable){throw new InvalidArgumentException('E-Mail-Konto nicht verfügbar.');}
    if(!is_array($data)||($data['schema']??null)!==1||($data['site_id']??null)!==$siteId||($data['id']??null)!==$id
        ||array_diff(array_keys($data),['schema','site_id','id','label'])!==[])throw new InvalidArgumentException('E-Mail-Konto nicht verfügbar.');
    return ['id'=>$id,'label'=>splitMailAccountLabel($data['label']??null)];
}
function splitMailAccountList(string $root,string $siteId): array
{
    $list=[SPLIT_MAIL_PRIMARY_ACCOUNT=>splitMailAccountRead($root,$siteId,SPLIT_MAIL_PRIMARY_ACCOUNT)];
    $base=splitMailAccountBase($root);if($base===null)return $list;
    $ids=[];foreach(new FilesystemIterator($base,FilesystemIterator::SKIP_DOTS) as $entry){$name=$entry->getFilename();
        if(preg_match('/\A[a-f0-9]{32}\z/D',$name)!==1)continue;
        if(count($ids)>=SPLIT_MAIL_ACCOUNT_LIMIT-1)throw new RuntimeException('Zu viele gespeicherte E-Mail-Konten.');
        $ids[]=$name;
    }
    sort($ids,SORT_STRING);foreach($ids as $id)$list[$id]=splitMailAccountRead($root,$siteId,$id);
    return $list;
}
function splitMailAccountCreate(string $root,string $siteId,mixed $label,string $actorId): string
{
    if(splitMailAccountRoot($root)!==splitMailAccountRoot(splitRuntimeRoot())||$siteId!==splitSiteConfig()['site_id'])throw new InvalidArgumentException('Website stimmt nicht überein.');
    $cms=splitCmsDatabase();splitAssertAdminActor($cms,$siteId,$actorId);$label=splitMailAccountLabel($label);
    $base=splitMailAccountBase($root,true);$lockPath=$base.'/accounts.lock';if(is_link($lockPath))throw new RuntimeException('Kontosperre ist ungültig.');
    $mask=umask(0077);try{$lock=fopen($lockPath,'c+b');}finally{umask($mask);}
    if($lock===false)throw new RuntimeException('Kontosperre nicht verfügbar.');
    try{
        if(!flock($lock,LOCK_EX))throw new RuntimeException('Kontoverwaltung gesperrt.');
        $list=splitMailAccountList($root,$siteId);
        if(count($list)>=SPLIT_MAIL_ACCOUNT_LIMIT)throw new InvalidArgumentException('Höchstens zehn Konten möglich.');
        foreach($list as $item)if(mb_strtolower($item['label'],'UTF-8')===mb_strtolower($label,'UTF-8'))throw new InvalidArgumentException('Diese Kontobezeichnung wird bereits verwendet.');
        $id=bin2hex(random_bytes(16));$dir=$base.'/'.$id;$stage=$base.'/.stage-'.$id;$mask=umask(0077);
        try{if(!mkdir($stage,0700))throw new RuntimeException('Konto kann nicht angelegt werden.');
            splitIncomingAtomicSecret($stage.'/account.json',json_encode(['schema'=>1,'site_id'=>$siteId,'id'=>$id,'label'=>$label],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            if(file_exists($dir)||is_link($dir)||!rename($stage,$dir))throw new RuntimeException('Konto kann nicht aktiviert werden.');
        }finally{if(is_dir($stage)&&!is_link($stage)){if(is_file($stage.'/account.json')&&!is_link($stage.'/account.json'))unlink($stage.'/account.json');rmdir($stage);}umask($mask);}
        splitRecordAudit($cms,$siteId,$actorId,'mail.account_created','mail_account',$id,[],gmdate('Y-m-d\TH:i:s\Z'));
        return $id;
    }finally{fclose($lock);}
}
/** Explicit request-local identity; never a mutable session preference (parallel browser tabs remain isolated). */
function splitMailAccountUse(string $root,string $siteId,string $id): void
{
    splitMailAccountRead($root,$siteId,$id);
    $GLOBALS['split_mail_account_context']=['root'=>splitMailAccountRoot($root),'site'=>$siteId,'id'=>$id];
}
function splitMailAccountId(?string $root=null): string
{
    $context=$GLOBALS['split_mail_account_context']??null;
    if(!is_array($context))return SPLIT_MAIL_PRIMARY_ACCOUNT;
    if($root!==null&&splitMailAccountRoot($root)!==$context['root'])return SPLIT_MAIL_PRIMARY_ACCOUNT;
    return $context['id'];
}
function splitMailAccountState(string $root): string
{
    $id=splitMailAccountId($root);if($id===SPLIT_MAIL_PRIMARY_ACCOUNT)return splitMailAccountRoot($root).'/private/state';
    $context=$GLOBALS['split_mail_account_context'];splitMailAccountRead($root,$context['site'],$id);
    return splitMailAccountBase($root).'/'.$id;
}
/** Called only after admin authentication and HTTPS/method checks. Unscoped old POST is allowed only with one account. */
function splitMailAccountSelectRequest(string $root,string $siteId,string $method,array $get,array $post): void
{
    $query=$get['mail_account']??null;$form=$post['mail_account']??null;
    if(array_key_exists('mail_account',$get)&&!splitMailAccountValid($query))throw new InvalidArgumentException('Ungültige Kontowahl.');
    if($method==='POST'){
        if(array_key_exists('mail_account',$post)&&!splitMailAccountValid($form))throw new InvalidArgumentException('Ungültige Kontowahl.');
        if($query!==null&&$form!==null&&!hash_equals($query,$form))throw new InvalidArgumentException('E-Mail-Konto wurde gewechselt. Bitte die Aktion erneut prüfen.');
        if($form===null&&count(splitMailAccountList($root,$siteId))>1)throw new InvalidArgumentException('Bitte das E-Mail-Konto erneut auswählen.');
    }
    $id=$method==='POST'?($form??$query??SPLIT_MAIL_PRIMARY_ACCOUNT):($query??SPLIT_MAIL_PRIMARY_ACCOUNT);
    splitMailAccountUse($root,$siteId,$id);
}
function splitMailAccountFields(array $data,string $root): array
{
    $id=splitMailAccountId($root);if($id!==SPLIT_MAIL_PRIMARY_ACCOUNT)$data['mail_account']=$id;return $data;
}
function splitMailAccountAssert(array $config,?string $root=null): void
{
    if(($config['mail_account']??SPLIT_MAIL_PRIMARY_ACCOUNT)!==splitMailAccountId($root))throw new InvalidArgumentException('E-Mail-Konto stimmt nicht überein.');
}
/** Distinct secondary audit action prevents an old Core from treating it as missing primary outbox history on rollback. */
function splitMailAccountSendAction(string $action): string
{
    if(!preg_match('/\Amail\.send_(?:requested|accepted|rejected)\z/D',$action))throw new LogicException('Ungültige Mail-Auditaktion.');
    return splitMailAccountId()===SPLIT_MAIL_PRIMARY_ACCOUNT?$action:str_replace('mail.send_','mail.account_send_',$action);
}
function splitMailAccountAudit(array $details): array
{
    return splitMailAccountFields($details,splitRuntimeRoot());
}
function splitMailAccountUrl(string $url,?string $account=null): string
{
    $explicit=$account!==null;$account=$account??splitMailAccountId();
    if(!splitMailAccountValid($account)||!preg_match('/\Aadmin-mail(?:-settings|-inbox|-compose)?\.php(?:[?#]|\z)/D',$url))throw new InvalidArgumentException('Ungültige E-Mail-Adresse der Bedienoberfläche.');
    if(!$explicit&&$account===SPLIT_MAIL_PRIMARY_ACCOUNT)return $url;
    $fragment='';if(($at=strpos($url,'#'))!==false){$fragment=substr($url,$at);$url=substr($url,0,$at);}
    return $url.(str_contains($url,'?')?'&':'?').'mail_account='.rawurlencode($account).$fragment;
}
function splitMailAccountHidden(): string
{
    return '<input type="hidden" name="mail_account" value="'.h(splitMailAccountId()).'">';
}
function splitMailAccountPreviewKey(): string
{
    $id=splitMailAccountId();return $id===SPLIT_MAIL_PRIMARY_ACCOUNT?'mail_compose_preview':'mail_compose_preview_'.$id;
}
function splitMailAccountNav(string $active): void
{
    $routes=['inbox'=>'admin-mail-inbox.php','compose'=>'admin-mail-compose.php','outbox'=>'admin-mail.php','settings'=>'admin-mail-settings.php'];
    if(!isset($routes[$active]))return;
    $list=splitMailAccountList(splitRuntimeRoot(),splitSiteConfig()['site_id']);if(count($list)<2)return;
    echo '<nav class="cms-mail-accounts cms-tabs" aria-label="E-Mail-Konten"><strong>Postfach wechseln</strong>';
    foreach($list as $id=>$item)echo '<a href="'.h(splitMailAccountUrl($routes[$active],$id)).'"'.($id===splitMailAccountId()?' aria-current="page"':'').'>'.h($item['label']).'</a>';
    echo '</nav><p class="cms-mail-account-hint">Aktives Konto: <strong>'.h($list[splitMailAccountId()]['label']).'</strong>. Posteingang, lokale Ordner, Ausgang und Verlauf sind getrennt. Rechteanfragen bleiben dem Hauptkonto zugeordnet.</p>';
}
