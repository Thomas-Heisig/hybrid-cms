<?php
declare(strict_types=1);
require_once __DIR__.'/split-runtime.php';
require_once __DIR__.'/split-site-config.php';
require_once __DIR__.'/split-page-metrics.php';

const SPLIT_GIT_EDITORIAL_MAX_BYTES=1048576;
function splitGitEditorialState(): array {
    $path=splitSiteConfigFile('git-editorial.json');
    if(is_link($path))throw new SplitRuntimeException('Verlinkte Git-Redaktionskonfiguration wird verweigert.');
    if(!file_exists($path))return ['enabled'=>false,'valid'=>true,'revision'=>hash('sha256','absent')];
    $raw=is_file($path)?file_get_contents($path,false,null,0,4097):false;
    if(!is_string($raw)||strlen($raw)>4096)throw new SplitRuntimeException('Git-Redaktionskonfiguration nicht verfügbar.');
    try{$data=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(JsonException){$data=null;}
    $valid=is_array($data)&&count($data)===3&&($data['schema_version']??null)===1&&($data['site_id']??null)===splitSiteConfig()['site_id']&&is_bool($data['enabled']??null);
    return ['enabled'=>$valid&&$data['enabled'],'valid'=>$valid,'revision'=>hash('sha256',$raw)];
}
function splitGitEditorialSet(bool $enabled,string $revision,string $actor):void {
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actor);
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('git-editorial.json'),'git-editorial',static function()use($site,$enabled,$revision):?string{
        $current=splitGitEditorialState();if(!hash_equals($current['revision'],$revision))throw new InvalidArgumentException('Einstellung wurde geändert. Bitte neu laden.');
        if($current['valid']&&$current['enabled']===$enabled)return null;
        return json_encode(['schema_version'=>1,'site_id'=>$site,'enabled'=>$enabled],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    },static function()use($cms,$site,$actor,$enabled):void{splitRecordAudit($cms,$site,$actor,'git_editorial.setting','site',$site,['enabled'=>$enabled],gmdate('Y-m-d\TH:i:s\Z'));});
}
function splitGitEditorialRequireEnabled():void {if(!splitGitEditorialState()['enabled'])throw new InvalidArgumentException('Git-Redaktionsoption ist ausgeschaltet.');}
function splitGitEditorialId(mixed $id):bool{return is_string($id)&&preg_match('/\A[a-f0-9]{32}\z/D',$id)===1;}
function splitGitEditorialPublished(string $id):array {
    if(!splitGitEditorialId($id))throw new InvalidArgumentException('Ungültiger Inhalt.');
    $statement=splitContentDatabase()->prepare("SELECT v.* FROM content_publications p JOIN content_versions v ON v.site_id=p.site_id AND v.content_id=p.content_id AND v.version_id=p.version_id JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL WHERE p.site_id=:site AND p.content_id=:id AND v.lifecycle='published' AND COALESCE(p.published_at,p.scheduled_at)<=:now AND (p.expires_at IS NULL OR p.expires_at>:now) ORDER BY COALESCE(p.published_at,p.scheduled_at) DESC,v.version_no DESC LIMIT 1");
    $statement->execute(['site'=>splitSiteConfig()['site_id'],'id'=>$id,'now'=>gmdate('Y-m-d\TH:i:s\Z')]);$row=$statement->fetch();
    if(!is_array($row)||!splitGitEditorialListed($row))throw new InvalidArgumentException('Nur gelistete, aktuell veröffentlichte Inhalte sind für den Git-Abgleich verfügbar.');return $row;
}
function splitGitEditorialListed(array $row):bool {
    try{$meta=json_decode($row['metadata_json'],true,16,JSON_THROW_ON_ERROR);}catch(Throwable){return false;}
    return is_array($meta)&&empty($meta['public_unlisted']);
}
function splitGitEditorialPortableBody(array $row):bool {
    $body=splitEditableBody($row['body_json']);
    return in_array($row['body_format'],['plain','structured'],true)&&strlen($body)<=200000&&mb_check_encoding($body,'UTF-8')
        && preg_match('~(?:^|\n)\s*:::|!\[|<\/?[a-z!?]|(?:private|admin|preview|media)\.php|(?:^|[/\\\\])private(?:[/\\\\]|$)|\x00~iu',$body)===0;
}
function splitGitEditorialFields(array $row,bool $body):array {
    $fields=['title'=>$row['title'],'summary'=>$row['summary']??''];
    if($body)$fields['body']=splitEditableBody($row['body_json']);return $fields;
}
function splitGitEditorialDigest(array $row,array $fields):string {
    return hash('sha256',json_encode(['content_id'=>$row['content_id'],'version_id'=>$row['version_id'],'language'=>$row['language'],'body_format'=>$row['body_format'],'fields'=>$fields],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}
function splitGitEditorialExport(string $id):array {
    splitGitEditorialRequireEnabled();$row=splitGitEditorialPublished($id);$fields=splitGitEditorialFields($row,splitGitEditorialPortableBody($row));
    return ['schema_version'=>1,'format'=>'hybrid-git-editorial-text','site_id'=>splitSiteConfig()['site_id'],'content_id'=>$id,'base_version_id'=>$row['version_id'],'base_sha256'=>splitGitEditorialDigest($row,$fields),'fields'=>$fields];
}
function splitGitEditorialDecode(string $bytes):array {
    if(strlen($bytes)<1||strlen($bytes)>SPLIT_GIT_EDITORIAL_MAX_BYTES)throw new InvalidArgumentException('JSON-Datei fehlt oder größer als 1 MiB.');
    try{$p=json_decode($bytes,true,12,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('Ungültige JSON-Datei.');}
    if(!is_array($p)||count($p)!==7||array_diff(array_keys($p),['schema_version','format','site_id','content_id','base_version_id','base_sha256','fields'])!==[]||($p['schema_version']??null)!==1||($p['format']??null)!=='hybrid-git-editorial-text'||($p['site_id']??null)!==splitSiteConfig()['site_id']||!splitGitEditorialId($p['content_id']??null)||!splitGitEditorialId($p['base_version_id']??null)||!is_string($p['base_sha256']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$p['base_sha256'])!==1||!is_array($p['fields']??null)||array_diff(array_keys($p['fields']),['title','summary','body'])!==[]||!array_key_exists('title',$p['fields'])||!array_key_exists('summary',$p['fields']))throw new InvalidArgumentException('Datei entspricht nicht dem freigegebenen Git-Textformat dieser Website.');
    foreach($p['fields'] as $key=>$v){$limit=['title'=>180,'summary'=>500,'body'=>200000][$key];if(!is_string($v)||strlen($v)>$limit||!mb_check_encoding($v,'UTF-8')||str_contains($v,"\0"))throw new InvalidArgumentException('Ungültiges Feld: '.$key);}
    if(trim($p['fields']['title'])==='')throw new InvalidArgumentException('Titel darf nicht leer sein.');return $p;
}
/** Read the real previously published baseline, never trust base values from an uploaded file. */
function splitGitEditorialPreview(string $bytes):array {
    splitGitEditorialRequireEnabled();$p=splitGitEditorialDecode($bytes);$public=splitGitEditorialPublished($p['content_id']);
    $database=splitContentDatabase();$site=splitSiteConfig()['site_id'];$now=gmdate('Y-m-d\TH:i:s\Z');
    $q=$database->prepare("SELECT v.* FROM content_publications p JOIN content_versions v ON v.site_id=p.site_id AND v.content_id=p.content_id AND v.version_id=p.version_id WHERE v.site_id=:site AND v.content_id=:content AND v.version_id=:version AND v.lifecycle='published' AND COALESCE(p.published_at,p.scheduled_at)<=:now LIMIT 1");
    $q->execute(['site'=>$site,'content'=>$p['content_id'],'version'=>$p['base_version_id'],'now'=>$now]);$base=$q->fetch();
    if(!is_array($base)||!splitGitEditorialListed($base))throw new InvalidArgumentException('Die frühere öffentliche Git-Basis konnte nicht bestätigt werden. Bitte aktuelle Fassung neu exportieren.');
    $body=splitGitEditorialPortableBody($base);$baseline=splitGitEditorialFields($base,$body);
    if(array_diff_key($baseline,$p['fields'])!==[]||array_diff_key($p['fields'],$baseline)!==[]||!hash_equals(splitGitEditorialDigest($base,$baseline),$p['base_sha256']))throw new InvalidArgumentException('Felder oder SHA-256 der Ausgangsfassung wurden verändert. Bitte neu exportieren.');
    $q=$database->prepare('SELECT v.* FROM content_versions v JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL WHERE v.site_id=:site AND v.content_id=:content ORDER BY v.version_no DESC LIMIT 1');
    $q->execute(['site'=>$site,'content'=>$p['content_id']]);$latest=$q->fetch();
    if(!is_array($latest)||!in_array($latest['lifecycle'],['draft','published'],true))throw new InvalidArgumentException('Der Inhalt ist nicht bearbeitbar.');
    if($body&&($latest['body_format']!==$base['body_format']||!splitGitEditorialPortableBody($latest)))throw new InvalidArgumentException('Der Textmodus wurde geändert oder enthält nicht portable Elemente. Bitte im normalen Editor bearbeiten.');
    if($body){$candidate=$base;$candidate['body_json']=json_encode($p['fields']['body'],JSON_THROW_ON_ERROR);if(!splitGitEditorialPortableBody($candidate))throw new InvalidArgumentException('Git-Text enthält Medien-, Funktions- oder private Verweise. Bitte dafür den normalen Editor verwenden.');}
    $current=splitGitEditorialFields($latest,$body);$diff=[];
    foreach($baseline as $key=>$old){$proposed=$p['fields'][$key];$present=$current[$key];$type=$proposed===$old?'unchanged':($proposed===$present?'already':($present===$old?'change':'conflict'));
        $diff[$key]=['base'=>$old,'current'=>$present,'proposed'=>$proposed,'status'=>$type];}
    return ['id'=>$p['content_id'],'slug'=>$latest['slug'],'version_no'=>(int)$latest['version_no'],'version_id'=>$latest['version_id'],'lifecycle'=>$latest['lifecycle'],'latest'=>$latest,'fields'=>$diff,'digest'=>hash('sha256',$bytes)];
}
function splitGitEditorialApply(string $bytes,int $expectedVersion,string $expectedVersionId,array $selected,bool $conflicts,string $actor):int {
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actor);
    $preview=splitGitEditorialPreview($bytes);if($preview['version_no']!==$expectedVersion||$preview['version_id']!==$expectedVersionId)throw new InvalidArgumentException('Der aktuelle Entwurf wurde inzwischen geändert. Bitte erneut vergleichen.');
    if($selected===[]||count($selected)>3||count(array_filter($selected,'is_string'))!==count($selected)||count(array_unique($selected))!==count($selected))throw new InvalidArgumentException('Mindestens ein geändertes Feld auswählen.');
    $latest=$preview['latest'];$values=splitGitEditorialFields($latest,true);
    foreach($selected as $key){if(!is_string($key)||!isset($preview['fields'][$key]))throw new InvalidArgumentException('Unbekanntes Feld.');$field=$preview['fields'][$key];
        if(!in_array($field['status'],['change','conflict'],true)||($field['status']==='conflict'&&!$conflicts))throw new InvalidArgumentException('Konflikt muss ausdrücklich bestätigt werden.');$values[$key]=$field['proposed'];}
    $new=splitUpdateDraft($preview['id'],$expectedVersion,$values['title'],$latest['slug'],$values['summary'],$values['body'],$actor);
    splitRecordAudit($cms,$site,$actor,'git_editorial.draft_created','content',$preview['id'],['version_no'=>$new,'selected_fields'=>$selected,'package_sha256'=>$preview['digest']],gmdate('Y-m-d\TH:i:s\Z'));
    return $new;
}
