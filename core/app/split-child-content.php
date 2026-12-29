<?php
declare(strict_types=1);

/** Versioned, opt-in inheritance of presentation and public topic associations only. */
const SPLIT_CHILD_ARTICLE_KEY = 'native_child_article';
const SPLIT_CHILD_ARTICLE_MAX_DEPTH = 16;

function splitChildArticleEligible(string $role): bool
{
    return in_array($role, ['page','post','chapter','project'], true);
}

/** Returns null for a missing rule; rejects corrupt/new unsupported rules for editing. */
function splitChildArticleRule(string $metadata): ?array
{
    $decoded=json_decode($metadata,false,64,JSON_THROW_ON_ERROR);
    if (!$decoded instanceof stdClass) throw new InvalidArgumentException('Inhaltsmetadaten sind nicht verlustfrei bearbeitbar.');
    if (!property_exists($decoded,SPLIT_CHILD_ARTICLE_KEY)) return null;
    $rule=$decoded->{SPLIT_CHILD_ARTICLE_KEY};
    if (!$rule instanceof stdClass || count(get_object_vars($rule))!==3
        || !is_string($rule->parent_content_id??null) || preg_match('/\A[a-f0-9]{32}\z/D',$rule->parent_content_id)!==1
        || !is_bool($rule->inherit_layout??null) || !is_bool($rule->inherit_topics??null)) {
        throw new InvalidArgumentException('Ungültige Vererbungsangaben. Bitte ausdrücklich neu setzen oder entfernen.');
    }
    return ['parent_content_id'=>$rule->parent_content_id,'inherit_layout'=>$rule->inherit_layout,'inherit_topics'=>$rule->inherit_topics];
}

/** Public projections never expose unsupported or malformed rules. */
function splitChildArticlePublicRule(string $metadata): ?array
{
    try {return splitChildArticleRule($metadata);} catch (InvalidArgumentException|JsonException) {return null;}
}

function splitChildArticleInput(mixed $input): ?array
{
    if (!is_array($input) || count($input)!==3 || array_diff(array_keys($input),['parent_content_id','inherit_layout','inherit_topics'])!==[]
        || !is_string($input['parent_content_id']??null) || !in_array($input['inherit_layout']??null,['0','1'],true)
        || !in_array($input['inherit_topics']??null,['0','1'],true)) throw new InvalidArgumentException('Ungültige Kindartikel-Auswahl.');
    if ($input['parent_content_id']==='') return null;
    if (preg_match('/\A[a-f0-9]{32}\z/D',$input['parent_content_id'])!==1) throw new InvalidArgumentException('Ungültige Hauptartikelkennung.');
    return ['parent_content_id'=>$input['parent_content_id'],'inherit_layout'=>$input['inherit_layout']==='1','inherit_topics'=>$input['inherit_topics']==='1'];
}

