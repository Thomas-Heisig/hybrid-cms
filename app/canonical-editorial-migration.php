<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialMigration;

use InvalidArgumentException;
use LogicException;

/**
 * Independent, portable migration plan for one future authoritative record/version store.
 * No storage mutation, no public activation, no deletion. Legacy origins are immutable identifiers,
 * never an editor or storage choice. An input may be the data section of an existing native export.
 */
const SCHEMA = 2;
const FAMILIES = [
    'classic'=>['records'=>'content','versions'=>'versions','namespace'=>'/index.php?seite='],
    'structured'=>['records'=>'structured_content','versions'=>'structured_versions','namespace'=>'/structured.php?slug='],
];

function positive(mixed $value): int
{
    if ((!is_int($value) && (!is_string($value) || !ctype_digit($value)))
        || (int)$value < 1 || (int)$value > intdiv(PHP_INT_MAX - 1, 2)) {
        throw new InvalidArgumentException('Ungültige Quell-ID.');
    }
    return (int)$value;
}

/** Stable for the entire migration; independent of export order, gaps, or deleted neighbours. */
function globalId(string $namespace, mixed $legacyId): int
{
    if (!isset(FAMILIES[$namespace])) { throw new InvalidArgumentException('Unbekannter Namensraum.'); }
    return positive($legacyId) * 2 - ($namespace === 'classic' ? 1 : 0);
}

/** One uniform payload, with exact reversible field mapping and all other native metadata retained. */
function payload(array $native, string $namespace): array
{
    $fields=[]; $sourceKeys=[]; $remaining=$native;
    $map=[
        'role'=>['type'],'title'=>['title'],'slug'=>['slug'],'body'=>['body'],
        'summary'=>$namespace === 'classic' ? ['excerpt','summary'] : ['summary','excerpt'],
        'format'=>['body_format'],'status'=>['status'],'layout'=>['layout'],
        'image'=>['image'],'target'=>['target'],
    ];
    foreach ($map as $field=>$candidates) {
        foreach ($candidates as $key) {
            if (!array_key_exists($key,$remaining)) { continue; }
            $fields[$field]=$remaining[$key]; $sourceKeys[$field]=$key;
            unset($remaining[$key]); break;
        }
    }
    return ['fields'=>$fields,'extensions'=>$remaining,'source_keys'=>$sourceKeys];
}

function restorePayload(array $p): array
{
    $result=$p['extensions'];
    foreach ($p['source_keys'] as $field=>$key) {
        if (array_key_exists($key,$result) || !array_key_exists($field,$p['fields'])) {
            throw new LogicException('Mehrdeutige Feldzuordnung im Migrationsplan.');
        }
        $result[$key]=$p['fields'][$field];
    }
    return $result;
}

function rows(array $data,string $key): array
{
    if (!isset($data[$key]) || !is_array($data[$key])) {
        throw new InvalidArgumentException('Fehlender nativer Abschnitt: '.$key);
    }
    return array_values($data[$key]);
}

function snapshot(mixed $value): array
{
    if (is_string($value)) { $value=json_decode($value,true,64,JSON_THROW_ON_ERROR); }
    if (!is_array($value)) { throw new InvalidArgumentException('Ungültige Fassung.'); }
    return $value;
}

function sameSemantic(mixed $a,mixed $b): bool
{
    if (!is_array($a) || !is_array($b)) { return $a===$b; }
    if (count($a)!==count($b) || array_is_list($a)!==array_is_list($b)) { return false; }
    foreach ($a as $k=>$v) {
        if (!array_key_exists($k,$b) || !sameSemantic($v,$b[$k])) { return false; }
    }
    return true;
}

function validSlug(string $slug): bool
{
    return strlen($slug)<=100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug)===1;
}

/** Retain native address in its own route namespace; create a unique future canonical slug only. */
function canonicalAddresses(array &$records, array &$review): void
{
    $groups=[]; $reserved=[];
    foreach ($records as $id=>$row) {
        $slug=$row['origin_slug'];
        if (!validSlug($slug)) { $slug='inhalt-'.$id; }
        $groups[$slug][]=$id; $reserved[$slug]=true;
    }
    ksort($groups,SORT_STRING);
    foreach ($groups as $slug=>$ids) {
        sort($ids,SORT_NUMERIC);
        if (count($ids)>1) {
            $review[]=['kind'=>'same_slug_alternatives','source_identities'=>array_map(
                fn(int $id):array=>$records[$id]['origin'],$ids),
                'record_ids'=>$ids,'decision'=>'keep_separate_review_required'];
        }
        // Keep the familiar address for the first classic origin, while both legacy routes remain exact.
        usort($ids,fn(int $a,int $b):int=>[$records[$a]['origin']['namespace']==='classic'?0:1,$a]
            <=>[$records[$b]['origin']['namespace']==='classic'?0:1,$b]);
        foreach ($ids as $i=>$id) {
            $candidate=$slug;
            if ($i>0) {
                $n=0;
                do {
                    $suffix='-alt-'.$id.($n>0?'-'.$n:''); $n++;
                    $candidate=rtrim(substr($slug,0,100-strlen($suffix)),'-').$suffix;
                } while (isset($reserved[$candidate]));
                $reserved[$candidate]=true;
            }
            $records[$id]['canonical_slug']=$candidate;
        }
    }
}

