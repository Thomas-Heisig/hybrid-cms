<?php
declare(strict_types=1);
$root=dirname(__DIR__,2);
if(!is_file($root.'/core/app/page-blocks.php')) $root=dirname(__DIR__);
require_once $root.'/core/app/page-blocks.php';
function expect(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
use function HybridCms\PageBlocks\parseLine;
use function HybridCms\PageBlocks\render;
$raw=['medium'=>'Film 00:01–00:20','text'=>'Sprecher: Beispiel. [Geräusch] <img src=x onerror=alert(1)>'];
$parsed=parseLine(':::block media-transcript '.json_encode($raw,JSON_THROW_ON_ERROR));
expect($parsed['kind']==='functional-block'&&$parsed['name']==='media-transcript','Textalternative wird nicht erkannt.');
$html=render('media-transcript',$raw);
expect(str_contains($html,'Textalternative: Film')&&str_contains($html,'Sprecher: Beispiel.')&&!str_contains($html,'<img')&&str_contains($html,'&lt;img'),'Ausgabe nicht sicher/lesbar.');
expect(parseLine(':::block media-transcript '.json_encode($raw+['url'=>'http://example.test']))['kind']==='invalid-functional-block','Fremdes Feld zugelassen.');
expect(render('media-transcript',['medium'=>'Film','text'=>str_repeat('x',3001)])==='','Überlanges Transkript akzeptiert.');
echo "Media text alternative tests passed.\n";
