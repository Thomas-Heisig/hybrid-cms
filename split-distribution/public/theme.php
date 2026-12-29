<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'core' . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'split-runtime.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(405);
        header('Allow: GET');
        exit;
    }
    $preview = splitThemePreview();
    $id = $preview['id'] ?? splitThemeSelection();
    if ($id === null) {
        http_response_code(404);
        exit;
    }
    $catalog = splitThemeCatalog();
    $style = file_get_contents($catalog[$id]['stylesheet'], false, null, 0, 131073);
    if ($style === false || strlen($style) > 131072) {
        throw new SplitRuntimeException('Das Theme-Stylesheet ist nicht lesbar oder zu groß.');
    }
    header('Content-Type: text/css; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    $settings = splitThemeEffectiveSettings($id);
    if(($_GET['compatibility']??null)==='1'){
        require_once dirname(__DIR__).'/core/app/split-compatibility-presentation.php';
        $values=splitCompatibilityDesignOverrides($id);
        $scope='body.starter.design-'.$id.'.compatibility-presentation';
        $rule=static function(string $selector,string $css)use($scope):void{echo $scope.' '.$selector.'{'.$css."}\n";};
        $rule('.compatibility-main [hidden]','display:none!important;');
        $rule('.compatibility-main [data-compat-art] img','width:100%;height:auto;max-height:30rem;object-fit:contain;');
        if(isset($values['secondary_accent']))echo $scope.'{--accent:var(--pub-secondary);}'."\n";
        if(isset($values['width']))$rule('.compatibility-main',$values['width']==='standard'?'width:min(calc(100% - 2rem),68rem);max-width:68rem;':'width:min(calc(100% - 2rem),1280px);max-width:1280px;');
        if(isset($values['font']))$rule('.compatibility-main :is(p,li,dt,dd,blockquote,label)','font-family:var(--pub-font);');
        if(isset($values['body_size']))$rule('.compatibility-main :is(p,li,dt,dd,blockquote,label)','font-size:var(--site-body-size);');
        if(isset($values['body_line_height']))$rule('.compatibility-main :is(p,li,dt,dd,blockquote)','line-height:var(--site-body-leading);');
        if(isset($values['heading_scale'])){
            $sizes=match($values['heading_scale']){'compact'=>['1.75rem','1.375rem','1.125rem'],'balanced'=>['2.25rem','1.625rem','1.25rem'],'large'=>['3rem','2rem','1.5rem']};
            foreach($sizes as $n=>$size)$rule('.compatibility-main h'.($n+1),'font-size:'.$size.';overflow-wrap:anywhere;');
        }
        if(isset($values['button_shape']))$rule('.compatibility-main :is(button,input[type="submit"],a.button)','border-radius:'.match($values['button_shape']){'square'=>'0','soft'=>'.5rem','pill'=>'999px'}.';');
        if(isset($values['page_gutter']))$rule('.compatibility-main','padding-inline:'.match($values['page_gutter']){'compact'=>'.5rem','normal'=>'1rem','wide'=>'2rem'}.';box-sizing:border-box;');
        if(isset($values['section_spacing']))$rule('.compatibility-main > section','margin-block:'.($values['section_spacing']==='compact'?'.75rem':'2.5rem').';');
        if(isset($values['image_style']))$rule('.compatibility-main img','border-radius:'.($values['image_style']==='rounded'?'12px':'0').';');
        $cards='.compatibility-main :is([data-compat-grid]>article,.compatibility-related-posts .wiki-card)';
        if(isset($values['box_style']))$rule($cards,$values['box_style']==='outlined'?'border:1px solid var(--pub-primary);box-shadow:none;':'border:0;border-radius:14px;background:color-mix(in srgb,var(--pub-primary) 7%,var(--pub-surface));box-shadow:0 4px 18px rgba(0,0,0,.08);');
        if(($values['animation']??null)==='subtle'){echo '@media(prefers-reduced-motion:no-preference){';$rule($cards,'transition:transform .18s ease, box-shadow .18s ease;');$rule($cards.':hover','transform:translateY(-2px);box-shadow:0 7px 20px rgba(0,0,0,.12);');echo '}';}
        $gridRule=static function(string $css)use($scope):void{echo $scope.' .compatibility-main [data-compat-grid],'.$scope.' .compatibility-main .compatibility-related-posts .wiki-cards{'.$css."}\n";};
        if(isset($values['desktop_columns'])){echo '@media(min-width:901px){';$gridRule('display:grid;grid-template-columns:repeat('.$values['desktop_columns'].',minmax(0,1fr));');echo '}';}
        if(isset($values['grid_gap']))$gridRule('gap:'.match($values['grid_gap']){'compact'=>'.5rem','normal'=>'1rem','airy'=>'2rem'}.';');
        if(isset($values['home_layout'])&&$values['home_layout']==='list')$rule('.compatibility-main [data-compat-home-grid]','grid-template-columns:minmax(0,1fr);');
        if(isset($values['mobile_columns'])){echo '@media(max-width:760px){';$gridRule('display:grid;grid-template-columns:repeat('.$values['mobile_columns'].',minmax(0,1fr));');echo '}@media(max-width:419px){';$gridRule('grid-template-columns:minmax(0,1fr);');echo '}';}
        if(isset($values['mobile_spacing'])){echo '@media(max-width:760px){';$rule('.compatibility-main','padding-inline:'.($values['mobile_spacing']==='compact'?'.5rem':'1rem').';box-sizing:border-box;');echo '}';}
        if(isset($values['card_ratio']))$rule('.compatibility-main [data-compat-grid] img','aspect-ratio:'.match($values['card_ratio']){'original'=>'auto','square'=>'1 / 1','classic'=>'4 / 3','wide'=>'16 / 9'}.';width:100%;height:auto;object-fit:contain;');
        if(isset($values['card_fit']))$rule('.compatibility-main [data-compat-grid] img','object-fit:'.$values['card_fit'].';');
        if(isset($values['mobile_media'])){echo '@media(max-width:760px){';$rule('.compatibility-main img','width:'.($values['mobile_media']==='full'?'100%':'auto').';max-width:100%;height:auto;');echo '}';}
        exit;
    }
    $schema = $catalog[$id]['config_schema'];
    $accent = $settings['accent'] ?? $schema['accent']['default'];
    $background = $settings['background'] ?? $schema['background']['default'];
    $font = $settings['font'] ?? $schema['font']['default'];
    $headingFont = $settings['heading_font'] ?? 'theme';
    $width = $settings['width'] ?? $schema['width']['default'];
    $header = $settings['header'] ?? $schema['header']['default'];
    $headerPosition = $settings['header_position'] ?? 'normal';
    $navigationAlignment = $settings['navigation_alignment'] ?? 'right';
    $navigationStyle = $settings['navigation_style'] ?? 'plain';
    $footerLayout = $settings['footer_layout'] ?? 'standard';
    $boxStyle = $settings['box_style'] ?? 'theme';
    $imageStyle = $settings['image_style'] ?? 'theme';
    $sectionSpacing = $settings['section_spacing'] ?? 'standard';
    $homeLayout = $settings['home_layout'] ?? 'grid';
    $animation = $settings['animation'] ?? 'off';
    echo $style . "\nbody.starter.design-" . $id . " { --pub-primary: " . $accent
        . "; --pub-bg: " . $background
        . "; --pub-font: " . ($font === 'serif' ? 'Georgia, serif' : 'system-ui, sans-serif')
        . "; --site-nav-radius: " . ($navigationStyle === 'pills' ? '999px' : '0')
        . "; --site-image-radius: " . ($imageStyle === 'rounded' ? '12px' : ($imageStyle === 'square' ? '0' : ''))
        . "; }\n"
        . (($settings['logo'] ?? '') !== '' && ($settings['logo'] ?? '') !== 'none' ? 'body.starter.design-' . $id
            . ' .header .brand::before { display: none; } body.starter.design-' . $id
            . ' .site-logo { width: auto; height: 2.5rem; max-width: 7rem; object-fit: contain; }' . "\n" : '')
        . ($width === 'wide' ? 'body.starter.design-' . $id . ' .starter-main { '
            . ($id === 'heimatatlas' ? 'width: 100%; max-width: none' : 'width: min(calc(100% - 2rem), 1280px); max-width: 1280px')
            . '; }' . "\n" : '')
        . ($header === 'compact' ? 'body.starter.design-' . $id . ' > .header { min-height: 3rem; padding-top: .35rem; padding-bottom: .35rem; }' . "\n" : '')
        . ($headerPosition === 'sticky' ? 'body.starter.design-' . $id . ' > .header { position: sticky; top: 0; z-index: 20; }' . "\n" : '')
        . ($navigationAlignment === 'center'
            ? 'body.starter.design-' . $id . ' > .header { justify-content: center; flex-wrap: wrap; } body.starter.design-' . $id . ' .public-nav { margin-left: 0; }' . "\n"
            : ($navigationAlignment === 'left'
                ? 'body.starter.design-' . $id . ' .public-nav { margin-left: 0; margin-right: auto; }' . "\n" : ''))
        . ($navigationStyle === 'pills'
            ? 'body.starter.design-' . $id . ' .public-nav a { padding: .35rem .65rem; border-radius: 999px; }' . "\n"
            : ($navigationStyle === 'underline'
                ? 'body.starter.design-' . $id . ' .public-nav a { border-radius: 0; text-decoration: underline; text-underline-offset: .35em; }' . "\n" : ''))
        . ($footerLayout === 'compact'
            ? 'body.starter.design-' . $id . ' > .starter-footer { padding-block: .55rem; gap: .5rem; }' . "\n" : '')
        . ($sectionSpacing === 'compact'
            ? 'body.starter.design-' . $id . ' .atlas-home { gap: .7rem; } body.starter.design-' . $id . ' .atlas-grid { gap: .55rem; }' . "\n"
            : ($sectionSpacing === 'airy'
                ? 'body.starter.design-' . $id . ' .atlas-home { gap: 2rem; } body.starter.design-' . $id . ' .atlas-grid { gap: 1.5rem; }' . "\n" : ''))
        . ($id === 'heimatatlas' && $homeLayout === 'list'
            ? 'body.starter.design-heimatatlas .atlas-home .atlas-grid { grid-template-columns: 1fr; }' . "\n" : '')
        . ($boxStyle === 'outlined'
            ? 'body.starter.design-' . $id . ' .content-list article, body.starter.design-' . $id . ' .atlas-card { border: 1px solid var(--pub-primary); box-shadow: none; }' . "\n"
            : ($boxStyle === 'soft'
                ? 'body.starter.design-' . $id . ' .content-list article, body.starter.design-' . $id . ' .atlas-card { border: 0; border-radius: 14px; background: color-mix(in srgb, var(--pub-primary) 7%, var(--pub-surface, white)); box-shadow: 0 4px 18px rgba(0,0,0,.08); }' . "\n" : ''))
        . ($imageStyle !== 'theme'
            ? 'body.starter.design-' . $id . ' .content-list img, body.starter.design-' . $id . ' .atlas-card img { border-radius: var(--site-image-radius); }' . "\n" : '')
        . ($animation === 'subtle'
            ? '@media (prefers-reduced-motion: no-preference) { body.starter.design-' . $id
                . ' .content-list article, body.starter.design-' . $id . ' .atlas-card { transition: transform .18s ease, box-shadow .18s ease; }'
                . ' body.starter.design-' . $id . ' .content-list article:hover, body.starter.design-' . $id
                . ' .atlas-card:hover { transform: translateY(-2px); box-shadow: 0 7px 20px rgba(0,0,0,.12); } }' . "\n" : '');
    $selector = 'body.starter.design-' . $id;

    if ($headingFont !== 'theme') {
        echo $selector . ' .starter-main :is(h1,h2,h3,h4,h5,h6) { font-family: '
            . ($headingFont === 'serif' ? 'Georgia, serif' : 'system-ui, sans-serif') . "; }\n";
    }
    if ($sectionSpacing !== 'standard') {
        $gap = $sectionSpacing === 'compact' ? '.55rem' : '1.8rem';
        echo $selector . ' :is(.content-list,.stone-card-grid,.hypertext-index,.kirmes-card-grid,.public-search-results) { gap:' . $gap . "; }\n"
            . $selector . ' .hypertext-entry-list>li { margin-block-end:' . $gap . "; }\n";
    }
    if ($imageStyle !== 'theme') {
        echo $selector . ' :is(.starter-main article img,.stone-card img,.stone-stage img,.hypertext-hero img,.hypertext-entry-list img,.kirmes-welcome img,.public-search-card img)'
            . " { border-radius:var(--site-image-radius); }\n";
    }
    if ($boxStyle === 'outlined') {
        echo $selector . ' :is(.stone-card,.hypertext-entry-list>li,.public-search-card) { border:1px solid var(--pub-primary);box-shadow:none;padding:.75rem; }' . "\n";
    } elseif ($boxStyle === 'soft') {
        echo $selector . ' :is(.stone-card,.hypertext-entry-list>li,.public-search-card) { border:0;border-radius:14px;background:color-mix(in srgb,var(--pub-primary) 7%,var(--pub-surface,white));box-shadow:0 4px 18px rgba(0,0,0,.08);padding:.75rem; }' . "\n";
    }
    if ($animation === 'subtle') {
        echo '@media(prefers-reduced-motion:no-preference){' . $selector . ' :is(.stone-card,.hypertext-entry-list>li,.public-search-card){transition:transform .18s ease,box-shadow .18s ease;}'
            . $selector . ' :is(.stone-card,.hypertext-entry-list>li,.public-search-card):hover{transform:translateY(-2px);box-shadow:0 7px 20px rgba(0,0,0,.12);}}' . "\n";
    }
    // A selected navigation alignment applies to the actual desktop and mobile links, not just the shell.
    if ($navigationAlignment !== 'right') {
        echo $selector . ' .atlas-desktop-menu .public-nav { justify-content:'
            . ($navigationAlignment === 'center' ? 'center' : 'flex-start') . "; }\n";
    }
    $palette = splitThemePalette($id, $settings['palette'] ?? '');
    if ($palette !== null) {
        echo 'body.starter.design-' . $id . ' { --pub-surface:' . $palette['surface'] . '; --pub-ink:' . $palette['ink']
            . '; --pub-line:' . $palette['line'] . '; --pub-line-strong:' . $palette['line']
            . '; --pub-primary-dark:' . $palette['dark'] . '; --klar-header:' . $palette['header']
            . '; --klar-header-ink:' . $palette['header_ink'] . "; }\n";
    }
    if (in_array($id, ['zahlenforum', 'werkportraet', 'steinwerk', 'www1991', 'webkirmes'], true)) {
        $space = match ($sectionSpacing) {
            'compact' => 'clamp(1rem, 3vw, 2.5rem)',
            'airy' => 'clamp(3rem, 8vw, 7rem)',
            default => 'clamp(2rem, 6vw, 5.25rem)',
        };
        echo 'body.starter.design-' . $id . ' { --ed-section-space: ' . $space . "; }\n";
    }
    if ($id === 'heimatatlas') {
        $tone = match ($settings['image_tone'] ?? 'warm') {
            'original' => 'none',
            'muted' => 'saturate(.55) contrast(.94)',
            'sepia' => 'sepia(.52) saturate(.72) contrast(.91)',
            default => 'sepia(.18) saturate(.72) contrast(.92)',
        };
        echo 'body.starter.design-heimatatlas { --atlas-image-tone: ' . $tone . "; }\n";
        $coverFilter = match ($settings['cover_art'] ?? 'drawing') {
            'original' => 'none',
            'toned' => $tone,
            default => 'url("assets/atlas-cover-drawing.svg?v=2#drawing")',
        };
        echo 'body.starter.design-heimatatlas { --atlas-cover-filter: ' . $coverFilter . "; }\n";
        $pages = null;
        foreach (['hero_image' => '--atlas-hero-image', 'landscape_art' => '--atlas-landscape-image'] as $key => $property) {
            $value = $settings[$key] ?? '';
            if ($value !== '' && $value !== 'none' && !str_starts_with($value, 'asset:')
                && !str_starts_with($value, 'siteasset:')) {
                $pages ??= splitPublishedPages();
            }
            $imageUrl = splitThemeMediaUrl($value, $pages ?? []);
            echo 'body.starter.design-heimatatlas { ' . $property . ': '
                . ($imageUrl === null ? 'none' : 'url("' . $imageUrl . '")') . "; }\n";
        }
    }
    if ($id === 'theme-builder') echo splitThemeBuilderCss($settings);
    $storedOverrides = splitThemeLayeredOverrides($catalog[$id], splitThemePresentationStored($id, $catalog[$id]));
    echo splitThemeDesignTokensCss($id, $storedOverrides);
    echo splitThemeCustomCss($id, $storedOverrides['custom_css'] ?? '');
} catch (Throwable $error) {
    splitHttpError($error);
}
