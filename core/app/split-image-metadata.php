<?php
declare(strict_types=1);

require_once __DIR__ . '/split-media-catalog.php';

// Only the bounded, verified original is inspected. No raw metadata is written to
// the catalog, public projection, review snapshot, or audit trail.
const SPLIT_IMAGE_METADATA_CHUNK_LIMIT = 131072;
const SPLIT_IMAGE_METADATA_CHUNK_COUNT = 1024;

function splitImageMetadataText(mixed $value, int $max = 500): ?string
{
    if (!is_string($value) && !is_int($value) && !is_float($value)) return null;
    $text = trim((string)$value, " \t\r\n\0");
    if ($text === '' || strlen($text) > $max * 4 || !mb_check_encoding($text, 'UTF-8')
        || mb_strlen($text, 'UTF-8') > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) return null;
    return $text;
}

/** Read bounded embedded packets from known containers, never decompress or fetch external metadata. */
function splitImageMetadataPackets(string $bytes, string $mime): array
{
    $result = ['exif'=>null, 'iptc'=>null, 'xmp'=>null, 'warnings'=>[]];
    $store = static function(string $kind, string $packet) use (&$result): void {
        if ($packet === '' || strlen($packet) > SPLIT_IMAGE_METADATA_CHUNK_LIMIT) {
            $result['warnings'][] = 'Ein eingebetteter Metadatenblock ist zu groß oder leer; er bleibt im Original erhalten.';
            return;
        }
        if ($result[$kind] !== null) {
            $result['warnings'][] = 'Mehrere gleichartige Metadatenblöcke; nur der erste begrenzte Block wird angezeigt.';
            return;
        }
        $result[$kind] = $packet;
    };
    $length = strlen($bytes); $count = 0;
    if ($mime === 'image/jpeg' && str_starts_with($bytes, "\xff\xd8")) {
        $pos = 2;
        while ($pos + 4 <= $length && ++$count <= SPLIT_IMAGE_METADATA_CHUNK_COUNT) {
            if (ord($bytes[$pos]) !== 0xff) break;
            while ($pos < $length && ord($bytes[$pos]) === 0xff) $pos++;
            if ($pos >= $length) break;
            $marker = ord($bytes[$pos++]);
            // Metadata segments precede the compressed scan. Do not scan pixel data.
            if ($marker === 0xda || $marker === 0xd9) break;
            if ($marker === 0x01 || ($marker >= 0xd0 && $marker <= 0xd7)) continue;
            if ($pos + 2 > $length) break;
            $size = unpack('n', substr($bytes,$pos,2))[1];
            if ($size < 2 || $pos + $size > $length) break;
            $packet = substr($bytes,$pos+2,$size-2); $pos += $size;
            if ($marker === 0xe1 && str_starts_with($packet,"Exif\0\0")) $store('exif',substr($packet,6));
            elseif ($marker === 0xe1 && str_starts_with($packet,"http://ns.adobe.com/xap/1.0/\0"))
                $store('xmp',substr($packet,strlen("http://ns.adobe.com/xap/1.0/\0")));
            elseif ($marker === 0xe1 && str_starts_with($packet,"http://ns.adobe.com/xmp/extension/\0"))
                $result['warnings'][] = 'Erweitertes XMP wird nicht zusammengesetzt; im Original bleibt es erhalten.';
            elseif ($marker === 0xed) $store('iptc',$packet);
        }
    } elseif ($mime === 'image/png' && str_starts_with($bytes,"\x89PNG\r\n\x1a\n")) {
        $pos = 8;
        while ($pos + 12 <= $length && ++$count <= SPLIT_IMAGE_METADATA_CHUNK_COUNT) {
            $size = unpack('N',substr($bytes,$pos,4))[1];
            if ($size > $length - $pos - 12) break;
            $kind = substr($bytes,$pos+4,4);
            if ($kind === 'IEND') break;
            if ($kind === 'eXIf') {
                if ($size > SPLIT_IMAGE_METADATA_CHUNK_LIMIT) {
                    $result['warnings'][] = 'EXIF-Block zu groß; nur im Original erhalten.';
                } else {
                    $packet=substr($bytes,$pos+8,$size);
                    if (hash('crc32b',$kind.$packet,true)===substr($bytes,$pos+8+$size,4)) $store('exif',$packet);
                    else $result['warnings'][]='EXIF-PNG-Prüfsumme ungültig; der Block wird nicht interpretiert.';
                }
            } elseif ($kind === 'iTXt') {
                $keyword="XML:com.adobe.xmp\0";
                if ($size > SPLIT_IMAGE_METADATA_CHUNK_LIMIT) {
                    if (substr($bytes,$pos+8,strlen($keyword))===$keyword) $result['warnings'][]='XMP-Block zu groß; nur im Original erhalten.';
                } else {
                    $packet=substr($bytes,$pos+8,$size);
                    if (str_starts_with($packet,$keyword)) {
                        if (hash('crc32b',$kind.$packet,true)!==substr($bytes,$pos+8+$size,4)) {
                            $result['warnings'][]='XMP-PNG-Prüfsumme ungültig; der Block wird nicht interpretiert.';
                        } else {
                            $rest=substr($packet,strlen($keyword));
                            // iTXt compression flag/method, language tag and translated keyword.
                            if (strlen($rest)<2 || $rest[0]!=="\0" || $rest[1]!=="\0") {
                                $result['warnings'][]='Komprimiertes XMP wird nicht entpackt; es bleibt im Original erhalten.';
                            } else {
                                $parts=explode("\0",substr($rest,2),3);
                                if (count($parts)===3) $store('xmp',$parts[2]);
                            }
                        }
                    }
                }
            }
            $pos += $size + 12;
        }
    } elseif ($mime === 'image/webp' && substr($bytes,0,4)==='RIFF' && substr($bytes,8,4)==='WEBP') {
        $pos=12;
        while ($pos+8 <= $length && ++$count <= SPLIT_IMAGE_METADATA_CHUNK_COUNT) {
            $kind=substr($bytes,$pos,4);$size=unpack('V',substr($bytes,$pos+4,4))[1];
            if ($size > $length-$pos-8) break;
            if ($kind==='EXIF' || $kind==='XMP ') {
                if ($size > SPLIT_IMAGE_METADATA_CHUNK_LIMIT) $result['warnings'][]='Ein Metadatenblock ist zu groß; nur im Original erhalten.';
                else {
                    $packet=substr($bytes,$pos+8,$size);
                    if ($kind==='EXIF' && str_starts_with($packet,"Exif\0\0")) $packet=substr($packet,6);
                    $store($kind==='EXIF'?'exif':'xmp',$packet);
                }
            }
            $pos += 8 + $size + ($size % 2);
        }
    }
    if ($count > SPLIT_IMAGE_METADATA_CHUNK_COUNT) $result['warnings'][]='Die begrenzte Metadatensuche wurde beendet; das Original ist vollständig erhalten.';
    return $result;
}

