<?php
declare(strict_types=1);

require_once __DIR__.'/split-backup-paths.php';

const SPLIT_BACKUP_CHUNK = 1048576;
const SPLIT_BACKUP_ARCHIVE_MAX = 8589934592; // 8 GiB; 64-bit PHP only.
const SPLIT_BACKUP_EXPANDED_MAX = 17179869184;
const SPLIT_BACKUP_ENTRY_MAX = 4294967296;
const SPLIT_BACKUP_ENTRIES_MAX = 50000;

function splitBackupUploadDir(string $root): string
{
    $private = realpath($root . '/private');
    if ($private === false || is_link($root . '/private') || realpath($root) . DIRECTORY_SEPARATOR . 'private' !== $private) {
        throw new RuntimeException('Privater Sicherungsbereich fehlt.');
    }
    $mask = umask(0077);
    try {
        foreach ([$private . '/backups', $private . '/backups/reception'] as $dir) {
            if (is_link($dir) || (!is_dir($dir) && !mkdir($dir,0700) && !is_dir($dir))) {
                throw new RuntimeException('Privater Uploadbereich fehlt.');
            }
        }
    } finally { umask($mask); }
    return $private . '/backups/reception';
}
function splitBackupUploadLocked(string $dir, callable $fn): mixed
{
    foreach (['upload.lock','state.json','backup.part','received.zip'] as $name) {
        if (is_link($dir . '/' . $name)) { throw new RuntimeException('Ungültiger Quarantänepfad.'); }
    }
    $mask = umask(0077);
    try { $lock = fopen($dir . '/upload.lock','c+b'); } finally { umask($mask); }
    if ($lock === false) { throw new RuntimeException('Upload-Sperre nicht verfügbar.'); }
    try {
        if (!flock($lock,LOCK_EX)) { throw new RuntimeException('Upload-Sperre nicht verfügbar.'); }
        return $fn();
    } finally { fclose($lock); }
}
function splitBackupUploadState(string $dir): ?array
{
    $path = $dir . '/state.json';
    if (!is_file($path)) { return null; }
    $state = json_decode((string) file_get_contents($path,false,null,0,4097),true,8,JSON_THROW_ON_ERROR);
    if (!is_array($state) || !is_string($state['owner'] ?? null) || !is_string($state['key'] ?? null)
        || !is_int($state['size'] ?? null) || !is_int($state['offset'] ?? null) || !is_bool($state['sealed'] ?? null)
        || $state['size'] < 1 || $state['size'] > SPLIT_BACKUP_ARCHIVE_MAX || $state['offset'] < 0 || $state['offset'] > $state['size']) {
        throw new RuntimeException('Uploadzustand ungültig.');
    }
    $file = $dir . ($state['sealed'] ? '/received.zip' : '/backup.part');
    clearstatcache(true,$file);
    if (!is_file($file) || filesize($file) < $state['offset']) { throw new RuntimeException('Uploadzustand und Datei stimmen nicht überein.'); }
    // Recover from a crash after a part was written but before its offset was committed.
    if (!$state['sealed'] && filesize($file) > $state['offset']) {
        $f = fopen($file,'r+b');
        if ($f === false || !ftruncate($f,$state['offset']) || !fflush($f)) { if (is_resource($f)) fclose($f); throw new RuntimeException('Upload-Reparatur fehlgeschlagen.'); }
        fclose($f);
    }
    return $state;
}
function splitBackupUploadSave(string $dir,array $state): void
{
    $temp = $dir . '/state-' . bin2hex(random_bytes(12)) . '.tmp';
    $mask = umask(0077);
    try {
        $bytes = json_encode($state,JSON_THROW_ON_ERROR);
        if (file_put_contents($temp,$bytes,LOCK_EX) !== strlen($bytes) || !rename($temp,$dir.'/state.json')) { throw new RuntimeException('Uploadzustand konnte nicht gespeichert werden.'); }
    } finally { if (is_file($temp)) unlink($temp); umask($mask); }
}
function splitBackupUploadProgress(?array $state,string $owner): array
{
    if ($state === null || !hash_equals($state['owner'],$owner)) { return ['active'=>false,'busy'=>$state!==null]; }
    return ['active'=>true,'offset'=>$state['offset'],'size'=>$state['size'],'complete'=>$state['offset']===$state['size'],
        'sealed'=>$state['sealed'],'chunk_bytes'=>SPLIT_BACKUP_CHUNK];
}
function splitBackupUploadAuth(?array $state,string $owner,string $key): array
{
    if ($state === null || !hash_equals($state['owner'],$owner) || !hash_equals($state['key'],$key)) { throw new RuntimeException('Upload gehört nicht zu diesem Benutzer oder dieser Datei.'); }
    return $state;
}
function splitBackupUploadStart(string $dir,string $owner,string $key,int $size): array
{
    if (PHP_INT_SIZE < 8 || $size < 1 || $size > SPLIT_BACKUP_ARCHIVE_MAX || preg_match('/\A[a-f0-9]{64}\z/D',$key)!==1) { throw new RuntimeException('Ungültige ZIP-Dateigröße oder Kennung.'); }
    return splitBackupUploadLocked($dir,static function()use($dir,$owner,$key,$size):array {
        $state = splitBackupUploadState($dir);
        if ($state !== null) {
            $state = splitBackupUploadAuth($state,$owner,$key);
            if ($state['size'] !== $size) throw new RuntimeException('Dateigröße geändert.');
            return splitBackupUploadProgress($state,$owner);
        }
        if (file_exists($dir.'/received.zip') || file_exists($dir.'/backup.part')) { throw new RuntimeException('Quarantäne enthält unverarbeiteten Upload; Administrator muss sie offline prüfen.'); }
        $free = disk_free_space($dir);
        if ($free === false || $free < $size + 16777216) { throw new RuntimeException('Nicht genügend freier privater Speicher.'); }
        $mask=umask(0077); try { $file=fopen($dir.'/backup.part','xb'); } finally { umask($mask); }
        if ($file===false) throw new RuntimeException('Uploaddatei nicht verfügbar.'); fclose($file);
        $state=['owner'=>$owner,'key'=>$key,'size'=>$size,'offset'=>0,'sealed'=>false];
        try { splitBackupUploadSave($dir,$state); } catch(Throwable $e) { unlink($dir.'/backup.part'); throw $e; }
        return splitBackupUploadProgress($state,$owner);
    });
}
function splitBackupUploadAppend(string $dir,string $owner,string $key,int $offset,int $length,string $sha,$input): array
{
    if ($offset<0 || $length<1 || $length>SPLIT_BACKUP_CHUNK || !is_resource($input) || preg_match('/\A[a-f0-9]{64}\z/D',$sha)!==1) throw new RuntimeException('Ungültiger Abschnitt.');
    return splitBackupUploadLocked($dir,static function()use($dir,$owner,$key,$offset,$length,$sha,$input):array {
        $state=splitBackupUploadAuth(splitBackupUploadState($dir),$owner,$key);
        if ($state['sealed'] || $offset<$state['offset']) return splitBackupUploadProgress($state,$owner);
        if ($offset!==$state['offset'] || $length>$state['size']-$offset) throw new RuntimeException('Ungültige Abschnittsposition.');
        $out=fopen($dir.'/backup.part','r+b'); if($out===false) throw new RuntimeException('Uploaddatei fehlt.');
        try {
            if(fseek($out,$offset)!==0) throw new RuntimeException('Dateiposition nicht erreichbar.');
            $hash=hash_init('sha256'); $remaining=$length;
            while($remaining>0){ $buffer=fread($input,min($remaining,65536)); if($buffer===false||$buffer==='') throw new RuntimeException('Unvollständiger Abschnitt.');
                hash_update($hash,$buffer); if(fwrite($out,$buffer)!==strlen($buffer)) throw new RuntimeException('Speicherfehler.'); $remaining-=strlen($buffer); }
            if(fread($input,1)!=='' || !hash_equals($sha,hash_final($hash)) || !fflush($out)) throw new RuntimeException('Abschnittsgröße oder Prüfsumme falsch.');
            $state['offset'] += $length; splitBackupUploadSave($dir,$state);
        } catch(Throwable $error) { if(!ftruncate($out,$offset)||!fflush($out)) throw new RuntimeException('Upload benötigt Offline-Prüfung.'); throw $error; }
        finally { fclose($out); }
        return splitBackupUploadProgress($state,$owner);
    });
}
function splitBackupUploadCancel(string $dir,string $owner,string $key): array
{
    return splitBackupUploadLocked($dir,static function()use($dir,$owner,$key):array {
        $state=splitBackupUploadAuth(splitBackupUploadState($dir),$owner,$key);
        if($state['sealed']) throw new RuntimeException('Versiegelte Sicherung nur offline freigeben oder löschen.');
        if(!unlink($dir.'/backup.part') || !unlink($dir.'/state.json')) throw new RuntimeException('Upload konnte nicht entfernt werden.');
        return ['active'=>false,'busy'=>false];
    });
}

