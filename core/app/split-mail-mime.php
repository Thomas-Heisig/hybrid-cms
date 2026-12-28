<?php
declare(strict_types=1);

const SPLIT_MAIL_MIME_RAW_LIMIT = 16777216;
const SPLIT_MAIL_MIME_PART_LIMIT = 128;
const SPLIT_MAIL_MIME_WORK_LIMIT = 67108864;
const SPLIT_MAIL_MIME_DEPTH_LIMIT = 10;
const SPLIT_MAIL_MIME_TEXT_LIMIT = 500000;
const SPLIT_MAIL_MIME_ATTACHMENT_LIMIT = 10485760;

function splitMailMimeUtf8(string $bytes, string $charset = 'UTF-8'): string
{
    $charset = trim($charset, " \t\"'");
    if ($charset !== '' && !in_array(strtolower($charset), ['utf-8','utf8','us-ascii','ascii'], true)) {
        try { $bytes = mb_convert_encoding($bytes, 'UTF-8', $charset); } catch (ValueError) { /* scrub unknown charset */ }
    }
    $bytes = mb_scrub($bytes, 'UTF-8');
    return preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $bytes) ?? '';
}
function splitMailMimeHeaderText(string $value): string
{
    if (str_contains($value, '=?') && function_exists('iconv_mime_decode')) {
        $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if (is_string($decoded)) $value = $decoded;
    }
    return trim(str_replace(["\r","\n"], ' ', splitMailMimeUtf8($value)));
}
/** Split only the header, never normalize binary MIME body bytes. */
function splitMailMimeEntity(string $raw): array
{
    if (preg_match('/\r?\n\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE) !== 1 || $m[0][1] > 65536) {
        throw new InvalidArgumentException('E-Mail-Kopf fehlt oder überschreitet das Limit.');
    }
    $header = substr($raw,0,$m[0][1]); $body=substr($raw,$m[0][1]+strlen($m[0][0]));
    $header=preg_replace('/\r?\n[ \t]+/',' ',$header) ?? '';
    $headers=[];
    foreach(preg_split('/\r?\n/',$header) ?: [] as $line) {
        if (strlen($line)>16384 || preg_match('/\A([!-9;-~]+):[ \t]*(.*)\z/D',$line,$lineParts)!==1) continue;
        $key=strtolower($lineParts[1]);
        // First header only for security-sensitive MIME selectors; duplicate content headers are ambiguous.
        if (isset($headers[$key]) && in_array($key,['content-type','content-transfer-encoding','content-disposition'],true)) {
            throw new InvalidArgumentException('Mehrdeutige MIME-Kopfdaten.');
        }
        if (!isset($headers[$key])) $headers[$key]=$lineParts[2];
    }
    return [$headers,$body];
}
function splitMailMimeParameters(string $header, string $fallback): array
{
    $type=strtolower(trim(explode(';',$header,2)[0]));
    if ($type==='') $type=$fallback;
    $params=[];
    preg_match_all('/;\s*([a-zA-Z0-9_.*-]+)\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]*))/', $header,$matches,PREG_SET_ORDER);
    foreach($matches as $match) {
        $key=strtolower($match[1]);
        $value=($match[2]??'')!=='' ? (preg_replace('/\\\\(.)/s','$1',$match[2])??'') : ($match[3]??'');
        if(!isset($params[$key]))$params[$key]=$value;
    }
    return [$type,$params];
}
function splitMailMimeParam(array $params, string $key): string
{
    $value=$params[$key]??''; $encoded=$params[$key.'*']??null;
    if ($encoded===null) {
        $joined=''; $encodedFirst=false;
        for($i=0;$i<32;$i++){
            $segment=$params[$key.'*'.$i.'*']??$params[$key.'*'.$i]??null;
            if($segment===null)break;
            if($i===0)$encodedFirst=isset($params[$key.'*0*']);
            $joined.=$segment;
        }
        if($joined!==''){if($encodedFirst)$encoded=$joined;else $value=$joined;}
    }
    if (is_string($encoded)) {
        if (preg_match("/\A([^']*)'[^']*'(.*)\z/sD",$encoded,$parts)===1) return splitMailMimeUtf8(rawurldecode($parts[2]),$parts[1]);
        return splitMailMimeUtf8(rawurldecode($encoded));
    }
    return splitMailMimeHeaderText($value);
}
function splitMailMimeDecode(string $body,string $encoding,int $limit): string
{
    $encoding=strtolower(trim($encoding));
    if ($encoding==='base64') {
        $clean=preg_replace('/[\r\n\t ]+/','',$body)??'';
        if(strlen($clean)>($limit*4/3)+8)throw new LengthException('Anhang überschreitet das Limit.');
        $body=base64_decode($clean,true);
        if($body===false)throw new InvalidArgumentException('Ungültiger Base64-Inhalt.');
    } elseif ($encoding==='quoted-printable') $body=quoted_printable_decode($body);
    elseif (!in_array($encoding,['','7bit','8bit','binary'],true)) throw new InvalidArgumentException('Unbekannte MIME-Transferkodierung.');
    if(strlen($body)>$limit)throw new LengthException('MIME-Inhalt überschreitet das Limit.');
    return $body;
}
function splitMailMimeEstimatedSize(string $body,string $encoding): int
{
    $encoding=strtolower(trim($encoding));
    if($encoding==='base64') {
        $clean=preg_replace('/[\r\n\t ]+/','',$body)??'';
        return max(0,(int)floor(strlen(rtrim($clean,'='))*3/4));
    }
    if($encoding==='quoted-printable') return strlen($body)-2*(preg_match_all('/=[0-9a-f]{2}/i',$body)?:0)-(2*(preg_match_all('/=\n/',$body)?:0))-(3*(preg_match_all('/=\r\n/',$body)?:0));
    return strlen($body);
}
/** HTML is never rendered. Extract readable plain text without loading any remote resources. */
function splitMailMimeHtmlText(string $html): string
{
    $html=preg_replace('~<!--.*?-->~s','',$html)??'';
    $html=preg_replace('~<(script|style|head|iframe|object|embed|svg|template|noscript)\b[^>]*>.*?</\1\s*>~is','',$html)??'';
    $html=preg_replace('~<(?:br\b[^>]*|/(?:p|div|h[1-6]|li|tr|blockquote|section|article)\s*)>~i',"\n",$html)??'';
    $text=html_entity_decode(strip_tags($html),ENT_QUOTES|ENT_HTML5,'UTF-8');
    return str_replace("\u{00a0}",' ',$text);
}
function splitMailMimeChildren(string $body,string $boundary): array
{
    if($boundary===''||strlen($boundary)>70||preg_match('/[\x00-\x1f\x7f]/',$boundary))throw new InvalidArgumentException('Ungültige MIME-Grenze.');
    $pattern='~(?:\A|\r?\n)--'.preg_quote($boundary,'~').'(--)?[ \t]*(?:\r?\n|\z)~';
    preg_match_all($pattern,$body,$markers,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    $parts=[];$previous=null;$closed=false;
    foreach($markers as $marker){
        if($previous!==null)$parts[]=substr($body,$previous,$marker[0][1]-$previous);
        if(($marker[1][0]??'')==='--'){$closed=true;break;}
        $previous=$marker[0][1]+strlen($marker[0][0]);
        if(count($parts)>SPLIT_MAIL_MIME_PART_LIMIT)throw new LengthException('Zu viele MIME-Teile.');
    }
    if(!$closed||$parts===[])throw new InvalidArgumentException('Unvollständige Multipart-E-Mail.');
    return $parts;
}
function splitMailMimeWalk(string $raw,string $partId,int $depth,int &$count,int &$budget,array &$attachments,array &$attachmentRaw,bool $captureRaw): array
{
    $budget-=strlen($raw);
    if($budget<0||$depth>SPLIT_MAIL_MIME_DEPTH_LIMIT||++$count>SPLIT_MAIL_MIME_PART_LIMIT)throw new LengthException('MIME-Struktur überschreitet das Limit.');
    [$headers,$body]=splitMailMimeEntity($raw);
    [$type,$params]=splitMailMimeParameters($headers['content-type']??'','text/plain');
    [$disposition,$dispositionParams]=splitMailMimeParameters($headers['content-disposition']??'','');
    if(preg_match('~\A[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+\z~D',$type)!==1)$type='application/octet-stream';
    $filename=splitMailMimeParam($dispositionParams,'filename');
    if($filename==='')$filename=splitMailMimeParam($params,'name');
    $encoding=$headers['content-transfer-encoding']??'';
    if(str_starts_with($type,'multipart/')&&$disposition!=='attachment'&&$filename===''){
        $parts=splitMailMimeChildren($body,$params['boundary']??'');$texts=[];
        foreach($parts as $index=>$part)$texts[]=splitMailMimeWalk($part,($partId===''?'':$partId.'.').($index+1),$depth+1,$count,$budget,$attachments,$attachmentRaw,$captureRaw);
        if($type==='multipart/alternative'){
            foreach($texts as $item)if($item['kind']==='plain'&&trim($item['text'])!=='')return $item;
            foreach(array_reverse($texts) as $item)if(trim($item['text'])!=='')return $item;
            return ['kind'=>'plain','text'=>''];
        }
        if($type==='multipart/related'){foreach($texts as $item)if(trim($item['text'])!=='')return $item;return ['kind'=>'plain','text'=>''];}
        $text=implode("\n\n",array_filter(array_column($texts,'text'),static fn($part)=>trim($part)!==''));
        return ['kind'=>'plain','text'=>$text];
    }
    if($disposition==='attachment'||$filename!==''||!in_array($type,['text/plain','text/html'],true)){
        if($partId==='')$partId='1';
        $name=basename(str_replace('\\','/',$filename));
        $name=trim(str_replace(["\r","\n"],' ',splitMailMimeUtf8($name)));
        $name=mb_strcut(in_array($name,['','.','..'],true)?'Anhang-'.$partId:$name,0,255,'UTF-8');
        $attachments[]=['part_id'=>$partId,'filename'=>$name,'mime_type'=>$type,'byte_size'=>max(0,splitMailMimeEstimatedSize($body,$encoding)),'disposition'=>$disposition==='inline'?'inline':'attachment'];
        if($captureRaw)$attachmentRaw[$partId]=['body'=>$body,'encoding'=>$encoding];
        return ['kind'=>'plain','text'=>''];
    }
    $text=splitMailMimeUtf8(splitMailMimeDecode($body,$encoding,SPLIT_MAIL_MIME_RAW_LIMIT),$params['charset']??'UTF-8');
    if($type==='text/html')$text=splitMailMimeHtmlText($text);
    return ['kind'=>$type==='text/html'?'html':'plain','text'=>trim(str_replace(["\r\n","\r"],"\n",$text))];
}
function splitMailMimeParseInternal(string $raw,bool $captureRaw=false): array
{
    if(strlen($raw)>SPLIT_MAIL_MIME_RAW_LIMIT)throw new LengthException('E-Mail überschreitet das sichere Anzeigelimit.');
    [$rawHeaders]=splitMailMimeEntity($raw);$headers=[];
    foreach(['subject','from','date','to','cc','reply-to','message-id','in-reply-to','references'] as $name){
        if(isset($rawHeaders[$name]))$headers[$name]=mb_strcut(splitMailMimeHeaderText($rawHeaders[$name]),0,8192,'UTF-8');
    }
    $count=0;$budget=SPLIT_MAIL_MIME_WORK_LIMIT;$attachments=[];$attachmentRaw=[];
    $display=splitMailMimeWalk($raw,'',0,$count,$budget,$attachments,$attachmentRaw,$captureRaw);
    $text=$display['text'];$truncated=strlen($text)>SPLIT_MAIL_MIME_TEXT_LIMIT;
    return ['headers'=>$headers,'text'=>$truncated?mb_strcut($text,0,SPLIT_MAIL_MIME_TEXT_LIMIT,'UTF-8'):$text,'attachments'=>$attachments,'truncated'=>$truncated,'attachment_raw'=>$attachmentRaw];
}
function splitMailMimeParse(string $raw): array
{
    $parsed=splitMailMimeParseInternal($raw);unset($parsed['attachment_raw']);return $parsed;
}
function splitMailMimeRenderText(array $parsed): string
{
    return nl2br(htmlspecialchars((string)($parsed['text']??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),false);
}
/** Only after admin authorization and an explicit, reviewed download request. Never call automatically. */
function splitMailMimeReadAttachment(string $raw,string $partId,int $limit=SPLIT_MAIL_MIME_ATTACHMENT_LIMIT): array
{
    if($limit<1||$limit>SPLIT_MAIL_MIME_ATTACHMENT_LIMIT||preg_match('/\A[1-9][0-9]{0,2}(?:\.[1-9][0-9]{0,2}){0,10}\z/D',$partId)!==1)throw new InvalidArgumentException('Ungültiger Anhang.');
    $parsed=splitMailMimeParseInternal($raw,true);
    foreach($parsed['attachments'] as $attachment){
        if($attachment['part_id']!==$partId)continue;
        if($attachment['byte_size']>$limit)throw new LengthException('Anhang überschreitet das Downloadlimit.');
        $source=$parsed['attachment_raw'][$partId];$data=splitMailMimeDecode($source['body'],$source['encoding'],$limit);
        return $attachment+['bytes'=>$data,'download_mime'=>'application/octet-stream'];
    }
    throw new InvalidArgumentException('Anhang nicht gefunden.');
}