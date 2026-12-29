<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/core/app/split-runtime.php';

function builderProfileLink(string $parent,string $reference):string
{
    return 'admin-theme-builder.php?base='.rawurlencode($parent).'&profile='.rawurlencode($reference);
}

function builderMediaChoices():array
{
    $choices=[''=>'Standardbild','none'=>'Kein Bild'];
    foreach(splitPublishedPages() as $page) {
        foreach($page['public_media'] as $image) {
            $choices[$image['media_id']]=$image['title']?:$image['media_id'];
        }
    }
    $directory=splitRuntimeRoot().'/public/assets';
    if(is_dir($directory)&&!is_link($directory)) {
        foreach(new FilesystemIterator($directory,FilesystemIterator::SKIP_DOTS) as $entry) {
            $name=$entry->getFilename();
            if($entry->isFile()&&!$entry->isLink()&&preg_match('/\A[a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp)\z/D',$name)===1) {
                $choices['asset:'.$name]=$name.' · öffentliche Website-Datei';
            }
        }
    }
    $siteAssets=splitRuntimeRoot().'/content-data/site-assets';
    if(is_dir($siteAssets)&&!is_link($siteAssets)){
        foreach(new FilesystemIterator($siteAssets,FilesystemIterator::SKIP_DOTS) as $entry){
            $name=$entry->getFilename();
            if(splitThemeSiteAssetPath($name)!==null)$choices['siteasset:'.$name]=$name.' · Website-Daten';
        }
    }
    return $choices;
}

function builderRenderSettings(array $schema,array $overrides,array $media):void
{
    $groups=[
        'Grundgestaltung'=>['accent','background','secondary_accent','palette','font','heading_font','body_size','body_line_height','heading_scale','width','page_gutter'],
        'Kopf, Navigation und Fuß'=>['header','header_position','navigation_alignment','navigation_style','footer_layout','builder_header_layout','builder_footer_layout','mobile_menu','logo','favicon'],
        'Startseite und Regionen'=>['hero','hero_title','hero_intro','hero_image','hero_label','hero_button','hero_art_text','hero_art_caption','discover','discover_title','recent','recent_title','home_layout',
            'builder_hero_layout','builder_card_layout','builder_slot_1','builder_slot_2','builder_slot_3','builder_slot_4','builder_slot_5','builder_intro_title','builder_intro_text','builder_cta_title','builder_cta_label','builder_cta_target',
            'discover_slot_1','discover_slot_2','discover_slot_3','discover_slot_4'],
        'Raster, Bilder und Lesbarkeit'=>['builder_article_width','desktop_columns','mobile_columns','grid_gap','mobile_spacing','box_style','button_shape','link_style','section_spacing','image_style','card_ratio','card_fit','mobile_media','gallery_columns','caption_style','reader_controls','reader_size_default','reader_contrast_default','animation'],
        'Eigene CSS-Regeln'=>['custom_css'],
    ];
    $known=array_merge(...array_values($groups));
    $groups['Weitere Theme-Einstellungen']=array_values(array_diff(array_keys($schema),$known,['child_template']));
    foreach($groups as $title=>$keys) {
        $keys=array_values(array_intersect($keys,array_keys($schema)));
        if($keys===[])continue;
        echo '<details'.($title==='Grundgestaltung'?' open':' data-cms-advanced').'><summary>'.h($title).'</summary><div class="theme-config">';
        foreach($keys as $key) {
            $field=$schema[$key];$value=$overrides[$key]??$field['default'];
            echo '<fieldset><legend>'.h($field['label']).'</legend><label><input type="checkbox" name="include['
                .h($key).']" value="1"'.(array_key_exists($key,$overrides)?' checked':'').'> Eigenen Wert speichern</label>';
            $name='values['.h($key).']';$label=' aria-label="'.h($field['label']).'"';
            if($field['type']==='color') echo '<input type="color" name="'.$name.'" value="'.h($value).'"'.$label.'>';
            elseif($field['type']==='text') echo '<textarea rows="2" name="'.$name.'" maxlength="500"'.$label.'>'.h($value).'</textarea>';
            elseif($field['type']==='css') echo '<textarea name="'.$name.'" rows="8" maxlength="'.SPLIT_THEME_CUSTOM_CSS_MAX_BYTES.'"'.$label.'>'.h($value).'</textarea><p>Nur validierte Gestaltungsregeln, keine Skripte oder externen URLs.</p>';
            else {
                $choices=$field['type']==='media'?$media:$field['choices'];
                echo '<select name="'.$name.'"'.$label.'>';
                if(!isset($choices[$value])) echo '<option selected value="'.h($value).'">Nicht verfügbar: '.h($value).'</option>';
                foreach($choices as $option=>$optionLabel) echo '<option value="'.h((string)$option).'"'.((string)$option===$value?' selected':'').'>'.h($optionLabel).'</option>';
                echo '</select>';
            }
            echo '<small>Ohne Haken gilt die Basisvorlage.</small></fieldset>';
        }
        echo '</div></details>';
    }
}

