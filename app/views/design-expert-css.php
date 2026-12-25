<?php
declare(strict_types=1);

// Included only by DesignExpert\renderCss with a validated value model.
$fonts = [
    'sans' => 'system-ui,-apple-system,"Segoe UI",sans-serif',
    'humanist' => '"Segoe UI",Candara,Calibri,sans-serif',
    'serif' => 'Georgia,"Times New Roman",serif',
    'palatino' => 'Palatino Linotype,"Book Antiqua",Palatino,serif',
    'cambria' => 'Cambria,"Hoefler Text",Georgia,serif',
    'arial' => 'Arial,Helvetica,sans-serif',
    'verdana' => 'Verdana,Geneva,sans-serif',
    'trebuchet' => '"Trebuchet MS",Tahoma,sans-serif',
    'times' => '"Times New Roman",Times,serif',
];
$shadows = [
    'none' => 'none',
    'soft' => '0 4px 16px rgba(0,0,0,.08)',
    'strong' => '0 10px 28px rgba(0,0,0,.22)',
];
$font = $fonts[$preset['font']];
$headingFont = $preset['heading_font'] === 'default' ? $font : $fonts[$preset['heading_font']];
$shadow = $shadows[$preset['shadow']];
$density = $preset['spacing'] / 100;
$heading = $preset['heading_scale'] / 100;
$widths = [
    'narrow' => ['min(calc(100% - 2rem), 820px)', '58ch', 240],
    'standard' => ['min(calc(100% - 2rem), ' . $preset['page_width'] . 'px)', '67ch', 250],
    'wide' => ['min(calc(100% - 2rem), ' . $preset['page_width'] . 'px)', '72ch', 260],
    'extra-wide' => ['min(calc(100% - 2rem), 1600px)', '78ch', 270],
    'full' => ['calc(100% - 2rem)', '82ch', 280],
];
[$width, $reading, $cardWidth] = $widths[$preset['page_width_mode']];
$headerPosition = $preset['header'] === 'simple' ? 'static' : 'sticky';
$footerJustify = $preset['footer_alignment'] === 'center' ? 'center' : 'flex-start';
$advanced = $preset['advanced'] ?? false;
$scope = 'body.starter[data-design-custom][data-footer-mode]';
?>
<?= $scope ?> {
  --pub-bg: <?= $preset['background'] ?>; --pub-surface: <?= $preset['surface'] ?>;
  --pub-surface-soft: <?= $preset['surface'] ?>; --pub-ink: <?= $preset['text'] ?>;
  --pub-muted: <?= $preset['muted'] ?>; --pub-line: <?= $preset['border'] ?>;
  --pub-line-strong: <?= $preset['border'] ?>; --pub-primary: <?= $preset['link'] ?>;
  --pub-primary-dark: <?= $preset['link'] ?>;
  --pub-primary-soft: color-mix(in srgb, <?= $preset['link'] ?> 12%, <?= $preset['surface'] ?>);
  --pub-radius: <?= $preset['card_radius'] ?>px; --pub-radius-sm: <?= min(12, $preset['card_radius']) ?>px;
  --pub-font: <?= $font ?>; --pub-serif: <?= $headingFont ?>; --pub-shadow: <?= $shadow ?>;
  background: <?= $preset['background'] ?>; color: <?= $preset['text'] ?>;
  font-family: <?= $font ?>; font-size: <?= $preset['font_size'] ?>px; line-height: <?= $preset['line_height'] / 100 ?>;
}
<?= $scope ?> .starter-main {
  width: <?= $width ?>; max-width: none; padding-block-start: <?= 2 * $density ?>rem;
}
<?= $scope ?> .starter-main :is(.article-body,.lead) { max-width: <?= $reading ?>; }
<?= $scope ?> .starter-main .article-body { line-height: <?= $preset['line_height'] / 100 ?>; }
<?= $scope ?> .starter-main :is(h1,h2,h3,.public-card-title) { color: <?= $preset['heading'] ?>; font-family: <?= $headingFont ?>; }
<?= $scope ?> .starter-main h1 { font-size: clamp(<?= 2 * $heading ?>rem, <?= 5 * $heading ?>vw, <?= 3.25 * $heading ?>rem); }
<?= $scope ?> .starter-main h2 { font-size: clamp(<?= 1.4 * $heading ?>rem, <?= 3.5 * $heading ?>vw, <?= 1.9 * $heading ?>rem); }
<?= $scope ?> .starter-main :is(.lead,.public-card-excerpt) { color: <?= $preset['muted'] ?>; }
<?= $scope ?> .starter-main :is(.article-body,.public-breadcrumb,.contents-nav) a { color: <?= $preset['link'] ?>; }
<?= $scope ?> .header {
  position: <?= $headerPosition ?>; background: <?= $preset['header_background'] ?>; color: <?= $preset['header_text'] ?>; border-color: <?= $preset['border'] ?>;
}
<?= $scope ?> .header :is(.brand,.public-nav a) { color: <?= $preset['header_text'] ?>; }
<?= $scope ?> .header :focus-visible { outline-color: <?= $preset['header_text'] ?>; }
<?= $scope ?> .header > details:has(> nav) > summary {
  background: <?= $preset['header_background'] ?>; color: <?= $preset['header_text'] ?>; border-color: currentColor;
}

