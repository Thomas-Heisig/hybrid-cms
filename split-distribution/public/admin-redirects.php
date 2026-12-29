<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-runtime.php';
require_once dirname(__DIR__).'/core/app/split-redirects.php';
require_once dirname(__DIR__).'/core/app/split-redirect-admin.php';

try {
    $site=splitSiteInstance();$user=splitCurrentUser();
    if($user===null){redirect('login.php');}
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Admins dürfen Weiterleitungen verwalten.');}
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $input=$method==='POST'?$_POST:$_GET;
    $text=static function(string $key,string $default='') use($input):string {
        $value=$input[$key]??$default;
        return is_string($value)&&mb_check_encoding($value,'UTF-8')?mb_strcut(trim($value),0,128,'UTF-8'):$default;
    };
    $rawPage=$text('seite','1');
    if(preg_match('/\A[1-9][0-9]{0,5}\z/D',$rawPage)!==1){http_response_code(400);exit('Ungültige Seitennummer.');}
    $kind=$text('art','all');$status=$text('status','all');$search=$text('suche');$targetSearch=$text('zielsuche');$size=(int)$text('anzahl','25');$page=(int)$rawPage;
    $state=['art'=>$kind,'status'=>$status,'suche'=>$search,'zielsuche'=>$targetSearch,'anzahl'=>$size,'seite'=>$page];
    $url=static fn(array $changes=[]):string=>'admin-redirects.php?'.http_build_query(array_replace($state,$changes),'','&',PHP_QUERY_RFC3986);
    $error='';$failedId=null;$failedTarget=null;
    if($method==='POST'){
        checkCsrf();$id=$_POST['redirect_id']??null;$target=$_POST['target_id']??null;$expectedStatus=$_POST['expected_status']??null;$expectedTarget=$_POST['expected_target']??null;
        if(!is_string($id)||!is_string($target)||!is_string($expectedStatus)||!is_string($expectedTarget)){http_response_code(400);exit('Ungültige Weiterleitungsangaben.');}
        try{splitSetRedirectTarget($id,$target===''?null:$target,$expectedStatus,$expectedTarget===''?null:$expectedTarget,$user['user_id']);redirect($url(['saved'=>1]));}
        catch(InvalidArgumentException $exception){http_response_code(400);$error=$exception->getMessage();$failedId=$id;$failedTarget=$target;}
    }
    $data=splitRedirectAdminRows(splitContentDatabase(),$site['site_id'],$kind,$status,$search,$page,$size,$targetSearch);
    ['kind'=>$kind,'status'=>$status,'kinds'=>$kinds,'counts'=>$counts,'total'=>$total,'pages'=>$pages,'page'=>$page,'size'=>$size,'rows'=>$rows,'targets'=>$targets]=$data;
    $state=['art'=>$kind,'status'=>$status,'suche'=>$search,'zielsuche'=>$targetSearch,'anzahl'=>$size,'seite'=>$page];
    $url=static fn(array $changes=[]):string=>'admin-redirects.php?'.http_build_query(array_replace($state,$changes),'','&',PHP_QUERY_RFC3986);
    $statusLabels=['all'=>'Alle Status','public'=>'Zugeordnet · Ziel veröffentlicht','inactive'=>'Zugeordnet · Ziel nicht veröffentlicht','unresolved'=>'Offen','other'=>'Sonstiger Status','resolved'=>'Alle zugeordneten'];
    splitSecurityHeaders(true);splitHtmlStart($site,'Weiterleitungen',true);
    echo '<link rel="stylesheet" href="'.h(splitPublicAssetHref('admin-redirects.css')).'"><div class="redirect-admin">';
    echo '<header class="cms-page-header"><div><h1>Weiterleitungen</h1><p>Alte Webadressen geordnet verwalten, ihre tatsächlichen Zielinhalte prüfen und Zuordnungen korrigieren.</p></div><div class="cms-page-actions"><a class="cms-secondary-action" href="admin-link-audit.php">Linkprüfung öffnen</a> · <a class="cms-secondary-action" href="admin-content-sync.php">Zuordnungen abgleichen</a><a class="cms-primary-action" href="admin.php">Zur Redaktion</a></div></header>';
    echo '<section class="redirect-stats" aria-label="Weiterleitungsübersicht">';
    foreach(['all'=>array_sum($counts),'public'=>$counts['public'],'inactive'=>$counts['inactive'],'unresolved'=>$counts['unresolved']] as $key=>$count){
        echo '<article><a href="'.h($url(['status'=>$key,'art'=>'all','suche'=>'','seite'=>1])).'"><span>'.h($key==='all'?'Alle Adressen':$statusLabels[$key]).'</span><strong>'.$count.'</strong></a></article>';
    }
    echo '</section><nav class="redirect-kinds" aria-label="Kategorien"><a'.($kind==='all'?' aria-current="page"':'').' href="'.h($url(['art'=>'all','seite'=>1])).'">Alle Arten <strong>'.array_sum($kinds).'</strong></a>';
    foreach($kinds as $key=>$count){echo '<a'.($kind===$key?' aria-current="page"':'').' href="'.h($url(['art'=>$key,'seite'=>1])).'">'.h(splitRedirectKindLabel($key)).' <strong>'.$count.'</strong></a>';}
    echo '</nav>';
    if($error!==''){echo '<div class="redirect-alert redirect-alert--error" role="alert">'.h($error).'</div>';}
    elseif(($_GET['saved']??null)==='1'){echo '<div class="redirect-alert redirect-alert--success" role="status">Zuordnung gespeichert.</div>';}
    echo '<form method="get" class="redirect-filters" role="search"><div><label for="redirect-search">Adressen, Quellen oder Zieltitel</label><input id="redirect-search" type="search" name="suche" value="'.h($search).'" maxlength="128"></div><div><label for="redirect-kind">Art</label><select id="redirect-kind" name="art"><option value="all">Alle Arten</option>';
    foreach($kinds as $key=>$count){echo '<option value="'.h($key).'"'.($kind===$key?' selected':'').'>'.h(splitRedirectKindLabel($key)).' ('.$count.')</option>';}
    echo '</select></div><div><label for="redirect-status">Status</label><select id="redirect-status" name="status">';
    foreach($statusLabels as $key=>$label){echo '<option value="'.h($key).'"'.($status===$key?' selected':'').'>'.h($label).'</option>';}
    echo '</select></div><div><label for="redirect-size">Pro Seite</label><select id="redirect-size" name="anzahl">';
    foreach([25,50,100] as $n){echo '<option'.($size===$n?' selected':'').'>'.$n.'</option>';}
    echo '</select></div><div><label for="redirect-target-search">Zielvorschläge suchen</label><input id="redirect-target-search" name="zielsuche" type="search" maxlength="128" value="'.h($targetSearch).'" placeholder="Titel, Kurzname oder ID"></div><div class="redirect-filter-actions"><button type="submit">Filtern</button><a href="admin-redirects.php">Zurücksetzen</a></div></form>';
    $first=$total===0?0:($page-1)*$size+1;$last=min($total,$page*$size);
    echo '<p class="redirect-result-summary" role="status"><strong>'.$total.' Treffer</strong> · Einträge '.$first.'–'.$last.' · Seite '.$page.' von '.$pages.'</p>';
    $pagination=static function()use($page,$pages,$url):void{
      echo '<nav class="redirect-pagination" aria-label="Adressseiten">';
      if($page>1){echo '<a class="cms-secondary-action" href="'.h($url(['seite'=>1])).'">Erste</a><a class="cms-secondary-action" href="'.h($url(['seite'=>$page-1])).'">Zurück</a>';}
      echo '<span>Seite '.$page.' von '.$pages.'</span>';
      if($page<$pages){echo '<a class="cms-secondary-action" href="'.h($url(['seite'=>$page+1])).'">Weiter</a><a class="cms-secondary-action" href="'.h($url(['seite'=>$pages])).'">Letzte</a>';}
      echo '</nav>';
    };
    if($pages>1){$pagination();}
    echo '<datalist id="redirect-published-targets">';foreach($targets as $target){echo '<option value="'.h($target['content_id']).'" label="'.h($target['title'].' · '.$target['slug']).'"></option>';}
    echo '</datalist><p class="redirect-help">Zielvorschläge lassen sich über die Suche oberhalb auf alle veröffentlichten Inhalte eingrenzen (bis zu 60 Treffer plus bereits zugeordnete Ziele). Eine leere Ziel-ID entfernt nur die Zuordnung; die alte Adresse bleibt gespeichert.</p><section class="redirect-list" aria-label="Alte Adressen">';
    if($rows===[]){echo '<div class="redirect-empty"><strong>Keine Adressen gefunden</strong><p>Ändern Sie die Suche oder setzen Sie die Filter zurück.</p></div>';}
    $previousKind=null;
    foreach($rows as $entry){
      if($entry['legacy_namespace']!==$previousKind){$previousKind=$entry['legacy_namespace'];echo '<h2 class="redirect-group-title">'.h(splitRedirectKindLabel($previousKind)).'</h2>';}
      $inputId='target-'.$entry['redirect_id'];$display=$entry['display_status'];$label=$statusLabels[$display]??$display;
      echo '<article class="redirect-card" data-redirect-id="'.h($entry['redirect_id']).'"><header><div><span class="redirect-status redirect-status--'.h($display==='public'?'resolved':'open').'">'.h($label).'</span><h3>'.h($entry['old_path']).'</h3></div>';
      if(is_string($entry['target_content_id']) && $entry['target_content_id']!==''){echo '<a href="admin.php?bearbeiten='.rawurlencode($entry['target_content_id']).'">Ziel bearbeiten</a>';}
      echo '</header><div class="redirect-current"><span>→</span><div><strong>'.h($entry['target_title']??'Kein veröffentlichtes Ziel').'</strong>';
      if(is_string($entry['target_slug']) && splitRedirectPublishedSlugIsSafe($entry['target_slug'])){echo '<a href="index.php?seite='.rawurlencode($entry['target_slug']).'">'.h($entry['target_slug']).'</a>';}
      echo '</div></div><details class="redirect-details"'.($failedId===$entry['redirect_id']?' open':'').'><summary>Zuordnung und Herkunft bearbeiten</summary><dl class="redirect-meta"><div><dt>Importiertes Ziel</dt><dd>'.h($entry['new_path']).'</dd></div><div><dt>Herkunft</dt><dd>'.h($entry['legacy_namespace'].' / '.$entry['legacy_source_id']).' · '.h($entry['source']).'</dd></div><div><dt>Weiterleitungs-ID</dt><dd>'.h($entry['redirect_id']).'</dd></div></dl><form method="post" class="redirect-form"><input type="hidden" name="csrf" value="'.h(csrfToken()).'">';
      foreach($state as $key=>$value){echo '<input type="hidden" name="'.h($key).'" value="'.h((string)$value).'">';}
      echo '<input type="hidden" name="redirect_id" value="'.h($entry['redirect_id']).'"><input type="hidden" name="expected_status" value="'.h($entry['resolution_status']).'"><input type="hidden" name="expected_target" value="'.h($entry['target_content_id']??'').'"><div class="redirect-target-field"><label for="'.h($inputId).'">Ziel-Inhalts-ID</label><input id="'.h($inputId).'" name="target_id" maxlength="32" pattern="[a-f0-9]{32}" list="redirect-published-targets" value="'.h($failedId===$entry['redirect_id']?$failedTarget:($entry['target_content_id']??'')).'" placeholder="Ziel wählen oder ID eintragen"></div><div class="redirect-form-actions"><button type="submit">Zuordnung speichern</button></div></form></details></article>';
    }
    echo '</section>';if($pages>1){$pagination();}echo '</div>';splitHtmlEnd('',true);
}catch(Throwable $error){splitHttpError($error);}