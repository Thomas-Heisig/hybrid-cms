<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-project-catalog.php';
require_once dirname(__DIR__) . '/core/app/split-admin-layout.php';
try {
    splitSecurityHeaders(true); header('Referrer-Policy: no-referrer');
    $site=splitSiteInstance();$user=splitCurrentUser();
    if ($user===null) redirect('login.php');
    if ($user['role_key']!=='admin') {http_response_code(403);exit('Nur Admins dürfen Projekte verwalten.');}
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','POST'],true)) {http_response_code(405);header('Allow: GET, POST');exit;}
    $registry=splitProjectRegistry(); $state=splitProjectRegistryPresent()?splitProjectCatalogState():['entries'=>[]];
    if ($method==='POST') {
        checkCsrf();
        if (($_POST['action']??null)!=='save'||!is_string($_POST['id']??null)||!is_string($_POST['revision']??null)) throw new InvalidArgumentException('Ungültige Projektanfrage.');
        $listed=$_POST['listed']??'0';
        if (!in_array($listed,['0','1'],true)) throw new InvalidArgumentException('Ungültige Sichtbarkeit.');
        splitProjectSaveMetadata($_POST['id'],['title'=>$_POST['title']??null,'summary'=>$_POST['summary']??null,'category'=>$_POST['category']??null,'listed'=>$listed==='1'],$_POST['revision'],$user);
        redirect('admin-projects.php?saved=1');
    }
    splitAdminHtmlStart($site,'Projektkatalog',$user);
    echo '<h1>Projektkatalog</h1><p>Unabhängige Anwendungen aus ausgewählten Main-Repositories, lokalen Paketen oder bestätigten externen Links. Redaktionelle Angaben und Sichtbarkeit ändern; keine Git-Zugänge oder Programminstallation im Browser.</p>';
    if (($_GET['saved']??null)==='1') echo '<p role="status">Projektbeschreibung gespeichert.</p>';
    if ($registry===[]) echo '<p>Kein Projekt freigegeben. Der Katalog ist im Backend erreichbar; die öffentliche Projektliste bleibt deaktiviert. Für Git, eigene Ordner/ZIP-Pakete und externe Links hinterlegt der Betreiber eine private Projekt-Freigabedatei gemäß Betriebsdokumentation.</p>';
    $revision=splitProjectCatalogRevision($registry,$state);
    foreach ($registry as $id=>$item) {
        $meta=$state['entries'][$id]??['title'=>$id,'summary'=>'','category'=>'','listed'=>false];
        $public=$item['access']==='public' && $item['status']==='verified';
        $listed=$public && $meta['listed'];
        echo '<article class="portfolio-card"><h2>'.h($meta['title']).'</h2><dl class="portfolio-meta">';
        if ($item['source_type']==='git') echo '<dt>Repository (Betreiber)</dt><dd>'.h($item['repository']).'</dd><dt>Branch</dt><dd>main</dd>'
            .'<dt>Freigegebener Commit</dt><dd><code>'.h($item['approved_commit']).'</code></dd>'
            .'<dt>Zuletzt bereitgestellter Commit</dt><dd><code>'.h($item['deployed_commit']??'Nicht bereitgestellt').'</code></dd>';
        elseif ($item['source_type']==='local-package') echo '<dt>Eigenes Paket</dt><dd>'.h($item['package_id']).' ('.h($item['package_kind']).')</dd>'
            .'<dt>Freigegebene SHA-256</dt><dd><code>'.h($item['approved_sha256']).'</code></dd>'
            .'<dt>Bereitgestellte SHA-256</dt><dd><code>'.h($item['deployed_sha256']??'Nicht bereitgestellt').'</code></dd>';
        else echo '<dt>Externer Link (keine Installation)</dt><dd>'.h($item['approved_host']).'</dd>';
        echo '<dt>Betreiber-Nachweis (kein Live-Abruf)</dt><dd>'.h($item['status']).' · '.h($item['verified_at']??'Unbekannt').'</dd>'
            .'<dt>App-Zugang</dt><dd>'.($item['access']==='public'?'Öffentlich':'Getrennte Anmeldung; nicht öffentlich gelistet').'</dd></dl>';
        if ($item['status']==='verified') echo '<p><a rel="noopener noreferrer" target="_blank" href="'.h($item['launch_url']).'">Anwendung öffnen (eigene Sitzung)</a></p>';
        echo '<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="save">'
            .'<input type="hidden" name="revision" value="'.h($revision).'"><input type="hidden" name="id" value="'.h($id).'">'
            .'<label>Titel <input name="title" required maxlength="120" value="'.h($meta['title']).'"></label>'
            .'<label>Beschreibung <textarea name="summary" maxlength="1000">'.h($meta['summary']).'</textarea></label>'
            .'<label>Kategorie <input name="category" maxlength="80" value="'.h($meta['category']).'"></label>';
        if ($public) echo '<label><input type="checkbox" name="listed" value="1"'.($listed?' checked':'').'> Öffentlich im Projektkatalog anzeigen</label>';
        else echo '<p>Eine öffentliche Listung ist nicht verfügbar.</p>';
        echo '<button>Beschreibung speichern</button></form></article>';
    }
    if (splitProjectPublicCatalogAvailable()) echo '<p><a href="projects.php">Öffentlichen Projektkatalog öffnen</a></p>';
    splitHtmlEnd('',true);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);exit('Projektanfrage ungültig oder veraltet. Bitte Projektkatalog neu öffnen.');
} catch(Throwable $error) {error_log('Project catalog admin: '.get_class($error));http_response_code(503);exit('Projektkatalog nicht verfügbar. Private Konfiguration prüfen.');}
