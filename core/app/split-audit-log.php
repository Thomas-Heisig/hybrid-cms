<?php
declare(strict_types=1);

/** Stable categories derive from the action's original namespace, never by rewriting the audit log. */
function splitAuditCategories():array
{
    return [
        'editorial'=>['label'=>'Redaktion & Inhalte','prefixes'=>['content','workflow','review','editor','editorial','dashboard','translation','fields','field','structured']],
        'media'=>['label'=>'Medien & Rechte','prefixes'=>['media','rights','source','reference','bibliography']],
        'design'=>['label'=>'Gestaltung & Website','prefixes'=>['theme','navigation','website','site','layout','seo','website_elements']],
        'communication'=>['label'=>'E-Mail & Kontakt','prefixes'=>['mail','contact','workshop','message','inbox']],
        'access'=>['label'=>'Benutzer & Sicherheit','prefixes'=>['auth','user','mcp','api','security','login','token','access']],
        'system'=>['label'=>'Betrieb & Updates','prefixes'=>['plugin','calculators','calculator','sync','update','release','backup','restore','system','operation','storage','migration']],
        'other'=>['label'=>'Sonstige / historisch','prefixes'=>[]],
    ];
}
function splitAuditCategorySql():string
{
    $clauses=[];foreach(splitAuditCategories() as $key=>$category){if($category['prefixes']===[])continue;$parts=[];
        foreach($category['prefixes'] as $prefix)$parts[]="instr(lower(e.action),'".$prefix.".')=1";
        $clauses[]='WHEN ('.implode(' OR ',$parts).") THEN '".$key."'";}
    return '(CASE '.implode(' ',$clauses)." ELSE 'other' END)";
}
function splitAuditActionLabel(string $action):string
{
    return match($action){
        'content.created'=>'Inhalt erstellt','content.create_requested'=>'Anlage angefragt','content.updated'=>'Inhalt bearbeitet','content.update_requested'=>'Bearbeitung angefragt',
        'content.published'=>'Inhalt veröffentlicht','content.publish_requested'=>'Veröffentlichung angefragt','content.archived'=>'Inhalt archiviert','content.archive_requested'=>'Archivierung angefragt',
        'content.trash'=>'Inhalt in den Papierkorb verschoben','content.restore_from_trash'=>'Inhalt wiederhergestellt','content.restored_as_draft'=>'Entwurf wiederhergestellt','content.scheduled'=>'Veröffentlichung geplant',
        'content.schedule_cancelled'=>'Planung aufgehoben','content.relation_added'=>'Verknüpfung ergänzt','content.evidence_added'=>'Quelle ergänzt','content.evidence_reviewed'=>'Quelle geprüft',
        'media.metadata.updated'=>'Medien-Metadaten aktualisiert','media.rights.review'=>'Bildrechte geprüft','media.upload.completed'=>'Medium hochgeladen','media.archive'=>'Medium archiviert',
        'media.trash'=>'Medium in den Papierkorb verschoben','media.restore'=>'Medium wiederhergestellt','media.purge.completed'=>'Medium endgültig entfernt','media.organization_changed'=>'Medienorganisation geändert',
        'rights.created'=>'Rechteanfrage angelegt','rights.updated'=>'Rechteanfrage aktualisiert','theme.changed'=>'Design gewechselt','theme.settings_changed'=>'Design-Einstellungen geändert',
        'theme.change_approved'=>'Designänderung freigegeben','auth.login_failed'=>'Anmeldung fehlgeschlagen','auth.login_verified'=>'Anmeldung erfolgreich','user.created'=>'Benutzer angelegt',
        'user.access_changed'=>'Benutzerzugriff geändert','user.password_reset'=>'Passwort zurückgesetzt','mail.send_requested'=>'E-Mail-Versand angefragt','mail.send_accepted'=>'E-Mail-Annahme bestätigt',
        'mail.send_rejected'=>'E-Mail-Annahme abgelehnt','mail.send_indeterminate'=>'E-Mail-Versand unbestimmt','contact.deleted'=>'Kontaktkopie gelöscht','contact.settings_changed'=>'Kontakt-Einstellungen geändert',
        'workshop.entry.processed'=>'Werkstatt-Einsendung bearbeitet','plugin.changed'=>'Plugin-Einstellung geändert','calculators.changed'=>'Rechner-Einstellung geändert','mcp.grant_issued'=>'MCP-Freigabe erstellt',
        'mcp.grant_revoked'=>'MCP-Freigabe widerrufen','mcp.oauth_consent_granted'=>'MCP-OAuth-Zugriff freigegeben','mcp.oauth_revoked'=>'MCP-OAuth-Zugriff widerrufen',
        default=>$action,
    };
}
function splitAuditFilterText(mixed $value,int $limit,string $name):string
{
    if(!is_string($value)||strlen($value)>$limit||!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x1f\x7f]/',$value))throw new InvalidArgumentException('Ungültiger Filter: '.$name.'.');
    return trim($value);
}
function splitAuditDate(string $value):string
{
    if($value==='')return '';
    if(!preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))throw new InvalidArgumentException('Ungültiger Zeitraum.');return $value;
}
function splitAuditFilters(array $query):array
{
    $page=$query['page']??'1';$size=$query['size']??'25';
    if(!is_string($page)||preg_match('/\A[1-9][0-9]{0,5}\z/D',$page)!==1||!is_string($size)||!in_array($size,['10','25','50','100'],true))throw new InvalidArgumentException('Ungültige Seitennummer oder Anzahl pro Seite.');
    $filters=['q'=>splitAuditFilterText($query['q']??'',128,'Suche'),'category'=>splitAuditFilterText($query['category']??'',30,'Kategorie'),
        'action'=>splitAuditFilterText($query['action']??'',128,'Aktion'),'actor'=>splitAuditFilterText($query['actor']??'',128,'Benutzer'),
        'from'=>splitAuditDate(splitAuditFilterText($query['from']??'',10,'Datum von')),'to'=>splitAuditDate(splitAuditFilterText($query['to']??'',10,'Datum bis')),
        'sort'=>splitAuditFilterText($query['sort']??'newest',10,'Sortierung'),'size'=>(int)$size,'page'=>(int)$page];
    if($filters['category']!==''&&!array_key_exists($filters['category'],splitAuditCategories())||!in_array($filters['sort'],['newest','oldest'],true)||($filters['from']!==''&&$filters['to']!==''&&$filters['from']>$filters['to']))throw new InvalidArgumentException('Kategorie, Sortierung oder Zeitraum ist ungültig.');
    return $filters;
}
function splitAuditQueryParts(string $siteId,array $filters,bool $includeCategory=true):array
{
    $from=' FROM cms_audit_events e LEFT JOIN cms_users u ON u.site_id=e.site_id AND u.user_id=e.actor_id WHERE e.site_id=:site';$params=['site'=>$siteId];
    if($filters['q']!==''){$pattern='%'.str_replace(['!','%','_'],['!!','!%','!_'],$filters['q']).'%';$clauses=[];
        foreach(['e.action','e.object_type','e.object_id','e.actor_id','u.display_name','e.details_json'] as $idx=>$column){$key='term'.$idx;$clauses[]=$column." LIKE :$key ESCAPE '!'";$params[$key]=$pattern;}
        $from.=' AND ('.implode(' OR ',$clauses).')';}
    if($includeCategory&&$filters['category']!==''){$from.=' AND '.splitAuditCategorySql().'=:category';$params['category']=$filters['category'];}
    if($filters['action']!==''){$from.=' AND e.action=:action';$params['action']=$filters['action'];}
    if($filters['actor']==='@system'){$from.=' AND e.actor_id IS NULL';}elseif($filters['actor']!==''){$from.=' AND e.actor_id=:actor';$params['actor']=$filters['actor'];}
    if($filters['from']!==''){$from.=' AND e.created_at>=:from_date';$params['from_date']=$filters['from'];}
    // Lexical half-open day range includes UTC timestamps and historic date-only entries.
    if($filters['to']!==''){$from.=' AND e.created_at<:to_date';$params['to_date']=($filters['to']==='9999-12-31'?'9999-12-31T23:59:59.999999Z':(new DateTimeImmutable($filters['to'],new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d'));}
    return [$from,$params];
}
function splitAuditList(PDO $db,string $siteId,array $filters):array
{
    [$from,$params]=splitAuditQueryParts($siteId,$filters);$count=$db->prepare('SELECT COUNT(*)'.$from);$count->execute($params);$total=(int)$count->fetchColumn();
    $pages=max(1,(int)ceil($total/$filters['size']));$page=min($filters['page'],$pages);if($filters['page']>$pages)return ['items'=>[],'total'=>$total,'pages'=>$pages,'page'=>$page,'out_of_range'=>true];
    $direction=$filters['sort']==='oldest'?'ASC':'DESC';
    $query=$db->prepare('SELECT e.event_id,e.created_at,e.action,e.actor_id,e.object_type,e.object_id,substr(e.details_json,1,4096) AS details_json,length(e.details_json)>4096 AS details_truncated,u.display_name,'.splitAuditCategorySql().' AS category'.$from.' ORDER BY e.created_at '.$direction.',e.event_id '.$direction.' LIMIT :limit OFFSET :offset');
    foreach($params as $key=>$value)$query->bindValue(':'.$key,$value,PDO::PARAM_STR);$query->bindValue(':limit',$filters['size'],PDO::PARAM_INT);$query->bindValue(':offset',($page-1)*$filters['size'],PDO::PARAM_INT);$query->execute();
    return ['items'=>$query->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'pages'=>$pages,'page'=>$page,'out_of_range'=>false];
}
function splitAuditFacetCounts(PDO $db,string $siteId,array $filters):array
{
    [$from,$params]=splitAuditQueryParts($siteId,$filters,false);$query=$db->prepare('SELECT '.splitAuditCategorySql().' AS category, COUNT(*) AS amount'.$from.' GROUP BY category');$query->execute($params);
    $counts=array_fill_keys(array_keys(splitAuditCategories()),0);foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row)$counts[$row['category']]=(int)$row['amount'];return $counts;
}
function splitAuditOptions(PDO $db,string $siteId,array $filters):array
{
    // Facet options remain relevant to the active search/category/date filters.
    [$from,$params]=splitAuditQueryParts($siteId,array_replace($filters,['action'=>'']));
    $q=$db->prepare('SELECT e.action,COUNT(*) AS amount'.$from.' GROUP BY e.action ORDER BY amount DESC,e.action ASC LIMIT 200');$q->execute($params);$actions=$q->fetchAll(PDO::FETCH_ASSOC);
    [$from,$params]=splitAuditQueryParts($siteId,array_replace($filters,['actor'=>'']));
    $q=$db->prepare('SELECT e.actor_id,u.display_name,COUNT(*) AS amount'.$from.' GROUP BY e.actor_id,u.display_name ORDER BY amount DESC,e.actor_id ASC LIMIT 200');$q->execute($params);
    return ['actions'=>$actions,'actors'=>$q->fetchAll(PDO::FETCH_ASSOC)];
}
function splitAuditDetail(PDO $db,string $siteId,string $eventId):?array
{
    $eventId=splitAuditFilterText($eventId,128,'Ereignis');if($eventId==='')throw new InvalidArgumentException('Ereigniskennung fehlt.');
    $q=$db->prepare('SELECT e.event_id,e.created_at,e.action,e.actor_id,e.object_type,e.object_id,substr(e.details_json,1,65536) AS details_json,length(e.details_json)>65536 AS details_truncated,u.display_name,'.splitAuditCategorySql().' AS category FROM cms_audit_events e LEFT JOIN cms_users u ON u.site_id=e.site_id AND u.user_id=e.actor_id WHERE e.site_id=? AND e.event_id=?');$q->execute([$siteId,$eventId]);$row=$q->fetch(PDO::FETCH_ASSOC);return is_array($row)?$row:null;
}
function splitAuditActorLabel(array $event):string{return is_string($event['display_name']??null)&&$event['display_name']!==''?$event['display_name']:(is_string($event['actor_id']??null)?$event['actor_id']:'System / unbekannt');}
/** Display only, no mutation. Conceal obvious credential-like fields in valid JSON. */
function splitAuditDetailsText(string $json,bool $truncated=false,int $limit=65536):string
{
    if($truncated)return 'Details sind länger als die Anzeigebegrenzung. Vollständige Speicherung bleibt unverändert.';
    try{$decoded=json_decode($json,false,32,JSON_THROW_ON_ERROR);$redact=function(mixed $value)use(&$redact):mixed{
        if(is_object($value)){foreach($value as $key=>$entry){$name=strtolower((string)$key);if(preg_match('/(?:password|passwd|passphrase|secret|credential|authorization|access.?token|refresh.?token|api.?key|session.?id|cookie|csrf|private.?key|client.?secret)/i',$name))$value->{$key}='[geschützt]';else $value->{$key}=$redact($entry);}return $value;}
        return is_array($value)?array_map($redact,$value):$value;
    };$text=json_encode($redact($decoded),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    catch(Throwable){return 'Historische Detaildaten sind nicht als gültiges JSON darstellbar. Der Originaleintrag bleibt gespeichert.';}
    if(strlen($text)>$limit)return mb_strcut($text,0,$limit,'UTF-8')."\n[Anzeige gekürzt]";return $text;
}
function splitAuditHref(array $filters,array $changes=[]):string
{
    $values=array_replace($filters,$changes);$values=array_filter($values,static fn($value)=>$value!==''&&$value!==null&&$value!==false);
    return 'admin-audit.php?'.http_build_query($values,'','&',PHP_QUERY_RFC3986);
}
