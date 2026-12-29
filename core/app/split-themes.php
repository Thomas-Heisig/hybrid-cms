<?php
declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-site-config.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-content-types.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-theme-design-tokens.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-theme-custom-css.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-theme-children.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-theme-builder.php';

function splitThemeCatalog(): array
{
    $root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'themes';
    if (!is_dir($root) || is_link($root)) {
        throw new SplitRuntimeException('Das Core-Theme-Verzeichnis fehlt.');
    }
    $themes = [];
    foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            throw new SplitRuntimeException('Das Theme-Verzeichnis enthält einen ungültigen Eintrag.');
        }
        $id = $entry->getFilename();
        $manifestPath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'manifest.json';
        $stylePath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'theme.css';
        $releasePath = $entry->getPathname() . DIRECTORY_SEPARATOR . 'release.json';
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $id) !== 1
            || is_link($manifestPath) || !is_file($manifestPath) || !is_readable($manifestPath)
            || is_link($stylePath) || !is_file($stylePath) || !is_readable($stylePath)
            || is_link($releasePath) || !is_file($releasePath) || !is_readable($releasePath)) {
            throw new SplitRuntimeException('Ein Core-Theme-Paket ist ungültig.');
        }
        $bytes = file_get_contents($manifestPath, false, null, 0, 16385);
        $styleSize = filesize($stylePath);
        if ($bytes === false || strlen($bytes) > 16384 || $styleSize === false || $styleSize > 131072) {
            throw new SplitRuntimeException('Ein Core-Theme-Paket ist nicht lesbar oder zu groß.');
        }
        $manifest = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || count($manifest) !== 6
            || array_diff(array_keys($manifest), ['schema', 'id', 'name', 'version', 'description', 'config_schema']) !== []
            || ($manifest['schema'] ?? null) !== 2 || ($manifest['id'] ?? null) !== $id
            || !is_string($manifest['name'] ?? null) || trim($manifest['name']) === ''
            || strlen($manifest['name']) > 120 || !mb_check_encoding($manifest['name'], 'UTF-8')
            || !is_string($manifest['version'] ?? null)
            || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $manifest['version']) !== 1
            || !is_string($manifest['description'] ?? null) || strlen($manifest['description']) > 500
            || !mb_check_encoding($manifest['description'], 'UTF-8')
            || !is_array($manifest['config_schema'] ?? null)
            || !splitThemeSchemaValid($manifest['config_schema'])) {
            throw new SplitRuntimeException('Ein Core-Theme-Manifest ist ungültig.');
        }
        $sharedSchema = splitThemeSharedSchema();
        if ($id !== 'heimatatlas') {
            $sharedSchema['language_default']['default'] = 'all';
        }
        $manifest['config_schema'] = array_replace($manifest['config_schema'], $sharedSchema);
        if ($id === 'heimatatlas') {
            $manifest['config_schema'] += splitThemeAtlasSchema();
        }
        if ($id === 'theme-builder') {
            $manifest['config_schema'] += splitThemeBuilderSchema();
        }
        if (in_array($id, ['klar', 'nordlicht'], true)) {
            $manifest['config_schema']['palette'] = ['label' => 'Farbvariante Klar', 'type' => 'choice',
                'default' => $id === 'nordlicht' ? 'forest' : 'cool',
                'choices' => ['cool' => 'Klar · kühl', 'forest' => 'Nordlicht · Waldgrün',
                    'warm' => 'Klar · warmer Sand', 'mono' => 'Klar · graphit']];
        }
        $manifest['stylesheet'] = $stylePath;
        $manifest['selectable'] = $id !== 'nordlicht';
        $manifest['release'] = splitThemeReadRelease($releasePath, $manifest['version']);
        $themes[$id] = $manifest;
    }
    // Existing Nordlicht installations use the same stylesheet, retaining their own defaults and stored overrides.
    if (isset($themes['klar'], $themes['nordlicht'])) {
        $themes['nordlicht']['stylesheet'] = $themes['klar']['stylesheet'];
        $themes['nordlicht']['name'] = 'Klar · Nordlicht (Bestand)';
        $themes['nordlicht']['alias_of'] = 'klar';
    }
    // All existing theme IDs and trusted renderers stay unchanged. Child profiles
    // are separate, version-pinned settings and layout defaults owned by this site.
    $children = splitThemeReadChildren($themes);
    foreach ($themes as $id => &$theme) {
        $theme['child_templates'] = array_filter($children['profiles'],
            static fn(array $profile): bool => $profile['extends'] === $id);
        $theme['child_templates_invalid'] = $children['invalid'];
        $theme['child_templates_revision'] = $children['revision'];
        $choices = [SPLIT_THEME_CHILD_PARENT => 'Nur Basisvorlage'];
        foreach ($theme['child_templates'] as $reference => $profile) {
            $choices[$reference] = $profile['name'] . ' · v' . $profile['version'];
        }
        $theme['config_schema']['child_template'] = ['label' => 'Kindvorlage (Vererbung)', 'type' => 'choice',
            'default' => SPLIT_THEME_CHILD_PARENT, 'choices' => $choices];
    }
    unset($theme);
    ksort($themes);
    return $themes;
}

function splitSelectableThemeCatalog(): array
{
    return array_filter(splitThemeCatalog(), static fn(array $theme): bool => $theme['selectable']);
}

