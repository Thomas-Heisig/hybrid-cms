<?php
declare(strict_types=1);

require_once __DIR__.'/canonical-editorial-http.php';
require_once __DIR__.'/canonical-editorial-pictures.php';

function canonicalPictureMode():bool
{
    $flag=getenv('CMS_CANONICAL_PICTURE_TEST');
    if($flag===false)return false;
    if($flag!=='1'||getenv('CMS_CANONICAL_REAL_RENDER_TEST')!=='1'||!canonicalTestGuard()){
        http_response_code(503);exit;
    }
    return true;
}

/** Fixed private fixture path, not a request value. */
function canonicalPictureRoot():string
{
    return starterPrivate().DIRECTORY_SEPARATOR.'canonical-isolated'.DIRECTORY_SEPARATOR.'pictures';
}

function canonicalPictureHttp(StarterStorage $native):never
{
    if(!canonicalPictureMode()||($_SERVER['SCRIPT_NAME']??'')!=='/media.php'){
        http_response_code(404);exit;
    }
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','HEAD'],true)){
        http_response_code(405);header('Allow: GET, HEAD');exit;
    }
    // Raw query validation excludes duplicates, aliases, preview/download, free
    // paths, array values, encoding tricks and additional unexpected parameters.
    $query=$_SERVER['QUERY_STRING']??'';
    if(!is_string($query)||preg_match('/\Aid=([1-9][0-9]{0,17})&variant=(original|thumbnail|medium|large)\z/D',$query,$m)!==1){
        http_response_code(404);exit;
    }
    $id=filter_var($m[1],FILTER_VALIDATE_INT);
    if(!is_int($id)||$id<1){http_response_code(404);exit;}
    try{
        $context=canonicalTestContext($native);
        $reader=new \HybridCms\CanonicalEditorialMedia\VerifiedPictures($context['store'],canonicalPictureRoot(),time());
        $image=$reader->picture($id,$m[2]);
    }catch(Throwable){http_response_code(404);exit;}
    if($image===null){http_response_code(404);exit;}
    header('Content-Type: '.$image['mimeType']);
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Length: '.strlen($image['bytes']));
    if($method==='GET')echo $image['bytes'];
    exit;
}
