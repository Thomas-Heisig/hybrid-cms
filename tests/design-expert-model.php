<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/design-expert.php';

use const HybridCms\DesignExpert\{CHOICES, COLORS, NUMBERS};
use function HybridCms\DesignExpert\{defaults, fromInput, groups, normalize, normalizeMap, renderCss};

function designExpect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new LogicException($label);
    }
}

function designRejects(callable $work, string $label): void
{
    try {
        $work();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new LogicException($label);
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$fixture = [
    'enabled' => true, 'background' => '#F4F1EA', 'link' => '#235D68',
    'footer_mode' => 'static', 'page_width' => 1300, 'page_width_mode' => 'wide',
    'heading_scale' => 150, 'letter_spacing' => 2, 'font' => 'serif',
    'nav_alignment' => 'center', 'hero_layout' => 'stack', 'hero_padding' => 40,
    'image_fit' => 'contain', 'image_height' => 200, 'cards' => 'list',
    'hover_effect' => 'zoom', 'advanced' => true,
];
$active = normalize($fixture);
designExpect($active === normalize($active) && $active['link'] === '#235d68', 'Normalization is stable and typed.');
$legacy = ['enabled' => true, 'link' => '#406080', 'hero_padding' => 20, 'footer_mode' => 'fixed'];
$parked = ['enabled' => false, 'link' => '#772244', 'hero_layout' => 'stack'];
$map = normalizeMap(['edition-one' => $legacy, 'edition-two' => $parked], ['edition-one' => [], 'edition-two' => []]);
designExpect($map['edition-one']['hero_padding'] === 20 && $map['edition-one']['footer_mode'] === 'fixed'
    && !isset($map['edition-one']['advanced']) && !$map['edition-two']['enabled']
    && $map['edition-two']['link'] === '#772244', 'Legacy and dormant stored choices must survive strict reads.');
designRejects(static fn() => normalizeMap(['some-other-key' => $legacy], ['edition-one' => []]), 'Unknown theme was accepted.');
designRejects(static fn() => normalizeMap('not a map', []), 'Malformed map was accepted.');
designExpect(renderCss(defaults()) === '' && renderCss($map['edition-two']) === '', 'Disabled preset must not generate CSS.');

$css = renderCss($active);
foreach ([
    'body.starter[data-design-custom][data-footer-mode]', '#235d68', '1300px', '72ch',
    '4.875rem', 'contain', 'height: 200px', 'padding: 40px', 'justify-content: center',
    'minmax(0, 1fr)', 'letter-spacing: 2px', 'prefers-reduced-motion: no-preference',
] as $token) {
    designExpect(str_contains($css, $token), 'CSS options not applied: ' . $token);
}
designExpect(!str_contains(renderCss($map['edition-one']), 'padding: 20px'), 'Legacy dormant extra options must not silently activate.');
designExpect(!str_contains($css, 'url(') && !str_contains($css, '@import'), 'No external asset references in expert styling.');

$input = array_map(static fn(mixed $value): string => (string) $value, array_intersect_key($active, COLORS + NUMBERS + CHOICES));
$input['enabled'] = '1';
unset($input['hero_padding']);
$posted = fromInput($input, $active);
designExpect($posted['enabled'] && $posted['hero_padding'] === 40 && !isset($posted['advanced']), 'Older forms preserve only omitted optional values.');
foreach ([
    ['footer_mode' => ['static']],
    ['link' => '#112233;display:none'],
    ['page_width' => '1003'],
    ['heading_scale' => '151'],
    ['enabled' => 'yes'],
] as $bad) {
    designRejects(static fn() => fromInput(array_replace($input, $bad)), 'Malformed form value was not rejected.');
}
foreach ([['unknown' => 'anything'], ['advanced' => false], ['image_fit' => 'var(--anything)'], ['font_size' => '15']] as $bad) {
    designRejects(static fn() => renderCss(array_replace($active, $bad)), 'Unvalidated CSS setting reached the renderer.');
}

$fields = [];
foreach (groups() as [$label, $colors, $numbers, $choices]) {
    designExpect($label !== '', 'Missing rubric title.');
    array_push($fields, ...array_keys($colors + $numbers + $choices));
}
designExpect(count($fields) === count(array_unique($fields))
    && !array_diff(array_keys(COLORS + NUMBERS + CHOICES), $fields), 'Rubrics must cover each field exactly once.');
$expertPreset = $active;
$expertInvalidInput = ['font_size' => '" onclick="test"'];
ob_start();
require __DIR__ . '/../app/views/design-expert.php';
$view = (string) ob_get_clean();
designExpect(substr_count($view, 'data-design-rubric') === 4 && !str_contains($view, 'data-design-rubric open')
    && !str_contains($view, '<form') && !str_contains($view, '<script'), 'The shared view must be contextual, collapsed, and inert.');
designExpect(str_contains($view, '&quot; onclick=&quot;test&quot;') && !str_contains($view, ' onclick="test"'),
    'Invalid input must never become executable HTML.');
echo "PASS shared design model, legacy and dormant settings, safe CSS and reusable expert groups\n";
