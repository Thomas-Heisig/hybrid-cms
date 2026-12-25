<?php
declare(strict_types=1);

namespace HybridCms\DesignExpert;

use InvalidArgumentException;

/**
 * Portable value model for one theme. Installation code supplies and stores the
 * per-theme map; this module has no file, session, database or request access.
 */
const FOOTER_MODES = [
    'sticky' => 'Am unteren Rand mitlaufen',
    'fixed' => 'Am unteren Bildschirmrand fest',
    'static' => 'Normal mitscrollen',
];

const COLORS = [
    'background' => ['Seitenhintergrund', '#f4f1ea'],
    'surface' => ['Karten und Flächen', '#ffffff'],
    'text' => ['Schrift', '#202a30'],
    'muted' => ['Zurückhaltende Schrift', '#53616a'],
    'heading' => ['Überschriften', '#182d36'],
    'link' => ['Links und Akzent', '#225e73'],
    'border' => ['Rahmen und Linien', '#c4cdd0'],
    'header_background' => ['Kopfzeile: Hintergrund', '#16313d'],
    'header_text' => ['Kopfzeile: Schrift', '#ffffff'],
    'footer_background' => ['Fußzeile: Hintergrund', '#16313d'],
    'footer_text' => ['Fußzeile: Schrift', '#ffffff'],
    'button_background' => ['Schaltflächen: Hintergrund', '#225e73'],
    'button_text' => ['Schaltflächen: Schrift', '#ffffff'],
];

const EXTRA_NUMBERS = [
    'header_padding' => ['Kopfzeile: Innenabstand', 0, 0, 48, 2, 'px'],
    'header_radius' => ['Kopfzeile: Eckenradius', 0, 0, 32, 2, 'px'],
    'header_height' => ['Kopfzeile: Mindesthöhe', 0, 0, 120, 2, 'px'],
    'logo_size' => ['Logo: Schriftgröße', 0, 0, 72, 2, 'px'],
    'nav_gap' => ['Navigation: Abstand', 0, 0, 40, 2, 'px'],
    'menu_item_padding' => ['Menüeintrag: Innenabstand', 0, 0, 24, 2, 'px'],
    'hero_padding' => ['Startbereich: Innenabstand', 0, 0, 80, 4, 'px'],
    'hero_radius' => ['Startbereich: Ecken', 0, 0, 48, 2, 'px'],
    'section_gap' => ['Startseite: Abschnittsabstand', 0, 0, 80, 4, 'px'],
    'card_padding' => ['Karten: Innenabstand', 0, 0, 64, 2, 'px'],
    'image_height' => ['Kartenbilder: Höhe', 0, 0, 400, 10, 'px'],
    'image_radius' => ['Bilder: Ecken', 0, 0, 48, 2, 'px'],
    'button_radius' => ['Schaltflächen: Ecken', 0, 0, 32, 2, 'px'],
    'footer_gap' => ['Fußzeile: Elementabstand', 0, 0, 48, 2, 'px'],
    'footer_columns' => ['Fußzeile: Spalten', 0, 0, 6, 1, ''],
    'content_padding' => ['Inhalt: Innenabstand', 0, 0, 64, 2, 'px'],
    'letter_spacing' => ['Überschriften: Buchstabenabstand', 0, 0, 3, 1, 'px'],
];

const NUMBERS = [
    'page_width' => ['Seitenbreite', 1180, 720, 1600, 10, 'px'],
    'font_size' => ['Grundschriftgröße', 16, 14, 24, 1, 'px'],
    'heading_scale' => ['Überschriftengröße', 100, 75, 150, 5, '%'],
    'line_height' => ['Zeilenhöhe', 170, 130, 220, 5, '%'],
    'spacing' => ['Abstände', 100, 60, 160, 5, '%'],
    'card_radius' => ['Kartenecken', 10, 0, 32, 1, 'px'],
    'border_width' => ['Rahmenstärke', 1, 0, 4, 1, 'px'],
    'card_gap' => ['Kartenabstand', 16, 8, 48, 1, 'px'],
    'footer_padding' => ['Fußzeilenabstand', 24, 8, 64, 1, 'px'],
] + EXTRA_NUMBERS;