function splitThemePalette(string $id, string $palette): ?array
{
    if (!in_array($id, ['klar', 'nordlicht'], true)) {
        return null;
    }
    $palettes = [
        'cool' => ['accent'=>'#155e75','background'=>'#f3f6f7','font'=>'sans','surface'=>'#ffffff','ink'=>'#172a32','header'=>'#ffffff','header_ink'=>'#172a32','line'=>'#dce5e8','dark'=>'#104555'],
        'forest' => ['accent'=>'#215b47','background'=>'#f4f0e7','font'=>'serif','surface'=>'#fffdf8','ink'=>'#24352e','header'=>'#193a31','header_ink'=>'#ffffff','line'=>'#d3c8b3','dark'=>'#173c30'],
        'warm' => ['accent'=>'#86532e','background'=>'#f7f0e6','font'=>'serif','surface'=>'#fffdf9','ink'=>'#30251e','header'=>'#fffdf9','header_ink'=>'#30251e','line'=>'#dfd0bc','dark'=>'#623b20'],
        'mono' => ['accent'=>'#454c52','background'=>'#f2f2f2','font'=>'sans','surface'=>'#ffffff','ink'=>'#242629','header'=>'#303439','header_ink'=>'#ffffff','line'=>'#d1d1d1','dark'=>'#292d31'],
    ];
    return $palettes[$palette] ?? $palettes[$id === 'nordlicht' ? 'forest' : 'cool'];
}

function splitThemeSharedSchema(): array
{
    return [
        'logo' => ['label' => 'Logo', 'type' => 'media', 'default' => ''],
        'favicon' => ['label' => 'Favicon', 'type' => 'media', 'default' => ''],
        'heading_font' => ['label' => 'Überschriftenschrift', 'type' => 'choice', 'default' => 'theme',
            'choices' => ['theme' => 'Theme-Standard', 'sans' => 'Serifenlos', 'serif' => 'Serifen']],
        'header_position' => ['label' => 'Kopfbereich-Position', 'type' => 'choice', 'default' => 'normal',
            'choices' => ['normal' => 'Normal', 'sticky' => 'Beim Scrollen sichtbar']],
        'navigation_alignment' => ['label' => 'Menüposition', 'type' => 'choice', 'default' => 'right',
            'choices' => ['left' => 'Links', 'center' => 'Mittig', 'right' => 'Rechts']],
        'navigation_style' => ['label' => 'Menüart', 'type' => 'choice', 'default' => 'plain',
            'choices' => ['plain' => 'Textlinks', 'pills' => 'Kompakte Schaltflächen', 'underline' => 'Unterstrichen']],
        'footer_layout' => ['label' => 'Fußzeile', 'type' => 'choice', 'default' => 'standard',
            'choices' => ['standard' => 'Standard', 'compact' => 'Kompakt']],
        'box_style' => ['label' => 'Boxendesign', 'type' => 'choice', 'default' => 'theme',
            'choices' => ['theme' => 'Theme-Standard', 'outlined' => 'Klar umrandet', 'soft' => 'Weiche Flächen']],
        'image_style' => ['label' => 'Bildform', 'type' => 'choice', 'default' => 'theme',
            'choices' => ['theme' => 'Theme-Standard', 'square' => 'Eckig', 'rounded' => 'Abgerundet']],
        'section_spacing' => ['label' => 'Abstand zwischen Bereichen', 'type' => 'choice', 'default' => 'standard',
            'choices' => ['compact' => 'Kompakt', 'standard' => 'Standard', 'airy' => 'Großzügig']],
        'reader_controls' => ['label' => 'Lesedarstellung im Kopfbereich', 'type' => 'choice', 'default' => 'on',
            'choices' => ['on' => 'Anzeigen', 'off' => 'Ausblenden']],
        'reader_size_default' => ['label' => 'Vorgabe Schriftgröße', 'type' => 'choice', 'default' => '100',
            'choices' => ['100' => 'Standard (100 %)', '125' => 'Größer (125 %)', '150' => 'Sehr groß (150 %)', '200' => 'Maximal (200 %)']],
        'reader_contrast_default' => ['label' => 'Vorgabe Kontrast', 'type' => 'choice', 'default' => 'normal',
            'choices' => ['normal' => 'Designstandard', 'high' => 'Hoher Kontrast']],
        'animation' => ['label' => 'Bewegungseffekte', 'type' => 'choice', 'default' => 'off',
            'choices' => ['off' => 'Aus', 'subtle' => 'Dezent beim Darüberfahren']],
        'language_selector' => ['label' => 'Auswahl der Inhaltssprache', 'type' => 'choice', 'default' => 'off',
            'choices' => ['off' => 'Ausblenden', 'on' => 'Anzeigen']],
        'language_default' => ['label' => 'Vorgabe für Inhaltssprache', 'type' => 'choice', 'default' => 'browser',
            'choices' => ['browser' => 'Browsersprache', 'site' => 'Website-Sprache', 'all' => 'Alle Sprachen']],
    ] + splitThemeDesignTokensSchema() + splitThemeCustomCssSchema();
}

function splitThemeAtlasSchema(): array
{
    $choices = ['places' => 'Orte und Bauwerke', 'chronology' => 'Zeitreise', 'topics' => 'Themen',
        'stories' => 'Geschichten', 'legends' => 'Sagen und Märchen', 'sources' => 'Quellen und Belege',
        'collections' => 'Sammlungen'];
    $settings = [
        'topics_workshop' => ['label' => 'Themenübersicht: Mitmachwerkstatt anzeigen', 'type' => 'choice',
            'default' => 'off', 'choices' => ['off' => 'Aus', 'on' => 'An']],
        'topics_workshop_title' => ['label' => 'Mitmachwerkstatt: Kartentitel', 'type' => 'text', 'default' => 'Themenwerkstatt'],
        'topics_workshop_intro' => ['label' => 'Mitmachwerkstatt: Kurzbeschreibung', 'type' => 'text',
            'default' => 'Gemeinsam forschen, Hinweise und Quellen beitragen.'],
        'home_layout' => ['label' => 'Startseitenkarten', 'type' => 'choice', 'default' => 'grid',
            'choices' => ['grid' => 'Kachelraster', 'list' => 'Kompakte Liste']],
        'cover_art' => ['label' => 'Beitragsbilder und Vorschauen', 'type' => 'choice',
            'default' => 'drawing', 'choices' => ['drawing' => 'Monochrome Zeichnung aus dem Original',
                'toned' => 'Ruhige Fotografie', 'original' => 'Originalfarben']],
        'image_tone' => ['label' => 'Bildstimmung (nur Darstellung, Original bleibt unverändert)', 'type' => 'choice',
            'default' => 'warm', 'choices' => ['original' => 'Originalfarben', 'warm' => 'Warmes, ruhiges Papier',
                'muted' => 'Dezent entsättigt', 'sepia' => 'Historischer Sepiaton']],
    ];
    foreach (['places', 'chronology', 'topics', 'stories'] as $index => $default) {
        $settings['discover_slot_' . ($index + 1)] = ['label' => 'Spurensuche: Einstieg ' . ($index + 1),
            'type' => 'choice', 'default' => $default, 'choices' => $choices];
    }
    return $settings;
}