/** Non-destructive conversion of known references; unresolved references are explicit review issues. */
function edge(array &$edges,array &$issues,array $records,int $source,string $targetNamespace,mixed $targetId,
              string $relation,string $lane,?int $version=null,?string $detail=null): void
{
    try { $target=globalId($targetNamespace,$targetId); }
    catch (InvalidArgumentException) {
        $issues[]=['kind'=>'invalid_relation_target','source_id'=>$source,'lane'=>$lane,'version_id'=>$version];
        return;
    }
    if (!isset($records[$target])) {
        $issues[]=['kind'=>'unresolved_relation_target','source_id'=>$source,'target_id'=>$target,'lane'=>$lane,'version_id'=>$version];
        return;
    }
    $entry=['source_id'=>$source,'target_id'=>$target,'relation'=>$relation,'lane'=>$lane,'version_id'=>$version];
    if ($detail!==null) { $entry['detail']=$detail; }
    $edges[]=$entry;
}

function payloadEdges(array $native,string $namespace,int $id,string $lane,?int $version,array $records,array &$edges,array &$issues): void
{
    if ($namespace==='structured') {
        foreach (($native['relations']??[]) as $item) {
            if (!is_array($item) || (int)($item['source_id']??0)!==$records[$id]['origin']['id']) {
                $issues[]=['kind'=>'relation_owner_mismatch','source_id'=>$id,'lane'=>$lane,'version_id'=>$version];
                continue;
            }
            edge($edges,$issues,$records,$id,'structured',$item['target_id']??null,(string)($item['relation_type']??''),$lane,$version);
        }
        return;
    }
    foreach (($native['classic_parent_pages']??[]) as $parent) {
        edge($edges,$issues,$records,$id,'classic',$parent,'partOf',$lane,$version);
    }
    $topics=$native['classic_topics']??[];
    if (is_array($topics)) {
        $values=[];
        if (is_string($topics['primary']??null)) { $values[]=['value'=>$topics['primary'],'detail'=>'primary']; }
        foreach (($topics['secondary']??[]) as $topic) { $values[]=['value'=>$topic,'detail'=>'secondary']; }
        foreach ($values as $topic) {
            // Non-numeric installation-defined category keys remain exact payload metadata.
            if (is_string($topic['value']) && preg_match('/\Atopic-([1-9][0-9]*)\z/D',$topic['value'],$m)) {
                edge($edges,$issues,$records,$id,'structured',$m[1],'belongsTo',$lane,$version,$topic['detail']);
            }
        }
    }
}

/** Preserve the semantic role and recognize existing source metadata without inventing categories. */
function editorialFacets(array $row): array
{
    $facets=[];$role=(string)($row['type']??'');
    if ($role!=='') { $facets[]=$role; }
    if (is_string($row['editorial_custom_type']??null)&&$row['editorial_custom_type']!=='') {
        $facets[]='custom:'.$row['editorial_custom_type'];
    }
    $body=$row['body']??'';
    if (is_string($body)&&str_starts_with($body,':::cms11-chronology-v1')) {
        $parts=preg_split('/\r\n|\n|\r/',$body,4);
        if (count($parts)>=3&&$parts[2]===':::'&&strlen($parts[1])<=16000) {
            try { $meta=json_decode($parts[1],true,8,JSON_THROW_ON_ERROR); }
            catch (\JsonException) { $meta=null; }
            if (is_array($meta)&&is_string($meta['kind']??null)&&$meta['kind']!=='') {
                $facets[]='chronology';$facets[]='chronology:'.$meta['kind'];
                if ($meta['kind']==='place') { $facets[]='place'; }
            }
        }
    }
    return array_values(array_unique($facets));
}

/** Full plan with global IDs for records and revisions and a single relationship namespace.
 *  Existing redirects are preserved exactly, not mistaken for one alias per record.
 */
