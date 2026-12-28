<?php
declare(strict_types=1);

/** Shared, bounded presentation controls. Theme defaults are inert, not visual migrations. */
function splitThemeDesignTokensSchema(): array
{
    $choice=static fn(string $label,array $values):array=>['label'=>$label,'type'=>'choice','default'=>'theme','choices'=>['theme'=>'Theme-Standard']+$values];
    return [
        'secondary_accent'=>['label'=>'Sekundärfarbe (Rahmen und Akzente)','type'=>'color','default'=>'#576d80'],
        'body_size'=>$choice('Textgröße (bei 100 % Schriftgröße)',['14'=>'14 px','16'=>'16 px','18'=>'18 px','20'=>'20 px']),
        'body_line_height'=>$choice('Zeilenhöhe Fließtext',['1.4'=>'1,4-fach','1.6'=>'1,6-fach','1.8'=>'1,8-fach','2.0'=>'2-fach']),
        'heading_scale'=>$choice('Überschriftengröße H1 / H2 / H3',['compact'=>'28 / 22 / 18 px','balanced'=>'36 / 26 / 20 px','large'=>'48 / 32 / 24 px']),
        'button_shape'=>$choice('Schaltflächenform',['square'=>'Eckig','soft'=>'8 px abgerundet','pill'=>'Oval']),
        'link_style'=>$choice('Links im Inhalt',['underline'=>'Unterstrichen','emphasis'=>'Unterstrichen und fett']),
        'page_gutter'=>$choice('Seitlicher Innenabstand',['compact'=>'8 px','normal'=>'16 px','wide'=>'32 px']),
        'desktop_columns'=>$choice('Kacheln am Desktop',['2'=>'Zwei Spalten','3'=>'Drei Spalten','4'=>'Vier Spalten']),
        'grid_gap'=>$choice('Abstand zwischen Kacheln',['compact'=>'8 px','normal'=>'16 px','airy'=>'32 px']),
        'mobile_menu'=>$choice('Menü auf schmalen Geräten',['early'=>'Früher einklappen (1240 px)','always'=>'Immer einklappen']),
        'mobile_columns'=>$choice('Kacheln auf Mobilgeräten',['1'=>'Eine Spalte','2'=>'Zwei Spalten ab 420 px']),
        'mobile_spacing'=>$choice('Seitlicher Rand auf Mobilgeräten',['compact'=>'8 px','comfortable'=>'16 px']),
        'card_ratio'=>$choice('Bildformat der Karten und Galerien',['original'=>'Originalformat','square'=>'1 : 1','classic'=>'4 : 3','wide'=>'16 : 9']),
        'card_fit'=>$choice('Einpassung von Karten- und Galeriebildern',['contain'=>'Vollständig zeigen','cover'=>'Rahmen ausfüllen (Beschnitt)']),
        'mobile_media'=>$choice('Beitragsbilder auf Mobilgeräten',['full'=>'Volle Inhaltsbreite','natural'=>'Natürliche Bildbreite']),
        'gallery_columns'=>$choice('Galeriespalten am Desktop',['2'=>'Zwei Spalten','3'=>'Drei Spalten','4'=>'Vier Spalten']),
        'caption_style'=>$choice('Bildunterschriften und Quellen',['compact'=>'Kompakt (12 px)','normal'=>'Normal (14 px)','contrast'=>'Deutlich abgesetzt (14 px)']),
    ];
}

