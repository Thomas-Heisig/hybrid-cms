<?php
declare(strict_types=1);

require_once __DIR__.'/split-background-checks.php';
require_once __DIR__.'/split-cms-version.php';

/** Optional exact program attestation. Legacy backups without a manifest remain supported. */
function splitBackupProgramRecords(array $release, string $raw): array
{
    if (strlen($raw)>2097152) throw new RuntimeException('Programmanifest der Sicherung zu groß.');
    $program=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    if (!is_array($program)||count($program)!==4||($program['format']??null)!=='hybrid-cms-split-program'
        ||($program['schema_version']??null)!==5||($release['schemaVersion']??null)!==5
        ||($release['coreSourceRepository']??null)!=='https://github.com/Thomas-Heisig/hybrid-cms'
        ||!is_string($program['source_commit']??null)||preg_match('/\A[a-f0-9]{40}\z/D',$program['source_commit'])!==1
        ||($release['coreSourceCommit']??null)!==$program['source_commit']
        ||!is_array($program['files']??null)||count($program['files'])>4000) throw new RuntimeException('Programmanifest der Sicherung ungültig oder Pin abweichend.');
    $files=$program['files'];$total=0;
    foreach(['core/app/split-runtime.php','core/bin/initialize-split-databases.php','core/database/schema/content-v5.sql','public/index.php','public/admin.php','public/.htaccess'] as $required)
        if(!isset($files[$required]))throw new RuntimeException('Erforderliche Programmdatei fehlt im Sicherungsmanifest.');
    foreach($files as $name=>$entry){
        if(!is_string($name)||!splitJobProgramPath($name)||!is_array($entry)||count($entry)!==2
            ||!is_int($entry['bytes']??null)||$entry['bytes']<0||$entry['bytes']>16777216
            ||!is_string($entry['sha256']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$entry['sha256'])!==1)
            throw new RuntimeException('Unzulässiger Programmeintrag im Sicherungsmanifest.');
        $total+=$entry['bytes'];if($total>268435456)throw new RuntimeException('Prüfbudget für Programmsicherung überschritten.');
    }
    return $files;
}

function splitBackupProgramRead(string $path,int $limit): string
{
    if(is_link($path)||!is_file($path)||!is_readable($path)||filesize($path)>$limit)throw new RuntimeException('Programmanifest der Sicherung nicht lesbar.');
    $raw=file_get_contents($path,false,null,0,$limit+1);
    if(!is_string($raw)||strlen($raw)>$limit)throw new RuntimeException('Programmanifest der Sicherung nicht lesbar.');
    return $raw;
}

/** Verify only listed, positively allowed program paths; no project/private content is hashed here. */
function splitBackupProgramDirectory(string $root): ?array
{
    $path=$root.'/split-program-manifest.json';
    if(!file_exists($path)&&!is_link($path))return null;
    $release=json_decode(splitBackupProgramRead($root.'/release-manifest.json',8192),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($release))throw new RuntimeException('Release-Manifest der Sicherung ungültig.');
    $files=splitBackupProgramRecords($release,splitBackupProgramRead($path,2097152));
    foreach($files as $name=>$entry){
        $file=$root;
        foreach(explode('/',$name) as $part){$file.=DIRECTORY_SEPARATOR.$part;backupCheckedPath($file);}
        if(!is_file($file)||filesize($file)!==$entry['bytes']||!hash_equals($entry['sha256'],(string)hash_file('sha256',$file)))
            throw new RuntimeException('Programmdatei stimmt nicht mit Sicherungsmanifest überein.');
    }
    $metaPath='core/config/core-release.json';
    if(isset($files[$metaPath])||file_exists($root.'/'.$metaPath)||is_link($root.'/'.$metaPath)){
        if(!isset($files[$metaPath])||!splitCmsReleaseMetadataMatches(json_decode(splitBackupProgramRead($root.'/'.$metaPath,1024),true,8),$release['coreVersion']??null))
            throw new RuntimeException('Core-Version der Sicherung stimmt nicht überein.');
    }
    return $files;
}