function splitThemeReadRelease(string $path, string $installedVersion): array
{
    $bytes = file_get_contents($path, false, null, 0, 16385);
    if ($bytes === false || strlen($bytes) > 16384) {
        throw new SplitRuntimeException('Die Theme-Releaseinformationen sind nicht lesbar.');
    }
    $release = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($release) || count($release) !== 5 || ($release['schema'] ?? null) !== 1
        || !array_key_exists('min_core', $release) || !array_key_exists('max_core', $release)
        || !array_key_exists('deprecation', $release)
        || !is_array($release['changelog'] ?? null) || !array_is_list($release['changelog'])
        || count($release['changelog']) < 1 || count($release['changelog']) > 50) {
        throw new SplitRuntimeException('Die Theme-Releaseinformationen sind ungültig.');
    }
    foreach (['min_core', 'max_core'] as $field) {
        if ($release[$field] !== null && (!is_string($release[$field])
            || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $release[$field]) !== 1)) {
            throw new SplitRuntimeException('Der Core-Kompatibilitätsbereich ist ungültig.');
        }
    }
    if (($release['min_core'] !== null && $release['max_core'] !== null
            && version_compare($release['min_core'], $release['max_core'], '>'))
        || ($release['deprecation'] !== null && (!is_string($release['deprecation'])
            || strlen($release['deprecation']) > 500 || !mb_check_encoding($release['deprecation'], 'UTF-8')))) {
        throw new SplitRuntimeException('Die Theme-Releaseinformationen sind ungültig.');
    }
    foreach ($release['changelog'] as $change) {
        if (!is_array($change) || count($change) !== 3 || !is_string($change['version'] ?? null)
            || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $change['version']) !== 1
            || !is_bool($change['breaking'] ?? null) || !is_string($change['note'] ?? null)
            || trim($change['note']) === '' || strlen($change['note']) > 500
            || !mb_check_encoding($change['note'], 'UTF-8')) {
            throw new SplitRuntimeException('Ein Theme-Changelog-Eintrag ist ungültig.');
        }
    }
    if ($release['changelog'][0]['version'] !== $installedVersion) {
        throw new SplitRuntimeException('Die Theme-Version stimmt nicht mit dem Changelog überein.');
    }
    return $release;
}

function splitThemeCoreRelease(): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-private-config.php';
    $installed = null;
    $manifestPath = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'release-manifest.json';
    if (is_link($manifestPath)) {
        throw new SplitRuntimeException('Das Core-Release-Manifest darf kein symbolischer Link sein.');
    }
    if (is_file($manifestPath)) {
        $bytes = file_get_contents($manifestPath, false, null, 0, 16385);
        if ($bytes === false || strlen($bytes) > 16384) {
            throw new SplitRuntimeException('Das Core-Release-Manifest ist nicht lesbar.');
        }
        $manifest = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !array_key_exists('coreVersion', $manifest)
            || ($manifest['coreVersion'] !== null && (!is_string($manifest['coreVersion'])
                || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $manifest['coreVersion']) !== 1))) {
            throw new SplitRuntimeException('Die installierte Core-Version ist ungültig.');
        }
        $installed = $manifest['coreVersion'];
    }
    $path = splitPrivateConfigFile('theme-releases.json');
    if ($path === null) {
        return ['installed' => $installed, 'available' => null];
    }
    $bytes = file_get_contents($path, false, null, 0, 16385);
    if ($bytes === false || strlen($bytes) > 16384) {
        throw new SplitRuntimeException('Die verfügbaren Core-Releases sind nicht lesbar.');
    }
    $available = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    if (!is_array($available) || ($available['schema'] ?? null) !== 1
        || !is_string($available['core_version'] ?? null)
        || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $available['core_version']) !== 1
        || !is_array($available['themes'] ?? null) || count($available['themes']) > 100) {
        throw new SplitRuntimeException('Die verfügbaren Core-Releases sind ungültig.');
    }
    foreach ($available['themes'] as $id => $version) {
        if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/D', $id) !== 1
            || !is_string($version) || preg_match('/\A[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\z/D', $version) !== 1) {
            throw new SplitRuntimeException('Eine verfügbare Theme-Version ist ungültig.');
        }
    }
    return ['installed' => $installed, 'available' => $available];
}

function splitThemeCoreCompatibility(?string $installed, array $release): string
{
    if ($installed === null || ($release['min_core'] === null && $release['max_core'] === null)) {
        return 'unknown';
    }
    if (($release['min_core'] !== null && version_compare($installed, $release['min_core'], '<'))
        || ($release['max_core'] !== null && version_compare($installed, $release['max_core'], '>'))) {
        return 'outside';
    }
    return 'within';
}

