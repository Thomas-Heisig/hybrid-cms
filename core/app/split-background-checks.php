<?php
declare(strict_types=1);

require_once __DIR__ . '/split-background-jobs.php';

/** Fixed, local read-only checks. No shell, external services, content publication or arbitrary paths. */
function splitJobDeadline(float $deadline): void
{
    if (microtime(true)>=$deadline) throw new OverflowException('deadline');
}
function splitJobRuntimeCapabilities(): array
{
    $required=['pdo_sqlite','mbstring','dom','fileinfo','gd'];$present=0;
    foreach($required as $extension) if(extension_loaded($extension))$present++;
    $ok=PHP_VERSION_ID>=80300&&$present===count($required);
    return splitJobResult($ok,$ok?'ok':'runtime-missing',['php_version_id'=>PHP_VERSION_ID,'extensions_present'=>$present,'extensions_required'=>count($required)]);
}
function splitJobProgramPath(string $relative): bool
{
    if (strlen($relative)>240 || in_array('..',explode('/',$relative),true) || in_array('.',explode('/',$relative),true))return false;
    // Same positive program boundary as the Split distribution builder. Tests,
    // content-data, private state, credentials and arbitrary site assets are not admitted.
    return preg_match('~\A(?:core/(?:app/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\.php|bin/[A-Za-z0-9._-]+\.php|admin/[A-Za-z0-9._-]+\.(?:css|js)|config/(?:core-release\.json|plugins/(?:manifests/)?[A-Za-z0-9._-]+\.json)|database/schema/[A-Za-z0-9._-]+\.sql|themes/[a-z0-9-]+/(?:manifest\.json|release\.json|theme\.css))|public/(?:[A-Za-z0-9_-]+\.php|\.htaccess|assets/[A-Za-z0-9_-]+\.(?:css|js)|assets/design/heimatatlas-(?:bildmarke|landschaft)\.webp|assets/atlas-cover-drawing\.svg|assets/theme-[a-z0-9-]+-preview\.png)|tools/(?:build-media-catalog\.php|export-static\.py|start-local\.ps1|scheduled-instance-backup\.ps1))\z~D',$relative)===1;
}
/** Local regular, nonlinked program bytes only, with each parent kept below the instance root. */
function splitJobProgramFile(string $root,string $relative): ?string
{
    if (!splitJobProgramPath($relative) && !in_array($relative,['release-manifest.json','split-program-manifest.json'],true)) throw new InvalidArgumentException('Nicht zugelassener Programmpfad.');
    $path=$root;
    foreach(explode('/',$relative) as $component){
        $path.=DIRECTORY_SEPARATOR.$component;clearstatcache(true,$path);
        if (is_link($path))throw new RuntimeException('Programmpfad ist eine Verknüpfung.');
        if (!file_exists($path))return null;
        if (!splitJobEqualPath((string)realpath($path),$path))throw new RuntimeException('Programmpfad weicht ab.');
    }
    if(!is_file($path)||!is_readable($path)||(int)(lstat($path)['nlink']??0)>1)throw new RuntimeException('Keine reguläre ausführbare Programmdatei.');
    return $path;
}
function splitJobManifest(string $root,string $name,int $limit): ?array
{
    $path=splitJobProgramFile($root,$name);if($path===null)return null;
    $bytes=file_get_contents($path,false,null,0,$limit+1);
    if(!is_string($bytes)||strlen($bytes)>$limit)throw new InvalidArgumentException('Manifest überschreitet das Limit.');
    $value=json_decode($bytes,true,16,JSON_THROW_ON_ERROR);
    if(!is_array($value))throw new InvalidArgumentException('Ungültiges Manifest.');return $value;
}
function splitJobProgramIntegrity(float $deadline): array
{
    $root=splitRuntimeRoot();
    try {
        $release=splitJobManifest($root,'release-manifest.json',16384);
        $manifest=splitJobManifest($root,'split-program-manifest.json',2097152);
    } catch (Throwable $error) {return splitJobResult(false,'manifest-invalid');}
    if($release===null||$manifest===null)return splitJobResult(false,'manifest-missing');
    $hash='/\A[a-f0-9]{64}\z/D';$commit='/\A[a-f0-9]{40}\z/D';
    if(($release['coreSourceRepository']??null)!=='https://github.com/Thomas-Heisig/hybrid-cms'
       ||($release['schemaVersion']??null)!==5||!is_string($release['coreSourceCommit']??null)||preg_match($commit,$release['coreSourceCommit'])!==1
       ||($manifest['format']??null)!=='hybrid-cms-split-program'||($manifest['schema_version']??null)!==5
       ||!is_string($manifest['source_commit']??null)||preg_match($commit,$manifest['source_commit'])!==1
       ||!is_array($manifest['files']??null)||array_is_list($manifest['files']))return splitJobResult(false,'manifest-invalid');
    if(!hash_equals($release['coreSourceCommit'],$manifest['source_commit']))return splitJobResult(false,'manifest-pin');
    $files=$manifest['files'];$total=0;$count=count($files);
    if($count>4000)return splitJobResult(false,'program-limit');
    foreach(['core/app/split-runtime.php','core/bin/initialize-split-databases.php','core/database/schema/content-v5.sql','public/index.php','public/admin.php','public/.htaccess'] as $required)
        if(!array_key_exists($required,$files))return splitJobResult(false,'manifest-invalid');
    // Validate the entire manifest before reading any listed file.
    foreach($files as $relative=>$record){
        if(!is_string($relative)||!splitJobProgramPath($relative)||!is_array($record)||array_diff(array_keys($record),['sha256','bytes'])!==[]||count($record)!==2
           ||!is_string($record['sha256']??null)||preg_match($hash,$record['sha256'])!==1||!is_int($record['bytes']??null)||$record['bytes']<0)
            return splitJobResult(false,'manifest-invalid');
        $total+=$record['bytes'];if($record['bytes']>16777216||$total>268435456)return splitJobResult(false,'program-limit');
    }
    $checked=0;$mismatch=0;
    foreach($files as $relative=>$record){
        splitJobDeadline($deadline);$handle=null;
        try{
            $path=splitJobProgramFile($root,$relative);
            if($path===null||filesize($path)!==$record['bytes']){$mismatch++;continue;}
            $handle=fopen($path,'rb');if($handle===false){$mismatch++;continue;}
            $before=fstat($handle);if(!is_array($before)||$before['size']!==$record['bytes']||($before['mode']&0170000)!==0100000){$mismatch++;continue;}
            $digest=hash_init('sha256');$bytes=0;
            while(!feof($handle)){
                splitJobDeadline($deadline);$data=fread($handle,65536);if($data===false)throw new RuntimeException('Programmdaten nicht lesbar.');
                $bytes+=strlen($data);if($bytes>$record['bytes'])throw new RuntimeException('Programmdateigröße geändert.');hash_update($digest,$data);
            }
            clearstatcache(true,$path);$after=fstat($handle);$current=@lstat($path);
            if($bytes!==$record['bytes']||!hash_equals($record['sha256'],hash_final($digest))||!is_array($after)||!is_array($current)||is_link($path)
                ||$before['size']!==$after['size']||$before['mtime']!==$after['mtime']||($after['ino']!==0&&$after['ino']!==$current['ino']))$mismatch++;
            else $checked++;
        }catch(OverflowException $error){throw $error;}catch(Throwable $error){$mismatch++;}
        finally{if(is_resource($handle))fclose($handle);}
    }
    // An explicit version must also agree with the exact installed declaration.
    $metadataPath='core/config/core-release.json';
    if(isset($files[$metadataPath]) || file_exists($root.DIRECTORY_SEPARATOR.$metadataPath) || is_link($root.DIRECTORY_SEPARATOR.$metadataPath)) {
        require_once __DIR__.'/split-cms-version.php';
        try { if(!isset($files[$metadataPath]) || !splitCmsReleaseMetadataMatches(splitJobManifest($root,$metadataPath,1024),$release['coreVersion']??null)) $mismatch++; }
        catch(Throwable $error) { $mismatch++; }
    }
    // Also reject a manifest change while the hash check was running.
    try{if(splitJobManifest($root,'split-program-manifest.json',2097152)!==$manifest||splitJobManifest($root,'release-manifest.json',16384)!==$release)$mismatch++;}
    catch(Throwable $error){$mismatch++;}
    return splitJobResult($mismatch===0,$mismatch===0?'ok':'program-mismatch',['program_files'=>$checked,'program_bytes'=>$total,'mismatches'=>$mismatch]);
}
function splitJobDatabaseHealth(float $deadline): array
{
    $metrics=[];$state=splitJobStateDirectory();
    foreach(['cms'=>1,'content'=>5] as $name=>$expected){
        splitJobDeadline($deadline);
        try{
            $path=splitJobDatabaseFile($state,$name.'.sqlite');if(!is_file($path)||!is_readable($path))return splitJobResult(false,'database-missing',$metrics);
            $size=filesize($path);if(!is_int($size)||$size<1)return splitJobResult(false,'database-missing',$metrics);
            if(is_file($path.'-wal')){$wal=filesize($path.'-wal');if(!is_int($wal)||$wal<0)return splitJobResult(false,'database-missing',$metrics);$size+=$wal;}
            $metrics[$name.'_bytes']=$size;if($size>67108864)return splitJobResult(false,'database-limit',$metrics);
            $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
            $db->exec('PRAGMA query_only=ON');$db->exec('PRAGMA busy_timeout=1000');
            $metrics[$name.'_schema']=(int)$db->query('PRAGMA user_version')->fetchColumn();
            if($metrics[$name.'_schema']!==$expected)return splitJobResult(false,'database-schema',$metrics);
            splitJobDeadline($deadline);
            $metrics[$name.'_integrity']=$db->query('PRAGMA quick_check(1)')->fetchColumn()==='ok';$db=null;
            if(!$metrics[$name.'_integrity'])return splitJobResult(false,'database-integrity',$metrics);
        }catch(OverflowException $error){throw $error;}catch(Throwable $error){return splitJobResult(false,'database-missing',$metrics);}
    }
    return splitJobResult(true,'ok',$metrics);
}
function splitJobExecute(string $kind,float $deadline): array
{
    try {
        splitJobDeadline($deadline);
        $result=match($kind){'runtime-capabilities'=>splitJobRuntimeCapabilities(),'program-integrity'=>splitJobProgramIntegrity($deadline),
            'database-health'=>splitJobDatabaseHealth($deadline),default=>throw new InvalidArgumentException('Unbekannter Auftrag.')};
        splitJobDeadline($deadline);return $result;
    }catch(OverflowException $error){return splitJobResult(false,'deadline');}
    catch(Throwable $error){return splitJobResult(false,'job-error');}
}
