<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/app/split-runtime.php';
require_once dirname(__DIR__) . '/core/app/split-content-templates.php';

function splitTemplateFormFields(array $state,string $action): string {
    return '<input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
        .'<input type="hidden" name="expected" value="'.h(splitTemplateRevisionToken($state)).'">'
        .'<input type="hidden" name="action" value="'.h($action).'">';
}

try {
    splitSecurityHeaders(true);
    $site=splitSiteInstance();
    $user=splitCurrentUser();
    if ($user===null) redirect('login.php');
    if ($user['role_key']!=='admin') { http_response_code(403); exit('Nur Admins dürfen Vorlagen verwalten.'); }
    $method=$_SERVER['REQUEST_METHOD']??'';
    if (!in_array($method,['GET','POST'],true)) { http_response_code(405); header('Allow: GET, POST'); exit; }
    $error='';
    if ($method==='POST') {
        checkCsrf();
        try {
            $action=$_POST['action']??null;
            $expected=$_POST['expected']??null;
            if (!is_string($action)||!is_string($expected)) throw new InvalidArgumentException('Ungültige Anfrage.');
            $input=null;
            if ($action==='save') {
                $input=$_POST['layouts']??null;
                if (!is_array($input) || array_diff_key(splitContentTypeLabels(),$input)!==[]) throw new InvalidArgumentException('Unvollständige Vorlagenauswahl.');
            } elseif ($action==='restore') {
                $revision=$_POST['revision']??null;
                if (!is_string($revision)||preg_match('/\A(?:0|[1-9][0-9]{0,2})\z/D',$revision)!==1) throw new InvalidArgumentException('Ungültige Fassung.');
                $input=(int)$revision;
            }
            splitSaveTemplateState($action,$input,$expected,$user['user_id']);
            header('Location: admin-templates.php?gespeichert=1',true,303); exit;
        } catch (InvalidArgumentException $exception) { $error=$exception->getMessage(); http_response_code(400); }
    }
    $state=splitTemplateReadState();
    $active=$state['revisions'][$state['active']]['layouts'];
    $working=$state['draft']??$active;
    $available=array_fill_keys(splitContentRoles(splitContentDatabase(),$site['site_id']),true);
    $preview=$_GET['vorschau']??'standard';
    if (!is_string($preview)||!isset(SPLIT_CONTENT_LAYOUT_TYPES[$preview])) { http_response_code(400); $preview='standard'; }
    splitHtmlStart($site,'Seitenvorlagen',true);
    echo '<h1>Seitenvorlagen</h1><p>Weisen Sie neuen Inhalten eine Standarddarstellung zu. Bestehende Seiten, Beiträge und Fassungen bleiben unverändert. Im Editor kann jede neue Fassung weiterhin individuell gestaltet werden.</p>';
    if ($error!=='') echo '<p role="alert">'.h($error).'</p>';
    elseif (($_GET['gespeichert']??null)==='1') echo '<p role="status">Vorlagenstand gespeichert.</p>';
    echo '<section><h2>Standarddarstellung nach Inhaltstyp</h2><p>Aktive Fassung '.(int)$state['active'].'. '.($state['draft']===null?'Kein offener Entwurf.':'Ein Entwurf ist gespeichert und noch nicht wirksam.').'</p><form method="post" action="admin-templates.php">'.splitTemplateFormFields($state,'save')
        .'<table><thead><tr><th>Inhaltstyp</th><th>Aktiv</th><th>Entwurf</th></tr></thead><tbody>';
    foreach (splitContentTypeLabels() as $role=>$label) {
        echo '<tr><th scope="row">'.h($label).(!isset($available[$role])?' <small>(in dieser Website nicht eingerichtet)</small>':'').'</th><td>'.h(SPLIT_CONTENT_LAYOUT_TYPES[$active[$role]??'']??'Theme-Standard').'</td><td><label class="cms-visually-hidden" for="template-'.h($role).'">Vorlage für '.h($label).'</label><select id="template-'.h($role).'" name="layouts['.h($role).']"><option value="">Theme-Standard</option>';
        foreach (SPLIT_CONTENT_LAYOUT_TYPES as $key=>$name) echo '<option value="'.h($key).'"'.(($working[$role]??'')===$key?' selected':'').'>'.h($name).'</option>';
        echo '</select></td></tr>';
    }
    echo '</tbody></table><button type="submit">Als Entwurf speichern</button></form></section>';
    if ($state['draft']!==null) {
        echo '<section><h2>Vorlagenentwurf freigeben</h2><p>Erst danach gelten die neuen Standarddarstellungen für künftig angelegte Inhalte. Vorhandene Inhalte bleiben unverändert.</p><form method="post" action="admin-templates.php">'.splitTemplateFormFields($state,'publish').'<button type="submit">Vorlagen veröffentlichen</button></form><form method="post" action="admin-templates.php">'.splitTemplateFormFields($state,'discard').'<button type="submit">Entwurf verwerfen</button></form></section>';
    }
    echo '<section><h2>Muster-Vorschau</h2><p>Verwendet den tatsächlichen Inhaltsrenderer mit neutralem Beispieltext, nicht die komplette öffentliche Theme-Seite. Standard und Leseseite verwenden denselben Textfluss; Übersicht erzeugt ein Inhaltsverzeichnis aus Überschriften, Bibliografie gliedert nummerierte Literaturblöcke.</p><nav aria-label="Muster-Vorlagen">';
    foreach (SPLIT_CONTENT_LAYOUT_TYPES as $key=>$name) echo '<a href="admin-templates.php?vorschau='.h($key).'#template-preview"'.($preview===$key?' aria-current="page"':'').'>'.h($name).'</a> ';
    echo '</nav><article id="template-preview" data-content-layout="'.h($preview).'"><h3>'.h(SPLIT_CONTENT_LAYOUT_TYPES[$preview]).'</h3>';
    $sample=$preview==='bibliografie'?"Literatur zum Thema\n\n[1]\nBeispiel, Anna: Eine Ortsgeschichte. 1900.\n\n[2]\nMuster, Paul: Geschichte des Dorfes. 1950."
        :"## Einleitung\nEin Beispieltext für die öffentliche Inhaltsdarstellung.\n\n## Zweiter Abschnitt\nWeitere Informationen und ein Zitat.\n\n> Musterzitat";
    $layout=['type'=>$preview,'intro'=>'','search'=>$preview==='bibliografie','letters'=>$preview==='bibliografie','abbreviations'=>$preview==='bibliografie'];
    echo splitRenderContentLayoutBody(json_encode($sample,JSON_THROW_ON_ERROR),'structured',$layout).'</article></section>';
    echo '<section><h2>Systemansichten</h2><p>Startseite, Themenübersicht, Suche und Fehlerseite 404 sind feste Theme-/Systemansichten. Sie werden noch nicht als frei zusammensetzbare Vorlagen verwaltet. Die Themen-Inhaltsseite oben ist davon zu unterscheiden.</p><ul><li><a href="admin-website.php">Startseite, Navigation und Sammlungen bearbeiten</a></li><li><a href="admin-theme.php">Theme und echte Website-Vorschau öffnen</a></li><li><a href="suche.php">Suche ansehen</a></li></ul></section>';
    echo '<section><h2>Vorlagenfassungen</h2><p>Wiederherstellen lädt eine ältere Fassung als neuen Entwurf. Erst die Freigabe aktiviert sie.</p><ul>';
    foreach(array_reverse($state['revisions']) as $row) {
        echo '<li>Fassung '.(int)$row['revision'].' '.h($row['at']!==''?$row['at']:'Ursprünglicher Theme-Standard').($row['revision']===$state['active']?' (aktiv)':'').'<form method="post" action="admin-templates.php">'.splitTemplateFormFields($state,'restore').'<input type="hidden" name="revision" value="'.(int)$row['revision'].'"><button type="submit">Als Entwurf wiederherstellen</button></form></li>';
    }
    echo '</ul></section>';
    splitHtmlEnd('',true);
} catch(Throwable $error) { splitHttpError($error); }