/** Inspect ZIP metadata and bounded site config only. Never extract in a browser request. */
function splitBackupZipInspect(string $path,array $site): array
{
    if (!class_exists(ZipArchive::class) || !is_file($path) || is_link($path) || filesize($path)>SPLIT_BACKUP_ARCHIVE_MAX) throw new RuntimeException('ZIP nicht verfügbar oder zu groß.');
    $zip=new ZipArchive(); if($zip->open($path,ZipArchive::RDONLY|ZipArchive::CHECKCONS)!==true) throw new RuntimeException('Ungültiges ZIP-Archiv.');
    try {
        if($zip->numFiles<1 || $zip->numFiles>SPLIT_BACKUP_ENTRIES_MAX) throw new RuntimeException('ZIP-Anzahl überschreitet das Limit.');
        $paths=[]; $entries=[]; $total=0;
        for($i=0;$i<$zip->numFiles;$i++){
            $entry=$zip->statIndex($i); if(!is_array($entry)) throw new RuntimeException('ZIP-Eintrag nicht lesbar.');
            $name=$entry['name']; $directory=str_ends_with($name,'/'); $clean=rtrim($name,'/'); $parts=explode('/',$clean);
            if(strlen($clean)>512 || !preg_match('//u',$clean) || preg_match('/[\x00-\x1f\x7f\\\\:]/',$clean) || count($parts)>32
                || array_filter($parts,static fn($p)=>$p===''||$p==='.'||$p==='..'||str_ends_with($p,'.')||str_ends_with($p,' '))!==[]
                || !in_array($parts[0],['core','public','content-data','private','release-manifest.json','split-program-manifest.json','tools'],true)
                || (in_array($parts[0],['release-manifest.json','split-program-manifest.json'],true) && (count($parts)!==1||$directory))
                || ($parts[0]==='tools' && ($directory||count($parts)!==2||!in_array($parts[1],['build-media-catalog.php','export-static.py','start-local.ps1','scheduled-instance-backup.ps1'],true)))
                || backupEphemeralSetupPath($clean) || str_starts_with(strtolower($clean),'private/backups/') || strtolower($clean)==='private/backups') throw new RuntimeException('Unzulässiger Archivpfad.');
            if (preg_match('/(?:^|\/)(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\/|$)/i',$clean)) throw new RuntimeException('Nicht portabler Archivpfad.');
            $key=mb_strtolower($clean,'UTF-8'); if(isset($paths[$key])) throw new RuntimeException('Doppelter Archivpfad.'); $paths[$key]=$directory?'dir':'file';
            $opsys=0;$attr=0; if($zip->getExternalAttributesIndex($i,$opsys,$attr) && $opsys===ZipArchive::OPSYS_UNIX){$type=($attr>>16)&0170000;if($type!==0 && $type!==($directory?0040000:0100000))throw new RuntimeException('Verknüpfungen und Sonderdateien nicht erlaubt.');}
            $size=$entry['size'];$compressed=$entry['comp_size'];
            if(($entry['encryption_method']??0)!==0 || $size<0 || $size>SPLIT_BACKUP_ENTRY_MAX || ($directory&&$size!==0) || $compressed<0 || ($size>1048576&&$size>max(1,$compressed)*200)) throw new RuntimeException('ZIP-Eintrag überschreitet Sicherheitsgrenzen.');
            $total += $size; if($total>SPLIT_BACKUP_EXPANDED_MAX) throw new RuntimeException('Entpackte ZIP-Größe überschreitet das Limit.');
            $entries[]=['name'=>$clean,'original'=>$name,'directory'=>$directory,'size'=>$size,'crc'=>$entry['crc']];
        }
        foreach($entries as $entry){$name=$entry['name'];while(str_contains($name,'/')){$name=substr($name,0,strrpos($name,'/'));if(($paths[mb_strtolower($name,'UTF-8')]??'dir')==='file') throw new RuntimeException('Datei-/Verzeichniskollision.');}}
        foreach(['release-manifest.json','content-data/site-config/site.json','private/state/cms.sqlite','private/state/content.sqlite'] as $required){if(($paths[$required]??null)!=='file'||$zip->locateName($required)===false) throw new RuntimeException('Erforderlicher Split-Instanzbestandteil fehlt.');}
        $siteStat = $zip->statName('content-data/site-config/site.json'); $manifestStat=$zip->statName('release-manifest.json');
        if($siteStat['size']>8192||$manifestStat['size']>8192) throw new RuntimeException('Konfiguration zu groß.');
        $config=json_decode((string)$zip->getFromName('content-data/site-config/site.json',8193),true,8,JSON_THROW_ON_ERROR);
        $manifest=json_decode((string)$zip->getFromName('release-manifest.json',8193),true,16,JSON_THROW_ON_ERROR);
        if(($config['site_id']??null)!==($site['site_id']??null)||($config['site_key']??null)!==($site['site_key']??null)||($manifest['schemaVersion']??null)!==5) throw new RuntimeException('Website oder Schema der Sicherung stimmen nicht überein.');
        $programStat=$zip->statName('split-program-manifest.json');
        $programFiles=[];
        if(is_array($programStat)){
            require_once __DIR__.'/split-backup-program-manifest.php';
            if($programStat['size']>2097152)throw new RuntimeException('Programmanifest der Sicherung zu groß.');
            $raw=$zip->getFromName('split-program-manifest.json',2097153);
            if(!is_string($raw)||!is_array($manifest))throw new RuntimeException('Programmanifest der Sicherung nicht lesbar.');
            $programFiles=splitBackupProgramRecords($manifest,$raw);
            foreach($programFiles as $name=>$record){
                $stat=$zip->statName($name);
                if(!is_array($stat)||$stat['size']!==$record['bytes']||($paths[mb_strtolower($name,'UTF-8')]??null)!=='file')throw new RuntimeException('Programmdatei fehlt in der Sicherung oder Größe weicht ab.');
                $handle=$zip->getStream($name);
                if(!is_resource($handle))throw new RuntimeException('Programmdatei der Sicherung nicht lesbar.');
                $hash=hash_init('sha256');$count=0;
                try{while(!feof($handle)){$chunk=fread($handle,65536);if($chunk===false||($chunk===''&&!feof($handle)))throw new RuntimeException('Programmdatei der Sicherung nicht lesbar.');$count+=strlen($chunk);if($count>$record['bytes'])throw new RuntimeException('Programmdateigröße weicht ab.');hash_update($hash,$chunk);}}
                finally{fclose($handle);}
                if($count!==$record['bytes']||!hash_equals($record['sha256'],hash_final($hash)))throw new RuntimeException('Programmdatei stimmt nicht mit Sicherungsmanifest überein.');
            }
            $metaPath='core/config/core-release.json';
            if(isset($programFiles[$metaPath])||$zip->locateName($metaPath)!==false){
                if(!isset($programFiles[$metaPath])||$programFiles[$metaPath]['bytes']>1024
                    ||!splitCmsReleaseMetadataMatches(json_decode((string)$zip->getFromName($metaPath,1025),true,8),$manifest['coreVersion']??null))throw new RuntimeException('Core-Version der Sicherung stimmt nicht überein.');
            }
        }
        foreach($entries as $entry)if(str_starts_with($entry['name'],'tools/')&&!isset($programFiles[$entry['name']]))throw new RuntimeException('Nicht manifestgebundenes Werkzeug in der Sicherung.');
        return ['entries'=>$entries,'expanded_bytes'=>$total];
    } finally { $zip->close(); }
}
function splitBackupUploadSeal(string $dir,string $owner,string $key,array $site):array
{
    return splitBackupUploadLocked($dir,static function()use($dir,$owner,$key,$site):array{
        $state=splitBackupUploadAuth(splitBackupUploadState($dir),$owner,$key);
        if($state['sealed']) return splitBackupUploadProgress($state,$owner);
        if($state['offset']!==$state['size']) throw new RuntimeException('Upload noch unvollständig.');
        splitBackupZipInspect($dir.'/backup.part',$site);
        if(file_exists($dir.'/received.zip')||!rename($dir.'/backup.part',$dir.'/received.zip')) throw new RuntimeException('Quarantäne konnte nicht versiegelt werden.');
        $state['sealed']=true;
        try {splitBackupUploadSave($dir,$state);}catch(Throwable $e){rename($dir.'/received.zip',$dir.'/backup.part');throw $e;}
        return splitBackupUploadProgress($state,$owner);
    });
}
