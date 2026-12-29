<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core/app/split-image-metadata.php';
function metaExpect(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
function metaJpegSegment(int $marker,string $payload):string{return "\xff".chr($marker).pack('n',strlen($payload)+2).$payload;}
function metaPngChunk(string $kind,string $payload):string{return pack('N',strlen($payload)).$kind.$payload.pack('N',crc32($kind.$payload));}
function metaEntry(int $tag,int $type,int $count,string $value):string{return pack('vvV',$tag,$type,$count).str_pad($value,4,"\0");}
function metaTiff():string{
    $make="Fixture camera\0";$date="2020:06:01 12:34:56\0";
    $makeAt=8+2+4*12+4;$exifAt=$makeAt+strlen($make);$dateAt=$exifAt+2+12+4;
    $gpsAt=$dateAt+strlen($date);$latAt=$gpsAt+2+4*12+4;$lonAt=$latAt+24;
    $ifd=pack('v',4).metaEntry(0x010f,2,strlen($make),pack('V',$makeAt))
        .metaEntry(0x0112,3,1,pack('v',6)).metaEntry(0x8769,4,1,pack('V',$exifAt))
        .metaEntry(0x8825,4,1,pack('V',$gpsAt)).pack('V',0);
    $exif=pack('v',1).metaEntry(0x9003,2,strlen($date),pack('V',$dateAt)).pack('V',0);
    $gps=pack('v',4).metaEntry(1,2,2,"N\0").metaEntry(2,5,3,pack('V',$latAt))
        .metaEntry(3,2,2,"E\0").metaEntry(4,5,3,pack('V',$lonAt)).pack('V',0);
    return 'II'.pack('vV',42,8).$ifd.$make.$exif.$date.$gps.pack('V*',53,1,2,1,24,1,8,1,34,1,12,1);
}
function metaXmp():string{return '<?xpacket begin=""?><x:xmpmeta xmlns:x="adobe:ns:meta/">'
    .'<rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:unknown="urn:private-fixture" exif:GPSLatitude="53,2.4N" exif:GPSLongitude="8,34.2E" unknown:secret="PRIVATE-UNALLOWLISTED-SERIAL">'
    .'<dc:title><rdf:Alt><rdf:li xml:lang="x-default">Synthetic &amp; private &lt;image&gt;</rdf:li></rdf:Alt></dc:title>'
    .'</rdf:Description></rdf:RDF></x:xmpmeta><?xpacket end="w"?>';}
function metaImage(string $kind):string{$im=imagecreatetruecolor(3,2);ob_start();if($kind==='jpeg')imagejpeg($im);elseif($kind==='png')imagepng($im);else imagewebp($im);$bytes=ob_get_clean();imagedestroy($im);return $bytes;}
$tiff=metaTiff();$xmp=metaXmp();$iptcText='Fixture Author';$iptc="\x1c\x02\x50".pack('n',strlen($iptcText)).$iptcText;
$jpeg=metaImage('jpeg');$jpeg=substr($jpeg,0,2).metaJpegSegment(0xe1,"Exif\0\0".$tiff)
    .metaJpegSegment(0xe1,"http://ns.adobe.com/xap/1.0/\0".$xmp).metaJpegSegment(0xed,$iptc).substr($jpeg,2);
$png=metaImage('png');$png=substr($png,0,33).metaPngChunk('eXIf',$tiff)
    .metaPngChunk('iTXt',"XML:com.adobe.xmp\0\0\0\0\0".$xmp).substr($png,33);
foreach(['image/jpeg'=>$jpeg,'image/png'=>$png] as $mime=>$bytes){
    $hash=hash('sha256',$bytes);$data=splitOriginalImageMetadata($bytes,$mime);
    metaExpect($data['technical']['Abmessungen']==='3 × 2 px'&&$data['technical']['Format']===$mime,'Technical data incorrect.');
    if(function_exists('exif_read_data')){
        metaExpect(($data['exif']['Kamerahersteller']??null)==='Fixture camera'&&($data['exif']['Ausrichtung']??null)==='6','EXIF technical fields missing.');
        metaExpect(($data['exif']['Aufnahmedatum']??null)==='2020:06:01 12:34:56','Capture date missing.');
        metaExpect(($data['gps']['EXIF']??null)===['latitude'=>53.04,'longitude'=>8.57],'EXIF GPS invalid.');
    }else metaExpect($data['exif']===[]&&count($data['warnings'])>0,'Missing EXIF extension not explained.');
    if(class_exists('DOMDocument')){
        metaExpect($data['xmp']['Titel']===['Synthetic & private <image>'],'XMP field missing.');
        metaExpect(($data['gps']['XMP']??null)===['latitude'=>53.04,'longitude'=>8.57],'XMP GPS invalid.');
    }else metaExpect($data['xmp']===[]&&count($data['warnings'])>0,'Missing XML extension not explained.');
    if($mime==='image/jpeg'&&function_exists('iptcparse'))metaExpect(($data['iptc']['Urheber']??null)===['Fixture Author'],'IPTC field missing.');
    metaExpect(!str_contains(json_encode($data,JSON_THROW_ON_ERROR),'PRIVATE-UNALLOWLISTED-SERIAL'),'Unallowlisted XMP leaked.');
    metaExpect(hash('sha256',$bytes)===$hash,'Original bytes changed.');
}
if(function_exists('imagewebp')&&(gd_info()['WebP Support']??false)){
    $webp=metaImage('webp');$chunk=static fn(string $kind,string $value):string=>$kind.pack('V',strlen($value)).$value.(strlen($value)%2?"\0":'');
    $rest=substr($webp,8).$chunk('EXIF',$tiff).$chunk('XMP ',$xmp);$webp='RIFF'.pack('V',strlen($rest)).$rest;
    $data=splitOriginalImageMetadata($webp,'image/webp');
    if(function_exists('exif_read_data'))metaExpect(($data['gps']['EXIF']??null)===['latitude'=>53.04,'longitude'=>8.57],'WebP EXIF GPS missing.');
    if(class_exists('DOMDocument'))metaExpect(($data['gps']['XMP']??null)===['latitude'=>53.04,'longitude'=>8.57],'WebP XMP GPS missing.');
}
metaExpect(splitImageMetadataDms(['53/1','2/0','24/1'],'N','N','S',90)===null,'Zero denominator allowed.');
metaExpect(splitImageMetadataDms(['90/1','1/1','0/1'],'N','N','S',90)===null,'Latitude outside range allowed.');
metaExpect(splitImageMetadataXmpCoordinate('17,99N','N','S',90)===null,'Invalid XMP minutes allowed.');
metaExpect(splitImageMetadataXmpCoordinate('53,2.4E','N','S',90)===null,'Wrong XMP hemisphere allowed.');
metaExpect(splitImageMetadataXmp('<!DOCTYPE x [<!ENTITY x SYSTEM "file:///synthetic-private-fixture">]><x>&x;</x>')===null,'DTD accepted.');
$plain=splitOriginalImageMetadata(metaImage('jpeg'),'image/jpeg');metaExpect($plain['gps']===[]&&$plain['technical']['Format']==='image/jpeg','Plain image must remain inspectable.');
echo "Private original image metadata passed.\n";