<?= $scope ?> .header .public-nav a:is(:hover,[aria-current="page"]) {
  color: <?= $preset['header_text'] ?>; background: <?= $preset['header_background'] ?>; text-decoration: underline;
}
<?php if ($preset['header_height'] > 0): ?>
<?= $scope ?> .header { min-height: <?= $preset['header_height'] ?>px; }
<?php endif; ?>
<?php if ($preset['header_radius'] > 0): ?>
<?= $scope ?> .header { border-radius: <?= $preset['header_radius'] ?>px; }
<?php endif; ?>
<?php if ($preset['brand_alignment'] === 'center'): ?>
<?= $scope ?> .header .brand { margin-inline: auto; text-align: center; }
<?php elseif ($preset['brand_alignment'] === 'right'): ?>
<?= $scope ?> .header .brand { margin-inline: auto 0; text-align: right; }
<?php endif; ?>
<?php if ($preset['logo_size'] > 0): ?>
<?= $scope ?> .header .brand { font-size: <?= $preset['logo_size'] ?>px; }
<?php endif; ?>
<?php if ($preset['menu_item_padding'] > 0): ?>
<?= $scope ?> .header .public-nav a { padding-inline: <?= $preset['menu_item_padding'] ?>px; }
<?php endif; ?>
<?php if ($preset['menu_style'] === 'horizontal'): ?>
<?= $scope ?> .header .public-nav { flex-wrap: wrap; }
<?php elseif ($preset['menu_style'] === 'dropdown'): ?>
<?= $scope ?> .header .public-nav { align-items: center; flex-wrap: wrap; }
<?= $scope ?> .header .public-nav a { border: 1px solid transparent; border-radius: <?= $preset['card_radius'] ?>px; }
<?= $scope ?> .header .public-nav a:hover { border-color: currentColor; }
<?php elseif ($preset['menu_style'] === 'segmented'): ?>
<?= $scope ?> .header .public-nav { gap: .25rem; padding: .25rem; border: 1px solid <?= $preset['border'] ?>; border-radius: <?= $preset['card_radius'] ?>px; }
<?= $scope ?> .header .public-nav a { border-radius: calc(<?= $preset['card_radius'] ?>px - 2px); }
<?php elseif ($preset['menu_style'] === 'text'): ?>
<?= $scope ?> .header .public-nav a { border: 0; background: transparent !important; text-decoration-thickness: 1px; }
<?php elseif ($preset['menu_style'] === 'burger'): ?>
<?= $scope ?> .header:has(> details > nav) > .public-nav { display: none; }
<?= $scope ?> .header > details:has(> nav) { display: block; position: relative; margin-inline-start: auto; }
<?= $scope ?> .header > details:has(> nav) > summary { min-height: 44px; cursor: pointer; }
<?= $scope ?> .header > details:has(> nav) > nav { position: absolute; inset-inline-end: 0; inset-block-start: 100%; max-height: 65dvh; overflow: auto; display: grid; width: min(80vw,22rem); padding: .5rem; background: var(--pub-surface); color: var(--pub-ink); z-index: 31; }
<?= $scope ?> .header > details:has(> nav) > nav a { min-height: 44px; display: flex; align-items: center; color: var(--pub-primary); }
<?php elseif ($preset['menu_style'] === 'sidebar'): ?>
<?= $scope ?> .header .public-nav { flex-direction: column; align-items: stretch; }
<?= $scope ?> .header .public-nav a { width: 100%; justify-content: flex-start; }
<?php endif; ?>
<?php if ($preset['menu_placement'] === 'left'): ?>
@media (min-width: 981px) {
  <?= $scope ?> .header { position: fixed; inset: 0 auto 0 0; width: 18rem; height: 100dvh; flex-direction: column; align-items: stretch; padding: 1.25rem; }
  <?= $scope ?> .header .public-nav { flex-direction: column; align-items: stretch; margin-top: 1.5rem; }
  <?= $scope ?> .starter-main { margin-inline: 18rem auto; max-width: calc(100% - 19rem); }
}
<?php elseif ($preset['menu_placement'] === 'right'): ?>
@media (min-width: 981px) {
  <?= $scope ?> .header { position: fixed; inset: 0 0 0 auto; width: 18rem; height: 100dvh; flex-direction: column; align-items: stretch; padding: 1.25rem; }
  <?= $scope ?> .header .public-nav { flex-direction: column; align-items: stretch; margin-top: 1.5rem; }
  <?= $scope ?> .starter-main { margin-inline: auto 18rem; max-width: calc(100% - 19rem); }
}
<?php elseif ($preset['menu_placement'] === 'bottom'): ?>
<?= $scope ?> .header { position: fixed; inset: auto 0 0; z-index: 40; border-radius: <?= $preset['header_radius'] > 0 ? $preset['header_radius'] . 'px ' . $preset['header_radius'] . 'px 0 0' : '0' ?>; }
<?= $scope ?> .starter-main { padding-bottom: 7rem; }
<?php endif; ?>
<?php if ($preset['mobile_menu'] === 'hidden'): ?>
@media (max-width: 700px) {
  /* Retain navigable links for legacy hidden-toggle preferences. */
  <?= $scope ?> .header:has(> .public-nav) > details:has(> nav) { display: none; }
  <?= $scope ?> .header:has(> .public-nav) { flex-wrap: wrap; }
  <?= $scope ?> .header > .public-nav, <?= $scope ?> .header:has(> details > nav) > .public-nav { display: flex; flex-wrap: wrap; width: 100%; }
}
<?php elseif ($preset['mobile_menu'] === 'inline'): ?>
@media (max-width: 700px) {
  <?= $scope ?> .header > details:has(> nav) { width: 100%; }
  <?= $scope ?> .header > details:has(> nav) > nav { position: static; width: 100%; }
}
<?php elseif ($preset['mobile_menu'] === 'drawer'): ?>
@media (max-width: 700px) {
  <?= $scope ?> .header > details:has(> nav) > nav { position: fixed; inset: 0 auto 0 0; width: min(82vw,22rem); height: 100dvh; overflow: auto; z-index: 80; }
}
<?php endif; ?>
<?php if ($preset['header'] === 'floating' && $preset['menu_placement'] === 'header'): ?>
<?= $scope ?> .header {
  width: calc(100% - 2rem); margin: .75rem auto 0; border-radius: <?= $preset['card_radius'] ?>px;
  border: <?= $preset['border_width'] ?>px solid <?= $preset['border'] ?>;
}
<?php endif; ?>
<?= $scope ?> .starter-main .public-card-grid {
  gap: <?= $preset['card_gap'] ?>px;
  grid-template-columns: <?= $preset['cards'] === 'list' ? 'minmax(0, 1fr)' : 'repeat(auto-fit, minmax(min(100%, ' . $cardWidth . 'px), 1fr))' ?>;
}
<?= $scope ?> .starter-main .public-card-grid > li {
  background: <?= $preset['surface'] ?>; border: <?= $preset['border_width'] ?>px solid <?= $preset['border'] ?>;
  border-radius: <?= $preset['card_radius'] ?>px; box-shadow: <?= $shadow ?>;
<?php if ($preset['cards'] === 'list'): ?>
  grid-column: auto;
<?php endif; ?>
}
<?= $scope ?> :is(.public-button--primary,.public-search button,.header .public-nav a.public-nav-admin) {
  background: <?= $preset['button_background'] ?>; color: <?= $preset['button_text'] ?>; border-color: <?= $preset['button_background'] ?>;
}
<?= $scope ?> .starter-footer {
  color: <?= $preset['footer_text'] ?>; background: <?= $preset['footer_background'] ?>;
  border-color: <?= $preset['border'] ?>; border-top-width: <?= $preset['border_width'] ?>px;
}
<?= $scope ?> .starter-footer :is(a,.starter-footer-brand,.starter-footer-note) { color: <?= $preset['footer_text'] ?>; }
@media (min-width: 701px) {
  <?= $scope ?> .starter-footer { padding: <?= $preset['footer_padding'] ?>px; justify-content: <?= $footerJustify ?>; }
<?php if ($preset['footer_alignment'] === 'center'): ?>
  <?= $scope ?> .starter-footer .starter-footer-brand { margin-right: 0; }
<?php endif; ?>
}
<?php if ($advanced): ?>
<?php if ($preset['content_padding'] > 0): ?>
<?= $scope ?> .starter-main { padding-inline: <?= $preset['content_padding'] ?>px; }
<?php endif; ?>
<?php if ($preset['section_layout'] === 'grid'): ?>
<?= $scope ?> .starter-main :is([data-cms-layout-section],.modern-section,.standard-sections,.public-section) { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: <?= $preset['card_gap'] ?>px; }
<?= $scope ?> .starter-main :is([data-cms-layout-section],.modern-section,.standard-sections,.public-section) > :is(h1,h2,h3,ul,ol,.public-card-grid) { grid-column: 1 / -1; }
@media (max-width: 700px) { <?= $scope ?> .starter-main :is([data-cms-layout-section],.modern-section,.standard-sections,.public-section) { grid-template-columns: minmax(0,1fr); } }
<?php elseif ($preset['section_layout'] === 'wide'): ?>
<?= $scope ?> .starter-main :is([data-cms-layout-section],.modern-section,.standard-sections,.public-section) { max-width: none; width: 100%; }
<?php elseif ($preset['section_layout'] === 'stack'): ?>
<?= $scope ?> .starter-main :is([data-cms-layout-section],.modern-section,.standard-sections,.public-section) { display: grid; grid-template-columns: 1fr; }
<?php endif; ?>
<?php if ($preset['footer_layout'] === 'center'): ?>
<?= $scope ?> .starter-footer { align-items: center; text-align: center; flex-direction: column; }
<?= $scope ?> .starter-footer :is(.starter-footer-identity,.starter-footer-navigation) { justify-content: center; width: 100%; }
<?php elseif ($preset['footer_layout'] === 'stack'): ?>
<?= $scope ?> .starter-footer { align-items: flex-start; flex-direction: column; }
<?php elseif ($preset['footer_layout'] === 'split'): ?>
<?= $scope ?> .starter-footer { display: grid; grid-template-columns: minmax(0,1fr) auto; align-items: start; }
<?= $scope ?> .starter-footer-navigation { justify-content: flex-end; }
<?php endif; ?>
<?php if ($preset['footer_columns'] > 1): ?>
@media (min-width: 701px) { <?= $scope ?> .starter-footer-navigation { display: grid; grid-template-columns: repeat(<?= $preset['footer_columns'] ?>,minmax(0,1fr)); } }
<?php endif; ?>
<?php if ($preset['header_padding'] > 0): ?>
<?= $scope ?> .header { padding-block: <?= $preset['header_padding'] ?>px; }
<?php endif; ?>
<?php if ($preset['nav_gap'] > 0): ?>
<?= $scope ?> .header .public-nav { gap: <?= $preset['nav_gap'] ?>px; }
<?php endif; ?>
<?php if ($preset['nav_alignment'] !== 'default'):
    $navAlign = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end'][$preset['nav_alignment']]; ?>