const EXTRA_CHOICES = [
    'page_width_mode' => ['Seitenbreite', 'standard', [
        'narrow' => 'Schmal',
        'standard' => 'Standardbreite',
        'wide' => 'Breit',
        'extra-wide' => 'Sehr breit',
        'full' => 'Volle Breite',
    ]],
    'nav_alignment' => ['Navigation: Ausrichtung', 'default', ['default' => 'Standard', 'left' => 'Links', 'center' => 'Mittig', 'right' => 'Rechts']],
    'hero_layout' => ['Startbereich: Aufbau', 'default', ['default' => 'Standard', 'stack' => 'Text über Bild']],
    'image_fit' => ['Bilder: Darstellung', 'default', ['default' => 'Standard', 'cover' => 'Fläche füllen', 'contain' => 'Ganzes Bild']],
    'heading_alignment' => ['Überschriften: Ausrichtung', 'default', ['default' => 'Standard', 'left' => 'Links', 'center' => 'Mittig']],
    'hover_effect' => ['Karteneffekt', 'default', ['default' => 'Standard', 'lift' => 'Anheben', 'zoom' => 'Bild vergrößern', 'none' => 'Keine Bewegung']],
    'menu_style' => ['Menü: Art', 'default', [
        'default' => 'Standard',
        'horizontal' => 'Horizontale Leiste',
        'dropdown' => 'Dropdown-Menü',
        'segmented' => 'Abgesetzte Menüleiste',
        'sidebar' => 'Seitliches Menü',
        'text' => 'Schlichtes Textmenü',
        'burger' => 'Burger-Menü',
    ]],
    'menu_placement' => ['Menü: Platzierung', 'header', [
        'header' => 'Im Kopfbereich',
        'left' => 'Links an der Seite',
        'right' => 'Rechts an der Seite',
        'bottom' => 'Am unteren Bildschirmrand',
    ]],
    'brand_alignment' => ['Marke: Platzierung', 'left', [
        'left' => 'Links',
        'center' => 'Mittig',
        'right' => 'Rechts',
    ]],
    'mobile_menu' => ['Mobilmenü', 'default', [
        'default' => 'Standard',
        'dropdown' => 'Aufklappmenü',
        'drawer' => 'Seitliches Einblendmenü',
        'inline' => 'Menü im Seitenfluss',
        'hidden' => 'Klassische Menülinks ohne Aufklappmenü',
    ]],
    'footer_layout' => ['Fußzeile: Aufbau', 'row', [
        'row' => 'Nebeneinander',
        'split' => 'Zweispaltig',
        'center' => 'Zentriert',
        'stack' => 'Untereinander',
    ]],
    'section_layout' => ['Inhaltsbereiche', 'default', [
        'default' => 'Standard',
        'grid' => 'Im Raster',
        'stack' => 'Untereinander',
        'wide' => 'Durchgehend breit',
    ]],
];

const CHOICES = [
    'font' => ['Fließtext: Schriftfamilie', 'sans', [
        'sans' => 'Systemschrift · Serifenlos',
        'humanist' => 'Segoe UI · Humanistisch',
        'serif' => 'Georgia · Klassische Serifen',
        'palatino' => 'Palatino · Elegante Serifen',
        'cambria' => 'Cambria · Buchserifen',
        'arial' => 'Arial · Neutral',
        'verdana' => 'Verdana · Gut lesbar',
        'trebuchet' => 'Trebuchet · Modern',
        'times' => 'Times New Roman · Traditionell',
    ]],
    'heading_font' => ['Überschriften: Schriftfamilie', 'default', [
        'default' => 'Wie Fließtext',
        'sans' => 'Systemschrift · Serifenlos',
        'humanist' => 'Segoe UI · Humanistisch',
        'serif' => 'Georgia · Klassische Serifen',
        'palatino' => 'Palatino · Elegante Serifen',
        'cambria' => 'Cambria · Buchserifen',
        'arial' => 'Arial · Neutral',
        'verdana' => 'Verdana · Gut lesbar',
        'trebuchet' => 'Trebuchet · Modern',
        'times' => 'Times New Roman · Traditionell',
    ]],
    'header' => ['Kopfzeile', 'sticky', ['simple' => 'Mitscrollen', 'sticky' => 'Fest beim Scrollen', 'floating' => 'Schwebend']],
    'cards' => ['Kartenansicht', 'grid', ['grid' => 'Raster', 'list' => 'Liste']],
    'shadow' => ['Kartenschatten', 'soft', ['none' => 'Keiner', 'soft' => 'Dezent', 'strong' => 'Kräftig']],
    'footer_mode' => ['Fußzeilenposition', 'sticky', FOOTER_MODES],
    'footer_alignment' => ['Fußzeilenausrichtung', 'left', ['left' => 'Links', 'center' => 'Mittig']],
] + EXTRA_CHOICES;

