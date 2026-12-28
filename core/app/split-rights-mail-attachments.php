<?php
declare(strict_types=1);
require_once __DIR__.'/split-media-catalog.php';
const SPLIT_RIGHTS_ATTACHMENT_COUNT=3;
const SPLIT_RIGHTS_ATTACHMENT_BYTES=8388608;
const SPLIT_RIGHTS_ATTACHMENT_MIMES=['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];

function splitRightsAttachmentSelection(mixed $selected):array
{
    if(!is_array($selected)||!array_is_list($selected)||count($selected)>SPLIT_RIGHTS_ATTACHMENT_COUNT)throw new InvalidArgumentException('Höchstens drei Bilder als Anhang auswählen.');
    foreach($selected as $id)if(!is_string($id)||preg_match('/\A[a-f0-9]{64}\z/D',$id)!==1)throw new InvalidArgumentException('Ungültige Dateiauswahl.');
    if(count(array_unique($selected))!==count($selected))throw new InvalidArgumentException('Doppelte Dateiauswahl.');
    sort($selected,SORT_STRING);return $selected;
}

/** Exact originals only, current tenant/active group, metadata—not private file bytes. */
function splitRightsAttachmentOptions(PDO $db,string $site,array $entry):array
{
    $result=[];$ids=splitRightsMediaIds($entry);
    foreach(array_chunk($ids,100) as $chunk){
        $q=$db->prepare("SELECT f.file_id,f.media_id,f.storage_key,f.mime_type,f.byte_size,f.checksum,m.title FROM media_files f JOIN media_assets m USING(site_id,media_id) WHERE f.site_id=? AND m.deleted=0 AND m.status='active' AND m.media_type='image' AND f.variant_key='original' AND f.media_id IN (".implode(',',array_fill(0,count($chunk),'?')).")");
        $q->execute([$site,...$chunk]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){
            if(!isset(SPLIT_RIGHTS_ATTACHMENT_MIMES[$r['mime_type']])||$r['byte_size']<1||$r['byte_size']>SPLIT_RIGHTS_ATTACHMENT_BYTES
                ||!preg_match('/\A[a-f0-9]{64}\z/D',$r['file_id'])||!preg_match('/\A[a-f0-9]{64}\z/D',$r['checksum'])
                ||!preg_match('~\A(?:media|uploads)/'.preg_quote($r['media_id'],'~').'/[a-zA-Z0-9_-][a-zA-Z0-9._-]{0,199}\z~D',$r['storage_key']))continue;
            $result[$r['file_id']]=$r;
        }
    }
    return $result;
}

/** Verify selected bytes; caller must use an administrator-gated rights request tied to a single recipient. */
function splitRightsResolveAttachments(PDO $db,string $site,array $entry,mixed $selected,string $root):array
{
    $selected=splitRightsAttachmentSelection($selected);
    if($selected===[])return ['manifest'=>[],'files'=>[]];
    $options=splitRightsAttachmentOptions($db,$site,$entry);$total=0;$manifest=[];$files=[];
    foreach($selected as $id){
        $r=$options[$id]??null;
        if(!is_array($r))throw new InvalidArgumentException('Datei ist kein zulässiges Original dieser Medienakte.');
        $total+=(int)$r['byte_size'];if($total>SPLIT_RIGHTS_ATTACHMENT_BYTES)throw new InvalidArgumentException('Anhänge dürfen zusammen höchstens 8 MiB groß sein.');
        $bytes=splitReadVerifiedMediaFile($root,['path'=>$r['storage_key'],'mime_type'=>$r['mime_type'],'byte_size'=>(int)$r['byte_size'],'sha256'=>$r['checksum']]);
        $name='bild-'.$r['media_id'].'.'.SPLIT_RIGHTS_ATTACHMENT_MIMES[$r['mime_type']];
        $row=['file_id'=>$id,'media_id'=>$r['media_id'],'title'=>(string)($r['title']??$name),'filename'=>$name,'mime_type'=>$r['mime_type'],'byte_size'=>strlen($bytes),'sha256'=>$r['checksum']];
        $manifest[]=$row;$files[]=$row+['bytes'=>$bytes];
    }
    return ['manifest'=>$manifest,'files'=>$files];
}

/** No file names from user input in MIME headers. All body parts use base64 and CRLF. */
function splitMailMime(array $draft):array
{
    $body=splitMailText($draft['body'],20000);$body=preg_replace("/\r\n|\r|\n/","\r\n",$body)??$body;
    $files=$draft['attachments_payload']??[];$manifest=$draft['attachments']??[];
    if($files===[]&&$manifest===[]&&($draft['kind']??'')==='message'&&($draft['format']??'plain')==='paper'){
        require_once __DIR__.'/split-mail-signature.php';$boundary='cms-alt-'.bin2hex(random_bytes(24));
        $html=splitMailPaperHtml($draft);
        $data="--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($body),76,"\r\n")
            ."--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($html),76,"\r\n")."--$boundary--\r\n";
        return ['headers'=>['MIME-Version'=>'1.0','Content-Type'=>'multipart/alternative; boundary="'.$boundary.'"'],'body'=>$data];
    }
    if($files===[]&&$manifest===[])return ['headers'=>['MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64'],'body'=>chunk_split(base64_encode($body),76,"\r\n")];
    if(!is_array($files)||!array_is_list($files)||count($files)!==count($manifest)||count($files)>SPLIT_RIGHTS_ATTACHMENT_COUNT||($draft['kind']??'')!=='request')throw new InvalidArgumentException('Ungültiger Anhang.');
    $boundary='cms-'.bin2hex(random_bytes(24));$data="--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($body),76,"\r\n");$total=0;
    foreach($files as $i=>$file){
        $bytes=$file['bytes']??null;$meta=$file;unset($meta['bytes']);
        if($meta!==$manifest[$i]||!is_string($bytes)||!isset(SPLIT_RIGHTS_ATTACHMENT_MIMES[$meta['mime_type']])
            ||!preg_match('/\Abild-[a-f0-9]{32}\.(jpg|png|gif|webp)\z/D',$meta['filename'])
            ||strlen($bytes)!==$meta['byte_size']||!hash_equals($meta['sha256'],hash('sha256',$bytes))
            ||(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$meta['mime_type'])throw new InvalidArgumentException('Anhang stimmt nicht mit der Vorschau überein.');
        $total+=strlen($bytes);if($total>SPLIT_RIGHTS_ATTACHMENT_BYTES)throw new InvalidArgumentException('Anhänge zu groß.');
        $data.="--$boundary\r\nContent-Type: ".$meta['mime_type']."\r\nContent-Disposition: attachment; filename=\"".$meta['filename']."\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($bytes),76,"\r\n");
    }
    $data.="--$boundary--\r\n";
    return ['headers'=>['MIME-Version'=>'1.0','Content-Type'=>'multipart/mixed; boundary="'.$boundary.'"'],'body'=>$data];
}