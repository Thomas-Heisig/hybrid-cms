<?php
declare(strict_types=1);
require_once __DIR__.'/split-compatibility-presentation.php';

/** An operator-pinned tool is only a link to a reviewed original page/anchor and scripts.
 * It is not a formula, executable CMS input, arbitrary URL or a second content database. */
function splitAuditedCalculatorCatalog():array {
    static $catalog=null;if($catalog!==null)return $catalog;
    $manifest=splitCompatibilityManifest();$raw=$manifest['audited_tools']??[];
    if(!is_array($raw)||count($raw)>32)throw new SplitRuntimeException('Ungültiger geprüfter Werkzeugkatalog.');
    $items=[];$documents=[];$checkedScripts=[];
    foreach($raw as $id=>$item){
        if(!is_string($id)||preg_match('/\A[a-z][a-z0-9-]{0,47}\z/D',$id)!==1||!is_array($item)||array_diff(array_keys($item),['title','description','page','anchor','kind','scripts'])!==[]||!is_string($item['title']??null)||trim($item['title'])===''||mb_strlen($item['title'],'UTF-8')>120||!is_string($item['description']??null)||mb_strlen($item['description'],'UTF-8')>500||!is_string($item['page']??null)||!isset($manifest['pages'][$item['page']])||!is_string($item['anchor']??null)||preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,99}\z/D',$item['anchor'])!==1||!in_array($item['kind']??null,['calculator','visualization'],true)||!is_array($item['scripts']??null)||!array_is_list($item['scripts'])||$item['scripts']===[]||count($item['scripts'])>8||preg_match('/[\x00-\x1f\x7f]/',$item['title'].$item['description']))throw new SplitRuntimeException('Ungültiger Werkzeugeintrag.');
        $page=$item['page'];$record=$manifest['pages'][$page];
        if(!isset($documents[$page])){$source=splitCompatibilityResource($record,1048576);splitCompatibilityValidateTemplate($source,$record['slots']);$documents[$page]=splitCompatibilityDocument($source);}
        $document=$documents[$page];$xpath=new DOMXPath($document);$targets=$xpath->query("//main//*[@id='".$item['anchor']."']");$target=$targets->item(0);
        if($targets->length!==1||!$target instanceof DOMElement||($item['kind']==='calculator'&&$target->tagName!=='form'&&$target->getElementsByTagName('form')->length===0))throw new SplitRuntimeException('Der geprüfte Werkzeugabschnitt ist nicht eindeutig vorhanden.');
        $seen=[];foreach($item['scripts'] as $script){
            if(!is_string($script)||!preg_match('/\A[a-zA-Z0-9_-]+\.js\z/D',$script)||isset($seen[$script])||!isset($manifest['assets'][$script])||$xpath->query("//script[@src='".$script."']")->length!==1)throw new SplitRuntimeException('Geprüftes Werkzeugskript fehlt.');
            $seen[$script]=true;
            if(!isset($checkedScripts[$script])){splitCompatibilityResource($manifest['assets'][$script],1048576);$checkedScripts[$script]=true;}
        }
        $items[$id]=$item+['id'=>$id,'content_id'=>$record['content_id'],'href'=>$page.'#'.$item['anchor']];
    }
    return $catalog=$items;
}
function splitAuditedCalculatorSettings(array $catalog):array {
    $path=splitSiteConfigFile('audited-calculators.json');$site=splitSiteConfig()['site_id'];
    if(is_link($path))throw new SplitRuntimeException('Verlinkte Werkzeugeinstellungen.');
    if(!file_exists($path))return ['schema_version'=>1,'site_id'=>$site,'hidden'=>[]];
    $bytes=is_file($path)?file_get_contents($path,false,null,0,8193):false;
    if(!is_string($bytes)||strlen($bytes)>8192)throw new SplitRuntimeException('Ungültige Werkzeugeinstellungen.');
    $state=json_decode($bytes,true,8,JSON_THROW_ON_ERROR);
    if(!is_array($state)||count($state)!==3||($state['schema_version']??null)!==1||($state['site_id']??null)!==$site||!is_array($state['hidden']??null)||!array_is_list($state['hidden'])||count($state['hidden'])>32)throw new SplitRuntimeException('Ungültige Werkzeugeinstellungen.');
    foreach($state['hidden'] as $id)if(!is_string($id)||preg_match('/\A[a-z][a-z0-9-]{0,47}\z/D',$id)!==1)throw new SplitRuntimeException('Ungültige Werkzeugkennung.');
    return $state;
}
function splitAuditedCalculatorRevision(array $catalog,array $settings):string {
    return hash('sha256',json_encode([$catalog,$settings],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
/** Only destinations with a current, listed public version are advertised. */
function splitPublicAuditedCalculatorTools(?array $catalog=null,?array $settings=null):array {
    try{$catalog??=splitAuditedCalculatorCatalog();if($catalog===[])return [];$settings??=splitAuditedCalculatorSettings($catalog);}
    catch(SplitRuntimeException|JsonException $error){error_log('Geprüfte Werkzeuge nicht verfügbar: '.$error->getMessage());return [];}
    $ids=array_values(array_unique(array_column($catalog,'content_id')));$published=array_fill_keys(array_column(splitPublishedPages(contentIds:$ids),'content_id'),true);
    return array_filter($catalog,static fn(array $tool):bool=>isset($published[$tool['content_id']])&&!in_array($tool['id'],$settings['hidden'],true));
}
function splitSaveAuditedCalculatorSettings(array $visible,string $expected,string $actor):void {
    $catalog=splitAuditedCalculatorCatalog();if($catalog===[]||!array_is_list($visible)||count($visible)>32||preg_match('/\A[a-f0-9]{64}\z/D',$expected)!==1)throw new InvalidArgumentException('Ungültige Werkzeugauswahl.');
    foreach($visible as $id)if(!is_string($id)||!isset($catalog[$id]))throw new InvalidArgumentException('Unbekannter geprüfter Werkzeugbezug.');
    if(count(array_unique($visible))!==count($visible))throw new InvalidArgumentException('Doppelte Werkzeugauswahl.');
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actor);
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('audited-calculators.json'),'audited-calculators',static function()use($catalog,$visible,$expected,$cms,$site,$actor):?string {
        $current=splitAuditedCalculatorSettings($catalog);if(!hash_equals(splitAuditedCalculatorRevision($catalog,$current),$expected))throw new InvalidArgumentException('Der Werkzeugkatalog wurde geändert. Bitte neu laden.');
        // Keep unknown historical IDs hidden if an operator temporarily removes their registered item.
        $hidden=array_values(array_unique(array_merge(array_values(array_diff($current['hidden'],array_keys($catalog))),array_values(array_diff(array_keys($catalog),$visible)))));sort($hidden,SORT_STRING);
        if($current['hidden']===$hidden)return null;$current['hidden']=$hidden;
        splitRecordAudit($cms,$site,$actor,'audited_calculators.change_requested','site',$site,['hidden'=>$hidden],gmdate('Y-m-d\TH:i:s\Z'));
        return json_encode($current,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    },static function()use($cms,$site,$actor):void {splitRecordAudit($cms,$site,$actor,'audited_calculators.changed','site',$site,[],gmdate('Y-m-d\TH:i:s\Z'));});
}
