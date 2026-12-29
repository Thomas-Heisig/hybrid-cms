<?php
declare(strict_types=1);

/** Theme-specific declarative regions and portable child-profile authoring. */
function splitThemeBuilderSchema(): array
{
    $choice = static fn(string $label, string $default, array $choices): array =>
        ['label'=>$label,'type'=>'choice','default'=>$default,'choices'=>$choices];
    $schema = [
        'builder_hero_layout'=>$choice('Bühnenaufteilung','left',['left'=>'Text links, Bild rechts','right'=>'Bild links, Text rechts','center'=>'Zentriert, Bild darunter']),
        'builder_card_layout'=>$choice('Inhaltskarten','grid',['grid'=>'Kachelraster','list'=>'Einspaltige Liste']),
        'builder_article_width'=>$choice('Lesebreite der Beiträge','reading',['reading'=>'Konzentrierte Lesespalte','full'=>'Volle Inhaltsbreite']),
        'builder_header_layout'=>$choice('Aufteilung des Kopfbereichs','inline',['inline'=>'Logo und Menü in einer Reihe','stacked'=>'Logo über dem Menü']),
        'builder_footer_layout'=>$choice('Aufteilung der Fußzeile','inline',['inline'=>'Nebeneinander','stacked'=>'Untereinander']),
        'builder_intro_title'=>['label'=>'Überschrift der Textregion','type'=>'text','default'=>'Über diese Website'],
        'builder_intro_text'=>['label'=>'Textregion','type'=>'text','default'=>''],
        'builder_cta_title'=>['label'=>'Titel der Aktionsregion','type'=>'text','default'=>'Mehr entdecken'],
        'builder_cta_label'=>['label'=>'Linktext der Aktionsregion','type'=>'text','default'=>'Alle Inhalte ansehen'],
        'builder_cta_target'=>$choice('Ziel der Aktionsregion','all',['all'=>'Alle Inhalte','search'=>'Suche','topics'=>'Themen','contact'=>'Kontakt, falls verfügbar']),
    ];
    $regions=['hero'=>'Bühne mit Titel und Bild','discover'=>'Website-Bausteine / Themen','projects'=>'Projekte und Leistungen',
        'recent'=>'Neue Beiträge','collections'=>'Sammlungen','intro'=>'Textregion','cta'=>'Aktionsregion','none'=>'Leer'];
    foreach (['hero','discover','projects','recent','collections'] as $index=>$default) {
        $schema['builder_slot_'.($index+1)]=$choice('Startseite: Region '.($index+1),$default,$regions);
    }
    return $schema;
}

function splitThemeBuilderCss(array $settings): string
{
    $scope='body.starter.design-theme-builder';
    $css='';
    if (($settings['width']??'wide')==='standard') $css.=$scope.' .starter-main{width:min(calc(100% - 2rem),68rem);max-width:68rem;}';
    if (($settings['builder_article_width']??'reading')==='full') $css.=$scope."{--builder-article-width:100%;}\n";
    if (($settings['builder_header_layout']??'inline')==='stacked') {
        $css.=$scope.' > .header{flex-direction:column;align-items:center;}'.$scope.' > .header .atlas-desktop-menu{margin-inline:0;}'."\n";
    }
    if (($settings['builder_footer_layout']??'inline')==='stacked') {
        $css.=$scope.' > .starter-footer{flex-direction:column;align-items:flex-start;}'."\n";
    }
    return $css;
}

