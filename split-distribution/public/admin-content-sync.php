<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/core/app/split-targeted-sync.php';
require_once dirname(__DIR__).'/core/app/split-redirect-admin.php';
require_once dirname(__DIR__).'/core/app/split-admin-layout.php';

function syncUploadBytes(): string
{
    $bytes=$_POST['package_text']??'';
    $file=$_FILES['package']??null;
    if(is_array($file)&&($file['error']??null)!==UPLOAD_ERR_NO_FILE){
        if(($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)||$file['size']<1||$file['size']>SPLIT_SYNC_MAX_BYTES
            ||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])){
            throw new InvalidArgumentException('Nur vollständige JSON-Dateien bis 1 MiB verwenden.');
        }
        $bytes=file_get_contents($file['tmp_name'],false,null,0,SPLIT_SYNC_MAX_BYTES+1);
        if(!is_string($bytes)||strlen($bytes)!==$file['size'])throw new InvalidArgumentException('Datei konnte nicht vollständig gelesen werden.');
    }
    if(!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>SPLIT_SYNC_MAX_BYTES)throw new InvalidArgumentException('JSON-Paket fehlt oder ist größer als 1 MiB.');
    return $bytes;
}
function syncDownload(array $data,string $name): never
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.$name.'"');
    echo json_encode($data,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
    exit;
}
function syncUploadForm(string $action,string $label,string $button):void
{
    echo '<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="'.h($action).'">'
        .'<label>'.h($label).' <input type="file" name="package" accept="application/json,.json"></label>'
        .'<details data-cms-advanced><summary>JSON alternativ einfügen</summary><label>JSON <textarea name="package_text" rows="5"></textarea></label></details>'
        .'<button type="submit">'.h($button).'</button></form>';
}

