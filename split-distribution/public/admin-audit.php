<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-audit-log.php';

function splitAuditRenderEvent(array $event,array $filters,bool $detail=false):void
{
    $label=splitAuditActionLabel($event['action']);$category=splitAuditCategories()[$event['category']]['label']??'Sonstige / historisch';$actor=splitAuditActorLabel($event);
    if(!$detail)echo '<li><details class="admin-compact-item"><summary><span><strong>'.h($label).'</strong><small>'.h($category).' · '.h($event['created_at']).' · '.h($actor).'</small></span></summary><div class="admin-compact-body">';
    else echo '<article class="cms-dashboard-card"><h2>'.h($label).'</h2>';
    echo '<dl class="cms-mail-meta"><dt>Kategorie</dt><dd>'.h($category).'</dd><dt>Aktion</dt><dd><code>'.h($event['action']).'</code></dd><dt>Zeitpunkt (UTC)</dt><dd>'.h($event['created_at']).'</dd><dt>Person</dt><dd>'.h($actor).'</dd><dt>Objektart</dt><dd>'.h($event['object_type']).'</dd>';
    if(is_string($event['object_id'])&&$event['object_id']!=='')echo '<dt>Objektkennung</dt><dd><code>'.h($event['object_id']).'</code></dd>';
    if($detail)echo '<dt>Ereignis-ID</dt><dd><code>'.h($event['event_id']).'</code></dd>';
    echo '</dl><h3>Protokollierte Details</h3><pre>'.h(splitAuditDetailsText($event['details_json'],(bool)$event['details_truncated'],$detail?65536:8192)).'</pre>';
    if(!$detail)echo '<p><a href="'.h(splitAuditHref($filters,['event'=>$event['event_id']])).'">Ereignisdetails öffnen</a></p></div></details></li>';
    else echo '</article>';
}
function splitAuditSelect(string $name,string $label,array $values,string $selected):void
{
    if($selected!==''&&!array_key_exists($selected,$values))$values[$selected]=$selected;
    echo '<div><label for="audit-'.h($name).'">'.h($label).'</label><select name="'.h($name).'" id="audit-'.h($name).'">';
    foreach($values as $key=>$value)echo '<option value="'.h((string)$key).'"'.((string)$key===$selected?' selected':'').'>'.h($value).'</option>';
    echo '</select></div>';
}
try {
    splitSecurityHeaders(true);$site=splitSiteInstance();$user=splitCurrentUser();if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Dieser Bereich ist Admins vorbehalten.');}
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);header('Allow: GET');exit;}
    $filters=splitAuditFilters($_GET);$cms=splitCmsDatabase();$eventId=splitAuditFilterText($_GET['event']??'',128,'Ereignis');
    if($eventId!==''){
        $event=splitAuditDetail($cms,$site['site_id'],$eventId);if($event===null){http_response_code(404);exit('Dieses Protokollereignis existiert nicht.');}
        splitHtmlStart($site,'Auditprotokoll · Ereignisdetails',true);
        echo '<header class="cms-content-header"><div><h1>Ereignisdetails</h1><p>Unveränderte Protokolldaten dieser Instanz; Zugangsdatenähnliche Felder werden für die Anzeige verborgen.</p></div><a class="cms-secondary-action" href="'.h(splitAuditHref($filters)).'">Zurück zum Protokoll</a></header>';
        splitAuditRenderEvent($event,$filters,true);splitHtmlEnd('',true);exit;
    }
    $result=splitAuditList($cms,$site['site_id'],$filters);if($result['out_of_range']){http_response_code(404);exit('Diese Protokollseite existiert nicht.');}
    $counts=splitAuditFacetCounts($cms,$site['site_id'],$filters);$options=splitAuditOptions($cms,$site['site_id'],$filters);
    $page=$result['page'];$pages=$result['pages'];$total=$result['total'];$categories=splitAuditCategories();
    splitHtmlStart($site,'Auditprotokoll',true);
    echo '<header class="cms-content-header"><div><h1>Auditprotokoll</h1><p>Systemereignisse, redaktionelle Änderungen und Zugriffe nachvollziehen.</p></div><a class="cms-secondary-action" href="admin-audit.php">Alle Filter zurücksetzen</a></header>'
        .'<p><small>Dieses Protokoll kann personenbezogene Daten enthalten. Nur Administratoren dürfen es lesen. Die Filter ändern oder löschen keine Einträge.</small></p>'
        .'<section aria-label="Auditkategorien"><nav class="cms-tabs cms-page-tabs" aria-label="Ereigniskategorien"><a href="'.h(splitAuditHref($filters,['category'=>'','page'=>1])).'"'.($filters['category']===''?' aria-current="page"':'').'>Alle ('.array_sum($counts).')</a>';
    foreach($categories as $key=>$category)echo '<a href="'.h(splitAuditHref($filters,['category'=>$key,'page'=>1])).'"'.($filters['category']===$key?' aria-current="page"':'').'>'.h($category['label']).' ('.(int)$counts[$key].')</a>';
    echo '</nav></section><form class="admin-compact-filters" method="get" role="search"><div><label for="audit-search">Im gesamten Protokoll suchen</label><input type="search" id="audit-search" name="q" maxlength="128" value="'.h($filters['q']).'" placeholder="Aktion, Person, Objekt oder Details"></div>';
    $values=[''=>'Alle Kategorien'];foreach($categories as $key=>$category)$values[$key]=$category['label'];splitAuditSelect('category','Kategorie',$values,$filters['category']);
    $actions=[''=>'Alle Aktionen'];foreach($options['actions'] as $row){$action=$row['action'];$label=splitAuditActionLabel($action);$actions[$action]=($label===$action?$action:$label.' · '.$action).' ('.(int)$row['amount'].')';}splitAuditSelect('action','Aktion',$actions,$filters['action']);
    $actors=[''=>'Alle Personen'];foreach($options['actors'] as $row){$key=$row['actor_id']??'@system';$actors[$key]=splitAuditActorLabel($row).' ('.(int)$row['amount'].')';}splitAuditSelect('actor','Person / System',$actors,$filters['actor']);
    echo '<div><label for="audit-from">Datum von (UTC)</label><input type="date" id="audit-from" name="from" value="'.h($filters['from']).'"></div><div><label for="audit-to">Datum bis (UTC)</label><input type="date" id="audit-to" name="to" value="'.h($filters['to']).'"></div>';
    splitAuditSelect('sort','Sortierung',['newest'=>'Neueste zuerst','oldest'=>'Älteste zuerst'],$filters['sort']);splitAuditSelect('size','Einträge pro Seite',['10'=>'10','25'=>'25','50'=>'50','100'=>'100'],(string)$filters['size']);
    echo '<div class="admin-filter-actions"><button type="submit">Filtern</button><a href="admin-audit.php">Zurücksetzen</a></div></form>';
    echo '<p><strong>'.$total.' Ereignisse gefunden.</strong> '.($total===0?'':('Anzeige '.(($page-1)*$filters['size']+1).'–'.min($page*$filters['size'],$total).' von '.$total.'.')).'</p>';
    if($result['items']===[])echo '<p>Keine Ereignisse gefunden. Suche oder Filter ändern.</p>';
    else{echo '<ol class="admin-compact-list">';foreach($result['items'] as $event)splitAuditRenderEvent($event,$filters);echo '</ol>';}
    echo '<nav aria-label="Protokollseiten">';if($page>2)echo '<a href="'.h(splitAuditHref($filters,['page'=>1])).'">Erste Seite</a> ';
    if($page>1)echo '<a href="'.h(splitAuditHref($filters,['page'=>$page-1])).'">Zurück</a> ';
    echo 'Seite '.$page.' von '.$pages;
    if($page<$pages)echo ' <a href="'.h(splitAuditHref($filters,['page'=>$page+1])).'">Weiter</a>';
    if($page+1<$pages)echo ' <a href="'.h(splitAuditHref($filters,['page'=>$pages])).'">Letzte Seite</a>';
    echo '</nav>';splitHtmlEnd('',true);
} catch(InvalidArgumentException $error){http_response_code(400);exit(h($error->getMessage()));}catch(Throwable $error){splitHttpError($error);}
