<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require_once dirname(__DIR__).'/app/split-backup-paths.php';
require_once dirname(__DIR__).'/app/split-backup-upload.php';
require_once dirname(__DIR__).'/app/split-backup-program-manifest.php';
if(count($argv)!==6||array_slice($argv,3)!==['--confirm-stopped','--confirm-encrypted-storage','--confirm-private-target']){fwrite(STDERR,"Aufruf: php core/bin/pack-instance-backup.php <geprüfte-Sicherung> <neues-privates-ZIP> --confirm-stopped --confirm-encrypted-storage --confirm-private-target\n");exit(2);}
$partial=null;
try{$source=realpath($argv[1]);$parent=realpath(dirname($argv[2]));$name=basename($argv[2]);if($source===false||$parent===false||is_link($argv[1])||is_link(dirname($argv[2]))||!str_ends_with(strtolower($name),'.zip'))throw new RuntimeException('Ungültige Pfade.');backupCheckedPath($source);backupCheckedPath($parent);backupCheckLayout($source);
    $destination=$parent.DIRECTORY_SEPARATOR.$name;if(backupContainsPath($source,$destination)||file_exists($destination)||is_link($destination)||file_exists($source.'.incomplete'))throw new RuntimeException('Neues externes Ziel und vollständige Sicherung erforderlich.');
    $partial=$destination.'.incomplete';if(file_exists($partial)||is_link($partial))throw new RuntimeException('Unvollständige ZIP-Datei bereits vorhanden.');
    $mask=umask(0077);try{$zip=new ZipArchive();if($zip->open($partial,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('ZIP-Ziel nicht erstellbar.');
        try{
            $add=function(string $path,string $relative)use(&$add,$zip):void{backupCheckedPath($path);if(is_dir($path)){if(!$zip->addEmptyDir($relative))throw new RuntimeException('ZIP-Verzeichnis nicht erstellbar.');foreach(scandir($path)?:[] as $name){if(in_array($name,['.','..'],true)||($relative==='private'&&$name==='backups'))continue;$add($path.DIRECTORY_SEPARATOR.$name,$relative.'/'.$name);}return;}if(!is_file($path)||filesize($path)>SPLIT_BACKUP_ENTRY_MAX||!$zip->addFile($path,$relative)||!$zip->setCompressionName($relative,ZipArchive::CM_STORE))throw new RuntimeException('Datei kann nicht im ZIP gespeichert werden.');};
            foreach(['core','public','content-data','private','release-manifest.json'] as $entry)$add($source.DIRECTORY_SEPARATOR.$entry,$entry);
            $program=splitBackupProgramDirectory($source);
            if($program!==null){$add($source.DIRECTORY_SEPARATOR.'split-program-manifest.json','split-program-manifest.json');foreach($program as $entry=>$record)if(str_starts_with($entry,'tools/'))$add($source.DIRECTORY_SEPARATOR.str_replace('/',DIRECTORY_SEPARATOR,$entry),$entry);}
        }finally{if(!$zip->close())throw new RuntimeException('ZIP konnte nicht abgeschlossen werden.');}
        $site=json_decode((string)file_get_contents($source.'/content-data/site-config/site.json',false,null,0,8193),true,8,JSON_THROW_ON_ERROR);splitBackupZipInspect($partial,$site);
        if(file_exists($destination)||!rename($partial,$destination))throw new RuntimeException('ZIP konnte nicht freigegeben werden.');$partial=null;
    }finally{umask($mask);}
    echo json_encode(['status'=>'private_zip_created'],JSON_THROW_ON_ERROR)."\n";
}catch(Throwable $e){fwrite(STDERR,'ZIP-Sicherung fehlgeschlagen: '.$e->getMessage()."\n");if($partial!==null)fwrite(STDERR,'Unvollständiges ZIP nicht verwenden.'.$partial."\n");exit(1);}
