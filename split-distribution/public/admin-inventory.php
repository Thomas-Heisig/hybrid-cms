<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/core/app/split-sync-inventory.php';
require_once dirname(__DIR__).'/core/app/split-admin-layout.php';

function inventoryDownload(array $data,string $filename): never
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    echo splitSyncJson($data)."\n";exit;
}
function inventoryReadUpload():string
{
    $file=$_FILES['inventory']??null;
    if(!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_int($file['size']??null)
      ||$file['size']<1||$file['size']>SPLIT_INVENTORY_MAX_BYTES||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])){
        throw new InvalidArgumentException('Inventar fehlt, Upload fehlgeschlagen oder größer als 8 MiB.');
    }
    $bytes=file_get_contents($file['tmp_name'],false,null,0,SPLIT_INVENTORY_MAX_BYTES+1);
    if(!is_string($bytes)||strlen($bytes)!==$file['size'])throw new InvalidArgumentException('Inventar konnte nicht vollständig gelesen werden.');
    return $bytes;
}
function inventoryCoreText(array $core):string
{
    return $core['commit']===null?'Keine bestätigbare lokale Manifestangabe':$core['commit'].' · Manifest '.$core['manifest_sha256'];
}
function inventoryPartLabel(string $key):string
{
    return match($key){'text'=>'Öffentlicher Text/Adresse','structure'=>'Felder, Chronik und Layout','links'=>'Themen, Quellen und Beziehungen',
        'media'=>'Medienzuordnungen','version'=>'Fassung/Zeitstempel','route_state'=>'Adressstatus','catalog'=>'Mediendaten/Rechteangaben',
        'identity_sha256'=>'Importidentität','assignment_sha256'=>'Zielzuordnung','state'=>'Weiterleitungsstatus',default=>$key};
}
function inventoryFileStateLabel(string $state):string
{
    return match($state){'verified'=>'Dateihash geprüft','catalog_only'=>'Katalog und Dateigröße geprüft','unchecked_budget'=>'Dateihash wegen Prüfbudget offen',
        'missing'=>'Datei fehlt','size_mismatch'=>'Dateigröße weicht ab','hash_mismatch'=>'Dateihash weicht ab','invalid_catalog'=>'Katalog ungültig',
        'changed_during_check'=>'Datei während Prüfung geändert','resolved'=>'Aktiv','unresolved'=>'Unzugeordnet','ambiguous'=>'Mehrdeutig',
        'target_unlisted_or_missing'=>'Ziel nicht öffentlich gelistet','invalid'=>'Ungültig',default=>$state};
}