try {
    splitSecurityHeaders(true);
    $site=splitSiteInstance();$user=splitCurrentUser();
    if($user===null)redirect('login.php');
    if($user['role_key']!=='admin'){http_response_code(403);exit('Nur Admins dürfen Themes erstellen.');}
    $method=$_SERVER['REQUEST_METHOD']??'';
    if(!in_array($method,['GET','POST'],true)){http_response_code(405);header('Allow: GET, POST');exit;}
    $catalog=splitThemeCatalog();$settings=splitThemeSettings();
    $base=$_GET['base']??'theme-builder';
    if(!is_string($base)||!isset($catalog[$base])){http_response_code(400);exit('Unbekannte Basisvorlage.');}
    $error='';
    if($method==='GET'&&array_key_exists('download',$_GET)){
        $reference=$_GET['download'];
        if(!is_string($reference)||!isset($catalog[$base]['child_templates'][$reference])){http_response_code(404);exit('Vorlage nicht gefunden.');}
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="theme-'.str_replace('@','-',$reference).'.json"');
        echo json_encode(splitThemeBuilderPortableProfile($catalog[$base]['child_templates'][$reference],$catalog),
            JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit;
    }
    if($method==='POST'){
        checkCsrf();
        try{
            $action=$_POST['action']??null;$postedBase=$_POST['base']??null;
            $expectedCatalog=$_POST['child_revision']??null;$expectedSettings=$_POST['revision']??null;
            if(!is_string($action)||!is_string($postedBase)||!isset($catalog[$postedBase])
                ||!is_string($expectedCatalog)||!is_string($expectedSettings))throw new InvalidArgumentException('Ungültige Builder-Anfrage.');
            $base=$postedBase;
            if($action==='apply'){
                $reference=$_POST['reference']??null;
                if(!is_string($reference)||!isset($catalog[$base]['child_templates'][$reference])
                    ||!hash_equals($catalog[$base]['child_templates_revision'],$expectedCatalog)){
                    throw new InvalidArgumentException('Die Vorlage ist nicht mehr aktuell. Bitte neu laden.');
                }
                $overrides=($_POST['replace']??null)==='1'?[]:($settings[$base]??[]);
                $overrides['child_template']=$reference;
                splitSaveThemeSettings($base,$overrides,$expectedSettings,$user['user_id']);
                redirect(splitThemeSelection()===$base?builderProfileLink($base,$reference).'&selected=1'
                    :'admin-theme.php?confirm='.rawurlencode($base));
            }
            if($action==='import'){
                $json=$_POST['package']??null;
                if(!is_string($json))throw new InvalidArgumentException('Ungültiges Theme-Paket.');
                $profile=splitThemeBuilderReadPortable($json,$catalog,$site['site_id']);
                if($profile['extends']!==$base)throw new InvalidArgumentException('Bitte die zum Paket passende Basisvorlage wählen.');
                $id=$profile['id'];$name=$profile['name'];$version=$profile['version'];$layouts=$profile['layouts'];$overrides=$profile['defaults'];
            }elseif($action==='create'){
                $id=$_POST['child_id']??null;$name=$_POST['child_name']??null;$version=$_POST['child_version']??null;
                $layouts=$_POST['layouts']??[];$include=$_POST['include']??[];$values=$_POST['values']??[];
                if(!is_string($id)||!is_string($name)||!is_string($version)||!is_array($layouts)||!is_array($include)||!is_array($values)){
                    throw new InvalidArgumentException('Ungültige Theme-Einstellungen.');
                }
                $schema=$catalog[$base]['config_schema'];unset($schema['child_template']);
                if(array_diff_key($include,$schema)!==[]||array_diff_key($values,$schema)!==[])throw new InvalidArgumentException('Unbekannte Theme-Einstellung.');
                $overrides=[];$media=null;
                foreach($include as $key=>$enabled){
                    if($enabled!=='1'||!is_string($values[$key]??null))throw new InvalidArgumentException('Ungültiger Override.');
                    $value=$schema[$key]['type']==='color'?strtolower($values[$key]):$values[$key];
                    if($schema[$key]['type']==='media'){
                        $media??=builderMediaChoices();
                        if(!array_key_exists($value,$media))throw new InvalidArgumentException('Nur veröffentlichte Bilder oder geprüfte Website-Dateien verwenden.');
                    }
                    $overrides[$key]=$value;
                }
                if(!splitThemeSettingsValid($overrides,$schema))throw new InvalidArgumentException('Mindestens eine Theme-Einstellung ist ungültig.');
            }else throw new InvalidArgumentException('Unbekannte Aktion.');
            splitSaveThemeChildTemplate($base,$id,$name,$version,$layouts,$expectedCatalog,$expectedSettings,$user['user_id'],$overrides);
            redirect(builderProfileLink($base,$id.'@'.$version).'&saved=1');
        }catch(InvalidArgumentException $exception){http_response_code(400);$error=$exception->getMessage();}
    }
    $theme=$catalog[$base];
    $profileReference=$_GET['profile']??null;
    if($profileReference!==null&&(!is_string($profileReference)||!isset($theme['child_templates'][$profileReference]))){
        http_response_code(400);$error='Diese Kindvorlage ist nicht verfügbar.';$profileReference=null;
    }
    $profile=$profileReference===null?null:$theme['child_templates'][$profileReference];
    $defaults=$profile['defaults']??[];$layouts=$profile['layouts']??[];
    $next='1.0.0';
    if($profile!==null){
        $parts=explode('.',$profile['version']);
        if((int)$parts[2]<999)$next=$parts[0].'.'.$parts[1].'.'.((int)$parts[2]+1);
        else $next='';
    }
    // Preserve safe entered values after validation error instead of silently clearing the form.
    if($error!==''&&($action??null)==='create'&&is_array($include??null)&&is_array($values??null)){
        $defaults=[];
        foreach($include as $key=>$enabled){if($enabled==='1'&&is_string($key)&&isset($theme['config_schema'][$key])&&is_string($values[$key]??null))$defaults[$key]=mb_strcut($values[$key],0,SPLIT_THEME_CUSTOM_CSS_MAX_BYTES,'UTF-8');}
        $layouts=is_array($_POST['layouts']??null)?$_POST['layouts']:[];
    }
    $fields='<input type="hidden" name="csrf" value="'.h(csrfToken()).'"><input type="hidden" name="base" value="'.h($base).'">'
        .'<input type="hidden" name="revision" value="'.h(splitThemeSettingsRevision($settings)).'">'
        .'<input type="hidden" name="child_revision" value="'.h($theme['child_templates_revision']).'">';
    splitHtmlStart($site,'Themes',true);
    echo '<script src="assets/theme-builder-authoring.js" defer></script><div class="theme-page"><header><p class="theme-eyebrow">Website · Gestaltung</p><h1>Theme Builder</h1>'
        .'<p>Erstelle eigene Themes aus jeder Vorlage. Neue Versionen sind unveränderlich gespeichert und werden nicht automatisch aktiviert.</p>'
        .'<nav aria-label="Gestaltung"><a href="admin-theme.php">Alle Themes</a> · <a href="admin-theme.php?live_preview=theme-builder#live-preview">Builder-Basis ansehen</a>'
        .' · <a href="admin-website.php">Website-Bausteine</a> · <a href="admin-templates.php">Seitenvorlagen</a>';
    if(is_file(__DIR__.'/admin-performance.php')&&!is_link(__DIR__.'/admin-performance.php'))echo ' · <a href="admin-performance.php">Ausgabe, Vor-Rendering und Cache</a>';
    echo '</nav></header>';
    if($error!=='')echo '<p role="alert">'.h($error).'</p>';
    elseif(($_GET['saved']??null)==='1')echo '<p role="status">Neue Theme-Version gespeichert. Die öffentliche Website ist unverändert. Prüfe nun die echte Vorschau.</p>';
    elseif(($_GET['selected']??null)==='1')echo '<p role="status">Kindvorlage für die aktive Basisvorlage ausgewählt.</p>';
    echo '<section class="theme-panel"><h2>1 · Basis auswählen</h2><form method="get" action="admin-theme-builder.php"><label>Basisvorlage <select name="base">';
    foreach($catalog as $id=>$item)echo '<option value="'.h($id).'"'.($id===$base?' selected':'').'>'.h($item['name']).'</option>';
    echo '</select></label><button type="submit">Basis öffnen</button></form>';
    if($base==='theme-builder')echo '<p>Die neue Builder-Basis enthält frei kombinierbare Regionen auf der Startseite. Doppelte Regionen werden einmal dargestellt; nicht gefüllte Regionen bleiben aus.</p>';
    echo '</section>';
    if($theme['child_templates_invalid'])echo '<p role="alert">Der Kindvorlagen-Katalog ist ungültig. Bestehende Basisvorlagen bleiben verfügbar; bitte zuerst den Katalog wiederherstellen.</p>';
    if($profile!==null){
        echo '<section class="theme-panel"><h2>Gespeichert: '.h($profile['name']).' · v'.h($profile['version']).'</h2>'
            .'<p>Die echte Vorschau zeigt die gewählte Version ohne bisherige individuelle Website-Overrides und ohne Aktivierung.</p>'
            .'<p><a target="_blank" rel="noopener noreferrer" href="'.h(splitThemePreviewUrl($base,false,$profileReference)).'">Echte Website-Vorschau öffnen</a> · '
            .'<a href="admin-theme-builder.php?base='.rawurlencode($base).'&amp;download='.rawurlencode($profileReference).'">Portables Theme herunterladen</a></p>'
            .'<p><a href="'.h(builderProfileLink($base,$profileReference).'&viewport=desktop#builder-preview').'">Desktop-Vorschau einblenden</a> · '
            .'<a href="'.h(builderProfileLink($base,$profileReference).'&viewport=mobile#builder-preview').'">Mobil-Vorschau einblenden</a></p>';
        $viewport=$_GET['viewport']??null;
        if(in_array($viewport,['desktop','mobile'],true)){
            echo '<div id="builder-preview" class="theme-live-viewport theme-live-viewport--'.h($viewport).'"><iframe title="'
                .h('Theme-Vorschau · '.$profile['name']).'" src="'.h(splitThemePreviewUrl($base,true,$profileReference))
                .'" sandbox="allow-same-origin" referrerpolicy="no-referrer" loading="lazy"></iframe></div>';
        }
        echo '<form method="post">'.$fields.'<input type="hidden" name="action" value="apply"><input type="hidden" name="reference" value="'.h($profileReference).'">'
            .'<label><input type="checkbox" name="replace" value="1"> Vorhandene individuelle Website-Overrides für diese Basis entfernen (nur das Design, nicht die Inhalte)</label>'
            .'<p>'.(splitThemeSelection()===$base?'Die ausgewählte Version wirkt nach Bestätigung dieses Formulars auf die öffentliche Darstellung.':'Die Kindvorlage wird ausgewählt; die Basis-Aktivierung erfolgt danach über die normale Theme-Freigabe.').'</p>'
            .'<button type="submit">Diese Theme-Version auswählen</button></form></section>';
    }
    if(!$theme['child_templates_invalid']){
        echo '<section class="theme-panel"><h2>2 · Gestaltung und Vorlagen</h2><p>Beim Ändern eines Werts wird seine Übernahme automatisch aktiviert. Entferne den Haken, um den Basiswert beizubehalten. Ohne JavaScript bitte den Haken selbst setzen.</p><form method="post">'.$fields
            .'<input type="hidden" name="action" value="create"><label>Kennung <input name="child_id" required maxlength="63" pattern="[a-z][a-z0-9-]{0,62}" value="'.h(($error!==''&&is_string($_POST['child_id']??null)?$_POST['child_id']:($profile['id']??''))).'"></label>'
            .'<label>Name <input name="child_name" required maxlength="120" value="'.h(($error!==''&&is_string($_POST['child_name']??null)?$_POST['child_name']:($profile['name']??''))).'"></label>'
            .'<label>Version <input name="child_version" required maxlength="11" pattern="[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}" value="'.h(($error!==''&&is_string($_POST['child_version']??null)?$_POST['child_version']:$next)).'"></label>';
        builderRenderSettings($theme['config_schema'],$defaults,builderMediaChoices());
        echo '<details data-cms-advanced><summary>Seitentyp-Vorlagen</summary><p>Die Standarddarstellung ist nur für Inhalte ohne explizites Layout wirksam.</p>';
        foreach(splitContentTypeLabels() as $role=>$label){
            echo '<label>'.h($label).' <select name="layouts['.h($role).']"><option value="">Basisvorlage</option>';
            foreach(SPLIT_CONTENT_LAYOUT_TYPES as $layout=>$layoutLabel)echo '<option value="'.h($layout).'"'.(($layouts[$role]??null)===$layout?' selected':'').'>'.h($layoutLabel).'</option>';
            echo '</select></label>';
        }
        echo '</details><p><button type="submit">Als neue Theme-Version speichern</button></p></form></section>';
        echo '<section class="theme-panel"><h2>3 · Portables Theme importieren</h2><p>Importiert ausschließlich Designwerte und Vorlagen, keine Inhaltsdaten, privaten Medien oder Programme. Die passende Basis muss oben gewählt sein.</p><form method="post">'.$fields
            .'<input type="hidden" name="action" value="import"><label>Theme-JSON<textarea name="package" rows="8" maxlength="'.SPLIT_THEME_CHILD_BYTES.'" required></textarea></label><button type="submit">Als neue Version importieren</button></form></section>';
    }
    echo '<section class="theme-panel"><h2>Alle eigenen Theme-Versionen</h2><ul>';
    foreach($catalog as $id=>$entry) foreach($entry['child_templates'] as $reference=>$row){
        echo '<li><a href="'.h(builderProfileLink($id,$reference)).'">'.h($row['name']).' · v'.h($row['version']).'</a> · '.h($entry['name'])
            .(($settings[$id]['child_template']??null)===$reference?' · ausgewählt':'').'</li>';
    }
    echo '</ul></section></div>';
    splitHtmlEnd('',true);
}catch(Throwable $error){splitHttpError($error);}
