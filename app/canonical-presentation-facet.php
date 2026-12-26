<?php
declare(strict_types=1);

namespace HybridCms\CanonicalPresentationFacet;

require_once __DIR__.'/canonical-editorial-migration.php';
use InvalidArgumentException;
use function HybridCms\CanonicalEditorialMigration\sameSemantic;

final class AlreadyEqual extends \RuntimeException {}

/** Exact reviewed descriptor; no scripts, file paths or arbitrary settings. */
function validate(mixed $raw):array
{
    if(!is_array($raw)||array_diff(array_keys($raw),['type','intro','search','letters','abbreviations','home_gallery_interval'])!==[]
        ||!is_string($raw['type']??null)||preg_match('/\A[a-z][a-z0-9-]{0,80}\z/D',$raw['type'])!==1
        ||(array_key_exists('intro',$raw)&&(!is_string($raw['intro'])||strlen($raw['intro'])>1000||!mb_check_encoding($raw['intro'],'UTF-8')))){
        throw new InvalidArgumentException('Invalid canonical layout facet.');
    }
    foreach(['search','letters','abbreviations'] as $key)if(array_key_exists($key,$raw)&&!is_bool($raw[$key]))
        throw new InvalidArgumentException('Invalid canonical layout flag.');
    if(array_key_exists('home_gallery_interval',$raw)&&(!is_int($raw['home_gallery_interval'])||
        $raw['home_gallery_interval']<5||$raw['home_gallery_interval']>120))throw new InvalidArgumentException('Invalid canonical gallery interval.');
    return $raw;
}

function allowedRole(array $fields):void
{
    if(!in_array($fields['role']??null,['page','post','project'],true))throw new InvalidArgumentException('Layout facet requires an editorial page, post or project.');
}

/** The legacy scalar is a derived compatibility field, never an independent authority. */
function fromFields(array $fields):?array
{
    $attrs=$fields['attributes']??null;
    if(!is_array($attrs)||!array_key_exists('presentation',$attrs))return null;
    allowedRole($fields);
    $facet=validate($attrs['presentation']);
    if(($fields['layout']??null)!==$facet['type'])throw new InvalidArgumentException('Canonical layout marker conflicts with facet.');
    return $facet;
}

function apply(array $fields,array $facet):array
{
    allowedRole($fields);$facet=validate($facet);
    $attrs=$fields['attributes']??[];
    if(!is_array($attrs))throw new InvalidArgumentException('Canonical layout attributes invalid.');
    $attrs['presentation']=$facet;$fields['attributes']=$attrs;$fields['layout']=$facet['type'];return $fields;
}

/** Legacy import may fill an absent facet, never overwrite a different existing setting. */
function migrationNeeded(array $fields,array $facet):bool
{
    allowedRole($fields);$facet=validate($facet);
    $existing=fromFields($fields);$marker=$fields['layout']??'';
    if(($marker!==''&&$marker!==$facet['type'])||($existing!==null&&!sameSemantic($existing,$facet)))
        throw new InvalidArgumentException('Existing layout requires separate editorial review.');
    return $existing===null;
}
