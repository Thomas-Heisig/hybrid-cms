<?php
declare(strict_types=1);

/** A bounded, site-scoped editorial projection; never mutates imported redirect records. */
function splitRedirectAdminRows(PDO $db, string $site, string $kind, string $status, string $search, int $page, int $size, string $targetSearch = ''): array
{
    $size = in_array($size, [25, 50, 100], true) ? $size : 25;
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $cte = <<<'SQL'
WITH current_publication AS (
  SELECT v.content_id,v.slug,v.title,p.route
  FROM content_publications p
  JOIN content_versions v ON v.site_id=p.site_id AND v.version_id=p.version_id AND v.content_id=p.content_id
  JOIN content_items i ON i.site_id=p.site_id AND i.content_id=p.content_id AND i.deleted_at IS NULL
  WHERE p.site_id=:site AND v.lifecycle='published'
    AND COALESCE(p.published_at,p.scheduled_at)<=:now AND (p.expires_at IS NULL OR p.expires_at>:now)
    AND p.version_id=(SELECT p2.version_id FROM content_publications p2
      JOIN content_versions v2 ON v2.site_id=p2.site_id AND v2.version_id=p2.version_id AND v2.content_id=p2.content_id
      WHERE p2.site_id=p.site_id AND p2.content_id=p.content_id AND v2.lifecycle='published'
        AND COALESCE(p2.published_at,p2.scheduled_at)<=:now AND (p2.expires_at IS NULL OR p2.expires_at>:now)
      ORDER BY COALESCE(p2.published_at,p2.scheduled_at) DESC,v2.version_no DESC LIMIT 1)
    AND COALESCE(json_type(v.metadata_json, '$.public_unlisted'), '') <> 'true'
    AND v.slug <> '' AND v.slug NOT GLOB '*[^a-z0-9-]*' AND v.slug NOT LIKE '-%' AND v.slug NOT LIKE '%-' AND v.slug NOT LIKE '%--%'
), entries AS (
 SELECT r.*,p.title AS target_title,p.slug AS target_slug,p.route AS target_route,
 CASE WHEN r.resolution_status='unresolved' THEN 'unresolved'
      WHEN r.resolution_status='resolved' AND p.content_id IS NOT NULL THEN 'public'
      WHEN r.resolution_status='resolved' THEN 'inactive' ELSE 'other' END AS display_status
 FROM content_redirects r LEFT JOIN current_publication p ON p.content_id=r.target_content_id
 WHERE r.site_id=:site
)
SQL;
    $bind = ['site'=>$site,'now'=>$now];
    $kindQuery=$db->prepare($cte . ' SELECT legacy_namespace,COUNT(*) AS total FROM entries GROUP BY legacy_namespace ORDER BY legacy_namespace');
    $kindQuery->execute($bind);
    $kinds=[];
    foreach($kindQuery->fetchAll(PDO::FETCH_ASSOC) as $row){$kinds[(string)$row['legacy_namespace']]=(int)$row['total'];}
    $statusQuery=$db->prepare($cte . ' SELECT display_status,COUNT(*) AS total FROM entries GROUP BY display_status');
    $statusQuery->execute($bind);
    $counts=['public'=>0,'inactive'=>0,'unresolved'=>0,'other'=>0];
    foreach($statusQuery->fetchAll(PDO::FETCH_ASSOC) as $row){$counts[$row['display_status']]=(int)$row['total'];}
    if (!isset($kinds[$kind])) {$kind='all';}
    if (!in_array($status,['all','resolved','public','inactive','unresolved','other'],true)) {$status='all';}
    $where=' WHERE 1=1';$params=$bind;
    if ($kind!=='all') {$where.=' AND legacy_namespace=:kind';$params['kind']=$kind;}
    if ($status==='resolved') {$where.=" AND resolution_status='resolved'";}
    elseif($status!=='all') {$where.=' AND display_status=:status';$params['status']=$status;}
    if ($search!=='') {
        $where.=" AND (old_path LIKE :search ESCAPE '!' OR new_path LIKE :search ESCAPE '!' OR source LIKE :search ESCAPE '!' OR legacy_source_id LIKE :search ESCAPE '!' OR target_title LIKE :search ESCAPE '!' OR target_slug LIKE :search ESCAPE '!')";
        $params['search']=splitRedirectAdminLike($search);
    }
    $q=$db->prepare($cte.' SELECT COUNT(*) FROM entries'.$where);$q->execute($params);$total=(int)$q->fetchColumn();
    $pages=max(1,(int)ceil($total/$size));$page=min(max(1,$page),$pages);
    $q=$db->prepare($cte.' SELECT * FROM entries'.$where.' ORDER BY legacy_namespace,old_path,redirect_id LIMIT :limit OFFSET :offset');
    foreach($params as $key=>$value){$q->bindValue(':'.$key,$value);}
    $q->bindValue(':limit',$size,PDO::PARAM_INT);$q->bindValue(':offset',($page-1)*$size,PDO::PARAM_INT);$q->execute();$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    // Suggestions are bounded and queryable across the entire published catalogue, plus the current rows' real targets.
    $targetParams=$bind;$targetWhere='';
    if($targetSearch!==''){$targetWhere=" WHERE (title LIKE :target ESCAPE '!' OR slug LIKE :target ESCAPE '!' OR content_id LIKE :target ESCAPE '!')";$targetParams['target']=splitRedirectAdminLike($targetSearch);}
    $q=$db->prepare($cte.' SELECT content_id,title,slug FROM current_publication'.$targetWhere.' ORDER BY title,content_id LIMIT 60');$q->execute($targetParams);
    $targets=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $target){$targets[$target['content_id']]=$target;}
    foreach($rows as $row){if(is_string($row['target_content_id']) && is_string($row['target_title'])){$targets[$row['target_content_id']]=['content_id'=>$row['target_content_id'],'title'=>$row['target_title'],'slug'=>$row['target_slug']];}}
    return compact('kind','status','kinds','counts','total','pages','page','size','rows','targets');
}
function splitRedirectAdminLike(string $search): string {return '%'.str_replace(['!','%','_'],['!!','!%','!_'],$search).'%';}
function splitRedirectKindLabel(string $kind): string {return match($kind){'classic'=>'Klassische Altadressen','tag'=>'Schlagwörter / Tags','editorial'=>'Redaktionelle Zuordnungen','editorial-merge'=>'Zusammengeführte Inhalte',default=>$kind!==''?$kind:'Ohne Kategorie'};}