function defaults(): array
{
    $result = ['enabled' => false];
    foreach ([COLORS, NUMBERS, CHOICES] as $fields) {
        foreach ($fields as $key => $field) {
            $result[$key] = $field[1];
        }
    }
    return $result;
}

function normalize(mixed $preset): array
{
    $defaults = defaults();
    if (!is_array($preset) || array_diff(array_keys($preset), [...array_keys($defaults), 'advanced']) !== []
        || (array_key_exists('advanced', $preset) && $preset['advanced'] !== true)) {
        throw new InvalidArgumentException('Das Design-Preset enthält unbekannte Einstellungen.');
    }
    $result = array_replace($defaults, $preset);
    if (!is_bool($result['enabled'])) {
        throw new InvalidArgumentException('Die Aktivierung des Design-Presets ist ungültig.');
    }
    foreach (COLORS as $key => $_) {
        if (!is_string($result[$key]) || !preg_match('/\A#[0-9a-fA-F]{6}\z/D', $result[$key])) {
            throw new InvalidArgumentException('Bitte gültige Farben auswählen.');
        }
        $result[$key] = strtolower($result[$key]);
    }
    foreach (NUMBERS as $key => $field) {
        if (!is_int($result[$key]) || $result[$key] < $field[2] || $result[$key] > $field[3] || ($result[$key] - $field[2]) % $field[4] !== 0) {
            throw new InvalidArgumentException('Bitte gültige Werte für Größe und Abstände auswählen.');
        }
    }
    foreach (CHOICES as $key => $field) {
        if (!is_string($result[$key]) || !isset($field[2][$result[$key]])) {
            throw new InvalidArgumentException('Bitte gültige Design-Optionen auswählen.');
        }
    }
    return $result;
}

/** Normalize a catalogue-keyed map without dropping inactive entries. */
function normalizeMap(mixed $value, array $catalogue): array
{
    if (!is_array($value) || array_diff(array_keys($value), array_keys($catalogue)) !== []) {
        throw new InvalidArgumentException('Bitte gültige Design-Presets auswählen.');
    }
    return array_map(normalize(...), $value);
}

/**
 * Parse a standard HTML form. The last stored preset may supply only optional,
 * omitted fields for compatibility with older forms; request keys never become CSS names.
 */
function fromInput(array $input, ?array $base = null): array
{
    if (array_key_exists('enabled', $input) && $input['enabled'] !== '1') {
        throw new InvalidArgumentException('Die Aktivierung des Design-Presets ist ungültig.');
    }
    $prior = $base === null ? defaults() : normalize($base);
    $preset = ['enabled' => ($input['enabled'] ?? null) === '1'];
    foreach (COLORS + CHOICES as $key => $_) {
        // Heading typography was added after the original forms; keep stored values on omission.
        $optional = isset(EXTRA_CHOICES[$key]) || $key === 'heading_font';
        $preset[$key] = $optional && !array_key_exists($key, $input)
            ? $prior[$key] : ($input[$key] ?? null);
    }
    foreach (NUMBERS as $key => $_) {
        if (isset(EXTRA_NUMBERS[$key]) && !array_key_exists($key, $input)) {
            $preset[$key] = $prior[$key];
            continue;
        }
        $value = $input[$key] ?? null;
        if (!is_string($value) || !preg_match('/\A[0-9]{1,4}\z/D', $value)) {
            throw new InvalidArgumentException('Bitte gültige Werte für Größe und Abstände auswählen.');
        }
        $preset[$key] = (int) $value;
    }
    return normalize($preset);
}

/** Fields and labels shared by all profiles, grouped in the same order. */
function groups(): array
{
    $typeNumbers = array_intersect_key(NUMBERS, array_flip(['font_size', 'heading_scale', 'line_height', 'letter_spacing']));
    $typeChoices = array_intersect_key(CHOICES, array_flip(['font', 'heading_font', 'heading_alignment']));
    return [
        'colors' => ['Farben', COLORS, [], []],
        'spacing' => ['Größen und Abstände', [], array_diff_key(NUMBERS, $typeNumbers), []],
        'typography' => ['Typografie', [], $typeNumbers, $typeChoices],
        'layout' => ['Layout und Navigation', [], [], array_diff_key(CHOICES, $typeChoices)],
    ];
}

/** Emit only validated values and fixed selectors. Disabled presets emit nothing. */
function renderCss(array $preset): string
{
    $preset = normalize($preset);
    if (!$preset['enabled']) {
        return '';
    }
    ob_start();
    try {
        require __DIR__ . '/views/design-expert-css.php';
        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
}