/** EXIF parser runs only over a bounded TIFF packet; the optional extension is not required for upload. */
function splitImageMetadataExif(string $packet): ?array
{
    if (!function_exists('exif_read_data') || strlen($packet)>SPLIT_IMAGE_METADATA_CHUNK_LIMIT
        || (!str_starts_with($packet,"II\x2a\0") && !str_starts_with($packet,"MM\0\x2a"))) return null;
    $stream=fopen('php://temp','w+b');
    if ($stream===false) return null;
    try {
        if (fwrite($stream,$packet)!==strlen($packet)||!rewind($stream)) return null;
        $data=@exif_read_data($stream,null,true,false);
        return is_array($data)?$data:null;
    } catch (Throwable) {return null;} finally {fclose($stream);}
}

function splitImageMetadataDms(mixed $parts,mixed $ref,string $positive,string $negative,float $limit): ?float
{
    if (!is_array($parts)||count($parts)!==3||!in_array($ref,[$positive,$negative],true))return null;
    $values=[];
    foreach(array_values($parts) as $p){
        if((!is_string($p)&&!is_int($p))||preg_match('/\A([0-9]{1,12})(?:\/([0-9]{1,12}))?\z/D',(string)$p,$m)!==1)return null;
        $d=(float)($m[2]??1);if($d<=0)return null;$values[]=(float)$m[1]/$d;
    }
    if($values[1]>=60||$values[2]>=60)return null;
    $value=$values[0]+$values[1]/60+$values[2]/3600;
    if(!is_finite($value)||$value>$limit)return null;
    return round($ref===$negative?-$value:$value,7);
}