try{
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');$site=splitSiteInstance();$user=splitCurrentUser();
    if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Admins dürfen einen Inhaltsabgleich prüfen oder übernehmen.');}
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $error='';$preview=null;$generation=null;$result=null;
    if($method==='POST'){
        checkCsrf();
        try{
            $action=$_POST['action']??null;
            if($action==='baseline'){
                if(($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Bitte den Export der Auswahl bestätigen.');
                $ids=$_POST['ids']??[];$manual=$_POST['manual_ids']??'';
                if(!is_array($ids)||!array_is_list($ids)||!is_string($manual)||strlen($manual)>4096){throw new InvalidArgumentException('Ungültige ID-Auswahl.');}
                $fromText=preg_split('/[\s,;]+/',trim($manual),-1,PREG_SPLIT_NO_EMPTY);
                if($fromText===false)throw new InvalidArgumentException('Ungültige ID-Liste.');
                $ids=array_values(array_unique(array_merge($ids,$fromText),SORT_REGULAR));
                syncDownload(splitSyncCaptureRedirects($ids),'hybrid-redirect-baseline.json');
            }elseif($action==='derive'){
                $bytes=syncUploadBytes();
                try{$type=json_decode($bytes,true,12,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('Ungültiges JSON-Paket.');}
                if(($type['format']??null)==='hybrid-git-editorial-text'){
                    syncDownload(splitSyncDeriveText($bytes),'hybrid-public-text-proposal.json');
                }
                syncDownload(splitSyncDeriveRedirects($bytes),'hybrid-redirect-delta.json');
            }elseif($action==='preview'){
                unset($_SESSION['split_targeted_sync']);$bytes=syncUploadBytes();
                $preview=splitSyncRedirectPlan($bytes,splitContentDatabase());$generation=bin2hex(random_bytes(16));
                // No unbounded payload placed in the session, preserve reviewed hash and actor.
                $_SESSION['split_targeted_sync']=['generation'=>$generation,'digest'=>$preview['digest'],
                    'fingerprint'=>$preview['fingerprint'],'actor'=>$user['user_id'],'expires'=>time()+900];
                $encoded=base64_encode($bytes);
            }elseif($action==='apply'){
                $stage=$_SESSION['split_targeted_sync']??null;$encoded=$_POST['package']??null;
                $generation=$_POST['generation']??null;$selected=$_POST['selected']??[];
                if(!is_array($stage)||!is_string($generation)||!hash_equals($stage['generation'],$generation)
                    ||$stage['expires']<time()||$stage['actor']!==$user['user_id']
                    ||!is_string($encoded)||strlen($encoded)>4*(int)ceil(SPLIT_SYNC_MAX_BYTES/3)
                    ||!is_array($selected)||($_POST['confirm']??null)!=='1')throw new InvalidArgumentException('Vergleich abgelaufen oder Bestätigung fehlt. Bitte erneut prüfen.');
                $bytes=base64_decode($encoded,true);
                if(!is_string($bytes)||!hash_equals($stage['digest'],hash('sha256',$bytes)))throw new InvalidArgumentException('Paket entspricht nicht der geprüften Version.');
                unset($_SESSION['split_targeted_sync']);
                $result=splitSyncApplyRedirects($bytes,$stage['fingerprint'],$selected,$user['user_id']);
            }else throw new InvalidArgumentException('Unbekannte Aktion.');
        }catch(InvalidArgumentException $exception){http_response_code(400);$error=$exception->getMessage();}
    }
    splitAdminHtmlStart($site,'Inhaltsabgleich',$user);
    echo '<h1>Gezielter Inhaltsabgleich</h1><p>Zwischen zwei Installationen derselben Website abgleichen, ohne Datenbanken zu kopieren. '
        .'Weder private Recherche, Mail, Konten, Zugangsdaten, Rechteinformationen, Medienbestände noch Programmdateien werden übertragen. '
        .'Jede Übernahme erfordert eine prüfbare Ausgangsfassung und eine ausdrückliche Bestätigung. <a href="admin-inventory.php">Zuerst Bestände vergleichen</a>.</p>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    if(is_array($result)){
        echo '<p role="status">'.h((string)$result['count']).' Weiterleitungszuordnungen übernommen. Importadressen blieben unverändert. '
            .'<a href="admin-link-audit.php">Jetzt Linkprüfung ausführen</a>.</p>';
        if(!$result['audit_complete'])echo '<p role="alert">Die Zuordnungen wurden gespeichert; das abschließende Audit-Ereignis konnte nicht geschrieben werden. Vorgang '.h($result['batch']).' prüfen, nicht erneut anwenden.</p>';
    }
    $search=$_GET['suche']??'';if(!is_string($search)||strlen($search)>128||!mb_check_encoding($search,'UTF-8'))$search='';
    $page=$_GET['seite']??'1';$page=is_string($page)&&preg_match('/\A[1-9][0-9]{0,5}\z/D',$page)?(int)$page:1;
    $given=$_GET['redirect']??'';if(!splitSyncId($given))$given='';
    $data=splitRedirectAdminRows(splitContentDatabase(),$site['site_id'],'all','all',$search,$page,50);
    echo '<section><h2>1 · Zielinstallation: Ausgangsstand exportieren</h2><p>Auf der Installation, die später die Änderung erhalten soll, bestehende Altadressen auswählen. '
        .'Nur Weiterleitungs-ID, Import-Fingerabdruck und bisherige Ziel-ID werden exportiert. Keine Adress- oder Quelldatenbank.</p>'
        .'<form method="get"><label>Alte Adresse oder Zieltitel <input name="suche" maxlength="128" value="'.h($search).'"></label><button>Suchen</button></form>'
        .'<p>'.h((string)$data['total']).' Treffer · Seite '.h((string)$data['page']).' von '.h((string)$data['pages']).'</p>'
        .'<form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="baseline">';
    foreach($data['rows'] as $row){
        echo '<label><input type="checkbox" name="ids[]" value="'.h($row['redirect_id']).'"'.($given===$row['redirect_id']?' checked':'').'> '
            .h($row['old_path']).' · '.h($row['target_title']??'Kein öffentlich gelistetes Ziel').'</label><br>';
    }
    echo '<details data-cms-advanced'.($given!==''?' open':'').'><summary>Genau bekannte Weiterleitungs-IDs einfügen</summary><label>IDs (eine je Zeile, maximal 100 insgesamt)<textarea name="manual_ids" rows="4" maxlength="4096">'.h($given).'</textarea></label></details>'
        .'<label><input type="checkbox" name="confirm" value="1" required> Auswahl als Ausgangsstand exportieren</label><button>Ausgangsstand herunterladen</button></form><nav aria-label="Adressseiten">';
    foreach(['Zurück'=>$data['page']-1,'Weiter'=>$data['page']+1] as $label=>$n)if($n>=1&&$n<=$data['pages'])echo '<a href="?suche='.rawurlencode($search).'&amp;seite='.$n.'">'.h($label).'</a> ';
    echo '</nav><p>Für bestehende öffentliche Beitragstexte exportieren Sie die Ausgangsfassung über <a href="admin-git-editorial.php">Git-Redaktion</a> (optionale Funktion).</p></section>';
    echo '<section><h2>2 · Quellinstallation: Änderungspaket ableiten</h2><p>Auf der Installation mit dem gewünschten aktuellen Stand die in Schritt 1 heruntergeladene Datei einlesen. Nur die genehmigten Ziele und öffentliche, portable Texte werden abgeleitet; kein Datensatz wird geschrieben. '
        .'Änderungen an unbekannten Importidentitäten, nicht gelisteten Zielen oder privaten Texten werden verweigert.</p>';
    syncUploadForm('derive','Ausgangsstand','Änderungspaket herunterladen');echo '</section>';
    echo '<section><h2>3 · Zielinstallation: Änderungen prüfen</h2><p>Weiterleitungen werden hier verglichen und ausgewählt. Textänderungspakete prüfen Sie in der <a href="admin-git-editorial.php">Git-Redaktion</a>; sie werden nur als neue Arbeitsfassung übernommen. Keine automatische Artikelveröffentlichung.</p>';
    syncUploadForm('preview','Weiterleitungs-Änderungspaket','Nur prüfen');echo '</section>';
    if(is_array($preview)){
        echo '<section><h2>4 · Geprüfte Zuordnungen</h2><p>SHA-256: <code>'.h($preview['digest']).'</code>. '
            .'Nur ausgewählte konfliktfreie Zeilen werden gemeinsam geschrieben. Die alte Adresse und Herkunft bleiben erhalten.</p><form method="post">'
            .'<input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="apply">'
            .'<input type="hidden" name="generation" value="'.h($generation).'"><input type="hidden" name="package" value="'.h($encoded).'">';
        $ready=0;
        foreach($preview['rows'] as $row){
            echo '<article><h3>'.h($row['old_path']??$row['id']).'</h3><p>'.h($row['reason']).'</p>';
            if($row['status']==='ready'){
                $ready++;echo '<label><input type="checkbox" name="selected[]" value="'.h($row['id']).'" checked> Diese Zuordnung übernehmen</label>';
            }
            if($row['target_slug']!==null)echo '<p>Ziel: <a href="index.php?seite='.rawurlencode($row['target_slug']).'">'.h($row['target_title']).'</a></p>';
            echo '</article>';
        }
        if($ready>0)echo '<label><input type="checkbox" name="confirm" value="1" required> Ich bestätige die ausgewählten öffentlichen Weiterleitungsänderungen.</label><button>Ausgewählte Zuordnungen übernehmen</button>';
        else echo '<p>Keine übernehmbaren Änderungen vorhanden.</p>';
        echo '</form></section>';
    }
    splitHtmlEnd('',true);
}catch(Throwable $error){splitHttpError($error);}
