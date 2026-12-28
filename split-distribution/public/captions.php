<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-media-captions.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Resource-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
try {
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','HEAD'],true)){http_response_code(405);header('Allow: GET, HEAD');exit;}
    $slug=$_GET['seite']??null;$id=$_GET['track']??null;$format=$_GET['format']??'vtt';
    if(array_diff(array_keys($_GET),['seite','track','format'])!==[]||!is_string($slug)||strlen($slug)>200||preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug)!==1||!is_string($id)||preg_match('/\A[a-f0-9]{64}\z/D',$id)!==1||!in_array($format,['vtt','text'],true)){http_response_code(404);exit;}
    $site=splitSiteInstance();$page=splitPublishedPages($slug)[0]??null;
    if(!is_array($page)){http_response_code(404);exit;}
    $track=splitCaptionPublicTracks(splitContentDatabase(),$site['site_id'],$page)[$id]??null;
    if(!is_array($track)){http_response_code(404);exit;}
    if($format==='vtt'){header('Content-Type: text/vtt; charset=UTF-8');if($method==='GET')echo $track['vtt'];exit;}
    header('Content-Type: text/html; charset=UTF-8');
    if($method==='HEAD')exit;
    echo '<!doctype html><html lang="'.h($track['language']).'"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.h('Textalternative: '.$track['label']).'</title><body><main><h1>'.h($track['label']).'</h1><p>'.h($track['kind']==='descriptions'?'Zeitlich zugeordnete visuelle Beschreibung':'Zeitlich zugeordnete Textalternative').'</p><p><a href="index.php?seite='.rawurlencode($slug).'">'.h('Zurück zum Beitrag: '.$page['title']).'</a></p><p>'.h('Quelle und Rechte: '.$track['source']).'</p><ol>';
    foreach(splitParseVtt($track['vtt'])['cues'] as $cue)echo '<li><p><strong>'.h(splitVttTime($cue['start'])).'</strong> – '.h(splitVttTime($cue['end'])).'<br>'.nl2br(h($cue['text']),false).'</p></li>';
    echo '</ol></main></body></html>';
} catch(Throwable $error){error_log('Caption endpoint blocked: '.get_class($error));http_response_code(503);}
