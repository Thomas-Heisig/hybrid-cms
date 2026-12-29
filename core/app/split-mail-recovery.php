<?php
declare(strict_types=1);
require_once __DIR__.'/split-mail-inbox.php';
require_once __DIR__.'/split-mail.php';

/** Fixed local mail stores only; no arbitrary filename, credential file or network operation. */
function splitMailRecoverySpecs():array {
    return [
        'mail-inbox.sqlite'=>['version'=>3,'tables'=>[
            'mail_cursor'=>['keys'=>['site_id','mailbox_key'],'columns'=>explode(' ','site_id mailbox_key validity next_uid last_sync')],
            'mail_messages'=>['keys'=>['site_id','mailbox_key','validity','uid'],'columns'=>explode(' ','site_id mailbox_key validity uid imported_at sender subject sent_date message_id body body_status status note rights_id to_header cc_header reply_to in_reply_to references_header attachments_json folder restore_folder')]
        ]],
        'mail-outbox.sqlite'=>['version'=>0,'tables'=>[
            'mail_attempts'=>['keys'=>['site_id','send_key'],'columns'=>explode(' ','site_id send_key actor_id message_hash status attempted_at result_at')],
            'mail_outbound_messages'=>['keys'=>['site_id','send_key'],'columns'=>explode(' ','site_id send_key recipient subject body sender')],
            'mail_outbound_references'=>['keys'=>['site_id','send_key'],'columns'=>explode(' ','site_id send_key message_id in_reply_to')]
        ]]
    ];
}
function splitMailRecoveryPrivate(string $path,bool $directory=false):void {
    if(is_link($path)||($directory?!is_dir($path):!is_file($path))||!is_readable($path)
        ||(PHP_OS_FAMILY!=='Windows'&&(fileperms($path)&0077)!==0))throw new SplitRuntimeException('Wiederherstellungspaket ist nicht privat oder nicht lesbar.');
}
function splitMailRecoveryNoSidecars(string $path):void {
    foreach(['-wal','-shm','-journal'] as $suffix){$f=$path.$suffix;clearstatcache(true,$f);if(is_link($f)||(is_file($f)&&filesize($f)>0))throw new SplitRuntimeException('Aktive SQLite-Nebendatei gefunden. Wiederherstellung nur mit konsistenten, ruhenden Datenbanken.');}
}
function splitMailRecoveryManifest():?array {
    $root=splitRuntimeRoot();$state=$root.'/private/state';$dir=$state.'/mail-recovery';$path=$dir.'/recovery-manifest.json';
    if(!file_exists($dir)&&!is_link($dir))return null;
    if(is_link($state)||is_link($root.'/private'))throw new SplitRuntimeException('Ungültiger privater Wiederherstellungsbereich.');
    splitMailRecoveryPrivate($dir,true);splitMailRecoveryPrivate($path);
    if(filesize($path)>4096)throw new SplitRuntimeException('Wiederherstellungsmanifest ungültig.');
    $m=json_decode((string)file_get_contents($path,false,null,0,4097),true,8,JSON_THROW_ON_ERROR);
    $site=splitSiteInstance();$config=splitIncomingConfig($root,$site['site_id']);
    if(!is_array($m)||array_diff(array_keys($m),['schema_version','site_id','mailbox_key','files'])!==[]||($m['schema_version']??null)!==1||($m['site_id']??null)!==$site['site_id']
        ||$config===null||($m['mailbox_key']??null)!==splitIncomingMailboxKey($config)
        ||!is_array($m['files']??null)||array_diff(array_keys($m['files']),array_keys(splitMailRecoverySpecs()))!==[]
        ||array_diff(array_keys(splitMailRecoverySpecs()),array_keys($m['files']))!==[])throw new SplitRuntimeException('Wiederherstellungspaket gehört nicht eindeutig zum konfigurierten Postfach dieser Website.');
    $total=0;foreach(splitMailRecoverySpecs() as $name=>$spec){
        $pin=$m['files'][$name];$file=$dir.'/'.$name;splitMailRecoveryPrivate($file);splitMailRecoveryNoSidecars($file);
        if(!is_array($pin)||array_diff(array_keys($pin),['bytes','sha256'])!==[]||!is_int($pin['bytes']??null)||$pin['bytes']<1||$pin['bytes']>64*1024*1024||!is_string($pin['sha256']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$pin['sha256'])!==1
            ||filesize($file)!==$pin['bytes']||!hash_equals($pin['sha256'],(string)hash_file('sha256',$file)))throw new SplitRuntimeException('Wiederherstellungsdatei weicht von der Prüfsumme ab.');
        $total+=$pin['bytes'];
    }
    if($total>64*1024*1024)throw new SplitRuntimeException('Wiederherstellungspaket überschreitet das Limit.');
    return $m;
}
function splitMailRecoveryOpen(string $path,bool $readOnly):PDO {
    if(is_link($path)||!is_file($path))throw new SplitRuntimeException('Maildatenbank nicht eindeutig.');
    splitMailRecoveryNoSidecars($path);
    $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA trusted_schema=OFF; PRAGMA busy_timeout=1000');if($readOnly)$db->exec('PRAGMA query_only=ON');
    return $db;
}
function splitMailRecoveryTables(PDO $db,string $name,string $site,string $mailbox,bool $source):array {
    $spec=splitMailRecoverySpecs()[$name];$tables=[];
    if((int)$db->query('PRAGMA user_version')->fetchColumn()!==$spec['version']||$db->query('PRAGMA quick_check')->fetchColumn()!=='ok'||$db->query('PRAGMA foreign_key_check')->fetch()!==false)throw new SplitRuntimeException('Maildatenbank-Schema oder Integrität ungültig.');
    foreach($db->query("SELECT name,type FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'") as $row){
        if($row['type']==='index'&&$name==='mail-inbox.sqlite'&&in_array($row['name'],['mail_messages_folder','mail_messages_status'],true))continue;
        if($row['type']!=='table'||!isset($spec['tables'][$row['name']]))throw new SplitRuntimeException('Unerwartete Tabellen, Ansichten oder Trigger im Mailbestand.');
        $tables[]=$row['name'];
    }
    foreach($spec['tables'] as $table=>$definition){
        if(!in_array($table,$tables,true)){if(!$source&&$name==='mail-outbox.sqlite'&&$table!=='mail_attempts')continue;throw new SplitRuntimeException('Erwartete Mailtabelle fehlt.');}
        $info=$db->query('PRAGMA table_info('.$table.')')->fetchAll();if(array_column($info,'name')!==$definition['columns'])throw new SplitRuntimeException('Mailtabellenstruktur weicht ab.');
        $keys=[];foreach($info as $column){
            $field=$column['name'];$type=in_array($field,['validity','uid','next_uid','rights_id'],true)?'INTEGER':'TEXT';
            if(strtoupper((string)$column['type'])!==$type||(!in_array($field,['rights_id','result_at'],true)&&(int)$column['notnull']!==1))
                throw new SplitRuntimeException('Mailtabellen-Datentyp oder Pflichtfeld weicht ab.');
            if((int)$column['pk']>0)$keys[(int)$column['pk']]=$field;
        }ksort($keys);
        if(array_values($keys)!==$definition['keys'])throw new SplitRuntimeException('Mailtabellenkennung weicht ab.');
        $sql='SELECT COUNT(*) FROM '.$table.' WHERE site_id<>? OR site_id IS NULL';$args=[$site];
        if($source&&$name==='mail-inbox.sqlite'){$sql.=' OR mailbox_key<>? OR mailbox_key IS NULL';$args[]=$mailbox;}
        $check=$db->prepare($sql);$check->execute($args);if((int)$check->fetchColumn()!==0)throw new SplitRuntimeException('Mailbestand enthält fremde Website oder Postfach.');
        if((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()>10000)throw new SplitRuntimeException('Mailbestand überschreitet das Limit.');
    }
    if($name==='mail-inbox.sqlite'){
        if((int)$db->query("SELECT COUNT(*) FROM mail_messages WHERE folder NOT IN ('inbox','archive','trash') OR restore_folder NOT IN ('inbox','archive') OR status NOT IN ('new','working','done','discarded') OR validity<1 OR uid<1 OR validity>4294967295 OR uid>4294967295")->fetchColumn()!==0)throw new SplitRuntimeException('Ungültiger Ordner oder Nachrichtenstatus im Mailbestand.');
        if((int)$db->query("SELECT COUNT(*) FROM mail_cursor WHERE validity<1 OR next_uid<1 OR validity>4294967295 OR next_uid>4294967295")->fetchColumn()!==0)throw new SplitRuntimeException('Ungültiger Abrufcursor im Mailbestand.');
    }else{
        if((int)$db->query("SELECT COUNT(*) FROM mail_attempts WHERE status NOT IN ('accepted','rejected','indeterminate')")->fetchColumn()!==0)throw new SplitRuntimeException('Ungültiger Versandstatus.');
        foreach(['mail_outbound_messages','mail_outbound_references'] as $table)if(in_array($table,$tables,true)&&(int)$db->query('SELECT COUNT(*) FROM '.$table.' t WHERE NOT EXISTS(SELECT 1 FROM mail_attempts a WHERE a.site_id=t.site_id AND a.send_key=t.send_key)')->fetchColumn()!==0)throw new SplitRuntimeException('Versandverlauf ohne Versandnachweis.');
    }
    return $tables;
}
function splitMailRecoveryCounts(PDO $db,string $name):array {
    $result=[];if($name==='mail-inbox.sqlite'){
        foreach($db->query('SELECT folder,status,COUNT(*) AS amount FROM mail_messages GROUP BY folder,status ORDER BY folder,status') as $row)$result[$row['folder'].'/'.$row['status']]=(int)$row['amount'];
    }else foreach($db->query('SELECT status,COUNT(*) AS amount FROM mail_attempts GROUP BY status ORDER BY status') as $row)$result[$row['status']]=(int)$row['amount'];
    return $result;
}
function splitMailRecoveryCreateOptional(PDO $db,string $table):void {
    if($table==='mail_outbound_messages')$db->exec('CREATE TABLE mail_outbound_messages(site_id TEXT NOT NULL,send_key TEXT NOT NULL,recipient TEXT NOT NULL,subject TEXT NOT NULL,body TEXT NOT NULL,sender TEXT NOT NULL,PRIMARY KEY(site_id,send_key)) WITHOUT ROWID');
    elseif($table==='mail_outbound_references')$db->exec('CREATE TABLE mail_outbound_references(site_id TEXT NOT NULL,send_key TEXT NOT NULL,message_id TEXT NOT NULL,in_reply_to TEXT NOT NULL,PRIMARY KEY(site_id,send_key)) WITHOUT ROWID');
    else throw new SplitRuntimeException('Unerwartete fehlende Mailtabelle.');
}
/** Process only fixed columns and keys. No message text is returned or logged. */
function splitMailRecoveryCompare(PDO $source,?PDO $dest,string $name,array $destTables,bool $write=false):array {
    $summary=['new'=>0,'unchanged'=>0,'cursor_preserved'=>0,'conflicts'=>0];$tables=splitMailRecoverySpecs()[$name]['tables'];
    foreach($tables as $table=>$def){
        $columns=implode(',',$def['columns']);$missing=!in_array($table,$destTables,true);
        if($write&&$dest===null)throw new SplitRuntimeException('Mailziel fehlt.');
        if($write&&$missing){splitMailRecoveryCreateOptional($dest,$table);$missing=false;}
        $select=$dest!==null&&!$missing?$dest->prepare('SELECT '.$columns.' FROM '.$table.' WHERE '.implode(' AND ',array_map(fn($k)=>$k.'=?',$def['keys']))):null;
        $insert=$write?$dest->prepare('INSERT INTO '.$table.'('.$columns.') VALUES('.implode(',',array_fill(0,count($def['columns']),'?')).')'):null;
        foreach($source->query('SELECT '.$columns.' FROM '.$table) as $row){
            $old=false;if($select!==null){$select->execute(array_map(fn($k)=>$row[$k],$def['keys']));$old=$select->fetch();$select->closeCursor();}
            if($old!==false){
                if($old===$row){$summary['unchanged']++;continue;}
                if($table==='mail_cursor'){$summary['cursor_preserved']++;continue;}
                $summary['conflicts']++;if($write)throw new SplitRuntimeException('Bestehender Maildatensatz stimmt nicht überein; keine Überschreibung.');continue;
            }
            $summary['new']++;if($write)$insert->execute(array_values($row));
        }
    }
    return $summary;
}
function splitMailRecoveryCopy(string $from,string $to,string $sha):void {
    if(is_link($from)||is_link($to)||file_exists($to)||!hash_equals($sha,(string)hash_file('sha256',$from)))throw new SplitRuntimeException('Dateiänderung vor Sicherung/Wiederherstellung.');
    $mask=umask(0077);try{$out=fopen($to,'xb');if($out===false)throw new SplitRuntimeException('Neue private Datei kann nicht angelegt werden.');try{$in=fopen($from,'rb');if($in===false)throw new SplitRuntimeException('Quelle nicht lesbar.');try{$bytes=stream_copy_to_stream($in,$out);if($bytes===false||!fflush($out))throw new SplitRuntimeException('Dateikopie fehlgeschlagen.');}finally{fclose($in);}}finally{fclose($out);}
        if(PHP_OS_FAMILY!=='Windows'&&!chmod($to,0600))throw new SplitRuntimeException('Private Dateirechte konnten nicht gesetzt werden.');
    }finally{umask($mask);}
    if(!hash_equals($sha,(string)hash_file('sha256',$to))||!hash_equals($sha,(string)hash_file('sha256',$from)))throw new SplitRuntimeException('Dateikopie nicht byte-identisch.');
}
/** Read-only plan. Existing current cursor is deliberately never overwritten. */
function splitMailRecoveryPlan(array $manifest):array {
    $root=splitRuntimeRoot();$state=$root.'/private/state';$reports=[];
    foreach(splitMailRecoverySpecs() as $name=>$spec){
        $source=$state.'/mail-recovery/'.$name;$target=$state.'/'.$name;$pin=$manifest['files'][$name];
        $src=splitMailRecoveryOpen($source,true);splitMailRecoveryTables($src,$name,$manifest['site_id'],$manifest['mailbox_key'],true);
        $dst=null;$tables=[];$oldSha=null;if(file_exists($target)||is_link($target)){
            $dst=splitMailRecoveryOpen($target,true);$tables=splitMailRecoveryTables($dst,$name,$manifest['site_id'],$manifest['mailbox_key'],false);$oldSha=hash_file('sha256',$target);
        }
        $summary=splitMailRecoveryCompare($src,$dst,$name,$tables);
        $reports[$name]=$summary+['counts'=>splitMailRecoveryCounts($src,$name),'source_sha256'=>$pin['sha256'],'destination_sha256'=>$oldSha,'destination_exists'=>$dst!==null];
        $src=$dst=null;if(!hash_equals($pin['sha256'],(string)hash_file('sha256',$source)))throw new SplitRuntimeException('Quelle wurde während der Prüfung verändert.');
    }
    return $reports;
}
/** Reuse the normal incoming sync lock and an independent recovery lock. Each destination
 *  is independently atomic; a later failure leaves any already committed additive copy intact.
 */
function splitMailRecoveryRun(string $mode,string $actorId,?string $revision=null):array {
    $site=splitSiteInstance();$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site['site_id'],$actorId);
    if(!in_array($mode,['preview','apply'],true))throw new InvalidArgumentException('Ungültige Mail-Wiederherstellung.');
    $manifest=splitMailRecoveryManifest();if($manifest===null)throw new InvalidArgumentException('Kein geprüftes Betreiber-Wiederherstellungspaket bereitgestellt.');
    $plan=splitMailRecoveryPlan($manifest);$hash=hash('sha256',json_encode([$manifest,$plan],JSON_THROW_ON_ERROR));
    if($mode==='preview')return ['plan'=>$plan,'revision'=>$hash];
    if(!is_string($revision)||!hash_equals($hash,$revision))throw new InvalidArgumentException('Bestand geändert. Bitte erneut prüfen.');
    foreach($plan as $entry)if($entry['conflicts']>0)throw new InvalidArgumentException('Abweichende vorhandene Maildatensätze. Keine Wiederherstellung ohne Klärung.');
    $root=splitRuntimeRoot();$state=$root.'/private/state';$locks=[];$completed=[];$backups=[];$mask=umask(0077);
    try{
        foreach(['mail-recovery.lock','mail-incoming-sync.lock'] as $lockName){
            $lockPath=$state.'/'.$lockName;if(is_link($lockPath))throw new SplitRuntimeException('Ungültige Wiederherstellungssperre.');
            $lock=fopen($lockPath,'c+b');if($lock===false)throw new SplitRuntimeException('Wiederherstellungssperre nicht verfügbar.');
            $locks[]=$lock;if(!flock($lock,LOCK_EX|LOCK_NB))throw new SplitRuntimeException('Ein anderer Abruf oder eine Wiederherstellung läuft bereits.');
        }
        if(!hash_equals($hash,hash('sha256',json_encode([$manifest,splitMailRecoveryPlan($manifest)],JSON_THROW_ON_ERROR))))throw new InvalidArgumentException('Bestand geändert. Bitte erneut prüfen.');
        if(array_sum(array_column($plan,'new'))>0)
            splitRecordAudit($cms,$site['site_id'],$actorId,'mail.recovery.requested','mail_recovery',substr($hash,0,32),['source_sha256'=>array_column($plan,'source_sha256'),'new_rows'=>array_sum(array_column($plan,'new'))],gmdate('Y-m-d\TH:i:s\Z'));
        foreach($plan as $name=>$entry){
            if($entry['new']===0){$completed[$name]='already-present';continue;}
            $source=$state.'/mail-recovery/'.$name;$target=$state.'/'.$name;$pin=$manifest['files'][$name]['sha256'];
            if(!$entry['destination_exists']){
                // Hard link is exclusive/atomic: never rename over a DB created concurrently.
                $tmp=$state.'/.mail-recovery-'.bin2hex(random_bytes(12));
                try{splitMailRecoveryCopy($source,$tmp,$pin);if(!@link($tmp,$target))throw new SplitRuntimeException('Mailziel ist nicht frei oder atomare Neuanlage wird nicht unterstützt.');
                    if(!hash_equals($pin,(string)hash_file('sha256',$target)))throw new SplitRuntimeException('Neue Maildatenbank konnte nicht bestätigt werden.');
                }finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
                $completed[$name]='created';continue;
            }
            $src=splitMailRecoveryOpen($source,true);$dst=splitMailRecoveryOpen($target,false);$tx=false;
            try{$dst->exec('BEGIN IMMEDIATE');$tx=true;splitMailRecoveryNoSidecars($target);
                $current=hash_file('sha256',$target);if(!is_string($current)||!hash_equals($entry['destination_sha256'],$current))throw new InvalidArgumentException('Mailziel geändert. Bitte erneut prüfen.');
                $tables=splitMailRecoveryTables($dst,$name,$manifest['site_id'],$manifest['mailbox_key'],false);
                $recheck=splitMailRecoveryCompare($src,$dst,$name,$tables);if($recheck['conflicts']>0||$recheck['new']!==$entry['new'])throw new SplitRuntimeException('Mailziel hat sich verändert.');
                $parent=$root.'/private/backups';if(is_link($parent))throw new SplitRuntimeException('Ungültiger Sicherungsordner.');if(!is_dir($parent)&&!mkdir($parent,0700))throw new SplitRuntimeException('Sicherungsordner fehlt.');
                $folder=$parent.'/mail-recovery-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6));if(!mkdir($folder,0700))throw new SplitRuntimeException('Sicherung kann nicht angelegt werden.');
                splitMailRecoveryCopy($target,$folder.'/'.$name,$current);$backups[$name]=['id'=>basename($folder),'sha256'=>$current];
                $backupManifest=json_encode(['site_id'=>$manifest['site_id'],'file'=>$name,'sha256'=>$current],JSON_THROW_ON_ERROR);if(file_put_contents($folder.'/manifest.json',$backupManifest,LOCK_EX)!==strlen($backupManifest))throw new SplitRuntimeException('Sicherungsmanifest konnte nicht geschrieben werden.');
                $written=splitMailRecoveryCompare($src,$dst,$name,$tables,true);if($written['new']!==$entry['new']||$dst->query('PRAGMA integrity_check')->fetchColumn()!=='ok'||$dst->query('PRAGMA foreign_key_check')->fetch()!==false||!hash_equals($pin,(string)hash_file('sha256',$source)))throw new SplitRuntimeException('Wiederherstellung konnte nicht bestätigt werden.');
                $dst->exec('COMMIT');$tx=false;$completed[$name]='merged';
            }catch(Throwable $error){if($tx)$dst->exec('ROLLBACK');throw $error;}finally{$src=$dst=null;}
        }
        $after=splitMailRecoveryPlan($manifest);foreach($after as $entry)if($entry['new']!==0||$entry['conflicts']!==0)throw new SplitRuntimeException('Abschlussabgleich der Maildaten unvollständig.');
        if(in_array('created',$completed,true)||in_array('merged',$completed,true)){
            try{splitRecordAudit($cms,$site['site_id'],$actorId,'mail.recovery.completed','mail_recovery',substr($hash,0,32),['results'=>$completed,'backups'=>$backups],gmdate('Y-m-d\TH:i:s\Z'));}
            catch(Throwable){error_log('Mail recovery audit failed after confirmed import.');}
        }
        return ['plan'=>$after,'completed'=>$completed,'backups'=>$backups,'revision'=>hash('sha256',json_encode([$manifest,$after],JSON_THROW_ON_ERROR))];
    }catch(Throwable $error){
        // No destination is replaced or reverted by deleting recovered mail. A repeated dry run
        // explicitly shows any completed additive work and remaining safe action.
        error_log('Mail recovery failed: '.get_class($error).': '.$error->getMessage());
        if(in_array('created',$completed,true)||in_array('merged',$completed,true))return ['plan'=>$plan,'completed'=>$completed,'backups'=>$backups,'partial'=>true];throw $error;
    }finally{foreach(array_reverse($locks) as $lock)fclose($lock);umask($mask);}
}
