<?php
declare(strict_types=1);
require_once __DIR__.'/split-research.php';
require_once __DIR__.'/split-admin-layout.php';
try {
    splitSecurityHeaders(true);header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
    $site=splitSiteInstance();$user=splitCurrentUser();
    if($user===null)redirect('login.php');
    if(!in_array($user['role_key'],['admin','editor'],true)){http_response_code(403);exit('Nur Redaktion.');}
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');http_response_code(405);exit;}
    $id=$_GET['bearbeiten']??null;
    $content=is_string($id)?splitResearchContent($user,$id):null;
    if($content===null){http_response_code(404);exit('Inhalt nicht gefunden.');}
    $url='admin.php?bearbeiten='.rawurlencode($id).'&tab=recherche';
    $error='';
    if($method==='POST'){
        checkCsrf();
        $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if($revision===false)throw new InvalidArgumentException('Ungültige Recherchefassung.');
        try{splitResearchSave($user,$id,(int)$revision,$_POST);redirect($url.'&saved=1');}
        catch(InvalidArgumentException $e){http_response_code(409);$error=$e->getMessage();}
    }
    $db=splitResearchDatabase(false);$note=splitResearchRead($db,$site['site_id'],$id);
    splitAdminHtmlStart($site,'Private Recherche',$user);
    echo '<header class="cms-content-header"><div><h1>'.h($content['title']).'</h1><p>Private Recherche</p></div></header>'
        .'<nav class="cms-tabs cms-page-tabs" aria-label="Inhaltseditor"><a href="admin-content.php">Inhalte</a><a href="admin.php?bearbeiten='.rawurlencode($id).'#editor">Fassung</a><a href="'.h($url).'" aria-current="page">Recherche</a></nav>'
        .'<p>Nur Redaktion. Diese Inhalte werden getrennt von Veröffentlichungen, Suche und öffentlicher API gespeichert. Änderungen erzeugen eine neue private Fassung. Links werden nicht automatisch abgerufen.</p>';
    if($error!=='')echo '<p role="alert">'.h($error).' Deine Eingaben stehen unten als Kopie zum Sichern; die aktuelle Fassung wurde nicht überschrieben.</p>';
    elseif(($_GET['saved']??null)==='1')echo '<p role="status">Recherche gespeichert.</p>';
    echo '<section><form method="post" action="'.h($url).'"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="revision" value="'.(int)$note['revision'].'">';
    foreach(['notes'=>'Notizen und Materialhinweise','links'=>'Quellenlinks, eine Adresse pro Zeile','questions'=>'Offene Fragen / nächste Schritte'] as $key=>$label){
        echo '<label>'.h($label).'<textarea name="'.$key.'" rows="'.($key==='notes'?12:6).'" maxlength="100000">'.h((string)$note[$key]).'</textarea></label>';
    }
    echo '<button>Recherche speichern</button></form></section>';
    if($error!==''){
        echo '<section><h2>Deine nicht gespeicherten Eingaben</h2>';
        foreach(['notes','links','questions'] as $key){if(is_string($_POST[$key]??null))echo '<textarea readonly rows="5">'.h(substr($_POST[$key],0,100000)).'</textarea>';}
        echo '</section>';
    }
    $links=[];
    foreach(preg_split('/\R/u',$note['links'])?:[] as $line){
        $line=trim($line);$parts=parse_url($line);
        if(strlen($line)<=4096 && filter_var($line,FILTER_VALIDATE_URL)!==false && is_array($parts) && in_array(strtolower($parts['scheme']??''),['http','https'],true) && !isset($parts['user']) && !isset($parts['pass']))$links[]=$line;
    }
    if($links!==[]){echo '<section><h2>Quellen öffnen</h2><ul>';foreach($links as $link)echo '<li><a href="'.h($link).'" target="_blank" rel="noopener noreferrer">'.h($link).'</a></li>';echo '</ul></section>';}
    if($db!==null && (int)$note['revision']>0){
        $q=$db->prepare('SELECT revision,notes,links,questions,updated_at FROM research_versions WHERE site_id=? AND content_id=? ORDER BY revision DESC LIMIT 50');
        $q->execute([$site['site_id'],$id]);echo '<section><h2>Privater Verlauf (zuletzt 50 Fassungen)</h2>';
        foreach($q as $row){echo '<details><summary>Fassung '.(int)$row['revision'].' · '.h($row['updated_at']).'</summary>';foreach(['notes'=>'Notizen','links'=>'Links','questions'=>'Fragen'] as $key=>$label){echo '<h3>'.h($label).'</h3><pre>'.h($row[$key]).'</pre>';}echo '</details>';}
        echo '</section>';
    }
    splitHtmlEnd('',true);
}catch(InvalidArgumentException $e){http_response_code(400);exit('Ungültige Rechercheanfrage.');}
catch(Throwable $e){error_log('Private research: '.get_class($e));http_response_code(503);exit('Privater Recherchespeicher nicht verfügbar.');}