function splitImageMetadataXmpCoordinate(?string $value,string $positive,string $negative,float $limit): ?float
{
    // XMP GPSCoordinate uses degrees,decimal minutes + hemisphere; do not infer missing signs.
    if($value===null||preg_match('/\A([0-9]{1,3}),([0-9]{1,2}(?:\.[0-9]{1,9})?)([NSEW])\z/D',$value,$m)!==1
        ||!in_array($m[3],[$positive,$negative],true)||(float)$m[2]>=60)return null;
    $n=(float)$m[1]+(float)$m[2]/60;if($n>$limit)return null;
    return round($m[3]===$negative?-$n:$n,7);
}

/** Pair geographic coordinates only inside one RDF resource; never merge different descriptions/roles. */
function splitImageMetadataXmpLocation(DOMElement $resource,string $role,int $index): ?array
{
    $namespace='http://ns.adobe.com/exif/1.0/';
    $rdf='http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    $coordinate=static function(string $name,string $positive,string $negative,float $limit) use ($resource,$namespace,$rdf): array {
        $raw=[];$invalid=false;$occurrences=0;
        $add=static function(string $value) use (&$raw,&$invalid,&$occurrences): void {
            $occurrences++;
            $value=splitImageMetadataText($value,80);
            if($value===null){$invalid=true;return;}
            if(count($raw)<8&&!in_array($value,$raw,true))$raw[]=$value;
            elseif(!in_array($value,$raw,true))$invalid=true;
        };
        if($resource->hasAttributeNS($namespace,$name))$add($resource->getAttributeNS($namespace,$name));
        foreach($resource->childNodes as $child){
            if(!$child instanceof DOMElement||$child->namespaceURI!==$namespace||$child->localName!==$name)continue;
            // No concatenation of descendants or unrelated RDF resources into a scalar.
            if($child->childElementCount!==0||$child->hasAttributeNS($rdf,'resource')){$occurrences++;$invalid=true;continue;}
            $add($child->textContent);
        }
        $parsed=count($raw)===1&&!$invalid?splitImageMetadataXmpCoordinate($raw[0],$positive,$negative,$limit):null;
        return ['present'=>$occurrences>0,'values'=>$raw,'coordinate'=>$parsed,'ambiguous'=>$invalid||count($raw)>1];
    };
    $lat=$coordinate('GPSLatitude','N','S',90);$lon=$coordinate('GPSLongitude','E','W',180);
    if(!$lat['present']&&!$lon['present'])return null;
    return ['role'=>$role,'resource'=>$index,'latitude'=>$lat['coordinate'],'longitude'=>$lon['coordinate'],
        'latitude_values'=>$lat['values'],'longitude_values'=>$lon['values'],
        'status'=>$lat['ambiguous']||$lon['ambiguous']?'ambiguous':
            ($lat['coordinate']!==null&&$lon['coordinate']!==null?'complete':'incomplete')];
}

/** Scope only top-level camera descriptions and embedded IPTC location resources, not arbitrary descendants. */
function splitImageMetadataXmpLocations(DOMDocument $doc,array &$warnings): array
{
    $xpath=new DOMXPath($doc);$rdf='http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    $iptc='http://iptc.org/std/Iptc4xmpExt/2008-02-29/';
    $xpath->registerNamespace('rdf',$rdf);$xpath->registerNamespace('x','adobe:ns:meta/');
    $descriptions=$xpath->query('/rdf:RDF/rdf:Description | /x:xmpmeta/rdf:RDF/rdf:Description');
    $result=[];$counts=['capture'=>0,'created'=>0,'shown'=>0];$truncated=false;
    $add=static function(DOMElement $resource,string $role) use (&$result,&$counts,&$truncated): void {
        if(++$counts[$role]>16){$truncated=true;return;}
        $point=splitImageMetadataXmpLocation($resource,$role,$counts[$role]);
        if($point!==null)$result[]=$point;
    };
    foreach($descriptions?:[] as $description){
        if(!$description instanceof DOMElement)continue;
        $add($description,'capture');
        // LocationCreated/Shown are direct properties of this top-level description.
        foreach($description->childNodes as $property){
            if(!$property instanceof DOMElement||$property->namespaceURI!==$iptc||!in_array($property->localName,['LocationCreated','LocationShown'],true))continue;
            $role=$property->localName==='LocationCreated'?'created':'shown';
            $resources=[];
            foreach($property->childNodes as $container){
                if(!$container instanceof DOMElement||$container->namespaceURI!==$rdf)continue;
                if(in_array($container->localName,['Bag','Seq'],true)){
                    foreach($container->childNodes as $item){if($item instanceof DOMElement&&$item->namespaceURI===$rdf&&$item->localName==='li')$resources[]=$item;}
                }elseif($container->localName==='Description')$resources[]=$container;
            }
            // Direct parseType="Resource" and compact property representations are also legitimate.
            if($resources===[])$resources=[$property];
            foreach($resources as $resource){
                // A list item may wrap one direct rdf:Description. Never combine wrapper and child values.
                $nested=[];
                foreach($resource->childNodes as $child){if($child instanceof DOMElement&&$child->namespaceURI===$rdf&&$child->localName==='Description')$nested[]=$child;}
                if($nested!==[]){$add($resource,$role);foreach($nested as $child)$add($child,$role);}
                else $add($resource,$role);
            }
        }
    }
    if($truncated)$warnings[]='Die begrenzte XMP-Ortssuche wurde beendet; weitere Ressourcen bleiben im Original erhalten.';
    return $result;
}

