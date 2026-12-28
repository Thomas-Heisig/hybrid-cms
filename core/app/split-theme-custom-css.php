<?php
declare(strict_types=1);

/** Deliberately limited CSS editor for editorial presentation, not a general stylesheet uploader. */
const SPLIT_THEME_CUSTOM_CSS_MAX_BYTES = 2048;
const SPLIT_THEME_CUSTOM_CSS_MAX_RULES = 16;
const SPLIT_THEME_CUSTOM_CSS_MAX_DECLARATIONS = 64;

function splitThemeCustomCssSelectors(): array
{
    $text=['color','background-color','font-size','line-height','font-weight','font-style','letter-spacing','text-align'];
    $box=['background-color','border-color','border-style','border-width','border-radius','padding'];
    $image=['border-color','border-style','border-width','border-radius'];
    return [
        'h1'=>$text,'h2'=>$text,'h3'=>$text,'article p'=>$text,'.article-body p'=>$text,
        '.atlas-reading-body p'=>$text,'.editorial-article p'=>$text,'.public-gallery figcaption'=>$text,
        'figure figcaption'=>$text,'.atlas-image-credit'=>$text,
        '.public-card'=>$box,'.atlas-card'=>$box,'.stone-card'=>$box,'.kirmes-card'=>$box,
        '.public-search-card'=>$box,'.public-gallery figure'=>$box,
        'article img'=>$image,'.public-card img'=>$image,'.atlas-card img'=>$image,'.public-gallery img'=>$image,
    ];
}
function splitThemeCustomCssSchema(): array
{
    return ['custom_css'=>['label'=>'Eigenes CSS (begrenzte Gestaltung)','type'=>'css','default'=>'']];
}
function splitThemeCssLength(string $value,float $minPx,float $maxPx): bool
{
    if($value==='0') return $minPx<=0;
    if(preg_match('/\A(?:[0-9]{1,2}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})(px|rem)\z/D',$value,$m)!==1) return false;
    $pixels=(float)$value*($m[1]==='rem'?16:1);
    return $pixels>=$minPx&&$pixels<=$maxPx;
}
function splitThemeCssValueValid(string $property,string $value): bool
{
    return match($property){
        'color','background-color','border-color'=>preg_match('/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/D',$value)===1,
        'font-size'=>splitThemeCssLength($value,12,64),
        'line-height'=>preg_match('/\A[12](?:\.[0-9]{1,2})?\z/D',$value)===1&&(float)$value>=1.2&&(float)$value<=2.4,
        'font-weight'=>in_array($value,['normal','bold','400','500','600','700','800'],true),
        'font-style'=>in_array($value,['normal','italic'],true),
        'letter-spacing'=>splitThemeCssLength($value,0,3),
        'text-align'=>in_array($value,['left','center','right','start','end'],true),
        'border-style'=>in_array($value,['solid','dotted','dashed','double'],true),
        'border-width'=>splitThemeCssLength($value,0,4),
        'border-radius'=>splitThemeCssLength($value,0,32),
        'padding'=>splitThemeCssLength($value,0,32),
        default=>false,
    };
}
/** Parse every byte; output is reconstructed using only registry selectors and validated plain tokens. */
function splitThemeParseCustomCss(string $input): array
{
    if(strlen($input)>SPLIT_THEME_CUSTOM_CSS_MAX_BYTES||preg_match('/[^\x09\x0A\x0D\x20-\x7E]/',$input)===1
        ||strpbrk($input, "@<>=!\\[](),\"'")!==false||str_contains($input,'/*')||str_contains($input,'*/')){
        throw new InvalidArgumentException('Eigenes CSS: unzulässige Zeichen, Funktionen, Kommentare, URLs oder zu langer Text.');
    }
    $remaining=trim($input);$registry=splitThemeCustomCssSelectors();$rules=[];$total=0;
    while($remaining!==''){
        if(count($rules)>=SPLIT_THEME_CUSTOM_CSS_MAX_RULES||preg_match('/\A([a-z0-9._ -]+)\s*\{([^{}]*)\}\s*/D',$remaining,$m)!==1){
            throw new InvalidArgumentException('Eigenes CSS: ungültige Regel oder mehr als 16 Regeln.');
        }
        $selector=trim($m[1]);
        if(!isset($registry[$selector])||isset($rules[$selector]))throw new InvalidArgumentException('Eigenes CSS: Selektor nicht freigegeben oder doppelt vorhanden.');
        $declarations=explode(';',trim($m[2]));$decl=[];
        if(end($declarations)==='')array_pop($declarations);
        if($declarations===[]||count($declarations)>8)throw new InvalidArgumentException('Eigenes CSS: eine Regel benötigt 1 bis 8 Eigenschaften.');
        foreach($declarations as $declaration){
            if(++$total>SPLIT_THEME_CUSTOM_CSS_MAX_DECLARATIONS||preg_match('/\A\s*([a-z-]+)\s*:\s*([a-z0-9# .-]+)\s*\z/D',trim($declaration),$part)!==1){
                throw new InvalidArgumentException('Eigenes CSS: ungültige Deklaration oder mehr als 64 Eigenschaften.');
            }
            $property=$part[1];$value=trim($part[2]);
            if(!in_array($property,$registry[$selector],true)||isset($decl[$property])||!splitThemeCssValueValid($property,$value)){
                throw new InvalidArgumentException('Eigenes CSS: Eigenschaft oder Wert nicht freigegeben bzw. doppelt vorhanden.');
            }
            $decl[$property]=$value;
        }
        $rules[$selector]=$decl;$remaining=substr($remaining,strlen($m[0]));
    }
    return $rules;
}
function splitThemeCustomCssValid(string $value): bool
{
    try{splitThemeParseCustomCss($value);return true;}catch(InvalidArgumentException){return false;}
}
function splitThemeCustomCss(string $id,string $value): string
{
    if(preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D',$id)!==1)return '';
    try{$rules=splitThemeParseCustomCss($value);}catch(InvalidArgumentException){return '';}
    $css='';foreach($rules as $selector=>$declarations){
        $css.='body.split-public.starter.design-'.$id.' .starter-main '.$selector.'{';
        foreach($declarations as $property=>$token){
            // A pixel-sized font is a baseline at 100%; preserve the reader's root-rem enlargement.
            if($property==='font-size'&&str_ends_with($token,'px')){
                $token=rtrim(rtrim(number_format((float)$token/16,6,'.',''),'0'),'.').'rem';
            }
            $css.=$property.':'.$token.';';
        }
        $css.="}\n";
    }
    return $css;
}