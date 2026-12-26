<?php
declare(strict_types=1);
// Only run through "php -S 127.0.0.1:PORT -t public bin/canonical-editorial-test-router.php".
if (PHP_SAPI!=='cli-server'||getenv('CMS_CANONICAL_ISOLATED_TEST')!=='1'
    ||!in_array($_SERVER['SERVER_NAME']??'',['127.0.0.1','::1'],true)
    ||!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)) {
    http_response_code(503);exit('Isolierter Prüfserver nicht freigegeben.');
}
define('CANONICAL_TEST_ROUTER',true);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
$public=realpath(dirname(__DIR__).'/public');
if ($path==='/' ) $path='/index.php';
if (in_array($path,['/assets/admin.css','/assets/public.css'],true)) {
    // Serve only the explicit static files, never private content, upload paths or other PHP.
    $file=$public.$path;
    if (is_file($file)&&!is_link($file)&&realpath($file)===$file) return false;
}
if ($path==='/media.php') {
    // Never execute the native preview/download endpoint in this test router.
    if(getenv('CMS_CANONICAL_PICTURE_TEST')!=='1'||getenv('CMS_CANONICAL_REAL_RENDER_TEST')!=='1'){
        http_response_code(404);exit;
    }
    $_SERVER['SCRIPT_NAME']='/media.php';
    require_once dirname(__DIR__).'/app/starter.php';
    require_once dirname(__DIR__).'/app/canonical-picture-http.php';
    starterHeaders();
    canonicalPictureHttp(starterStorage());
}
if ($public===false||!in_array($path,['/admin.php','/index.php','/structured.php','/topics.php'],true)) {
    http_response_code(404);exit('Dieser Aufruf ist in der isolierten Prüfinstallation gesperrt.');
}
$file=$public.$path;
if (!is_file($file)||is_link($file)||realpath($file)!==$file) {http_response_code(503);exit;}
$_SERVER['SCRIPT_NAME']=$path;
$_SERVER['PHP_SELF']=$path;
$_SERVER['SCRIPT_FILENAME']=$file;
require $file;
return true;
