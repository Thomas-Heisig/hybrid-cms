<?php
declare(strict_types=1);

namespace HybridCms\CanonicalEditorialComments;

use InvalidArgumentException;

const ROLE='comment';
const RELATION='commentsOn';

function text(mixed $value,int $limit,bool $blank=false):string
{
    if(!is_string($value)||strlen($value)>$limit||!mb_check_encoding($value,'UTF-8')
        ||(!$blank&&trim($value)==='')||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value)===1){
        throw new InvalidArgumentException('Invalid canonical comment display text.');
    }
    return $value;
}

/** Preserve historical date text without inferring an absent timezone. */
function displayInstant(mixed $value):string
{
    if(!is_string($value)||preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})[T ]([0-9]{2}):([0-9]{2})(?::([0-9]{2}))?(?:Z|[+-](?:0[0-9]|1[0-4]):[0-5][0-9])?\z/D',$value,$m)!==1
        ||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||(int)$m[4]>23||(int)$m[5]>59||(int)($m[6]??0)>59){
        throw new InvalidArgumentException('Invalid historical comment date.');
    }
    return $value;
}

/** Exact display-field whitelist. The original source/provenance is never part of this projection. */
function displayFields(array $payload):array
{
    $fields=$payload['fields']??[];$meta=$fields['attributes']['comment']??null;
    if(($fields['role']??null)!==ROLE||($fields['format']??'plain')!=='plain'
        ||!is_array($meta)||array_diff_key($meta,array_fill_keys(['archive_id','kind','datetime','display_date','source_slug'],true))!==[]
        ||!is_int($meta['archive_id']??null)||$meta['archive_id']<1||$meta['archive_id']>999999999
        ||!in_array($meta['kind']??null,['comment','pingback'],true)){
        throw new InvalidArgumentException('Invalid canonical comment metadata.');
    }
    $source=$meta['source_slug']??null;
    if($source!==null&&($meta['kind']!=='pingback'||!is_string($source)||strlen($source)>100
        ||preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$source)!==1)){
        throw new InvalidArgumentException('Invalid comment source address.');
    }
    $result=['id'=>$meta['archive_id'],'kind'=>$meta['kind'],'author'=>text($fields['title']??null,180),
        'datetime'=>displayInstant($meta['datetime']??null),'display_date'=>text($meta['display_date']??null,160),
        'text'=>text($fields['body']??null,32768)];
    if($source!==null)$result['source_slug']=$source;
    return $result;
}

/** Only a single relationship to one actual editorial article may be published. */
function parentId(array $edges):int
{
    if(count($edges)!==1||($edges[0]['relation']??null)!==RELATION||!is_int($edges[0]['target_id']??null)
        ||$edges[0]['target_id']<1){
        throw new InvalidArgumentException('Canonical comment requires exactly one article relation.');
    }
    return $edges[0]['target_id'];
}
function articleRole(mixed $role):bool
{
    return in_array($role,['page','post','project','chapter','source','reference','service'],true);
}
