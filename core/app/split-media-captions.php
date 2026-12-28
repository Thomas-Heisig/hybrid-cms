<?php
declare(strict_types=1);

const SPLIT_VTT_MAX_BYTES = 131072;
const SPLIT_VTT_MAX_TRACKS = 8;
const SPLIT_VTT_METADATA_KEY = 'native_media_text_tracks';

/** An intentionally narrow, plain-text WebVTT subset; no STYLE/REGION/markup or external URLs. */
function splitVttTimestamp(string $text): int
{
    if(preg_match('/\A(?:(\d{2}):)?([0-5]\d):([0-5]\d)\.(\d{3})\z/D',$text,$m)!==1 || (int)($m[1]??0)>23) throw new InvalidArgumentException('Ungültiger WebVTT-Zeitstempel.');
    return (((int)($m[1]??0)*60+(int)$m[2])*60+(int)$m[3])*1000+(int)$m[4];
}
function splitVttTime(int $ms): string {return sprintf('%02d:%02d:%02d.%03d',intdiv($ms,3600000),intdiv($ms,60000)%60,intdiv($ms,1000)%60,$ms%1000);}
function splitParseVtt(string $raw): array
{
    if(strlen($raw)>SPLIT_VTT_MAX_BYTES || !mb_check_encoding($raw,'UTF-8')) throw new InvalidArgumentException('WebVTT zu groß oder nicht UTF-8.');
    if(str_starts_with($raw,"\xEF\xBB\xBF")) $raw=substr($raw,3);
    $raw=str_replace(["\r\n","\r"],"\n",$raw);
    if(preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$raw)!==0 || !str_starts_with($raw,"WEBVTT\n\n")) throw new InvalidArgumentException('WEBVTT und Leerzeile erforderlich; nur Klartext.');
    $blocks=preg_split('/\n[ \t]*\n+/',trim(substr($raw,8)))?:[];
    if(count($blocks)>2000) throw new InvalidArgumentException('Zu viele WebVTT-Einträge.');
    $cues=[];$last=-1;$canonical="WEBVTT\n\n";
    foreach($blocks as $block){
        $lines=explode("\n",$block);$timing=array_shift($lines);
        if(!str_contains($timing,' --> ')){
            if(preg_match('/\A[a-zA-Z0-9._ -]{1,80}\z/D',$timing)!==1 || preg_match('/\A(?:STYLE|REGION|NOTE)(?:\s|\z)/i',trim($timing))===1) throw new InvalidArgumentException('WebVTT-Block nicht unterstützt.');
            $timing=array_shift($lines)??'';
        }
        if(preg_match('/\A([^ ]+) --> ([^ ]+)\z/D',$timing,$m)!==1) throw new InvalidArgumentException('Nur Zeitstempel ohne Positionierungs- oder Stilcode sind erlaubt.');
        $start=splitVttTimestamp($m[1]);$end=splitVttTimestamp($m[2]);
        $text=trim(implode("\n",$lines));
        if($start<$last || $end<=$start || $text==='' || strlen($text)>4000 || preg_match('/[<>]|-->/',$text)!==0) throw new InvalidArgumentException('WebVTT-Eintrag hat ungültige Zeiten oder Text.');
        $last=$start;$cues[]=['start'=>$start,'end'=>$end,'text'=>$text];
        $canonical.=splitVttTime($start).' --> '.splitVttTime($end)."\n".$text."\n\n";
    }
    if($cues===[] || strlen($canonical)>SPLIT_VTT_MAX_BYTES) throw new InvalidArgumentException('WebVTT enthält keine oder zu viele Texte.');
    return ['vtt'=>$canonical,'cues'=>$cues];
}
function splitCaptionText(mixed $raw,int $limit): string
{
    if(!is_string($raw)||!mb_check_encoding($raw,'UTF-8')||strlen($raw)>$limit||trim($raw)===''||preg_match('/[\x00-\x1F\x7F]/u',$raw)!==0) throw new InvalidArgumentException('Angabe fehlt oder ist ungültig.');
    return trim($raw);
}
function splitCaptionRecord(array $raw): array
{
    if(count($raw)!==8||array_diff(array_keys($raw),['media_id','file_id','kind','language','label','source','vtt','rights_confirmed'])!==[]||($raw['rights_confirmed']??null)!==true
        || !is_string($raw['media_id']??null)||preg_match('/\A[a-f0-9]{32}\z/D',$raw['media_id'])!==1
        || !is_string($raw['file_id']??null)||preg_match('/\A[a-f0-9]{64}\z/D',$raw['file_id'])!==1
        || !in_array($raw['kind']??null,['captions','subtitles','descriptions'],true)
        || !is_string($raw['language']??null)||preg_match('/\A[a-z]{2}(?:-[A-Z]{2})?\z/D',$raw['language'])!==1
        || !is_string($raw['vtt']??null))throw new InvalidArgumentException('Ungültige Textspur.');
    return ['media_id'=>$raw['media_id'],'file_id'=>$raw['file_id'],'kind'=>$raw['kind'],'language'=>$raw['language'],
        'label'=>splitCaptionText($raw['label']??null,120),'source'=>splitCaptionText($raw['source']??null,500),'vtt'=>splitParseVtt($raw['vtt'])['vtt'],'rights_confirmed'=>true];
}
function splitCaptionId(array $track): string {return hash('sha256',implode(':',[$track['media_id'],$track['file_id'],$track['kind'],$track['language']]));}
function splitCaptionMetadata(string $json): array
{
    $obj=json_decode($json,false,64,JSON_THROW_ON_ERROR);
    if(!$obj instanceof stdClass)throw new InvalidArgumentException('Inhaltsmetadaten ungültig.');
    if(!property_exists($obj,SPLIT_VTT_METADATA_KEY))return [];
    $raw=$obj->{SPLIT_VTT_METADATA_KEY};
    if(!is_array($raw)||!array_is_list($raw)||count($raw)>SPLIT_VTT_MAX_TRACKS)throw new InvalidArgumentException('Gespeicherte Textspuren ungültig.');
    $result=[];$bytes=0;
    foreach($raw as $record){if(!$record instanceof stdClass)throw new InvalidArgumentException('Textspur ungültig.');$track=splitCaptionRecord(get_object_vars($record));$id=splitCaptionId($track);$bytes+=strlen($track['vtt']);if(isset($result[$id])||$bytes>524288)throw new InvalidArgumentException('Doppelte oder zu große Textspuren.');$result[$id]=$track;}
    return $result;
}
function splitCaptionMetadataWrite(string $json,array $tracks): string
{
    $obj=json_decode($json,false,64,JSON_THROW_ON_ERROR);
    if(!$obj instanceof stdClass)throw new InvalidArgumentException('Inhaltsmetadaten ungültig.');
    $obj->{SPLIT_VTT_METADATA_KEY}=array_values($tracks);
    $updated=json_encode($obj,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    splitCaptionMetadata($updated);return $updated;
}
/** Caller must provide rights-approved exact current-version attachments. */
function splitCaptionTracksForAttachments(array $tracks,array $attachments): array
{
    $allowed=[];foreach($attachments as $a){if(in_array($a['mime_type']??null,['audio/mpeg','video/mp4'],true))$allowed[($a['media_id']??'').':'.($a['file_id']??'')]=true;}
    return array_filter($tracks,static fn(array $t):bool=>isset($allowed[$t['media_id'].':'.$t['file_id']]));
}
function splitCaptionPublicTracks(PDO $db,string $site,array $page): array
{
    if(!isset($page['version_id'],$page['content_id'])||($page['public_attachments']??[])===[])return [];
    $q=$db->prepare('SELECT metadata_json FROM content_versions WHERE site_id=? AND content_id=? AND version_id=? AND lifecycle=\'published\'');
    $q->execute([$site,$page['content_id'],$page['version_id']]);$meta=$q->fetchColumn();
    if(!is_string($meta))return [];
    try{return splitCaptionTracksForAttachments(splitCaptionMetadata($meta),$page['public_attachments']);}
    catch(InvalidArgumentException|JsonException $error){error_log('Invalid content caption metadata; blocked.');return [];}
}
function splitCaptionTrackUrl(string $slug,string $id,bool $text=false): string
{
    if(preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$slug)!==1||preg_match('/\A[a-f0-9]{64}\z/D',$id)!==1)throw new InvalidArgumentException('Ungültige Textspuradresse.');
    return 'captions.php?seite='.rawurlencode($slug).'&track='.rawurlencode($id).($text?'&format=text':'');
}
function splitCaptionPlayerMarkup(string $slug,array $attachment,array $tracks): array
{
    $native='';$links='';
    foreach(splitCaptionTracksForAttachments($tracks,[$attachment]) as $id=>$t){
        $native.='<track kind="'.h($t['kind']).'" srclang="'.h($t['language']).'" label="'.h($t['label']).'" src="'.h(splitCaptionTrackUrl($slug,$id)).'">';
        $links.='<li><a href="'.h(splitCaptionTrackUrl($slug,$id,true)).'">'.h('Textalternative: '.$t['label'].' ('.$t['language'].')').'</a></li>';
    }
    return [$native,$links===''?'':'<ul class="cms-media-alternatives">'.$links.'</ul>'];
}