function plan(array $native): array
{
    $records=[];$versions=[];$aliases=[];$edges=[];$issues=[];$review=[];$originalRelations=[];
    foreach (FAMILIES as $namespace=>$family) {
        foreach (rows($native,$family['records']) as $row) {
            $sourceId=positive($row['id']??null);$id=globalId($namespace,$sourceId);
            if (isset($records[$id])) { throw new InvalidArgumentException('Doppelte native Identität.'); }
            $pin=$row['published_version_id']??null;
            $records[$id]=[
                'id'=>$id,'origin'=>['namespace'=>$namespace,'id'=>$sourceId],
                'semantic_role'=>(string)($row['type']??''),
                // The classification is a facet, never a separate table/editor.
                'semantic_facets'=>editorialFacets($row),
                'origin_slug'=>(string)($row['slug']??''),
                'current'=>payload($row,$namespace),
                'published_version_id'=>$pin===null||$pin===''||$pin===0||$pin==='0'?null:globalId($namespace,$pin),
                'working_copy'=>null,
            ];
        }
    }
    ksort($records,SORT_NUMERIC);
    $perRecord=[];
    foreach (FAMILIES as $namespace=>$family) {
        foreach (rows($native,$family['versions']) as $row) {
            $sourceId=positive($row['id']??null);$versionId=globalId($namespace,$sourceId);
            $contentId=globalId($namespace,$row['content_id']??null);
            $number=positive($row['version_number']??null);
            if (isset($versions[$versionId]) || isset($perRecord[$contentId][$number]) || !isset($records[$contentId])) {
                throw new InvalidArgumentException('Doppelte oder verwaiste native Fassung.');
            }
            $p=snapshot($row['snapshot']??null);$meta=$row;unset($meta['snapshot']);
            $versions[$versionId]=[
                'id'=>$versionId,'record_id'=>$contentId,'number'=>$number,
                'origin'=>['namespace'=>$namespace,'id'=>$sourceId],
                'metadata'=>$meta,'payload'=>payload($p,$namespace),
            ];
            $perRecord[$contentId][$number]=$versionId;
            payloadEdges($p,$namespace,$contentId,'history',$versionId,$records,$edges,$issues);
        }
    }
    ksort($versions,SORT_NUMERIC);
    foreach (rows($native,'working_drafts') as $row) {
        $id=globalId('classic',$row['content_id']??null);
        if (!isset($records[$id])||$records[$id]['working_copy']!==null) { throw new InvalidArgumentException('Ungültige Arbeitsfassung.'); }
        $base=$row['base_version_id']??null;$globalBase=null;
        if ($base!==null && $base!=='' && $base!==0 && $base!=='0') {
            $globalBase=globalId('classic',$base);
            if (($versions[$globalBase]['record_id']??null)!==$id) {
                $issues[]=['kind'=>'invalid_draft_base','record_id'=>$id,'version_id'=>$globalBase];
            }
        }
        $p=snapshot($row['snapshot']??null);$meta=$row;unset($meta['snapshot']);
        $records[$id]['working_copy']=['base_version_id'=>$globalBase,'metadata'=>$meta,'payload'=>payload($p,'classic')];
        payloadEdges($p,'classic',$id,'working',null,$records,$edges,$issues);
    }
    foreach (rows($native,'structured_relations') as $row) {
        $originalRelations[]=$row;
        $id=globalId('structured',$row['source_id']??null);
        if (!isset($records[$id])) { $issues[]=['kind'=>'unresolved_relation_source','source_id'=>$id]; continue; }
        edge($edges,$issues,$records,$id,'structured',$row['target_id']??null,(string)($row['relation_type']??''),'working');
    }
    foreach ($records as $id=>&$record) {
        $namespace=$record['origin']['namespace'];
        $current=restorePayload($record['current']);
        if ($namespace==='structured') {
            $record['working_copy']=['base_version_id'=>$record['published_version_id'],'metadata'=>[],
                'payload'=>null,'derived_from_current'=>true];
        } else {
            payloadEdges($current,$namespace,$id,'current',null,$records,$edges,$issues);
        }
        $pin=$record['published_version_id'];
        if ($pin!==null) {
            $v=$versions[$pin]??null;
            if ($v===null||$v['record_id']!==$id||($v['payload']['fields']['status']??'')!=='published'
                ||($namespace==='classic'&&!($v['metadata']['published']??false))) {
                $issues[]=['kind'=>'invalid_public_pin','record_id'=>$id,'version_id'=>$pin];
                continue;
            }
            $record['origin_slug']=(string)($v['payload']['fields']['slug']??$record['origin_slug']);
            $record['public_pin_verified']=true;
            payloadEdges(restorePayload($v['payload']),$namespace,$id,'published',$pin,$records,$edges,$issues);
        } else {
            $record['public_pin_verified']=false;
            if (($current['status']??'')==='published') { $issues[]=['kind'=>'published_without_pin','record_id'=>$id]; }
        }
    }
    unset($record);
    canonicalAddresses($records,$review);
    $seenAliases=[];
    foreach ($records as $id=>$record) {
        $namespace=$record['origin']['namespace'];
        $slug=$record['origin_slug'];
        // A private draft is not silently made a public alias.
        if (!($record['public_pin_verified']??false)) { continue; }
        if (!validSlug($slug)) { $issues[]=['kind'=>'invalid_public_slug','record_id'=>$id]; continue; }
        $route=FAMILIES[$namespace]['namespace'].$slug;
        if (isset($seenAliases[$route])) { $issues[]=['kind'=>'same_namespace_route_collision','record_id'=>$id,'other_id'=>$seenAliases[$route]]; }
        $seenAliases[$route]=$id;
        $aliases[]=['legacy_route'=>$route,'record_id'=>$id,'origin'=>$record['origin'],'visibility'=>'public'];
    }
    // Preserve review links privately. They are NOT public relationships or a merge of documents.
    $reviewLinks=[];
    foreach ($review as $group) {
        $ids=$group['record_ids'];
        for ($i=0;$i<count($ids);$i++) for ($j=$i+1;$j<count($ids);$j++) {
            $reviewLinks[]=['record_id'=>$ids[$i],'alternative_id'=>$ids[$j],'relation'=>'possibleSameSubject','visibility'=>'review'];
        }
    }
    $redirects=rows($native,'redirects');
    $result=[
        'schema'=>SCHEMA,'kind'=>'authoritative-content-migration-plan','cutover_allowed'=>false,
        'record_storage'=>'one_collection','records'=>array_values($records),'versions'=>array_values($versions),
        'relationships'=>$edges,'legacy_routes'=>$aliases,'legacy_redirects'=>$redirects,
        'review_groups'=>$review,'review_links'=>$reviewLinks,'issues'=>$issues,
        'roundtrip'=>['native_structured_relationships'=>$originalRelations],
    ];
    $result['counts']=['records'=>count($records),'versions'=>count($versions),'legacy_routes'=>count($aliases),
        'redirects'=>count($redirects),'native_working_copies'=>count(rows($native,'working_drafts')),
        'native_structured_relationships'=>count($originalRelations),'global_relationship_lanes'=>count($edges),
        'collision_reviews'=>count($review),'issues'=>count($issues)];
    $result['native_roundtrip_verified']=verifyRoundtrip($native,$result);
    return $result;
}

