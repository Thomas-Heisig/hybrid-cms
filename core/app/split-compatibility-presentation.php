<?php
declare(strict_types=1);

/** Operator-pinned compatibility templates for migrations retaining established public markup.
 *  No HTML authored in the CMS is executed; only escaped text and validated source URLs enter templates.
 *  Absent private manifest means no change to ordinary Split-CMS routing.
 */
function splitCompatibilityManifest(): ?array {
    static $loaded = false, $manifest = null;
    if ($loaded) return $manifest;
    $loaded = true;
    $root = splitRuntimeRoot();
    $path = $root . '/private/config/trusted-presentation.json';
    if (!file_exists($path)) return null;
    if (is_link($path) || !is_file($path) || filesize($path) > 262144) throw new SplitRuntimeException('Ungueltige Vorlagenkonfiguration.');
    $real = realpath($path); $private = realpath($root . '/private/config');
    if ($real === false || $private === false || dirname($real) !== $private || !str_starts_with($private, $root . DIRECTORY_SEPARATOR)) throw new SplitRuntimeException('Vorlagenkonfiguration ausserhalb der Installation.');
    $doc = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($doc) || ($doc['schema'] ?? null) !== 1 || ($doc['site_id'] ?? null) !== splitSiteConfig()['site_id']
        || !is_array($doc['pages'] ?? null) || !is_array($doc['assets'] ?? null) || count($doc['pages']) > 100 || count($doc['assets']) > 200) {
        throw new SplitRuntimeException('Ungueltige Vorlagenkonfiguration.');
    }
    foreach ($doc['pages'] as $name => $record) {
        if (!is_string($name) || !preg_match('/\A[a-z0-9][a-z0-9-]*\.html\z/D', $name) || !is_array($record)
            || !is_string($record['content_id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D',$record['content_id'])
            || !is_array($record['slots'] ?? null) || count($record['slots']) > 2000) throw new SplitRuntimeException('Ungueltige Vorlagenseite.');
        foreach ($record['slots'] as $token=>$type) if (!is_string($token) || !preg_match('/\As\d{4}\z/D',$token) || !in_array($type,['text','url'],true)) throw new SplitRuntimeException('Ungueltige Vorlagenfelder.');
    }
    $manifest = $doc;
    return $manifest;
}
function splitCompatibilityResource(array $record, int $max): string {
    $path=$record['file']??null; $sha=$record['sha256']??null;
    if (!is_string($path)||!preg_match('~\A(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)+\z~D',$path)
        || !is_string($sha)||!preg_match('/\A[a-f0-9]{64}\z/D',$sha)) throw new SplitRuntimeException('Ungueltige Vorlagenressource.');
    $root=splitRuntimeRoot().'/content-data/site-resources'; $base=realpath($root);
    if ($base===false || is_link($root) || !is_dir($base) || !str_starts_with($base,splitRuntimeRoot().DIRECTORY_SEPARATOR)) throw new SplitRuntimeException('Vorlagenverzeichnis fehlt.');
    $target=$root; foreach(explode('/',$path) as $segment){$target.='/'.$segment;if(is_link($target))throw new SplitRuntimeException('Verlinkte Vorlagenressource.');}
    $real=realpath($target);
    if ($real===false || !is_file($real) || !str_starts_with($real,$base.DIRECTORY_SEPARATOR) || filesize($real)>$max) throw new SplitRuntimeException('Vorlagenressource fehlt.');
    $bytes=file_get_contents($real,false,null,0,$max+1);
    if($bytes===false || strlen($bytes)>$max || !hash_equals($sha,hash('sha256',$bytes)))throw new SplitRuntimeException('Vorlagenressource weicht vom Betreiber-Pin ab.');
    return $bytes;
}
function splitCompatibilitySlotValues(string $body,array $slots): array {
    $values=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    if(!is_array($values)||array_diff_key($values,$slots)!==[]||array_diff_key($slots,$values)!==[])throw new InvalidArgumentException('Alle Vorlagenfelder muessen erhalten bleiben.');
    foreach($values as $key=>$value){
        if(!is_string($value)||strlen($value)>20000||!mb_check_encoding($value,'UTF-8')||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))throw new InvalidArgumentException('Ungueltiger Vorlagentext.');
        if($slots[$key]==='url'){
            $url=parse_url($value); if(!is_array($url)||!in_array(strtolower((string)($url['scheme']??'')),['https','http','mailto'],true)||(isset($url['user'])||isset($url['pass']))||preg_match('/[\x00-\x20\x7f]/',$value)||(!str_starts_with(strtolower($value),'mailto:')&&empty($url['host'])))throw new InvalidArgumentException('Nur sichere Quellenadressen sind zulaessig.');
        }
    }
    return $values;
}
function splitCompatibilityRecord(string $id): ?array {
    $manifest=splitCompatibilityManifest();
    foreach($manifest['pages']??[] as $record) if($record['content_id']===$id)return $record;
    return null;
}
function splitCompatibilityAssertContent(string $id,string $body): void {
    $record=splitCompatibilityRecord($id);
    if($record!==null)splitCompatibilitySlotValues($body,$record['slots']);
}
function splitCompatibilityEditorHtml(string $id): string {
    $record=splitCompatibilityRecord($id);
    if($record===null)return '';
    return '<aside class="editor-edit-note" data-compatibility-editor data-slot-schema="'.h(json_encode($record['slots'],JSON_THROW_ON_ERROR)).'"><p>Bestehendes Seitenlayout. Texte und Quellen werden wie gewohnt als Fassung gespeichert; die geprüfte Vorlagenstruktur bleibt unverändert. Ohne JavaScript können Sie die Feldwerte im Inhaltsfeld bearbeiten.</p><div data-compatibility-fields></div></aside><script src="assets/compatibility-editor.js" defer></script>';
}
/** Runtime proves the slot context before interpolation, even for operator-pinned templates. */
function splitCompatibilityValidateTemplate(string $source,array $slots): void {
    $regex='/\{\{HCMS_(s\d{4}|TITLE|SUMMARY)\}\}/';
    preg_match_all($regex,$source,$raw);
    $seen=[];
    $doc=new DOMDocument();$previous=libxml_use_internal_errors(true);
    try{$loaded=$doc->loadHTML('<?xml encoding="UTF-8">'.$source,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);}
    finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
    if(!$loaded)throw new SplitRuntimeException('Ungueltige HTML-Vorlage.');
    $xpath=new DOMXPath($doc);
    foreach($xpath->query('//text()') as $node){
        preg_match_all($regex,$node->nodeValue,$tokens);
        foreach($tokens[1] as $token){
            $tag=strtolower($node->parentNode->nodeName);
            if(in_array($tag,['script','style'],true)||($token==='TITLE'&&$tag!=='title')||($token!=='TITLE'&&($slots[$token]??null)!=='text'))throw new SplitRuntimeException('Vorlagenfeld im unsicheren Textkontext.');
            $seen[]=$token;
        }
    }
    foreach($xpath->query('//*') as $element){
        $tag=strtolower($element->nodeName);
        if(in_array($tag,['iframe','object','embed','base'],true))throw new SplitRuntimeException('Nicht zugelassener Vorlagenbaustein.');
        if($tag==='script'&&(!$element->hasAttribute('src')||trim($element->textContent)!==''))throw new SplitRuntimeException('Inline-Skript in Vorlage nicht zugelassen.');
        foreach($element->attributes as $attr){
            $attribute=strtolower($attr->nodeName);
            if(str_starts_with($attribute,'on'))throw new SplitRuntimeException('Inline-Ereignis in Vorlage nicht zugelassen.');
            preg_match_all($regex,$attr->nodeValue,$tokens);
            foreach($tokens[1] as $token){
                $meta=$token==='SUMMARY'&&$tag==='meta'&&$attribute==='content'&&strtolower($element->getAttribute('name'))==='description';
                $link=($slots[$token]??null)==='url'&&$tag==='a'&&$attribute==='href';
                if((!$meta&&!$link)||$attr->nodeValue!=='{{HCMS_'.$token.'}}')throw new SplitRuntimeException('Vorlagenfeld im unsicheren Attributkontext.');
                $seen[]=$token;
            }
        }
    }
    sort($seen);$expected=$raw[1];sort($expected);
    if($seen!==$expected)throw new SplitRuntimeException('Nicht eindeutig zugeordnete Vorlagenfelder.');
}
function splitCompatibilityRender(array $record,array $page): string {
    $source=splitCompatibilityResource($record,1048576);
    splitCompatibilityValidateTemplate($source,$record['slots']);
    $values=splitCompatibilitySlotValues(splitEditableBody($page['body_json']),$record['slots']);
    $used=[];
    $output=preg_replace_callback('/\{\{HCMS_(s\d{4}|TITLE|SUMMARY)\}\}/',static function(array $m)use($values,$page,&$used):string {
        if($m[1]==='TITLE')return h($page['title']); if($m[1]==='SUMMARY')return h((string)($page['summary']??''));
        if(!array_key_exists($m[1],$values))throw new SplitRuntimeException('Unbekanntes Vorlagenfeld.');
        $used[$m[1]]=true;return h($values[$m[1]]);
    },$source);
    if(!is_string($output)||array_diff_key($values,$used)!==[])throw new SplitRuntimeException('Vorlagenfelder fehlen.');
    return $output;
}
function splitCompatibilityHandle(array $site,string $path): bool {
    $manifest=splitCompatibilityManifest();if($manifest===null)return false;
    $name=ltrim($path,'/');
    $legacyJson=$manifest['legacy_json']??null;
    if(is_array($legacyJson)&&(in_array($name,$legacyJson['paths']??[],true)||$name===($legacyJson['article_feed']['path']??null))){
        splitSecurityHeaders();header('Content-Type: application/json; charset=UTF-8');
        if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);header('Allow: GET, HEAD');return true;}
        if($name===($legacyJson['article_feed']['path']??null)){
            $page=$_GET['page']??null;
            if(!is_string($page)||!in_array($page,$legacyJson['article_feed']['pages']??[],true)){http_response_code(400);echo '{"error":"Ungültige Seite"}';return true;}
            // Legacy feeds were empty at migration; subsequent native posts use canonical article lists.
            if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo '[]';return true;
        }
        $published=[];$result=[];
        foreach($legacyJson['fields']??[] as $key=>$field){
            if(!is_string($key)||!preg_match('/\A[a-z0-9._]+\z/D',$key)||!is_array($field)||!is_string($field['content_id']??null)||!is_string($field['slot']??null))throw new SplitRuntimeException('Ungueltige Kompatibilitaetsfelder.');
            $id=$field['content_id'];
            if(!isset($published[$id])){
                $pages=isset($field['slug'])?splitPublishedPages(slug:$field['slug'],includeUnlisted:true):splitPublishedPages(contentIds:[$id]);$page=$pages[0]??null;
                if(!is_array($page)||$page['content_id']!==$id)throw new SplitRuntimeException('Kompatibilitaetsinhalt nicht veroeffentlicht.');
                $published[$id]=json_decode(splitEditableBody($page['body_json']),true,16,JSON_THROW_ON_ERROR);
            }
            $value=$published[$id][$field['slot']]??null;
            if(!is_string($value))throw new SplitRuntimeException('Kompatibilitaetsfeld fehlt.');
            $result[$key]=$value;
        }
        $result['_pages']=[];$result['_managed']=true;
        if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo json_encode($result,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        return true;
    }
    if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true))return false;
    if(isset($manifest['redirects'][$name])){$target=$manifest['redirects'][$name];if(!in_array($target,['admin.php','index.php?ansicht=beitraege'],true))throw new SplitRuntimeException('Ungueltige Vorlagenweiterleitung.');header('Location: '.$target,true,302);return true;}
    if(isset($manifest['assets'][$name])){
        $record=$manifest['assets'][$name];$mime=match(strtolower(pathinfo($name,PATHINFO_EXTENSION))){'css'=>'text/css; charset=UTF-8','js'=>'application/javascript; charset=UTF-8','svg'=>'image/svg+xml','jpg','jpeg'=>'image/jpeg','png'=>'image/png','pdf'=>'application/pdf',default=>null};
        if($mime===null)throw new SplitRuntimeException('Nicht zugelassener Ressourcentyp.');
        $bytes=splitCompatibilityResource($record,20*1024*1024);splitSecurityHeaders();header('Content-Type: '.$mime);header('Cache-Control: public, max-age=300');header('Content-Length: '.strlen($bytes));if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $bytes;return true;
    }
    $record=null;$page=null;
    if(($name===''||$name==='index.php')&&!isset($_GET['ansicht'])&&!isset($_GET['seite']))$name='index.html';
    if(isset($manifest['pages'][$name]))$record=$manifest['pages'][$name];
    elseif($name==='index.php'&&isset($_GET['seite'])&&is_string($_GET['seite'])&&preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$_GET['seite'])){
        $pages=splitPublishedPages(slug:$_GET['seite'],includeUnlisted:true);$page=$pages[0]??null;
        if(is_array($page))foreach($manifest['pages'] as $candidate)if($candidate['content_id']===$page['content_id']){$record=$candidate;break;}
    }
    if($record===null)return false;
    if($page===null){$pages=splitPublishedPages(contentIds:[$record['content_id']]);$page=$pages[0]??null;}
    if(!is_array($page)){splitSecurityHeaders();http_response_code(404);echo 'Diese Seite ist nicht veroeffentlicht.';return true;}
    $html=splitCompatibilityRender($record,$page);splitSecurityHeaders();if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $html;return true;
}