<?= $scope ?> .header .public-nav { flex: 1; justify-content: <?= $navAlign ?>; }
<?php endif; ?>
<?php if ($preset['hero_padding'] > 0): ?>
<?= $scope ?> .public-hero { padding: <?= $preset['hero_padding'] ?>px; }
<?php endif; ?>
<?php if ($preset['hero_radius'] > 0): ?>
<?= $scope ?> .public-hero { border-radius: <?= $preset['hero_radius'] ?>px; }
<?php endif; ?>
<?php if ($preset['hero_layout'] === 'stack'): ?>
<?= $scope ?> .public-hero { display: grid; grid-template-columns: minmax(0, 1fr); }
<?= $scope ?> .public-hero > * { grid-column: 1; grid-row: auto; }
<?= $scope ?> .public-hero > :is(img,figure) { order: 1; }
<?php endif; ?>
<?php if ($preset['section_gap'] > 0): ?>
<?= $scope ?> .starter-main > :is(section,.public-section) + :is(section,.public-section) { margin-top: <?= $preset['section_gap'] ?>px; }
<?php endif; ?>
<?php if ($preset['card_padding'] > 0): ?>
<?= $scope ?> .public-card-grid > li > a { padding: <?= $preset['card_padding'] ?>px; }
<?php endif; ?>
<?php if ($preset['image_height'] > 0): ?>
<?= $scope ?> .public-card-grid img { height: <?= $preset['image_height'] ?>px; }
<?php endif; ?>
<?php if ($preset['image_radius'] > 0): ?>
<?= $scope ?> :is(.public-hero,.public-card-grid) img { border-radius: <?= $preset['image_radius'] ?>px; }
<?php endif; ?>
<?php if ($preset['image_fit'] !== 'default'): ?>
<?= $scope ?> :is(.public-hero,.public-card-grid) img { object-fit: <?= $preset['image_fit'] ?>; }
<?php endif; ?>
<?php if ($preset['button_radius'] > 0): ?>
<?= $scope ?> :is(.public-button--primary,.public-search button,.header .public-nav a.public-nav-admin) { border-radius: <?= $preset['button_radius'] ?>px; }
<?php endif; ?>
<?php if ($preset['footer_gap'] > 0): ?>
@media (min-width: 701px) {
  <?= $scope ?> .starter-footer { gap: <?= $preset['footer_gap'] ?>px; }
}
<?php endif; ?>
<?php if ($preset['letter_spacing'] > 0): ?>
<?= $scope ?> .starter-main :is(h1,h2,h3) { letter-spacing: <?= $preset['letter_spacing'] ?>px; }
<?php endif; ?>
<?php if ($preset['heading_alignment'] !== 'default'): ?>
<?= $scope ?> .starter-main :is(h1,h2,h3) { text-align: <?= $preset['heading_alignment'] ?>; }
<?php endif; ?>
<?php if ($preset['hover_effect'] === 'lift'): ?>
@media (prefers-reduced-motion: no-preference) {
  <?= $scope ?> .public-card-grid > li { transition: transform .2s ease; }
  <?= $scope ?> .public-card-grid > li:hover { transform: translateY(-4px); }
}
<?php elseif ($preset['hover_effect'] === 'zoom'): ?>
@media (prefers-reduced-motion: no-preference) {
  <?= $scope ?> .public-card-grid > li { overflow: hidden; }
  <?= $scope ?> .public-card-grid img { transition: transform .2s ease; }
  <?= $scope ?> .public-card-grid > li:hover img { transform: scale(1.05); }
}
<?php elseif ($preset['hover_effect'] === 'none'): ?>
<?= $scope ?> .public-card-grid > li, <?= $scope ?> .public-card-grid img { transition: none; }
<?php endif; ?>
<?php endif; ?>
