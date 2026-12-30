<?php
declare(strict_types=1);

/** Sender HTML is never emitted. Construct a tiny, attribute-free HTML vocabulary from a bounded DOM.
 * The only images are locally decoded, re-encoded raster MIME attachments of this exact message. */
const SPLIT_MAIL_RICH_HTML_LIMIT = 500000;
const SPLIT_MAIL_INLINE_WIRE_LIMIT = 1400000;
const SPLIT_MAIL_INLINE_TOTAL_LIMIT = 3000000;
const SPLIT_MAIL_INLINE_COUNT = 8;

function splitMailRichCid(string $value): ?string
{
    $value=trim($value);
    if(str_starts_with($value,'<')&&str_ends_with($value,'>'))$value=substr($value,1,-1);
    // Exact, case-sensitive MIME identifier; never a URL/path and never used as a section number.
    return preg_match('/\A[\x21-\x7e]{1,255}\z/D',$value)&&!preg_match('~[<>\\\\/?#]~',$value)?$value:null;
}

function splitMailRichRaster(string $bytes,string $mime): ?string
{
    if(!function_exists('imagecreatefromstring')||!function_exists('getimagesizefromstring')||strlen($bytes)>1048576)return null;
    $allowed=['image/png'=>IMAGETYPE_PNG,'image/jpeg'=>IMAGETYPE_JPEG,'image/gif'=>IMAGETYPE_GIF,'image/webp'=>IMAGETYPE_WEBP];
    if(!isset($allowed[$mime]))return null;
    $info=@getimagesizefromstring($bytes);
    if($info===false||$info[2]!==$allowed[$mime]||$info[0]<1||$info[1]<1||$info[0]>4096||$info[1]>4096||$info[0]*$info[1]>3000000)return null;
    // Do not embed attacker-provided bytes or metadata. Decode and re-encode as PNG (GIF becomes still image).
    $image=@imagecreatefromstring($bytes);if($image===false)return null;
    try{
        imagealphablending($image,false);imagesavealpha($image,true);
        ob_start();try{$ok=@imagepng($image);$png=ob_get_contents();}finally{ob_end_clean();}
        if(!$ok||!is_string($png)||strlen($png)>1048576)return null;
        return 'data:image/png;base64,'.base64_encode($png);
    }finally{imagedestroy($image);}
}

function splitMailRichRender(string $html,callable $resolveCid): ?array
{
    if(!class_exists(DOMDocument::class)||strlen($html)>SPLIT_MAIL_RICH_HTML_LIMIT||trim($html)==='')return null;
    $doc=new DOMDocument('1.0','UTF-8');
    // HTML parser, not XML. Never expand entities, load a DTD, or access the network.
    $previous=libxml_use_internal_errors(true);
    try{$loaded=$doc->loadHTML('<?xml encoding="UTF-8">'. $html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);}
    catch(Throwable){return null;}finally{libxml_clear_errors();libxml_use_internal_errors($previous);}
    if(!$loaded)return null;
    $body=$doc->getElementsByTagName('body')->item(0);if(!$body)return null;
    $escape=static fn(string $text):string=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $allowed=array_fill_keys(explode(' ','p div span h1 h2 h3 h4 h5 h6 strong b em i u s del small sub sup br hr blockquote pre code ul ol li dl dt dd table thead tbody tfoot tr th td caption'),true);
    $drop=array_fill_keys(explode(' ','script style head meta link base iframe frame frameset object embed svg math template noscript form input button select textarea option video audio source track picture canvas'),true);
    $count=0;$imageCount=0;$imageBudget=SPLIT_MAIL_INLINE_TOTAL_LIMIT;$blocked=0;$cached=[];
    $walk=function(DOMNode $node,int $depth)use(&$walk,&$count,&$imageCount,&$imageBudget,&$blocked,&$cached,$allowed,$drop,$escape,$resolveCid):string{
        if(++$count>6000||$depth>60)throw new LengthException('HTML zu komplex.');
        if($node instanceof DOMText)return $escape($node->nodeValue??'');
        if(!($node instanceof DOMElement))return '';
        $tag=strtolower($node->tagName);if(isset($drop[$tag]))return '';
        if($tag==='img'){
            $alt=mb_strcut($node->getAttribute('alt'),0,500,'UTF-8');$src=$node->getAttribute('src');$data=null;
            if($imageCount<SPLIT_MAIL_INLINE_COUNT&&str_starts_with(strtolower($src),'cid:')){
                $cid=splitMailRichCid(rawurldecode(substr($src,4)));
                if($cid!==null){
                    if(!array_key_exists($cid,$cached)){
                        // Callback returns only a re-encoded PNG data URI; enforce independently.
                        $candidate=$resolveCid($cid);
                        $cached[$cid]=is_string($candidate)&&strlen($candidate)<=1400000&&preg_match('~\Adata:image/png;base64,[A-Za-z0-9+/]+={0,2}\z/D',$candidate)?$candidate:null;
                    }
                    $data=$cached[$cid];
                }
            }
            if($data!==null&&strlen($data)<=$imageBudget){
                $imageBudget-=strlen($data);$imageCount++;
                return '<img src="'.$escape($data).'" alt="'.$escape($alt).'" decoding="async">';
            }
            $blocked++;return '<span class="cms-mail-blocked-image">[Bild nicht geladen'.($alt!==''?': '.$escape($alt):'').']</span>';
        }
        // Every sender-controlled attribute is dropped, including links, CSS, IDs, event handlers, srcset and forms.
        $children='';foreach($node->childNodes as $child)$children.=$walk($child,$depth+1);
        if(!isset($allowed[$tag]))return $children;
        if(in_array($tag,['br','hr'],true))return '<'.$tag.'>';
        return '<'.$tag.'>'.$children.'</'.$tag.'>';
    };
    try{$out='';foreach($body->childNodes as $node)$out.=$walk($node,0);}
    catch(Throwable){return null;}
    return ['html'=>$out,'inline_images'=>$imageCount,'blocked_images'=>$blocked];
}