function splitThemeSchemaValid(array $schema): bool
{
    $choices = ['font' => ['sans', 'serif'], 'width' => ['standard', 'wide'], 'header' => ['standard', 'compact'],
        'hero' => ['on', 'off'], 'discover' => ['on', 'off'], 'recent' => ['on', 'off'],
        'language_selector' => ['off', 'on'], 'language_default' => ['browser', 'site', 'all']];
    $base = ['accent', 'background', 'font', 'width', 'header'];
    $atlas = array_merge($base, ['logo', 'hero_image', 'hero_title', 'hero_intro', 'hero_label', 'hero_button',
        'discover_title', 'recent_title', 'hero', 'discover', 'recent']);
    $editorial = array_merge($atlas, ['hero_art_text', 'hero_art_caption']);
    $atlasLanguage = array_merge($atlas, ['language_selector', 'language_default']);
    $atlasAssets = array_merge($atlasLanguage, ['places_title', 'place_art', 'story_art', 'landscape_art',
        'placeholder_1', 'placeholder_2', 'placeholder_3']);
    $atlasNavigation = array_merge($atlasAssets, ['source_link_label', 'timeline_anchors']);
    if (array_keys($schema) !== $base && array_keys($schema) !== $atlas
        && array_keys($schema) !== $atlasLanguage && array_keys($schema) !== $atlasAssets
        && array_keys($schema) !== $atlasNavigation && array_keys($schema) !== $editorial) {
        return false;
    }
    foreach ($schema as $key => $field) {
        if (!is_array($field) || !is_string($field['label'] ?? null) || trim($field['label']) === ''
            || strlen($field['label']) > 120 || !mb_check_encoding($field['label'], 'UTF-8')) {
            return false;
        }
        if (in_array($key, ['accent', 'background'], true)) {
            if (($field['type'] ?? null) !== 'color' || !is_string($field['default'] ?? null)
                || preg_match('/\A#[0-9a-f]{6}\z/D', $field['default']) !== 1) {
                return false;
            }
        } elseif (in_array($key, ['hero_title', 'hero_intro', 'hero_label', 'hero_button', 'discover_title', 'recent_title',
            'places_title', 'source_link_label', 'timeline_anchors', 'hero_art_text', 'hero_art_caption'], true)) {
            if (($field['type'] ?? null) !== 'text' || !is_string($field['default'] ?? null)
                || strlen($field['default']) > 500 || !mb_check_encoding($field['default'], 'UTF-8')) {
                return false;
            }
        } elseif (in_array($key, ['logo', 'hero_image', 'place_art', 'story_art', 'landscape_art',
            'placeholder_1', 'placeholder_2', 'placeholder_3'], true)) {
            if (($field['type'] ?? null) !== 'media' || ($field['default'] ?? null) !== '') {
                return false;
            }
        } elseif (($field['type'] ?? null) !== 'choice' || !is_array($field['choices'] ?? null)
            || array_keys($field['choices']) !== $choices[$key]
            || !in_array($field['default'] ?? null, $choices[$key], true)
            || count(array_filter($field['choices'], static fn($label): bool =>
                !is_string($label) || trim($label) === '' || strlen($label) > 120 || !mb_check_encoding($label, 'UTF-8'))) > 0) {
            return false;
        }
    }
    return true;
}

function splitThemeSettingsValid(array $settings, array $schema): bool
{
    if (array_diff(array_keys($settings), array_keys($schema)) !== []) {
        return false;
    }
    foreach ($settings as $key => $value) {
        if (!is_string($value)) {
            return false;
        }
        $valid = match ($schema[$key]['type']) {
            'color' => preg_match('/\A#[0-9a-f]{6}\z/D', $value) === 1,
            'choice' => $key === 'child_template'
                ? splitThemeChildReferenceValid($value) : array_key_exists($value, $schema[$key]['choices']),
            'text' => strlen($value) <= 500 && mb_check_encoding($value, 'UTF-8'),
            'css' => splitThemeCustomCssValid($value),
            'media' => in_array($value, ['', 'none'], true) || preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1
                || preg_match('/\A(?:asset|siteasset):[a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp)\z/D', $value) === 1,
            default => false,
        };
        if (!$valid) {
            return false;
        }
    }
    return true;
}

function splitThemeSiteAssetPath(string $name): ?string
{
    if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp)\z/D', $name) !== 1) {
        return null;
    }
    $root = splitRuntimeRoot();
    $content = $root . DIRECTORY_SEPARATOR . 'content-data';
    $directory = $content . DIRECTORY_SEPARATOR . 'site-assets';
    if (is_link($content) || is_link($directory) || !is_dir($directory)) {
        return null;
    }
    $resolvedContent = realpath($content);
    $resolvedDirectory = realpath($directory);
    if ($resolvedContent === false || $resolvedDirectory === false) {
        return null;
    }
    $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $contentPrefix = rtrim($resolvedContent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $inside = PHP_OS_FAMILY === 'Windows'
        ? strncasecmp($resolvedContent, $rootPrefix, strlen($rootPrefix)) === 0
            && strncasecmp($resolvedDirectory, $contentPrefix, strlen($contentPrefix)) === 0
        : strncmp($resolvedContent, $rootPrefix, strlen($rootPrefix)) === 0
            && strncmp($resolvedDirectory, $contentPrefix, strlen($contentPrefix)) === 0;
    $path = $resolvedDirectory . DIRECTORY_SEPARATOR . $name;
    return $inside && !is_link($path) && is_file($path) && is_readable($path) ? $path : null;
}

function splitThemeAssetUrl(string $value): ?string
{
    if (preg_match('/\Asiteasset:([a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp))\z/D', $value, $match) === 1) {
        if (splitThemeSiteAssetPath($match[1]) === null) {
            error_log('Konfigurierte Website-Bilddatei ist nicht verfügbar: ' . $match[1]);
            return null;
        }
        $url = 'theme-asset.php?name=' . rawurlencode($match[1]);
        // A saved-but-not-selected child profile may contain a site-owned image.
        // Its image route requires the exact same authenticated profile signature.
        if (isset($_GET['theme_profile'], $_GET['theme_preview'])) {
            $preview = splitThemePreview();
            if (isset($preview['profile'])) $url .= '&' . $preview['query'];
        }
        return $url;
    }
    if (preg_match('/\Aasset:([a-z0-9][a-z0-9_-]{0,100}\.(?:png|jpg|webp))\z/D', $value, $match) !== 1) {
        return null;
    }
    $path = splitRuntimeRoot() . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets'
        . DIRECTORY_SEPARATOR . $match[1];
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        error_log('Konfigurierte öffentliche Theme-Datei ist nicht verfügbar: ' . $match[1]);
        return null;
    }
    return 'assets/' . $match[1];
}