function splitImageMetadataXmp(string $packet, ?array &$locations=null, ?array &$locationWarnings=null): ?array
{
    if (!class_exists('DOMDocument')||strlen($packet)>SPLIT_IMAGE_METADATA_CHUNK_LIMIT||!mb_check_encoding($packet,'UTF-8')
        ||preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i',$packet))return null;
    $doc=new DOMDocument();
    // Never use NOENT, DTDLOAD, XInclude or a network resolver.
    if(!@$doc->loadXML($packet,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))return null;
    $fields=[
        ['http://purl.org/dc/elements/1.1/','title','Titel'],['http://purl.org/dc/elements/1.1/','description','Beschreibung'],
        ['http://purl.org/dc/elements/1.1/','creator','Urheber'],['http://purl.org/dc/elements/1.1/','rights','Rechtehinweis'],
        ['http://purl.org/dc/elements/1.1/','subject','Schlagwörter'],['http://ns.adobe.com/xap/1.0/','CreateDate','Erstellungsdatum'],
        ['http://ns.adobe.com/xap/1.0/','CreatorTool','Software'],['http://ns.adobe.com/photoshop/1.0/','City','Ort'],
        ['http://ns.adobe.com/photoshop/1.0/','State','Region'],['http://ns.adobe.com/photoshop/1.0/','Country','Land'],
        ['http://ns.adobe.com/photoshop/1.0/','Credit','Credit'],['http://ns.adobe.com/photoshop/1.0/','Source','Quelle'],
        ['http://ns.adobe.com/photoshop/1.0/','DateCreated','Aufnahmedatum'],
    ];
    $result=[];$descriptions=$doc->getElementsByTagNameNS('http://www.w3.org/1999/02/22-rdf-syntax-ns#','Description');
    foreach($fields as [$namespace,$local,$label]){
        $values=[];
        foreach($descriptions as $description){
            if(count($values)>=16)break;
            if($description instanceof DOMElement&&$description->hasAttributeNS($namespace,$local)){
                $text=splitImageMetadataText($description->getAttributeNS($namespace,$local));if($text!==null)$values[]=$text;
            }
        }
        foreach($doc->getElementsByTagNameNS($namespace,$local) as $node){
            if(count($values)>=16)break;
            $items=$node instanceof DOMElement?$node->getElementsByTagNameNS('http://www.w3.org/1999/02/22-rdf-syntax-ns#','li'):null;
            if($items!==null&&$items->length>0){foreach($items as $item){if(count($values)>=16)break;$text=splitImageMetadataText($item->textContent);if($text!==null)$values[]=$text;}}
            else{$text=splitImageMetadataText($node->textContent);if($text!==null)$values[]=$text;}
        }
        if($values!==[])$result[$label]=array_values(array_unique($values));
    }
    $warnings=[];$locations=splitImageMetadataXmpLocations($doc,$warnings);$locationWarnings=$warnings;
    return $result;
}

/** Validate image bounds, then expose only selected values to an authenticated editorial inspector. */
function splitOriginalImageMetadata(string $bytes,string $mime): array
{
    if(!in_array($mime,['image/jpeg','image/png','image/webp','image/gif'],true)||$bytes===''||strlen($bytes)>SPLIT_MEDIA_PREVIEW_LIMIT)
        throw new InvalidArgumentException('Dieses Bildformat oder diese Dateigröße wird nicht unterstützt.');
    $image=@getimagesizefromstring($bytes);
    if(!is_array($image)||($image['mime']??null)!==$mime||$image[0]<1||$image[1]<1||$image[0]>8000||$image[1]>8000||$image[0]*$image[1]>20000000)
        throw new SplitMediaIntegrityException('Die Bildabmessungen sind ungültig oder zu groß.');
    $packets=splitImageMetadataPackets($bytes,$mime);
    $result=['technical'=>['Abmessungen'=>$image[0].' × '.$image[1].' px','Format'=>$mime], 'exif'=>[], 'iptc'=>[], 'xmp'=>[], 'gps'=>[], 'gps_contexts'=>[], 'warnings'=>$packets['warnings']];
    if($packets['exif']!==null){
        $data=splitImageMetadataExif($packets['exif']);
        if($data===null)$result['warnings'][]='EXIF konnte nicht gelesen werden (Erweiterung fehlt oder Format ist nicht unterstützt); das Original bleibt erhalten.';
        else{
            foreach([['IFD0','Make','Kamerahersteller'],['IFD0','Model','Kamera'],['IFD0','Orientation','Ausrichtung'],
                ['EXIF','DateTimeOriginal','Aufnahmedatum'],['EXIF','OffsetTimeOriginal','Zeitzonenoffset'],['EXIF','ExposureTime','Belichtungszeit'],
                ['EXIF','FNumber','Blende'],['EXIF','ISOSpeedRatings','ISO'],['EXIF','FocalLength','Brennweite']] as [$section,$key,$label]){
                $text=splitImageMetadataText($data[$section][$key]??null,180);if($text!==null)$result['exif'][$label]=$text;
            }
            $gps=$data['GPS']??[];
            $lat=splitImageMetadataDms($gps['GPSLatitude']??null,$gps['GPSLatitudeRef']??null,'N','S',90);
            $lon=splitImageMetadataDms($gps['GPSLongitude']??null,$gps['GPSLongitudeRef']??null,'E','W',180);
            if($lat!==null&&$lon!==null)$result['gps']['EXIF']=['latitude'=>$lat,'longitude'=>$lon];
        }
    } elseif(!function_exists('exif_read_data'))$result['warnings'][]='EXIF-Erweiterung ist auf diesem Host nicht verfügbar.';
    if($packets['iptc']!==null){
        if(!function_exists('iptcparse'))$result['warnings'][]='IPTC-Parser ist auf diesem Host nicht verfügbar; der Originalblock bleibt erhalten.';
        else{
            $data=@iptcparse($packets['iptc']);
            if(is_array($data)){
                foreach(['2#005'=>'Titel','2#025'=>'Schlagwörter','2#055'=>'Erstellungsdatum','2#060'=>'Erstellungszeit','2#080'=>'Urheber',
                    '2#090'=>'Ort','2#095'=>'Region','2#101'=>'Land','2#110'=>'Credit','2#115'=>'Quelle','2#116'=>'Rechtehinweis','2#120'=>'Beschreibung'] as $key=>$label){
                    $values=[];foreach(array_slice(is_array($data[$key]??null)?$data[$key]:[],0,16) as $v){$text=splitImageMetadataText($v);if($text!==null)$values[]=$text;}
                    if($values!==[])$result['iptc'][$label]=array_values(array_unique($values));
                }
            }else $result['warnings'][]='IPTC konnte nicht gelesen werden; der Originalblock bleibt erhalten.';
        }
    }
    if($packets['xmp']!==null){
        $contexts=[];$locationWarnings=[];
        $data=splitImageMetadataXmp($packets['xmp'],$contexts,$locationWarnings);
        if($data===null)$result['warnings'][]='XMP konnte nicht sicher gelesen werden (XML-Erweiterung fehlt oder Block nicht unterstützt); das Original bleibt erhalten.';
        else{
            $result['gps_contexts']=$contexts;$result['warnings']=array_merge($result['warnings'],$locationWarnings);
            // Compatibility for one unambiguous top-level camera pair only (never IPTC Created/Shown).
            $capture=array_values(array_filter($contexts,static fn(array $point):bool=>$point['role']==='capture'));
            if(count($capture)===1&&$capture[0]['status']==='complete')
                $result['gps']['XMP']=['latitude'=>$capture[0]['latitude'],'longitude'=>$capture[0]['longitude']];
            $result['xmp']=$data;
        }
    }
    if($mime==='image/gif')$result['warnings'][]='GIF: Nur technische Bilddaten werden angezeigt; proprietäre Metadaten bleiben im Original erhalten.';
    return $result;
}