/** Existing version metadata + normal publication lifecycle, no duplicate content or media files. */
function splitSaveCaptionDraft(string $contentId,int $expectedVersion,?array $input,?string $deleteId,string $actor): int
{
    if(preg_match('/\A[a-f0-9]{32}\z/D',$contentId)!==1||$expectedVersion<1||$expectedVersion>=2147483647||(($input===null)===($deleteId===null)))throw new InvalidArgumentException('Ungültige Inhaltsfassung oder Aktion.');
    $site=splitSiteConfig()['site_id'];$cms=splitCmsDatabase();splitAssertAdminActor($cms,$site,$actor);$db=splitContentDatabase();$db->beginTransaction();
    try{
        $q=$db->prepare('SELECT v.version_id,v.version_no,v.metadata_json,v.lifecycle FROM content_versions v JOIN content_items i ON i.site_id=v.site_id AND i.content_id=v.content_id AND i.deleted_at IS NULL WHERE v.site_id=? AND v.content_id=? ORDER BY v.version_no DESC LIMIT 1');
        $q->execute([$site,$contentId]);$latest=$q->fetch();$q->closeCursor();
        if(!is_array($latest)||(int)$latest['version_no']!==$expectedVersion||!in_array($latest['lifecycle'],['draft','published'],true))throw new InvalidArgumentException('Inhalt wurde geändert; bitte neu laden.');
        $tracks=splitCaptionMetadata($latest['metadata_json']);
        if($input!==null){$track=splitCaptionRecord($input);$id=splitCaptionId($track);$allowed=splitPublishedMediaUsages($db,$site,$latest['version_id'],true);
            if(splitCaptionTracksForAttachments([$id=>$track],$allowed)===[])throw new InvalidArgumentException('Medium nicht freigegeben oder nicht mit der Fassung verknüpft.');
            $tracks[$id]=$track;
        }else{if(!is_string($deleteId)||!isset($tracks[$deleteId]))throw new InvalidArgumentException('Textspur nicht gefunden.');unset($tracks[$deleteId]);}
        $metadata=splitCaptionMetadataWrite($latest['metadata_json'],$tracks);
        if($metadata===$latest['metadata_json']){$db->commit();return $expectedVersion;}
        $version=bin2hex(random_bytes(16));$number=$expectedVersion+1;$now=gmdate('Y-m-d\TH:i:s\Z');
        $audit=['version_id'=>$version,'version_no'=>$number,'base_version_id'=>$latest['version_id']];
        splitRecordAudit($cms,$site,$actor,'content.caption_change_requested','content',$contentId,$audit,$now);
        $q=$db->prepare('INSERT INTO content_versions (site_id,version_id,content_id,version_no,role_key,template_key,title,slug,summary,language,body_format,body_json,metadata_json,lifecycle,schema_version,created_by,created_at) SELECT site_id,:new,content_id,:number,role_key,template_key,title,slug,summary,language,body_format,body_json,:metadata,\'draft\',schema_version,:actor,:created FROM content_versions WHERE site_id=:site AND version_id=:base AND content_id=:id');
        $q->execute(['new'=>$version,'number'=>$number,'metadata'=>$metadata,'actor'=>$actor,'created'=>$now,'site'=>$site,'base'=>$latest['version_id'],'id'=>$contentId]);
        if($q->rowCount()!==1)throw new RuntimeException('Fassungsanlage fehlgeschlagen.');
        splitCopyContentFieldValues($db,$site,$latest['version_id'],$version);
        splitCopyContentMediaUsagesExactly($db,$site,$contentId,$latest['version_id'],$version);
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    splitRecordAudit($cms,$site,$actor,'content.caption_changed','content',$contentId,$audit,$now);return $number;
}