function splitThemeMediaUrl(string $value, array $pages): ?string
{
    if ($value === '' || $value === 'none') {
        return null;
    }
    if (str_starts_with($value, 'asset:') || str_starts_with($value, 'siteasset:')) {
        return splitThemeAssetUrl($value);
    }
    foreach ($pages as $page) {
        foreach ($page['public_media'] as $image) {
            if ($image['media_id'] === $value) {
                return 'media.php?id=' . rawurlencode($image['media_id']) . '&file=' . rawurlencode($image['file_id']);
            }
        }
    }
    error_log('Konfiguriertes Theme-Medium ist nicht öffentlich verfügbar.');
    return null;
}

/** An authenticated, version-pinned profile preview does not use or overwrite live overrides. */
function splitThemePresentationStored(string $id, array $theme): array
{
    if (isset($_GET['theme_profile'], $_GET['theme_preview'])) {
        $preview = splitThemePreview();
        if (($preview['id'] ?? null) === $id && isset($preview['profile'])
            && isset($theme['child_templates'][$preview['profile']])) {
            return ['child_template' => $preview['profile']];
        }
    }
    return splitThemeSettings()[$id] ?? [];
}

function splitThemeEffectiveSettings(string $id): array
{
    $catalog = splitThemeCatalog();
    if (!isset($catalog[$id])) {
        throw new InvalidArgumentException('Das gewählte Theme ist nicht installiert.');
    }
    $defaults = array_map(static fn(array $field): string => $field['default'], $catalog[$id]['config_schema']);
    $stored = splitThemeLayeredOverrides($catalog[$id], splitThemePresentationStored($id, $catalog[$id]));
    $palette = splitThemePalette($id, $stored['palette'] ?? $defaults['palette'] ?? '');
    if ($palette !== null) {
        $defaults = array_replace($defaults, array_intersect_key($palette, array_flip(['accent','background','font'])));
    }
    return array_replace($defaults, $stored);
}

function splitThemeSelectionPath(): string
{
    return splitSiteConfigFile('theme-selection.json');
}

