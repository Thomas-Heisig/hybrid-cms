<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')throw new RuntimeException('Dieses Werkzeug ist ausschließlich für die Betreiber-Kommandozeile bestimmt.');
require_once dirname(__DIR__).'/app/split-runtime.php';
require_once dirname(__DIR__).'/app/split-owner-bootstrap.php';
// Only the hash is supplied to this tool; the owner retains the raw 32-byte random code separately.
$hash=getenv('CMS_OWNER_BOOTSTRAP_SHA256');
if(!is_string($hash)||preg_match('/\A[a-f0-9]{64}\z/D',$hash)!==1){fwrite(STDERR,"CMS_OWNER_BOOTSTRAP_SHA256 muss ein SHA-256-Hash des privaten 64-stelligen Einmalcodes sein.\n");exit(2);}
$site=splitSiteInstance();$db=splitCmsDatabase();
if(!splitOwnerBootstrapFresh($db,$site['site_id']))throw new RuntimeException('Nur eine neue, bislang unbenutzte Installation kann freigegeben werden.');
$dir=splitRuntimeRoot().DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'config';
if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir)throw new RuntimeException('Privates Konfigurationsverzeichnis fehlt.');
if(PHP_OS_FAMILY!=='Windows' && (fileperms($dir)&0022)!==0)throw new RuntimeException('Privates Konfigurationsverzeichnis ist nicht ausreichend geschützt.');
$path=$dir.DIRECTORY_SEPARATOR.'owner-bootstrap.json';$mask=umask(0077);
try{
    $handle=fopen($path,'xb');if($handle===false)throw new RuntimeException('Vorhandene Freigabe nicht überschreiben. Zuerst durch Betreiber entfernen.');
    try{
        $now=time();$doc=json_encode(['schema'=>1,'site_id'=>$site['site_id'],'provision_id'=>bin2hex(random_bytes(16)),'token_sha256'=>$hash,'issued_at'=>$now,'expires_at'=>$now+SPLIT_OWNER_BOOTSTRAP_MAX_SECONDS],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT)."\n";
        if(fwrite($handle,$doc)!==strlen($doc)||!fflush($handle))throw new RuntimeException('Freigabe konnte nicht vollständig geschrieben werden.');
    }finally{fclose($handle);}
    if(PHP_OS_FAMILY!=='Windows'&&!chmod($path,0600))throw new RuntimeException('Freigabedatei konnte nicht geschützt werden.');
}finally{umask($mask);}
echo "Private einmalige Eigentümer-Freigabe erstellt; 30 Minuten gültig. Nach Verwendung durch Betreiber entfernen.\n";