/** Compose regions using only published pages, validated site cards and known internal routes. */
function splitRenderThemeBuilderHome(array $site, array $pages, array $settings): void
{
    $schema=splitThemeBuilderSchema();
    $order=[];
    for ($i=1;$i<=5;$i++) {
        $key='builder_slot_'.$i;$slot=$settings[$key]??$schema[$key]['default'];
        if ($slot!=='none' && isset($schema[$key]['choices'][$slot]) && !in_array($slot,$order,true)) $order[]=$slot;
    }
    $data=splitSpecializedThemeContent($pages);
    $heading=trim($settings['hero_title']??'') ?: $site['site_name'];
    $description=trim($settings['hero_intro']??'') ?: ($site['site_description']??'');
    $heroEnabled=($settings['hero']??'on')==='on' && in_array('hero',$order,true);
    $heroFirst=$heroEnabled && ($order[0]??null)==='hero';
    $cardMode=($settings['builder_card_layout']??'grid')==='list'?'list':'grid';
    echo '<div class="builder-home builder-cards-'.h($cardMode).'">';
    if (!$heroFirst) echo '<h1>'.h($heroEnabled?$site['site_name']:$heading).'</h1>';
    $rendered=0;
    foreach ($order as $slot) {
        if ($slot==='hero' && $heroEnabled) {
            [$imageUrl,$media]=splitSpecializedThemeHeroImage($pages,$settings);
            $headingTag=$heroFirst?'h1':'h2';
            $layout=$settings['builder_hero_layout']??'left';
            echo '<section class="builder-region builder-hero builder-hero--'.h($layout).'" data-builder-region="hero">'
                .'<div class="builder-hero-copy">';
            if (trim($settings['hero_label']??'')!=='') echo '<p class="editorial-kicker">'.h($settings['hero_label']).'</p>';
            echo '<'.$headingTag.'>'.h($heading).'</'.$headingTag.'>';
            if ($description!=='') echo '<p class="lead">'.h($description).'</p>';
            echo '<a class="editorial-button" href="'.($pages !== [] ? 'index.php?ansicht=alle' : 'suche.php').'">'.h(trim($settings['hero_button']??'')?:'Entdecken').'</a></div>'
                .'<div class="builder-hero-art">';
            if ($media!==null) echo splitRenderPublicMedia($media,compactCredit:true);
            elseif ($imageUrl!==null) echo '<img src="'.h($imageUrl).'" alt="" fetchpriority="high">';
            else echo '<div class="builder-placeholder" aria-hidden="true">'.h(trim($settings['hero_art_text']??'')?:'✦').'</div>';
            if (trim($settings['hero_art_caption']??'')!=='') echo '<p>'.h($settings['hero_art_caption']).'</p>';
            echo '</div></section>';$rendered++;continue;
        }
        $cards=[];$title='';
        switch ($slot) {
            case 'discover':
                if (($settings['discover']??'on')==='on') {
                    $cards=$data['cards'];$title=trim($settings['discover_title']??'')?:($data['elements']['home_heading']??'')?:'Themen entdecken';
                }
                break;
            case 'projects':
                $cards=array_map('splitEditorialPageCard',array_slice(array_values(array_filter($pages,
                    static fn(array $p):bool=>in_array($p['role_key'],['project','service'],true))),0,12));
                $title='Projekte und Leistungen';break;
            case 'recent':
                if (($settings['recent']??'on')==='on') {
                    $cards=$data['recent'];$title=trim($settings['recent_title']??'')?:'Neue Beiträge';
                }
                break;
            case 'collections':
                if (($settings['discover']??'on')==='on') {
                    $cards=$data['archive']?:array_map('splitEditorialPageCard',array_slice(array_values(array_filter($pages,
                        static fn(array $p):bool=>$p['role_key']==='collection')),0,12));
                    $title=($data['elements']['archive_heading']??'')?:'Sammlungen';
                }
                break;
            case 'intro':
                $text=trim($settings['builder_intro_text']??'');
                if ($text!=='') {
                    echo '<section class="builder-region builder-copy" data-builder-region="intro"><h2>'
                        .h($settings['builder_intro_title']??'Über diese Website').'</h2><p>'.h($text).'</p></section>';
                    $rendered++;
                }
                break;
            case 'cta':
                $target=match($settings['builder_cta_target']??'all'){
                    'search'=>'suche.php','topics'=>'index.php?ansicht=themen',
                    'contact'=>splitContactPublicLinkAvailable($site['site_id'])?'contact.php':'index.php?ansicht=alle',
                    default=>'index.php?ansicht=alle'};
                echo '<section class="builder-region builder-cta" data-builder-region="cta"><h2>'
                    .h($settings['builder_cta_title']??'Mehr entdecken').'</h2><a href="'.h($target).'">'
                    .h($settings['builder_cta_label']??'Alle Inhalte ansehen').'</a></section>';$rendered++;break;
        }
        if ($cards!==[]) {
            echo '<div class="builder-region" data-builder-region="'.h($slot).'">';
            splitRenderEditorialCards($cards,$title,'builder-'.$slot,$title,false);
            echo '</div>';$rendered++;
        }
    }
    if ($rendered===0) echo '<p>'.($pages !== [] ? '<a href="index.php?ansicht=alle">Alle veröffentlichten Inhalte ansehen</a>' : splitL('content.none')).'</p>';
    echo '</div>';
}

/** Portable design data deliberately excludes copy and media from a particular site. */
function splitThemeBuilderPortableProfile(array $profile,array $catalog): array
{
    $schema=$catalog[$profile['extends']]['config_schema']??[];
    $profile['defaults']=array_filter($profile['defaults'],static fn($value,$key):bool=>
        isset($schema[$key]) && in_array($schema[$key]['type'],['choice','color','css'],true) && $key!=='child_template',ARRAY_FILTER_USE_BOTH);
    return ['schema_version'=>1,'format'=>'hybrid-cms-theme-profile','profile'=>$profile];
}

function splitThemeBuilderReadPortable(string $json,array $catalog,string $siteId):array
{
    if(strlen($json)>SPLIT_THEME_CHILD_BYTES)throw new InvalidArgumentException('Theme-Paket ist zu groß.');
    try{$data=json_decode($json,true,16,JSON_THROW_ON_ERROR);}catch(JsonException $error){throw new InvalidArgumentException('Ungültiges Theme-Paket.',0,$error);}
    if(!is_array($data)||count($data)!==3||($data['schema_version']??null)!==1
        ||($data['format']??null)!=='hybrid-cms-theme-profile'||!is_array($data['profile']??null)){
        throw new InvalidArgumentException('Ungültiges Theme-Paket.');
    }
    $validated=splitThemeValidateChildren(['schema_version'=>1,'site_id'=>$siteId,'profiles'=>[$data['profile']]],$siteId,$catalog);
    $profile=reset($validated);
    if(splitThemeBuilderPortableProfile($profile,$catalog)['profile']!==$profile){
        throw new InvalidArgumentException('Theme-Paket enthält Website-Inhalte oder Medienverweise.');
    }
    return $profile;
}
