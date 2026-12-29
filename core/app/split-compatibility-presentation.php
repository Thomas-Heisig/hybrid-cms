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
    if (isset($doc['default_theme']) && (!is_string($doc['default_theme'])
        || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D',$doc['default_theme'])!==1
        || !isset(splitThemeCatalog()[$doc['default_theme']]))) {
        throw new SplitRuntimeException('Ungueltiges Kompatibilitaetstheme.');
    }
    if (isset($doc['theme_bridge']) && (!is_string($doc['theme_bridge'])
        || !preg_match('/\A[a-z0-9][a-z0-9-]*\.css\z/D',$doc['theme_bridge'])
        || !isset($doc['assets'][$doc['theme_bridge']]))) {
        throw new SplitRuntimeException('Ungueltige Theme-Ressource.');
    }
    if(isset($doc['home_design_targets'])){
        if(!is_array($doc['home_design_targets']))throw new SplitRuntimeException('Ungueltige Design-Zielangaben.');
        foreach($doc['home_design_targets'] as $key=>$target){
            if(!in_array($key,['hero','hero_title','hero_intro','hero_label','hero_button','hero_art','hero_art_text','hero_art_caption','discover'],true)
                ||!is_array($target)||!in_array($target['attribute']??null,['id','class','tag'],true)
                ||!is_string($target['value']??null)||preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/D',$target['value'])!==1
                ||(isset($target['within'])&&(!is_string($target['within'])||preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/D',$target['within'])!==1))
                ||!in_array($target['tag']??'*',['*','section','h1','h2','p','a','div','span'],true))throw new SplitRuntimeException('Ungueltiges Design-Ziel.');
        }
    }
    if(isset($doc['design_grid_classes'])){
        if(!is_array($doc['design_grid_classes'])||count($doc['design_grid_classes'])>40)throw new SplitRuntimeException('Ungueltige Design-Raster.');
        foreach($doc['design_grid_classes'] as $class)if(!is_string($class)||preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/D',$class)!==1)throw new SplitRuntimeException('Ungueltiges Design-Raster.');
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
/** The document is operator-pinned, with CMS values already escaped and URL-validated. */
function splitCompatibilityDocument(string $html): DOMDocument {
    $document=new DOMDocument('1.0','UTF-8');
    $previous=libxml_use_internal_errors(true);
    try{$ok=$document->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);}
    finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
    if(!$ok)throw new SplitRuntimeException('Vorlagendokument ungueltig.');
    foreach(iterator_to_array($document->childNodes) as $node)if($node->nodeType===XML_PI_NODE)$document->removeChild($node);
    return $document;
}
function splitCompatibilityAppendHtml(DOMElement $target,string $html): void {
    $fragment=splitCompatibilityDocument('<!doctype html><html><body><div id="compat-fragment">'.$html.'</div></body></html>');
    $wrapper=$fragment->getElementById('compat-fragment');
    if($wrapper===null)throw new SplitRuntimeException('Vorlagenfragment fehlt.');
    foreach(iterator_to_array($wrapper->childNodes) as $node)$target->appendChild($target->ownerDocument->importNode($node,true));
}
function splitCompatibilityReplaceChildren(DOMElement $target,string $html): void {
    while($target->firstChild!==null)$target->removeChild($target->firstChild);
    splitCompatibilityAppendHtml($target,$html);
}
/** Only the exact registered local HTML routes receive the session-bound preview signature. */
function splitCompatibilityPreviewLinks(DOMDocument $document,array $manifest,array $preview): void {
    foreach($document->getElementsByTagName('a') as $link){
        $href=$link->getAttribute('href');$parts=parse_url($href);
        if(!is_array($parts)||isset($parts['scheme'],$parts['host'])||isset($parts['scheme'])||isset($parts['host'])
            ||isset($parts['user'])||isset($parts['port'])||isset($parts['query']))continue;
        if(!isset($manifest['pages'][$parts['path']??'']))continue;
        $link->setAttribute('href',$parts['path'].'?'.$preview['query'].(isset($parts['fragment'])?'#'.$parts['fragment']:''));
    }
}
function splitCompatibilityLegacyNavigation(DOMDocument $document,array $manifest): string {
    $xpath=new DOMXPath($document);$html='';
    foreach($xpath->query('//header//nav//a[@href]') as $link){
        $href=$link->getAttribute('href');$parts=parse_url($href);
        if(!is_array($parts)||isset($parts['scheme'])||isset($parts['host'])||isset($parts['user'])
            ||isset($parts['port'])||isset($parts['query']))continue;
        $path=$parts['path']??'';
        if(!isset($manifest['pages'][$path])&&!isset($manifest['redirects'][$path]))continue;
        $label=trim($link->textContent);if($label==='')continue;
        $html.='<a href="'.h($href).'">'.h($label).'</a>';
    }
    return $html;
}
function splitCompatibilityLayout(DOMElement $main,?array $layout): void {
    if($layout===null)return;
    $type=$layout['type'];$main->setAttribute('data-content-layout',$type);
    $main->setAttribute('data-compatibility-layout',$type);
    $prefix='';$intro=trim((string)$layout['intro']);
    if($intro!=='')$prefix.='<p class="lead compatibility-layout-intro">'.h($intro).'</p>';
    $doc=$main->ownerDocument;$xp=new DOMXPath($doc);
    if($type==='uebersicht'){
        $items='';$i=0;
        foreach($xp->query('.//h2|.//h3',$main) as $heading){
            $label=trim($heading->textContent);if($label==='')continue;$id=$heading->getAttribute('id');
            if($id===''){do{$id='compat-heading-'.(++$i);}while($doc->getElementById($id)!==null);$heading->setAttribute('id',$id);}
            $items.='<li><a href="#'.h($id).'">'.h($label).'</a></li>';
        }
        if($items!=='')$prefix.='<nav class="contents-nav" aria-label="Inhaltsverzeichnis"><strong>Auf dieser Seite</strong><ol>'.$items.'</ol></nav>';
    }
    if($type==='bibliografie'){
        // Keep the source article and its functional controls; build an additional searchable index of actual links.
        $sources=[];
        foreach($xp->query('.//a[@href]',$main) as $link){
            $url=$link->getAttribute('href');$parts=parse_url($url);$label=trim($link->textContent);
            if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)
                ||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||$label==='')continue;
            $sources[$url]=$label;
        }
        if($sources!==[]){
            asort($sources,SORT_NATURAL|SORT_FLAG_CASE);$groups=[];
            foreach($sources as $url=>$label){$letter=mb_strtoupper(mb_substr($label,0,1,'UTF-8'),'UTF-8');$groups[$letter][$url]=$label;}
            $index='';$entries='';
            foreach($groups as $letter=>$links){
                $id='compat-source-'.substr(hash('sha256',$letter),0,12);$index.='<li><a href="#'.$id.'">'.h($letter).'</a></li>';
                $entries.='<section id="'.$id.'" data-bibliography-group><h3>'.h($letter).'</h3><ul>';
                foreach($links as $url=>$label)$entries.='<li data-bibliography-entry><a href="'.h($url).'" rel="noreferrer">'.h($label).'</a></li>';
                $entries.='</ul></section>';
            }
            $prefix.='<section class="content-bibliography" data-content-bibliography><h2>Literatur und Nachweise</h2><p>'.count($sources).' verlinkte Quellen</p>';
            if($layout['search'])$prefix.='<div data-bibliography-controls hidden><label for="compat-bibliography-search">Bibliografie durchsuchen</label><input id="compat-bibliography-search" type="search" data-bibliography-search><button type="button" data-bibliography-reset>Filter zurücksetzen</button><p role="status" data-bibliography-status></p></div><script src="'.h(splitPublicAssetHref('content-layout.js')).'" defer></script>';
            if($layout['letters'])$prefix.='<nav class="bibliography-index" aria-label="Alphabetisches Register"><ul>'.$index.'</ul></nav>';
            $prefix.=$entries.'</section>';
        }
    }
    if($prefix!==''){
        $fragment=splitCompatibilityDocument('<!doctype html><html><body><div id="compat-fragment">'.$prefix.'</div></body></html>');
        $wrapper=$fragment->getElementById('compat-fragment');$first=$main->firstChild;
        foreach(iterator_to_array($wrapper->childNodes) as $node)$main->insertBefore($doc->importNode($node,true),$first);
    }
}
const SPLIT_COMPATIBILITY_SECTIONS='native_compatibility_sections';
const SPLIT_COMPATIBILITY_MAX_EXTENSIONS=6;
/** Direct main elements are stable groups of the pinned document, including all original controls. */
function splitCompatibilityMainGroups(DOMElement $main):array {
    return array_values(array_filter(iterator_to_array($main->childNodes),static fn($node)=>$node instanceof DOMElement));
}
function splitCompatibilityGroupLabels(array $record,array $page):array {
    $doc=splitCompatibilityDocument(splitCompatibilityRender($record,$page));$main=$doc->getElementsByTagName('main')->item(0);
    if(!$main instanceof DOMElement)throw new SplitRuntimeException('Vorlagenhauptinhalt fehlt.');
    $labels=[];$xpath=new DOMXPath($doc);
    foreach(splitCompatibilityMainGroups($main) as $i=>$node){
        $heading=$xpath->query('.//h1|.//h2|.//h3',$node)->item(0);
        $label=trim((string)($heading?->textContent??$node->getAttribute('id')));
        $labels[]='Abschnitt '.($i+1).($label===''?'':' – '.mb_substr($label,0,120,'UTF-8'));
    }
    return $labels;
}
function splitCompatibilitySectionsValues(array $record,int $count,string $metadata):array {
    $raw=json_decode($metadata,true,64,JSON_THROW_ON_ERROR);$value=$raw[SPLIT_COMPATIBILITY_SECTIONS]??null;
    $order=$count===0?[]:range(0,$count-1);
    if($value===null)return ['order'=>$order,'sections'=>[],'changed'=>false,'pin_changed'=>false];
    if(!is_array($value)||!is_string($value['pin']??null)||!is_array($value['order']??null)||!is_array($value['sections']??null))throw new InvalidArgumentException('Gespeicherte Abschnittsangaben sind ungültig.');
    $pinChanged=!hash_equals($record['sha256'],$value['pin']);
    if(!$pinChanged){$sorted=$value['order'];sort($sorted);if($sorted!==$order||!array_is_list($value['order']))throw new InvalidArgumentException('Die Abschnittsreihenfolge ist ungültig.');$order=$value['order'];}
    if(!array_is_list($value['sections'])||count($value['sections'])>SPLIT_COMPATIBILITY_MAX_EXTENSIONS)throw new InvalidArgumentException('Zu viele Zusatzabschnitte.');
    $sections=[];
    foreach($value['sections'] as $entry){
        if(!is_array($entry)||!is_string($entry['title']??null)||!is_string($entry['text']??null)||!is_int($entry['after']??null)||strlen($entry['title'])>720||strlen($entry['text'])>20000||!mb_check_encoding($entry['title'],'UTF-8')||!mb_check_encoding($entry['text'],'UTF-8')||trim($entry['title'])===''||trim($entry['text'])===''||$entry['after']< -1||(!$pinChanged&&$entry['after']>=$count))throw new InvalidArgumentException('Ungültiger Zusatzabschnitt.');
        $sections[]=['title'=>$entry['title'],'text'=>$entry['text'],'after'=>$pinChanged?-1:$entry['after']];
    }
    return ['order'=>$order,'sections'=>$sections,'changed'=>$sections!==[]||$order!==($count===0?[]:range(0,$count-1)),'pin_changed'=>$pinChanged];
}
function splitCompatibilitySectionsMetadata(string $metadata,array $record,int $count,array $input):string {
    if(array_diff(array_keys($input),['order','sections'])!==[]||!is_array($input['order']??null)||!is_array($input['sections']??null))throw new InvalidArgumentException('Abschnittsangaben fehlen.');
    $order=[];foreach($input['order'] as $item){if(!is_string($item)||!ctype_digit($item)||strlen($item)>4)throw new InvalidArgumentException('Ungültige Reihenfolge.');$order[]=(int)$item;}
    $expected=$count===0?[]:range(0,$count-1);$sorted=$order;sort($sorted);if($sorted!==$expected)throw new InvalidArgumentException('Jeder Originalabschnitt muss genau einmal vorkommen.');
    if(count($input['sections'])>SPLIT_COMPATIBILITY_MAX_EXTENSIONS)throw new InvalidArgumentException('Zu viele Zusatzabschnitte.');
    $sections=[];require_once __DIR__.'/split-format.php';require_once __DIR__.'/split-release-check.php';
    foreach($input['sections'] as $entry){
        if(!is_array($entry)||array_diff(array_keys($entry),['title','text','after'])!==[]||!is_string($entry['title']??null)||!is_string($entry['text']??null)||!is_string($entry['after']??null)||!preg_match('/\A(?:-1|[0-9]{1,4})\z/D',$entry['after']))throw new InvalidArgumentException('Ungültige Abschnittsangabe.');
        $title=trim($entry['title']);$text=trim($entry['text']);$after=(int)$entry['after'];
        if($title===''&&$text==='')continue;
        if($title===''||$text===''||mb_strlen($title,'UTF-8')>180||strlen($text)>20000||!mb_check_encoding($title,'UTF-8')||!mb_check_encoding($text,'UTF-8')||$after< -1||$after>=$count||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$title.$text))throw new InvalidArgumentException('Titel, Text oder Position des Abschnitts ist ungültig.');
        foreach(splitDocumentBlocks($text,false) as $block){if(in_array($block['kind']??'',['image','media-image','invalid-image','functional-block','invalid-functional-block'],true))throw new InvalidArgumentException('Zusatzabschnitte unterstützen zunächst Text, Überschriften, Listen und Zitate. Medien und Funktionsblöcke bleiben im bisherigen geprüften Bereich.');}
        $report=splitReleaseTextReport($title,'',json_encode($text,JSON_THROW_ON_ERROR),'structured');
        foreach($report->findings as $finding)if($finding->severity===\HybridCms\Accessibility\Severity::error)throw new InvalidArgumentException('Zusatzabschnitt: '.$finding->message);
        $sections[]=['title'=>$title,'text'=>$text,'after'=>$after];
    }
    $old=splitCompatibilitySectionsValues($record,$count,$metadata);
    if(!$old['pin_changed']&&$old['order']===$order&&$old['sections']===$sections)return $metadata;
    $doc=json_decode($metadata,false,64,JSON_THROW_ON_ERROR);if(!$doc instanceof stdClass)throw new InvalidArgumentException('Metadaten nicht verlustfrei bearbeitbar.');
    if($order===$expected&&$sections===[])unset($doc->{SPLIT_COMPATIBILITY_SECTIONS});
    else $doc->{SPLIT_COMPATIBILITY_SECTIONS}=['pin'=>$record['sha256'],'order'=>$order,'sections'=>$sections];
    return json_encode($doc,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
function splitSaveCompatibilitySectionsDraft(string $id,int $expected,array $input,string $actor):int {
    $record=splitCompatibilityRecord($id);if($record===null)throw new InvalidArgumentException('Keine migrierte Vorlagenseite.');
    $template=splitCompatibilityDocument(splitCompatibilityResource($record,1048576));$main=$template->getElementsByTagName('main')->item(0);
    if(!$main instanceof DOMElement)throw new SplitRuntimeException('Vorlagenhauptinhalt fehlt.');$count=count(splitCompatibilityMainGroups($main));
    require_once __DIR__.'/split-content-layout.php';
    return splitSaveContentMetadataDraft($id,$expected,$actor,static fn(string $metadata):string=>splitCompatibilitySectionsMetadata($metadata,$record,$count,$input),'content.compatibility_sections_requested','content.compatibility_sections_changed');
}
function splitCompatibilitySectionsForm(array $editing,bool $open=false):string {
    $record=splitCompatibilityRecord($editing['content_id']);if($record===null)return '';
    try{$labels=splitCompatibilityGroupLabels($record,$editing);$values=splitCompatibilitySectionsValues($record,count($labels),$editing['metadata_json']);}
    catch(Throwable $error){return '<p role="alert">Abschnittsverwaltung kann nicht sicher geladen werden. Die Originaldaten bleiben erhalten.</p>';}
    $html='<details id="compatibility-sections"'.($open?' open':'').'><summary>Seitenaufbau und Zusatzabschnitte</summary><p>Verschieben Sie vollständige Originalabschnitte; enthaltene Rechner, Texte und Links bleiben vollständig erhalten. Neue CMS-Textabschnitte können hinzugefügt, verschoben und in einer späteren Fassung entfernt werden. Vor Veröffentlichung in der gespeicherten Vorschau prüfen.</p>';
    if($values['pin_changed'])$html.='<p role="status">Die Betreiber-Vorlage wurde geändert. Die Zusatztexte bleiben erhalten, die Reihenfolge muss neu bestätigt werden.</p>';
    $html.='<form method="post" action="admin.php?bearbeiten='.h($editing['content_id']).'#compatibility-sections"><input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="save-compatibility-sections"><input type="hidden" name="content_id" value="'.h($editing['content_id']).'"><input type="hidden" name="version_no" value="'.(int)$editing['version_no'].'"><fieldset><legend>Reihenfolge der vorhandenen Abschnitte</legend>';
    foreach($values['order'] as $i=>$selected){$html.='<label for="compat-order-'.$i.'">Position '.($i+1).'</label><select id="compat-order-'.$i.'" name="sections[order][]">';foreach($labels as $key=>$label)$html.='<option value="'.$key.'"'.($key===$selected?' selected':'').'>'.h($label).'</option>';$html.='</select>';}
    $html.='</fieldset><p>Zusatzabschnitt entfernen: Titel und Text leeren.</p>';
    for($i=0;$i<SPLIT_COMPATIBILITY_MAX_EXTENSIONS;$i++){
        $row=$values['sections'][$i]??['title'=>'','text'=>'','after'=>-1];
        $html.='<fieldset><legend>Zusatzabschnitt '.($i+1).'</legend><label for="compat-title-'.$i.'">Überschrift</label><input id="compat-title-'.$i.'" name="sections[sections]['.$i.'][title]" value="'.h($row['title']).'" maxlength="180"><label for="compat-text-'.$i.'">Text (strukturierter Text)</label><textarea id="compat-text-'.$i.'" name="sections[sections]['.$i.'][text]" rows="4" maxlength="20000">'.h($row['text']).'</textarea><label for="compat-after-'.$i.'">Position</label><select id="compat-after-'.$i.'" name="sections[sections]['.$i.'][after]"><option value="-1"'.($row['after']===-1?' selected':'').'>Am Ende</option>';
        foreach($labels as $key=>$label)$html.='<option value="'.$key.'"'.($key===$row['after']?' selected':'').'>Nach '.h($label).'</option>';$html.='</select></fieldset>';
    }
    return $html.'<button type="submit">Seitenaufbau als Entwurf speichern</button></form></details>';
}
function splitCompatibilityPageMetadata(array $page):string {
    if(isset($page['metadata_json']))return $page['metadata_json'];
    if(!is_string($page['version_id']??null))return '{}';
    $query=splitContentDatabase()->prepare('SELECT metadata_json FROM content_versions WHERE site_id=:site AND version_id=:version');$query->execute(['site'=>splitSiteConfig()['site_id'],'version'=>$page['version_id']]);return (string)($query->fetchColumn()?:'{}');
}
function splitCompatibilityApplySections(DOMElement $main,array $groups,array $values):void {
    if(!$values['changed'])return;
    $natural=$groups===[]?[]:range(0,count($groups)-1);
    if($values['order']!==$natural){
        foreach($main->childNodes as $child)if($child->nodeType===XML_TEXT_NODE&&trim($child->textContent)!=='')throw new SplitRuntimeException('Direkter Haupttext darf nicht durch Abschnittsverschiebung getrennt werden.');
        foreach($values['order'] as $key)$main->appendChild($groups[$key]);
    }
    $after=[];foreach($values['sections'] as $i=>$section){
        $html='<section class="editorial-section compatibility-extension" data-cms-extension="'.($i+1).'"><h2>'.h($section['title']).'</h2>'.splitRenderBody(json_encode($section['text'],JSON_THROW_ON_ERROR),'structured').'</section>';
        $fragment=splitCompatibilityDocument('<!doctype html><html><body><div id="compat-fragment">'.$html.'</div></body></html>');
        $node=$main->ownerDocument->importNode($fragment->getElementById('compat-fragment')->firstChild,true);$key=$section['after'];
        if($key===-1){$main->appendChild($node);continue;}
        $previous=$after[$key]??$groups[$key];$main->insertBefore($node,$previous->nextSibling);$after[$key]=$node;
    }
}
/** Native posts use the single canonical current-publication reader. The home feed discovers new
 * posts; other pinned pages require an explicit relatedTo link. Mapped originals never duplicate. */
function splitCompatibilityNativeArticles(array $manifest,string $name,?array $published=null):array {
    if(!in_array($name,$manifest['legacy_json']['article_feed']['pages']??[],true))return [];
    $mapped=array_fill_keys(array_column($manifest['pages'],'content_id'),true);
    if($name==='index.html')$candidates=$published??splitPublishedPages();
    elseif(isset($manifest['pages'][$name])){require_once __DIR__.'/split-format.php';$candidates=splitRelatedBlockPages($manifest['pages'][$name]['content_id'],48);}
    else return [];
    $articles=[];
    foreach($candidates as $item){
        if($item['role_key']!=='post'||isset($mapped[$item['content_id']]))continue;
        $articles[]=['id'=>$item['content_id'],'title'=>$item['title'],'summary'=>(string)($item['summary']??''),'url'=>'index.php?seite='.rawurlencode($item['slug'])];
        if(count($articles)===12)break;
    }
    return $articles;
}
/** Defaults stay byte-exact. Only explicit, effective deviations invoke the native design. */
function splitCompatibilityDesignOverrides(string $id):array {
    $schema=splitThemeCatalog()[$id]['config_schema']??[];
    $settings=splitThemeEffectiveSettings($id);
    return array_filter($settings,static fn($value,$key)=>$key!=='child_template'&&isset($schema[$key])&&$value!==$schema[$key]['default'],ARRAY_FILTER_USE_BOTH);
}
function splitCompatibilityHomeDesignKeys():array {
    return ['hero','hero_title','hero_intro','hero_label','hero_button','hero_image','hero_art_text','hero_art_caption','discover','discover_title','recent','recent_title','home_layout'];
}
function splitCompatibilityDesignTarget(DOMElement $main,array $target):?DOMElement {
    $tag=$target['tag']??'*';$value=$target['value'];$attr=$target['attribute'];
    // Values are validated when the private manifest is loaded; no editor XPath or CSS is accepted.
    $predicate=$attr==='tag'?'true()':($attr==='id'?"@id='".$value."'":"contains(concat(' ',normalize-space(@class),' '),' ".$value." ')");
    if(isset($target['within']))$predicate.=' and ancestor::*[@id="'.$target['within'].'"]';
    $matches=(new DOMXPath($main->ownerDocument))->query('.//'.$tag.'['.$predicate.']',$main);
    return $matches!==false&&$matches->length===1&&$matches->item(0) instanceof DOMElement?$matches->item(0):null;
}
function splitCompatibilityApplyHomeDesign(DOMElement $main,array $targets,array $settings,array $published):void {
    $doc=$main->ownerDocument;
    foreach($targets as $key=>$target){
        $node=splitCompatibilityDesignTarget($main,$target);if($node===null)continue;
        if(in_array($key,['hero','discover'],true)&&($settings[$key]??'')==='off')$node->setAttribute('hidden','hidden');
        if(in_array($key,['hero_title','hero_intro','hero_label','hero_button','hero_art_text','hero_art_caption'],true)&&($settings[$key]??'')!==''){
            while($node->firstChild!==null)$node->removeChild($node->firstChild);
            $node->appendChild($doc->createTextNode($settings[$key]));
        }
        if($key==='discover'&&($settings['discover_title']??'')!==''){
            $heading=$doc->createElement('h2');$heading->appendChild($doc->createTextNode($settings['discover_title']));$node->insertBefore($heading,$node->firstChild);
        }
        if($key==='hero_art'&&isset($settings['hero_image'])){
            $node->setAttribute('data-compat-art','1');
            $url=splitThemeMediaUrl($settings['hero_image'],$published);
            if($settings['hero_image']==='none')$node->setAttribute('hidden','hidden');
            elseif($url!==null){
                while($node->firstChild!==null)$node->removeChild($node->firstChild);
                $node->removeAttribute('role');$node->removeAttribute('aria-label');
                $image=$doc->createElement('img');$image->setAttribute('src',$url);$image->setAttribute('alt','');$node->appendChild($image);
            }
        }
    }
}
function splitCompatibilityArticleList(array $articles,string $title='Weitere Beiträge'):string {
    if($articles===[])return '';
    $html='<section class="wiki-section compatibility-related-posts" aria-labelledby="compat-related-posts-title"><h2 id="compat-related-posts-title">'.h($title).'</h2><div class="wiki-cards">';
    foreach($articles as $item)$html.='<article class="wiki-card"><h3><a href="'.h($item['url']).'">'.h($item['title']).'</a></h3>'.($item['summary']===''?'':'<p>'.h($item['summary']).'</p>').'</article>';
    return $html.'</div><p><a href="index.php?ansicht=beitraege">Alle Beiträge entdecken</a></p></section>';
}
/** Stable compatibility routes, not request hosts, query strings or preview signatures, define canonical URLs. */
function splitCompatibilityCanonicalUrl(?array $manifest,array $record):?string {
    require_once __DIR__.'/split-search-metadata.php';
    if($manifest===null)return null;
    $route=null;
    foreach($manifest['pages'] as $name=>$candidate)if($candidate['content_id']===$record['content_id']){$route=$name;break;}
    if($route===null)return null;
    try{$base=splitPublicBaseUrl();}catch(SplitRuntimeException){return null;}
    return $base===null?null:$base.($route==='index.html'?'':$route);
}

/** For previews remove any pinned canonical and disallow indexing. Public output has exactly one canonical. */
function splitCompatibilityProjectHead(DOMDocument $document,?string $canonical,bool $private=false):void {
    if($canonical===null&&!$private)return;
    $head=$document->getElementsByTagName('head')->item(0);
    if(!$head instanceof DOMElement)throw new SplitRuntimeException('Vorlagenkopf fehlt.');
    foreach(iterator_to_array($head->getElementsByTagName('link')) as $link){
        $relations=preg_split('/\\s+/',strtolower(trim($link->getAttribute('rel'))));
        if(in_array('canonical',$relations,true))$link->parentNode->removeChild($link);
    }
    if($private){
        foreach(iterator_to_array($head->getElementsByTagName('meta')) as $meta)
            if(strtolower($meta->getAttribute('name'))==='robots')$meta->parentNode->removeChild($meta);
        $meta=$document->createElement('meta');$meta->setAttribute('name','robots');$meta->setAttribute('content','noindex, nofollow');$head->appendChild($meta);
    }elseif($canonical!==null){
        $link=$document->createElement('link');$link->setAttribute('rel','canonical');$link->setAttribute('href',$canonical);$head->appendChild($link);
    }
}

/** Default compatibility output should keep every byte outside its explicitly pinned HTML head. */
function splitCompatibilityCanonicalHtml(string $original,?string $canonical):string {
    if($canonical===null)return $original;
    $document=splitCompatibilityDocument($original);
    splitCompatibilityProjectHead($document,$canonical);
    $head=$document->getElementsByTagName('head')->item(0);
    if(preg_match_all('~<head\\b[^>]*>.*?</head\\s*>~is',$original,$matches,PREG_OFFSET_CAPTURE)!==1)
        throw new SplitRuntimeException('Vorlagenkopf nicht eindeutig.');
    [$source,$offset]=$matches[0][0];
    $projected=$document->saveHTML($head);
    if(!is_string($projected))throw new SplitRuntimeException('Vorlagenkopf konnte nicht projiziert werden.');
    return substr_replace($original,$projected,$offset,strlen($source));
}

function splitCompatibilityVersionFooter(DOMDocument $document,string $badge):void {
    $footer=$document->getElementsByTagName('footer')->item(0);
    if(!$footer instanceof DOMElement){
        $body=$document->getElementsByTagName('body')->item(0);
        if(!$body instanceof DOMElement)return;
        $footer=$document->createElement('footer');$body->appendChild($footer);
    }
    splitCompatibilityAppendHtml($footer,$badge);
}
/** Preserve the default pinned design. Other themes use the actual CMS shell and the same complete, trusted main content. */
function splitCompatibilityRenderPage(array $site,array $record,array $page,?string $status=null,?array $preview=null): string {
    require_once __DIR__.'/split-website-elements.php';
    require_once __DIR__.'/split-content-layout.php';
    $manifest=splitCompatibilityManifest();
    $original=splitCompatibilityRender($record,$page);
    require_once __DIR__.'/split-cms-version.php';
    $versionBadge=splitCmsVersionPublicBadge();
    $private=$status!==null||$preview!==null;
    $canonical=$private?null:splitCompatibilityCanonicalUrl($manifest,$record);
    if($manifest===null||!isset($manifest['default_theme'])){
        // Existing operator manifests retain their exact historical behavior, without skipping preview authorization.
        if(!$private&&$versionBadge==='')return splitCompatibilityCanonicalHtml($original,$canonical);
        $document=splitCompatibilityDocument($original);
        if($preview!==null)splitCompatibilityPreviewLinks($document,$manifest??['pages'=>[]],$preview);
        if($status!==null){$body=$document->getElementsByTagName('body')->item(0);$notice=$document->createElement('p');$notice->setAttribute('role','status');$notice->appendChild($document->createTextNode($status));$body->insertBefore($notice,$body->firstChild);}
        splitCompatibilityProjectHead($document,$canonical,$private);
        if($versionBadge!=='')splitCompatibilityVersionFooter($document,$versionBadge);
        return (string)$document->saveHTML();
    }
    $theme=$preview['id']??splitThemeSelection()??$manifest['default_theme'];
    $metadata=splitCompatibilityPageMetadata($page);
    $sectionOptions=null;
    if(str_contains($metadata,'native_compatibility_sections')){
        $probe=splitCompatibilityDocument($original);$probeMain=$probe->getElementsByTagName('main')->item(0);
        try{$sectionOptions=splitCompatibilitySectionsValues($record,count(splitCompatibilityMainGroups($probeMain)),$metadata);}catch(InvalidArgumentException|JsonException $error){error_log('Ungueltige kompatible Abschnittsangaben: Originalausgabe beibehalten.');}
    }
    $layout=isset($page['metadata_json'])?splitContentLayoutPublic($page['metadata_json']):($page['page_layout']??null);
    $layout=splitThemeChildLayout($theme,$page['role_key']??'page',$layout);
    $customLayout=$layout!==null&&($layout['type']!=='standard'||trim((string)$layout['intro'])!=='');
    $elements=splitWebsiteElementsPublic();
    $overrides=splitCompatibilityDesignOverrides($theme);
    $native=$theme!==$manifest['default_theme']||$customLayout||array_diff_key($overrides,array_flip(splitCompatibilityHomeDesignKeys()))!==[];
    $newContent=false;
    $mapped=array_fill_keys(array_column($manifest['pages'],'content_id'),true);
    $published=splitPublishedPages();
    foreach($published as $item)if(in_array($item['role_key'],['page','post','chapter','project'],true)&&!isset($mapped[$item['content_id']])){$newContent=true;break;}
    $route='';foreach($manifest['pages'] as $candidateName=>$candidate)if($candidate['content_id']===$record['content_id']){$route=$candidateName;break;}
    $home=$route==='index.html';
    if($home&&isset($manifest['home_design_targets'])&&array_intersect_key($overrides,array_flip(splitCompatibilityHomeDesignKeys()))!==[])$native=true;
    $articles=splitCompatibilityNativeArticles($manifest,$route,$published);
    if($home&&($overrides['recent']??'')==='off')$articles=[];
    if(!$native&&$elements===null&&!$newContent&&($sectionOptions['changed']??false)===false&&!$private&&$versionBadge==='')return splitCompatibilityCanonicalHtml($original,$canonical);
    $legacy=splitCompatibilityDocument($original);$legacyMain=$legacy->getElementsByTagName('main')->item(0);
    $legacyBody=$legacy->getElementsByTagName('body')->item(0);
    if(!$legacyMain instanceof DOMElement||!$legacyBody instanceof DOMElement)throw new SplitRuntimeException('Vorlagenhauptinhalt fehlt.');
    if(($sectionOptions['changed']??false)===true)splitCompatibilityApplySections($legacyMain,splitCompatibilityMainGroups($legacyMain),$sectionOptions);
    if($native){
        foreach($legacyMain->getElementsByTagName('*') as $element){
            $classes=preg_split('/\s+/',trim($element->getAttribute('class')));
            if(array_intersect($classes,$manifest['design_grid_classes']??[])!==[]){
                $element->setAttribute('data-compat-grid','1');
                if($home)$element->setAttribute('data-compat-home-grid','1');
            }
        }
        if($home&&isset($manifest['home_design_targets']))splitCompatibilityApplyHomeDesign($legacyMain,$manifest['home_design_targets'],$overrides,$published);
        ob_start();
        try {splitHtmlStart($site,$page['title'],description:$page['summary']??null,noindex:$preview!==null||$status!==null);splitHtmlEnd();$shell=(string)ob_get_contents();}
        finally{ob_end_clean();}
        $document=splitCompatibilityDocument($shell);$body=$document->getElementsByTagName('body')->item(0);$main=$document->getElementsByTagName('main')->item(0);
        $head=$document->getElementsByTagName('head')->item(0);
        $body->setAttribute('class',trim($body->getAttribute('class').' compatibility-presentation '.$legacyBody->getAttribute('class')));
        foreach($manifest['pages'] as $name=>$candidate)if($candidate['content_id']===$record['content_id']){$body->setAttribute('data-legacy-path',$name);break;}
        $main->setAttribute('class',trim($main->getAttribute('class').' compatibility-main '.$legacyMain->getAttribute('class')));
        foreach(iterator_to_array($legacyMain->childNodes) as $node)$main->appendChild($document->importNode($node,true));
        // Retain original CSS for functional grid, table and calculator geometry; the selected theme and pinned bridge follow it.
        $firstStyle=(new DOMXPath($document))->query('//head/link[@rel="stylesheet"]')->item(0);
        foreach($legacy->getElementsByTagName('link') as $link){
            $href=$link->getAttribute('href');$rel=$link->getAttribute('rel');
            if(!isset($manifest['assets'][$href])||!in_array($rel,['stylesheet','icon'],true))continue;
            if($rel==='icon'&&(new DOMXPath($document))->query('//head/link[@rel="icon"]')->length>0)continue;
            $head->insertBefore($document->importNode($link,true),$firstStyle);
        }
        $link=$document->createElement('link');$link->setAttribute('rel','stylesheet');$link->setAttribute('href',splitPublicAssetHref('compatibility-theme.css'));$head->appendChild($link);
        if(isset($manifest['theme_bridge'])){$link=$document->createElement('link');$link->setAttribute('rel','stylesheet');$link->setAttribute('href',$manifest['theme_bridge']);$head->appendChild($link);}
        if($overrides!==[]){
            $link=$document->createElement('link');$link->setAttribute('rel','stylesheet');
            $link->setAttribute('href','theme.php?compatibility=1'.($preview!==null?'&'.$preview['query']:''));$head->appendChild($link);
        }
        foreach($legacy->getElementsByTagName('script') as $script){
            $src=$script->getAttribute('src');if(!isset($manifest['assets'][$src])||!str_ends_with($src,'.js'))continue;
            $copy=$document->createElement('script');$copy->setAttribute('src',$src);$copy->setAttribute('defer','defer');$body->appendChild($copy);
        }
        $xp=new DOMXPath($document);
        if($elements===null||$elements['navigation']===[]){
            $nav=splitCompatibilityLegacyNavigation($legacy,$manifest);
            if($nav!=='')foreach($xp->query('//header//nav') as $target)splitCompatibilityReplaceChildren($target,$nav);
        }
        $footer=$document->getElementsByTagName('footer')->item(0);
        if(($elements===null||$elements['footer_links']===[])&&$footer instanceof DOMElement){
            $legacyFooter=$legacy->getElementsByTagName('footer')->item(0);
            if($legacyFooter instanceof DOMElement)foreach(iterator_to_array($legacyFooter->childNodes) as $node)$footer->appendChild($document->importNode($node,true));
        }
        $top=$document->createElement('span');$top->setAttribute('id','seitenanfang');$top->setAttribute('aria-hidden','true');$body->insertBefore($top,$body->firstChild);
        if($customLayout)splitCompatibilityLayout($main,$layout);
    }else{
        $document=$legacy;$body=$legacyBody;$main=$legacyMain;
        if($elements!==null&&$elements['navigation']!==[]){
            $target=(new DOMXPath($document))->query('//header//nav')->item(0);
            if($target instanceof DOMElement)splitCompatibilityReplaceChildren($target,splitWebsiteNavigationHtml($elements['navigation'],false,''));
        }
        if($elements!==null&&$elements['footer_links']!==[]){
            $target=(new DOMXPath($document))->query('//footer//nav')->item(0);
            if($target instanceof DOMElement){$links='';foreach($elements['footer_links'] as $entry)$links.='<a href="'.h($entry['href']).'">'.h($entry['label']).'</a>';splitCompatibilityReplaceChildren($target,$links);}
        }
    }
    if(!$native&&$versionBadge!=='')splitCompatibilityVersionFooter($document,$versionBadge);
    if($articles!==[])splitCompatibilityAppendHtml($main,splitCompatibilityArticleList($articles,$home?($overrides['recent_title']??'Weitere Beiträge'):'Weitere Beiträge'));
    if($newContent){$footer=$document->getElementsByTagName('footer')->item(0);if($footer instanceof DOMElement)splitCompatibilityAppendHtml($footer,'<a href="index.php?ansicht=alle">Weitere Seiten und Beiträge</a>');}
    if($preview!==null)splitCompatibilityPreviewLinks($document,$manifest,$preview);
    if($status!==null||($preview!==null&&!$native)){$notice=$document->createElement('p');$notice->setAttribute('role','status');$notice->appendChild($document->createTextNode($status??'Theme-Vorschau · Nicht aktiviert.'));$body->insertBefore($notice,$main);}
    splitCompatibilityProjectHead($document,$canonical,$private);
    return (string)$document->saveHTML();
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
            header('Cache-Control: no-store');
            if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo json_encode(splitCompatibilityNativeArticles($manifest,$page),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);return true;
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
    splitSecurityHeaders();$preview=splitThemePreview();$html=splitCompatibilityRenderPage($site,$record,$page,preview:$preview);if(($_SERVER['REQUEST_METHOD']??'GET')!=='HEAD')echo $html;return true;
}