/** Generate CSS strictly from validated stored values; never accept arbitrary CSS or a URL. */
function splitThemeDesignTokensCss(string $id,array $stored): string
{
    if(preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D',$id)!==1) return '';
    $schema=splitThemeDesignTokensSchema();$values=array_intersect_key($stored,$schema);
    if(!splitThemeSettingsValid($values,$schema)) return '';
    $values=array_filter($values,static fn(string $value):bool=>$value!=='theme');
    if($values===[]) return '';
    $s='body.starter.design-'.$id;$css='';
    $add=static function(string $selector,string $rule)use(&$css,$s):void{$css.=$s.$selector.'{'.$rule."}\n";};
    $media=static function(int $max,string $rules)use(&$css):void{$css.='@media(max-width:'.$max.'px){'.$rules."}\n";};
    $grids=' :is(.atlas-grid,.editorial-card-grid,.stone-card-grid,.kirmes-card-grid,.public-card-grid,.public-search-results--karten,.public-site-search-grid,.public-site-search-start-grid)';
    $classicGrid=' .content-list:not(.public-search-results--liste):not(.hypertext-entry-list)';
    $cards=' :is(.atlas-card,.public-card,.editorial-card-grid article,.stone-card,.kirmes-card,.public-search-card,.content-list article)';
    $images=' :is(.atlas-card img,.public-card img,.editorial-card-grid img,.stone-card img,.kirmes-card img,.public-search-card img,.content-list img,.public-gallery img)';
    $buttons=' :is(button,input[type="submit"],a.public-button,a.atlas-button,a.editorial-button,a.stone-button,a.kirmes-button)';
    $reading=' .starter-main :is(.article-body,.atlas-reading-body,.atlas-article-body,.editorial-article,.ed-editorial-article,.public-card,.atlas-card,.public-search-card)';
    if(isset($values['secondary_accent'])){
        $add('','--pub-secondary:'.$values['secondary_accent'].';');
        $add($cards,'border-color:var(--pub-secondary);');
        $add(' .starter-main :is(h2,.editorial-section-head,.stone-section-head)','text-decoration-line:underline;text-decoration-color:var(--pub-secondary);text-underline-offset:.25em;text-decoration-thickness:2px;');
    }
    if(isset($values['body_size'])){
        $size=match($values['body_size']){'14'=>'.875rem','16'=>'1rem','18'=>'1.125rem','20'=>'1.25rem'};
        $add('','--site-body-size:'.$size.';font-size:var(--site-body-size);');
        $add(' .starter-main :is(p,li,dt,dd,blockquote,label)','font-size:var(--site-body-size);');
        $add($reading,'font-size:var(--site-body-size);');
    }
    if(isset($values['body_line_height'])){
        $add('','--site-body-leading:'.$values['body_line_height'].';line-height:var(--site-body-leading);');
        $add(' .starter-main :is(p,li,dt,dd,blockquote)','line-height:var(--site-body-leading);');
        $add($reading,'line-height:var(--site-body-leading);');
    }
    if(isset($values['heading_scale'])){
        $sizes=match($values['heading_scale']){'compact'=>['1.75rem','1.375rem','1.125rem'],'balanced'=>['2.25rem','1.625rem','1.25rem'],'large'=>['3rem','2rem','1.5rem']};
        foreach($sizes as $n=>$size){$add(' .starter-main h'.($n+1),'font-size:'.$size.';overflow-wrap:anywhere;');}
    }
    if(isset($values['button_shape'])){
        $radius=match($values['button_shape']){'square'=>'0','soft'=>'.5rem','pill'=>'999px'};$add($buttons,'border-radius:'.$radius.';');
    }
    if(isset($values['link_style'])){
        $add(' .starter-main a:not(.public-button):not(.atlas-button):not(.editorial-button):not(.stone-button):not(.kirmes-button)','text-decoration:underline;text-underline-offset:.2em;'.($values['link_style']==='emphasis'?'font-weight:700;':''));
    }
    if(isset($values['page_gutter'])){
        $gutter=match($values['page_gutter']){'compact'=>'.5rem','normal'=>'1rem','wide'=>'2rem'};$add(' .starter-main','padding-inline:'.$gutter.';box-sizing:border-box;');
    }
    if(isset($values['desktop_columns'])){
        $count=$values['desktop_columns'];$css.='@media(min-width:901px){'.$s.$grids.'{grid-template-columns:repeat('.$count.',minmax(0,1fr));}'.$s.$classicGrid.'{display:grid;grid-template-columns:repeat('.$count.',minmax(0,1fr));}}' . "\n";
    }
    if(isset($values['grid_gap'])){
        $gap=match($values['grid_gap']){'compact'=>'.5rem','normal'=>'1rem','airy'=>'2rem'};foreach([$grids,$classicGrid,' .public-gallery'] as $grid)$add($grid,'gap:'.$gap.';');
    }
    if(isset($values['mobile_menu'])){
        $rules=$s.' > .header{flex-wrap:wrap;}'.$s.' .header .atlas-desktop-menu{display:none;}'.$s.' .header .atlas-mobile-menu{display:block;position:static;}'.$s.' .header .atlas-mobile-menu>summary{display:flex;align-items:center;min-height:44px;padding:.5rem .75rem;cursor:pointer;border:1px solid var(--pub-line-strong);background:var(--pub-surface);color:var(--pub-primary);}'.$s.' .header .public-header-actions{position:relative;}'.$s.' .header .atlas-mobile-menu[open]>nav{display:grid;position:absolute;right:0;left:auto;top:calc(100% + .4rem);width:min(17rem,calc(100vw - 2rem));max-width:calc(100vw - 2rem);background:var(--pub-surface);padding:.75rem;z-index:30;border:1px solid var(--pub-line-strong);box-shadow:var(--pub-shadow);gap:.35rem;}'.$s.' .header .atlas-mobile-menu[open]>nav a{min-height:44px;color:var(--pub-primary);overflow-wrap:anywhere;white-space:normal;}';
        if($values['mobile_menu']==='always')$css.=$rules."\n";else $media(1240,$rules);
    }
    if(isset($values['mobile_columns'])){
        $mobileRule=static fn(string $n):string=>$s.$grids.'{grid-template-columns:repeat('.$n.',minmax(0,1fr));}'.$s.$classicGrid.'{display:grid;grid-template-columns:repeat('.$n.',minmax(0,1fr));}';
        $media(760,$mobileRule($values['mobile_columns']));$media(419,$mobileRule('1'));
    }
    if(isset($values['mobile_spacing'])){
        $gutter=$values['mobile_spacing']==='compact'?'.5rem':'1rem';$media(760,$s.' .starter-main{width:100%;padding-inline:'.$gutter.';box-sizing:border-box;min-width:0;}');
    }
    if(isset($values['card_ratio'])){
        if($values['card_ratio']==='original')$add($images,'aspect-ratio:auto;width:100%;height:auto;max-height:none;object-fit:contain;');
        else{$ratio=match($values['card_ratio']){'square'=>'1 / 1','classic'=>'4 / 3','wide'=>'16 / 9'};$add($images,'aspect-ratio:'.$ratio.';width:100%;height:auto;max-height:none;object-fit:contain;');}
    }
    if(isset($values['card_fit'])) $add($images,'object-fit:'.$values['card_fit'].';');
    if(isset($values['mobile_media'])){
        $width=$values['mobile_media']==='full'?'100%':'auto';$media(760,$s.' .starter-main :is(.article-body,.atlas-reading-body,.atlas-article-body,.editorial-article,.ed-editorial-article) img{width:'.$width.';inline-size:'.$width.';max-width:100%;max-inline-size:100%;height:auto;object-fit:contain;}');
    }
    if(isset($values['gallery_columns']))$css.='@media(min-width:761px){'.$s.' .public-gallery{grid-template-columns:repeat('.$values['gallery_columns'].',minmax(0,1fr));}}' . "\n";
    if(isset($values['caption_style'])){
        $size=$values['caption_style']==='compact'?'.75rem':'.875rem';$add(' .starter-main :is(figcaption,.atlas-image-credit)','font-size:'.$size.';line-height:1.55;'.($values['caption_style']==='contrast'?'padding:.5rem;background:var(--pub-surface-soft);color:var(--pub-ink);border-inline-start:3px solid var(--pub-primary);':''));
    }
    return $css;
}