function splitThemeSelectionState(): array
{
    $path = splitThemeSelectionPath();
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Theme-Auswahl darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return ['theme_id' => null, 'previous_theme_id' => null, 'activated_at' => null, 'actor_id' => null,
            'pending_change' => null];
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 4097) : false;
    if ($bytes === false || strlen($bytes) > 4096) {
        throw new SplitRuntimeException('Die Theme-Auswahl ist nicht lesbar.');
    }
    $state = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($state) || ($state['site_id'] ?? null) !== splitSiteConfig()['site_id']
        || !in_array($state['schema_version'] ?? null, [1, 2, 3], true)
        || !array_key_exists('theme_id', $state)) {
        throw new SplitRuntimeException('Die gespeicherte Theme-Auswahl ist ungültig.');
    }
    $state += ['previous_theme_id' => null, 'activated_at' => null, 'actor_id' => null, 'pending_change' => null];
    $catalog = splitThemeCatalog();
    foreach (['theme_id', 'previous_theme_id'] as $key) {
        if ($state[$key] !== null && (!is_string($state[$key]) || !isset($catalog[$state[$key]]))) {
            throw new SplitRuntimeException('Die gespeicherte Theme-Auswahl verweist auf ein fehlendes Core-Paket.');
        }
    }
    if (($state['activated_at'] !== null && (!is_string($state['activated_at'])
            || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/D', $state['activated_at']) !== 1))
        || ($state['actor_id'] !== null && (!is_string($state['actor_id'])
            || preg_match('/\A[a-f0-9]{32}\z/D', $state['actor_id']) !== 1))) {
        throw new SplitRuntimeException('Die Aktivierungsdaten des Themes sind ungültig.');
    }
    $pending = $state['pending_change'];
    if ($pending !== null) {
        if (!is_array($pending) || !array_key_exists('target', $pending) || !array_key_exists('previous', $pending)
            || $pending['previous'] !== $state['theme_id']
            || ($pending['target'] !== null && (!is_string($pending['target']) || !isset($catalog[$pending['target']])))
            || !in_array($pending['status'] ?? null, ['pending', 'approved'], true)
            || !is_string($pending['requester'] ?? null)
            || preg_match('/\A[a-f0-9]{32}\z/D', $pending['requester']) !== 1
            || !array_key_exists('approver', $pending)
            || ($pending['approver'] !== null && (!is_string($pending['approver'])
                || preg_match('/\A[a-f0-9]{32}\z/D', $pending['approver']) !== 1
                || $pending['approver'] === $pending['requester']))
            || !array_key_exists('scheduled_at', $pending)
            || ($pending['scheduled_at'] !== null && (!is_string($pending['scheduled_at'])
                || !splitThemeValidTimestamp($pending['scheduled_at'])))
            || ($pending['status'] === 'approved' && $pending['scheduled_at'] === null)
            || ($pending['status'] === 'pending' && $pending['approver'] !== null)) {
            throw new SplitRuntimeException('Der geplante Theme-Wechsel ist ungültig.');
        }
        if ($pending['status'] === 'approved' && $pending['scheduled_at'] <= gmdate('Y-m-d\TH:i:s\Z')) {
            $state['previous_theme_id'] = $state['theme_id'];
            $state['theme_id'] = $pending['target'];
            $state['activated_at'] = $pending['scheduled_at'];
            $state['actor_id'] = $pending['requester'];
            $state['pending_change'] = null;
        }
    }
    return $state;
}

function splitThemeValidTimestamp(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    return $date !== false && $date->format('Y-m-d\TH:i:s\Z') === $value;
}

function splitThemeStateJson(array $state, string $siteId): string
{
    return json_encode(['schema_version' => 3, 'site_id' => $siteId, 'theme_id' => $state['theme_id'],
        'previous_theme_id' => $state['previous_theme_id'], 'activated_at' => $state['activated_at'],
        'actor_id' => $state['actor_id'], 'pending_change' => $state['pending_change']],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
}

function splitThemeSelection(): ?string
{
    return splitThemeSelectionState()['theme_id'];
}

function splitSaveThemeSelection(?string $themeId, ?string $expected, string $actorId): void
{
    if (splitSiteConfig()['require_theme_approval']) {
        throw new InvalidArgumentException('Dieser Theme-Wechsel benötigt eine Freigabe durch eine zweite Person.');
    }
    $catalog = splitThemeCatalog();
    if ($themeId !== null && !isset($catalog[$themeId])) {
        throw new InvalidArgumentException('Das gewählte Theme ist nicht installiert.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $previous = null;
    $now = gmdate('Y-m-d\TH:i:s\Z');
    splitAtomicSiteConfigUpdate(splitThemeSelectionPath(), 'theme-selection', static function () use (
        $cms, $siteId, $actorId, $themeId, $expected, $catalog, $now, &$previous
    ): ?string {
        $state = splitThemeSelectionState();
        $previous = $state['theme_id'];
        if ($previous !== $expected) {
            throw new InvalidArgumentException('Die Theme-Auswahl wurde geändert. Bitte neu laden.');
        }
        if ($previous === $themeId) {
            return null;
        }
        if ($state['pending_change'] !== null) {
            throw new InvalidArgumentException('Bitte den offenen Theme-Wechsel zuerst zurückziehen.');
        }
        $details = ['previous' => $previous, 'previous_version' => $previous === null ? null : $catalog[$previous]['version'],
            'theme' => $themeId, 'version' => $themeId === null ? null : $catalog[$themeId]['version']];
        splitRecordAudit($cms, $siteId, $actorId, 'theme.change_requested', 'theme', $themeId ?? 'none', $details, $now);
        $state['theme_id'] = $themeId;
        $state['previous_theme_id'] = $previous;
        $state['activated_at'] = $now;
        $state['actor_id'] = $actorId;
        return splitThemeStateJson($state, $siteId);
    }, static function () use ($cms, $siteId, $actorId, $themeId, $catalog, $now, &$previous): void {
        splitRecordAudit($cms, $siteId, $actorId, 'theme.changed', 'theme', $themeId ?? 'none',
            ['previous' => $previous, 'previous_version' => $previous === null ? null : $catalog[$previous]['version'],
                'theme' => $themeId, 'version' => $themeId === null ? null : $catalog[$themeId]['version']], $now);
    });
}

function splitThemeRequestChange(?string $target, ?string $expected, ?string $scheduledAt, string $actorId): void
{
    $catalog = splitThemeCatalog();
    if (($target !== null && !isset($catalog[$target]))
        || ($scheduledAt !== null && (!splitThemeValidTimestamp($scheduledAt)
            || $scheduledAt <= gmdate('Y-m-d\TH:i:s\Z', time() + 60)))) {
        throw new InvalidArgumentException('Theme oder geplanter Zeitpunkt ist ungültig.');
    }
    $approval = splitSiteConfig()['require_theme_approval'];
    if (!$approval && $scheduledAt === null) {
        splitSaveThemeSelection($target, $expected, $actorId);
        return;
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $action = $approval ? 'theme.approval_requested' : 'theme.scheduled';
    $intent = $approval ? 'theme.approval_request_started' : 'theme.schedule_requested';
    $details = ['previous' => $expected, 'previous_version' => $expected === null ? null : ($catalog[$expected]['version'] ?? null),
        'theme' => $target, 'version' => $target === null ? null : $catalog[$target]['version'], 'scheduled_at' => $scheduledAt];
    splitAtomicSiteConfigUpdate(splitThemeSelectionPath(), 'theme-selection', static function () use (
        $target, $expected, $scheduledAt, $actorId, $approval, $siteId, $cms, $details, $intent
    ): string {
        $state = splitThemeSelectionState();
        if ($state['theme_id'] !== $expected || $state['pending_change'] !== null || $target === $expected) {
            throw new InvalidArgumentException('Die Theme-Auswahl wurde geändert oder es besteht bereits ein offener Wechsel.');
        }
        splitRecordAudit($cms, $siteId, $actorId, $intent, 'theme', $target ?? 'none',
            $details, gmdate('Y-m-d\TH:i:s\Z'));
        $state['pending_change'] = ['previous' => $expected, 'target' => $target,
            'status' => $approval ? 'pending' : 'approved', 'requester' => $actorId, 'approver' => null,
            'scheduled_at' => $scheduledAt];
        return splitThemeStateJson($state, $siteId);
    }, static function () use ($cms, $siteId, $actorId, $action, $target, $details): void {
        splitRecordAudit($cms, $siteId, $actorId, $action, 'theme', $target ?? 'none', $details, gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitThemeDecideChange(string $decision, string $revision, string $actorId): void
{
    if (!in_array($decision, ['approve', 'cancel'], true) || preg_match('/\A[a-f0-9]{64}\z/D', $revision) !== 1) {
        throw new InvalidArgumentException('Ungültige Entscheidung.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    $catalog = splitThemeCatalog();
    $details = [];
    $action = '';
    splitAtomicSiteConfigUpdate(splitThemeSelectionPath(), 'theme-selection', static function () use (
        $decision, $revision, $actorId, $siteId, $cms, $catalog, &$details, &$action
    ): string {
        $state = splitThemeSelectionState();
        $pending = $state['pending_change'];
        if (!is_array($pending) || !hash_equals(hash('sha256', json_encode($pending, JSON_THROW_ON_ERROR)), $revision)) {
            throw new InvalidArgumentException('Der Theme-Wechsel wurde geändert oder ist bereits wirksam.');
        }
        if ($decision === 'approve' && ($pending['status'] !== 'pending' || $pending['requester'] === $actorId)) {
            throw new InvalidArgumentException('Die Freigabe muss durch eine andere aktive Admin-Person erfolgen.');
        }
        if ($decision === 'approve' && $pending['scheduled_at'] !== null
            && $pending['scheduled_at'] <= gmdate('Y-m-d\TH:i:s\Z', time() + 60)) {
            throw new InvalidArgumentException('Der geplante Zeitpunkt ist zu nah oder bereits vergangen. Bitte neu beantragen.');
        }
        $details = $pending + [
            'previous_version' => $pending['previous'] === null ? null : $catalog[$pending['previous']]['version'],
            'version' => $pending['target'] === null ? null : $catalog[$pending['target']]['version'],
        ];
        $action = $decision === 'cancel' ? 'theme.change_cancelled' : 'theme.change_approved';
        splitRecordAudit($cms, $siteId, $actorId, $action . '_requested', 'theme', $pending['target'] ?? 'none',
            $details, gmdate('Y-m-d\TH:i:s\Z'));
        if ($decision === 'cancel') {
            $state['pending_change'] = null;
        } elseif ($pending['scheduled_at'] === null) {
            $state['theme_id'] = $pending['target'];
            $state['previous_theme_id'] = $pending['previous'];
            $state['activated_at'] = gmdate('Y-m-d\TH:i:s\Z');
            $state['actor_id'] = $pending['requester'];
            $state['pending_change'] = null;
        } else {
            $state['pending_change']['status'] = 'approved';
            $state['pending_change']['approver'] = $actorId;
        }
        return splitThemeStateJson($state, $siteId);
    }, static function () use ($cms, $siteId, $actorId, &$details, &$action): void {
        splitRecordAudit($cms, $siteId, $actorId, $action, 'theme', $details['target'] ?? 'none',
            $details, gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitThemeSettings(): array
{
    $path = splitSiteConfigFile('theme-settings.json');
    if (is_link($path)) {
        throw new SplitRuntimeException('Die Theme-Konfiguration darf kein symbolischer Link sein.');
    }
    if (!file_exists($path)) {
        return [];
    }
    $bytes = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, 65537) : false;
    if ($bytes === false || strlen($bytes) > 65536) {
        throw new SplitRuntimeException('Die Theme-Konfiguration ist nicht lesbar.');
    }
    $data = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($data) || ($data['schema_version'] ?? null) !== 1
        || ($data['site_id'] ?? null) !== splitSiteConfig()['site_id'] || !is_array($data['themes'] ?? null)) {
        throw new SplitRuntimeException('Die Theme-Konfiguration ist ungültig.');
    }
    $catalog = splitThemeCatalog();
    foreach ($data['themes'] as $id => $settings) {
        if (!is_string($id) || !isset($catalog[$id]) || !is_array($settings)
            || !splitThemeSettingsValid($settings, $catalog[$id]['config_schema'])) {
            throw new SplitRuntimeException('Gespeicherte Theme-Optionen sind ungültig.');
        }
    }
    return $data['themes'];
}

function splitThemeSettingsRevision(array $settings): string
{
    return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
}

function splitSaveThemeSettings(string $id, array $settings, string $expected, string $actorId): void
{
    $catalog = splitThemeCatalog();
    if (!isset($catalog[$id]) || !splitThemeSettingsValid($settings, $catalog[$id]['config_schema'])) {
        throw new InvalidArgumentException('Ungültige Theme-Optionen.');
    }
    $siteId = splitSiteConfig()['site_id'];
    $cms = splitCmsDatabase();
    splitAssertAdminActor($cms, $siteId, $actorId);
    splitAtomicSiteConfigUpdate(splitSiteConfigFile('theme-settings.json'), 'theme-settings', static function () use (
        $id, $settings, $expected, $cms, $siteId, $actorId
    ): ?string {
        $all = splitThemeSettings();
        if (!hash_equals(splitThemeSettingsRevision($all), $expected)) {
            throw new InvalidArgumentException('Die Theme-Konfiguration wurde geändert. Bitte neu laden.');
        }
        $profile = $settings['child_template'] ?? SPLIT_THEME_CHILD_PARENT;
        if ($profile !== SPLIT_THEME_CHILD_PARENT && $profile !== ($all[$id]['child_template'] ?? null)
            && !isset(splitThemeCatalog()[$id]['child_templates'][$profile])) {
            throw new InvalidArgumentException('Die gewählte Kindvorlagen-Version ist nicht für diese Basisvorlage installiert.');
        }
        if (($all[$id] ?? []) === $settings) {
            return null;
        }
        if ($settings === []) {
            unset($all[$id]);
        } else {
            $all[$id] = $settings;
        }
        $json = json_encode(['schema_version' => 1, 'site_id' => $siteId, 'themes' => $all],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (strlen($json) > 65536) {
            throw new InvalidArgumentException('Die Theme-Konfiguration überschreitet die zulässige Größe. Bitte längere Freitexte kürzen.');
        }
        splitRecordAudit($cms, $siteId, $actorId, 'theme.settings_change_requested', 'theme', $id, [],
            gmdate('Y-m-d\TH:i:s\Z'));
        return $json;
    }, static function () use ($cms, $siteId, $actorId, $id): void {
        splitRecordAudit($cms, $siteId, $actorId, 'theme.settings_changed', 'theme', $id, [],
            gmdate('Y-m-d\TH:i:s\Z'));
    });
}

function splitThemePreviewUrl(string $id, bool $embedded = false, ?string $profile = null): string
{
    $catalog = splitThemeCatalog();
    if (!isset($catalog[$id]) || ($profile !== null && !isset($catalog[$id]['child_templates'][$profile]))) {
        throw new InvalidArgumentException('Das gewählte Theme ist nicht installiert.');
    }
    $expires = (string) (time() + 1200);
    $suffix = $profile === null ? '' : '|profile:' . $profile;
    $signature = hash_hmac('sha256', splitSiteConfig()['site_id'] . '|' . $id . '|' . $expires . $suffix
        . ($embedded ? '|embed' : ''), csrfToken());
    $query = ['theme_preview' => $id, 'expires' => $expires, 'signature' => $signature];
    if ($profile !== null) $query['theme_profile'] = $profile;
    if ($embedded) {
        $query['embed'] = '1';
    }
    return 'index.php?' . http_build_query($query);
}

function splitThemePreview(): ?array
{
    if (!array_key_exists('theme_preview', $_GET)) {
        return null;
    }
    $id = $_GET['theme_preview'];
    $expires = $_GET['expires'] ?? null;
    $signature = $_GET['signature'] ?? null;
    $profile = $_GET['theme_profile'] ?? null;
    $suffix = is_string($profile) ? '|profile:' . $profile : '';
    $embedded = ($_GET['embed'] ?? null) === '1';
    // The public footer also needs the selected design, after HTML has already been sent.
    // Never open a session or send headers again at that point. Only reuse a preview
    // authenticated for these exact request parameters before the first output.
    static $validatedPreview = null;
    static $validatedRequest = null;
    $request = [$id, $expires, $signature, $profile, array_key_exists('theme_profile', $_GET), $_GET['embed'] ?? null, array_key_exists('embed', $_GET),
        $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['SCRIPT_NAME'] ?? null];
    if (headers_sent()) {
        if ($validatedPreview !== null && $request === $validatedRequest) {
            return $validatedPreview;
        }
        // A late first invocation cannot safely establish preview headers or authentication.
        exit('Die Theme-Vorschau ist ungültig oder abgelaufen.');
    }
    $user = splitCurrentUser();
    if ($user === null || $user['role_key'] !== 'admin' || !is_string($id)
        || !isset(splitThemeCatalog()[$id])
        || (array_key_exists('theme_profile', $_GET) && (!is_string($profile)
            || !isset(splitThemeCatalog()[$id]['child_templates'][$profile]))) || !is_string($expires)
        || preg_match('/\A[0-9]{10}\z/D', $expires) !== 1 || (int) $expires < time()
        || (int) $expires > time() + 1200 || !is_string($signature)
        || (array_key_exists('embed', $_GET) && (!$embedded
            || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
            || basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) !== 'index.php'))
        || !hash_equals(hash_hmac('sha256', splitSiteConfig()['site_id'] . '|' . $id . '|' . $expires . $suffix
            . ($embedded ? '|embed' : ''), csrfToken()), $signature)) {
        splitSecurityHeaders();
        http_response_code(403);
        exit('Die Theme-Vorschau ist ungültig oder abgelaufen.');
    }
    // Only the signed authenticated embed is a read-only document, not a general framing exception.
    if ($embedded) {
        header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'self'; form-action 'none'; object-src 'none'; sandbox allow-same-origin");
        header('X-Frame-Options: SAMEORIGIN');
        header('Cache-Control: no-store');
    }
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    // Stylesheet requests use the regular preview signature, never the document-only embed token.
    $resourceSignature = $embedded
        ? hash_hmac('sha256', splitSiteConfig()['site_id'] . '|' . $id . '|' . $expires . $suffix, csrfToken())
        : $signature;
    // Reapply security headers on every pre-output invocation: index.php sets the general
    // site headers between the first preview lookup and splitHtmlStart().
    $validatedRequest = $request;
    $query = ['theme_preview' => $id, 'expires' => $expires, 'signature' => $resourceSignature];
    if ($profile !== null) $query['theme_profile'] = $profile;
    $validatedPreview = ['id' => $id, 'query' => http_build_query($query)];
    if ($profile !== null) $validatedPreview['profile'] = $profile;
    return $validatedPreview;
}

function splitThemeCompatibility(array $pages, ?PDO $database = null, ?string $siteId = null): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'split-format.php';
    $issues = [];
    $required = $database !== null ? splitMissingRequiredFieldQuery($database) : null;
    foreach ($pages as $page) {
        $count = 0;
        if ($page['body_format'] === 'structured') {
            foreach (documentBlocks(splitPlainBody($page['body_json'], 200000), false) as $block) {
                if ($block['kind'] === 'invalid-functional-block'
                    || ($block['kind'] === 'functional-block'
                        && !in_array($block['name'], SPLIT_RENDERED_FUNCTIONAL_BLOCKS, true))) {
                    $count++;
                }
            }
        }
        $missing = [];
        if ($required !== null) {
            if ($siteId === null || !is_string($page['version_id'] ?? null) || !is_string($page['role_key'] ?? null)) {
                throw new InvalidArgumentException('Für die Pflichtfeldprüfung fehlen Inhaltsdaten.');
            }
            $required->execute(['version' => $page['version_id'], 'site' => $siteId, 'role' => $page['role_key']]);
            $missing = $required->fetchAll(PDO::FETCH_COLUMN);
        }
        if ($count > 0 || $missing !== []) {
            $issues[] = ['content_id' => $page['content_id'], 'title' => $page['title'], 'count' => $count,
                'missing_fields' => $missing];
        }
    }
    return $issues;
}

function splitThemeCompatibilityHtml(array $issues): string
{
    if ($issues === []) {
        return '<p>Keine ungültigen oder nicht unterstützten Funktionsblöcke und keine fehlenden definierten Pflichtfelder gefunden.</p>';
    }
    $html = '<p role="alert">' . count($issues) . ' veröffentlichte Inhalte benötigen eine Prüfung:</p><ul>';
    foreach ($issues as $issue) {
        $html .= '<li><a href="admin.php?bearbeiten=' . rawurlencode($issue['content_id']) . '">'
            . h($issue['title']) . '</a>';
        if ($issue['count'] > 0) {
            $html .= ' · Ungültige oder nicht unterstützte Funktionsblöcke: ' . $issue['count'];
        }
        if (($issue['missing_fields'] ?? []) !== []) {
            $html .= ' · Fehlende redaktionelle Pflichtfelder: ' . h(implode(', ', $issue['missing_fields']));
        }
        $html .= '</li>';
    }
    return $html . '</ul>';
}