try{
    splitSecurityHeaders(true);header('Referrer-Policy: no-referrer');$site=splitSiteInstance();$user=splitCurrentUser();
    if($user===null)redirect('login.php');if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Admins dürfen Bestandsinventare prüfen.');}
    $method=$_SERVER['REQUEST_METHOD']??'';if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $error='';$result=null;
    if($method==='POST'){
        checkCsrf();
        try{
            $action=$_POST['action']??null;$mode=$_POST['mode']??null;
            if(!in_array($mode,['catalog','deep'],true))throw new InvalidArgumentException('Unbekannter Prüfmodus.');
            if(!in_array($action,['export','compare','compare-download'],true))throw new InvalidArgumentException('Unbekannte Aktion.');
            if($action==='export')inventoryDownload(splitInventoryBuild($mode==='deep'),'hybrid-public-inventory.json');
            $other=splitInventoryDecode(inventoryReadUpload());
            $local=splitInventoryBuild($mode==='deep');
            $result=splitInventoryCompare($local,$other);
            if($action==='compare-download')inventoryDownload($result,'hybrid-public-inventory-comparison.json');
        }catch(InvalidArgumentException $exception){http_response_code(400);$error=$exception->getMessage();}
    }
    splitAdminHtmlStart($site,'Website-Diagnose',$user);splitWebsiteDiagnosisTabs('inventory');
    echo '<h1>Bestandsvergleich</h1><p>Vergleicht öffentlich gelistete Beiträge, tatsächliche Fassungen, öffentlich sichtbare Felder/Quellen/Beziehungen, zugeordnete freigegebene Medien und alte Adressen anhand von SHA-256-Fingerabdrücken. '
        .'Inhaltsdaten, private Fassungen, Mail, Zugangsdaten, Rechtekorrespondenz und Mediendateien werden nicht übertragen. Keine Änderungen oder automatische Synchronisation.</p>'
        .'<p>Vergleichen Sie nur dieselbe Website auf zwei Installationen. Der Programmpin wird separat als Manifestangabe ausgewiesen; für tatsächliche Programmdateien <a href="admin-performance.php">Release prüfen</a>. Für gezielte Änderungen <a href="admin-content-sync.php">Inhaltsabgleich</a>.</p>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    $modes='<label>Prüftiefe <select name="mode"><option value="catalog">Schnell: Katalog, Rechteprojektion und vorhandene Dateigröße</option>'
        .'<option value="deep">Zusätzlich tatsächliche Dateihashes (max. 256 MiB / 20 s Prüfbudget)</option></select></label>';
    echo '<section><h2>1 · Inventar einer Installation exportieren</h2><p>Es werden nur IDs, öffentliche Bezeichnungen und Fingerabdrücke gespeichert. '
        .'Ein Katalogvergleich beweist keine identischen Dateibytes.</p><form method="post"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="export">'.$modes.'<button>Prüfinventar herunterladen</button></form></section>';
    echo '<section><h2>2 · Auf der anderen Installation vergleichen</h2><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="'.h(csrfToken()).'">'
        .'<label>Inventar-JSON (bis 8 MiB) <input name="inventory" type="file" accept=".json,application/json" required></label>'.$modes
        .'<button name="action" value="compare">Bestände vergleichen</button> <button name="action" value="compare-download">Vollständigen Vergleich herunterladen</button></form></section>';
    if(is_array($result)){
        $labels=['equal'=>'Gleich','version_only'=>'Nur Fassung abweichend','different'=>'Inhaltlich unterschiedlich','only_local'=>'Nur hier','only_other'=>'Nur andere Instanz','unverified'=>'Dateibytes nicht beidseitig geprüft','needs_check'=>'Prüfung nötig'];
        echo '<section><h2>Vergleichsergebnis</h2><p>Hier: '.h($result['local']).' UTC · Andere Instanz: '.h($result['other']).' UTC</p>'
            .'<dl><dt>Core hier (Manifestangabe)</dt><dd><code>'.h(inventoryCoreText($result['core_local'])).'</code></dd>'
            .'<dt>Core andere Instanz (Manifestangabe)</dt><dd><code>'.h(inventoryCoreText($result['core_other'])).'</code></dd></dl>'
            .'<p>'.($result['core_local']['commit']!==null&&$result['core_local']===$result['core_other']?'Gleiche deklarierte Programmpins. Keine Aussage über die tatsächliche Programmintegrität.':'Unterschiedliche oder fehlende Programmpins: gesondert prüfen.').'</p>';
        foreach(['content'=>'Veröffentlichte Inhalte','media'=>'Verwendete freigegebene Mediendateien','redirects'=>'Weiterleitungen'] as $group=>$title){
            $values=$result['groups'][$group];echo '<article><h3>'.h($title).'</h3><dl>';
            foreach($values['counts'] as $key=>$count)echo '<dt>'.h($labels[$key]).'</dt><dd>'.h((string)$count).'</dd>';
            echo '</dl>';
            if($values['details']!==[]){
                echo '<details'.($group==='content'?' open':'').'><summary>'.count($values['details']).' Befunde · die ersten 100 hier, alle im Download</summary><ul data-cms-paginate data-cms-page-size="20">';
                foreach(array_slice($values['details'],0,100) as $row){
                    $item=$row['local']??$row['other'];$name=$item['title']??$row['key'];
                    echo '<li><strong>'.h($name).'</strong> · '.h($labels[$row['status']]);
                    if($row['local']!==null&&$group==='content')echo ' · <a href="admin.php?bearbeiten='.rawurlencode($item['id']).'">Im Editor öffnen</a>';
                    if($row['local']!==null&&$group==='redirects')echo ' · <a href="admin-content-sync.php?redirect='.rawurlencode($item['id']).'">Zuordnung prüfen</a>';
                    if($row['differences']!==[])echo ' · '.h(implode(', ',array_map('inventoryPartLabel',$row['differences'])));
                    if($group==='media'||$group==='redirects'){
                        $field=$group==='media'?'file_state':'state';
                        echo '<br>Hier: '.h($row['local']===null?'Nicht vorhanden':inventoryFileStateLabel($row['local'][$field]))
                          .' · Andere: '.h($row['other']===null?'Nicht vorhanden':inventoryFileStateLabel($row['other'][$field]));
                    }
                    echo '</li>';
                }
                echo '</ul></details>';
            }
            echo '</article>';
        }
        echo '<p>Die Gleichheit der öffentlichen Projektion bedeutet nicht vollständige Gleichheit privater Daten, ungebrauchter Medien oder aller Programmdateien. Ein abweichender Bestand wird nicht automatisch geändert.</p></section>';
    }
    splitHtmlEnd('',true);
}catch(Throwable $error){splitHttpError($error);}
