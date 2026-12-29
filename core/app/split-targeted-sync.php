<?php
declare(strict_types=1);

require_once __DIR__ . '/split-runtime.php';
require_once __DIR__ . '/split-redirects.php';
require_once __DIR__ . '/split-git-editorial.php';

const SPLIT_SYNC_MAX_BYTES = 1048576;
const SPLIT_SYNC_MAX_REDIRECTS = 100;

function splitSyncId(mixed $id): bool
{
    return is_string($id) && preg_match('/\A[a-f0-9]{32}\z/D', $id) === 1;
}

function splitSyncHash(mixed $hash): bool
{
    return is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/D', $hash) === 1;
}

function splitSyncJson(array $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function splitSyncExact(array $value, array $keys): bool
{
    return count($value) === count($keys) && array_diff(array_keys($value), $keys) === [];
}

function splitSyncRedirectRow(PDO $database, string $site, string $id): ?array
{
    $query = $database->prepare('SELECT * FROM content_redirects WHERE site_id=:site AND redirect_id=:id');
    $query->execute(['site'=>$site,'id'=>$id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/** Never export imported old addresses, private data, provenance or database rows.
 * An identity digest binds the immutable import fields to the exact site and row. */
function splitSyncRedirectIdentity(array $row): string
{
    $identity = [];
    foreach (['site_id','redirect_id','legacy_namespace','legacy_source_id','old_path','new_path','source','created_at'] as $key) {
        $identity[$key] = $row[$key];
    }
    return hash('sha256', splitSyncJson($identity));
}

function splitSyncRedirectStateValid(mixed $status, mixed $target): bool
{
    return ($status === 'resolved' && splitSyncId($target)) || ($status === 'unresolved' && $target === null);
}

function splitSyncRedirectEnvelope(string $phase, array $rows): array
{
    return ['schema_version'=>1,'format'=>'hybrid-redirect-sync','site_id'=>splitSiteConfig()['site_id'],
        'phase'=>$phase,'rows'=>$rows];
}

function splitSyncCaptureRedirects(array $ids): array
{
    if (!array_is_list($ids) || $ids === [] || count($ids)>SPLIT_SYNC_MAX_REDIRECTS
        || count(array_filter($ids,'splitSyncId'))!==count($ids) || count(array_unique($ids))!==count($ids)) {
        throw new InvalidArgumentException('Bitte 1 bis 100 eindeutige Weiterleitungs-IDs auswählen.');
    }
    $db=splitContentDatabase();$site=splitSiteConfig()['site_id'];$rows=[];
    foreach($ids as $id){
        $r=splitSyncRedirectRow($db,$site,$id);
        if($r===null||!splitSyncRedirectStateValid($r['resolution_status'],$r['target_content_id'])){
            throw new InvalidArgumentException('Weiterleitung fehlt oder ihr bisheriger Status ist nicht eindeutig: '.$id);
        }
        splitRedirectSource($r['old_path']);
        $rows[]=['id'=>$id,'identity_sha256'=>splitSyncRedirectIdentity($r),
            'base_status'=>$r['resolution_status'],'base_target'=>$r['target_content_id']];
    }
    return splitSyncRedirectEnvelope('baseline',$rows);
}

function splitSyncDecodeRedirects(string $bytes, string $phase): array
{
    if(strlen($bytes)<1||strlen($bytes)>SPLIT_SYNC_MAX_BYTES){
        throw new InvalidArgumentException('JSON-Paket fehlt oder ist größer als 1 MiB.');
    }
    try{$p=json_decode($bytes,true,12,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('Ungültiges JSON-Paket.');}
    if(!is_array($p)||!splitSyncExact($p,['schema_version','format','site_id','phase','rows'])
        ||$p['schema_version']!==1||$p['format']!=='hybrid-redirect-sync'
        ||$p['site_id']!==splitSiteConfig()['site_id']||$p['phase']!==$phase
        ||!is_array($p['rows'])||!array_is_list($p['rows'])||count($p['rows'])>SPLIT_SYNC_MAX_REDIRECTS
        ||($phase==='baseline'&&$p['rows']===[])){
        throw new InvalidArgumentException('Paketart, Schema oder Website stimmen nicht.');
    }
    $seen=[];
    foreach($p['rows'] as $row){
        $keys=['id','identity_sha256','base_status','base_target'];if($phase==='delta')$keys[]='proposed_target';
        if(!is_array($row)||!splitSyncExact($row,$keys)||!splitSyncId($row['id'])||isset($seen[$row['id']])
            ||!splitSyncHash($row['identity_sha256'])||!splitSyncRedirectStateValid($row['base_status'],$row['base_target'])
            ||($phase==='delta'&&(!splitSyncId($row['proposed_target'])
                ||($row['base_status']==='resolved'&&$row['base_target']===$row['proposed_target'])))){
            throw new InvalidArgumentException('Ungültige, doppelte oder unveränderte Weiterleitungszeile.');
        }
        $seen[$row['id']]=true;
    }
    return $p;
}

/** Use the same current public projection as the redirect resolver. A hidden,
 * expired, deleted or ambiguous target cannot be introduced by a portable package. */
function splitSyncPublicTarget(string $id, array &$cache): ?array
{
    if(array_key_exists($id,$cache))return $cache[$id];
    try{
        $row=splitGitEditorialPublished($id);
        if(!splitRedirectPublishedSlugIsSafe($row['slug']))return $cache[$id]=null;
        $matches=splitPublishedPages($row['slug']);
        if(count($matches)!==1||$matches[0]['content_id']!==$id)return $cache[$id]=null;
        return $cache[$id]=['title'=>$row['title'],'slug'=>$row['slug']];
    }catch(InvalidArgumentException){return $cache[$id]=null;}
}

/** On source: fill the destination's baseline with only chosen current,
 * published assignments. No database or publication operation is performed. */
function splitSyncDeriveRedirects(string $bytes): array
{
    $p=splitSyncDecodeRedirects($bytes,'baseline');$db=splitContentDatabase();$site=$p['site_id'];
    $rows=[];$cache=[];
    foreach($p['rows'] as $base){
        $r=splitSyncRedirectRow($db,$site,$base['id']);
        if($r===null||!hash_equals($base['identity_sha256'],splitSyncRedirectIdentity($r))
            ||!splitSyncRedirectStateValid($r['resolution_status'],$r['target_content_id'])){
            throw new InvalidArgumentException('Die alte Adresse oder Importidentität stimmt in der Quelle nicht: '.$base['id']);
        }
        if($r['resolution_status']===$base['base_status']&&$r['target_content_id']===$base['base_target'])continue;
        if($r['resolution_status']!=='resolved'||splitSyncPublicTarget($r['target_content_id'],$cache)===null){
            throw new InvalidArgumentException('Nur neue direkte, veröffentlichte und eindeutige Ziele können übernommen werden: '.$base['id']);
        }
        $rows[]=$base+['proposed_target'=>$r['target_content_id']];
    }
    return splitSyncRedirectEnvelope('delta',$rows);
}

/** On source: build an existing Git-text proposal from the destination's
 * exported public baseline; the destination still authenticates that baseline
 * against its own historical version before permitting any draft changes. */
function splitSyncDeriveText(string $bytes): array
{
    splitGitEditorialRequireEnabled();
    $baseline=splitGitEditorialDecode($bytes);
    $source=splitGitEditorialPublished($baseline['content_id']);
    $body=array_key_exists('body',$baseline['fields']);
    if($body&&!splitGitEditorialPortableBody($source)){
        throw new InvalidArgumentException('Der aktuelle öffentliche Quelltext enthält nicht übertragbare Bausteine.');
    }
    $baseline['fields']=splitGitEditorialFields($source,$body);
    // Revalidate bounds, identity and content-field shape after sourcing.
    return splitGitEditorialDecode(splitSyncJson($baseline));
}

function splitSyncRedirectPlan(string $bytes, PDO $database): array
{
    $p=splitSyncDecodeRedirects($bytes,'delta');$site=$p['site_id'];
    $q=$database->prepare("SELECT old_path FROM content_redirects WHERE site_id=:site AND resolution_status='resolved'");
    $q->execute(['site'=>$site]);$active=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $path){
        try{$normalized=splitRedirectSource($path);$active[$normalized]=($active[$normalized]??0)+1;}
        catch(InvalidArgumentException){/* Existing invalid paths cannot be activated by this plan. */}
    }
    $cache=[];$rows=[];$proposedSources=[];
    foreach($p['rows'] as $change){
        $current=splitSyncRedirectRow($database,$site,$change['id']);
        $entry=$change+['status'=>'conflict','reason'=>'Die alte Adresse oder ihre Importidentität stimmt nicht.','old_path'=>null,
            'current_status'=>null,'current_target'=>null,'target_title'=>null,'target_slug'=>null,'source_key'=>null];
        if($current!==null&&hash_equals($change['identity_sha256'],splitSyncRedirectIdentity($current))){
            $entry['old_path']=$current['old_path'];$entry['current_status']=$current['resolution_status'];$entry['current_target']=$current['target_content_id'];
            try{$source=splitRedirectSource($current['old_path']);$entry['source_key']=$source;}
            catch(InvalidArgumentException){$entry['reason']='Ungültige oder reservierte alte Adresse.';$rows[]=$entry;continue;}
            $target=splitSyncPublicTarget($change['proposed_target'],$cache);
            if($target===null){$entry['reason']='Ziel ist nicht eindeutig öffentlich gelistet.';}
            elseif(($active[$source]??0)>($current['resolution_status']==='resolved'?1:0)){
                $entry['reason']='Die alte Adresse hat eine weitere aktive Zuordnung.';
            }else{
                $entry['target_title']=$target['title'];$entry['target_slug']=$target['slug'];
                if($current['resolution_status']==='resolved'&&$current['target_content_id']===$change['proposed_target']){
                    $entry['status']='already';$entry['reason']='Bereits direkt zugeordnet.';
                }elseif($current['resolution_status']===$change['base_status']&&$current['target_content_id']===$change['base_target']){
                    $entry['status']='ready';$entry['reason']='Ausgangsstand stimmt; übernehmbar.';
                    $proposedSources[$source]=($proposedSources[$source]??0)+1;
                }else{$entry['reason']='Die Zuordnung wurde auf dieser Installation inzwischen geändert.';}
            }
        }
        $rows[]=$entry;
    }
    foreach($rows as &$entry){
        if($entry['status']==='ready'&&($proposedSources[$entry['source_key']]??0)>1){
            $entry['status']='conflict';$entry['reason']='Mehrere Paketzeilen wollen dieselbe alte Adresse aktivieren.';
        }
    }
    unset($entry);
    return ['digest'=>hash('sha256',$bytes),'fingerprint'=>hash('sha256',splitSyncJson($rows)),'rows'=>$rows];
}

/** Explicit, selected, all-or-none transaction. Review current target and base
 * again inside the content transaction; maintain original import metadata.
 * Audit intent is stored before native writes. If completion bookkeeping
 * fails after commit, report that exact state instead of claiming rollback. */
function splitSyncApplyRedirects(string $bytes,string $expectedFingerprint,array $selected,string $actor):array
{
    if(!array_is_list($selected)||$selected===[]||count($selected)>SPLIT_SYNC_MAX_REDIRECTS
        ||count(array_filter($selected,'splitSyncId'))!==count($selected)||count(array_unique($selected))!==count($selected)){
        throw new InvalidArgumentException('Bitte mindestens eine eindeutige geprüfte Zeile auswählen.');
    }
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actor);
    $db=splitContentDatabase();$db->beginTransaction();$batch=bin2hex(random_bytes(16));
    try{
        $plan=splitSyncRedirectPlan($bytes,$db);
        if(!splitSyncHash($expectedFingerprint)||!hash_equals($expectedFingerprint,$plan['fingerprint'])){
            throw new InvalidArgumentException('Ein Ziel oder eine Zuordnung wurde seit der Vorschau geändert. Erneut prüfen.');
        }
        $byId=[];foreach($plan['rows'] as $row)$byId[$row['id']]=$row;
        $audit=[];
        foreach($selected as $id){
            $row=$byId[$id]??null;
            if($row===null||$row['status']!=='ready')throw new InvalidArgumentException('Die Auswahl enthält einen Konflikt oder bereits übernommene Zeile. Erneut prüfen.');
            $audit[]=['id'=>$id,'before_status'=>$row['base_status'],'before_target'=>$row['base_target'],'after_target'=>$row['proposed_target']];
        }
        splitRecordAudit($cms,$site,$actor,'redirect.sync_requested','redirect_sync',$batch,
            ['package_sha256'=>$plan['digest'],'changes'=>$audit],gmdate('Y-m-d\TH:i:s\Z'));
        $update=$db->prepare("UPDATE content_redirects SET resolution_status='resolved', target_content_id=:new
            WHERE site_id=:site AND redirect_id=:id AND resolution_status=:old_status
              AND ((target_content_id IS NULL AND :old_null IS NULL) OR target_content_id=:old)");
        foreach($audit as $change){
            $update->execute(['new'=>$change['after_target'],'site'=>$site,'id'=>$change['id'],
                'old_status'=>$change['before_status'],'old_null'=>$change['before_target'],'old'=>$change['before_target']]);
            if($update->rowCount()!==1)throw new InvalidArgumentException('Zuordnung hat sich während der Übernahme geändert.');
        }
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    $recorded=true;
    try{splitRecordAudit($cms,$site,$actor,'redirect.sync_applied','redirect_sync',$batch,
        ['package_sha256'=>$plan['digest'],'count'=>count($audit)],gmdate('Y-m-d\TH:i:s\Z'));}
    catch(Throwable $error){$recorded=false;error_log('Redirect sync completion audit: '.get_class($error));}
    return ['count'=>count($audit),'batch'=>$batch,'audit_complete'=>$recorded];
}