function splitChildArticleMetadata(string $metadata, ?array $rule): string
{
    $decoded=json_decode($metadata,false,64,JSON_THROW_ON_ERROR);
    if (!$decoded instanceof stdClass) throw new InvalidArgumentException('Inhaltsmetadaten sind nicht verlustfrei bearbeitbar.');
    try {if (splitChildArticleRule($metadata)===$rule) return $metadata;} catch (InvalidArgumentException|JsonException) {}
    if ($rule===null) unset($decoded->{SPLIT_CHILD_ARTICLE_KEY});
    else $decoded->{SPLIT_CHILD_ARTICLE_KEY}=(object)$rule;
    return json_encode($decoded,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}

function splitChildArticleLatest(PDO $db,string $site,string $id): ?array
{
    $query=$db->prepare('SELECT v.content_id,v.title,v.slug,v.role_key,v.language,v.lifecycle,v.metadata_json FROM content_versions v '
        .'JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL '
        .'WHERE v.site_id=:site AND v.content_id=:id ORDER BY v.version_no DESC LIMIT 1');
    $query->execute(['site'=>$site,'id'=>$id]);$row=$query->fetch(PDO::FETCH_ASSOC);$query->closeCursor();
    return is_array($row) && in_array($row['lifecycle'],['draft','published'],true) ? $row : null;
}

/** Current publication AND pending schedules AND latest draft: conservatively reject cycles before any of these can activate. */
function splitChildArticleGraphRules(PDO $db,string $site,string $id,string $now): array
{
    $query=$db->prepare('SELECT v.metadata_json,v.role_key FROM content_versions v '
        .'JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL '
        .'WHERE v.site_id=:site AND v.content_id=:id AND ( '
        ."(v.lifecycle IN ('draft','published') AND v.version_no=(SELECT max(x.version_no) FROM content_versions x WHERE x.site_id=v.site_id AND x.content_id=v.content_id)) "
        ."OR (v.lifecycle='published' AND v.version_id=(SELECT p.version_id FROM content_publications p JOIN content_versions pv ON pv.site_id=p.site_id AND pv.content_id=p.content_id AND pv.version_id=p.version_id "
        ."WHERE p.site_id=v.site_id AND p.content_id=v.content_id AND pv.lifecycle='published' AND COALESCE(p.published_at,p.scheduled_at)<=:now AND (p.expires_at IS NULL OR p.expires_at>:expiry) "
        .'ORDER BY COALESCE(p.published_at,p.scheduled_at) DESC,pv.version_no DESC LIMIT 1)) '
        ."OR (v.lifecycle='published' AND EXISTS (SELECT 1 FROM content_publications p WHERE p.site_id=v.site_id AND p.content_id=v.content_id AND p.version_id=v.version_id AND p.published_at IS NULL AND p.scheduled_at>:future AND (p.expires_at IS NULL OR p.expires_at>p.scheduled_at))))");
    $query->execute(['site'=>$site,'id'=>$id,'now'=>$now,'expiry'=>$now,'future'=>$now]);$rows=$query->fetchAll(PDO::FETCH_ASSOC);$query->closeCursor();
    $parents=[];
    foreach($rows as $row){if (!splitChildArticleEligible($row['role_key'])) continue;$rule=splitChildArticlePublicRule($row['metadata_json']);if($rule!==null)$parents[$rule['parent_content_id']]=true;}
    return array_keys($parents);
}

function splitChildArticleAssertAcyclic(PDO $db,string $site,string $child,string $parent):void
{
    $now=gmdate('Y-m-d\TH:i:s\Z');$memo=[];$visits=0;
    $visit=static function(string $id,array $path,int $depth) use(&$visit,&$memo,&$visits,$db,$site,$child,$now):void {
        if($id===$child || isset($path[$id]))throw new InvalidArgumentException('Ein Kindartikel darf nicht sein eigener Vorfahr sein.');
        if($depth>SPLIT_CHILD_ARTICLE_MAX_DEPTH || ++$visits>2048)throw new InvalidArgumentException('Die Vererbungskette ist zu lang oder zu komplex.');
        $path[$id]=true;
        $memo[$id]??=splitChildArticleGraphRules($db,$site,$id,$now);
        foreach($memo[$id] as $ancestor)$visit($ancestor,$path,$depth+1);
    };
    $visit($parent,[],1);
}

/** A new/changed link requires an existing active same-site eligible parent. Later withdrawal is a safe fallback, not deletion. */
function splitChildArticleAssertLink(PDO $db,string $site,string $child,string $role,string $language,?array $rule,bool $selection): ?array
{
    if ($rule===null) return null;
    if (!splitChildArticleEligible($role)) {
        if ($selection) throw new InvalidArgumentException('Kindartikel sind für Seiten, Beiträge, Kapitel und Projekte verfügbar.');
        return null;
    }
    if ($child===$rule['parent_content_id']) throw new InvalidArgumentException('Ein Artikel kann nicht sein eigener Hauptartikel sein.');
    $parent=splitChildArticleLatest($db,$site,$rule['parent_content_id']);
    if ($selection && ($parent===null || !splitChildArticleEligible($parent['role_key']) || preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D',$parent['language'])!==1 || ($language!=='' && $parent['language']!==$language))) {
        throw new InvalidArgumentException('Der Hauptartikel muss aktuell bearbeitbar sein und dieselbe Sprache haben.');
    }
    splitChildArticleAssertAcyclic($db,$site,$child,$rule['parent_content_id']);
    return $parent;
}

function splitSaveChildArticleDraft(string $id,int $expected,mixed $input,string $actor):int
{
    $rule=splitChildArticleInput($input);
    return splitSaveContentMetadataDraft($id,$expected,$actor,static function(string $metadata)use($id,$rule):string{
        $db=splitContentDatabase();$site=splitSiteConfig()['site_id'];$current=splitChildArticleLatest($db,$site,$id);
        if($current===null)throw new InvalidArgumentException('Artikel nicht verfügbar.');
        // A no-op remains a no-op, even when the previous parent is temporarily unavailable.
        $previous=null;
        try { $previous=splitChildArticleRule($metadata);if ($previous===$rule) return $metadata; } catch(InvalidArgumentException|JsonException) {}
        // Flags on an existing dormant association may still be changed without recreating the parent.
        $selection=$rule!==null && ($previous['parent_content_id']??null)!==$rule['parent_content_id'];
        splitChildArticleAssertLink($db,$site,$id,$current['role_key'],$current['language'],$rule,$selection);
        return splitChildArticleMetadata($metadata,$rule);
    },'content.child_article_change_requested','content.child_article_changed');
}

function splitChildArticleOwnLayout(string $metadata):string
{
    $rule=splitChildArticlePublicRule($metadata);
    if($rule===null||!$rule['inherit_layout'])return $metadata;
    $rule['inherit_layout']=false;return splitChildArticleMetadata($metadata,$rule);
}

/** One prepared statement with a request-local cache, available only for currently listed public versions. */
function splitChildArticlePublicLookup(PDO $db,string $site,string $now): Closure
{
    $query=null;$cache=[];
    return static function(string $id)use($db,$site,$now,&$query,&$cache):?array {
        if(array_key_exists($id,$cache))return $cache[$id];
        if(preg_match('/\A[a-f0-9]{32}\z/D',$id)!==1)return null;
        $query??=$db->prepare('SELECT v.content_id,v.role_key,v.title,v.slug,v.language,v.metadata_json,COALESCE(p.published_at,p.scheduled_at) AS active_at FROM content_publications p '
            .'JOIN content_versions v ON v.site_id=p.site_id AND v.content_id=p.content_id AND v.version_id=p.version_id '
            .'JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL '
            ."WHERE p.site_id=:site AND p.content_id=:id AND v.lifecycle='published' AND COALESCE(p.published_at,p.scheduled_at)<=:now AND (p.expires_at IS NULL OR p.expires_at>:expiry) "
            .'ORDER BY COALESCE(p.published_at,p.scheduled_at) DESC,v.version_no DESC LIMIT 1');
        $query->execute(['site'=>$site,'id'=>$id,'now'=>$now,'expiry'=>$now]);$row=$query->fetch(PDO::FETCH_ASSOC);$query->closeCursor();
        if(!is_array($row))return $cache[$id]=null;
        try{$metadata=json_decode($row['metadata_json'],false,64,JSON_THROW_ON_ERROR);}catch(JsonException){return $cache[$id]=null;}
        if(!$metadata instanceof stdClass || ($metadata->public_unlisted??false)===true || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$row['slug'])!==1)return $cache[$id]=null;
        return $cache[$id]=$row;
    };
}

/** Resolves only published ancestor layout flags/topic IDs, never intro/body/field/media or draft content. */
function splitChildArticleProjection(PDO $db,string $site,string $id,string $role,string $language,string $metadata,?array $ownLayout,array $ownTopics,?Closure $lookup=null):array
{
    $base=['layout'=>$ownLayout,'topics'=>$ownTopics,'parent'=>null,'modified_at'=>null];
    if(!splitChildArticleEligible($role)||splitChildArticlePublicRule($metadata)===null)return $base;
    $lookup??=splitChildArticlePublicLookup($db,$site,gmdate('Y-m-d\TH:i:s\Z'));
    $walk=static function(string $current,string $currentRole,string $currentLanguage,string $currentMetadata,?array $layout,array $topics,array $path,int $depth)
        use(&$walk,$lookup,$db,$site):array {
        $result=['layout'=>$layout,'topics'=>$topics,'parent'=>null,'modified_at'=>null];
        $rule=splitChildArticlePublicRule($currentMetadata);
        if($rule===null||!splitChildArticleEligible($currentRole))return $result;
        if($depth>=SPLIT_CHILD_ARTICLE_MAX_DEPTH||isset($path[$current]))throw new DomainException('Invalid child hierarchy');
        $path[$current]=true;
        if(isset($path[$rule['parent_content_id']]))throw new DomainException('Invalid child hierarchy');
        $parent=$lookup($rule['parent_content_id']);
        if($parent===null||!splitChildArticleEligible($parent['role_key'])||$parent['language']!==$currentLanguage)return $result;
        $parentLayout=splitContentLayoutPublic($parent['metadata_json']);
        $parentTopics=$rule['inherit_topics'] ? splitContentTopicIds($db,$site,$parent['content_id'],$parent['metadata_json']) : [];
        $inherited=$walk($parent['content_id'],$parent['role_key'],$parent['language'],$parent['metadata_json'],$parentLayout,$parentTopics,$path,$depth+1);
        $result['parent']=array_intersect_key($parent,array_flip(['content_id','title','slug','language']));
        $result['modified_at']=$parent['active_at'];
        if(is_string($inherited['modified_at'])&&strcmp($inherited['modified_at'],$result['modified_at'])>0)$result['modified_at']=$inherited['modified_at'];
        if($rule['inherit_layout']&&is_array($inherited['layout'])){
            $result['layout']=$inherited['layout'];
            // Text belongs to the individual child, even if the parent contains a layout-specific intro.
            $result['layout']['intro']=$layout['intro']??'';
        }
        if($rule['inherit_topics']){
            $seen=array_fill_keys($topics,true);
            foreach($inherited['topics'] as $topicId){
                if(count($topics)>=100)break;
                if($topicId===$current||isset($seen[$topicId]))continue;
                $topic=$lookup($topicId);
                if($topic===null||$topic['role_key']!=='topic'||$topic['language']!==$currentLanguage)continue;
                $seen[$topicId]=true;$topics[]=$topicId;
            }
            $result['topics']=$topics;
        }
        return $result;
    };
    try{return $walk($id,$role,$language,$metadata,$ownLayout,$ownTopics,[],0);}
    catch(DomainException|InvalidArgumentException|JsonException|SplitRuntimeException){return $base;}
}

function splitChildArticleChoiceFields(string $prefix,?array $rule,?PDO $db=null,?string $site=null,?string $exclude=null,?string $language=null):string
{
    $parent=$rule['parent_content_id']??'';$layout=$rule['inherit_layout']??false;$topics=$rule['inherit_topics']??false;
    $html='<label for="'.h($prefix).'-parent">Hauptartikel (Kennung; leer = ohne Zuordnung)</label><input id="'.h($prefix).'-parent" name="child_article[parent_content_id]" maxlength="32" pattern="[a-f0-9]{32}" value="'.h($parent).'"';
    if($db!==null&&$site!==null){
        $html.=' list="'.h($prefix).'-parents"';
        $query=$db->prepare("SELECT v.content_id,v.title,v.slug FROM content_versions v JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL WHERE v.site_id=:site AND v.content_id<>:exclude AND v.language=:language AND v.role_key IN ('page','post','chapter','project') AND v.lifecycle IN ('draft','published') AND v.version_no=(SELECT max(x.version_no) FROM content_versions x WHERE x.site_id=v.site_id AND x.content_id=v.content_id) ORDER BY v.title COLLATE NOCASE,v.content_id LIMIT 500");
        $query->execute(['site'=>$site,'exclude'=>$exclude,'language'=>$language]);$html.='><datalist id="'.h($prefix).'-parents">';
        foreach($query->fetchAll(PDO::FETCH_ASSOC) as $row)$html.='<option value="'.h($row['content_id']).'">'.h($row['title'].' · '.$row['slug']).'</option>';
        $html.='</datalist><p>Vorschläge zeigen bis zu 500 Artikel. Eine weitere Kennung lässt sich aus der Editoradresse des Hauptartikels übernehmen.</p>';
    }else $html.='>';
    $html.='<label for="'.h($prefix).'-layout">Seitendarstellung</label><select id="'.h($prefix).'-layout" name="child_article[inherit_layout]"><option value="0"'.(!$layout?' selected':'').'>Eigene Darstellung</option><option value="1"'.($layout?' selected':'').'>Vom Hauptartikel übernehmen (ohne Text)</option></select>'
        .'<label for="'.h($prefix).'-topics">Themen</label><select id="'.h($prefix).'-topics" name="child_article[inherit_topics]"><option value="0"'.(!$topics?' selected':'').'>Nur eigene Themen</option><option value="1"'.($topics?' selected':'').'>Eigene und öffentlich geerbte Themen</option></select>';
    return $html;
}

function splitChildArticleForm(PDO $db,string $site,array $editing,bool $open=false):string
{
    try {$rule=splitChildArticleRule($editing['metadata_json']);$invalid=false;}catch(InvalidArgumentException|JsonException){$rule=null;$invalid=true;}
    if(!splitChildArticleEligible($editing['role_key'])&&$rule===null&&!$invalid)return '';
    $html='<details id="child-article"'.($open?' open':'').'><summary>Haupt- und Kindartikel</summary>'
        .($open?'<p role="status">Zuordnung gespeichert bzw. unverändert. Veröffentlichung erfolgt separat.</p>':'')
        .($invalid?'<p role="alert">Die bisherige Zuordnung ist ungültig. Sie kann hier ausdrücklich neu gewählt oder entfernt werden.</p>':'')
        .'<p>Jeder Kindartikel behält eigenen Titel, Kurztext, Inhalt, Einleitung, Medien, Quellen und Fassung. Nur ausdrücklich gewählte Darstellungsoptionen und veröffentlichte Themen werden vererbt. Nicht gelistete, unveröffentlichte oder anderssprachige Hauptartikel liefern nichts.</p>';
    if(splitChildArticleEligible($editing['role_key']))$html.='<p><a href="admin.php?kind-von='.rawurlencode($editing['content_id']).'#neuer-entwurf">Neuen Kindartikel zu diesem Artikel anlegen</a></p>';
    if($rule!==null){$parent=splitChildArticleLatest($db,$site,$rule['parent_content_id']);$html.=$parent!==null?'<p>Gespeicherte Zuordnung: <a href="admin.php?bearbeiten='.rawurlencode($parent['content_id']).'">'.h($parent['title']).'</a></p>':'<p>Gespeicherter Hauptartikel nicht verfügbar; eigene Angaben bleiben erhalten.</p>';}
    $html.='<form method="post" action="admin.php?bearbeiten='.rawurlencode($editing['content_id']).'#child-article" data-confirm="Zuerst ungespeicherte Texteingaben sichern. Zuordnung als Entwurf speichern?">'
        .'<input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="action" value="save-child-article"><input type="hidden" name="content_id" value="'.h($editing['content_id']).'"><input type="hidden" name="version_no" value="'.(int)$editing['version_no'].'">'
        .splitChildArticleChoiceFields('edit-child',$rule,$db,$site,$editing['content_id'],$editing['language']).'<button>Zuordnung als Entwurf speichern</button></form></details>';
    return $html;
}

function splitRenderChildArticleNavigation(array $page,array $listedPages):string
{
    $parent=$page['parent_article']??null;
    $children=array_values(array_filter($listedPages,static fn(array $item):bool=>($item['parent_article']['content_id']??null)===$page['content_id']&&empty($item['public_unlisted'])));
    if(!is_array($parent)&&$children===[])return '';
    $link=static fn(array $item):string=>'<a href="index.php?seite='.rawurlencode($item['slug']).'&amp;sprache='.rawurlencode($item['language']).'">'.h($item['title']).'</a>';
    $html='<nav class="content-family" aria-label="Haupt- und Kindartikel">';
    if(is_array($parent))$html.='<p>Hauptartikel: '.$link($parent).'</p>';
    if($children!==[]){usort($children,static fn(array $a,array $b):int=>[$a['title'],$a['content_id']]<=>[$b['title'],$b['content_id']]);$html.='<h2>Kindartikel</h2><ul>';foreach($children as $child)$html.='<li>'.$link($child).'</li>';$html.='</ul>';}
    return $html.'</nav>';
}
