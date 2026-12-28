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
    $storedOverrides = splitThemeSettings()[$id] ?? [];
    echo splitThemeDesignTokensCss($id, $storedOverrides);
    echo splitThemeCustomCss($id, $storedOverrides['custom_css'] ?? '');
} catch (Throwable $error) {
    splitHttpError($error);
}