/** Read-only losslessness proof for every native editorial row and historical snapshot.
 *  Snapshot JSON serialization is semantic; exact source backup bytes remain archived separately.
 */
function verifyRoundtrip(array $native,array $plan): bool
{
    $rebuilt=['content'=>[],'structured_content'=>[],'versions'=>[],'structured_versions'=>[],'working_drafts'=>[]];
    foreach ($plan['records'] as $record) {
        $namespace=$record['origin']['namespace'];$key=FAMILIES[$namespace]['records'];
        $row=restorePayload($record['current']);$rebuilt[$key][(int)$row['id']]=$row;
        if ($namespace==='classic'&&is_array($record['working_copy'])) {
            $w=$record['working_copy'];$r=$w['metadata']+['snapshot'=>restorePayload($w['payload'])];
            $rebuilt['working_drafts'][(int)$r['content_id']]=$r;
        }
    }
    foreach ($plan['versions'] as $v) {
        $key=FAMILIES[$v['origin']['namespace']]['versions'];
        $r=$v['metadata']+['snapshot'=>restorePayload($v['payload'])];
        $rebuilt[$key][(int)$r['id']]=$r;
    }
    foreach ($rebuilt as $key=>$set) {
        $expected=[];$idKey=$key==='working_drafts'?'content_id':'id';
        foreach (rows($native,$key) as $row) {
            if (array_key_exists('snapshot',$row)) { $row['snapshot']=snapshot($row['snapshot']); }
            $expected[(int)$row[$idKey]]=$row;
        }
        if (!sameSemantic($expected,$set)) { return false; }
    }
    return sameSemantic(rows($native,'structured_relations'),$plan['roundtrip']['native_structured_relationships'])
        && sameSemantic(rows($native,'redirects'),$plan['legacy_redirects']);
}
