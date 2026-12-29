<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit(1);
require_once dirname(__DIR__).'/app/split-backup-paths.php';
require_once dirname(__DIR__).'/app/split-backup-upload.php';
if(count($argv)!==7||array_slice($argv,4)!==['--confirm-stopped','--confirm-encrypted-storage','--confirm-private-target']){fwrite(STDERR,"Aufruf: php core/bin/unpack-instance-backup.php <Instanz> <Quarantäne-ZIP> <neues-privates-Ziel> --confirm-stopped --confirm-encrypted-storage --confirm-private-target\n");exit(2);}
$marker=null;
try {
    $live=realpath($argv[1]);$archive=realpath($argv[2]);$parent=realpath(dirname($argv[3]));$name=basename($argv[3]);
    if($live===false||$archive===false||$parent===false||is_link($argv[1])||is_link($argv[2])||is_link(dirname($argv[3]))||in_array($name,['','.','..'],true)) throw new RuntimeException('Ungültiger Pfad.');
    backupCheckedPath($live);backupCheckedPath($archive);backupCheckedPath($parent);backupCheckLayout($live);
    $target=$parent.DIRECTORY_SEPARATOR.$name;
    if(backupContainsPath($live,$target)||backupContainsPath($target,$live)||backupContainsPath($target,$archive)||file_exists($target)||is_link($target)||file_exists($target.'.incomplete')||is_link($target.'.incomplete'))throw new RuntimeException('Ziel muss neu, privat und außerhalb der Instanz liegen.');
    $sitePath=$live.'/content-data/site-config/site.json';backupCheckedPath(str_replace('/',DIRECTORY_SEPARATOR,$sitePath));
    $site=json_decode((string)file_get_contents($sitePath,false,null,0,8193),true,8,JSON_THROW_ON_ERROR);
    $inspection=splitBackupZipInspect($archive,$site);$free=disk_free_space($parent);if($free===false||$free<$inspection['expanded_bytes']+16777216)throw new RuntimeException('Nicht genügend freier Speicher.');
    $mask=umask(0077);try{
        $marker=$target.'.incomplete';$handle=fopen($marker,'xb');if($handle===false)throw new RuntimeException('Unvollständigkeitsmarker konnte nicht angelegt werden.');fclose($handle);
        if(!mkdir($target,0700))throw new RuntimeException('Privates Ziel konnte nicht angelegt werden.');
        $zip=new ZipArchive();if($zip->open($archive,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true)throw new RuntimeException('ZIP nicht lesbar.');
        try{foreach($inspection['entries'] as $entry){$path=$target.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$entry['name']);
            if($entry['directory']){if(!is_dir($path)&&!mkdir($path,0700,true))throw new RuntimeException('Verzeichnis nicht erstellbar.');continue;}
            if(!is_dir(dirname($path))&&!mkdir(dirname($path),0700,true))throw new RuntimeException('Verzeichnis nicht erstellbar.');
            $input=$zip->getStream($entry['original']);$output=fopen($path,'xb');if(!is_resource($input)||!is_resource($output)){if(is_resource($input))fclose($input);if(is_resource($output))fclose($output);throw new RuntimeException('ZIP-Datei nicht lesbar/schreibbar.');}
            try{$actual=0;$hash=hash_init('crc32b');while(!feof($input)){$data=fread($input,65536);if($data===false)throw new RuntimeException('ZIP-Datei konnte nicht vollständig gelesen werden.');if($data===''){if(feof($input))break;throw new RuntimeException('ZIP-Datenstrom unterbrochen.');}$actual+=strlen($data);if($actual>$entry['size']||fwrite($output,$data)!==strlen($data))throw new RuntimeException('ZIP-Dateigröße oder Speicherfehler.');hash_update($hash,$data);}
                if($actual!==$entry['size']||!hash_equals(sprintf('%08x',$entry['crc']),hash_final($hash))||!fflush($output))throw new RuntimeException('ZIP-Integritätsfehler.');
            }finally{fclose($input);fclose($output);}
        }}finally{$zip->close();}
        backupCheckLayout($target);
        require_once dirname(__DIR__).'/app/split-backup-program-manifest.php';
        splitBackupProgramDirectory($target);
        if(!unlink($marker))throw new RuntimeException('Unvollständigkeitsmarker nicht entfernt.');$marker=null;
    }finally{umask($mask);}
    echo json_encode(['status'=>'unpacked_not_activated','files'=>count($inspection['entries']),'bytes'=>$inspection['expanded_bytes']],JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,'Entpacken fehlgeschlagen: '.$e->getMessage()."\n");if($marker!==null)fwrite(STDERR,'Unvollständiges Ziel nicht verwenden.'.$marker."\n");exit(1);}
